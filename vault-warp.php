<?php
/**
 * Plugin Name: Vault Warp Backup
 * Description: Back up this WordPress site, restore it, and move it to another install.
 * Version: 1.4.25
 * Author: Doug Hesseltine
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: vault-warp
 *
 * Purpose: Scheduled backups, restore, and migration for one WordPress site.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-12
 * Version: 1.4.25
 */

if (!defined('ABSPATH')) {
    exit;
}

define('VAULT_WARP_VERSION', '1.4.25');
define('VAULT_WARP_FILE', __FILE__);
define('VAULT_WARP_DIR', plugin_dir_path(__FILE__));

require_once VAULT_WARP_DIR . 'includes/lib.php';
require_once VAULT_WARP_DIR . 'includes/class-paths.php';
require_once VAULT_WARP_DIR . 'includes/class-log.php';
require_once VAULT_WARP_DIR . 'includes/class-options.php';
require_once VAULT_WARP_DIR . 'includes/class-storage.php';
require_once VAULT_WARP_DIR . 'includes/class-job.php';
require_once VAULT_WARP_DIR . 'includes/class-rest.php';
require_once VAULT_WARP_DIR . 'includes/class-admin.php';
require_once VAULT_WARP_DIR . 'includes/class-update.php';
require_once VAULT_WARP_DIR . 'includes/class-count.php';
require_once VAULT_WARP_DIR . 'includes/class-central.php';
require_once VAULT_WARP_DIR . 'includes/class-migrate.php';

if (defined('WP_CLI') && WP_CLI) {
    require_once VAULT_WARP_DIR . 'includes/class-cli.php';
    WP_CLI::add_command('vault-warp', 'Vault_Warp_CLI');
}

register_activation_hook(VAULT_WARP_FILE, 'vault_warp_activate');
register_deactivation_hook(VAULT_WARP_FILE, 'vault_warp_deactivate');
add_action('plugins_loaded', 'vault_warp_boot', 0);

/**
 * Schedule the hourly check and make the storage directory.
 */
function vault_warp_activate() {
    vault_warp_migrate();
    Vault_Warp_Paths::protect(Vault_Warp_Paths::storage_dir());
    if (!wp_next_scheduled('vault_warp_cron')) {
        wp_schedule_event(time() + 60, 'hourly', 'vault_warp_cron');
    }
}

/**
 * Stop scheduled runs. Backups already written stay on disk.
 */
function vault_warp_deactivate() {
    wp_clear_scheduled_hook('vault_warp_cron');
    wp_clear_scheduled_hook('vault_warp_tick');
    wp_clear_scheduled_hook('vault_warp_central_pull');
}

/**
 * Wire hooks.
 */
function vault_warp_boot() {
    vault_warp_migrate();
    Vault_Warp_Job::pin_destination();
    add_action('wp_ajax_vault_warp_chain', array('Vault_Warp_Job', 'chain_request'));
    add_action('wp_ajax_nopriv_vault_warp_chain', array('Vault_Warp_Job', 'chain_request'));
    add_filter('cron_schedules', 'vault_warp_five_schedule');
    add_action('vault_warp_cron', 'vault_warp_cron');
    add_action('vault_warp_tick', array('Vault_Warp_Job', 'tick'));
    add_action('vault_warp_central_pull', array('Vault_Warp_Central', 'pull_tick'));
    add_action('init', 'vault_warp_central_schedule');
    add_action('rest_api_init', array('Vault_Warp_REST', 'register'));
    add_action('rest_api_init', array('Vault_Warp_Central', 'register_wake'));
    add_action('template_redirect', array('Vault_Warp_Job', 'front_notice'));
    add_filter('upgrader_pre_install', 'vault_warp_before_update', 10, 2);
    Vault_Warp_Admin::hooks();
    Vault_Warp_Update::hooks();
    Vault_Warp_Count::hooks();
}

/**
 * Five-minute slot used to pull Central commands.
 *
 * @param array<string, array<string, int|string>> $schedules
 * @return array<string, array<string, int|string>>
 */
function vault_warp_five_schedule($schedules) {
    $schedules['vault_warp_five'] = array(
        'interval' => 300,
        'display' => 'Every five minutes',
    );
    return $schedules;
}

/**
 * Check Central for a command while this site is connected.
 */
function vault_warp_central_schedule() {
    if (!Vault_Warp_Central::connected()) {
        return;
    }
    if (!wp_next_scheduled('vault_warp_central_pull')) {
        wp_schedule_event(time() + 120, 'vault_warp_five', 'vault_warp_central_pull');
    }
}

/**
 * Start a scheduled backup, or keep a running job moving.
 */
