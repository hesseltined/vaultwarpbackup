<?php
/**
 * Purpose: Run resumable backup, restore, and site-to-site copy jobs.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_Job {

    const JOB = 'holdfast_job';
    const LOCK = 'holdfast_lock';

    /**
     * @param array<string, mixed> $args
     * @return true|WP_Error
     */
    public static function start($args) {
        $current = get_option(self::JOB);
        if (is_array($current) && isset($current['phase']) && $current['phase'] !== 'error') {
            return new WP_Error('holdfast_busy', 'A backup or restore is already running.');
        }
        $type = isset($args['type']) ? $args['type'] : 'backup';
        $job = array(
            'id' => 'hf-' . gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4),
            'type' => $type,
            'phase' => $type === 'backup' ? 'prepare' : ($type === 'pull' ? 'pull' : 'fetch'),
            'created' => time(),
            'reason' => isset($args['reason']) ? sanitize_text_field($args['reason']) : 'manual',
            'incremental' => !empty($args['incremental']) ? 1 : 0,
            'backup_id' => isset($args['backup_id']) ? sanitize_text_field($args['backup_id']) : '',
            'components' => isset($args['components']) && is_array($args['components']) ? array_values($args['components']) : array('database', 'plugins', 'themes', 'uploads', 'extra'),
            'old_url' => isset($args['old_url']) ? esc_url_raw($args['old_url']) : '',
            'new_url' => isset($args['new_url']) ? esc_url_raw($args['new_url']) : '',
            'pull_url' => isset($args['pull_url']) ? esc_url_raw($args['pull_url']) : '',
            'up_dest' => 0,
            'up_file' => 0,
        );
        if (!empty($args['passphrase'])) {
            $job['passphrase'] = (string) $args['passphrase'];
        }
        if (!empty($args['pull_key'])) {
            $job['pull_key'] = (string) $args['pull_key'];
        }
        if ($type === 'pull') {
            $parts = wp_parse_url($job['pull_url']);
            if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https') {
                return new WP_Error('holdfast_https', 'Site-to-site copy needs an https address.');
            }
        }
        update_option(self::JOB, $job, false);
        Holdfast_Log::write('Started ' . $type . ' ' . $job['id'] . ' (' . $job['reason'] . ').');
        wp_schedule_single_event(time() + 1, 'holdfast_tick');
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }
        return true;
    }

    /**
     * @return bool
     */
    public static function active() {
        $job = get_option(self::JOB);
        return is_array($job) && isset($job['phase']) && $job['phase'] !== 'error';
    }

    public static function dismiss() {
        $job = get_option(self::JOB);
        if (is_array($job)) {
            self::clear_maintenance();
        }
        delete_option(self::JOB);
        delete_option(self::LOCK);
    }

    public static function tick() {
        $lock = (int) get_option(self::LOCK, 0);
        if ($lock && (time() - $lock) < 90) {
            return;
        }
        update_option(self::LOCK, time(), false);
        $job = get_option(self::JOB);
        if (!is_array($job) || empty($job['phase']) || $job['phase'] === 'error') {
            delete_option(self::LOCK);
            return;
        }
        $deadline = time() + ((defined('WP_CLI') && WP_CLI) ? 25 : 12);
        $network = array('upload', 'fetch', 'pull');
        do {
            $job = self::step($job, $deadline);
            if (!is_array($job) || $job['phase'] === 'error') {
                break;
            }
            if (in_array($job['phase'], $network, true)) {
                break;
            }
        } while (time() < $deadline && $job['phase'] !== 'done');
        delete_option(self::LOCK);
        $left = get_option(self::JOB);
        if (is_array($left) && $left['phase'] !== 'error') {
            wp_schedule_single_event(time() + 15, 'holdfast_tick');
        }
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function step($job, $deadline) {
        if (in_array($job['phase'], array('fetch', 'verify', 'decrypt', 'files', 'db', 'replace', 'finish', 'pull'), true)) {
            self::touch_maintenance();
        }
        switch ($job['phase']) {
            case 'prepare':
                return self::prepare($job);
            case 'dump':
                return self::dump($job, $deadline);
            case 'encrypt':
                return self::encrypt($job);
            case 'archive':
                return self::archive($job, $deadline, false);
            case 'archive_inc':
                return self::archive($job, $deadline, true);
            case 'checksum':
                return self::checksum($job);
            case 'bundle':
                return self::bundle($job);
            case 'upload':
                return self::upload($job);
            case 'retain':
                return self::retain($job);
            case 'report':
                return self::report($job);
            case 'pull':
                return self::pull($job);
            case 'fetch':
                return self::fetch($job);
            case 'verify':
                return self::verify($job);
            case 'decrypt':
                return self::decrypt($job);
            case 'files':
                return self::restore_files($job, $deadline);
            case 'db':
                return self::restore_db($job, $deadline);
            case 'replace':
                return self::replace_urls($job, $deadline);
            case 'finish':
                return self::finish($job);
            default:
                return self::fail($job, 'Unknown job phase.');
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function prepare($job) {
        $settings = Holdfast_Options::get();
        $dir = Holdfast_Paths::set_dir($job['id']);
        Holdfast_Paths::protect(Holdfast_Paths::storage_dir());
        $parent = '';
        if (!empty($job['incremental']) && $job['reason'] !== 'pre-update') {
            $parent = self::latest_inventory_id();
            if ($parent === '') {
                $job['incremental'] = 0;
                Holdfast_Log::write('No earlier file list. This run copies every file.');
            }
        } else {
            $job['incremental'] = 0;
        }
        $job['parent_id'] = $parent;
        $job['anonymized'] = !empty($settings['anonymize']) ? 1 : 0;
        $state = array(
            'dump_started' => 0,
            'table_i' => 0,
            'pk' => '',
            'comp_i' => 0,
            'stack' => array(),
            'components' => self::component_plan($settings),
        );
        self::save_state($dir, $state);
        $manifest = self::blank_manifest($job, $settings);
        self::write_manifest($dir, $manifest);
        $job['phase'] = 'dump';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function dump($job, $deadline) {
        global $wpdb;
        $settings = Holdfast_Options::get();
        $dir = Holdfast_Paths::set_dir($job['id']);
        $state = self::state($dir);
        $file = $dir . '/database.sql';
        if (empty($state['dump_started'])) {
            $state['tables'] = self::tables($settings);
            $fh = fopen($file, 'wb');
            if (!$fh) {
                return self::fail($job, 'Could not create the database dump.');
            }
            fwrite($fh, "-- Holdfast dump\nSET foreign_key_checks = 0;\n");
            if (!empty($wpdb->charset) && preg_match('/^[A-Za-z0-9]+$/', $wpdb->charset)) {
                fwrite($fh, 'SET NAMES ' . $wpdb->charset . ";\n");
            }
            fclose($fh);
            $state['dump_started'] = 1;
            $state['table_i'] = 0;
            $state['pk'] = '';
        }
        $fh = fopen($file, 'ab');
        if (!$fh) {
            return self::fail($job, 'Could not append to the database dump.');
        }
        $tables = isset($state['tables']) ? $state['tables'] : array();
        while (time() < $deadline && $state['table_i'] < count($tables)) {
            $table = $tables[$state['table_i']];
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                $state['table_i']++;
                continue;
            }
            if (empty($state['schema'][$table])) {
                $create = $wpdb->get_row('SHOW CREATE TABLE `' . $table . '`', ARRAY_N);
                fwrite($fh, 'DROP TABLE IF EXISTS `' . $table . "`;\n");
                if ($create && isset($create[1])) {
                    fwrite($fh, $create[1] . ";\n");
                }
                $state['schema'][$table] = 1;
            }
            $pk = self::numeric_pk($table);
            if ($pk !== '' && $state['pk'] !== '') {
                $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $table . '` WHERE `' . $pk . '` > %d ORDER BY `' . $pk . '` ASC LIMIT 80', (int) $state['pk']), ARRAY_A);
            } elseif ($pk !== '') {
                $rows = $wpdb->get_results('SELECT * FROM `' . $table . '` ORDER BY `' . $pk . '` ASC LIMIT 80', ARRAY_A);
            } else {
                $offset = isset($state['offset'][$table]) ? (int) $state['offset'][$table] : 0;
                $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $table . '` LIMIT 80 OFFSET %d', $offset), ARRAY_A);
                $state['offset'][$table] = $offset;
            }
            if (!is_array($rows)) {
                fclose($fh);
                return self::fail($job, 'Database read failed on ' . $table . '.');
            }
            if (!$rows) {
                $state['table_i']++;
                $state['pk'] = '';
                continue;
            }
            foreach ($rows as $row) {
                if (!empty($settings['anonymize'])) {
                    $row = self::anonymize_row($table, $row, $wpdb->prefix);
                }
                fwrite($fh, self::insert_sql($table, $row));
                if ($pk !== '' && isset($row[$pk])) {
                    $state['pk'] = (string) $row[$pk];
                }
            }
            if ($pk === '') {
                $state['offset'][$table] += count($rows);
            }
            if (count($rows) < 80) {
                $state['table_i']++;
                $state['pk'] = '';
            }
            if ($state['pk'] === '' && $pk !== '') {
                continue;
            }
        }
        fclose($fh);
        self::save_state($dir, $state);
        if ($state['table_i'] >= count($tables)) {
            $job['phase'] = !empty($settings['encrypt']) ? 'encrypt' : (!empty($job['incremental']) ? 'archive_inc' : 'archive');
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function encrypt($job) {
        $settings = Holdfast_Options::get();
        $dir = Holdfast_Paths::set_dir($job['id']);
        $result = holdfast_encrypt_file($dir . '/database.sql', $dir . '/database.sql.enc', (string) $settings['passphrase']);
        if ($result !== true) {
            return self::fail($job, $result);
        }
        unlink($dir . '/database.sql');
        $job['encrypted'] = 1;
        $job['phase'] = !empty($job['incremental']) ? 'archive_inc' : 'archive';
        self::save_job($job);
        Holdfast_Log::write('Encrypted the database archive.');
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @param bool $incremental
     * @return array<string, mixed>
     */
    private static function archive($job, $deadline, $incremental) {
        if (!class_exists('ZipArchive')) {
            return self::fail($job, 'PHP zip is not installed, so files cannot be packed.');
        }
        $dir = Holdfast_Paths::set_dir($job['id']);
        $state = self::state($dir);
        $components = isset($state['components']) ? $state['components'] : array();
        if ($incremental && empty($state['parent_map'])) {
            $parent_dir = Holdfast_Paths::set_dir($job['parent_id']);
            $raw = file_exists($parent_dir . '/files.json') ? file_get_contents($parent_dir . '/files.json') : '';
            $map = json_decode((string) $raw, true);
            if (!is_array($map)) {
                return self::fail($job, 'The earlier file list is missing. Run a full backup.');
            }
            $state['parent_map'] = $map;
        }
        if ($state['comp_i'] >= count($components)) {
            return self::finish_archive($job, $dir, $state, $incremental);
        }
        $comp = $components[$state['comp_i']];
        $zip_name = $incremental ? 'increment.zip' : $comp['zip'];
        $zip_path = $dir . '/' . $zip_name;
        $zip = new ZipArchive();
        if ($zip->open($zip_path, ZipArchive::CREATE) !== true) {
            return self::fail($job, 'Could not open ' . $zip_name);
        }
        $exclude = self::exclude_lines();
        if (empty($state['stack']) && empty($state['stack_ready'])) {
            $state['stack'] = self::initial_stack($comp);
            $state['stack_ready'] = 1;
        }
        while (time() < $deadline && !empty($state['stack'])) {
            $top = count($state['stack']) - 1;
            $frame = $state['stack'][$top];
            if (!empty($frame['file'])) {
                self::add_file($zip, $frame['file'], $frame['rel'], $comp['prefix'], $dir, $incremental, $state);
                array_pop($state['stack']);
                continue;
            }
            if (!isset($frame['entries'])) {
                $entries = scandir($frame['dir']);
                $frame['entries'] = is_array($entries) ? array_values(array_diff($entries, array('.', '..'))) : array();
                $frame['index'] = 0;
                $state['stack'][$top] = $frame;
            }
            if ($frame['index'] >= count($frame['entries'])) {
                array_pop($state['stack']);
                continue;
            }
            $name = $frame['entries'][$frame['index']];
            $frame['index']++;
            $state['stack'][$top] = $frame;
            $full = $frame['dir'] . '/' . $name;
            $rel = $frame['rel'] === '' ? $name : $frame['rel'] . '/' . $name;
            if (is_link($full) || self::excluded($rel, $exclude) || self::in_storage($full)) {
                continue;
            }
            if (is_dir($full)) {
                $state['stack'][] = array('dir' => $full, 'rel' => $rel);
                continue;
            }
            if (is_file($full)) {
                self::add_file($zip, $full, $rel, $comp['prefix'], $dir, $incremental, $state);
            }
        }
        $zip->close();
        if (empty($state['stack'])) {
            $state['comp_i']++;
            $state['stack_ready'] = 0;
        }
        self::save_state($dir, $state);
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param string $dir
     * @param array<string, mixed> $state
     * @param bool $incremental
     * @return array<string, mixed>
     */
    private static function finish_archive($job, $dir, $state, $incremental) {
        if ($incremental) {
            $parent = isset($state['parent_map']) && is_array($state['parent_map']) ? $state['parent_map'] : array();
            $seen = array();
            if (file_exists($dir . '/seen.txt')) {
                $lines = file($dir . '/seen.txt', FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $seen[$line] = true;
                    }
                }
            }
            $changed = array();
            if (file_exists($dir . '/changed.jsonl')) {
                $lines = file($dir . '/changed.jsonl', FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $row = json_decode($line, true);
                        if (is_array($row) && isset($row['p'])) {
                            $changed[$row['p']] = array('size' => $row['s'], 'sha256' => $row['h']);
                        }
                    }
                }
            }
            $deleted = array();
            $merged = $parent;
            foreach ($parent as $path => $meta) {
                if (!isset($seen[$path])) {
                    $deleted[] = $path;
                    unset($merged[$path]);
                }
            }
            foreach ($changed as $path => $meta) {
                $merged[$path] = $meta;
            }
            file_put_contents($dir . '/files.json', wp_json_encode($merged));
            file_put_contents($dir . '/increment.json', wp_json_encode(array(
                'parent_id' => $job['parent_id'],
                'deleted' => $deleted,
            )));
        } else {
            $map = array();
            if (file_exists($dir . '/files.jsonl')) {
                $lines = file($dir . '/files.jsonl', FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $row = json_decode($line, true);
                        if (is_array($row) && isset($row['p'])) {
                            $map[$row['p']] = array('size' => $row['s'], 'sha256' => $row['h']);
                        }
                    }
                }
            }
            file_put_contents($dir . '/files.json', wp_json_encode($map));
        }
        unset($state['parent_map']);
        self::save_state($dir, $state);
        $job['phase'] = 'checksum';
        self::save_job($job);
        return $job;
    }

    /**
     * @param ZipArchive $zip
     * @param string $full
     * @param string $rel
     * @param string $prefix
     * @param string $dir
     * @param bool $incremental
     * @param array<string, mixed> $state
     */
    private static function add_file($zip, $full, $rel, $prefix, $dir, $incremental, &$state) {
        $rel = str_replace('\\', '/', $rel);
        $key = $prefix . '/' . $rel;
        $hash = hash_file('sha256', $full);
        $size = filesize($full);
        file_put_contents($dir . '/seen.txt', $key . "\n", FILE_APPEND);
        if ($incremental) {
            $parent = isset($state['parent_map'][$key]) ? $state['parent_map'][$key] : null;
            $same = is_array($parent) && isset($parent['sha256']) && $parent['sha256'] === $hash && (int) $parent['size'] === (int) $size;
            if ($same) {
                return;
            }
            $zip->addFile($full, $key);
            file_put_contents($dir . '/changed.jsonl', wp_json_encode(array('p' => $key, 's' => $size, 'h' => $hash)) . "\n", FILE_APPEND);
            return;
        }
        $zip->addFile($full, $rel);
        file_put_contents($dir . '/files.jsonl', wp_json_encode(array('p' => $key, 's' => $size, 'h' => $hash)) . "\n", FILE_APPEND);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function checksum($job) {
        $dir = Holdfast_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        $files = array();
        foreach (self::payload_names() as $name) {
            $path = $dir . '/' . $name;
            if (!file_exists($path)) {
                continue;
            }
            $files[$name] = array(
                'sha256' => hash_file('sha256', $path),
                'bytes' => filesize($path),
            );
        }
        $manifest['files'] = $files;
        $manifest['complete'] = true;
        $manifest['incremental'] = !empty($job['incremental']);
        $manifest['parent_id'] = isset($job['parent_id']) ? $job['parent_id'] : '';
        $manifest['encrypted'] = !empty($job['encrypted']);
        $manifest['anonymized'] = !empty($job['anonymized']);
        self::write_manifest($dir, $manifest);
        $job['phase'] = 'bundle';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function bundle($job) {
        $dir = Holdfast_Paths::set_dir($job['id']);
        if (!class_exists('ZipArchive')) {
            return self::fail($job, 'PHP zip is not installed, so the download bundle cannot be built.');
        }
        $zip = new ZipArchive();
        if ($zip->open($dir . '/bundle.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return self::fail($job, 'Could not create the download bundle.');
        }
        $manifest = self::read_manifest($dir);
        $zip->addFile($dir . '/manifest.json', 'manifest.json');
        foreach ($manifest['files'] as $name => $info) {
            if (holdfast_safe_filename($name) && file_exists($dir . '/' . $name)) {
                $zip->addFile($dir . '/' . $name, $name);
            }
        }
        $zip->close();
        $job['phase'] = 'upload';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function upload($job) {
        $settings = Holdfast_Options::get();
        $destinations = array_values($settings['destinations']);
        $dir = Holdfast_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        $files = array_keys($manifest['files']);
        $files[] = 'manifest.json';
        $dest_i = isset($job['up_dest']) ? (int) $job['up_dest'] : 0;
        $file_i = isset($job['up_file']) ? (int) $job['up_file'] : 0;
        if ($dest_i >= count($destinations)) {
            $job['phase'] = 'retain';
            self::save_job($job);
            return $job;
        }
        $dest = $destinations[$dest_i];
        if ($dest === 'local') {
            $job['up_dest'] = $dest_i + 1;
            $job['up_file'] = 0;
            self::clear_upload_state($job);
            self::save_job($job);
            return $job;
        }
        if ($file_i >= count($files)) {
            $job['up_dest'] = $dest_i + 1;
            $job['up_file'] = 0;
            self::clear_upload_state($job);
            self::save_job($job);
            return $job;
        }
        $name = $files[$file_i];
        $state = array(
            'offset' => isset($job['up_offset']) ? (int) $job['up_offset'] : 0,
            'upload_id' => isset($job['up_id']) ? $job['up_id'] : '',
            'parts' => isset($job['up_parts']) ? $job['up_parts'] : array(),
            'session' => isset($job['up_session']) ? $job['up_session'] : '',
        );
        $result = Holdfast_Storage::upload_chunk($dest, $settings, $job['id'], $name, $dir . '/' . $name, $state);
        if (!empty($result['error'])) {
            return self::fail($job, $result['error']);
        }
        if (empty($result['done'])) {
            $job['up_offset'] = isset($result['offset']) ? $result['offset'] : 0;
            $job['up_id'] = isset($result['upload_id']) ? $result['upload_id'] : '';
            $job['up_parts'] = isset($result['parts']) ? $result['parts'] : array();
            $job['up_session'] = isset($result['session']) ? $result['session'] : '';
            self::save_job($job);
            return $job;
        }
        if (!empty($result['file_id'])) {
            if (!isset($job['remote']) || !is_array($job['remote'])) {
                $job['remote'] = array();
            }
            if (!isset($job['remote'][$dest])) {
                $job['remote'][$dest] = array();
            }
            $job['remote'][$dest][$name] = $result['file_id'];
        }
        $job['up_file'] = $file_i + 1;
        self::clear_upload_state($job);
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function clear_upload_state(&$job) {
        $job['up_offset'] = 0;
        $job['up_id'] = '';
        $job['up_parts'] = array();
        $job['up_session'] = '';
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function retain($job) {
        self::record_catalog($job);
        $settings = Holdfast_Options::get();
        $rules = array(
            'mode' => $settings['retention_mode'],
            'count' => $settings['retention_count'],
            'daily_days' => $settings['retention_daily_days'],
            'weekly_weeks' => $settings['retention_weekly_weeks'],
        );
        $protected = array($job['id'], (string) $settings['pull_backup']);
        $drop = holdfast_retention_plan(Holdfast_Options::catalog(), $rules, time(), $protected);
        foreach ($drop as $id) {
            self::delete_backup_files($id);
            Holdfast_Options::remove_backup($id);
            Holdfast_Log::write('Removed old backup ' . $id);
        }
        $job['phase'] = 'report';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function report($job) {
        $settings = Holdfast_Options::get();
        $settings['last_success'] = time();
        Holdfast_Options::update($settings);
        $dir = Holdfast_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        if (!empty($settings['email']) && !empty($settings['email_success'])) {
            $lines = array('Holdfast finished backup ' . $job['id'] . '.');
            if (!empty($manifest['files']) && is_array($manifest['files'])) {
                foreach ($manifest['files'] as $name => $info) {
                    $lines[] = $name . '  ' . (isset($info['sha256']) ? $info['sha256'] : '');
                }
            }
            wp_mail($settings['email'], 'Holdfast backup finished', implode("\n", $lines));
        }
        Holdfast_Log::write('Finished backup ' . $job['id']);
        if (!in_array('local', $settings['destinations'], true)) {
            Holdfast_Paths::delete_tree($dir);
        }
        set_transient('holdfast_flash', array('Backup ' . $job['id'] . ' finished.'), 120);
        delete_option(self::JOB);
        $job['phase'] = 'done';
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function pull($job) {
        $base = rtrim($job['pull_url'], '/');
        $job['backup_id'] = $job['id'];
        $dir = Holdfast_Paths::set_dir($job['id']);
        $state = self::state($dir);
        if (empty($state['pull_files'])) {
            $response = wp_remote_get($base . '/wp-json/holdfast/v1/pull', array(
                'headers' => array('X-Holdfast-Key' => $job['pull_key']),
                'timeout' => 60,
            ));
            if (is_wp_error($response)) {
                return self::fail($job, $response->get_error_message());
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if ($code >= 300 || !is_array($data) || empty($data['files'])) {
                return self::fail($job, 'The other site did not share a backup. HTTP ' . $code);
            }
            $state['pull_files'] = $data['files'];
            $state['pull_i'] = 0;
            $state['pull_offset'] = 0;
            self::save_state($dir, $state);
            self::save_job($job);
            return $job;
        }
        $files = $state['pull_files'];
        $index = (int) $state['pull_i'];
        if ($index >= count($files)) {
            unset($job['pull_key']);
            $job['phase'] = 'verify';
            self::save_job($job);
            return $job;
        }
        $file = $files[$index];
        $name = isset($file['name']) ? $file['name'] : '';
        if (!holdfast_safe_filename($name)) {
            return self::fail($job, 'The other site offered an unsafe file name.');
        }
        $offset = (int) $state['pull_offset'];
        $response = wp_remote_get($base . '/wp-json/holdfast/v1/pull-bytes?file=' . rawurlencode($name) . '&offset=' . $offset, array(
            'headers' => array('X-Holdfast-Key' => $job['pull_key']),
            'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return self::fail($job, $response->get_error_message());
        }
        if ((int) wp_remote_retrieve_response_code($response) >= 300) {
            return self::fail($job, 'Download from the other site failed for ' . $name);
        }
        $body = (string) wp_remote_retrieve_body($response);
        $target = Holdfast_Paths::set_dir($job['backup_id']) . '/' . $name;
        file_put_contents($target, $body, $offset === 0 ? 0 : FILE_APPEND);
        $offset += strlen($body);
        $total = (int) wp_remote_retrieve_header($response, 'x-holdfast-size');
        if ($body === '' || ($total > 0 && $offset >= $total) || strlen($body) < 4194304) {
            $state['pull_i'] = $index + 1;
            $state['pull_offset'] = 0;
        } else {
            $state['pull_offset'] = $offset;
        }
        self::save_state(Holdfast_Paths::set_dir($job['backup_id']), $state);
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function fetch($job) {
        $id = $job['backup_id'];
        if (!holdfast_safe_id($id)) {
            return self::fail($job, 'That backup id is not valid.');
        }
        $row = Holdfast_Options::find_backup($id);
        $dir = Holdfast_Paths::set_dir($id);
        if (file_exists($dir . '/manifest.json')) {
            $job['phase'] = 'verify';
            self::save_job($job);
            return $job;
        }
        if (!$row) {
            return self::fail($job, 'That backup is not in the catalog.');
        }
        $dest = '';
        $destinations = isset($row['destinations']) ? $row['destinations'] : array();
        foreach ($destinations as $candidate) {
            if ($candidate !== 'local') {
                $dest = $candidate;
                break;
            }
        }
        if ($dest === '') {
            return self::fail($job, 'The backup files are not on this server.');
        }
        $files = isset($row['files']) ? $row['files'] : array();
        if (!in_array('manifest.json', $files, true)) {
            array_unshift($files, 'manifest.json');
        }
        $index = isset($job['fetch_i']) ? (int) $job['fetch_i'] : 0;
        if ($index >= count($files)) {
            $job['phase'] = 'verify';
            self::save_job($job);
            return $job;
        }
        $name = $files[$index];
        if (!holdfast_safe_filename($name)) {
            return self::fail($job, 'Refusing to fetch ' . $name);
        }
        $meta = isset($row['remote'][$dest]) ? $row['remote'][$dest] : array();
        $state = array('offset' => isset($job['fetch_offset']) ? (int) $job['fetch_offset'] : 0);
        $result = Holdfast_Storage::download_chunk($dest, Holdfast_Options::get(), $id, $name, $dir . '/' . $name, $state, $meta);
        if (!empty($result['error'])) {
            return self::fail($job, $result['error']);
        }
        if (empty($result['done'])) {
            $job['fetch_offset'] = isset($result['offset']) ? $result['offset'] : 0;
            self::save_job($job);
            return $job;
        }
        $job['fetch_i'] = $index + 1;
        $job['fetch_offset'] = 0;
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function verify($job) {
        $id = $job['backup_id'] !== '' ? $job['backup_id'] : $job['id'];
        $dir = Holdfast_Paths::set_dir($id);
        $manifest = self::read_manifest($dir);
        if (empty($manifest['product']) || $manifest['product'] !== 'holdfast' || (int) $manifest['format'] !== 1) {
            return self::fail($job, 'This archive is not a Holdfast backup.');
        }
        $names = array_keys(isset($manifest['files']) ? $manifest['files'] : array());
        $index = isset($job['verify_i']) ? (int) $job['verify_i'] : 0;
        if ($index >= count($names)) {
            $job['phase'] = !empty($manifest['encrypted']) ? 'decrypt' : 'files';
            $job['backup_id'] = $id;
            self::save_job($job);
            return $job;
        }
        $name = $names[$index];
        if (!holdfast_safe_filename($name) || !file_exists($dir . '/' . $name)) {
            return self::fail($job, 'Missing ' . $name . ' in the backup.');
        }
        $expect = isset($manifest['files'][$name]['sha256']) ? (string) $manifest['files'][$name]['sha256'] : '';
        $actual = hash_file('sha256', $dir . '/' . $name);
        if ($expect === '' || !hash_equals($expect, $actual)) {
            return self::fail($job, 'Checksum mismatch for ' . $name);
        }
        $job['verify_i'] = $index + 1;
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function decrypt($job) {
        $dir = Holdfast_Paths::set_dir($job['backup_id']);
        $pass = isset($job['passphrase']) ? (string) $job['passphrase'] : '';
        $result = holdfast_decrypt_file($dir . '/database.sql.enc', $dir . '/database.sql', $pass);
        if ($result !== true) {
            return self::fail($job, $result);
        }
        $job['phase'] = 'files';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function restore_files($job, $deadline) {
        $dir = Holdfast_Paths::set_dir($job['backup_id']);
        $manifest = self::read_manifest($dir);
        if (!isset($job['chain'])) {
            $job['chain'] = self::chain($job['backup_id']);
            $job['chain_i'] = 0;
            $job['zip_slot'] = 0;
            $job['zip_i'] = 0;
            $job['delete_i'] = 0;
        }
        if (!in_array('plugins', $job['components'], true) && !in_array('themes', $job['components'], true) && !in_array('uploads', $job['components'], true) && !in_array('extra', $job['components'], true)) {
            $job['phase'] = 'db';
            self::save_job($job);
            return $job;
        }
        if ($job['chain_i'] >= count($job['chain'])) {
            $job['phase'] = 'db';
            self::save_job($job);
            return $job;
        }
        $current = $job['chain'][$job['chain_i']];
        $current_dir = Holdfast_Paths::set_dir($current);
        $current_manifest = self::read_manifest($current_dir);
        if (empty($current_manifest['product'])) {
            return self::fail($job, 'Backup ' . $current . ' is not on this server. Restore the full backup it depends on first.');
        }
        if (!empty($current_manifest['incremental'])) {
            $deleted = array();
            if (file_exists($current_dir . '/increment.json')) {
                $info = json_decode((string) file_get_contents($current_dir . '/increment.json'), true);
                if (is_array($info) && isset($info['deleted'])) {
                    $deleted = $info['deleted'];
                }
            }
            $done = self::extract_increment($current_dir . '/increment.zip', (int) $job['zip_i'], $deadline);
            if (is_string($done)) {
                return self::fail($job, $done);
            }
            if ($done >= 0) {
                $job['zip_i'] = $done;
                self::save_job($job);
                return $job;
            }
            $delete_i = (int) $job['delete_i'];
            while ($delete_i < count($deleted) && time() < $deadline) {
                self::delete_mapped($deleted[$delete_i]);
                $delete_i++;
            }
            $job['delete_i'] = $delete_i;
            if ($delete_i < count($deleted)) {
                self::save_job($job);
                return $job;
            }
        } else {
            $slots = array('plugins' => 'plugins.zip', 'themes' => 'themes.zip', 'uploads' => 'uploads.zip', 'extra' => 'extra.zip');
            $names = array_keys($slots);
            $slot = (int) $job['zip_slot'];
            if ($slot >= count($names)) {
                $job['chain_i']++;
                $job['zip_slot'] = 0;
                $job['zip_i'] = 0;
                $job['delete_i'] = 0;
                self::save_job($job);
                return $job;
            }
            $component = $names[$slot];
            if (!in_array($component, $job['components'], true) || !file_exists($current_dir . '/' . $slots[$component])) {
                $job['zip_slot'] = $slot + 1;
                $job['zip_i'] = 0;
                self::save_job($job);
                return $job;
            }
            $root = self::component_root($component);
            $next = self::extract_zip($current_dir . '/' . $slots[$component], $root, (int) $job['zip_i'], $deadline);
            if (is_string($next)) {
                return self::fail($job, $next);
            }
            if ($next >= 0) {
                $job['zip_i'] = $next;
                self::save_job($job);
                return $job;
            }
            $job['zip_slot'] = $slot + 1;
            $job['zip_i'] = 0;
        }
        if (!empty($current_manifest['incremental'])) {
            $job['chain_i']++;
            $job['zip_i'] = 0;
            $job['delete_i'] = 0;
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function restore_db($job, $deadline) {
        if (!in_array('database', $job['components'], true)) {
            $job['phase'] = 'replace';
            self::save_job($job);
            return $job;
        }
        global $wpdb;
        $dir = Holdfast_Paths::set_dir($job['backup_id']);
        $sql_path = $dir . '/database.sql';
        if (!file_exists($sql_path)) {
            return self::fail($job, 'The database dump is not in this backup.');
        }
        $carry_path = $dir . '/carry.sql';
        $buffer = file_exists($carry_path) ? (string) file_get_contents($carry_path) : '';
        $offset = isset($job['sql_offset']) ? (int) $job['sql_offset'] : 0;
        $fh = fopen($sql_path, 'rb');
        if (!$fh) {
            return self::fail($job, 'Could not read the database dump.');
        }
        fseek($fh, $offset);
        $chunk = fread($fh, 524288);
        $job['sql_offset'] = ftell($fh);
        $at_end = $chunk === '' || feof($fh);
        fclose($fh);
        if ($chunk === false) {
            return self::fail($job, 'Could not read the database dump.');
        }
        $buffer .= $chunk;
        $ran = 0;
        while ($ran < 40 && time() < $deadline) {
            $split = holdfast_sql_next($buffer);
            if ($split[0] === null) {
                break;
            }
            $buffer = $split[1];
            $statement = $split[0];
            $trim = ltrim($statement);
            if ($trim === '' || strpos($trim, '--') === 0 || strpos($trim, '#') === 0) {
                continue;
            }
            if (!holdfast_sql_allowed($statement)) {
                file_put_contents($carry_path, $buffer);
                return self::fail($job, 'The dump contained a statement Holdfast will not run.');
            }
            $wpdb->query($statement);
            if (!empty($wpdb->last_error)) {
                file_put_contents($carry_path, $buffer);
                return self::fail($job, 'Database restore stopped: ' . $wpdb->last_error);
            }
            $ran++;
        }
        file_put_contents($carry_path, $buffer);
        if ($at_end && trim($buffer) === '') {
            $job['phase'] = 'replace';
            if (file_exists($carry_path)) {
                unlink($carry_path);
            }
        } elseif ($at_end && trim($buffer) !== '') {
            return self::fail($job, 'The database dump ended in the middle of a statement.');
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function replace_urls($job, $deadline) {
        $from = isset($job['old_url']) ? $job['old_url'] : '';
        $to = isset($job['new_url']) ? $job['new_url'] : '';
        if ($from === '' || $from === $to || !in_array('database', $job['components'], true)) {
            $job['phase'] = 'finish';
            self::save_job($job);
            return $job;
        }
        global $wpdb;
        $tables = self::tables(array('tables' => array()));
        $table_i = isset($job['rep_table']) ? (int) $job['rep_table'] : 0;
        $offset = isset($job['rep_offset']) ? (int) $job['rep_offset'] : 0;
        if ($table_i >= count($tables)) {
            $job['phase'] = 'finish';
            self::save_job($job);
            return $job;
        }
        $table = $tables[$table_i];
        $pk = self::any_pk($table);
        if ($pk === '' || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            $job['rep_table'] = $table_i + 1;
            $job['rep_offset'] = 0;
            self::save_job($job);
            return $job;
        }
        $columns = array();
        $info = $wpdb->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        if (is_array($info)) {
            foreach ($info as $col) {
                $type = strtolower($col['Type']);
                if (preg_match('/char|text|blob|json/', $type)) {
                    $columns[] = $col['Field'];
                }
            }
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $table . '` LIMIT 30 OFFSET %d', $offset), ARRAY_A);
        if (!is_array($rows) || !$rows) {
            $job['rep_table'] = $table_i + 1;
            $job['rep_offset'] = 0;
            self::save_job($job);
            return $job;
        }
        foreach ($rows as $row) {
            if (time() >= $deadline) {
                break;
            }
            $changed = array();
            foreach ($columns as $column) {
                if (!isset($row[$column]) || !is_string($row[$column])) {
                    continue;
                }
                $updated = holdfast_replace_text($row[$column], $from, $to);
                if ($updated !== $row[$column]) {
                    $changed[$column] = $updated;
                }
            }
            if ($changed && isset($row[$pk])) {
                $wpdb->update($table, $changed, array($pk => $row[$pk]));
            }
            $offset++;
        }
        $job['rep_offset'] = $offset;
        if (count($rows) < 30) {
            $job['rep_table'] = $table_i + 1;
            $job['rep_offset'] = 0;
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function finish($job) {
        $dir = Holdfast_Paths::set_dir($job['backup_id']);
        $manifest = self::read_manifest($dir);
        if (!empty($manifest['encrypted']) && file_exists($dir . '/database.sql')) {
            unlink($dir . '/database.sql');
        }
        self::clear_maintenance();
        Holdfast_Log::write('Restore of ' . $job['backup_id'] . ' finished.');
        set_transient('holdfast_flash', array('Restore of ' . $job['backup_id'] . ' finished.'), 120);
        delete_option(self::JOB);
        $job['phase'] = 'done';
        unset($job['passphrase'], $job['pull_key']);
        return $job;
    }

    /**
     * @param string $id
     */
    public static function delete_backup_files($id) {
        if (!holdfast_safe_id($id)) {
            return;
        }
        $row = Holdfast_Options::find_backup($id);
        $settings = Holdfast_Options::get();
        if ($row && !empty($row['destinations'])) {
            $files = isset($row['files']) ? $row['files'] : array();
            $files[] = 'manifest.json';
            foreach ($row['destinations'] as $dest) {
                $meta = isset($row['remote'][$dest]) ? $row['remote'][$dest] : array();
                Holdfast_Storage::delete_remote($dest, $settings, $id, $files, $meta);
            }
        }
        $dir = Holdfast_Paths::storage_dir() . '/sets/' . $id;
        if (is_dir($dir)) {
            Holdfast_Paths::delete_tree($dir);
        }
    }

    /**
     * @param string $phase
     * @return string
     */
    public static function phase_label($phase) {
        $labels = array(
            'prepare' => 'Preparing',
            'dump' => 'Dumping the database',
            'encrypt' => 'Encrypting the database archive',
            'archive' => 'Copying files',
            'archive_inc' => 'Copying files that changed',
            'checksum' => 'Writing checksums',
            'bundle' => 'Packing the download',
            'upload' => 'Uploading',
            'retain' => 'Removing old backups',
            'report' => 'Sending the report',
            'pull' => 'Copying from the other site',
            'fetch' => 'Downloading the backup',
            'verify' => 'Checking checksums',
            'decrypt' => 'Decrypting the database archive',
            'files' => 'Restoring files',
            'db' => 'Restoring the database',
            'replace' => 'Updating URLs',
            'finish' => 'Finishing the restore',
            'error' => 'Stopped',
            'done' => 'Finished',
        );
        return isset($labels[$phase]) ? $labels[$phase] : $phase;
    }

    /**
     * @param array<string, mixed> $job
     * @param string $message
     * @return array<string, mixed>
     */
    private static function fail($job, $message) {
        $job['phase'] = 'error';
        $job['message'] = $message;
        unset($job['passphrase'], $job['pull_key']);
        update_option(self::JOB, $job, false);
        self::clear_maintenance();
        Holdfast_Log::write('Error: ' . $message);
        $settings = Holdfast_Options::get();
        if (!empty($settings['email'])) {
            wp_mail($settings['email'], 'Holdfast backup failed', $message . "\n\n" . Holdfast_Log::tail(40));
        }
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function save_job($job) {
        update_option(self::JOB, $job, false);
    }

    /**
     * @param string $dir
     * @return array<string, mixed>
     */
    private static function state($dir) {
        $path = $dir . '/state.json';
        if (!file_exists($path)) {
            return array();
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : array();
    }

    /**
     * @param string $dir
     * @param array<string, mixed> $state
     */
    private static function save_state($dir, $state) {
        file_put_contents($dir . '/state.json', wp_json_encode($state));
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function blank_manifest($job, $settings) {
        return array(
            'product' => 'holdfast',
            'format' => 1,
            'id' => $job['id'],
            'site_url' => site_url(),
            'home_url' => home_url(),
            'table_prefix' => $GLOBALS['wpdb']->prefix,
            'created' => time(),
            'complete' => false,
            'incremental' => !empty($job['incremental']),
            'parent_id' => isset($job['parent_id']) ? $job['parent_id'] : '',
            'encrypted' => false,
            'anonymized' => !empty($settings['anonymize']),
            'files' => array(),
        );
    }

    /**
     * @param string $dir
     * @return array<string, mixed>
     */
    private static function read_manifest($dir) {
        $path = $dir . '/manifest.json';
        if (!file_exists($path)) {
            return array();
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : array();
    }

    /**
     * @param string $dir
     * @param array<string, mixed> $manifest
     */
    private static function write_manifest($dir, $manifest) {
        file_put_contents($dir . '/manifest.json', wp_json_encode($manifest));
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function record_catalog($job) {
        $dir = Holdfast_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        $bytes = 0;
        $files = array();
        $checksums = array();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $name => $info) {
                $files[] = $name;
                $checksums[$name] = isset($info['sha256']) ? $info['sha256'] : '';
                $bytes += isset($info['bytes']) ? (int) $info['bytes'] : 0;
            }
        }
        $files[] = 'manifest.json';
        Holdfast_Options::add_backup(array(
            'id' => $job['id'],
            'time' => time(),
            'site_url' => site_url(),
            'incremental' => !empty($job['incremental']) ? 1 : 0,
            'parent_id' => isset($job['parent_id']) ? $job['parent_id'] : '',
            'bytes' => $bytes,
            'destinations' => Holdfast_Options::get()['destinations'],
            'encrypted' => !empty($job['encrypted']) ? 1 : 0,
            'anonymized' => !empty($job['anonymized']) ? 1 : 0,
            'files' => $files,
            'checksums' => $checksums,
            'remote' => isset($job['remote']) ? $job['remote'] : array(),
        ));
    }

    /**
     * @return string
     */
    private static function latest_inventory_id() {
        foreach (Holdfast_Options::catalog() as $row) {
            if (empty($row['id']) || !holdfast_safe_id($row['id'])) {
                continue;
            }
            $path = Holdfast_Paths::storage_dir() . '/sets/' . $row['id'] . '/files.json';
            if (file_exists($path)) {
                return $row['id'];
            }
        }
        return '';
    }

    /**
     * @param string $id
     * @return array<int, string>
     */
    private static function chain($id) {
        $ids = array();
        $guard = 0;
        while ($id !== '' && $guard < 40) {
            array_unshift($ids, $id);
            $manifest = self::read_manifest(Holdfast_Paths::set_dir($id));
            if (empty($manifest['incremental']) || empty($manifest['parent_id'])) {
                break;
            }
            $id = (string) $manifest['parent_id'];
            $guard++;
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int, string>
     */
    private static function tables($settings) {
        global $wpdb;
        $all = $wpdb->get_col('SHOW TABLES');
        $chosen = isset($settings['tables']) && is_array($settings['tables']) ? $settings['tables'] : array();
        $out = array();
        if (!is_array($all)) {
            return $out;
        }
        foreach ($all as $table) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                continue;
            }
            if (strpos($table, $wpdb->prefix) !== 0) {
                continue;
            }
            if ($chosen && !in_array($table, $chosen, true)) {
                continue;
            }
            $out[] = $table;
        }
        return $out;
    }

    /**
     * @param string $table
     * @return string
     */
    private static function numeric_pk($table) {
        global $wpdb;
        $cols = $wpdb->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        $pk = '';
        if (!is_array($cols)) {
            return '';
        }
        foreach ($cols as $col) {
            if ($col['Key'] !== 'PRI') {
                continue;
            }
            if ($pk !== '') {
                return '';
            }
            $pk = $col['Field'];
            if (strpos(strtolower($col['Type']), 'int') === false) {
                return '';
            }
        }
        return preg_match('/^[A-Za-z0-9_]+$/', $pk) ? $pk : '';
    }

    /**
     * @param string $table
     * @return string
     */
    private static function any_pk($table) {
        global $wpdb;
        $cols = $wpdb->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        $pk = '';
        if (!is_array($cols)) {
            return '';
        }
        foreach ($cols as $col) {
            if ($col['Key'] !== 'PRI') {
                continue;
            }
            if ($pk !== '') {
                return '';
            }
            $pk = $col['Field'];
        }
        return preg_match('/^[A-Za-z0-9_]+$/', $pk) ? $pk : '';
    }

    /**
     * @param string $table
     * @param array<string, mixed> $row
     * @param string $prefix
     * @return array<string, mixed>
     */
    private static function anonymize_row($table, $row, $prefix) {
        if ($table === $prefix . 'users') {
            $id = isset($row['ID']) ? $row['ID'] : '0';
            $row['user_email'] = 'user' . $id . '@example.invalid';
            $row['user_pass'] = wp_hash_password(wp_generate_password(24, true, true));
            $row['display_name'] = 'User ' . $id;
            $row['user_nicename'] = 'user-' . $id;
            $row['user_url'] = '';
            if (isset($row['user_activation_key'])) {
                $row['user_activation_key'] = '';
            }
        }
        if ($table === $prefix . 'usermeta' && isset($row['meta_key'])) {
            $blank = array('first_name', 'last_name', 'nickname', 'description', 'session_tokens');
            if (in_array($row['meta_key'], $blank, true)) {
                $row['meta_value'] = '';
            }
        }
        return $row;
    }

    /**
     * @param string $table
     * @param array<string, mixed> $row
     * @return string
     */
    private static function insert_sql($table, $row) {
        $cols = array();
        $vals = array();
        foreach ($row as $col => $value) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $col)) {
                continue;
            }
            $cols[] = '`' . $col . '`';
            if ($value === null) {
                $vals[] = 'NULL';
            } else {
                $vals[] = "'" . esc_sql((string) $value) . "'";
            }
        }
        return 'INSERT INTO `' . $table . '` (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n";
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    private static function component_plan($settings) {
        $uploads = wp_upload_dir();
        $plan = array(
            array('name' => 'plugins', 'root' => WP_PLUGIN_DIR, 'prefix' => 'plugins', 'zip' => 'plugins.zip'),
            array('name' => 'themes', 'root' => get_theme_root(), 'prefix' => 'themes', 'zip' => 'themes.zip'),
            array('name' => 'uploads', 'root' => $uploads['basedir'], 'prefix' => 'uploads', 'zip' => 'uploads.zip'),
        );
        $extra = self::extra_items($settings);
        if ($extra) {
            $plan[] = array('name' => 'extra', 'root' => ABSPATH, 'prefix' => 'extra', 'zip' => 'extra.zip', 'items' => $extra);
        }
        return $plan;
    }

    /**
     * @param array<string, mixed> $comp
     * @return array<int, array<string, mixed>>
     */
    private static function initial_stack($comp) {
        if ($comp['name'] !== 'extra') {
            return array(array('dir' => $comp['root'], 'rel' => ''));
        }
        $stack = array();
        foreach ($comp['items'] as $item) {
            $stack[] = $item;
        }
        return $stack;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    private static function extra_items($settings) {
        $items = array();
        $root = realpath(ABSPATH);
        if (!$root) {
            return $items;
        }
        $lines = preg_split('/\r\n|\r|\n/', (string) $settings['extra_paths']);
        if (!is_array($lines)) {
            return $items;
        }
        foreach ($lines as $line) {
            $line = trim(str_replace('\\', '/', $line), '/');
            if ($line === '' || strpos($line, '..') !== false) {
                continue;
            }
            $full = realpath(ABSPATH . $line);
            if (!$full || ($full !== $root && strpos($full, $root . '/') !== 0)) {
                continue;
            }
            if (self::in_storage($full)) {
                continue;
            }
            if (is_file($full)) {
                $items[] = array('file' => $full, 'rel' => $line, 'dir' => dirname($full));
            } elseif (is_dir($full)) {
                $items[] = array('dir' => $full, 'rel' => $line);
            }
        }
        return $items;
    }

    /**
     * @return array<int, string>
     */
    private static function exclude_lines() {
        $settings = Holdfast_Options::get();
        $lines = preg_split('/\r\n|\r|\n/', (string) $settings['exclude']);
        return is_array($lines) ? $lines : array();
    }

    /**
     * @param string $rel
     * @param array<int, string> $lines
     * @return bool
     */
    private static function excluded($rel, $lines) {
        $rel = str_replace('\\', '/', $rel);
        $segments = explode('/', $rel);
        foreach ($lines as $line) {
            $line = trim(str_replace('\\', '/', (string) $line), '/');
            if ($line === '') {
                continue;
            }
            if (in_array($line, $segments, true)) {
                return true;
            }
            if ($rel === $line || strpos($rel, $line . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function in_storage($path) {
        $storage = realpath(Holdfast_Paths::storage_dir());
        $real = realpath($path);
        if (!$storage || !$real) {
            return false;
        }
        return $real === $storage || strpos($real, $storage . '/') === 0;
    }

    /**
     * @return array<int, string>
     */
    private static function payload_names() {
        return array('database.sql', 'database.sql.enc', 'plugins.zip', 'themes.zip', 'uploads.zip', 'extra.zip', 'increment.zip', 'files.json', 'increment.json');
    }

    /**
     * @param string $name
     * @return string
     */
    private static function component_root($name) {
        if ($name === 'plugins') {
            return WP_PLUGIN_DIR;
        }
        if ($name === 'themes') {
            return get_theme_root();
        }
        if ($name === 'uploads') {
            $uploads = wp_upload_dir();
            return $uploads['basedir'];
        }
        if ($name === 'extra') {
            return ABSPATH;
        }
        return '';
    }

    /**
     * @param string $zip_path
     * @param string $root
     * @param int $index
     * @param int $deadline
     * @return int|string Next index, -1 when finished, or an error string.
     */
    private static function extract_zip($zip_path, $root, $index, $deadline) {
        if (!file_exists($zip_path)) {
            return -1;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return 'Could not open ' . basename($zip_path);
        }
        $total = $zip->numFiles;
        $count = 0;
        while ($index < $total && $count < 40 && time() < $deadline) {
            $name = $zip->getNameIndex($index);
            $index++;
            $count++;
            if (!is_string($name) || !self::safe_zip_name($name)) {
                continue;
            }
            $target = rtrim($root, '/') . '/' . $name;
            $parent = dirname($target);
            if (!wp_mkdir_p($parent) || !Holdfast_Paths::is_under($target, $root)) {
                $zip->close();
                return 'Refusing to write outside the restore folder: ' . $name;
            }
            $zip->extractTo($root, $name);
        }
        $zip->close();
        if ($index >= $total) {
            return -1;
        }
        return $index;
    }

    /**
     * @param string $zip_path
     * @param int $index
     * @param int $deadline
     * @return int|string
     */
    private static function extract_increment($zip_path, $index, $deadline) {
        if (!file_exists($zip_path)) {
            return -1;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return 'Could not open the incremental archive.';
        }
        $total = $zip->numFiles;
        $count = 0;
        $tmp = Holdfast_Paths::storage_dir() . '/inc-tmp';
        wp_mkdir_p($tmp);
        while ($index < $total && $count < 20 && time() < $deadline) {
            $name = $zip->getNameIndex($index);
            $index++;
            $count++;
            if (!is_string($name) || !self::safe_zip_name($name)) {
                continue;
            }
            $zip->extractTo($tmp, $name);
            $extracted = $tmp . '/' . $name;
            $target = self::mapped_target($name);
            if ($target === '' || !file_exists($extracted)) {
                continue;
            }
            $root = self::root_for_key($name);
            if (!wp_mkdir_p(dirname($target)) || !Holdfast_Paths::is_under($target, $root)) {
                $zip->close();
                return 'Refusing to write ' . $name;
            }
            rename($extracted, $target);
        }
        $zip->close();
        if ($index >= $total) {
            return -1;
        }
        return $index;
    }

    /**
     * @param string $key
     */
    private static function delete_mapped($key) {
        $target = self::mapped_target($key);
        $root = self::root_for_key($key);
        if ($target === '' || !is_file($target) || !Holdfast_Paths::is_under($target, $root)) {
            return;
        }
        unlink($target);
    }

    /**
     * @param string $key
     * @return string
     */
    private static function mapped_target($key) {
        $key = str_replace('\\', '/', $key);
        if (strpos($key, 'plugins/') === 0) {
            return WP_PLUGIN_DIR . '/' . substr($key, 8);
        }
        if (strpos($key, 'themes/') === 0) {
            return get_theme_root() . '/' . substr($key, 7);
        }
        if (strpos($key, 'uploads/') === 0) {
            $uploads = wp_upload_dir();
            return $uploads['basedir'] . '/' . substr($key, 8);
        }
        if (strpos($key, 'extra/') === 0) {
            return ABSPATH . substr($key, 6);
        }
        return '';
    }

    /**
     * @param string $key
     * @return string
     */
    private static function root_for_key($key) {
        if (strpos($key, 'plugins/') === 0) {
            return WP_PLUGIN_DIR;
        }
        if (strpos($key, 'themes/') === 0) {
            return get_theme_root();
        }
        if (strpos($key, 'uploads/') === 0) {
            $uploads = wp_upload_dir();
            return $uploads['basedir'];
        }
        return ABSPATH;
    }

    /**
     * @param string $name
     * @return bool
     */
    private static function safe_zip_name($name) {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || strpos($name, '../') !== false || strpos($name, '/') === 0 || substr($name, -1) === '/') {
            return false;
        }
        return true;
    }

    private static function touch_maintenance() {
        file_put_contents(ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';');
    }

    private static function clear_maintenance() {
        $path = ABSPATH . '.maintenance';
        if (file_exists($path)) {
            unlink($path);
        }
    }

    /**
     * Unpack a Holdfast bundle into local storage.
     *
     * @param string $tmp
     * @return string|WP_Error Backup id.
     */
    public static function import_bundle($tmp) {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('holdfast_zip', 'PHP zip is not installed.');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            return new WP_Error('holdfast_zip', 'Could not open that zip.');
        }
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        if (!is_array($manifest) || empty($manifest['product']) || $manifest['product'] !== 'holdfast' || (int) $manifest['format'] !== 1) {
            $zip->close();
            return new WP_Error('holdfast_zip', 'That zip is not a Holdfast bundle.');
        }
        $id = isset($manifest['id']) ? (string) $manifest['id'] : '';
        if (!holdfast_safe_id($id)) {
            $zip->close();
            return new WP_Error('holdfast_zip', 'The bundle id is not valid.');
        }
        if (Holdfast_Options::find_backup($id)) {
            $zip->close();
            return new WP_Error('holdfast_zip', 'This backup is already on the site.');
        }
        $dir = Holdfast_Paths::set_dir($id);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || !holdfast_safe_filename($name)) {
                continue;
            }
            $zip->extractTo($dir, $name);
        }
        $zip->close();
        $files = array();
        $checksums = array();
        $bytes = 0;
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $name => $info) {
                if (!holdfast_safe_filename($name)) {
                    continue;
                }
                $files[] = $name;
                $checksums[$name] = isset($info['sha256']) ? $info['sha256'] : '';
                $bytes += isset($info['bytes']) ? (int) $info['bytes'] : 0;
            }
        }
        $files[] = 'manifest.json';
        Holdfast_Options::add_backup(array(
            'id' => $id,
            'time' => isset($manifest['created']) ? (int) $manifest['created'] : time(),
            'site_url' => isset($manifest['site_url']) ? $manifest['site_url'] : '',
            'incremental' => !empty($manifest['incremental']) ? 1 : 0,
            'parent_id' => isset($manifest['parent_id']) ? (string) $manifest['parent_id'] : '',
            'bytes' => $bytes,
            'destinations' => array('local'),
            'encrypted' => !empty($manifest['encrypted']) ? 1 : 0,
            'anonymized' => !empty($manifest['anonymized']) ? 1 : 0,
            'files' => $files,
            'checksums' => $checksums,
            'remote' => array(),
        ));
        Holdfast_Log::write('Imported bundle ' . $id);
        return $id;
    }
}
