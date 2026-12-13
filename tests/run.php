<?php
/**
 * Purpose: Check URL replace, encryption, retention, and SQL splitting without WordPress.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-12
 * Version: 1.4.19
 */

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/lib.php';
require dirname(__DIR__) . '/includes/class-migrate.php';

$failed = 0;

function vault_warp_test($name, $condition) {
    global $failed;
    if ($condition) {
        echo "ok  $name\n";
        return;
    }
    $failed++;
    echo "FAIL $name\n";
}

$same = vault_warp_replace_text('s:14:"https://a.test";', 'https://a.test', 'https://a.test');
vault_warp_test('unchanged when urls match', $same === 's:14:"https://a.test";');

$longer = vault_warp_replace_text('s:14:"https://a.test";', 'https://a.test', 'https://bb.test');
vault_warp_test('serialized length updated', $longer === 's:15:"https://bb.test";');

$nested = 'a:1:{s:3:"url";s:14:"https://a.test";}';
$nested_out = vault_warp_replace_text($nested, 'https://a.test', 'https://bb.test');
vault_warp_test('nested serialized length', $nested_out === 'a:1:{s:3:"url";s:15:"https://bb.test";}');

$escaped = 's:16:"https:\\/\\/a.test";';
$escaped_out = vault_warp_replace_text($escaped, 'https://a.test', 'https://bb.test');
vault_warp_test('json slash form', $escaped_out === 's:17:"https:\\/\\/bb.test";');

$plain = vault_warp_replace_text("VALUES ('https://a.test')", 'https://a.test', 'https://bb.test');
vault_warp_test('plain sql text', $plain === "VALUES ('https://bb.test')");

