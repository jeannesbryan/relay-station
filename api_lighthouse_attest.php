<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once 'core/security.php';
require_once 'core/ssl_shield.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Use GET.']);
    exit;
}

$station_name = 'RELAY_STATION';
$station_bio = '';
$lighthouse_opt = '0';
$bunker_mode = '0';
$station_version = 'UNKNOWN';
$planet_url = '';

if (file_exists('version.json')) {
    $v_data = json_decode(file_get_contents('version.json'), true);
    if (isset($v_data['version'])) {
        $station_version = $v_data['version'];
    }
}

try {
    if (file_exists(getenv('RELAY_DB_FILE') ?: 'data/relay_core.sqlite')) {
        require_once 'core/db_connect.php';
        require_once 'core/station.php';

        $read = function ($key, $default = '') use ($db) {
            $stmt = $db->prepare("SELECT config_value FROM system_config WHERE config_key = ? ORDER BY rowid DESC LIMIT 1");
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            return ($value === false || $value === null) ? $default : (string) $value;
        };

        $station_name = $read('station_name', 'RELAY_STATION');
        $station_bio = $read('station_bio', '');
        $lighthouse_opt = $read('lighthouse_opt', '0');
        $bunker_mode = $read('bunker_mode', '0');
        $planet_url = relay_local_planet_url($db);
    }
} catch (Exception $e) {
    error_log('[RELAY] lighthouse attest failed: ' . $e->getMessage());
}

$listed = ($lighthouse_opt === '1' && $bunker_mode !== '1');

echo json_encode([
    'status' => 'online',
    'software' => 'relay_station',
    'listed' => $listed,
    'planet_url' => $planet_url,
    'station_name' => $listed ? $station_name : '',
    'station_bio' => $listed ? $station_bio : '',
    'version' => $station_version,
    'private_node' => ($bunker_mode === '1'),
]);
exit;
