<?php
/**
 * Purpose: Check URL replace, encryption, retention, and SQL splitting without WordPress.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/lib.php';

$failed = 0;

function holdfast_test($name, $condition) {
    global $failed;
    if ($condition) {
        echo "ok  $name\n";
        return;
    }
    $failed++;
    echo "FAIL $name\n";
}

$same = holdfast_replace_text('s:14:"https://a.test";', 'https://a.test', 'https://a.test');
holdfast_test('unchanged when urls match', $same === 's:14:"https://a.test";');

$longer = holdfast_replace_text('s:14:"https://a.test";', 'https://a.test', 'https://bb.test');
holdfast_test('serialized length updated', $longer === 's:15:"https://bb.test";');

$nested = 'a:1:{s:3:"url";s:14:"https://a.test";}';
$nested_out = holdfast_replace_text($nested, 'https://a.test', 'https://bb.test');
holdfast_test('nested serialized length', $nested_out === 'a:1:{s:3:"url";s:15:"https://bb.test";}');

$escaped = 's:16:"https:\\/\\/a.test";';
$escaped_out = holdfast_replace_text($escaped, 'https://a.test', 'https://bb.test');
holdfast_test('json slash form', $escaped_out === 's:17:"https:\\/\\/bb.test";');

$plain = holdfast_replace_text("VALUES ('https://a.test')", 'https://a.test', 'https://bb.test');
holdfast_test('plain sql text', $plain === "VALUES ('https://bb.test')");

$split = holdfast_sql_next("INSERT INTO t VALUES ('a;b'); SELECT 1");
holdfast_test('sql keeps semicolon inside quotes', $split[0] === "INSERT INTO t VALUES ('a;b')");
holdfast_test('sql leaves the rest', trim($split[1]) === 'SELECT 1');
holdfast_test('drop is allowed', holdfast_sql_allowed('DROP TABLE `wp_posts`'));
holdfast_test('outfile is refused', !holdfast_sql_allowed("SELECT * INTO OUTFILE '/tmp/x'"));

$dir = __DIR__ . '/tmp';
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$src = $dir . '/plain.txt';
$enc = $dir . '/plain.enc';
$back = $dir . '/plain.out';
file_put_contents($src, 'holdfast secret row');
$enc_result = holdfast_encrypt_file($src, $enc, 'correct horse');
$dec_result = $enc_result === true ? holdfast_decrypt_file($enc, $back, 'correct horse') : $enc_result;
holdfast_test('encrypt round trip', $dec_result === true && file_get_contents($back) === 'holdfast secret row');
$bad = holdfast_decrypt_file($enc, $dir . '/bad.out', 'wrong passphrase');
holdfast_test('wrong passphrase fails', $bad !== true);

$now = 1_700_000_000;
$backups = array(
    array('id' => 'new', 'time' => $now - 100, 'parent_id' => '', 'incremental' => 0),
    array('id' => 'mid', 'time' => $now - 5000, 'parent_id' => '', 'incremental' => 0),
    array('id' => 'child', 'time' => $now - 200, 'parent_id' => 'old', 'incremental' => 1),
    array('id' => 'old', 'time' => $now - 90000, 'parent_id' => '', 'incremental' => 0),
);
$drop = holdfast_retention_plan($backups, array('mode' => 'count', 'count' => 2, 'daily_days' => 7, 'weekly_weeks' => 4), $now, array());
holdfast_test('count keeps parent of incremental', !in_array('old', $drop, true) && in_array('mid', $drop, true));

$signed = holdfast_s3_sign(
    'GET',
    'https://examplebucket.s3.amazonaws.com/test.txt',
    array('range' => 'bytes=0-9'),
    hash('sha256', ''),
    'us-east-1',
    'AKIAIOSFODNN7EXAMPLE',
    'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    '20130524T000000Z'
);
$again = holdfast_s3_sign(
    'GET',
    'https://examplebucket.s3.amazonaws.com/test.txt',
    array('range' => 'bytes=0-9'),
    hash('sha256', ''),
    'us-east-1',
    'AKIAIOSFODNN7EXAMPLE',
    'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    '20130524T000000Z'
);
holdfast_test('s3 signature stable', $signed['authorization'] === $again['authorization']);
holdfast_test('s3 signature shape', (bool) preg_match('/Signature=[a-f0-9]{64}/', $signed['authorization']));

if ($failed > 0) {
    echo "$failed failed\n";
    exit(1);
}
echo "all passed\n";
