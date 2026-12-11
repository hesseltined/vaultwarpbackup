<?php
/**
 * Purpose: Load, save, and validate Vault Warp settings and the backup catalog.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-10
 * Version: 1.4.9
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Options {

    const KEY = 'vault_warp_settings';
    const CATALOG = 'vault_warp_catalog';
    const PASSPHRASE_MASK = '***********';
    const SEAL = 'vwsec1:';
    const SEAL2 = 'vwsec2:';

    /**
     * Settings stored encrypted with this site's AUTH keys.
     *
     * @return array<int, string>
     */
    public static function secret_fields() {
        return array('passphrase', 'ftp_pass', 'sftp_pass', 's3_secret', 'gd_client_secret', 'gd_refresh', 'dbx_secret', 'dbx_refresh');
    }

    /**
     * Ready-made daily, weekly, monthly, and yearly counts.
     * Each side is daily, weekly, monthly, yearly.
     *
     * @return array<string, array{label:string,local:array<int,int>,remote:array<int,int>}>
     */
    public static function retention_presets() {
        return array(
            'standard' => array(
                'label' => 'Standard — 5 days, 4 weeks, 12 months, 1 year here, 2 years on the remote',
                'local' => array(5, 4, 12, 1),
                'remote' => array(5, 4, 12, 2),
            ),
            'short' => array(
                'label' => 'Short — 7 days, 4 weeks, 3 months',
                'local' => array(7, 4, 3, 0),
                'remote' => array(7, 4, 3, 0),
            ),
            'year' => array(
                'label' => 'Full year — 30 days, 12 weeks, 12 months, 1 year',
                'local' => array(30, 12, 12, 1),
                'remote' => array(30, 12, 12, 1),
            ),
            'archive' => array(
                'label' => 'Long archive — 14 days, 8 weeks, 24 months, 5 years',
                'local' => array(14, 8, 24, 5),
                'remote' => array(14, 8, 24, 5),
            ),
        );
    }

    public static function defaults() {
        $standard = self::retention_presets();
        $standard = $standard['standard'];
        return array(
            'schedule' => 'off',
            'time_zone' => 'local',
            'time_clock' => '24',
            'schedule_hour' => 3,
            'schedule_minute' => 0,
            'retention_daily' => $standard['local'][0],
            'retention_weekly' => $standard['local'][1],
            'retention_monthly' => $standard['local'][2],
            'retention_yearly' => $standard['local'][3],
            'remote_retention_daily' => $standard['remote'][0],
            'remote_retention_weekly' => $standard['remote'][1],
            'remote_retention_monthly' => $standard['remote'][2],
            'remote_retention_yearly' => $standard['remote'][3],
            'remote_can_delete' => '',
            'remote_test_path' => '',
            'email' => '',
            'email_success' => 0,
            'exclude' => "cache\nupgrade",
            'tables' => array(),
            'encrypt' => 0,
            'passphrase' => '',
            'anonymize' => 0,
            'extra_paths' => '',
            'destinations' => array('local'),
            'keep_local' => 1,
            'remote' => 'none',
            'preupdate' => 0,
            'incremental_default' => 0,
            'ftp_host' => '',
            'ftp_port' => 21,
            'ftp_user' => '',
            'ftp_pass' => '',
            'ftp_path' => '',
            'sftp_host' => '',
            'sftp_port' => 22,
            'sftp_user' => '',
            'sftp_pass' => '',
            'sftp_path' => '',
            'sftp_hostkey' => '',
            'ftp_tls' => 0,
            's3_key' => '',
            's3_secret' => '',
            's3_region' => 'us-east-1',
            's3_bucket' => '',
            's3_prefix' => 'vault-warp',
            's3_endpoint' => '',
            's3_allow_http' => 0,
            's3_sse' => 0,
            's3_ia' => 0,
            'gd_client_id' => '',
            'gd_client_secret' => '',
            'gd_refresh' => '',
            'gd_folder' => '',
            'dbx_key' => '',
            'dbx_secret' => '',
            'dbx_refresh' => '',
            'dbx_folder' => '/Vault Warp',
            'last_success' => 0,
            'pull_hash' => '',
            'pull_expires' => 0,
            'pull_started' => 0,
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
        $plain = false;
        foreach (self::secret_fields() as $field) {
            if (!isset($saved[$field]) || !is_string($saved[$field]) || $saved[$field] === '') {
                continue;
            }
            if (self::is_sealed($saved[$field])) {
                $opened = self::unseal_text($saved[$field], 'settings.' . $field);
                if ($opened !== '' && strpos($saved[$field], self::SEAL2) !== 0) {
                    $plain = true;
                }
                $saved[$field] = $opened;
            } else {
                $plain = true;
            }
        }
        if (array_key_exists('gate_hash', $saved)) {
            unset($saved['gate_hash']);
            $plain = true;
        }
        if ($plain) {
            self::update($saved);
        }
        $settings = array_merge(self::defaults(), $saved);
        $settings = self::retention_saved($settings, $saved, '');
        $settings = self::retention_saved($settings, $saved, 'remote_');
        if (!array_key_exists('remote', $saved)) {
            $remote = 'none';
            $destinations = isset($settings['destinations']) && is_array($settings['destinations']) ? $settings['destinations'] : array();
            foreach ($destinations as $dest) {
                if ($dest !== 'local') {
                    $remote = $dest;
                    break;
                }
            }
            $settings['remote'] = $remote;
            $settings['keep_local'] = !$destinations || in_array('local', $destinations, true) ? 1 : 0;
        }
        return $settings;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function update($settings) {
        foreach (self::secret_fields() as $field) {
            if (isset($settings[$field]) && is_string($settings[$field]) && $settings[$field] !== '' && !self::is_sealed($settings[$field])) {
                $settings[$field] = self::seal_text($settings[$field], 'settings.' . $field);
            }
        }
        update_option(self::KEY, $settings, false);
    }

    /**
     * The settings row as it goes into a backup: secrets readable, so a restore on
     * a site with different AUTH keys still has them. Encrypted backups stay protected
     * by the passphrase. The destination encrypts them again on its first read.
     *
     * @param string $raw
     * @return string
     */
    public static function portable_value($raw) {
        $saved = maybe_unserialize($raw);
        if (!is_array($saved)) {
            return $raw;
        }
        foreach (self::secret_fields() as $field) {
            if (isset($saved[$field]) && is_string($saved[$field]) && self::is_sealed($saved[$field])) {
                $saved[$field] = self::unseal_text($saved[$field], 'settings.' . $field);
            }
        }
        return serialize($saved);
    }

    /**
     * True when wp-config still has the sample AUTH_KEY or AUTH_SALT.
     *
     * @return bool
     */
    public static function auth_keys_weak() {
        foreach (array('AUTH_KEY', 'AUTH_SALT') as $name) {
            if (!defined($name)) {
                return true;
            }
            $value = (string) constant($name);
            if ($value === '' || strpos($value, 'put your unique phrase here') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $value
     * @return bool
     */
    public static function is_sealed($value) {
        return strpos($value, self::SEAL2) === 0 || strpos($value, self::SEAL) === 0;
    }

    /**
     * @return array<int, string>
     */
    private static function seal_keys() {
        $keys = array();
        if (function_exists('wp_salt')) {
            $salt = wp_salt('auth');
            if (is_string($salt) && $salt !== '') {
                $keys[] = hash_hmac('sha256', 'vault-warp-settings', $salt, true);
            }
        }
        $legacy = (defined('AUTH_KEY') ? (string) AUTH_KEY : '') . (defined('AUTH_SALT') ? (string) AUTH_SALT : '');
        if ($legacy !== '') {
            $legacy_key = hash_hmac('sha256', 'vault-warp-settings', $legacy, true);
            if (!in_array($legacy_key, $keys, true)) {
                $keys[] = $legacy_key;
            }
        }
        return $keys;
    }

    /**
     * Seal text so it is bound to the field that stores it.
     *
     * @param string $plain
     * @param string $aad
     * @return string
     */
    public static function seal_text($plain, $aad) {
        $keys = self::seal_keys();
        if (!$keys || !function_exists('openssl_encrypt')) {
            return $plain;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $keys[0], OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            return $plain;
        }
        return self::SEAL2 . base64_encode($iv . $tag . $cipher);
    }

    /**
     * @param string $sealed
     * @param string $aad
     * @return string
     */
    public static function unseal_text($sealed, $aad) {
        if (!is_string($sealed) || !self::is_sealed($sealed) || !function_exists('openssl_decrypt')) {
            return '';
        }
        $prefix = strpos($sealed, self::SEAL2) === 0 ? self::SEAL2 : self::SEAL;
        $raw = base64_decode(substr($sealed, strlen($prefix)), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $aad_list = $prefix === self::SEAL2 ? array($aad) : array('');
        foreach (self::seal_keys() as $key) {
            foreach ($aad_list as $one) {
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $one);
                if (is_string($plain)) {
                    return $plain;
                }
            }
        }
        return '';
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $current
     * @return array<string, mixed>|WP_Error
     */
    /**
     * Old keep-newest and days-then-weeks settings become daily and weekly counts.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $saved
     * @param string $prefix
     * @return array<string, mixed>
     */
    private static function retention_saved($settings, $saved, $prefix) {
        if (array_key_exists($prefix . 'retention_daily', $saved)) {
            return $settings;
        }
        $legacy = array_key_exists($prefix . 'retention_mode', $saved)
            || array_key_exists($prefix . 'retention_count', $saved)
            || array_key_exists($prefix . 'retention_daily_days', $saved);
        if (!$legacy) {
            if ($prefix === 'remote_') {
                foreach (array('daily', 'weekly', 'monthly', 'yearly') as $tier) {
                    $settings['remote_retention_' . $tier] = $settings['retention_' . $tier];
                }
            }
            return $settings;
        }
        $mode = isset($saved[$prefix . 'retention_mode']) ? (string) $saved[$prefix . 'retention_mode'] : 'count';
        if ($mode === 'age') {
            $settings[$prefix . 'retention_daily'] = max(0, (int) (isset($saved[$prefix . 'retention_daily_days']) ? $saved[$prefix . 'retention_daily_days'] : 7));
            $settings[$prefix . 'retention_weekly'] = max(0, (int) (isset($saved[$prefix . 'retention_weekly_weeks']) ? $saved[$prefix . 'retention_weekly_weeks'] : 0));
            $settings[$prefix . 'retention_monthly'] = 0;
            $settings[$prefix . 'retention_yearly'] = 0;
            return $settings;
        }
        $count = isset($saved[$prefix . 'retention_count']) ? (int) $saved[$prefix . 'retention_count'] : 5;
        $settings[$prefix . 'retention_daily'] = max(1, $count);
        $settings[$prefix . 'retention_weekly'] = 0;
        $settings[$prefix . 'retention_monthly'] = 0;
        $settings[$prefix . 'retention_yearly'] = 0;
        return $settings;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $settings
     * @param string $prefix
     * @return array<string, mixed>
     */
    private static function retention_from_post($post, $settings, $prefix) {
        $caps = array(
            'daily' => 3650,
            'weekly' => 520,
            'monthly' => 240,
            'yearly' => 50,
        );
        $fallback = self::defaults();
        foreach ($caps as $tier => $cap) {
            $key = $prefix . 'retention_' . $tier;
            $raw = isset($post[$key]) ? $post[$key] : $fallback[$key];
            $settings[$key] = min($cap, max(0, (int) $raw));
        }
        return $settings;
    }

    public static function from_post($post, $current) {
        $settings = $current;
        $schedule = isset($post['schedule']) ? sanitize_text_field($post['schedule']) : 'off';
        $allowed_schedule = array_keys(self::schedules());
        $settings['schedule'] = in_array($schedule, $allowed_schedule, true) ? $schedule : 'off';
        if (isset($post['time_zone'])) {
            $settings['time_zone'] = sanitize_key($post['time_zone']) === 'utc' ? 'utc' : 'local';
        }
        if (isset($post['time_clock'])) {
            $settings['time_clock'] = sanitize_key($post['time_clock']) === '12' ? '12' : '24';
        }
        $settings['schedule_hour'] = min(23, max(0, (int) (isset($post['schedule_hour']) ? $post['schedule_hour'] : 3)));
        $settings['schedule_minute'] = min(59, max(0, (int) (isset($post['schedule_minute']) ? $post['schedule_minute'] : 0)));
        $settings = self::retention_from_post($post, $settings, '');
        $settings = self::retention_from_post($post, $settings, 'remote_');
        $settings['email'] = isset($post['email']) ? sanitize_email($post['email']) : '';
        $settings['email_success'] = empty($post['email_success']) ? 0 : 1;
        $settings['exclude'] = isset($post['exclude']) ? sanitize_textarea_field($post['exclude']) : '';
        $settings['extra_paths'] = isset($post['extra_paths']) ? sanitize_textarea_field($post['extra_paths']) : '';
        $settings['encrypt'] = empty($post['encrypt']) ? 0 : 1;
        $settings['anonymize'] = empty($post['anonymize']) ? 0 : 1;
        $settings['preupdate'] = empty($post['preupdate']) ? 0 : 1;
        $settings['incremental_default'] = empty($post['incremental_default']) ? 0 : 1;
        $posted_pass = isset($post['passphrase']) ? (string) $post['passphrase'] : '';
        if ($posted_pass !== '' && $posted_pass !== self::PASSPHRASE_MASK) {
            $settings['passphrase'] = $posted_pass;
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
        $settings = self::apply_storage_fields($post, $settings);
        if (is_wp_error($settings)) {
            return $settings;
        }
        unset($settings['gate_hash']);
        if (!empty($settings['encrypt']) && $settings['passphrase'] === '') {
            return new WP_Error('vault_warp_pass', 'Encryption needs a passphrase, or turn encryption off.');
        }
        return $settings;
    }

    /**
     * Remote destinations, not the copy on this server.
     *
     * @param array<string, mixed> $settings
     * @return array<int, string>
     */
    public static function remote_list($settings) {
        $list = array();
        $destinations = isset($settings['destinations']) && is_array($settings['destinations']) ? $settings['destinations'] : array();
        foreach ($destinations as $dest) {
            if ($dest !== 'local' && !in_array($dest, $list, true)) {
                $list[] = $dest;
            }
        }
        if (!$list && !empty($settings['remote']) && $settings['remote'] !== 'none') {
            $list[] = (string) $settings['remote'];
        }
        return $list;
    }

    /**
     * Write the remote-storage fields from a form post onto the current settings.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $settings
     * @return array<string, mixed>|WP_Error
     */
    public static function apply_storage_fields($post, $settings) {
        $use_sftp = isset($post['use_sftp']) && (string) $post['use_sftp'] !== '0' && (string) $post['use_sftp'] !== '';
        $picked = array();
        $on = array(
            'ftp' => 'remote_ftp',
            's3' => 'remote_s3',
            'gdrive' => 'remote_gdrive',
            'dropbox' => 'remote_dropbox',
        );
        if (!isset($post['remote_ftp']) && isset($post['remote'])) {
            $legacy = sanitize_text_field($post['remote']);
            if (in_array($legacy, array('ftp', 'sftp', 's3', 'gdrive', 'dropbox'), true)) {
                $key = ($legacy === 'sftp') ? 'ftp' : $legacy;
                $post['remote_' . $key] = '1';
                if ($legacy === 'sftp') {
                    $use_sftp = true;
                }
            }
        }
        foreach ($on as $name => $field) {
            if (empty($post[$field]) || (string) $post[$field] === '0') {
                continue;
            }
            $picked[] = ($name === 'ftp' && $use_sftp) ? 'sftp' : $name;
        }
        $settings['remote'] = $picked ? $picked[0] : 'none';
        $settings['keep_local'] = empty($post['keep_local']) ? 0 : 1;
        $destinations = array();
        if (!empty($settings['keep_local'])) {
            $destinations[] = 'local';
        }
        foreach ($picked as $dest) {
            $destinations[] = $dest;
        }
        if (!$destinations) {
            $destinations = array('local');
            $settings['keep_local'] = 1;
        }
        $settings['destinations'] = $destinations;
        $file_host = isset($post['ftp_host']) ? sanitize_text_field($post['ftp_host']) : '';
        $file_port = min(65535, max(1, (int) (isset($post['ftp_port']) ? $post['ftp_port'] : (in_array('sftp', $picked, true) ? 22 : 21))));
        $file_user = isset($post['ftp_user']) ? sanitize_text_field($post['ftp_user']) : '';
        $file_path = isset($post['ftp_path']) ? sanitize_text_field($post['ftp_path']) : '';
        $settings['ftp_host'] = $file_host;
        $settings['sftp_host'] = $file_host;
        $settings['ftp_port'] = $file_port;
        $settings['sftp_port'] = $file_port;
        $settings['ftp_user'] = $file_user;
        $settings['sftp_user'] = $file_user;
        $settings['ftp_path'] = $file_path;
        $settings['sftp_path'] = $file_path;
        if (isset($post['ftp_pass']) && $post['ftp_pass'] !== '') {
            $settings['ftp_pass'] = (string) $post['ftp_pass'];
            $settings['sftp_pass'] = (string) $post['ftp_pass'];
        } else {
            $keep = in_array('sftp', $picked, true) ? (string) $settings['sftp_pass'] : (string) $settings['ftp_pass'];
            if ($keep === '') {
                $keep = in_array('sftp', $picked, true) ? (string) $settings['ftp_pass'] : (string) $settings['sftp_pass'];
            }
            if ($keep !== '') {
                $settings['ftp_pass'] = $keep;
                $settings['sftp_pass'] = $keep;
            }
        }
        $settings['s3_key'] = isset($post['s3_key']) ? sanitize_text_field($post['s3_key']) : '';
        if (isset($post['s3_secret']) && $post['s3_secret'] !== '') {
            $settings['s3_secret'] = (string) $post['s3_secret'];
        }
        $settings['s3_region'] = isset($post['s3_region']) ? sanitize_text_field($post['s3_region']) : 'us-east-1';
        $settings['s3_bucket'] = isset($post['s3_bucket']) ? sanitize_text_field($post['s3_bucket']) : '';
        $settings['s3_prefix'] = isset($post['s3_prefix']) ? sanitize_text_field($post['s3_prefix']) : 'vault-warp';
        $settings['s3_endpoint'] = isset($post['s3_endpoint']) ? trim(sanitize_text_field($post['s3_endpoint'])) : '';
        $settings['s3_allow_http'] = empty($post['s3_allow_http']) ? 0 : 1;
        $settings['ftp_tls'] = empty($post['ftp_tls']) ? 0 : 1;
        if (!empty($post['sftp_replace_key'])) {
            $settings['sftp_hostkey'] = '';
        }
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
        $settings['dbx_folder'] = isset($post['dbx_folder']) ? sanitize_text_field($post['dbx_folder']) : '/Vault Warp';
        if (in_array('ftp', $destinations, true) && ($settings['ftp_host'] === '' || $settings['ftp_user'] === '')) {
            return new WP_Error('vault_warp_ftp', 'FTP needs a host and a user.');
        }
        if (in_array('sftp', $destinations, true) && ($settings['sftp_host'] === '' || $settings['sftp_user'] === '')) {
            return new WP_Error('vault_warp_sftp', 'SFTP needs a host and a user.');
        }
        if (in_array('s3', $destinations, true) && ($settings['s3_bucket'] === '' || $settings['s3_key'] === '' || $settings['s3_secret'] === '')) {
            return new WP_Error('vault_warp_s3', 'S3 needs a bucket, an access key, and a secret.');
        }
        if (in_array('gdrive', $destinations, true) && $settings['gd_refresh'] === '') {
            return new WP_Error('vault_warp_gd', 'Connect Google Drive before storing backups there.');
        }
        if (in_array('dropbox', $destinations, true) && $settings['dbx_refresh'] === '') {
            return new WP_Error('vault_warp_dbx', 'Connect Dropbox before storing backups there.');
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
     * One line shown beside a backup in the list. Empty clears it.
     *
     * @param string $id
     * @param string $note
     */
    public static function set_backup_note($id, $note) {
        if (!vault_warp_safe_id($id)) {
            return;
        }
        $note = self::clean_note($note);
        $rows = self::catalog();
        $found = false;
        foreach ($rows as $index => $row) {
            if (!isset($row['id']) || $row['id'] !== $id) {
                continue;
            }
            $rows[$index]['note'] = $note;
            $found = true;
        }
        if ($found) {
            update_option(self::CATALOG, $rows, false);
        }
        $dir = Vault_Warp_Paths::storage_dir() . '/sets/' . $id;
        if (!is_dir($dir)) {
            return;
        }
        $path = $dir . '/note.txt';
        if ($note === '') {
            if (is_file($path)) {
                unlink($path);
            }
            return;
        }
        Vault_Warp_Paths::write_private($path, $note);
    }

    /**
     * @param string $note
     * @return string
     */
    public static function clean_note($note) {
        $note = trim(sanitize_text_field((string) $note));
        if (function_exists('mb_substr')) {
            return mb_substr($note, 0, 200);
        }
        return substr($note, 0, 200);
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
        $intervals = array('2h' => 2, '4h' => 4, '8h' => 8, '12h' => 12);
        if (isset($intervals[$settings['schedule']])) {
            return ($now - $last) >= $intervals[$settings['schedule']] * 3600;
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
        if ($settings['schedule'] === 'fortnightly') {
            return ($now - $last) >= 14 * 86400;
        }
        if ($settings['schedule'] === 'monthly') {
            $last_key = $last > 0 ? wp_date('Y-m', $last) : '';
            $now_key = wp_date('Y-m', $now);
            return $last_key !== $now_key;
        }
        return false;
    }

    /**
     * Timezone used when a time is shown to a person.
     *
     * @param array<string, mixed>|null $settings
     * @return DateTimeZone
     */
    public static function display_timezone($settings = null) {
        if (!is_array($settings)) {
            $settings = self::get();
        }
        if (isset($settings['time_zone']) && $settings['time_zone'] === 'utc') {
            return new DateTimeZone('UTC');
        }
        return function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
    }

    /**
     * A date and clock time, in the chosen timezone and 12-hour or 24-hour clock.
     *
     * @param int $timestamp
     * @param string $date_pattern
     * @return string
     */
    public static function format_when($timestamp, $date_pattern = 'M j, Y') {
        $settings = self::get();
        $twelve = isset($settings['time_clock']) && $settings['time_clock'] === '12';
        $clock = $twelve ? 'g:i a' : 'H:i';
        $format = $date_pattern === '' ? $clock : $date_pattern . ' ' . $clock;
        $text = wp_date($format, (int) $timestamp, self::display_timezone($settings));
        if (isset($settings['time_zone']) && $settings['time_zone'] === 'utc') {
            $text .= ' UTC';
        }
        return $text;
    }

    /**
     * Domain, date, and time. Example: yesitsmedoug.com-2026-11-30-7-32-pm
     *
     * @param string $id
     * @return string
     */
    public static function backup_name($id) {
        $dir = Vault_Warp_Paths::set_path($id);
        $raw = is_file($dir . '/manifest.json') ? file_get_contents($dir . '/manifest.json') : '';
        $manifest = json_decode((string) $raw, true);
        if (!is_array($manifest)) {
            $manifest = array();
        }
        $url = home_url();
        if (!empty($manifest['home_url'])) {
            $url = (string) $manifest['home_url'];
        } elseif (!empty($manifest['site_url'])) {
            $url = (string) $manifest['site_url'];
        }
        $host = wp_parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : '';
        $host = preg_replace('/[^a-z0-9.-]+/', '', $host);
        if (!is_string($host) || $host === '') {
            $host = 'site';
        }
        $created = isset($manifest['created']) ? (int) $manifest['created'] : 0;
        if ($created <= 0) {
            foreach (self::catalog() as $row) {
                if (isset($row['id']) && (string) $row['id'] === $id && !empty($row['time'])) {
                    $created = (int) $row['time'];
                    break;
                }
            }
        }
        if ($created <= 0) {
            $created = time();
        }
        return $host . '-' . self::filename_stamp($created);
    }

    /**
     * Date and time used in a downloaded file name.
     *
     * @param int $timestamp
     * @return string
     */
    public static function filename_stamp($timestamp) {
        $settings = self::get();
        $twelve = isset($settings['time_clock']) && $settings['time_clock'] === '12';
        $stamp = wp_date($twelve ? 'Y-m-d-g-i-a' : 'Y-m-d-H-i', (int) $timestamp, self::display_timezone($settings));
        if (isset($settings['time_zone']) && $settings['time_zone'] === 'utc') {
            $stamp .= '-utc';
        }
        return strtolower((string) $stamp);
    }

    /**
     * Choices for the schedule control, in the order they appear.
     *
     * @return array<string, string>
     */
    public static function schedules() {
        return array(
            'off' => 'Never',
            '2h' => 'Every 2 hours',
            '4h' => 'Every 4 hours',
            '8h' => 'Every 8 hours',
            '12h' => 'Every 12 hours',
            'daily' => 'Daily',
            'weekly' => 'Weekly',
            'fortnightly' => 'Every 2 weeks',
            'monthly' => 'Monthly',
        );
    }
}
