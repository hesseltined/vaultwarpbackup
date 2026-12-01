<?php
/**
 * Purpose: Keep this site on its own address, and keep Vault Warp loaded, while a copy or restore is unfinished.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

add_filter('option_active_plugins', 'vault_warp_restore_guard_plugins');
add_action('plugins_loaded', 'vault_warp_restore_guard_pin', 0);

/**
 * @param mixed $plugins
 * @return mixed
 */
function vault_warp_restore_guard_plugins($plugins) {
    $job = vault_warp_restore_guard_job();
    if (!is_array($job)) {
        return $plugins;
    }
    $plugin = 'vault-warp/vault-warp.php';
    $phase = isset($job['phase']) ? (string) $job['phase'] : '';
    $components = isset($job['components']) && is_array($job['components']) ? $job['components'] : array();
    if ($phase === 'files' && in_array('plugins', $components, true)) {
        return array($plugin);
    }
    $list = is_array($plugins) ? $plugins : array();
    if (!in_array($plugin, $list, true)) {
        array_unshift($list, $plugin);
    }
    return $list;
}

/**
 * The database dump writes the source address before the rewrite step.
 * This runs even when that dump has removed Vault Warp from the active plugin list.
 */
function vault_warp_restore_guard_pin() {
    $job = vault_warp_restore_guard_job();
    if (!is_array($job)) {
        return;
    }
    $url = isset($job['self_url']) ? (string) $job['self_url'] : '';
    if (stripos($url, 'https://') !== 0) {
        return;
    }
    $url = untrailingslashit($url);
    $host = wp_parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return;
    }
    add_filter('pre_option_home', static function () use ($url) {
        return $url;
    });
    add_filter('pre_option_siteurl', static function () use ($url) {
        return $url;
    });
    add_filter('redirect_canonical', '__return_false', 99);
    add_filter('wp_redirect', static function ($location) use ($url, $host, $job) {
        $target = wp_parse_url((string) $location, PHP_URL_HOST);
        if (!is_string($target) || $target === '' || strcasecmp($target, $host) === 0) {
            return $location;
        }
        if (!in_array(strtolower($target), vault_warp_restore_guard_source_hosts($job), true)) {
            return $location;
        }
        $path = wp_parse_url((string) $location, PHP_URL_PATH);
        $query = wp_parse_url((string) $location, PHP_URL_QUERY);
        $rebuilt = $url . (is_string($path) && $path !== '' ? $path : '/');
        if (is_string($query) && $query !== '') {
            $rebuilt .= '?' . $query;
        }
        return $rebuilt;
    }, 99);
}

/**
 * Only redirects to the copied site's old address are sent back here. Other hosts pass through.
 *
 * @param array<string, mixed> $job
 * @return array<int, string>
 */
function vault_warp_restore_guard_source_hosts($job) {
    global $wpdb;
    $urls = array();
    foreach (array('old_url', 'pull_url') as $key) {
        if (!empty($job[$key])) {
            $urls[] = (string) $job[$key];
        }
    }
    $stored = $wpdb->get_col("SELECT option_value FROM {$wpdb->options} WHERE option_name IN ('home', 'siteurl')");
    if (is_array($stored)) {
        $urls = array_merge($urls, $stored);
    }
    $hosts = array();
    foreach ($urls as $one) {
        $found = wp_parse_url((string) $one, PHP_URL_HOST);
        if (is_string($found) && $found !== '') {
            $hosts[] = strtolower($found);
        }
    }
    return array_values(array_unique($hosts));
}

/**
 * An open site copy or restore. The files phase is only special when plugins are being unpacked.
 *
 * @return array<string, mixed>|null
 */
function vault_warp_restore_guard_job() {
    $paths = array();
    if (defined('WP_CONTENT_DIR')) {
        $paths[] = WP_CONTENT_DIR . '/vault-warp-private/active-job.json';
    }
    if (defined('ABSPATH')) {
        $paths[] = dirname(ABSPATH) . '/vault-warp-data/active-job.json';
    }
    foreach ($paths as $path) {
        if (!is_file($path)) {
            continue;
        }
        $job = json_decode((string) file_get_contents($path), true);
        if (!is_array($job) || empty($job['phase']) || $job['phase'] === 'error' || $job['phase'] === 'done') {
            continue;
        }
        $type = isset($job['type']) ? (string) $job['type'] : '';
        if ($type !== 'restore' && $type !== 'pull') {
            continue;
        }
        return $job;
    }
    return null;
}
