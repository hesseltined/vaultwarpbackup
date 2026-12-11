<?php
/**
 * Purpose: Copy UpdraftPlus schedule, retention, and remote storage into Vault Warp settings.
 * Author: Doug Hesseltine
 * Created: 2026-12-01
 * Modified: 2026-12-10
 * Version: 1.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Migrate {

    /**
     * Read UpdraftPlus options, save them here, and open the review wizard.
     *
     * @return true|WP_Error
     */
    public static function import() {
        $saved = self::saved_options();
        if (!$saved) {
            return new WP_Error('vault_warp_migrate', 'UpdraftPlus settings were not found on this site.');
        }
        $mapped = self::map($saved);
        $settings = Vault_Warp_Options::get();
        foreach ($mapped['settings'] as $key => $value) {
            $settings[$key] = $value;
        }
        Vault_Warp_Options::update($settings);
        update_option('vault_warp_setup', array(
            'at' => time(),
            'source' => 'updraft',
            'notes' => $mapped['notes'],
        ), false);
        Vault_Warp_Log::write('Imported schedule and storage settings from UpdraftPlus.');
        return true;
    }

    /**
     * @return bool
     */
    public static function available() {
        return self::saved_options() !== array();
    }

    /**
     * @param array<string, mixed> $saved
     * @return array{settings:array<string, mixed>,notes:array<int, string>}
     */
    public static function map($saved) {
        $settings = array();
        $notes = array();
        self::map_schedule($saved, $settings, $notes);
        self::map_retention($saved, $settings, $notes);
        self::map_mail($saved, $settings, $notes);
        self::map_passphrase($saved, $settings, $notes);
        self::map_files($saved, $settings, $notes);
        $remote = self::map_remote($saved, $settings, $notes);
        if (!$remote && !empty($saved['updraft_delete_local']) && (string) $saved['updraft_delete_local'] !== '0') {
            $notes[] = 'UpdraftPlus deletes the local copy after upload. No supported remote was found, so Vault Warp keeps backups on this server.';
            $settings['keep_local'] = 1;
            $settings['destinations'] = array('local');
            $settings['remote'] = 'none';
        }
        return array(
            'settings' => $settings,
            'notes' => $notes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function saved_options() {
        $names = array(
            'updraft_interval',
            'updraft_interval_database',
            'updraft_starttime_files',
            'updraft_starttime_db',
            'updraft_retain',
            'updraft_retain_db',
            'updraft_retain_extrarules',
            'updraft_delete_local',
            'updraft_email',
            'updraft_report_wholebackup',
            'updraft_report_warningsonly',
            'updraft_service',
            'updraft_ftp',
            'updraft_sftp',
            'updraft_s3',
            'updraft_s3generic',
            'updraft_dropbox',
            'updraft_googledrive',
            'updraft_encryptionphrase',
            'updraft_autobackup_default',
            'updraft_include_plugins',
            'updraft_include_themes',
            'updraft_include_uploads',
            'updraft_include_mu-plugins',
            'updraft_include_others',
            'updraft_include_uploads_exclude',
            'updraft_include_others_exclude',
            'updraft_include_more_path',
        );
        $saved = array();
        foreach ($names as $name) {
            $value = get_option($name, null);
            if ($value === null || $value === false) {
                continue;
            }
            $saved[$name] = $value;
        }
        if (!isset($saved['updraft_interval']) && !isset($saved['updraft_service'])) {
            return array();
        }
        return $saved;
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     */
    private static function map_schedule($saved, &$settings, &$notes) {
        $files = self::interval(isset($saved['updraft_interval']) ? $saved['updraft_interval'] : '');
        $database = self::interval(isset($saved['updraft_interval_database']) ? $saved['updraft_interval_database'] : '');
        $files_raw = isset($saved['updraft_interval']) ? (string) $saved['updraft_interval'] : '';
        $database_raw = isset($saved['updraft_interval_database']) ? (string) $saved['updraft_interval_database'] : '';
        $chosen = self::sooner($files, $database);
        $chosen_raw = $chosen === $database && $database !== $files ? $database_raw : $files_raw;
        if ($chosen === null) {
            $notes[] = 'The UpdraftPlus schedule did not match a Vault Warp schedule, so the current schedule was left as it is.';
            return;
        }
        $settings['schedule'] = $chosen;
        if ($files !== null && $database !== null && $files !== $database) {
            $notes[] = 'File and database schedules differed. Vault Warp runs them together on the shorter one.';
        }
        if ($files_raw === 'hourly' || $chosen_raw === 'hourly') {
            $notes[] = 'An hourly UpdraftPlus schedule is every 2 hours here. That is the shortest Vault Warp schedule.';
        }
        $start = null;
        if (isset($saved['updraft_starttime_files'])) {
            $start = self::clock($saved['updraft_starttime_files']);
        }
        if ($start === null && isset($saved['updraft_starttime_db'])) {
            $start = self::clock($saved['updraft_starttime_db']);
        }
        if ($start !== null) {
            $settings['schedule_hour'] = $start[0];
            $settings['schedule_minute'] = $start[1];
        }
        if (!empty($saved['updraft_autobackup_default']) && (string) $saved['updraft_autobackup_default'] !== '0') {
            $settings['preupdate'] = 1;
        }
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     */
    private static function map_retention($saved, &$settings, &$notes) {
        $files = isset($saved['updraft_retain']) ? (int) $saved['updraft_retain'] : 0;
        $database = isset($saved['updraft_retain_db']) ? (int) $saved['updraft_retain_db'] : 0;
        $count = max($files, $database);
        if ($count < 1) {
            $count = 100;
            $notes[] = 'UpdraftPlus was set to keep every backup. Vault Warp keeps 100 days of backups.';
        }
        $days = min(3650, $count);
        foreach (array('', 'remote_') as $prefix) {
            $settings[$prefix . 'retention_daily'] = $days;
            $settings[$prefix . 'retention_weekly'] = 0;
            $settings[$prefix . 'retention_monthly'] = 0;
            $settings[$prefix . 'retention_yearly'] = 0;
        }
        if (!empty($saved['updraft_retain_extrarules']) && is_array($saved['updraft_retain_extrarules'])) {
            $notes[] = 'Extra UpdraftPlus retention rules were not copied. The keep count became that many days of backups.';
        }
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     */
    private static function map_mail($saved, &$settings, &$notes) {
        $email = isset($saved['updraft_email']) ? strtolower(trim((string) $saved['updraft_email'])) : '';
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $settings['email'] = $email;
        $warnings_only = isset($saved['updraft_report_warningsonly']) ? $saved['updraft_report_warningsonly'] : '';
        $warnings = $warnings_only === 1 || $warnings_only === '1' || $warnings_only === true;
        $settings['email_success'] = $warnings ? 0 : 1;
        if ($warnings) {
            $notes[] = 'UpdraftPlus mailed only warnings. Leave the address off in the review if you want the same.';
        }
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     */
    private static function map_passphrase($saved, &$settings, &$notes) {
        $phrase = isset($saved['updraft_encryptionphrase']) ? (string) $saved['updraft_encryptionphrase'] : '';
        if ($phrase === '') {
            return;
        }
        $settings['passphrase'] = $phrase;
        $settings['encrypt'] = 1;
        $notes[] = 'The passphrase is for new Vault Warp database archives. Existing UpdraftPlus files stay in their own format.';
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     */
    private static function map_files($saved, &$settings, &$notes) {
        $skipped = array();
        $labels = array(
            'updraft_include_plugins' => 'plugins',
            'updraft_include_themes' => 'themes',
            'updraft_include_uploads' => 'uploads',
            'updraft_include_mu-plugins' => 'must-use plugins',
            'updraft_include_others' => 'other files',
        );
        foreach ($labels as $key => $label) {
            if (isset($saved[$key]) && (string) $saved[$key] === '0') {
                $skipped[] = $label;
            }
        }
        if ($skipped) {
            $notes[] = 'UpdraftPlus was not backing up ' . implode(', ', $skipped) . '. A Vault Warp backup includes every part unless you turn it off when you start it.';
        }
        $exclude = self::exclude_lines($saved);
        if ($exclude !== '') {
            $settings['exclude'] = $exclude;
        }
        if (!empty($saved['updraft_include_more_path'])) {
            $extra = $saved['updraft_include_more_path'];
            if (is_array($extra)) {
                $extra = implode("\n", $extra);
            }
            $extra = trim((string) $extra);
            if ($extra !== '') {
                $settings['extra_paths'] = $extra;
            }
        }
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     * @return bool
     */
    private static function map_remote($saved, &$settings, &$notes) {
        $services = self::services(isset($saved['updraft_service']) ? $saved['updraft_service'] : '');
        $destinations = array();
        $file_login = false;
        $saw_s3 = false;
        $known = array('ftp', 'sftp', 's3', 's3generic', 'dropbox', 'googledrive', 'googlecloud', 'webdav', 'email', 'updraftvault', 'azure', 'backblaze', 'onedrive', 'pcloud', 'dreamobjects', 'cloudfiles', 'openstack');
        foreach ($services as $service) {
            if (!in_array($service, $known, true)) {
                $notes[] = 'Left out ' . $service . '. Vault Warp does not store backups there.';
                continue;
            }
            if (in_array($service, array('googlecloud', 'webdav', 'email', 'updraftvault', 'azure', 'backblaze', 'onedrive', 'pcloud', 'dreamobjects', 'cloudfiles', 'openstack'), true)) {
                $notes[] = 'Left out ' . $service . '. Vault Warp does not store backups there.';
                continue;
            }
            if (($service === 'ftp' || $service === 'sftp') && $file_login) {
                $notes[] = 'UpdraftPlus had both FTP and SFTP. Vault Warp kept the first file login.';
                continue;
            }
            if (($service === 's3' || $service === 's3generic') && $saw_s3) {
                $notes[] = 'UpdraftPlus had two S3 accounts. Vault Warp kept the first.';
                continue;
            }
            $option = $service === 's3generic' ? 'updraft_s3generic' : 'updraft_' . $service;
            $row = self::instance(isset($saved[$option]) ? $saved[$option] : null);
            if ($service === 'ftp' || $service === 'sftp') {
                if (!self::map_file_login($service, $row, $settings, $notes)) {
                    continue;
                }
                $file_login = true;
                $destinations[] = $service;
                continue;
            }
            if ($service === 's3' || $service === 's3generic') {
                if (!self::map_s3($row, $settings, $notes)) {
                    continue;
                }
                $saw_s3 = true;
                $destinations[] = 's3';
                continue;
            }
            if ($service === 'googledrive') {
                if (!self::map_google($row, $settings, $notes)) {
                    continue;
                }
                $destinations[] = 'gdrive';
                continue;
            }
            if ($service === 'dropbox') {
                if (!self::map_dropbox($row, $settings, $notes)) {
                    continue;
                }
                $destinations[] = 'dropbox';
            }
        }
        $delete_local = !empty($saved['updraft_delete_local']) && (string) $saved['updraft_delete_local'] !== '0';
        if ($destinations) {
            $settings['keep_local'] = $delete_local ? 0 : 1;
            $settings['remote'] = $destinations[0];
            $settings['destinations'] = $delete_local ? $destinations : array_merge(array('local'), $destinations);
            return true;
        }
        return false;
    }

    /**
     * @param string $service
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     * @return bool
     */
    private static function map_file_login($service, $row, &$settings, &$notes) {
        if (!is_array($row) || empty($row['host']) || empty($row['user'])) {
            $notes[] = 'The ' . strtoupper($service) . ' service was selected, but the host or user was empty.';
            return false;
        }
        $host = self::line($row['host']);
        $port = $service === 'sftp' ? 22 : 21;
        if (isset($row['port']) && (int) $row['port'] > 0) {
            $port = min(65535, (int) $row['port']);
        } elseif (preg_match('/^(.+):(\d+)$/', $host, $found)) {
            $host = $found[1];
            $port = min(65535, (int) $found[2]);
        }
        $pass = isset($row['pass']) ? (string) $row['pass'] : '';
        $path = isset($row['path']) ? self::line($row['path']) : '';
        $settings['ftp_host'] = $host;
        $settings['sftp_host'] = $host;
        $settings['ftp_port'] = $port;
        $settings['sftp_port'] = $port;
        $settings['ftp_user'] = self::line($row['user']);
        $settings['sftp_user'] = self::line($row['user']);
        $settings['ftp_path'] = $path;
        $settings['sftp_path'] = $path;
        if ($pass !== '') {
            $settings['ftp_pass'] = $pass;
            $settings['sftp_pass'] = $pass;
        } else {
            $notes[] = strtoupper($service) . ' did not include a password. Type it on the Remote storage tab.';
        }
        $settings['ftp_tls'] = 0;
        if ($service === 'ftp' && isset($row['passive']) && (string) $row['passive'] === '0') {
            $notes[] = 'UpdraftPlus had passive FTP turned off. Vault Warp uses passive FTP.';
        }
        return true;
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     * @return bool
     */
    private static function map_s3($row, &$settings, &$notes) {
        if (!is_array($row)) {
            $notes[] = 'S3 was selected, but its settings were empty.';
            return false;
        }
        $key = isset($row['accesskey']) ? self::line($row['accesskey']) : '';
        $secret = isset($row['secretkey']) ? (string) $row['secretkey'] : '';
        $path = isset($row['path']) ? trim(self::line($row['path']), '/') : '';
        $bucket = isset($row['bucket']) ? self::line($row['bucket']) : '';
        $prefix = '';
        if ($bucket === '' && $path !== '') {
            $parts = explode('/', $path, 2);
            $bucket = $parts[0];
            $prefix = isset($parts[1]) ? $parts[1] : '';
        } else {
            $prefix = $path;
        }
        if ($key === '' || $secret === '' || $bucket === '') {
            $notes[] = 'S3 was selected, but the key, secret, or bucket was empty.';
            return false;
        }
        $settings['s3_key'] = $key;
        $settings['s3_secret'] = $secret;
        $settings['s3_bucket'] = $bucket;
        $settings['s3_prefix'] = $prefix;
        $endpoint = isset($row['endpoint']) ? self::line($row['endpoint']) : '';
        $settings['s3_endpoint'] = '';
        $settings['s3_allow_http'] = 0;
        if ($endpoint !== '' && stripos($endpoint, 'amazonaws.com') === false) {
            $settings['s3_endpoint'] = $endpoint;
            $settings['s3_allow_http'] = stripos($endpoint, 'http://') === 0 ? 1 : 0;
        }
        $region = isset($row['region']) ? self::line($row['region']) : '';
        if ($region === '' && isset($row['location'])) {
            $region = self::line($row['location']);
        }
        if ($region !== '') {
            $settings['s3_region'] = $region;
        }
        $sse = isset($row['server_side_encryption']) ? (string) $row['server_side_encryption'] : '';
        $settings['s3_sse'] = ($sse !== '' && $sse !== '0') ? 1 : 0;
        return true;
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     * @return bool
     */
    private static function map_google($row, &$settings, &$notes) {
        if (!is_array($row)) {
            $notes[] = 'Google Drive was selected, but its settings were empty.';
            return false;
        }
        $refresh = self::refresh_token(isset($row['token']) ? $row['token'] : '');
        $settings['gd_client_id'] = isset($row['clientid']) ? self::line($row['clientid']) : '';
        if (!empty($row['secret'])) {
            $settings['gd_client_secret'] = (string) $row['secret'];
        }
        $settings['gd_folder'] = isset($row['folder']) ? self::line($row['folder']) : '';
        if ($refresh === '') {
            $notes[] = 'Google Drive needs a fresh connection on the Remote storage tab. The saved UpdraftPlus token cannot be reused.';
            return false;
        }
        $settings['gd_refresh'] = $refresh;
        return true;
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $settings
     * @param array<int, string> $notes
     * @return bool
     */
    private static function map_dropbox($row, &$settings, &$notes) {
        if (!is_array($row)) {
            $notes[] = 'Dropbox was selected, but its settings were empty.';
            return false;
        }
        $refresh = self::refresh_token(isset($row['token']) ? $row['token'] : '');
        if ($refresh === '' && isset($row['tk_access_token'])) {
            $refresh = self::refresh_token($row['tk_access_token']);
        }
        $settings['dbx_key'] = isset($row['appkey']) ? self::line($row['appkey']) : '';
        if (!empty($row['secret'])) {
            $settings['dbx_secret'] = (string) $row['secret'];
        }
        $settings['dbx_folder'] = isset($row['folder']) ? self::line($row['folder']) : '';
        if ($refresh === '') {
            $notes[] = 'Dropbox needs a fresh connection on the Remote storage tab. The saved UpdraftPlus token cannot be reused.';
            return false;
        }
        $settings['dbx_refresh'] = $refresh;
        return true;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function refresh_token($value) {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded;
            }
        }
        if (is_array($value) && !empty($value['refresh_token']) && is_string($value['refresh_token'])) {
            return $value['refresh_token'];
        }
        return '';
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    private static function instance($value) {
        if (!is_array($value)) {
            return null;
        }
        if (isset($value['host']) || isset($value['accesskey']) || isset($value['appkey']) || isset($value['clientid'])) {
            return $value;
        }
        if (empty($value['settings']) || !is_array($value['settings'])) {
            return null;
        }
        $fallback = null;
        foreach ($value['settings'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($fallback === null) {
                $fallback = $row;
            }
            if (!array_key_exists('instance_enabled', $row) || (string) $row['instance_enabled'] === '1') {
                return $row;
            }
        }
        return $fallback;
    }

    /**
     * @param mixed $value
     * @return array<int, string>
     */
    private static function services($value) {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return array();
        }
        $list = array();
        foreach ($value as $service) {
            $service = strtolower(trim((string) $service));
            if ($service !== '' && !in_array($service, $list, true)) {
                $list[] = $service;
            }
        }
        return $list;
    }

    /**
     * @param mixed $value
     * @return string|null
     */
    private static function interval($value) {
        $map = array(
            'manual' => 'off',
            'hourly' => '2h',
            'every2hours' => '2h',
            'every4hours' => '4h',
            'every8hours' => '8h',
            'twicedaily' => '12h',
            'daily' => 'daily',
            'weekly' => 'weekly',
            'fortnightly' => 'fortnightly',
            'monthly' => 'monthly',
        );
        $key = strtolower(trim((string) $value));
        return isset($map[$key]) ? $map[$key] : null;
    }

    /**
     * @param string|null $files
     * @param string|null $database
     * @return string|null
     */
    private static function sooner($files, $database) {
        $rank = array('2h' => 1, '4h' => 2, '8h' => 3, '12h' => 4, 'daily' => 5, 'weekly' => 6, 'fortnightly' => 7, 'monthly' => 8, 'off' => 9);
        if ($files === null) {
            return $database;
        }
        if ($database === null) {
            return $files;
        }
        return $rank[$files] <= $rank[$database] ? $files : $database;
    }

    /**
     * @param mixed $value
     * @return array{0:int,1:int}|null
     */
    private static function clock($value) {
        if (is_numeric($value)) {
            $hour = (int) $value;
            if ($hour >= 0 && $hour <= 23) {
                return array($hour, 0);
            }
        }
        if (is_string($value) && preg_match('/^(\d{1,2}):(\d{2})$/', trim($value), $found)) {
            $hour = (int) $found[1];
            $minute = (int) $found[2];
            if ($hour >= 0 && $hour <= 23 && $minute >= 0 && $minute <= 59) {
                return array($hour, $minute);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $saved
     * @return string
     */
    private static function exclude_lines($saved) {
        $raw = array();
        foreach (array('updraft_include_uploads_exclude', 'updraft_include_others_exclude') as $key) {
            if (!empty($saved[$key]) && is_string($saved[$key])) {
                $raw = array_merge($raw, explode(',', $saved[$key]));
            }
        }
        $lines = array();
        foreach ($raw as $item) {
            $item = trim(str_replace('*', '', (string) $item));
            $item = trim($item, "/ \t");
            if ($item === '' || strpos($item, '..') !== false || strpos($item, '/') !== false) {
                continue;
            }
            if (!in_array($item, $lines, true)) {
                $lines[] = $item;
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function line($value) {
        $value = trim(strip_tags((string) $value));
        $value = preg_replace('/[\r\n\0]+/', '', $value);
        return is_string($value) ? $value : '';
    }
}
