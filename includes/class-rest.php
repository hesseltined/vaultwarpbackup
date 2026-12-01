<?php
/**
 * Purpose: Let another Vault Warp install pull one backup over HTTPS with a short-lived key.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-30
 * Version: 1.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_REST {

    const CHUNK = 4194304;

    public static function register() {
        register_rest_route('vault-warp/v1', '/pull', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'manifest'),
            'permission_callback' => array(__CLASS__, 'allowed'),
        ));
        register_rest_route('vault-warp/v1', '/pull-bytes', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'bytes'),
            'permission_callback' => array(__CLASS__, 'allowed'),
        ));
        register_rest_route('vault-warp/v1', '/pull-done', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'done'),
            'permission_callback' => array(__CLASS__, 'allowed'),
        ));
    }

    /**
     * @return bool
     */
    public static function allowed() {
        $rate_key = 'vault_warp_rl_' . md5(self::client_ip());
        $misses = (int) get_transient($rate_key);
        $global = (int) get_transient('vault_warp_rl_global');
        if ($misses >= 100 || $global >= 100) {
            if ($global >= 100) {
                self::revoke_share();
            }
            return false;
        }
        $settings = Vault_Warp_Options::get();
        $key = isset($_SERVER['HTTP_X_VAULT_WARP_KEY']) ? (string) $_SERVER['HTTP_X_VAULT_WARP_KEY'] : '';
        $ok = $key !== '' && (int) $settings['pull_expires'] >= time() && $settings['pull_hash'] !== ''
            && hash_equals((string) $settings['pull_hash'], hash_hmac('sha256', $key, wp_salt('auth')));
        if (!$ok) {
            set_transient($rate_key, $misses + 1, HOUR_IN_SECONDS);
            $global++;
            set_transient('vault_warp_rl_global', $global, HOUR_IN_SECONDS);
            if ($global >= 100) {
                self::revoke_share();
            }
        }
        return $ok;
    }

    private static function revoke_share() {
        $settings = Vault_Warp_Options::get();
        if ((string) $settings['pull_hash'] === '') {
            return;
        }
        $settings['pull_hash'] = '';
        $settings['pull_expires'] = 0;
        $settings['pull_started'] = 0;
        $settings['pull_backup'] = '';
        Vault_Warp_Options::update($settings);
        Vault_Warp_Log::write('Share key revoked after too many failed requests.');
    }

    /**
     * @return string
     */
    private static function client_ip() {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function manifest() {
        $settings = Vault_Warp_Options::get();
        $id = (string) $settings['pull_backup'];
        if (!vault_warp_safe_id($id)) {
            return new WP_Error('vault_warp_pull', 'No backup is shared.', array('status' => 404));
        }
        $dir = Vault_Warp_Paths::set_dir($id);
        $path = $dir . '/manifest.json';
        if (!file_exists($path)) {
            return new WP_Error('vault_warp_pull', 'That backup is not on this server.', array('status' => 404));
        }
        $manifest = json_decode((string) file_get_contents($path), true);
        if (!is_array($manifest)) {
            return new WP_Error('vault_warp_pull', 'The manifest is unreadable.', array('status' => 500));
        }
        $files = array();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $name => $info) {
                if (!vault_warp_safe_filename($name)) {
                    continue;
                }
                $files[] = array(
                    'name' => $name,
                    'bytes' => isset($info['bytes']) ? (int) $info['bytes'] : 0,
                    'sha256' => isset($info['sha256']) ? $info['sha256'] : '',
                );
            }
        }
        $files[] = array(
            'name' => 'manifest.json',
            'bytes' => filesize($path),
            'sha256' => hash_file('sha256', $path),
        );
        $payload = array('id' => $id, 'files' => $files);
        if (empty($settings['pull_started'])) {
            $settings['pull_started'] = time();
            $settings['pull_expires'] = max((int) $settings['pull_expires'], time() + 2 * HOUR_IN_SECONDS);
            Vault_Warp_Options::update($settings);
        }
        Vault_Warp_Log::write('Shared backup ' . $id . ' was requested from ' . self::client_ip() . '.');
        $response = rest_ensure_response($payload);
        $response->header('Cache-Control', 'no-store');
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * @return WP_REST_Response
     */
    public static function done() {
        $settings = Vault_Warp_Options::get();
        $settings['pull_hash'] = '';
        $settings['pull_expires'] = 0;
        $settings['pull_started'] = 0;
        $settings['pull_backup'] = '';
        Vault_Warp_Options::update($settings);
        delete_transient('vault_warp_pull_once');
        Vault_Warp_Log::write('The destination finished copying the shared backup.');
        $response = rest_ensure_response(array('ok' => 1));
        $response->header('Cache-Control', 'no-store');
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public static function bytes($request) {
        $settings = Vault_Warp_Options::get();
        $id = (string) $settings['pull_backup'];
        $name = (string) $request->get_param('file');
        $offset = max(0, (int) $request->get_param('offset'));
        if (!vault_warp_safe_id($id) || !vault_warp_safe_filename($name) || !self::shared_file($id, $name)) {
            return new WP_Error('vault_warp_pull', 'Refusing that file.', array('status' => 400));
        }
        $path = Vault_Warp_Paths::set_dir($id) . '/' . $name;
        $real = realpath($path);
        $root = realpath(Vault_Warp_Paths::set_dir($id));
        if (!$real || !$root || strpos($real, $root . '/') !== 0 || !is_file($real)) {
            return new WP_Error('vault_warp_pull', 'File not found.', array('status' => 404));
        }
        $size = filesize($real);
        if ($offset > $size) {
            return new WP_Error('vault_warp_pull', 'Offset is past the end of the file.', array('status' => 416));
        }
        $fh = fopen($real, 'rb');
        if (!$fh) {
            return new WP_Error('vault_warp_pull', 'Could not read the file.', array('status' => 500));
        }
        fseek($fh, $offset);
        $body = fread($fh, self::CHUNK);
        fclose($fh);
        if ($body === false) {
            $body = '';
        }
        header('Content-Type: application/octet-stream');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Vault-Warp-Size: ' . $size);
        echo $body;
        exit;
    }

    /**
     * @param string $id
     * @param string $name
     * @return bool
     */
    private static function shared_file($id, $name) {
        if ($name === 'manifest.json') {
            return true;
        }
        $path = Vault_Warp_Paths::set_dir($id) . '/manifest.json';
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : array();
        return is_array($manifest) && isset($manifest['files']) && is_array($manifest['files']) && isset($manifest['files'][$name]);
    }
}
