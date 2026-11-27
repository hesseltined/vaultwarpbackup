<?php
/**
 * Purpose: Load, save, and validate Holdfast settings and the backup catalog.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_Options {

    const KEY = 'holdfast_settings';
    const CATALOG = 'holdfast_catalog';

    /**
     * @return array<string, mixed>
     */
    public static function defaults() {
        return array(
            'schedule' => 'off',
            'schedule_hour' => 3,
            'schedule_minute' => 0,
            'retention_mode' => 'count',
            'retention_count' => 5,
            'retention_daily_days' => 7,
            'retention_weekly_weeks' => 4,
            'email' => '',
            'email_success' => 0,
            'exclude' => "cache\nupgrade",
            'tables' => array(),
            'encrypt' => 0,
            'passphrase' => '',
            'anonymize' => 0,
            'extra_paths' => '',
            'destinations' => array('local'),
            'preupdate' => 0,
            'incremental_default' => 0,
            'sftp_host' => '',
            'sftp_port' => 22,
            'sftp_user' => '',
            'sftp_pass' => '',
            'sftp_path' => '',
            's3_key' => '',
            's3_secret' => '',
            's3_region' => 'us-east-1',
            's3_bucket' => '',
            's3_prefix' => 'holdfast',
            's3_endpoint' => '',
            's3_sse' => 0,
            's3_ia' => 0,
            'gd_client_id' => '',
            'gd_client_secret' => '',
            'gd_refresh' => '',
            'gd_folder' => '',
            'dbx_key' => '',
            'dbx_secret' => '',
            'dbx_refresh' => '',
            'dbx_folder' => '/Holdfast',
            'gate_hash' => '',
            'last_success' => 0,
            'pull_hash' => '',
            'pull_expires' => 0,
            'pull_backup' => '',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function get() {
        $saved = get_option(self::KEY, array());
        if (!is_array($saved)) {
            $saved = array();
        }
        return array_merge(self::defaults(), $saved);
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function update($settings) {
        update_option(self::KEY, $settings, false);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $current
     * @return array<string, mixed>|WP_Error
     */
    public static function from_post($post, $current) {
        $settings = $current;
        $schedule = isset($post['schedule']) ? sanitize_text_field($post['schedule']) : 'off';
        $allowed_schedule = array('off', '12h', 'daily', 'weekly', 'monthly');
        $settings['schedule'] = in_array($schedule, $allowed_schedule, true) ? $schedule : 'off';
        $settings['schedule_hour'] = min(23, max(0, (int) (isset($post['schedule_hour']) ? $post['schedule_hour'] : 3)));
        $settings['schedule_minute'] = min(59, max(0, (int) (isset($post['schedule_minute']) ? $post['schedule_minute'] : 0)));
        $mode = isset($post['retention_mode']) ? sanitize_text_field($post['retention_mode']) : 'count';
        $settings['retention_mode'] = $mode === 'age' ? 'age' : 'count';
        $settings['retention_count'] = min(100, max(1, (int) (isset($post['retention_count']) ? $post['retention_count'] : 5)));
        $settings['retention_daily_days'] = min(365, max(1, (int) (isset($post['retention_daily_days']) ? $post['retention_daily_days'] : 7)));
        $settings['retention_weekly_weeks'] = min(104, max(0, (int) (isset($post['retention_weekly_weeks']) ? $post['retention_weekly_weeks'] : 4)));
        $settings['email'] = isset($post['email']) ? sanitize_email($post['email']) : '';
        $settings['email_success'] = empty($post['email_success']) ? 0 : 1;
        $settings['exclude'] = isset($post['exclude']) ? sanitize_textarea_field($post['exclude']) : '';
        $settings['extra_paths'] = isset($post['extra_paths']) ? sanitize_textarea_field($post['extra_paths']) : '';
        $settings['encrypt'] = empty($post['encrypt']) ? 0 : 1;
        $settings['anonymize'] = empty($post['anonymize']) ? 0 : 1;
        $settings['preupdate'] = empty($post['preupdate']) ? 0 : 1;
        $settings['incremental_default'] = empty($post['incremental_default']) ? 0 : 1;
        if (isset($post['passphrase']) && $post['passphrase'] !== '') {
            $settings['passphrase'] = (string) $post['passphrase'];
        }
        if (!empty($post['clear_passphrase'])) {
            $settings['passphrase'] = '';
            $settings['encrypt'] = 0;
        }
        $tables = array();
        if (!empty($post['tables']) && is_array($post['tables'])) {
            foreach ($post['tables'] as $table) {
                $table = sanitize_text_field($table);
                if (preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    $tables[] = $table;
                }
            }
        }
        $settings['tables'] = $tables;
        $destinations = array();
        if (!empty($post['destinations']) && is_array($post['destinations'])) {
            foreach ($post['destinations'] as $dest) {
                $dest = sanitize_text_field($dest);
                if (in_array($dest, array('local', 'sftp', 's3', 'gdrive', 'dropbox'), true)) {
                    $destinations[] = $dest;
                }
            }
        }
        $destinations = array_values(array_unique($destinations));
        if (count($destinations) > 2) {
            return new WP_Error('holdfast_dest', 'Pick at most two places to store each backup.');
        }
        if (!$destinations) {
            $destinations = array('local');
        }
        $settings['destinations'] = $destinations;
        $settings['sftp_host'] = isset($post['sftp_host']) ? sanitize_text_field($post['sftp_host']) : '';
        $settings['sftp_port'] = min(65535, max(1, (int) (isset($post['sftp_port']) ? $post['sftp_port'] : 22)));
        $settings['sftp_user'] = isset($post['sftp_user']) ? sanitize_text_field($post['sftp_user']) : '';
        $settings['sftp_path'] = isset($post['sftp_path']) ? sanitize_text_field($post['sftp_path']) : '';
        if (isset($post['sftp_pass']) && $post['sftp_pass'] !== '') {
            $settings['sftp_pass'] = (string) $post['sftp_pass'];
        }
        $settings['s3_key'] = isset($post['s3_key']) ? sanitize_text_field($post['s3_key']) : '';
        if (isset($post['s3_secret']) && $post['s3_secret'] !== '') {
            $settings['s3_secret'] = (string) $post['s3_secret'];
        }
        $settings['s3_region'] = isset($post['s3_region']) ? sanitize_text_field($post['s3_region']) : 'us-east-1';
        $settings['s3_bucket'] = isset($post['s3_bucket']) ? sanitize_text_field($post['s3_bucket']) : '';
        $settings['s3_prefix'] = isset($post['s3_prefix']) ? sanitize_text_field($post['s3_prefix']) : 'holdfast';
        $settings['s3_endpoint'] = isset($post['s3_endpoint']) ? trim(sanitize_text_field($post['s3_endpoint'])) : '';
        $settings['s3_sse'] = empty($post['s3_sse']) ? 0 : 1;
        $settings['s3_ia'] = empty($post['s3_ia']) ? 0 : 1;
        $settings['gd_client_id'] = isset($post['gd_client_id']) ? sanitize_text_field($post['gd_client_id']) : '';
        if (isset($post['gd_client_secret']) && $post['gd_client_secret'] !== '') {
            $settings['gd_client_secret'] = (string) $post['gd_client_secret'];
        }
        $settings['gd_folder'] = isset($post['gd_folder']) ? sanitize_text_field($post['gd_folder']) : '';
        $settings['dbx_key'] = isset($post['dbx_key']) ? sanitize_text_field($post['dbx_key']) : '';
        if (isset($post['dbx_secret']) && $post['dbx_secret'] !== '') {
            $settings['dbx_secret'] = (string) $post['dbx_secret'];
        }
        $settings['dbx_folder'] = isset($post['dbx_folder']) ? sanitize_text_field($post['dbx_folder']) : '/Holdfast';
        if (!empty($post['gate_pass'])) {
            $settings['gate_hash'] = wp_hash_password((string) $post['gate_pass']);
        }
        if (!empty($post['clear_gate'])) {
            $settings['gate_hash'] = '';
        }
        if (in_array('sftp', $destinations, true) && ($settings['sftp_host'] === '' || $settings['sftp_user'] === '')) {
            return new WP_Error('holdfast_sftp', 'SFTP needs a host and a user.');
        }
        if (in_array('s3', $destinations, true) && ($settings['s3_bucket'] === '' || $settings['s3_key'] === '' || $settings['s3_secret'] === '')) {
            return new WP_Error('holdfast_s3', 'S3 needs a bucket, an access key, and a secret.');
        }
        if (in_array('gdrive', $destinations, true) && $settings['gd_refresh'] === '') {
            return new WP_Error('holdfast_gd', 'Connect Google Drive before storing backups there.');
        }
        if (in_array('dropbox', $destinations, true) && $settings['dbx_refresh'] === '') {
            return new WP_Error('holdfast_dbx', 'Connect Dropbox before storing backups there.');
        }
        if (!empty($settings['encrypt']) && $settings['passphrase'] === '') {
            return new WP_Error('holdfast_pass', 'Encryption needs a passphrase, or turn encryption off.');
        }
        return $settings;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function catalog() {
        $rows = get_option(self::CATALOG, array());
        return is_array($rows) ? $rows : array();
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function add_backup($row) {
        $rows = self::catalog();
        $next = array();
        foreach ($rows as $existing) {
            if (!isset($existing['id']) || $existing['id'] !== $row['id']) {
                $next[] = $existing;
            }
        }
        array_unshift($next, $row);
        update_option(self::CATALOG, $next, false);
    }

    /**
     * @param string $id
     */
    public static function remove_backup($id) {
        $next = array();
        foreach (self::catalog() as $row) {
            if (!isset($row['id']) || $row['id'] !== $id) {
                $next[] = $row;
            }
        }
        update_option(self::CATALOG, $next, false);
    }

    /**
     * @param string $id
     * @return array<string, mixed>|null
     */
    public static function find_backup($id) {
        foreach (self::catalog() as $row) {
            if (isset($row['id']) && $row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $settings
     * @param int|null $now
     * @return bool
     */
    public static function due($settings, $now = null) {
        if ($settings['schedule'] === 'off') {
            return false;
        }
        $now = $now === null ? time() : (int) $now;
        $last = (int) $settings['last_success'];
        if ($settings['schedule'] === '12h') {
            return ($now - $last) >= 12 * 3600;
        }
        $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
        $dt = new DateTime('@' . $now);
        $dt->setTimezone($tz);
        $hour = (int) $settings['schedule_hour'];
        $minute = (int) $settings['schedule_minute'];
        $now_hour = (int) $dt->format('G');
        $now_minute = (int) $dt->format('i');
        if ($now_hour < $hour || ($now_hour === $hour && $now_minute < $minute)) {
            return false;
        }
        if ($settings['schedule'] === 'daily') {
            $run = clone $dt;
            $run->setTime($hour, $minute, 0);
            return $last < $run->getTimestamp();
        }
        if ($settings['schedule'] === 'weekly') {
            return ($now - $last) >= 6 * 86400;
        }
        if ($settings['schedule'] === 'monthly') {
            $last_key = $last > 0 ? wp_date('Y-m', $last) : '';
            $now_key = wp_date('Y-m', $now);
            return $last_key !== $now_key;
        }
        return false;
    }
}
