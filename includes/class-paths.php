<?php
/**
 * Purpose: Choose a backup directory outside the web root when the host allows it.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_Paths {

    /**
     * @return string
     */
    public static function storage_dir() {
        $outside = dirname(ABSPATH) . '/holdfast-data';
        if (self::usable_outside($outside)) {
            return $outside;
        }
        $fallback = WP_CONTENT_DIR . '/holdfast-private';
        wp_mkdir_p($fallback);
        self::protect($fallback);
        return $fallback;
    }

    /**
     * @param string $id
     * @return string
     */
    public static function set_dir($id) {
        $dir = self::storage_dir() . '/sets/' . $id;
        wp_mkdir_p($dir);
        return $dir;
    }

    /**
     * @return string
     */
    public static function log_file() {
        $dir = self::storage_dir();
        self::protect($dir);
        return $dir . '/holdfast.log';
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
            file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
        $web = $dir . '/web.config';
        if (!file_exists($web)) {
            file_put_contents($web, "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
        }
        $index = $dir . '/index.php';
        if (!file_exists($index)) {
            file_put_contents($index, "<?php\n// Silence is intentional.\n");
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
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::delete_tree($path);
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
