<?php
/**
 * Purpose: Optional count of Vault Warp updates, with no site or server identity.
 * Author: Doug Hesseltine
 * Created: 2026-12-10
 * Modified: 2026-12-10
 * Version: 1.0.0
 *
 * Off until an administrator allows it. A report is the version that was
 * running, the version that was installed, and the time. The receiving site
 * is the one with VAULT_WARP_COUNT_HOME set in wp-config.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Count {

    const URL = 'https://yesitsmedoug.com/wp-json/vault-warp/v1/count';
    const TOKEN = 'vwcount1';
    const OK = 'vault_warp_count_ok';
    const ASK = 'vault_warp_count_ask';

    public static function hooks() {
        add_action('upgrader_process_complete', array(__CLASS__, 'on_update'), 10, 2);
        add_action('rest_api_init', array(__CLASS__, 'register'));
    }

    /**
     * @return bool
     */
    public static function is_home() {
        return defined('VAULT_WARP_COUNT_HOME') && VAULT_WARP_COUNT_HOME;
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
        $payload = vault_warp_count_payload($from, $to, gmdate('c'));
        if ($payload === null) {
            return;
        }
        $response = wp_remote_post(self::URL, array(
            'timeout' => 5,
            'redirection' => 0,
            'user-agent' => 'VaultWarpCount',
            'headers' => array(
                'Content-Type' => 'application/json',
                'User-Agent' => 'VaultWarpCount',
                'X-Vault-Warp-Count' => self::TOKEN,
            ),
            'body' => wp_json_encode($payload),
            'cookies' => array(),
        ));
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if ($code !== 204) {
            Vault_Warp_Log::write('Install count was not recorded.');
        }
    }

    public static function register() {
        if (!self::is_home()) {
            return;
        }
        register_rest_route('vault-warp/v1', '/count', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'receive'),
            'permission_callback' => '__return_true',
        ));
    }

    /**
     * Store from, to, and at. Ignore every other part of the request.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function receive($request) {
        $quiet = new WP_REST_Response(null, 204);
        if (!self::is_home() || $request->get_header('x-vault-warp-count') !== self::TOKEN) {
            return $quiet;
        }
        $raw = $request->get_body();
        if (!is_string($raw) || strlen($raw) > 300) {
            return $quiet;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $quiet;
        }
        $keys = array_keys($data);
        sort($keys);
        if ($keys !== array('at', 'from', 'to')) {
            return $quiet;
        }
        $at = is_string($data['at']) ? $data['at'] : '';
        $when = strtotime($at);
        if ($when === false || abs(time() - $when) > 2 * DAY_IN_SECONDS) {
            $at = gmdate('c');
        }
        $payload = vault_warp_count_payload($data['from'], $data['to'], $at);
        if ($payload === null) {
            return $quiet;
        }
        self::append($payload);
        return $quiet;
    }

    /**
     * @return string
     */
    public static function file() {
        return Vault_Warp_Paths::storage_dir() . '/install-count.jsonl';
    }

    /**
     * @param array{from:string,to:string,at:string} $payload
     */
    private static function append($payload) {
        $path = self::file();
        if (is_file($path) && filesize($path) > 1048576) {
            return;
        }
        $line = wp_json_encode($payload) . "\n";
        $handle = fopen($path, 'ab');
        if ($handle === false) {
            return;
        }
        if (flock($handle, LOCK_EX)) {
            fwrite($handle, $line);
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        chmod($path, 0600);
    }

    /**
     * @return array{total:int,pairs:array<string,int>}
     */
    public static function totals() {
        $out = array('total' => 0, 'pairs' => array());
        $path = self::file();
        if (!is_file($path)) {
            return $out;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return $out;
        }
        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            $payload = vault_warp_count_payload(
                isset($row['from']) ? $row['from'] : '',
                isset($row['to']) ? $row['to'] : '',
                isset($row['at']) ? $row['at'] : ''
            );
            if ($payload === null) {
                continue;
            }
            $key = $payload['from'] . ' to ' . $payload['to'];
            if (!isset($out['pairs'][$key])) {
                $out['pairs'][$key] = 0;
            }
            $out['pairs'][$key]++;
            $out['total']++;
        }
        fclose($handle);
        return $out;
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
