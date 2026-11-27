<?php
/**
 * Purpose: Append job notes to a log file outside the public web root when possible.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_Log {

    /**
     * @param string $line
     */
    public static function write($line) {
        $line = str_replace(array("\r", "\n"), ' ', (string) $line);
        $path = Holdfast_Paths::log_file();
        file_put_contents($path, '[' . gmdate('c') . '] ' . $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * @param int $lines
     * @return string
     */
    public static function tail($lines) {
        $path = Holdfast_Paths::log_file();
        if (!file_exists($path)) {
            return '';
        }
        $all = file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($all)) {
            return '';
        }
        $slice = array_slice($all, -1 * max(1, (int) $lines));
        return implode("\n", $slice);
    }
}
