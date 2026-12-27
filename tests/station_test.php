<?php
// Shared station helpers: media filenames, token compare, URL allowlist.
//
// Run: php tests/station_test.php

require_once dirname(__DIR__) . '/core/station.php';

$pass = 0; $fail = 0;
function check($label, $cond, $extra = '')
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($extra !== '' ? "   [$extra]" : '') . "\n"; }
}

echo "==================================================================\n";
echo " station helpers\n";
echo "==================================================================\n";

$single = 'https://node.example/media/sig_aaa.webp';
$gallery = json_encode([
    'https://node.example/media/sig_aaa.webp',
    'https://node.example/media/sig_bbb.webp',
], JSON_UNESCAPED_SLASHES);

$one = relay_media_filenames($single);
check('a single media URL yields its filename', $one === ['sig_aaa.webp'], implode(',', $one));

$many = relay_media_filenames($gallery);
sort($many);
check('a JSON gallery yields every filename', $many === ['sig_aaa.webp', 'sig_bbb.webp'], implode(',', $many));

check('empty stored token never matches', relay_token_equals('', 'abc') === false);
check('matching tokens succeed', relay_token_equals('secret-token', 'secret-token') === true);
check('different tokens fail', relay_token_equals('secret-token', 'other-token') === false);

check('https media is accepted', relay_media_url_is_safe('https://peer.example/media/a.webp') === true);
check('javascript media is refused', relay_media_url_is_safe('javascript:alert(1)') === false);
check('http media is refused', relay_media_url_is_safe('http://peer.example/media/a.webp') === false);

$san = relay_sanitize_media_field(['javascript:alert(1)', 'https://peer.example/a.webp']);
check('sanitize drops unsafe gallery entries', $san === 'https://peer.example/a.webp', (string) $san);

$media = sys_get_temp_dir() . '/relay_gc_media_' . getmypid();
@mkdir($media, 0777, true);
putenv('RELAY_MEDIA_DIR=' . $media);
file_put_contents($media . '/sig_aaa.webp', 'a');
file_put_contents($media . '/sig_bbb.webp', 'b');
file_put_contents($media . '/orphan.webp', 'c');

$dbFile = sys_get_temp_dir() . '/relay_gc_' . getmypid() . '.sqlite';
@unlink($dbFile);
$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE transmissions (id INTEGER PRIMARY KEY, content TEXT, media_url TEXT, expiry_date DATETIME, visibility TEXT, is_remote INTEGER, origin_id TEXT, author_alias TEXT, target_planet TEXT, status TEXT DEFAULT 'sent', timestamp DATETIME DEFAULT CURRENT_TIMESTAMP)");
$ins = $db->prepare("INSERT INTO transmissions (media_url, visibility, is_remote) VALUES (?, 'public', 0)");
$ins->execute([$gallery]);

relay_gc_run($db);
check('gallery file aaa survives GC', is_file($media . '/sig_aaa.webp'));
check('gallery file bbb survives GC', is_file($media . '/sig_bbb.webp'));
check('unreferenced file is removed', !is_file($media . '/orphan.webp'));

$db->exec("CREATE TABLE following (planet_url TEXT, handshake_token TEXT)");
$db->exec("CREATE TABLE followers (planet_url TEXT, handshake_token TEXT)");
$db->prepare("INSERT INTO following (planet_url, handshake_token) VALUES (?, ?)")->execute(['https://ally.example', 'follow-token']);
$db->prepare("INSERT INTO followers (planet_url, handshake_token) VALUES (?, ?)")->execute(['https://fan.example', 'fan-token']);
check('peer token prefers the following row', relay_peer_token($db, 'https://ally.example') === 'follow-token');
check('peer token falls back to the follower row', relay_peer_token($db, 'https://fan.example') === 'fan-token');
check('unknown peer has an empty token', relay_peer_token($db, 'https://nobody.example') === '');

$db->exec("DELETE FROM transmissions");
$db->exec("INSERT INTO transmissions (id, content, media_url, visibility, is_remote, origin_id, author_alias, target_planet, status)
           VALUES (1, 'mine', NULL, 'public', 0, 'dna-author', 'LOCAL_COMMAND', NULL, 'sent')");
$db->exec("INSERT INTO transmissions (id, content, media_url, visibility, is_remote, origin_id, author_alias, target_planet, status)
           VALUES (9, 'copy', NULL, 'public', 1, 'dna-author', 'THEM@peer.example', 'https://peer.example', 'sent')");
check('resonance finds the local row by origin_id', relay_resonance_local_id($db, 'dna-author', 9) === 1);
check('legacy resonance ignores a remote copy id', relay_resonance_local_id($db, '', 9) === 0);
check('legacy resonance accepts a local id when origin_id is absent', relay_resonance_local_id($db, '', 1) === 1);

$db->exec("INSERT INTO transmissions (content, media_url, visibility, is_remote, origin_id, author_alias, target_planet, status)
           VALUES ('cipher', NULL, 'direct', 0, 'dm-1', 'LOCAL_COMMAND', 'https://peer.example', 'sent')");
relay_ack_direct_messages($db, 'https://peer.example');
$acked = $db->query("SELECT status FROM transmissions WHERE origin_id = 'dm-1'")->fetchColumn();
check('ACK marks local DMs addressed to that peer as read', $acked === 'read', (string) $acked);

file_put_contents($media . '/dm_aaa.webp', 'dm');
$db->exec("INSERT INTO transmissions (content, media_url, visibility, is_remote, origin_id, author_alias, target_planet, status)
           VALUES ('remote-dm', 'https://peer.example/media/dm_aaa.webp', 'direct', 1, 'dm-2', 'LOCAL_COMMAND@peer.example', 'https://peer.example', 'sent')");
relay_scorch_remote_direct($db, 'https://peer.example');
$left = (int) $db->query("SELECT COUNT(*) FROM transmissions WHERE visibility = 'direct' AND is_remote = 1")->fetchColumn();
check('Scorched Earth deletes inbound DMs from that peer', $left === 0, (string) $left);
check('Scorched Earth deletes the inbound DM media', !is_file($media . '/dm_aaa.webp'));

foreach (glob($media . '/*') ?: [] as $f) { @unlink($f); }
@rmdir($media);
@unlink($dbFile);

echo "\n==================================================================\n";
printf(" RESULT: %d passed, %d failed\n", $pass, $fail);
echo "==================================================================\n";
exit($fail === 0 ? 0 : 1);
