<?php
/**
 * Purpose: Exercise Vault Warp on the clone: page render, a database backup, and a same-site database restore.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.0.0
 *
 * Run only on clone.yesitsmedoug.com, as the web user. It refuses any other host.
 */

if (!defined('ABSPATH')) {
    exit;
}

$host = wp_parse_url(home_url(), PHP_URL_HOST);
if (!is_string($host) || strcasecmp($host, 'clone.yesitsmedoug.com') !== 0) {
    echo "refused host\n";
    exit;
}

$bad = Vault_Warp_Paths::set_dir('../etc');
echo 'traversal=' . ($bad === '' && !is_dir('/etc/vault-warp-made') ? 'refused' : 'accepted') . "\n";

$settings = Vault_Warp_Options::get();
$readable = !empty($settings['passphrase']) || empty(get_option('vault_warp_settings')['passphrase']);
echo 'settings_open=' . ($readable ? 'yes' : 'no') . "\n";
echo 'version=' . VAULT_WARP_VERSION . "\n";

$admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => array('ID')));
if ($admins) {
    wp_set_current_user((int) $admins[0]->ID);
    ob_start();
    Vault_Warp_Admin::render();
    $html = ob_get_clean();
    $needles = array(
        'Backup now',
        'vault-warp-download',
        'vault-warp-restore',
        'Use FTPS',
        'Turn off two-factor',
        'Download the log',
        'Allow an http endpoint',
    );
    foreach ($needles as $needle) {
        echo 'page_' . preg_replace('/[^a-z0-9]+/', '_', strtolower($needle)) . '=' . (strpos($html, $needle) !== false ? 'yes' : 'no') . "\n";
    }
}

$current = get_option('vault_warp_job');
if (is_array($current) && isset($current['phase']) && $current['phase'] !== 'error' && $current['phase'] !== 'done') {
    echo "busy\n";
    exit;
}

set_time_limit(0);
$started = Vault_Warp_Job::start(array(
    'type' => 'backup',
    'components' => array('database'),
    'reason' => 'manual',
    'send_remote' => 0,
));
if (is_wp_error($started)) {
    echo 'backup_start=' . $started->get_error_message() . "\n";
    exit;
}
$id = '';
for ($i = 0; $i < 80; $i++) {
    Vault_Warp_Job::tick();
    $job = Vault_Warp_Job::open_job();
    if (!is_array($job)) {
        $job = get_option('vault_warp_job');
    }
    if (!is_array($job)) {
        break;
    }
    $id = isset($job['id']) ? (string) $job['id'] : $id;
    $phase = isset($job['phase']) ? (string) $job['phase'] : '';
    echo 'backup_phase=' . $phase . "\n";
    if ($phase === 'done' || $phase === 'error') {
        if ($phase === 'error') {
            echo 'backup_error=' . (isset($job['message']) ? (string) $job['message'] : '') . "\n";
        }
        break;
    }
}
if ($id === '' || !vault_warp_safe_id($id)) {
    echo "backup_missing\n";
    exit;
}
echo 'backup_id_ok=yes' . "\n";

$restore = Vault_Warp_Job::start(array(
    'type' => 'restore',
    'backup_id' => $id,
    'components' => array('database'),
    'new_url' => home_url(),
    'reason' => 'manual',
));
if (is_wp_error($restore)) {
    echo 'restore_start=' . $restore->get_error_message() . "\n";
    exit;
}
for ($i = 0; $i < 80; $i++) {
    Vault_Warp_Job::tick();
    $job = Vault_Warp_Job::open_job();
    if (!is_array($job)) {
        $job = get_option('vault_warp_job');
    }
    if (!is_array($job)) {
        break;
    }
    $phase = isset($job['phase']) ? (string) $job['phase'] : '';
    echo 'restore_phase=' . $phase . "\n";
    if ($phase === 'done' || $phase === 'error') {
        if ($phase === 'error') {
            echo 'restore_error=' . (isset($job['message']) ? (string) $job['message'] : '') . "\n";
        }
        break;
    }
}
$after = wp_parse_url(home_url(), PHP_URL_HOST);
echo 'home_after=' . (is_string($after) ? $after : '') . "\n";
