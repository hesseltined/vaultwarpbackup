<?php
/**
 * Purpose: Continue the clone's current Vault Warp job until it finishes. Does not start a job.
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

set_time_limit(0);
$last = '';
for ($i = 0; $i < 60; $i++) {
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
