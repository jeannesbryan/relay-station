<?php
require_once 'core/security.php';
require_once 'core/station.php';
require_once 'core/ssl_shield.php';
// ==========================================
// RELAY STATION: ATMOSPHERIC SHIELD & INBOX (v8.2)
// Endpoint to receive incoming signals (POST) from foreign nodes.
// ==========================================

header('Content-Type: application/json');
date_default_timezone_set('UTC');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Signal rejected. Use POST protocol.']);
    exit;
}

$raw_payload = file_get_contents('php://input');
if (!is_string($raw_payload) || strlen($raw_payload) > 2 * 1024 * 1024) {
    http_response_code(413);
    echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Payload too large.']);
    exit;
}

$signal = json_decode($raw_payload, true);
if (!is_array($signal)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Malformed capsule.']);
    exit;
}

require_once 'core/db_connect.php';
require_once 'core/telegram.php';
relay_gc_run($db);

$my_planet_url = relay_local_planet_url($db);
$sender_ip = relay_client_ip();

try {
    if (!relay_rate_limit($db, 'inbox:' . $sender_ip, 30, 60)) {
        http_response_code(429);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Transmission rate limit exceeded.']);
        exit;
    }

    // Nomadic re-sync: authenticated by the stored handshake token, and now
    // subject to the same rate limit and URL safety checks as every other
    // inbound capsule.
    if (isset($signal['action']) && $signal['action'] === 'resync') {
        $old_url = rtrim((string) ($signal['old_url'] ?? ''), '/');
        if ($old_url !== '' && strpos($old_url, 'http') !== 0) {
            $old_url = 'https://' . $old_url;
        }
        $new_url = rtrim(trim((string) ($signal['new_url'] ?? '')), '/');
        if ($new_url !== '' && strpos($new_url, 'http') !== 0) {
            $new_url = 'https://' . $new_url;
        }
        $handshake_token = trim((string) ($signal['handshake_token'] ?? ''));

        if (relay_url_is_safe($new_url) !== true) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => '[ RE-SYNC REJECTED ] New coordinates are not permitted.']);
            exit;
        }

        $stmt_check = $db->prepare("SELECT handshake_token FROM following WHERE planet_url = :url");
        $stmt_check->execute([':url' => $old_url]);
        $valid_token = $stmt_check->fetchColumn();

        if (relay_token_equals((string) $valid_token, $handshake_token)) {
            $stmt_upd = $db->prepare("UPDATE following SET planet_url = :new_url WHERE planet_url = :old_url");
            $stmt_upd->execute([':new_url' => $new_url, ':old_url' => $old_url]);

            $stmt_upd_f = $db->prepare("UPDATE followers SET planet_url = :new_url WHERE planet_url = :old_url");
            $stmt_upd_f->execute([':new_url' => $new_url, ':old_url' => $old_url]);

            http_response_code(200);
            echo json_encode(['status' => 'success', 'message' => '[ RE-SYNC APPROVED ] Coordinates updated.']);
        } else {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => '[ RE-SYNC REJECTED ] Invalid cryptographic token.']);
        }
        exit;
    }

    $from_planet = trim((string) ($signal['from_planet'] ?? $signal['sender_planet'] ?? ''));
    $handshake_token = trim((string) ($signal['handshake_token'] ?? ''));
    $visibility = relay_require_enum($signal['visibility'] ?? null, RELAY_VISIBILITY_VALUES);
    if ($visibility === null && isset($signal['action']) && $signal['action'] === 'resonance') {
        $visibility = 'resonance';
    }
    if ($visibility === null && isset($signal['action']) && $signal['action'] === 'global_purge') {
        $visibility = 'global_purge';
    }
    if ($visibility === null) {
        relay_fail('[ REJECTED ] Unknown visibility.', 'api_inbox: invalid visibility from remote node', 400, true);
    }

    $is_relay = isset($signal['is_relay']) ? (int) $signal['is_relay'] : 0;
    $origin_id = strip_tags(trim((string) ($signal['origin_id'] ?? '')));

    if ($from_planet === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Missing origin coordinates.']);
        exit;
    }

    $normalized_from = rtrim($from_planet, '/');
    if (strpos($normalized_from, 'http') !== 0) {
        $normalized_from = 'https://' . $normalized_from;
    }

    $firewall_stmt = $db->prepare("SELECT handshake_token FROM following WHERE planet_url = :url");
    $firewall_stmt->execute([':url' => $normalized_from]);
    $allied_node = $firewall_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$allied_node) {
        http_response_code(403);
        echo json_encode([
            'status' => 'error',
            'message' => '[ FIREWALL REFLECTED ] Access denied. Your node is not registered in our Star Chart.'
        ]);
        exit;
    }

    if (!relay_token_equals((string) ($allied_node['handshake_token'] ?? ''), $handshake_token)) {
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => '[ SPOOFING DETECTED ] Invalid Handshake Token. Intruder alert triggered. Signal destroyed.'
        ]);
        exit;
    }

    if (isset($signal['action']) && $signal['action'] === 'resonance') {
        $reactor_alias = strip_tags(trim((string) ($signal['reactor'] ?? 'UNKNOWN')));
        $type = strip_tags(trim((string) ($signal['type'] ?? 'roger')));
        $target_id = relay_resonance_local_id($db, $origin_id, (int) ($signal['post_id'] ?? 0));

        if ($target_id > 0) {
            $stmt_res = $db->prepare("INSERT OR IGNORE INTO signal_resonance (post_id, reactor_url, reactor_alias, resonance_type) VALUES (:pid, :url, :alias, :type)");
            $stmt_res->execute([
                ':pid' => $target_id,
                ':url' => $normalized_from,
                ':alias' => $reactor_alias,
                ':type' => $type
            ]);
        } else {
            error_log('[RELAY][SECURITY] ignored a resonance from ' . $normalized_from
                . ' that did not match a local signal');
        }

        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => '[ RESONANCE ACKNOWLEDGED ]']);
        exit;
    }

    $content = strip_tags(trim((string) ($signal['content'] ?? '')));

    if ($visibility === 'scorched_earth') {
        relay_scorch_remote_direct($db, $normalized_from);

        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => '[ SCORCHED EARTH EXECUTED ]']);
        exit;
    }

    $is_global_purge = ($visibility === 'global_purge' || (isset($signal['action']) && $signal['action'] === 'global_purge'));
    if ($is_global_purge) {
        $purge_origin = strip_tags(trim((string) ($signal['origin_id'] ?? '')));
        $purge_content = strip_tags(trim((string) ($signal['content'] ?? '')));
        $deleted = false;

        if ($purge_origin !== '') {
            $stmt_check = $db->prepare("SELECT id FROM transmissions WHERE origin_id = :orig AND is_remote = 1");
            $stmt_check->execute([':orig' => $purge_origin]);
            if ($stmt_check->fetchColumn()) {
                $db->prepare("DELETE FROM transmissions WHERE origin_id = :orig AND is_remote = 1")->execute([':orig' => $purge_origin]);
                $deleted = true;
            }
        } elseif ($purge_content !== '') {
            $stmt_check = $db->prepare("SELECT id, origin_id FROM transmissions WHERE content = :content AND is_remote = 1");
            $stmt_check->execute([':content' => $purge_content]);
            $row = $stmt_check->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $purge_origin = $row['origin_id'];
                $db->prepare("DELETE FROM transmissions WHERE content = :content AND is_remote = 1")->execute([':content' => $purge_content]);
                $deleted = true;
            }
        }

        if ($deleted) {
            relay_fanout_followers($db, [
                'action' => 'global_purge',
                'visibility' => 'global_purge',
                'origin_id' => $purge_origin,
                'content' => $purge_content,
                'from_planet' => $my_planet_url,
                'sender_planet' => $my_planet_url,
            ]);
        }

        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => '[ GLOBAL PURGE EXECUTED & CASCADED ]']);
        exit;
    }

    if ($visibility === 'sonar_pulse') {
        $stmt_alert_check = $db->prepare("SELECT COUNT(*) FROM alerts WHERE type = 'sonar_pulse' AND from_planet = :url AND is_read = 0");
        $stmt_alert_check->execute([':url' => $normalized_from]);

        if ($stmt_alert_check->fetchColumn() == 0) {
            $stmt = $db->prepare("INSERT INTO alerts (type, from_planet, payload, is_read) VALUES ('sonar_pulse', :url, :payload, 0)");
            $stmt->execute([':url' => $normalized_from, ':payload' => $content]);
            sendTelegramAlert("📡 *TACTICAL SONAR DETECTED*\nIncoming ping from: `" . $normalized_from . "`\nPayload: `" . $content . "`");
        }

        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => '[ SONAR DOCKED ]']);
        exit;
    }

    if ($visibility === 'ack_receipt') {
        relay_ack_direct_messages($db, $normalized_from);

        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => '[ ACKNOWLEDGED ]']);
        exit;
    }

    if ($origin_id !== '') {
        $stmt_echo = $db->prepare("SELECT COUNT(*) FROM transmissions WHERE origin_id = :orig");
        $stmt_echo->execute([':orig' => $origin_id]);
        if ($stmt_echo->fetchColumn() > 0) {
            http_response_code(200);
            echo json_encode(['status' => 'success', 'message' => '[ ANTI-LOOP SHIELD ] Signal already exists. Echo chamber avoided.']);
            exit;
        }
    }

    if ($content === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Empty payload.']);
        exit;
    }

    $author = strip_tags(trim((string) ($signal['author_alias'] ?? 'UNKNOWN')));
    $formatted_author = $author . '@' . parse_url($normalized_from, PHP_URL_HOST);
    $expiry_date = $signal['expiry_date'] ?? null;
    $media_url = relay_sanitize_media_field($signal['media_url'] ?? null);

    $stmt_dup = $db->prepare("SELECT COUNT(*) FROM transmissions WHERE content = :content AND author_alias = :author AND timestamp >= datetime('now', '-5 minutes')");
    $stmt_dup->execute([':content' => $content, ':author' => $formatted_author]);
    if ($stmt_dup->fetchColumn() > 0) {
        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => '[ DUPLICATE REFLECTED ] Signal already exists.']);
        exit;
    }

    $stmt = $db->prepare("INSERT INTO transmissions (content, visibility, target_planet, is_remote, is_relay, origin_id, author_alias, expiry_date, media_url, sender_ip) VALUES (:content, :visibility, :target, 1, :is_relay, :origin_id, :author, :expiry, :media_url, :ip)");
    $stmt->execute([
        ':content' => $content,
        ':visibility' => $visibility,
        ':target' => $normalized_from,
        ':is_relay' => $is_relay,
        ':origin_id' => $origin_id !== '' ? $origin_id : null,
        ':author' => $formatted_author,
        ':expiry' => $expiry_date ? strip_tags((string) $expiry_date) : null,
        ':media_url' => $media_url,
        ':ip' => $sender_ip
    ]);

    if ($visibility === 'direct') {
        $stmt_alert_check = $db->prepare("SELECT COUNT(*) FROM alerts WHERE type = 'new_dm' AND from_planet = :url AND is_read = 0");
        $stmt_alert_check->execute([':url' => $normalized_from]);

        if ($stmt_alert_check->fetchColumn() == 0) {
            $stmt_alert = $db->prepare("INSERT INTO alerts (type, from_planet, is_read) VALUES ('new_dm', :url, 0)");
            $stmt_alert->execute([':url' => $normalized_from]);
            sendTelegramAlert("✉️ *INCOMING LASER LINK*\nEncrypted direct message received from: `" . $normalized_from . "`\nLogin to decrypt and read.");
        }
    }

    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'message' => '[ DOCKED ] Signal successfully landed at RELAY STATION.',
        'receipt_time' => date('Y-m-d H:i:s')
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Core Memory Malfunction.']);
}