function vault_warp_cron() {
    if (Vault_Warp_Update::maybe_install()) {
        return;
    }
    $job = get_option('vault_warp_job');
    if (is_array($job) && isset($job['phase']) && $job['phase'] !== 'error') {
        Vault_Warp_Job::tick();
        return;
    }
    $status = get_option('vault_warp_status');
    if (is_array($status) && in_array(isset($status['kind']) ? $status['kind'] : '', array('restore', 'pull'), true)) {
        $at = isset($status['at']) ? (int) $status['at'] : 0;
        if ($at > 0 && (time() - $at) < 30 * MINUTE_IN_SECONDS) {
            Vault_Warp_Central::heartbeat();
            return;
        }
    }
    $settings = Vault_Warp_Options::get();
    if (Vault_Warp_Options::due($settings, time())) {
        $started = Vault_Warp_Job::start(array(
            'type' => 'backup',
            'incremental' => !empty($settings['incremental_default']),
            'reason' => 'schedule',
        ));
        if (!is_wp_error($started)) {
            Vault_Warp_Job::tick();
        }
    }
    Vault_Warp_Central::heartbeat();
}

/**
 * Take a full backup and wait up to 90 seconds before an update continues.
 *
 * @param bool|WP_Error $response
 * @param array<string, mixed> $extra
 * @return bool|WP_Error
 */
function vault_warp_before_update($response, $extra) {
    unset($extra);
    if (is_wp_error($response)) {
        return $response;
    }
    $settings = Vault_Warp_Options::get();
    if (empty($settings['preupdate']) || Vault_Warp_Job::active()) {
        return $response;
    }
    $started = Vault_Warp_Job::start(array(
        'type' => 'backup',
        'incremental' => false,
        'reason' => 'pre-update',
    ));
    if (is_wp_error($started)) {
        Vault_Warp_Log::write('Pre-update backup did not start: ' . $started->get_error_message());
        return $response;
    }
    $deadline = time() + 90;
    while (time() < $deadline) {
        $job = get_option('vault_warp_job');
        if (!is_array($job) || $job['phase'] === 'error') {
            break;
        }
        Vault_Warp_Job::tick();
    }
    $job = get_option('vault_warp_job');
    if (is_array($job) && $job['phase'] !== 'error') {
        Vault_Warp_Log::write('Update continued while backup ' . $job['id'] . ' was still running.');
    }
    return $response;
}

/**
 * @param string $dir
 * @return bool
 */
function vault_warp_storage_has_sets($dir) {
    $found = glob(rtrim($dir, '/') . '/sets/*/manifest.json');
    return is_array($found) && count($found) > 0;
}

/**
 * Remove a storage directory that has no backups. Leaves a directory that holds anything else.
 *
 * @param string $dir
 * @return bool
 */
function vault_warp_remove_empty_storage($dir) {
    if (!is_dir($dir) || vault_warp_storage_has_sets($dir)) {
        return false;
    }
    foreach (array('.htaccess', 'index.php', 'web.config', 'holdfast.log', 'vault-warp.log') as $name) {
        $path = $dir . '/' . $name;
        if (is_file($path)) {
            unlink($path);
        }
    }
    $left = array_diff(scandir($dir), array('.', '..'));
    if ($left) {
        return false;
    }
    return rmdir($dir);
}

/**
 * Move settings, schedules, and backup folders from the previous plugin name.
 */
function vault_warp_migrate() {
    static $done = false;
    if ($done || get_option('vault_warp_migrated')) {
        $done = true;
        return;
    }
    $done = true;
    $missing = '__vault_warp_missing__';
    $options = array(
        'holdfast_settings' => 'vault_warp_settings',
        'holdfast_catalog' => 'vault_warp_catalog',
        'holdfast_job' => 'vault_warp_job',
        'holdfast_lock' => 'vault_warp_lock',
        'holdfast_status' => 'vault_warp_status',
        'holdfast_setup' => 'vault_warp_setup',
        'holdfast_front_down' => 'vault_warp_front_down',
    );
    foreach ($options as $old => $new) {
        $previous = get_option($old, $missing);
        if ($previous === $missing) {
            continue;
        }
        if (get_option($new, $missing) === $missing) {
            update_option($new, $previous, false);
        }
        delete_option($old);
    }
    $pairs = array(
        dirname(ABSPATH) . '/holdfast-data' => dirname(ABSPATH) . '/vault-warp-data',
        WP_CONTENT_DIR . '/holdfast-private' => WP_CONTENT_DIR . '/vault-warp-private',
    );
    foreach ($pairs as $from => $to) {
        if (is_dir($from) && is_dir($to) && !vault_warp_storage_has_sets($to) && vault_warp_storage_has_sets($from)) {
            vault_warp_remove_empty_storage($to);
        }
        if (is_dir($from) && !file_exists($to)) {
            rename($from, $to);
        }
        $old_log = $to . '/holdfast.log';
        $new_log = $to . '/vault-warp.log';
        if (is_file($old_log) && !is_file($new_log)) {
            rename($old_log, $new_log);
        }
    }
    $mu_dir = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
    $old_guard = $mu_dir . '/holdfast-restore-guard.php';
    if (is_file($old_guard)) {
        unlink($old_guard);
    }
    wp_clear_scheduled_hook('holdfast_cron');
    wp_clear_scheduled_hook('holdfast_tick');
    update_option('vault_warp_migrated', '1', true);
}
