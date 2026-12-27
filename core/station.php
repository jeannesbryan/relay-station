<?php
// ==========================================================================
// RELAY STATION 8.2.0 — SHARED STATION HELPERS
// ==========================================================================
// Local URL, media bookkeeping, garbage collection, follower fan-out and
// handshake token checks. Kept out of security.php so that file stays the
// place for session, CSRF, SSRF and upload policy.

if (defined('RELAY_STATION_LOADED')) {
    return;
}
define('RELAY_STATION_LOADED', true);

require_once __DIR__ . '/security.php';

/**
 * Constant-time handshake token compare. Empty stored tokens never match:
 * an empty token used to disable anti-spoofing entirely.
 */
function relay_token_equals($known, $given)
{
    if (!is_string($known) || $known === '' || !is_string($given) || $given === '') {
        return false;
    }
    return hash_equals($known, $given);
}

/**
 * The URL this node announces to the constellation.
 *
 * Prefer the stored local_planet_url so a Host header cannot rewrite the
 * node's identity. Fall back to the current request when nothing is stored.
 */
function relay_request_planet_url()
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '/';
    $dir = str_replace('\\', '/', dirname($script));
    // Scripts under /core/ announce the station root, not /core.
    if (substr($dir, -5) === '/core') {
        $dir = substr($dir, 0, -5);
    }
    if ($dir === '/' || $dir === '\\' || $dir === '.') {
        $dir = '';
    }
    return rtrim('https://' . $host . $dir, '/');
}

function relay_local_planet_url(PDO $db = null)
{
    if ($db instanceof PDO) {
        try {
            $stmt = $db->query("SELECT config_value FROM system_config WHERE config_key = 'local_planet_url' ORDER BY rowid DESC LIMIT 1");
            $stored = $stmt ? trim((string) $stmt->fetchColumn()) : '';
            if ($stored !== '') {
                return rtrim($stored, '/');
            }
        } catch (Exception $e) {
            // Fall through to the request URL.
        }
    }
    return relay_request_planet_url();
}

function relay_media_dir()
{
    $override = getenv('RELAY_MEDIA_DIR');
    if (is_string($override) && $override !== '') {
        return rtrim($override, '/');
    }
    return dirname(__DIR__) . '/media';
}

/**
 * True when a media URL is safe to store and render: HTTPS, no credentials.
 */
function relay_media_url_is_safe($url)
{
    if (!is_string($url) || $url === '') {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower($parts['scheme'] ?? '');
    if ($scheme !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $host = $parts['host'] ?? '';
    return $host !== '';
}

/**
 * Decode a stored media_url into a list of safe HTTPS URLs.
 *
 * @return string[]
 */
function relay_media_url_list($media_url)
{
    if ($media_url === null || $media_url === '') {
        return [];
    }
    $raw = (string) $media_url;
    $items = [];
    if (strpos($raw, '[') === 0) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $items = $decoded;
        }
    } else {
        $items = [$raw];
    }
    $safe = [];
    foreach ($items as $item) {
        if (is_string($item) && relay_media_url_is_safe($item)) {
            $safe[] = $item;
        }
    }
    return array_slice($safe, 0, 4);
}

/**
 * Filenames referenced by a media_url value, including JSON galleries.
 *
 * @return string[]
 */
function relay_media_filenames($media_url)
{
    $names = [];
    foreach (relay_media_url_list($media_url) as $url) {
        $base = basename(parse_url($url, PHP_URL_PATH) ?: $url);
        if ($base !== '' && $base !== '.' && $base !== '..') {
            $names[] = $base;
        }
    }
    // Local rows sometimes store a bare filename or a JSON array of local URLs
    // that failed the HTTPS check because they were written as relative paths.
    if (!$names && is_string($media_url) && $media_url !== '') {
        $raw = $media_url;
        if (strpos($raw, '[') === 0) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (!is_string($item)) {
                        continue;
                    }
                    $base = basename(parse_url($item, PHP_URL_PATH) ?: $item);
                    if ($base !== '' && $base !== '.' && $base !== '..') {
                        $names[] = $base;
                    }
                }
            }
        } else {
            $base = basename(parse_url($raw, PHP_URL_PATH) ?: $raw);
            if ($base !== '' && $base !== '.' && $base !== '..') {
                $names[] = $base;
            }
        }
    }
    return array_values(array_unique($names));
}

/**
 * Keep only HTTPS media URLs from an inbound payload.
 *
 * @param mixed $media
 * @return string|null
 */
