<?php
/**
 * Purpose: Report whether Vault Warp secrets are sealed, storage files are private, and the backup folder is closed to the web. Prints no secret values.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.0.0
 *
 * Run: wp --path=<wp> eval-file wp-content/plugins/vault-warp/scripts/verify-security.php
 */

if (!defined('ABSPATH')) {
    exit;
}

$raw = get_option(Vault_Warp_Options::KEY, array());
$read = Vault_Warp_Options::get();
foreach (Vault_Warp_Options::secret_fields() as $field) {
    $stored = isset($raw[$field]) && is_string($raw[$field]) ? $raw[$field] : '';
    if ($stored === '') {
        $state = 'empty';
    } elseif (strpos($stored, Vault_Warp_Options::SEAL) === 0) {
        $state = 'sealed';
    } else {
        $state = 'PLAIN';
    }
    $usable = isset($read[$field]) && is_string($read[$field]) && $read[$field] !== '' && strpos($read[$field], Vault_Warp_Options::SEAL) !== 0;
    echo $field . ': ' . $state . ($stored !== '' ? ($usable ? ', reads back' : ', DOES NOT READ BACK') : '') . "\n";
}
$portable = maybe_unserialize(Vault_Warp_Options::portable_value(maybe_serialize($raw)));
$leftover = 0;
foreach (Vault_Warp_Options::secret_fields() as $field) {
    if (isset($portable[$field]) && is_string($portable[$field]) && strpos($portable[$field], Vault_Warp_Options::SEAL) === 0) {
        $leftover++;
    }
}
echo 'backup copy of settings: ' . ($leftover ? $leftover . ' fields still sealed' : 'readable') . "\n";
$dir = Vault_Warp_Paths::storage_dir();
echo 'storage: ' . $dir . "\n";
foreach (array('vault-warp.log', 'active-job.json') as $name) {
    $path = $dir . '/' . $name;
    echo $name . ': ' . (is_file($path) ? substr(sprintf('%o', fileperms($path)), -4) : 'absent') . "\n";
}
delete_transient('vault_warp_exposed');
echo 'web can read backup folder: ' . (Vault_Warp_Paths::exposed() ? 'YES' : 'no') . "\n";