$split = vault_warp_sql_next("INSERT INTO t VALUES ('a;b'); SELECT 1");
vault_warp_test('sql keeps semicolon inside quotes', $split[0] === "INSERT INTO t VALUES ('a;b')");
vault_warp_test('sql leaves the rest', trim($split[1]) === 'SELECT 1');
$commented = vault_warp_sql_next("INSERT INTO t VALUES ('a') -- hidden ;\n; SELECT 1");
vault_warp_test('semicolon inside a line comment is not the end', $commented[0] === "INSERT INTO t VALUES ('a') -- hidden ;" && trim($commented[1]) === 'SELECT 1');
$blocked = vault_warp_sql_next("INSERT INTO t VALUES ('a' /* ; ' */ ); SELECT 1");
vault_warp_test('semicolon inside a block comment is not the end', $blocked[0] === "INSERT INTO t VALUES ('a' /* ; ' */ )");
vault_warp_test('unclosed block comment waits', vault_warp_sql_next('INSERT INTO t VALUES (1) /* still open')[0] === null);
vault_warp_test('drop is allowed', vault_warp_sql_allowed('DROP TABLE `wp_posts`'));
vault_warp_test('outfile is refused', !vault_warp_sql_allowed("SELECT * INTO OUTFILE '/tmp/x'"));
vault_warp_test('dump header set allowed', vault_warp_sql_allowed('SET foreign_key_checks = 0;') && vault_warp_sql_allowed('SET NAMES utf8mb4;'));
vault_warp_test('create table allowed', vault_warp_sql_allowed("CREATE TABLE `wp_posts` (\n  `ID` bigint(20) NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'wp_'));
vault_warp_test('insert allowed', vault_warp_sql_allowed("INSERT INTO `wp_options` (`option_id`,`option_name`) VALUES ('1','x; DROP DATABASE y')", 'wp_'));
vault_warp_test('other prefix refused', !vault_warp_sql_allowed('DROP TABLE IF EXISTS `other_users`', 'wp_'));
vault_warp_test('prefix from core table', vault_warp_prefix_from_table('abc_posts') === 'abc_');
$retarget = vault_warp_sql_retarget("INSERT INTO `abc_options` (`option_name`,`option_value`) VALUES ('abc_user_roles','s:14:\"abc_user_roles\";')", 'abc_', 'wp_');
vault_warp_test('prefix rewrite table and role key', $retarget === "INSERT INTO `wp_options` (`option_name`,`option_value`) VALUES ('wp_user_roles','s:13:\"wp_user_roles\";')");
vault_warp_test('prefix rewrite leaves other text', vault_warp_sql_retarget("INSERT INTO `abc_posts` (`post_content`) VALUES ('see abc_posts')", 'abc_', 'wp_') === "INSERT INTO `wp_posts` (`post_content`) VALUES ('see abc_posts')");
vault_warp_test('rewritten drop is allowed', vault_warp_sql_allowed(vault_warp_sql_retarget('DROP TABLE IF EXISTS `abc_users`', 'abc_', 'wp_'), 'wp_'));
vault_warp_test('drop database refused', !vault_warp_sql_allowed('DROP DATABASE wordpress'));
vault_warp_test('set global refused', !vault_warp_sql_allowed('SET GLOBAL general_log = 1'));
vault_warp_test('alter user refused', !vault_warp_sql_allowed("ALTER USER 'root'@'%' IDENTIFIED BY 'x'"));
vault_warp_test('trigger refused', !vault_warp_sql_allowed('CREATE TRIGGER t BEFORE INSERT ON `wp_users` FOR EACH ROW SET @x = 1'));
vault_warp_test('definer view refused', !vault_warp_sql_allowed('CREATE DEFINER=`root`@`%` VIEW `wp_v` AS SELECT 1'));
vault_warp_test('insert select refused', !vault_warp_sql_allowed('INSERT INTO `wp_x` SELECT * FROM mysql.user'));
vault_warp_test('federated refused', !vault_warp_sql_allowed('CREATE TABLE `wp_f` (`a` int) ENGINE=FEDERATED CONNECTION=\'mysql://u@h/db/t\''));
vault_warp_test('insert function refused', !vault_warp_sql_allowed("INSERT INTO `wp_options` (`option_name`) VALUES (LOAD_FILE('/etc/passwd'))", 'wp_'));
vault_warp_test('insert on duplicate refused', !vault_warp_sql_allowed("INSERT INTO `wp_options` (`option_name`) VALUES ('a') ON DUPLICATE KEY UPDATE option_name = 'b'", 'wp_'));
vault_warp_test('insert subquery refused', !vault_warp_sql_allowed('INSERT INTO `wp_x` (`a`) VALUES ((SELECT 1))', 'wp_'));
vault_warp_test('insert literals allowed', vault_warp_sql_allowed("INSERT INTO `wp_options` (`a`,`b`,`c`) VALUES ('it\\'s', NULL, -2, 0x1F)", 'wp_'));
vault_warp_test('commented keyword still refused', !vault_warp_sql_allowed('CREATE TABLE `wp_f` (`a` int) DATA/**/DIRECTORY = \'/tmp\''));
vault_warp_test('executable comment refused', !vault_warp_sql_allowed('INSERT INTO `wp_options` (`a`) VALUES (\'a\') /*!50000 UNION SELECT 1 */'));
vault_warp_test('create as select with options refused', !vault_warp_sql_allowed('CREATE TABLE `wp_v` (`a` int) ENGINE=InnoDB AS SELECT 1'));
vault_warp_test('select inside a quoted comment is allowed', vault_warp_sql_allowed("CREATE TABLE `wp_posts` (`note` text COMMENT 'select this') ENGINE=InnoDB", 'wp_'));
vault_warp_test('entry name dot segment refused', !vault_warp_safe_entry_name('plugins/./../x.php') && !vault_warp_safe_entry_name('a/..\\..\\b'));
vault_warp_test('entry name normal allowed', vault_warp_safe_entry_name('uploads/2026/06/logo.png'));

$dir = __DIR__ . '/tmp';
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$src = $dir . '/plain.txt';
$enc = $dir . '/plain.enc';
$back = $dir . '/plain.out';
file_put_contents($src, 'vault warp secret row');
$enc_result = vault_warp_encrypt_file($src, $enc, 'correct horse');
$dec_result = $enc_result === true ? vault_warp_decrypt_file($enc, $back, 'correct horse') : $enc_result;
vault_warp_test('encrypt round trip', $dec_result === true && file_get_contents($back) === 'vault warp secret row');
$bad_path = $dir . '/bad.out';
$bad = vault_warp_decrypt_file($enc, $bad_path, 'wrong passphrase');
vault_warp_test('wrong passphrase fails', $bad !== true && !is_file($bad_path));
$cut = $dir . '/cut.enc';
file_put_contents($cut, substr((string) file_get_contents($enc), 0, 40));
$cut_out = $dir . '/cut.out';
$cut_result = vault_warp_decrypt_file($cut, $cut_out, 'correct horse');
vault_warp_test('truncated decrypt leaves nothing', $cut_result !== true && !is_file($cut_out));
vault_warp_test('decrypt output is private', (fileperms($back) & 0777) === 0600);
$hfenc1 = base64_decode('SEZFTkMxCjCk/UVyrv0s5rflB6zGSPYAEAAADTz8rv7pqQESUfIQAAAAFVwZq95eXxABfaPRSJXOlshr6+XB4ynQmLVkhxd06HmXAgMeiDI=');
file_put_contents($dir . '/old.enc', $hfenc1);
$old_out = $dir . '/old.out';
$old = vault_warp_decrypt_file($dir . '/old.enc', $old_out, 'correct horse');
vault_warp_test('hfenc1 still decrypts', $old === true && file_get_contents($old_out) === 'vault warp secret row');
file_put_contents($dir . '/extra.enc', file_get_contents($enc) . 'x');
$extra_out = $dir . '/extra.out';
$extra = vault_warp_decrypt_file($dir . '/extra.enc', $extra_out, 'correct horse');
vault_warp_test('bytes after the final chunk fail', $extra !== true && !is_file($extra_out));
vault_warp_test('public url rejects userinfo and odd ports', !vault_warp_public_https_url('https://user:pass@example.com/a') && !vault_warp_public_https_url('https://example.com:8443/a'));
vault_warp_test('bundle cap small zip', vault_warp_bundle_byte_cap(100, 8589934592) === 1048576);
vault_warp_test('bundle cap ratio', vault_warp_bundle_byte_cap(1000000, 8589934592) === 50000000);
vault_warp_test('bundle cap absolute', vault_warp_bundle_byte_cap(500000000, 8589934592) === 8589934592);
vault_warp_test('bundle cap tiny absolute', vault_warp_bundle_byte_cap(100, 10) === 10);

$now = strtotime('2026-06-15 12:00:00 UTC');
$stamp = function ($text) {
    return strtotime($text . ' UTC');
};
$backups = array(
    array('id' => 'today-late', 'time' => $stamp('2026-06-15 09:00:00'), 'parent_id' => ''),
    array('id' => 'today-early', 'time' => $stamp('2026-06-15 01:00:00'), 'parent_id' => ''),
    array('id' => 'week-new', 'time' => $stamp('2026-06-05 12:00:00'), 'parent_id' => ''),
    array('id' => 'week-old', 'time' => $stamp('2026-06-04 12:00:00'), 'parent_id' => ''),
    array('id' => 'month-new', 'time' => $stamp('2026-05-06 12:00:00'), 'parent_id' => ''),
    array('id' => 'month-old', 'time' => $stamp('2026-05-01 12:00:00'), 'parent_id' => ''),
    array('id' => 'year-new', 'time' => $stamp('2025-08-01 12:00:00'), 'parent_id' => ''),
    array('id' => 'year-old', 'time' => $stamp('2025-02-01 12:00:00'), 'parent_id' => ''),
    array('id' => 'child', 'time' => $stamp('2026-06-15 08:00:00'), 'parent_id' => 'ancient'),
    array('id' => 'ancient', 'time' => $stamp('2020-01-01 12:00:00'), 'parent_id' => ''),
);
$rules = array('daily' => 7, 'weekly' => 4, 'monthly' => 3, 'yearly' => 2, 'timezone' => 'UTC');
$drop = vault_warp_retention_plan($backups, $rules, $now, array());
vault_warp_test('gfs keeps both backups from today', !in_array('today-late', $drop, true) && !in_array('today-early', $drop, true));
vault_warp_test('gfs keeps the newest of the week', !in_array('week-new', $drop, true) && in_array('week-old', $drop, true));
vault_warp_test('gfs keeps the newest of the month', !in_array('month-new', $drop, true) && in_array('month-old', $drop, true));
vault_warp_test('gfs keeps the newest of the year', !in_array('year-new', $drop, true) && in_array('year-old', $drop, true));
vault_warp_test('gfs keeps parent of incremental', !in_array('ancient', $drop, true));

$signed = vault_warp_s3_sign(
    'GET',
    'https://examplebucket.s3.amazonaws.com/test.txt',
    array('range' => 'bytes=0-9'),
    hash('sha256', ''),
    'us-east-1',
    'AKIAIOSFODNN7EXAMPLE',
    'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    '20130524T000000Z'
);
$again = vault_warp_s3_sign(
    'GET',
    'https://examplebucket.s3.amazonaws.com/test.txt',
    array('range' => 'bytes=0-9'),
    hash('sha256', ''),
    'us-east-1',
    'AKIAIOSFODNN7EXAMPLE',
    'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    '20130524T000000Z'
);
vault_warp_test('s3 signature stable', $signed['authorization'] === $again['authorization']);
vault_warp_test('s3 signature shape', (bool) preg_match('/Signature=[a-f0-9]{64}/', $signed['authorization']));

$imported = Vault_Warp_Migrate::map(array(
    'updraft_interval' => 'monthly',
    'updraft_interval_database' => 'monthly',
    'updraft_retain' => '2',
    'updraft_retain_db' => '2',
    'updraft_delete_local' => '1',
    'updraft_email' => 'doug@yesitsmedoug.com',
    'updraft_service' => 'ftp',
    'updraft_ftp' => array(
        'settings' => array(
            'one' => array(
                'host' => '10.250.0.14',
                'user' => 'wpbackups',
                'pass' => 'secret-pass',
                'path' => '/WPBACKUPS/yesitsmedoug.com/',
                'instance_enabled' => '1',
            ),
        ),
    ),
    'updraft_include_plugins' => '0',
));
vault_warp_test('updraft schedule monthly', $imported['settings']['schedule'] === 'monthly');
vault_warp_test('updraft keeps two copies', $imported['settings']['retention_daily'] === 2 && $imported['settings']['remote_retention_daily'] === 2);
vault_warp_test('updraft ftp folder', $imported['settings']['ftp_host'] === '10.250.0.14' && $imported['settings']['ftp_path'] === '/WPBACKUPS/yesitsmedoug.com/');
vault_warp_test('updraft drops local copy', $imported['settings']['keep_local'] === 0 && $imported['settings']['destinations'] === array('ftp'));
$shorter = Vault_Warp_Migrate::map(array(
    'updraft_interval' => 'hourly',
    'updraft_interval_database' => 'daily',
    'updraft_service' => 's3,backblaze',
    'updraft_s3' => array(
        'settings' => array(
            'one' => array(
                'accesskey' => 'AKIA',
                'secretkey' => 'secret',
                'path' => 'bucket/prefix',
                'instance_enabled' => '1',
            ),
        ),
    ),
));
vault_warp_test('updraft shorter schedule', $shorter['settings']['schedule'] === '2h');
vault_warp_test('updraft s3 bucket and prefix', $shorter['settings']['s3_bucket'] === 'bucket' && $shorter['settings']['s3_prefix'] === 'prefix');
vault_warp_test('updraft notes skipped service', (bool) preg_match('/backblaze/', implode(' ', $shorter['notes'])));
$counted = vault_warp_count_payload('1.4.9', '1.4.10', '2026-12-10T21:00:00+00:00');
vault_warp_test('count payload is three fields', is_array($counted) && array_keys($counted) === array('from', 'to', 'at') && $counted['from'] === '1.4.9' && $counted['to'] === '1.4.10');
vault_warp_test('count payload rejects a same version', vault_warp_count_payload('1.4.10', '1.4.10', '2026-12-10T21:00:00+00:00') === null);
vault_warp_test('count payload rejects a site address', vault_warp_count_version('yesitsmedoug.com') === '' && vault_warp_count_payload('1.4.9', 'https://yesitsmedoug.com', '2026-12-10T21:00:00+00:00') === null);
$body = vault_warp_count_body('vault-warp', '1.4.10', '1.4.11', '2026-12-10T21:00:00+00:00');
vault_warp_test('count body names the plugin', is_array($body) && $body['plugin'] === 'vault-warp' && array_keys($body) === array('plugin', 'from', 'to', 'at'));
vault_warp_test('count body rejects a site slug', vault_warp_count_body('https://example.com', '1.4.10', '1.4.11', '2026-12-10T21:00:00+00:00') === null);
$central = array(
    'address' => 'https://example.com',
    'at' => '2026-12-11T23:00:00+00:00',
    'backup_at' => '2026-12-11T22:00:00+00:00',
    'bytes' => 1200,
    'clock' => '03:00',
    'destinations' => array('local', 's3'),
    'keep' => '5,4,12,1,5,4,12,2',
    'error' => '',
    'ok' => true,
    'overdue' => false,
    'php' => '8.2.11',
    'plugin' => '1.4.13',
    'poke' => '0123456789abcdef0123456789abcdef0123456789abcdef',
    'schedule' => 'daily',
    'wake' => 'https://example.com/wp-json/vault-warp/v1/wake',
    'wordpress' => '6.7.1',
);
$central_ok = vault_warp_central_report($central);
vault_warp_test('central report keeps the fixed fields', is_array($central_ok) && $central_ok['address'] === 'https://example.com' && $central_ok['destinations'] === array('local', 's3') && $central_ok['keep'] === '5,4,12,1,5,4,12,2' && $central_ok['clock'] === '03:00' && $central_ok['wake'] === 'https://example.com/wp-json/vault-warp/v1/wake');
$central_bad_wake = $central;
$central_bad_wake['wake'] = 'https://evil.example/wp-json/vault-warp/v1/wake';
vault_warp_test('central report rejects a wake url on another host', vault_warp_central_report($central_bad_wake) === null);
$central_extra = $central;
$central_extra['passphrase'] = 'secret';
vault_warp_test('central report rejects an extra field', vault_warp_central_report($central_extra) === null);
$central_ip = $central;
$central_ip['address'] = 'https://10.1.1.1';
vault_warp_test('central report rejects an IP address', vault_warp_central_report($central_ip) === null);
$central_off = $central;
$central_off['schedule'] = 'off';
$central_off['overdue'] = true;
vault_warp_test('central report rejects overdue when the schedule is off', vault_warp_central_report($central_off) === null);
$catalog = vault_warp_central_catalog(array(
    array(
        'id' => 'hf-20261212-033900-abcd',
        'time' => 1765510740,
        'bytes' => 134261741,
        'destinations' => array('local', 's3'),
        'encrypted' => 1,
        'incremental' => 0,
        'pinned' => 1,
        'note' => 'Before the move',
        'files' => array('database.sql', 'manifest.json'),
        'checksums' => array('database.sql' => 'secret'),
        'remote' => array('s3' => array('key' => 'sites/private/file')),
        'local_kept' => 1,
        'remote_kept' => 1,
    ),
    array(
        'id' => 'hf-20261211-010000-gone',
        'time' => 1765510000,
        'bytes' => 10,
        'destinations' => array('local'),
        'local_kept' => 0,
        'remote_kept' => 0,
    ),
));
vault_warp_test('central catalog keeps one available backup', count($catalog) === 1 && $catalog[0]['id'] === 'hf-20261212-033900-abcd' && $catalog[0]['where'] === 'both' && $catalog[0]['encrypted'] === true);
vault_warp_test('central catalog drops file names and remote paths', !isset($catalog[0]['files']) && !isset($catalog[0]['remote']) && !isset($catalog[0]['checksums']));

if ($failed > 0) {
    echo "$failed failed\n";
    exit(1);
}
echo "all passed\n";
