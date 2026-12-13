<?php
/**
 * Purpose: Install newer Vault Warp releases from GitHub without wordpress.org.
 * Author: Doug Hesseltine
 * Created: 2026-12-01
 * Modified: 2026-12-12
 * Version: 1.1.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Update {

    const REPO = 'hesseltined/vaultwarpbackup';
    const ASSET = 'vault-warp.zip';
    const CACHE = 'vault_warp_release';

    public static function hooks() {
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'inject'));
        add_filter('plugins_api', array(__CLASS__, 'info'), 20, 3);
        add_filter('auto_update_plugin', array(__CLASS__, 'allow_auto'), 10, 2);
        add_action('init', array(__CLASS__, 'remember_auto'));
    }

    /**
     * Show the Updates toggle as on. A wp-config constant can still stop the install.
     */
    public static function remember_auto() {
        if (get_option('vault_warp_auto_ready') === '1') {
            return;
        }
        $file = plugin_basename(VAULT_WARP_FILE);
        if (is_multisite()) {
            $auto = get_site_option('auto_update_plugins', array());
            if (!is_array($auto)) {
                $auto = array();
            }
            if (!in_array($file, $auto, true)) {
                $auto[] = $file;
                update_site_option('auto_update_plugins', $auto);
            }
        } else {
            $auto = get_option('auto_update_plugins', array());
            if (!is_array($auto)) {
                $auto = array();
            }
            if (!in_array($file, $auto, true)) {
                $auto[] = $file;
                update_option('auto_update_plugins', $auto);
            }
        }
        update_option('vault_warp_auto_ready', '1', false);
    }

    /**
     * @param mixed $update
     * @param object $item
     * @return mixed
     */
    public static function allow_auto($update, $item) {
        if (self::disabled()) {
            return $update;
        }
        $plugin = is_object($item) && isset($item->plugin) ? (string) $item->plugin : '';
        if ($plugin === plugin_basename(VAULT_WARP_FILE)) {
            return true;
        }
        return $update;
    }

    /**
     * @param object $transient
     * @return object
     */
    public static function inject($transient) {
        if (!is_object($transient)) {
            $transient = new stdClass();
        }
        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = array();
        }
        $file = plugin_basename(VAULT_WARP_FILE);
        $release = self::release();
        if ($release['version'] === '' || version_compare($release['version'], VAULT_WARP_VERSION, '<=')) {
            unset($transient->response[$file]);
            return $transient;
        }
        $transient->response[$file] = (object) array(
            'id' => 'vault-warp',
            'slug' => 'vault-warp',
            'plugin' => $file,
            'new_version' => $release['version'],
            'url' => 'https://github.com/' . self::REPO,
            'package' => $release['package'],
            'requires' => '5.8',
            'requires_php' => '7.4',
            'tested' => '7.1',
        );
        return $transient;
    }

    /**
     * @param mixed $result
     * @param string $action
     * @param object $args
     * @return mixed
     */
    public static function info($result, $action, $args) {
        if ($action !== 'plugin_information' || !is_object($args) || !isset($args->slug) || $args->slug !== 'vault-warp') {
            return $result;
        }
        $release = self::release();
        $version = $release['version'] !== '' ? $release['version'] : VAULT_WARP_VERSION;
        $notes = $release['notes'] !== '' ? $release['notes'] : 'See the GitHub releases.';
        return (object) array(
            'name' => 'Vault Warp Backup',
            'slug' => 'vault-warp',
            'version' => $version,
            'author' => 'Doug Hesseltine',
            'homepage' => 'https://github.com/' . self::REPO,
            'requires' => '5.8',
            'tested' => '7.1',
            'requires_php' => '7.4',
            'download_link' => $release['package'],
            'sections' => array(
                'description' => 'Back up this WordPress site, restore it, and move it to another install.',
                'changelog' => $notes,
            ),
        );
    }

    /**
     * Drop the maintenance file this attempt created. A failed cron update
     * otherwise leaves the public site on the WordPress maintenance screen.
     *
     * @param int $started Unix time just before the upgrader ran.
     */
    private static function release_maintenance($started) {
        $path = ABSPATH . '.maintenance';
        if (!is_file($path)) {
            return;
        }
        $mtime = filemtime($path);
        if ($mtime !== false && $mtime >= ($started - 2)) {
            unlink($path);
        }
    }

    /**
     * Install a newer release from the hourly schedule. Skips a running backup or restore.
     *
     * @return bool True when an install was attempted.
     */
    public static function maybe_install() {
        if (self::disabled() || Vault_Warp_Job::active()) {
            return false;
        }
        $release = self::release();
        if ($release['version'] === '' || $release['package'] === '' || version_compare($release['version'], VAULT_WARP_VERSION, '<=')) {
            return false;
        }
        $tried = get_option('vault_warp_update_try');
        if (is_array($tried) && isset($tried['version'], $tried['at']) && $tried['version'] === $release['version'] && (time() - (int) $tried['at']) < 6 * HOUR_IN_SECONDS) {
            return false;
        }
        update_option('vault_warp_update_try', array('version' => $release['version'], 'at' => time()), false);
        $error = self::run_upgrade($release);
        if ($error === '') {
            delete_option('vault_warp_update_try');
            Vault_Warp_Log::write('Installed Vault Warp ' . $release['version'] . '.');
        } else {
            Vault_Warp_Log::write('Vault Warp update did not finish. ' . $error);
        }
        return true;
    }

    /**
     * Install the newest GitHub release now. Used when Central queues an update.
     *
     * @return string Empty on success, busy while a backup is running, or a short error.
     */
    public static function install_now() {
        if (self::disabled()) {
            return 'Updates are turned off on this site.';
        }
        if (Vault_Warp_Job::active()) {
            return 'busy';
        }
        delete_site_transient(self::CACHE);
        $release = self::release();
        if ($release['version'] === '' || $release['package'] === '') {
            return 'No newer release was found.';
        }
        if (version_compare($release['version'], VAULT_WARP_VERSION, '<=')) {
            return 'This site is already on the newest release.';
        }
        update_option('vault_warp_update_try', array('version' => $release['version'], 'at' => time()), false);
        $error = self::run_upgrade($release);
        if ($error === '') {
            delete_option('vault_warp_update_try');
            Vault_Warp_Log::write('Central installed Vault Warp ' . $release['version'] . '.');
            return '';
        }
        Vault_Warp_Log::write('Central update did not finish. ' . $error);
        return $error;
    }

    /**
     * @param array{version:string,package:string,notes:string} $release
     * @return string
     */
    private static function run_upgrade($release) {
        if (!is_writable(dirname(VAULT_WARP_FILE))) {
            return 'The plugin folder is not writable.';
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        delete_site_transient('update_plugins');
        wp_update_plugins();
        $started = time();
        $skin = new Automatic_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $result = $upgrader->upgrade(plugin_basename(VAULT_WARP_FILE));
        self::release_maintenance($started);
        if ($result === true) {
            return '';
        }
        $message = is_wp_error($result) ? $result->get_error_message() : '';
        if ($message === '') {
            $notes = $skin->get_upgrade_messages();
            $message = $notes ? (string) end($notes) : 'The updater did not replace the plugin.';
        }
        $message = trim(preg_replace('/\s+/', ' ', $message));
        if (strlen($message) > 80) {
            $message = substr($message, 0, 77) . '...';
        }
        return $message === '' ? 'The updater did not replace the plugin.' : $message;
    }

    /**
     * @return array{version:string,package:string,notes:string}
     */
    public static function release() {
        $cached = get_site_transient(self::CACHE);
        if (is_array($cached) && isset($cached['version'], $cached['package'], $cached['notes'])) {
            return $cached;
        }
        $found = array(
            'version' => '',
            'package' => '',
            'notes' => '',
        );
        $response = wp_remote_get(
            'https://api.github.com/repos/' . self::REPO . '/releases/latest',
            array(
                'timeout' => 15,
                'redirection' => 2,
                'headers' => array(
                    'Accept' => 'application/vnd.github+json',
                    'User-Agent' => 'VaultWarp/' . VAULT_WARP_VERSION,
                ),
            )
        );
        if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if (is_array($data)) {
                $version = isset($data['tag_name']) ? ltrim((string) $data['tag_name'], 'vV') : '';
                $package = '';
                if (!empty($data['assets']) && is_array($data['assets'])) {
                    foreach ($data['assets'] as $asset) {
                        if (!is_array($asset) || (isset($asset['name']) ? (string) $asset['name'] : '') !== self::ASSET) {
                            continue;
                        }
                        $url = isset($asset['browser_download_url']) ? (string) $asset['browser_download_url'] : '';
                        if (self::package_ok($url)) {
                            $package = $url;
                        }
                    }
                }
                if ($version !== '' && $package !== '') {
                    $found['version'] = $version;
                    $found['package'] = $package;
                    $found['notes'] = isset($data['body']) ? wp_strip_all_tags((string) $data['body']) : '';
                }
            }
        }
        $ttl = $found['version'] !== '' ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS;
        set_site_transient(self::CACHE, $found, $ttl);
        return $found;
    }

    /**
     * @param string $url
     * @return bool
     */
    private static function package_ok($url) {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || strtolower((string) $parts['scheme']) !== 'https') {
            return false;
        }
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        $prefix = '/' . self::REPO . '/releases/download/';
        if ($host !== 'github.com' || strncmp($path, $prefix, strlen($prefix)) !== 0) {
            return false;
        }
        return substr($path, -strlen('/' . self::ASSET)) === '/' . self::ASSET;
    }

    /**
     * @return bool
     */
    private static function disabled() {
        return defined('VAULT_WARP_AUTO_UPDATE') && !VAULT_WARP_AUTO_UPDATE;
    }
}
