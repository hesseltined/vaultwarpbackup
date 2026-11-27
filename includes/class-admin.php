<?php
/**
 * Purpose: Settings, backup, restore, and transfer screens for Holdfast.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_Admin {

    public static function hooks() {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'oauth'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('wp_ajax_holdfast_nudge', array(__CLASS__, 'nudge'));
        $actions = array('save', 'backup', 'restore', 'delete', 'download', 'upload', 'share', 'unshare', 'pull', 'dismiss', 'unlock');
        foreach ($actions as $action) {
            add_action('admin_post_holdfast_' . $action, array(__CLASS__, $action));
        }
    }

    public static function menu() {
        add_management_page('Holdfast', 'Holdfast', 'manage_options', 'holdfast', array(__CLASS__, 'render'));
    }

    /**
     * @param string $hook
     */
    public static function assets($hook) {
        if ($hook !== 'tools_page_holdfast') {
            return;
        }
        wp_enqueue_style('holdfast-admin', plugins_url('assets/admin.css', HOLDFAST_FILE), array(), HOLDFAST_VERSION);
        wp_enqueue_script('holdfast-admin', plugins_url('assets/admin.js', HOLDFAST_FILE), array(), HOLDFAST_VERSION, true);
        $job = get_option('holdfast_job');
        wp_localize_script('holdfast-admin', 'holdfastAdmin', array(
            'nonce' => wp_create_nonce('holdfast_nudge'),
            'running' => is_array($job) && isset($job['phase']) && $job['phase'] !== 'error' ? 1 : 0,
        ));
    }

    public static function oauth() {
        if (!current_user_can('manage_options') || empty($_GET['code']) || empty($_GET['holdfast_oauth'])) {
            return;
        }
        $provider = sanitize_text_field(wp_unslash($_GET['holdfast_oauth']));
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        if (!wp_verify_nonce($state, 'holdfast_oauth_' . $provider)) {
            return;
        }
        $code = sanitize_text_field(wp_unslash($_GET['code']));
        $settings = Holdfast_Options::get();
        if ($provider === 'gdrive') {
            $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
                'timeout' => 30,
                'body' => array(
                    'code' => $code,
                    'client_id' => $settings['gd_client_id'],
                    'client_secret' => $settings['gd_client_secret'],
                    'redirect_uri' => self::redirect_uri('gdrive'),
                    'grant_type' => 'authorization_code',
                ),
            ));
            $data = is_wp_error($response) ? array() : json_decode((string) wp_remote_retrieve_body($response), true);
            if (empty($data['refresh_token']) && empty($settings['gd_refresh'])) {
                self::back('Google did not return a refresh token. Register the redirect URL, then connect again.');
            }
            if (!empty($data['refresh_token'])) {
                $settings['gd_refresh'] = $data['refresh_token'];
                Holdfast_Options::update($settings);
            }
            self::back('Google Drive is connected.');
        }
        if ($provider === 'dropbox') {
            $response = wp_remote_post('https://api.dropboxapi.com/oauth2/token', array(
                'timeout' => 30,
                'body' => array(
                    'code' => $code,
                    'client_id' => $settings['dbx_key'],
                    'client_secret' => $settings['dbx_secret'],
                    'redirect_uri' => self::redirect_uri('dropbox'),
                    'grant_type' => 'authorization_code',
                ),
            ));
            $data = is_wp_error($response) ? array() : json_decode((string) wp_remote_retrieve_body($response), true);
            if (empty($data['refresh_token']) && empty($settings['dbx_refresh'])) {
                self::back('Dropbox did not return a refresh token. Check the app key and redirect URL.');
            }
            if (!empty($data['refresh_token'])) {
                $settings['dbx_refresh'] = $data['refresh_token'];
                Holdfast_Options::update($settings);
            }
            self::back('Dropbox is connected.');
        }
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = Holdfast_Options::get();
        echo '<div class="wrap holdfast-wrap">';
        echo '<h1>Holdfast</h1>';
        echo '<p>Back up this site’s files and database. Restore that backup here, or on another WordPress site that has Holdfast installed.</p>';
        self::flashes();
        if (!self::unlocked()) {
            self::unlock_form();
            echo '</div>';
            return;
        }
        $job = get_option('holdfast_job');
        if (is_array($job)) {
            $label = Holdfast_Job::phase_label(isset($job['phase']) ? $job['phase'] : '');
            echo '<div class="holdfast-card"><h2>Current job</h2><p>' . esc_html($label) . '</p>';
            if (!empty($job['message'])) {
                echo '<p>' . esc_html($job['message']) . '</p>';
            }
            echo '<pre id="holdfast-live" class="holdfast-log">' . esc_html(Holdfast_Log::tail(30)) . '</pre>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('holdfast_action');
            echo '<input type="hidden" name="action" value="holdfast_dismiss" />';
            submit_button('Clear this job', 'secondary', 'submit', false);
            echo '</form></div>';
        }
        self::backup_forms();
        self::settings_form($settings);
        self::restore_form();
        self::transfer_form($settings);
        echo '</div>';
    }

    public static function nudge() {
        if (!current_user_can('manage_options') || !self::unlocked()) {
            wp_send_json_error(array('message' => 'Locked'), 403);
        }
        check_ajax_referer('holdfast_nudge');
        Holdfast_Job::tick();
        $job = get_option('holdfast_job');
        $done = !is_array($job) || (isset($job['phase']) && $job['phase'] === 'error');
        wp_send_json_success(array(
            'log' => Holdfast_Log::tail(30),
            'done' => $done ? 1 : 0,
            'phase' => is_array($job) && isset($job['phase']) ? Holdfast_Job::phase_label($job['phase']) : 'Finished',
        ));
    }

    public static function unlock() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage backups on this site.', 'holdfast'));
        }
        check_admin_referer('holdfast_action');
        $password = isset($_POST['gate_try']) ? (string) wp_unslash($_POST['gate_try']) : '';
        $settings = Holdfast_Options::get();
        if ($settings['gate_hash'] !== '' && wp_check_password($password, $settings['gate_hash'])) {
            $exp = time() + 12 * HOUR_IN_SECONDS;
            $sig = hash_hmac('sha256', (string) $exp, wp_salt('auth') . $settings['gate_hash']);
            setcookie('holdfast_gate', $exp . '|' . $sig, array(
                'expires' => $exp,
                'path' => (defined('COOKIEPATH') && COOKIEPATH) ? COOKIEPATH : '/',
                'secure' => is_ssl(),
                'httponly' => true,
                'samesite' => 'Strict',
            ));
            self::back('');
        }
        self::back('That screen password did not match.');
    }

    public static function dismiss() {
        self::guard();
        Holdfast_Job::dismiss();
        self::back('');
    }

    public static function save() {
        self::guard();
        $result = Holdfast_Options::from_post(wp_unslash($_POST), Holdfast_Options::get());
        if (is_wp_error($result)) {
            self::back($result->get_error_message());
        }
        Holdfast_Options::update($result);
        self::back('Settings saved.');
    }

    public static function backup() {
        self::guard();
        $started = Holdfast_Job::start(array(
            'type' => 'backup',
            'incremental' => !empty($_POST['incremental']),
            'reason' => 'manual',
        ));
        if (is_wp_error($started)) {
            self::back($started->get_error_message());
        }
        Holdfast_Job::tick();
        self::back('Backup started. Leave this screen open so it keeps moving.');
    }

    public static function restore() {
        self::guard();
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        $components = array();
        if (!empty($_POST['components']) && is_array($_POST['components'])) {
            foreach ($_POST['components'] as $component) {
                $component = sanitize_text_field(wp_unslash($component));
                if (in_array($component, array('database', 'plugins', 'themes', 'uploads', 'extra'), true)) {
                    $components[] = $component;
                }
            }
        }
        $started = Holdfast_Job::start(array(
            'type' => 'restore',
            'backup_id' => $id,
            'components' => $components,
            'old_url' => isset($_POST['old_url']) ? esc_url_raw(wp_unslash($_POST['old_url'])) : '',
            'new_url' => isset($_POST['new_url']) ? esc_url_raw(wp_unslash($_POST['new_url'])) : '',
            'passphrase' => isset($_POST['restore_pass']) ? (string) wp_unslash($_POST['restore_pass']) : '',
            'reason' => 'manual',
        ));
        if (is_wp_error($started)) {
            self::back($started->get_error_message());
        }
        Holdfast_Job::tick();
        self::back('Restore started. Visitors see the WordPress maintenance screen until it finishes.');
    }

    public static function delete() {
        self::guard();
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        if (holdfast_safe_id($id)) {
            Holdfast_Job::delete_backup_files($id);
            Holdfast_Options::remove_backup($id);
        }
        self::back('Backup deleted.');
    }

    public static function download() {
        if (!current_user_can('manage_options') || !self::unlocked()) {
            wp_die(esc_html__('You cannot download this backup.', 'holdfast'));
        }
        check_admin_referer('holdfast_action');
        $id = isset($_GET['backup_id']) ? sanitize_text_field(wp_unslash($_GET['backup_id'])) : '';
        if (!holdfast_safe_id($id)) {
            wp_die(esc_html__('That backup id is not valid.', 'holdfast'));
        }
        $file = Holdfast_Paths::set_dir($id) . '/bundle.zip';
        if (!is_file($file) || !Holdfast_Paths::is_inside_storage($file)) {
            wp_die(esc_html__('The download bundle is not on this server.', 'holdfast'));
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $id . '.zip"');
        header('Content-Length: ' . (string) filesize($file));
        readfile($file);
        exit;
    }

    public static function upload() {
        self::guard();
        if (empty($_FILES['bundle']['tmp_name']) || !is_uploaded_file($_FILES['bundle']['tmp_name'])) {
            self::back('Choose a Holdfast zip to upload.');
        }
        $result = Holdfast_Job::import_bundle($_FILES['bundle']['tmp_name']);
        if (is_wp_error($result)) {
            self::back($result->get_error_message());
        }
        self::back('Uploaded ' . $result . '. Restore it from the list when you are ready.');
    }

    public static function share() {
        self::guard();
        if (!is_ssl()) {
            self::back('Site-to-site copy needs HTTPS on this site.');
        }
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        if (!holdfast_safe_id($id) || !Holdfast_Options::find_backup($id)) {
            self::back('Choose a backup to share.');
        }
        $key = bin2hex(random_bytes(16));
        $settings = Holdfast_Options::get();
        $settings['pull_hash'] = hash_hmac('sha256', $key, wp_salt('auth'));
        $settings['pull_expires'] = time() + HOUR_IN_SECONDS;
        $settings['pull_backup'] = $id;
        Holdfast_Options::update($settings);
        set_transient('holdfast_pull_once', $key, 10 * MINUTE_IN_SECONDS);
        self::back('Share key created. It works for one hour and one backup. Copy it now.');
    }

    public static function unshare() {
        self::guard();
        $settings = Holdfast_Options::get();
        $settings['pull_hash'] = '';
        $settings['pull_expires'] = 0;
        $settings['pull_backup'] = '';
        Holdfast_Options::update($settings);
        delete_transient('holdfast_pull_once');
        self::back('The share key is off.');
    }

    public static function pull() {
        self::guard();
        $started = Holdfast_Job::start(array(
            'type' => 'pull',
            'pull_url' => isset($_POST['pull_url']) ? esc_url_raw(wp_unslash($_POST['pull_url'])) : '',
            'pull_key' => isset($_POST['pull_key']) ? sanitize_text_field(wp_unslash($_POST['pull_key'])) : '',
            'old_url' => isset($_POST['pull_old']) ? esc_url_raw(wp_unslash($_POST['pull_old'])) : '',
            'new_url' => home_url(),
            'passphrase' => isset($_POST['pull_pass']) ? (string) wp_unslash($_POST['pull_pass']) : '',
            'reason' => 'pull',
        ));
        if (is_wp_error($started)) {
            self::back($started->get_error_message());
        }
        Holdfast_Job::tick();
        self::back('Copy from the other site started.');
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function settings_form($settings) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_save" />';
        echo '<div class="holdfast-card"><h2>Schedule</h2>';
        echo '<p><label>Run <select name="schedule">';
        $schedules = array(
            'off' => 'Never',
            '12h' => 'Every 12 hours',
            'daily' => 'Daily',
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
        );
        foreach ($schedules as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($settings['schedule'], $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p>';
        echo '<p><label>Hour <input type="number" min="0" max="23" name="schedule_hour" value="' . esc_attr((string) $settings['schedule_hour']) . '" /></label> ';
        echo '<label>Minute <input type="number" min="0" max="59" name="schedule_minute" value="' . esc_attr((string) $settings['schedule_minute']) . '" /></label></p>';
        echo '<p>Daily, weekly, and monthly runs start in that hour. WordPress has to be visited, or the server cron has to hit, during that hour. A 12-hour schedule waits 12 hours after the last success.</p>';
        echo '<p><label><input type="checkbox" name="incremental_default" value="1"' . checked(!empty($settings['incremental_default']), true, false) . ' /> Scheduled runs copy the database in full and only the files that changed. The first run still copies every file.</label></p>';
        echo '<p><label><input type="checkbox" name="preupdate" value="1"' . checked(!empty($settings['preupdate']), true, false) . ' /> Back up before WordPress, plugin, and theme updates. The update waits up to 90 seconds. This copy is always a full backup.</label></p>';
        echo '</div>';

        echo '<div class="holdfast-card"><h2>What to keep</h2>';
        echo '<p><label><input type="radio" name="retention_mode" value="count"' . checked($settings['retention_mode'], 'count', false) . ' /> Keep the newest</label> <input type="number" min="1" max="100" name="retention_count" value="' . esc_attr((string) $settings['retention_count']) . '" /> backups.</p>';
        echo '<p><label><input type="radio" name="retention_mode" value="age"' . checked($settings['retention_mode'], 'age', false) . ' /> Keep daily backups for</label> <input type="number" min="1" max="365" name="retention_daily_days" value="' . esc_attr((string) $settings['retention_daily_days']) . '" /> days, then one backup a week for <input type="number" min="0" max="104" name="retention_weekly_weeks" value="' . esc_attr((string) $settings['retention_weekly_weeks']) . '" /> weeks.</p>';
        echo '<p>An incremental backup keeps the full backup it depends on.</p>';
        echo '<p><label>Email <input type="email" name="email" value="' . esc_attr($settings['email']) . '" class="regular-text" /></label></p>';
        echo '<p><label><input type="checkbox" name="email_success" value="1"' . checked(!empty($settings['email_success']), true, false) . ' /> Email the checksums when a backup finishes. Failures are emailed whenever an address is set.</label></p>';
        echo '<p><label>Skip folders <textarea name="exclude" rows="4" class="large-text">' . esc_textarea($settings['exclude']) . '</textarea></label><br />One folder name per line, such as cache.</p>';
        self::table_picker($settings);
        echo '<p><label>Also include paths under the WordPress folder <textarea name="extra_paths" rows="3" class="large-text">' . esc_textarea($settings['extra_paths']) . '</textarea></label><br />One relative path per line. Leave this empty unless you need a file such as wp-config.php. That file holds database passwords.</p>';
        echo '<p class="holdfast-warn"><label><input type="checkbox" name="anonymize" value="1"' . checked(!empty($settings['anonymize']), true, false) . ' /> Rewrite user names, emails, and passwords in the backup.</label> This changes users and a few name fields in user meta. Comments, orders, and form entries keep their text. It is a blunt export, not a privacy audit.</p>';
        echo '<p class="holdfast-warn"><label><input type="checkbox" name="encrypt" value="1"' . checked(!empty($settings['encrypt']), true, false) . ' /> Encrypt the database archive</label><br />';
        echo '<label>Passphrase <input type="password" name="passphrase" value="" autocomplete="new-password" /></label> ';
        echo '<label><input type="checkbox" name="clear_passphrase" value="1" /> Clear the saved passphrase</label><br />';
        echo 'Scheduled backups need the passphrase saved in the database. Anyone with that database can decrypt the archive. If you lose the passphrase, Holdfast cannot restore the archive.</p>';
        echo '</div>';

        echo '<div class="holdfast-card"><h2>Where to store it</h2>';
        echo '<p>Pick at most two.</p>';
        $places = array(
            'local' => 'This server',
            'sftp' => 'SFTP',
            's3' => 'S3 or an S3-compatible bucket',
            'gdrive' => 'Google Drive',
            'dropbox' => 'Dropbox',
        );
        foreach ($places as $value => $label) {
            echo '<p><label><input type="checkbox" name="destinations[]" value="' . esc_attr($value) . '"' . checked(in_array($value, $settings['destinations'], true), true, false) . ' /> ' . esc_html($label) . '</label></p>';
        }
        if (!function_exists('ssh2_connect')) {
            echo '<p class="holdfast-warn">This server PHP has no ssh2 extension, so SFTP uploads cannot run.</p>';
        }
        echo '<h3>SFTP</h3>';
        echo '<p><label>Host <input name="sftp_host" value="' . esc_attr($settings['sftp_host']) . '" /></label> ';
        echo '<label>Port <input type="number" name="sftp_port" value="' . esc_attr((string) $settings['sftp_port']) . '" /></label></p>';
        echo '<p><label>User <input name="sftp_user" value="' . esc_attr($settings['sftp_user']) . '" /></label> ';
        echo '<label>Password <input type="password" name="sftp_pass" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Remote folder <input name="sftp_path" value="' . esc_attr($settings['sftp_path']) . '" class="regular-text" /></label></p>';
        echo '<h3>S3</h3>';
        echo '<p><label>Bucket <input name="s3_bucket" value="' . esc_attr($settings['s3_bucket']) . '" /></label> ';
        echo '<label>Region <input name="s3_region" value="' . esc_attr($settings['s3_region']) . '" /></label></p>';
        echo '<p><label>Access key <input name="s3_key" value="' . esc_attr($settings['s3_key']) . '" class="regular-text" /></label></p>';
        echo '<p><label>Secret <input type="password" name="s3_secret" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Prefix <input name="s3_prefix" value="' . esc_attr($settings['s3_prefix']) . '" /></label></p>';
        echo '<p><label>Endpoint <input name="s3_endpoint" value="' . esc_attr($settings['s3_endpoint']) . '" class="regular-text" /></label><br />Leave the endpoint empty for Amazon. For another S3-compatible host, paste its endpoint.</p>';
        echo '<p><label><input type="checkbox" name="s3_sse" value="1"' . checked(!empty($settings['s3_sse']), true, false) . ' /> Ask the bucket for server-side AES256 encryption</label></p>';
        echo '<p><label><input type="checkbox" name="s3_ia" value="1"' . checked(!empty($settings['s3_ia']), true, false) . ' /> Use the Infrequent Access storage class</label></p>';
        self::google_fields($settings);
        self::dropbox_fields($settings);
        echo '<h3>Screen password</h3>';
        echo '<p>WordPress administrators still need this password to open these screens.</p>';
        echo '<p><label>New screen password <input type="password" name="gate_pass" value="" autocomplete="new-password" /></label> ';
        echo '<label><input type="checkbox" name="clear_gate" value="1" /> Remove the screen password</label></p>';
        submit_button('Save settings');
        echo '</div></form>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function table_picker($settings) {
        global $wpdb;
        $tables = $wpdb->get_col('SHOW TABLES');
        echo '<p><label>Database tables</label><br /><select name="tables[]" multiple size="8" style="min-width:280px">';
        if (is_array($tables)) {
            foreach ($tables as $table) {
                if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || strpos($table, $wpdb->prefix) !== 0) {
                    continue;
                }
                $picked = in_array($table, $settings['tables'], true);
                echo '<option value="' . esc_attr($table) . '"' . selected($picked, true, false) . '>' . esc_html($table) . '</option>';
            }
        }
        echo '</select><br />Leave this unselected to include every table with the ' . esc_html($wpdb->prefix) . ' prefix.</p>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function google_fields($settings) {
        $redirect = self::redirect_uri('gdrive');
        $url = 'https://accounts.google.com/o/oauth2/v2/auth?response_type=code&access_type=offline&prompt=consent';
        $url .= '&scope=' . rawurlencode('https://www.googleapis.com/auth/drive.file');
        $url .= '&client_id=' . rawurlencode($settings['gd_client_id']);
        $url .= '&redirect_uri=' . rawurlencode($redirect);
        $url .= '&state=' . rawurlencode(wp_create_nonce('holdfast_oauth_gdrive'));
        echo '<h3>Google Drive</h3>';
        echo '<p>Create an OAuth client in Google Cloud. Set the redirect URL to <code>' . esc_html($redirect) . '</code>. Holdfast stores the refresh token in this site’s database.</p>';
        echo '<p><label>Client ID <input name="gd_client_id" value="' . esc_attr($settings['gd_client_id']) . '" class="regular-text" /></label></p>';
        echo '<p><label>Client secret <input type="password" name="gd_client_secret" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Folder ID <input name="gd_folder" value="' . esc_attr($settings['gd_folder']) . '" class="regular-text" /></label></p>';
        echo '<p>' . (!empty($settings['gd_refresh']) ? 'A refresh token is saved. ' : 'No refresh token yet. ');
        if ($settings['gd_client_id'] !== '') {
            echo '<a class="button" href="' . esc_url($url) . '">Connect Google Drive</a>';
        }
        echo '</p>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function dropbox_fields($settings) {
        $redirect = self::redirect_uri('dropbox');
        $url = 'https://www.dropbox.com/oauth2/authorize?response_type=code&token_access_type=offline';
        $url .= '&scope=' . rawurlencode('files.content.read files.content.write');
        $url .= '&client_id=' . rawurlencode($settings['dbx_key']);
        $url .= '&redirect_uri=' . rawurlencode($redirect);
        $url .= '&state=' . rawurlencode(wp_create_nonce('holdfast_oauth_dropbox'));
        echo '<h3>Dropbox</h3>';
        echo '<p>Create a Dropbox app and set the redirect URL to <code>' . esc_html($redirect) . '</code>. Enable files.content.read and files.content.write.</p>';
        echo '<p><label>App key <input name="dbx_key" value="' . esc_attr($settings['dbx_key']) . '" /></label></p>';
        echo '<p><label>App secret <input type="password" name="dbx_secret" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Folder <input name="dbx_folder" value="' . esc_attr($settings['dbx_folder']) . '" /></label></p>';
        echo '<p>' . (!empty($settings['dbx_refresh']) ? 'A refresh token is saved. ' : 'No refresh token yet. ');
        if ($settings['dbx_key'] !== '') {
            echo '<a class="button" href="' . esc_url($url) . '">Connect Dropbox</a>';
        }
        echo '</p>';
    }

    private static function backup_forms() {
        echo '<div class="holdfast-card"><h2>Back up now</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_backup" />';
        submit_button('Back up everything', 'primary', 'submit', false);
        echo ' <button class="button" name="incremental" value="1">Back up changes only</button>';
        echo '</form>';
        echo '<p>Changes-only still copies the database in full. Restore that backup only while its full backup is still on this server.</p>';
        echo '</div>';
    }

    private static function restore_form() {
        echo '<div class="holdfast-card"><h2>Restore</h2>';
        echo '<p>Restore overwrites files that are in the backup. It leaves files the backup does not contain, except paths an incremental backup recorded as deleted.</p>';
        $rows = Holdfast_Options::catalog();
        if (!$rows) {
            echo '<p>No backups yet.</p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('holdfast_action');
            echo '<input type="hidden" name="action" value="holdfast_restore" />';
            echo '<p><label>Backup <select name="backup_id">';
            foreach ($rows as $row) {
                if (empty($row['id'])) {
                    continue;
                }
                $label = $row['id'] . ' ' . gmdate('Y-m-d H:i', (int) $row['time']);
                if (!empty($row['site_url'])) {
                    $label .= ' ' . $row['site_url'];
                }
                echo '<option value="' . esc_attr($row['id']) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label></p><p>';
            foreach (array('database', 'plugins', 'themes', 'uploads', 'extra') as $component) {
                echo '<label><input type="checkbox" name="components[]" value="' . esc_attr($component) . '" checked="checked" /> ' . esc_html($component) . '</label> ';
            }
            echo '</p>';
            echo '<p><label>Old URL <input name="old_url" class="regular-text" placeholder="https://old.example" /></label></p>';
            echo '<p><label>New URL <input name="new_url" class="regular-text" value="' . esc_attr(home_url()) . '" /></label></p>';
            echo '<p><label>Database passphrase <input type="password" name="restore_pass" value="" autocomplete="new-password" /></label></p>';
            submit_button('Restore this backup', 'primary');
            echo '</form>';
            echo '<table class="widefat"><thead><tr><th>Backup</th><th>Where</th><th></th></tr></thead><tbody>';
            foreach ($rows as $row) {
                if (empty($row['id'])) {
                    continue;
                }
                echo '<tr><td>' . esc_html($row['id']) . '<br />' . esc_html(gmdate('Y-m-d H:i', (int) $row['time'])) . '</td>';
                $where = isset($row['destinations']) && is_array($row['destinations']) ? implode(', ', $row['destinations']) : '';
                echo '<td>' . esc_html($where) . '</td><td>';
                $download = wp_nonce_url(admin_url('admin-post.php?action=holdfast_download&backup_id=' . rawurlencode($row['id'])), 'holdfast_action');
                echo '<a href="' . esc_url($download) . '">Download</a> ';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
                wp_nonce_field('holdfast_action');
                echo '<input type="hidden" name="action" value="holdfast_delete" />';
                echo '<input type="hidden" name="backup_id" value="' . esc_attr($row['id']) . '" />';
                submit_button('Delete', 'delete', 'submit', false);
                echo '</form></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<h3>Upload a bundle</h3>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_upload" />';
        echo '<input type="file" name="bundle" accept=".zip,application/zip" /> ';
        submit_button('Upload', 'secondary', 'submit', false);
        echo '</form></div>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function transfer_form($settings) {
        $once = get_transient('holdfast_pull_once');
        echo '<div class="holdfast-card"><h2>Copy between two sites</h2>';
        echo '<p>Creates a key that works for one hour and one backup. The other site pulls the files over HTTPS. Turn this off when the copy finishes.</p>';
        if (is_string($once) && $once !== '') {
            delete_transient('holdfast_pull_once');
            echo '<p class="holdfast-warn">Share key: <code>' . esc_html($once) . '</code></p>';
        }
        if ((int) $settings['pull_expires'] > time()) {
            echo '<p>Sharing ' . esc_html((string) $settings['pull_backup']) . ' until ' . esc_html(gmdate('Y-m-d H:i', (int) $settings['pull_expires'])) . ' UTC.</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_share" />';
        echo '<p><label>Backup <select name="backup_id">';
        foreach (Holdfast_Options::catalog() as $row) {
            if (empty($row['id'])) {
                continue;
            }
            echo '<option value="' . esc_attr($row['id']) . '">' . esc_html($row['id']) . '</option>';
        }
        echo '</select></label> ';
        submit_button('Allow pull for one hour', 'secondary', 'submit', false);
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_unshare" />';
        submit_button('Turn the key off', 'secondary', 'submit', false);
        echo '</form>';
        echo '<h3>Pull from another site</h3>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_pull" />';
        echo '<p><label>Site URL <input name="pull_url" class="regular-text" placeholder="https://other.example" /></label></p>';
        echo '<p><label>Key <input name="pull_key" class="regular-text" /></label></p>';
        echo '<p><label>Old URL <input name="pull_old" class="regular-text" /></label></p>';
        echo '<p><label>Passphrase <input type="password" name="pull_pass" value="" autocomplete="new-password" /></label></p>';
        submit_button('Copy that site here');
        echo '</form></div>';
    }

    private static function unlock_form() {
        echo '<div class="holdfast-card"><h2>Screen password</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('holdfast_action');
        echo '<input type="hidden" name="action" value="holdfast_unlock" />';
        echo '<p><label>Password <input type="password" name="gate_try" /></label></p>';
        submit_button('Unlock');
        echo '</form></div>';
    }

    private static function flashes() {
        $messages = get_transient('holdfast_flash');
        if (!is_array($messages)) {
            return;
        }
        delete_transient('holdfast_flash');
        foreach ($messages as $message) {
            if ($message === '') {
                continue;
            }
            echo '<div class="notice notice-info"><p>' . esc_html($message) . '</p></div>';
        }
    }

    /**
     * @return bool
     */
    private static function unlocked() {
        $settings = Holdfast_Options::get();
        if ($settings['gate_hash'] === '') {
            return true;
        }
        if (empty($_COOKIE['holdfast_gate'])) {
            return false;
        }
        $parts = explode('|', (string) wp_unslash($_COOKIE['holdfast_gate']), 2);
        if (count($parts) !== 2) {
            return false;
        }
        $exp = (int) $parts[0];
        if ($exp < time()) {
            return false;
        }
        $expect = hash_hmac('sha256', (string) $exp, wp_salt('auth') . $settings['gate_hash']);
        return hash_equals($expect, $parts[1]);
    }

    private static function guard() {
        if (!current_user_can('manage_options') || !self::unlocked()) {
            wp_die(esc_html__('You cannot manage backups on this site.', 'holdfast'));
        }
        check_admin_referer('holdfast_action');
    }

    /**
     * @param string $message
     */
    private static function back($message = '') {
        if ($message !== '') {
            set_transient('holdfast_flash', array($message), 120);
        }
        wp_safe_redirect(admin_url('admin.php?page=holdfast'));
        exit;
    }

    /**
     * @param string $provider
     * @return string
     */
    private static function redirect_uri($provider) {
        return admin_url('admin.php?page=holdfast&holdfast_oauth=' . $provider);
    }
}
