<?php
/**
 * Purpose: Append job notes to a log file outside the public web root when possible.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-30
 * Version: 1.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Log {

    /**
     * @param string $line
     */
    public static function write($line) {
        $line = str_replace(array("\r", "\n"), ' ', (string) $line);
        $line = self::redact($line);
        if ($line === '') {
            return;
        }
        $path = Vault_Warp_Paths::log_file();
        $fresh = !is_file($path);
        file_put_contents($path, '[' . gmdate('c') . '] ' . $line . "\n", FILE_APPEND | LOCK_EX);
        if ($fresh || (fileperms($path) & 0077)) {
            @chmod($path, 0600);
        }
        self::trim($path);
    }

    /**
     * Drop passwords, tokens, and keys if a line includes them.
     *
     * @param string $line
     * @return string
     */
    private static function redact($line) {
        $line = preg_replace('/((?:pass(?:word|phrase)?|secret|token|api[_ ]?key|refresh)[^\\s]{0,24}\\s*[:=]\\s*)\\S+/i', '$1[redacted]', $line);
        $line = is_string($line) ? $line : '';
        $line = preg_replace('/hf1\.[A-Za-z0-9_-]+/', 'hf1.[redacted]', $line);
        $line = is_string($line) ? $line : '';
        $line = preg_replace('/(Authorization:\s*Bearer\s+)\S+/i', '$1[redacted]', $line);
        $line = is_string($line) ? $line : '';
        $line = preg_replace('/(X-Vault-Warp-Key:\s*)\S+/i', '$1[redacted]', $line);
        $line = is_string($line) ? $line : '';
        $line = preg_replace('/([a-z][a-z0-9+.-]*:\/\/)[^\/\s:@]+:[^\/\s@]+@/i', '$1[redacted]@', $line);
        return is_string($line) ? $line : '';
    }

    /**
     * Keep the newest part of a log that has grown past 8 MB.
     *
     * @param string $path
     */
    private static function trim($path) {
        if (!is_file($path) || filesize($path) < 8388608) {
            return;
        }
        $raw = file_get_contents($path, false, null, filesize($path) - 4194304);
        if (!is_string($raw)) {
            return;
        }
        $cut = strpos($raw, "\n");
        if ($cut !== false) {
            $raw = substr($raw, $cut + 1);
        }
        file_put_contents($path, $raw, LOCK_EX);
    }

    /**
     * @param int $lines
     * @return string
     */
    /**
     * The log a person reads. Job ids and raw file names are turned into words.
     *
     * @param string $text
     * @return string
     */
    public static function readable($text) {
        $text = (string) $text;
        $text = preg_replace_callback('/\[(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\+00:00|Z)\]/', function ($match) {
            $stamp = strtotime($match[1] . ' UTC');
            if (!$stamp) {
                return $match[0];
            }
            if (class_exists('Vault_Warp_Options')) {
                return '[' . Vault_Warp_Options::format_when($stamp) . ']';
            }
            return $match[0];
        }, $text);
        $text = preg_replace('/Started pull hf-\d{8}-\d{6}-[a-z0-9]{4} \(pull\)\./', 'Started a site copy.', $text);
        $text = preg_replace('/Started restore hf-\d{8}-\d{6}-[a-z0-9]{4} \([^)]*\)\./', 'Started a restore.', $text);
        $text = preg_replace('/Started send hf-\d{8}-\d{6}-[a-z0-9]{4} \([^)]*\)\./', 'Started a remote copy.', $text);
        $text = preg_replace('/Started backup hf-\d{8}-\d{6}-[a-z0-9]{4} \(schedule\)\./', 'Started a scheduled backup.', $text);
        $text = preg_replace('/Started backup hf-\d{8}-\d{6}-[a-z0-9]{4} \(pre-update\)\./', 'Started a pre-update backup.', $text);
        $text = preg_replace('/Started backup hf-\d{8}-\d{6}-[a-z0-9]{4} \([^)]*\)\./', 'Started a backup.', $text);
        $phases = array(
            'prepare' => 'Preparing the backup',
            'dump' => 'Copying the database',
            'encrypt' => 'Encrypting the database',
            'archive' => 'Copying files',
            'archive_inc' => 'Copying files that changed',
            'checksum' => 'Checking the files',
            'bundle' => 'Packing the download',
            'upload' => 'Copying to remote storage',
            'retain' => 'Removing old backups',
            'report' => 'Finishing the backup',
            'pull' => 'Copying from the source',
            'fetch' => 'Opening the backup',
            'verify' => 'Checking the files',
            'decrypt' => 'Decrypting the database',
            'files' => 'Restoring files',
            'db' => 'Restoring the database',
            'replace' => 'Updating the site address',
            'finish' => 'Finishing',
        );
        $text = preg_replace_callback('/\bPhase ([a-z_]+)\./', function ($match) use ($phases) {
            return isset($phases[$match[1]]) ? $phases[$match[1]] . '.' : $match[0];
        }, $text);
        $names = array(
            'database.sql.enc' => 'the encrypted database',
            'database.sql' => 'the database',
            'muplugins.zip' => 'must-use plugins',
            'plugins.zip' => 'plugins',
            'themes.zip' => 'themes',
            'uploads.zip' => 'uploads',
            'extra.zip' => 'other files',
            'increment.zip' => 'changed files',
            'increment.json' => 'the file list',
            'manifest.json' => 'the file list',
            'files.json' => 'the file list',
        );
        foreach ($names as $from => $to) {
            $text = str_replace($from, $to, $text);
        }
        $text = preg_replace_callback('/at byte (\d+) of (\d+)/', function ($match) {
            return 'at ' . self::amount($match[1]) . ' of ' . self::amount($match[2]);
        }, $text);
        $text = preg_replace_callback('/\bat byte (\d+)/', function ($match) {
            return 'at ' . self::amount($match[1]);
        }, $text);
        $text = str_replace('Updating URLs.', 'Updating the site address.', $text);
        $text = preg_replace('/Mailed the ([a-z ]+) report for hf-\d{8}-\d{6}-[a-z0-9]{4}/', 'Mailed the $1 report.', $text);
        $text = preg_replace('/\] hf-\d{8}-\d{6}-[a-z0-9]{4} /', '] ', $text);
        $text = preg_replace_callback('/\bhf-\d{8}-\d{6}-[a-z0-9]{4}\b/', function ($match) {
            if (!class_exists('Vault_Warp_Options')) {
                return '';
            }
            $name = Vault_Warp_Options::backup_name($match[0]);
            return is_string($name) && $name !== '' ? $name : '';
        }, $text);
        $text = str_replace(
            'Kept 1 backups that were already on this server. Retention will not remove them.',
            'Kept 1 backup that was already on this server. Retention will not remove it.',
            $text
        );
        $text = preg_replace('/[ ]{2,}/', ' ', $text);
        $text = preg_replace('/ for\s*\./', '.', $text);
        $text = preg_replace('/ +\./', '.', $text);
        return is_string($text) ? $text : '';
    }

    /**
     * @param int|string $bytes
     * @return string
     */
    private static function amount($bytes) {
        $bytes = (int) $bytes;
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return (string) (int) round($bytes / 1024) . ' KB';
        }
        return (string) $bytes . ' bytes';
    }

    public static function tail($lines) {
        $path = Vault_Warp_Paths::log_file();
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

    /**
     * Lines written for one backup. Capped so a mail attachment stays small.
     *
     * @param string $id
     * @return string
     */
    public static function for_job($id) {
        $id = (string) $id;
        $path = Vault_Warp_Paths::log_file();
        if ($id === '' || !is_file($path)) {
            return '';
        }
        $all = file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($all)) {
            return '';
        }
        $matched = array();
        foreach ($all as $line) {
            if (strpos($line, $id) !== false) {
                $matched[] = $line;
            }
        }
        if (count($matched) > 2000) {
            $matched = array_slice($matched, -2000);
        }
        return implode("\n", $matched);
    }
}
