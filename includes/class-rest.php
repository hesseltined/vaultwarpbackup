<?php
/**
 * Purpose: Let another Holdfast install pull one backup over HTTPS with a short-lived key.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_REST {

    const CHUNK = 4194304;

    public static function register() {
        register_rest_route('holdfast/v1', '/pull', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'manifest'),
            'permission_callback' => array(__CLASS__, 'allowed'),
        ));
        register_rest_route('holdfast/v1', '/pull-bytes', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'bytes'),
            'permission_callback' => array(__CLASS__, 'allowed'),
        ));
    }

    /**
     * @return bool
     */
    public static function allowed() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
        $rate_key = 'holdfast_rl_' . md5($ip);
        $hits = (int) get_transient($rate_key);
        if ($hits > 2000) {
            return false;
        }
        set_transient($rate_key, $hits + 1, HOUR_IN_SECONDS);
        $settings = Holdfast_Options::get();
        $key = isset($_SERVER['HTTP_X_HOLDFAST_KEY']) ? (string) $_SERVER['HTTP_X_HOLDFAST_KEY'] : '';
        if ($key === '' || (int) $settings['pull_expires'] < time() || $settings['pull_hash'] === '') {
            return false;
        }
        $calc = hash_hmac('sha256', $key, wp_salt('auth'));
        return hash_equals($settings['pull_hash'], $calc);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function manifest() {
        $settings = Holdfast_Options::get();
        $id = (string) $settings['pull_backup'];
        if (!holdfast_safe_id($id)) {
            return new WP_Error('holdfast_pull', 'No backup is shared.', array('status' => 404));
        }
        $dir = Holdfast_Paths::set_dir($id);
        $path = $dir . '/manifest.json';
        if (!file_exists($path)) {
            return new WP_Error('holdfast_pull', 'That backup is not on this server.', array('status' => 404));
        }
        $manifest = json_decode((string) file_get_contents($path), true);
        if (!is_array($manifest)) {
            return new WP_Error('holdfast_pull', 'The manifest is unreadable.', array('status' => 500));
        }
        $files = array();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $name => $info) {
                if (!holdfast_safe_filename($name)) {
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
        return rest_ensure_response(array('id' => $id, 'files' => $files));
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public static function bytes($request) {
        $settings = Holdfast_Options::get();
        $id = (string) $settings['pull_backup'];
        $name = (string) $request->get_param('file');
        $offset = max(0, (int) $request->get_param('offset'));
        if (!holdfast_safe_id($id) || !holdfast_safe_filename($name)) {
            return new WP_Error('holdfast_pull', 'Refusing that file.', array('status' => 400));
        }
        $path = Holdfast_Paths::set_dir($id) . '/' . $name;
        $real = realpath($path);
        $root = realpath(Holdfast_Paths::set_dir($id));
        if (!$real || !$root || strpos($real, $root . '/') !== 0 || !is_file($real)) {
            return new WP_Error('holdfast_pull', 'File not found.', array('status' => 404));
        }
        $size = filesize($real);
        if ($offset > $size) {
            return new WP_Error('holdfast_pull', 'Offset is past the end of the file.', array('status' => 416));
        }
        $fh = fopen($real, 'rb');
        if (!$fh) {
            return new WP_Error('holdfast_pull', 'Could not read the file.', array('status' => 500));
        }
        fseek($fh, $offset);
        $body = fread($fh, self::CHUNK);
        fclose($fh);
        if ($body === false) {
            $body = '';
        }
        header('Content-Type: application/octet-stream');
        header('X-Holdfast-Size: ' . $size);
        echo $body;
        exit;
    }
}
