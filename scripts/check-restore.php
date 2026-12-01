<?php
/**
 * Purpose: Restore the clone's own newest database backup onto the clone only.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

$host = wp_parse_url(home_url(), PHP_URL_HOST);
if (!is_string($host) || strcasecmp($host, 'clone.yesitsmedoug.com') !== 0) {
    echo "refused\n";
    return;
}

$id = 'hf-20261201-055730-0d3a';
$manifest = Vault_Warp_Paths::storage_dir() . '/sets/' . $id . '/manifest.json';
if (!is_file($manifest)) {
    echo "missing\n";
    return;
}

set_time_limit(0);
$started = Vault_Warp_Job::start(array(
    'type' => 'restore',
    'backup_id' => $id,
    'components' => array('database'),
    'new_url' => home_url(),
    'reason' => 'manual',
));
if (is_wp_error($started)) {
    echo 'start=' . $started->get_error_message() . "\n";
    return;
}
echo "started\n";

$last = '';
for ($i = 0; $i < 80; $i++) {
    $lock = (int) get_option('vault_warp_lock', 0);
    if ($lock && (time() - $lock) < 90) {
        sleep(2);
        continue;
    }
    Vault_Warp_Job::tick();
    $job = get_option('vault_warp_job');
    if (!is_array($job)) {
        echo "job_cleared\n";
        break;
    }
    $phase = isset($job['phase']) ? (string) $job['phase'] : '';
    if ($phase !== $last) {
        echo 'phase=' . $phase . "\n";
        $last = $phase;
    }
    if ($phase === 'done' || $phase === 'error') {
        if ($phase === 'error' && isset($job['message'])) {
            echo 'error=' . $job['message'] . "\n";
        }
        break;
    }
}
$after = wp_parse_url(home_url(), PHP_URL_HOST);
echo 'home=' . (is_string($after) ? $after : '') . "\n";