function relay_sanitize_media_field($media)
{
    if (is_array($media)) {
        $safe = [];
        foreach ($media as $item) {
            if (is_string($item) && relay_media_url_is_safe($item)) {
                $safe[] = $item;
            }
        }
        $safe = array_slice($safe, 0, 4);
        if (!$safe) {
            return null;
        }
        return count($safe) === 1 ? $safe[0] : json_encode($safe, JSON_UNESCAPED_SLASHES);
    }
    if (is_string($media) && $media !== '') {
        if (strpos($media, '[') === 0) {
            $decoded = json_decode($media, true);
            return relay_sanitize_media_field(is_array($decoded) ? $decoded : []);
        }
        return relay_media_url_is_safe($media) ? $media : null;
    }
    return null;
}

function relay_new_origin_id()
{
    return bin2hex(random_bytes(16));
}

function relay_new_media_filename($prefix, $ext)
{
    $prefix = preg_replace('/[^a-z0-9_]/i', '', (string) $prefix) ?: 'sig_';
    $ext = preg_replace('/[^a-z0-9]/i', '', (string) $ext) ?: 'bin';
    return $prefix . bin2hex(random_bytes(16)) . '.' . $ext;
}

/**
 * Token this node should present when sending to $planet_url.
 *
 * Followers store the token they presented when they followed us; following
 * stores the token we use when we send to them. Prefer following, then
 * followers, so a relay to a follower still authenticates.
 */
function relay_peer_token(PDO $db, $planet_url)
{
    $planet_url = rtrim((string) $planet_url, '/');
    $stmt = $db->prepare("SELECT handshake_token FROM following WHERE planet_url = :url");
    $stmt->execute([':url' => $planet_url]);
    $token = $stmt->fetchColumn();
    if (is_string($token) && $token !== '') {
        return $token;
    }
    $stmt = $db->prepare("SELECT handshake_token FROM followers WHERE planet_url = :url");
    $stmt->execute([':url' => $planet_url]);
    $token = $stmt->fetchColumn();
    return (is_string($token) && $token !== '') ? $token : '';
}

/**
 * POST a JSON capsule to every follower, attaching the per-peer token.
 */
function relay_fanout_followers(PDO $db, array $payload, $timeout = 2)
{
    $followers = $db->query("SELECT planet_url FROM followers")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($followers as $follower_url) {
        $follower_url = rtrim((string) $follower_url, '/');
        $capsule = $payload;
        $capsule['handshake_token'] = relay_peer_token($db, $follower_url);
        if (!isset($capsule['from_planet']) && isset($capsule['sender_planet'])) {
            $capsule['from_planet'] = $capsule['sender_planet'];
        }
        $json = json_encode($capsule);
        $ch = relay_node_curl($follower_url . '/api_inbox.php');
        if (!$ch) {
            continue;
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($json),
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int) $timeout);
        @curl_exec($ch);
        @curl_close($ch);
    }
}

function relay_curl_multi_wait($mh, &$running)
{
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $status === CURLM_OK);
}

/**
 * Expire ghost transmissions, drop stale remote public posts, and delete
 * media files that no remaining row references.
 */
