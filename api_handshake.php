<?php
require_once 'core/security.php';
require_once 'core/station.php';
require_once 'core/ssl_shield.php';
// ==========================================
// RELAY STATION: HANDSHAKE PROTOCOL (V8.2)
// ==========================================

header('Content-Type: application/json');
date_default_timezone_set('UTC');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Invalid method. Use POST.']);
    exit;
}

$raw_payload = file_get_contents('php://input');
$data = json_decode($raw_payload, true);

if (!is_array($data) || empty($data['from_planet'])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Missing from_planet coordinates.']);
    exit;
}

$from_planet = trim((string) $data['from_planet']);
$handshake_token = trim((string) ($data['handshake_token'] ?? ''));
$action = trim((string) ($data['action'] ?? ''));

require_once 'core/db_connect.php';
require_once 'core/telegram.php';

try {
    $from_planet = rtrim($from_planet, '/');
    if (strpos($from_planet, 'http') !== 0) {
        $from_planet = 'https://' . $from_planet;
    }

    if (!relay_rate_limit($db, 'handshake:' . relay_client_ip(), 10, 300)) {
        http_response_code(429);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Handshake rate limit exceeded.']);
        exit;
    }

    if (relay_url_is_safe($from_planet) !== true) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Invalid origin coordinates.']);
        exit;
    }

    $my_planet_url = relay_local_planet_url($db);

    // Peer asks us to confirm we currently hold this token for them.
    if ($action === 'confirm_token') {
        $stmt = $db->prepare("SELECT handshake_token FROM following WHERE planet_url = :url");
        $stmt->execute([':url' => $from_planet]);
        $known = (string) $stmt->fetchColumn();
        if (relay_token_equals($known, $handshake_token)) {
            echo json_encode(['status' => 'success', 'message' => 'Token confirmed.']);
        } else {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Token not confirmed.']);
        }
        exit;
    }

    if ($handshake_token === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Handshake token required.']);
        exit;
    }

    if (!relay_peer_is_relay_station($from_planet)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] Origin did not identify as a Relay Station.']);
        exit;
    }

    // Ping only proves the URL is a live Relay Station. Ownership of that URL
    // is proved by asking the claimed node whether it currently holds this
    // token for us in its following table. add_planet writes that row before
    // it fires the handshake, so a genuine follow confirms.
    if (!relay_handshake_confirm($from_planet, $my_planet_url, $handshake_token)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => '[ SHIELD REFLECTED ] The claimed node did not confirm this handshake token.']);
        exit;
    }

    $stmt_bunker = $db->query("SELECT config_value FROM system_config WHERE config_key = 'bunker_mode' ORDER BY rowid DESC LIMIT 1");
    $bunker_mode = $stmt_bunker ? (string) $stmt_bunker->fetchColumn() : '0';

    $stmt_existing = $db->prepare("SELECT handshake_token FROM followers WHERE planet_url = :url");
    $stmt_existing->execute([':url' => $from_planet]);
    $existing_follower_token = $stmt_existing->fetchColumn();
    $already_follower = ($existing_follower_token !== false);

    if ($bunker_mode === '1' && !$already_follower) {
        $stmt_alert_check = $db->prepare("SELECT COUNT(*) FROM alerts WHERE type = 'new_follower' AND from_planet = :url AND is_read = 0");
        $stmt_alert_check->execute([':url' => $from_planet]);
        if ($stmt_alert_check->fetchColumn() == 0) {
            $stmt = $db->prepare("INSERT INTO alerts (type, from_planet, payload, is_read) VALUES ('new_follower', :url, :payload, 0)");
            $stmt->execute([':url' => $from_planet, ':payload' => $handshake_token]);
            sendTelegramAlert("🤝 *NEW FOLLOWER DETECTED*\nStation `" . $from_planet . "` has locked onto your coordinates.\nBunker Mode is holding the request for manual approval.");
        }
        echo json_encode(['status' => 'success', 'message' => 'Handshake held for manual approval.']);
        exit;
    }

    if ($already_follower) {
        $stmt_upd = $db->prepare("UPDATE followers SET handshake_token = :token WHERE planet_url = :url");
        $stmt_upd->execute([':token' => $handshake_token, ':url' => $from_planet]);
    } else {
        $stmt_ins = $db->prepare("INSERT INTO followers (planet_url, handshake_token) VALUES (:url, :token)");
        $stmt_ins->execute([':url' => $from_planet, ':token' => $handshake_token]);
    }

    $stmt_following = $db->prepare("SELECT handshake_token FROM following WHERE planet_url = :url");
    $stmt_following->execute([':url' => $from_planet]);
    $following_token = $stmt_following->fetchColumn();

    if ($following_token !== false) {
        $stmt_upd_following = $db->prepare("UPDATE following SET handshake_token = :token WHERE planet_url = :url");
        $stmt_upd_following->execute([':token' => $handshake_token, ':url' => $from_planet]);

        echo json_encode(['status' => 'success', 'message' => 'Already mutuals. Symmetric Token enforced and secured.']);
        exit;
    }

    $stmt_alert_check = $db->prepare("SELECT COUNT(*) FROM alerts WHERE type = 'new_follower' AND from_planet = :url AND is_read = 0");
    $stmt_alert_check->execute([':url' => $from_planet]);

    if ($stmt_alert_check->fetchColumn() == 0) {
        $stmt = $db->prepare("INSERT INTO alerts (type, from_planet, payload, is_read) VALUES ('new_follower', :url, :payload, 0)");
        $stmt->execute([':url' => $from_planet, ':payload' => $handshake_token]);
        sendTelegramAlert("🤝 *NEW FOLLOWER DETECTED*\nStation `" . $from_planet . "` has locked onto your coordinates.\nLogin to follow back.");
    }

    http_response_code(200);
    echo json_encode(['status' => 'success', 'message' => 'Handshake received and token secured.']);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Core Memory database error.']);
}
