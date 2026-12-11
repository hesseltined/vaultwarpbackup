<?php
/**
 * Plugin Name: Plugin Tally
 * Description: Counts update reports from Doug's WordPress plugins.
 * Version: 1.0.0
 * Author: Doug Hesseltine
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: plugin-tally
 *
 * Purpose: Store and show plugin update counts. No site address and no server address.
 * Author: Doug Hesseltine
 * Created: 2026-12-10
 * Modified: 2026-12-10
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], 'plugin-tally/v1/count') !== false) {
    $GLOBALS['plugin_tally_raw'] = file_get_contents('php://input');
}

define('PLUGIN_TALLY_FILE', __FILE__);
define('PLUGIN_TALLY_VERSION', '1.0.0');

require_once __DIR__ . '/includes/class-tally.php';

add_action('rest_api_init', array('Plugin_Tally', 'register'));
add_filter('v_forcelogin_bypass', array('Plugin_Tally', 'public_page'), 10, 2);
add_filter('rest_authentication_errors', array('Plugin_Tally', 'rest_public'), 100);
add_action('init', array('Plugin_Tally', 'register_shortcode'));
add_action('wp_enqueue_scripts', array('Plugin_Tally', 'assets'));
