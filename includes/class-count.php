<?php
/**
 * Purpose: Optional count of Vault Warp updates, with no site or server identity.
 * Author: Doug Hesseltine
 * Created: 2026-12-10
 * Modified: 2026-12-10
 * Version: 1.0.1
 *
 * Off until an administrator allows it. A report is the plugin name, the
 * version that was running, the version that was installed, and the time.
 * Reports are stored on technologist.services.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Count {

    const URL = 'https://www.technologist.services/wp-json/plugin-tally/v1/count';
    const TOKEN = 'plugintally1';
    const OK = 'vault_warp_count_ok';
    const ASK = 'vault_warp_count_ask';

    public static function hooks() {
        add_action('upgrader_process_complete', array(__CLASS__, 'on_update'), 10, 2);
    }

    /**
     * @return bool
     */
    public static function allowed() {
        return get_option(self::OK) === '1';
    }

    /**
     * Show the prompt until counting is on, a month has not passed, or the admin opted out.
     *
     * @return bool
     */
    public static function prompt_due() {
        if (self::allowed()) {
            return false;
        }
        $ask = get_option(self::ASK, '');
        if ($ask === 'never') {
            return false;
        }
        if (is_numeric($ask) && (int) $ask > time()) {
            return false;
        }
        return true;
    }

    /**
     * @param string $choice on, later, or never
     */
    public static function choose($choice) {
        if ($choice === 'on') {
            update_option(self::OK, '1', false);
            return;
        }
        if ($choice === 'off') {
            update_option(self::OK, '0', false);
            return;
        }
        if ($choice === 'later') {
            update_option(self::ASK, (string) (time() + 30 * DAY_IN_SECONDS), false);
            return;
        }
        if ($choice === 'never') {
            update_option(self::ASK, 'never', false);
        }
    }

    /**
     * @param Plugin_Upgrader $upgrader
     * @param array<string, mixed> $extra
     */
    public static function on_update($upgrader, $extra) {
        if (!self::allowed() || !is_array($extra)) {
            return;
        }
        if ((isset($extra['action']) ? (string) $extra['action'] : '') !== 'update') {
            return;
        }
        if ((isset($extra['type']) ? (string) $extra['type'] : '') !== 'plugin') {
            return;
        }
        $plugins = array();
        if (!empty($extra['plugin'])) {
            $plugins[] = (string) $extra['plugin'];
        }
        if (!empty($extra['plugins']) && is_array($extra['plugins'])) {
            foreach ($extra['plugins'] as $plugin) {
                $plugins[] = (string) $plugin;
            }
        }
        if (!in_array(plugin_basename(VAULT_WARP_FILE), $plugins, true)) {
            return;
        }
        $to = self::disk_version();
        self::send(VAULT_WARP_VERSION, $to);
    }

    /**
     * @param string $from
     * @param string $to
     */
    public static function send($from, $to) {
        $payload = vault_warp_count_body('vault-warp', $from, $to, gmdate('c'));
        if ($payload === null) {
            return;
        }
        $response = wp_remote_post(self::URL, array(
            'timeout' => 5,
            'redirection' => 0,
            'user-agent' => 'PluginTally',
            'headers' => array(
                'Content-Type' => 'application/json',
                'User-Agent' => 'PluginTally',
                'X-Plugin-Tally' => self::TOKEN,
            ),
            'body' => wp_json_encode($payload),
            'cookies' => array(),
        ));
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if ($code !== 204) {
            Vault_Warp_Log::write('Install count was not recorded.');
        }
    }

    /**
     * @return string
     */
    public static function mark() {
        return '<svg class="vault-warp-count-mark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" focusable="false">'
            . '<rect x="3" y="7" width="42" height="34" rx="7" fill="#003575"/>'
            . '<rect x="10" y="15" width="8" height="18" rx="2" fill="#029ae5"/>'
            . '<rect x="20" y="21" width="8" height="12" rx="2" fill="#ffffff"/>'
            . '<rect x="30" y="26" width="8" height="7" rx="2" fill="#7eb6e0"/>'
            . '</svg>';
    }

    /**
     * @return string
     */
    private static function disk_version() {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $data = get_plugin_data(VAULT_WARP_FILE, false, false);
        $version = isset($data['Version']) ? (string) $data['Version'] : '';
        return vault_warp_count_version($version);
    }
}
