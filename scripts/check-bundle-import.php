<?php
/**
 * Purpose: Confirm an uploaded bundle refuses extra files, a bad checksum, an existing folder, and a zip that expands too far, and that storage stays private.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.0.0
 *
 * Run on the server as the web user:
 *   su -s /bin/bash www-data -c "wp --path=/var/www/html eval-file wp-content/plugins/vault-warp/scripts/check-bundle-import.php"
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @param string $id
 * @param array<string, string> $files
 * @param array<string, string> $listed
 * @return string
 */
function vw_check_zip($id, $files, $listed) {
    $tmp = wp_tempnam('vw-bundle');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $manifest_files = array();
    foreach ($listed as $name => $body) {
        $manifest_files[$name] = array(
            'sha256' => hash('sha256', $body),
            'bytes' => strlen($body),
        );
    }
    $zip->addFromString('manifest.json', wp_json_encode(array(
        'product' => 'vault-warp',
        'format' => 1,
        'id' => $id,
        'created' => time(),
        'files' => $manifest_files,
    )));
    foreach ($files as $name => $body) {
        $zip->addFromString($name, $body);
    }
    $zip->close();
    return $tmp;
}

$ids = array('hf-vwtest-good0001', 'hf-vwtest-badhash01', 'hf-vwtest-toobig0001', 'hf-vwtest-exists001');
$cleanup = static function () use ($ids) {
    foreach ($ids as $id) {
        if (class_exists('Vault_Warp_Options')) {
            Vault_Warp_Options::remove_backup($id);
        }
        if (!class_exists('Vault_Warp_Paths')) {
            continue;
        }
        $dir = Vault_Warp_Paths::storage_dir() . '/sets/' . $id;
        if (is_dir($dir)) {
            Vault_Warp_Paths::delete_tree($dir);
        }
    }
};
register_shutdown_function($cleanup);
$cleanup();

$storage = Vault_Warp_Paths::storage_dir();
$body = '{}';
$tmp = vw_check_zip('hf-vwtest-good0001', array('files.json' => $body, 'evil.php' => '<?php echo 1;'), array('files.json' => $body));
$result = Vault_Warp_Job::import_bundle($tmp);
unlink($tmp);
$dir = $storage . '/sets/hf-vwtest-good0001';
$mode = is_file($dir . '/files.json') ? substr(sprintf('%o', fileperms($dir . '/files.json')), -4) : 'none';
echo 'good=' . (is_string($result) ? 'ok' : 'fail') . "\n";
echo 'evil_absent=' . (is_file($dir . '/evil.php') ? 'no' : 'yes') . "\n";
echo 'file_mode=' . $mode . "\n";
if (is_wp_error($result)) {
    echo 'good_error=' . $result->get_error_message() . "\n";
}

$tmp = vw_check_zip('hf-vwtest-badhash01', array('files.json' => '{}'), array('files.json' => '{"no":1}'));
$result = Vault_Warp_Job::import_bundle($tmp);
unlink($tmp);
echo 'bad_hash=' . (is_wp_error($result) ? 'refused' : 'accepted') . "\n";
echo 'bad_dir_gone=' . (file_exists($storage . '/sets/hf-vwtest-badhash01') ? 'no' : 'yes') . "\n";

echo 'storage_mode=' . substr(sprintf('%o', fileperms($storage)), -4) . "\n";
$bad = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isLink()) {
        continue;
    }
    $perm = $file->getPerms() & 0777;
    if ($file->isDir() && $perm !== 0700) {
        $bad++;
    }
    if ($file->isFile() && $perm !== 0600) {
        $bad++;
    }
}
echo 'mode_mismatches=' . $bad . "\n";

$exist = $storage . '/sets/hf-vwtest-exists001';
wp_mkdir_p($exist);
file_put_contents($exist . '/marker.txt', 'keep');
$tmp = vw_check_zip('hf-vwtest-exists001', array('files.json' => '{}'), array('files.json' => '{}'));
$result = Vault_Warp_Job::import_bundle($tmp);
unlink($tmp);
echo 'exists=' . (is_wp_error($result) ? 'refused' : 'accepted') . "\n";
echo 'marker_kept=' . (is_file($exist . '/marker.txt') ? 'yes' : 'no') . "\n";

add_filter('vault_warp_max_bundle_bytes', static function () {
    return 1;
});
$tmp = vw_check_zip('hf-vwtest-toobig0001', array('files.json' => '{}'), array('files.json' => '{}'));
$result = Vault_Warp_Job::import_bundle($tmp);
unlink($tmp);
echo 'cap=' . (is_wp_error($result) ? 'refused' : 'accepted') . "\n";
echo 'cap_dir_gone=' . (file_exists($storage . '/sets/hf-vwtest-toobig0001') ? 'no' : 'yes') . "\n";
remove_all_filters('vault_warp_max_bundle_bytes');

clearstatcache();
$method = new ReflectionMethod('Vault_Warp_Job', 'report_attachment');
$method->setAccessible(true);
$paths = $method->invoke(null, 'hf-unused0001', "line\n");
$attach = isset($paths[0]) ? $paths[0] : '';
echo 'attach_mode=' . (is_file($attach) ? substr(sprintf('%o', fileperms($attach)), -4) : 'none') . "\n";
echo 'attach_outside=' . ($attach !== '' && strpos($attach, $storage) === false ? 'yes' : 'no') . "\n";
if (is_file($attach)) {
    unlink($attach);
}
echo 'report_fixed=' . (is_file($storage . '/vault-warp-report.txt') ? 'still_there' : 'gone') . "\n";
echo 'version=' . VAULT_WARP_VERSION . "\n";