function relay_gc_run(PDO $db)
{
    $media_dir = relay_media_dir();

    try {
        $stmt_ghost = $db->query("SELECT media_url FROM transmissions WHERE expiry_date IS NOT NULL AND expiry_date <= CURRENT_TIMESTAMP AND media_url IS NOT NULL");
        $expired_ghosts = $stmt_ghost ? $stmt_ghost->fetchAll(PDO::FETCH_COLUMN) : [];
        foreach ($expired_ghosts as $ghost_media) {
            foreach (relay_media_filenames($ghost_media) as $name) {
                $path = $media_dir . '/' . $name;
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        $db->exec("DELETE FROM transmissions WHERE expiry_date IS NOT NULL AND expiry_date <= CURRENT_TIMESTAMP");

        $media_files = is_dir($media_dir) ? glob($media_dir . '/*') : [];
        if ($media_files) {
            $active_media = $db->query("SELECT media_url FROM transmissions WHERE media_url IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
            $active_filenames = [];
            foreach ($active_media as $media_url) {
                foreach (relay_media_filenames($media_url) as $name) {
                    $active_filenames[$name] = true;
                }
            }
            $protected = ['.htaccess' => true, 'index.php' => true, 'index.html' => true, 'robots.txt' => true];
            foreach ($media_files as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $orphan = basename($file);
                if (isset($protected[$orphan]) || isset($active_filenames[$orphan])) {
                    continue;
                }
                @unlink($file);
            }
        }

        $db->exec("DELETE FROM transmissions WHERE visibility = 'public' AND is_remote = 1 AND timestamp <= datetime('now', '-30 days')");
    } catch (Exception $e) {
        error_log('[RELAY] garbage collector failed: ' . $e->getMessage());
    }
}

/**
 * Consistent SQLite backup: checkpoint WAL, then copy the main file.
 *
 * @return string|false path to a temp file the caller must unlink
 */
function relay_sqlite_backup_copy($db_file)
{
    if (!is_file($db_file)) {
        return false;
    }
    try {
        $pdo = new PDO('sqlite:' . $db_file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');
        $pdo = null;
    } catch (Exception $e) {
        error_log('[RELAY] wal checkpoint failed: ' . $e->getMessage());
    }
    $tmp = sys_get_temp_dir() . '/relay_escape_' . bin2hex(random_bytes(8)) . '.sqlite';
    if (!@copy($db_file, $tmp)) {
        return false;
    }
    return $tmp;
}

/**
 * Ask a claimed node to confirm it currently holds $token for us.
 * Used before a handshake is allowed to rotate a mutual token.
 */
function relay_handshake_confirm($from_planet, $my_planet_url, $token)
{
    $url = rtrim($from_planet, '/') . '/api_handshake.php';
    $payload = json_encode([
        'action' => 'confirm_token',
        'from_planet' => $my_planet_url,
        'handshake_token' => $token,
    ]);
    $ch = relay_node_curl($url);
    if (!$ch) {
        return false;
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Content-Length: ' . strlen($payload),
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300 || !is_string($body)) {
        return false;
    }
    $data = json_decode($body, true);
    return is_array($data) && (($data['status'] ?? '') === 'success');
}

/**
 * Local transmission id for an inbound resonance.
 *
 * Prefer origin_id, which is the author's DNA. The legacy post_id is only
 * honoured when origin_id is absent AND the row is local, so a receiver-local
 * copy id cannot land on the wrong post.
 */
function relay_resonance_local_id(PDO $db, $origin_id, $legacy_id = 0)
{
    $origin_id = trim((string) $origin_id);
    if ($origin_id !== '') {
        $stmt = $db->prepare("SELECT id FROM transmissions WHERE origin_id = :orig AND is_remote = 0 LIMIT 1");
        $stmt->execute([':orig' => $origin_id]);
        return (int) $stmt->fetchColumn();
    }

    $legacy_id = (int) $legacy_id;
    if ($legacy_id <= 0) {
        return 0;
    }
    $stmt = $db->prepare("SELECT is_remote FROM transmissions WHERE id = :pid");
    $stmt->execute([':pid' => $legacy_id]);
    $is_remote = $stmt->fetchColumn();
    if ($is_remote !== false && (int) $is_remote === 0) {
        return $legacy_id;
    }
    return 0;
}

/** Mark local Direct messages addressed to $peer_url as read. */
function relay_ack_direct_messages(PDO $db, $peer_url)
{
    $peer_url = rtrim((string) $peer_url, '/');
    $stmt = $db->prepare("UPDATE transmissions SET status = 'read' WHERE is_remote = 0 AND visibility = 'direct' AND (target_planet = :url OR target_planet = :urlslash)");
    $stmt->execute([':url' => $peer_url, ':urlslash' => $peer_url . '/']);
}

/**
 * Wipe inbound Direct messages from $from_url, including their media files.
 */
function relay_scorch_remote_direct(PDO $db, $from_url)
{
    $from_url = rtrim((string) $from_url, '/');
    $host = parse_url($from_url, PHP_URL_HOST) ?: '';
    $stmt_media = $db->prepare("SELECT media_url FROM transmissions WHERE is_remote = 1 AND visibility = 'direct' AND (author_alias LIKE :suffix OR target_planet = :from)");
    $stmt_media->execute([':suffix' => '%@' . $host, ':from' => $from_url]);
    foreach ($stmt_media->fetchAll(PDO::FETCH_COLUMN) as $media_url) {
        foreach (relay_media_filenames($media_url) as $name) {
            $path = relay_media_dir() . '/' . $name;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
    $stmt_del = $db->prepare("DELETE FROM transmissions WHERE is_remote = 1 AND visibility = 'direct' AND (author_alias LIKE :suffix OR target_planet = :from)");
    $stmt_del->execute([':suffix' => '%@' . $host, ':from' => $from_url]);
}

function relay_peer_is_relay_station($planet_url)
{
    $ping = relay_http_get(rtrim($planet_url, '/') . '/api_ping.php', 5);
    if (empty($ping['ok']) || !is_string($ping['body'])) {
        return false;
    }
    $data = json_decode($ping['body'], true);
    return is_array($data) && (($data['software'] ?? '') === 'relay_station');
}
