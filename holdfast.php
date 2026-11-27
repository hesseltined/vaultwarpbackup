<?php
/**
 * Plugin Name: Holdfast
 * Description: Back up this WordPress site, restore it, and move it to another install.
 * Version: 1.0.0
 * Author: Doug Hesseltine
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: holdfast
 *
 * Purpose: Scheduled backups, restore, and migration for one WordPress site.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

define('HOLDFAST_VERSION', '1.0.0');
define('HOLDFAST_FILE', __FILE__);
define('HOLDFAST_DIR', plugin_dir_path(__FILE__));

require_once HOLDFAST_DIR . 'includes/lib.php';
require_once HOLDFAST_DIR . 'includes/class-paths.php';
require_once HOLDFAST_DIR . 'includes/class-log.php';
require_once HOLDFAST_DIR . 'includes/class-options.php';
require_once HOLDFAST_DIR . 'includes/class-storage.php';
require_once HOLDFAST_DIR . 'includes/class-job.php';
require_once HOLDFAST_DIR . 'includes/class-rest.php';
require_once HOLDFAST_DIR . 'includes/class-admin.php';

if (defined('WP_CLI') && WP_CLI) {
    require_once HOLDFAST_DIR . 'includes/class-cli.php';
    WP_CLI::add_command('holdfast', 'Holdfast_CLI');
}

register_activation_hook(HOLDFAST_FILE, 'holdfast_activate');
register_deactivation_hook(HOLDFAST_FILE, 'holdfast_deactivate');
add_action('plugins_loaded', 'holdfast_boot');

/**
 * Schedule the hourly check and make the storage directory.
 */
function holdfast_activate() {
    Holdfast_Paths::protect(Holdfast_Paths::storage_dir());
    if (!wp_next_scheduled('holdfast_cron')) {
        wp_schedule_event(time() + 60, 'hourly', 'holdfast_cron');
    }
}

/**
 * Stop scheduled runs. Backups already written stay on disk.
 */
function holdfast_deactivate() {
    wp_clear_scheduled_hook('holdfast_cron');
    wp_clear_scheduled_hook('holdfast_tick');
}

/**
 * Wire hooks.
 */
function holdfast_boot() {
    add_action('holdfast_cron', 'holdfast_cron');
    add_action('holdfast_tick', array('Holdfast_Job', 'tick'));
    add_action('rest_api_init', array('Holdfast_REST', 'register'));
    add_filter('upgrader_pre_install', 'holdfast_before_update', 10, 2);
    Holdfast_Admin::hooks();
}

/**
 * Start a scheduled backup, or keep a running job moving.
 */
function holdfast_cron() {
    $job = get_option('holdfast_job');
    if (is_array($job) && isset($job['phase']) && $job['phase'] !== 'error') {
        Holdfast_Job::tick();
        return;
    }
    $settings = Holdfast_Options::get();
    if (!Holdfast_Options::due($settings, time())) {
        return;
    }
    $started = Holdfast_Job::start(array(
        'type' => 'backup',
        'incremental' => !empty($settings['incremental_default']),
        'reason' => 'schedule',
    ));
    if (!is_wp_error($started)) {
        Holdfast_Job::tick();
    }
}

/**
 * Take a full backup and wait up to 90 seconds before an update continues.
 *
 * @param bool|WP_Error $response
 * @param array<string, mixed> $extra
 * @return bool|WP_Error
 */
function holdfast_before_update($response, $extra) {
    unset($extra);
    if (is_wp_error($response)) {
        return $response;
    }
    $settings = Holdfast_Options::get();
    if (empty($settings['preupdate']) || Holdfast_Job::active()) {
        return $response;
    }
    $started = Holdfast_Job::start(array(
        'type' => 'backup',
        'incremental' => false,
        'reason' => 'pre-update',
    ));
    if (is_wp_error($started)) {
        Holdfast_Log::write('Pre-update backup did not start: ' . $started->get_error_message());
        return $response;
    }
    $deadline = time() + 90;
    while (time() < $deadline) {
        $job = get_option('holdfast_job');
        if (!is_array($job) || $job['phase'] === 'error') {
            break;
        }
        Holdfast_Job::tick();
    }
    $job = get_option('holdfast_job');
    if (is_array($job) && $job['phase'] !== 'error') {
        Holdfast_Log::write('Update continued while backup ' . $job['id'] . ' was still running.');
    }
    return $response;
}
