<?php
/**
 * Purpose: Choose a backup directory outside the web root when the host allows it.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-30
 * Version: 1.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Paths {

    /** @var bool */
    private static $tightened = false;

    /**
     * @return string
     */
    public static function storage_dir() {
        $outside = dirname(ABSPATH) . '/vault-warp-data';
        if (self::usable_outside($outside)) {
            $dir = $outside;
        } else {
            $dir = WP_CONTENT_DIR . '/vault-warp-private';
            wp_mkdir_p($dir);
        }
        self::protect($dir);
        self::tighten($dir);
        return $dir;
    }

    /**
     * True when a file in the storage folder can be fetched over the web.
     * Apache honors the .htaccess deny. nginx ignores it and needs its own rule.
     *
     * @return bool
     */
    public static function exposed() {
        $dir = self::storage_dir();
        $content = rtrim(WP_CONTENT_DIR, '/') . '/';
        if (strpos($dir . '/', $content) !== 0) {
            return false;
        }
        $cached = get_transient('vault_warp_exposed');
        if ($cached === 'yes' || $cached === 'no') {
            return $cached === 'yes';
        }
        $name = 'probe-' . bin2hex(random_bytes(8)) . '.txt';
        $body = bin2hex(random_bytes(16));
        $path = $dir . '/' . $name;
        if (self::write_private($path, $body) === false) {
            return false;
        }
        $url = content_url(substr($dir, strlen($content)) . '/' . $name);
        $response = wp_remote_get($url, array('timeout' => 5, 'redirection' => 0, 'sslverify' => false));
        unlink($path);
        if (is_wp_error($response)) {
            set_transient('vault_warp_exposed', 'no', HOUR_IN_SECONDS);
            return false;
        }
        $open = (int) wp_remote_retrieve_response_code($response) === 200 && trim((string) wp_remote_retrieve_body($response)) === $body;
        set_transient('vault_warp_exposed', $open ? 'yes' : 'no', 12 * HOUR_IN_SECONDS);
        return $open;
    }

    /**
     * @param string $id
     * @return string
     */
    public static function set_dir($id) {
        $dir = self::set_path($id);
        if ($dir === '') {
            return '';
        }
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (is_dir($dir) && !is_link($dir)) {
            @chmod($dir, 0700);
        }
        return $dir;
    }

    /**
     * Path for one backup. Does not create the folder.
     *
     * @param string $id
     * @return string
     */
    public static function set_path($id) {
        if (!function_exists('vault_warp_safe_id') || !vault_warp_safe_id($id)) {
            return '';
        }
        return self::storage_dir() . '/sets/' . $id;
    }

    /**
     * Write a storage file and keep it private to the web server user.
     *
     * @param string $path
     * @param string $contents
     * @param int $flags
     * @return int|false
     */
    public static function write_private($path, $contents, $flags = 0) {
        $written = file_put_contents($path, $contents, $flags);
        if ($written !== false) {
            self::private_file($path);
        }
        return $written;
    }

    /**
     * @param string $path
     */
    public static function private_file($path) {
        if (is_string($path) && $path !== '' && is_file($path) && !is_link($path)) {
            @chmod($path, 0600);
            clearstatcache(true, $path);
        }
    }

    /**
     * @param string $dir
     */
    private static function tighten($dir) {
        if (self::$tightened) {
            if (is_dir($dir) && !is_link($dir)) {
                @chmod($dir, 0700);
            }
            return;
        }
        self::$tightened = true;
        self::tighten_tree($dir);
    }

    /**
     * @param string $dir
     */
    private static function tighten_tree($dir) {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        @chmod($dir, 0700);
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                self::tighten_tree($path);
            } else {
                self::private_file($path);
            }
        }
    }

    /**
     * @return string
     */
    public static function log_file() {
        $dir = self::storage_dir();
        self::protect($dir);
        return $dir . '/vault-warp.log';
    }

    /**
     * @param string $path
     * @return bool
     */
    public static function is_inside_storage($path) {
        $root = realpath(self::storage_dir());
        $real = realpath($path);
        if (!$root || !$real) {
            return false;
        }
        return $real === $root || strpos($real, $root . DIRECTORY_SEPARATOR) === 0 || strpos($real, $root . '/') === 0;
    }

    /**
     * @param string $path
     * @param string $root
     * @return bool
     */
    public static function is_under($path, $root) {
        $root_real = realpath($root);
        $dir = is_dir($path) ? $path : dirname($path);
        if (!file_exists($dir)) {
            return false;
        }
        $dir_real = realpath($dir);
        if (!$root_real || !$dir_real) {
            return false;
        }
        return $dir_real === $root_real || strpos($dir_real, rtrim($root_real, '/') . '/') === 0;
    }

    /**
     * @param string $dir
     */
    public static function protect($dir) {
        if (!is_dir($dir)) {
            return;
        }
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            self::write_private($htaccess, "Require all denied\nDeny from all\n");
        }
        $web = $dir . '/web.config';
        if (!file_exists($web)) {
            self::write_private($web, "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
        }
        $index = $dir . '/index.php';
        if (!file_exists($index)) {
            self::write_private($index, "<?php\n// Silence is intentional.\n");
        }
    }

    /**
     * @param string $dir
     */
    public static function delete_tree($dir) {
        $real = realpath($dir);
        if (!self::is_inside_storage($dir) || !is_dir($dir) || !$real || strpos($real, '/sets/') === false) {
            return;
        }
        self::wipe($dir);
    }

    /**
     * Remove the incremental unpack folder. It is not inside sets/.
     */
    public static function delete_inc_tmp() {
        $root = realpath(self::storage_dir());
        $tmp = self::storage_dir() . '/inc-tmp';
        if (!is_dir($tmp) || is_link($tmp)) {
            return;
        }
        $real = realpath($tmp);
        if (!$root || !$real || $real !== $root . '/inc-tmp') {
            return;
        }
        self::wipe($tmp);
    }

    /**
     * @param string $dir
     */
    private static function wipe($dir) {
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                self::wipe($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function usable_outside($path) {
        if (!wp_mkdir_p($path) || !is_writable($path)) {
            return false;
        }
        $real = realpath($path);
        $doc = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        if (!$real) {
            return false;
        }
        if (!$doc) {
            return true;
        }
        $doc = rtrim($doc, '/');
        return $real !== $doc && strpos($real, $doc . '/') !== 0;
    }
}
