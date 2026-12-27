<?php
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/station.php';
require_once __DIR__ . '/ssl_shield.php';
// ==========================================
// 🚀 RELAY STATION: STAR CHART UPDATER (V7.2)
// Equipped with The Symmetric Key Exchange Protocol
// ==========================================

relay_session_start();

// Only the Commander may reach this endpoint.
relay_require_auth(false);
// Creates a federation link and fires an outbound handshake. POST + CSRF only.
relay_require_post_and_csrf(false);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // [ V7.1 ] Advanced Sanitization
    $planet_url = filter_var(trim($_POST['planet_url'] ?? ''), FILTER_SANITIZE_URL);
    $handshake_token = trim($_POST['handshake_token'] ?? '');
    if ($handshake_token === '') {
        $handshake_token = bin2hex(random_bytes(16));
    }
    
    if (empty($planet_url)) {
        header("Location: ../console.php?error=empty_url");
        exit;
    }

    // SSRF gate. FILTER_SANITIZE_URL only strips characters; it does not make a
    // URL safe to fetch. This value becomes an outbound curl target, so it must
    // be HTTPS, a public address, and a standard port. The operator gets the
    // existing 'invalid_node' UX rather than a hard stop.
    if (relay_url_is_safe($planet_url) !== true) {
        header("Location: ../console.php?error=invalid_node");
        exit;
    }

    $planet_url = rtrim($planet_url, '/');
    if (strpos($planet_url, 'http') !== 0) { $planet_url = 'https://' . $planet_url; }

    require_once __DIR__ . '/db_connect.php';
    $my_planet_url = relay_local_planet_url($db);

    if (strtolower($planet_url) === strtolower($my_planet_url)) {
        header("Location: ../console.php?error=self_node");
        exit;
    }

    $ping_url = $planet_url . '/api_ping.php';
    
    $ch = relay_node_curl($ping_url);
    if (!$ch) {
        header("Location: ../console.php?error=invalid_node");
        exit;
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5); 
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_USERAGENT, 'RelayStation-Transmitter/7.2');
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $is_valid_node = false;
    $node_version = '1.0'; 
    
    if ($http_code == 200 && $response) {
        $data = json_decode($response, true);
        if (isset($data['software']) && $data['software'] === 'relay_station') {
            $is_valid_node = true;
            if (isset($data['version'])) { $node_version = $data['version']; }
        }
    }

    if (!$is_valid_node) {
        header("Location: ../console.php?error=invalid_node");
        exit;
    }

    $parsed_url = parse_url($planet_url);
    $domain_name = $parsed_url['host'] ?? 'UNKNOWN';
    $path = rtrim($parsed_url['path'] ?? '', '/');
    $alias_base = strip_tags($domain_name . $path);
    
    if (strpos($node_version, '3.') === 0) { $alias = $alias_base . ' [v3]'; } 
    elseif (strpos($node_version, '2.') === 0) { $alias = $alias_base . ' [v2]'; } 
    else { $alias = $alias_base; }

    try {
        // ==========================================
        // 🔑 [ V7.2 ] THE SYMMETRIC KEY EXCHANGE FIX
        // ==========================================
        $stmt_check = $db->prepare("SELECT handshake_token FROM followers WHERE planet_url = :url");
        $stmt_check->execute([':url' => $planet_url]);
        $existing_token = $stmt_check->fetchColumn();

        if (!empty($existing_token)) {
            $handshake_token = $existing_token;
        }

        // [ V7.2 ] Simpan Handshake Token tanpa mereset ID
        $stmt_check_foll = $db->prepare("SELECT id FROM following WHERE planet_url = :url");
        $stmt_check_foll->execute([':url' => $planet_url]);
        
        if ($stmt_check_foll->fetchColumn()) {
            $stmt = $db->prepare("UPDATE following SET alias = :alias, handshake_token = :token WHERE planet_url = :url");
        } else {
            $stmt = $db->prepare("INSERT INTO following (planet_url, alias, handshake_token) VALUES (:url, :alias, :token)");
        }
        $stmt->execute([ ':url' => $planet_url, ':alias' => $alias, ':token' => $handshake_token ]);

        // ==========================================
        // 🤝 [ THE HANDSHAKE PROTOCOL ]
        // ==========================================
        $handshake_url = $planet_url . '/api_handshake.php';
        $hs_payload = json_encode([
            'from_planet' => $my_planet_url,
            'handshake_token' => $handshake_token 
        ]);

        $ch_hs = relay_node_curl($handshake_url);
        if (!$ch_hs) {
            error_log('[RELAY] add_planet stored the follow but the handshake target was refused');
            header("Location: ../console.php?status=handshake_partial");
            exit;
        }
        curl_setopt($ch_hs, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_hs, CURLOPT_POST, true);
        curl_setopt($ch_hs, CURLOPT_POSTFIELDS, $hs_payload);
        curl_setopt($ch_hs, CURLOPT_USERAGENT, 'RelayStation-Transmitter/7.2');
        curl_setopt($ch_hs, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($hs_payload)
        ]);
        curl_setopt($ch_hs, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch_hs, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch_hs, CURLOPT_SSL_VERIFYHOST, 2);
        $hs_body = curl_exec($ch_hs);
        $hs_code = (int) curl_getinfo($ch_hs, CURLINFO_HTTP_CODE);
        curl_close($ch_hs);

        $handshake_ok = ($hs_code >= 200 && $hs_code < 300);

        // Bunker Mode holds inbound follows as alerts. Approving one must also
        // record the follower locally, because the handshake did not write it.
        $stmt_alert = $db->prepare("SELECT payload FROM alerts WHERE type = 'new_follower' AND from_planet = :url ORDER BY id DESC LIMIT 1");
        $stmt_alert->execute([':url' => $planet_url]);
        $held_token = $stmt_alert->fetchColumn();
        $follower_token = (is_string($held_token) && $held_token !== '') ? $held_token : $handshake_token;
        $stmt_f = $db->prepare("SELECT id FROM followers WHERE planet_url = :url");
        $stmt_f->execute([':url' => $planet_url]);
        if ($stmt_f->fetchColumn()) {
            $db->prepare("UPDATE followers SET handshake_token = :token WHERE planet_url = :url")
               ->execute([':token' => $follower_token, ':url' => $planet_url]);
        } elseif (is_string($held_token) && $held_token !== '') {
            $db->prepare("INSERT INTO followers (planet_url, handshake_token) VALUES (:url, :token)")
               ->execute([':url' => $planet_url, ':token' => $follower_token]);
        }

        if (!$handshake_ok) {
            error_log('[RELAY] add_planet stored the follow but the handshake was not accepted: HTTP ' . $hs_code);
            header("Location: ../console.php?status=handshake_partial");
            exit;
        }

        header("Location: ../console.php?status=node_locked");
        exit;

    } catch (PDOException $e) {
        error_log('[RELAY] add_planet failed: ' . $e->getMessage());
        die("<h3 style='color:red;'>[ SYSTEM ERROR ] Core Memory Malfunction.</h3>");
    }
} else {
    die("INVALID_PROTOCOL");
}