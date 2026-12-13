<?php
/**
 * Purpose: Settings, backup, restore, and transfer screens for Vault Warp.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-12
 * Version: 1.4.17
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Admin {

    public static function hooks() {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'oauth'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_footer', array(__CLASS__, 'status_modal'));
        add_action('admin_init', array(__CLASS__, 'fresh_page'));
        add_action('login_init', array(__CLASS__, 'fresh_page'));
        add_filter('login_message', array(__CLASS__, 'login_notice'));
        add_action('wp_login', array(__CLASS__, 'clear_status_after_login'), 10, 0);
        add_action('wp_ajax_vault_warp_nudge', array(__CLASS__, 'nudge'));
        add_action('wp_ajax_nopriv_vault_warp_nudge_open', array(__CLASS__, 'nudge_open'));
        add_action('wp_ajax_vault_warp_test', array(__CLASS__, 'test_remote'));
        add_action('wp_ajax_vault_warp_backup_log', array(__CLASS__, 'backup_log'));
        add_action('wp_ajax_vault_warp_plugins', array(__CLASS__, 'backup_plugins'));
        add_action('admin_notices', array(__CLASS__, 'two_factor_notice'));
        add_action('admin_notices', array(__CLASS__, 'remnant_notice'));
        add_action('admin_notices', array(__CLASS__, 'count_notice'));
        add_action('admin_post_vault_warp_dismiss_2fa', array(__CLASS__, 'dismiss_2fa'));
        $actions = array('save', 'backup', 'restore', 'delete', 'download', 'upload', 'share', 'unshare', 'pull', 'dismiss', 'dismiss_status', 'log', 'audit', 'send', 'note', 'remnant_remove', 'remnant_keep', 'setup', 'migrate_updraft', 'count', 'central');
        foreach ($actions as $action) {
            add_action('admin_post_vault_warp_' . $action, array(__CLASS__, $action));
        }
    }

    public static function count_notice() {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== 'vault-warp' || !Vault_Warp_Count::prompt_due()) {
            return;
        }
        echo '<div class="notice notice-info vault-warp-count-nag"><div class="vault-warp-count-row">';
        echo Vault_Warp_Count::mark();
        echo '<div><p><strong>Recommended.</strong> Count this install when it updates. Vault Warp will send the version that was running, the version that was installed, and the time. It will not send this site’s address, the server address, or anything that identifies this server. The count is how many installs update, not a list of sites.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_count" />';
        echo '<p class="vault-warp-count-actions">';
        echo '<button type="submit" class="button button-primary" name="count_choice" value="on">Allow install to be counted but not tracked</button> ';
        echo '<button type="submit" class="button" name="count_choice" value="later">Remind me in a month</button> ';
        echo '<button type="submit" class="button button-link" name="count_choice" value="never">Don’t ask again</button>';
        echo '</p></form></div></div></div>';
    }

    public static function count() {
        self::guard();
        $choice = isset($_POST['count_choice']) ? sanitize_key(wp_unslash($_POST['count_choice'])) : '';
        if ($choice === '' && isset($_POST['count_form'])) {
            $choice = isset($_POST['count_allow']) ? 'on' : 'off';
        }
        Vault_Warp_Count::choose($choice);
        if ($choice === 'on') {
            self::back('This install will be counted when it updates. The report is the two version numbers and the time.');
        }
        if ($choice === 'off') {
            self::back('This install will not be counted.');
        }
        if ($choice === 'later') {
            self::back('The count prompt will come back in a month.');
        }
        if ($choice === 'never') {
            self::back('The count prompt will not be shown again.');
        }
        self::back('');
    }

    public static function central() {
        self::guard();
        setcookie('vault_warp_tab', 'central', array(
            'expires' => time() + 2592000,
            'path' => (defined('COOKIEPATH') && COOKIEPATH) ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ));
        $result = Vault_Warp_Central::save();
        if (is_array($result) && !empty($result['redirect'])) {
            wp_redirect($result['redirect']);
            exit;
        }
        self::back(is_string($result) ? $result : '');
    }

    public static function two_factor_notice() {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return;
        }
        $user_id = get_current_user_id();
        if (get_user_meta($user_id, 'vault_warp_2fa_reset', true) !== '1') {
            return;
        }
        if (self::user_has_2fa($user_id)) {
            delete_user_meta($user_id, 'vault_warp_2fa_reset');
            return;
        }
        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=vault_warp_dismiss_2fa'), 'vault_warp_dismiss_2fa');
        echo '<div class="notice notice-warning"><p>Two-factor sign-in was turned off for administrator accounts because this site was restored. The code from the other site will not work. ';
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (is_plugin_active('wordfence/wordfence.php')) {
            echo '<a href="' . esc_url(admin_url('admin.php?page=WFLS')) . '">Set it up again in Login Security</a>. ';
        } else {
            echo 'Set it up again before you rely on this site. ';
        }
        echo '<a href="' . esc_url($dismiss) . '">Hide this</a>.</p></div>';
    }

    /**
     * Must-use plugins restored onto a server that does not have their secret.
     */
    public static function remnant_notice() {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return;
        }
        $rows = self::env_remnants();
        if (!$rows) {
            return;
        }
        echo '<div class="notice notice-warning"><p>This server is missing a setting these must-use plugins expect. They came back with the restore and will keep warning until the setting exists or the file is removed.</p><ul>';
        foreach ($rows as $row) {
            echo '<li>' . esc_html($row['file']) . ' needs ' . esc_html(implode(', ', $row['vars'])) . '</li>';
        }
        echo '</ul><p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_remnant_remove" />';
        submit_button('Remove these files', 'secondary', 'submit', false);
        echo '</form> ';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_remnant_keep" />';
        submit_button('Leave them', 'secondary', 'submit', false);
        echo '</form></p></div>';
    }

    public static function remnant_remove() {
        self::guard();
        $removed = array();
        foreach (self::env_remnants() as $row) {
            $path = self::mu_plugin_path($row['file']);
            if ($path === '' || !is_file($path)) {
                continue;
            }
            if (unlink($path)) {
                $removed[] = $row['file'];
            }
        }
        Vault_Warp_Log::write($removed
            ? 'Removed must-use plugins that have no setting on this server: ' . implode(', ', $removed)
            : 'No must-use plugin was removed.');
        self::back($removed ? 'Removed ' . implode(', ', $removed) . '.' : 'Nothing was removed.');
    }

    public static function remnant_keep() {
        self::guard();
        $keep = get_option('vault_warp_env_keep', array());
        if (!is_array($keep)) {
            $keep = array();
        }
        foreach (self::env_remnants() as $row) {
            foreach ($row['vars'] as $var) {
                $keep[] = $row['file'] . '|' . $var;
            }
        }
        update_option('vault_warp_env_keep', array_values(array_unique($keep)), false);
        Vault_Warp_Log::write('Left must-use plugins that have no setting on this server.');
        self::back('Left those files in place.');
    }

    /**
     * @return array<int, array{file:string,vars:array<int,string>}>
     */
    private static function env_remnants() {
        $dir = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        if (!is_dir($dir)) {
            return array();
        }
        $keep = get_option('vault_warp_env_keep', array());
        if (!is_array($keep)) {
            $keep = array();
        }
        $found = array();
        $paths = glob($dir . '/*.php');
        if (!is_array($paths)) {
            return array();
        }
        foreach ($paths as $path) {
            $base = basename($path);
            if ($base === 'vault-warp-restore-guard.php') {
                continue;
            }
            $text = file_get_contents($path);
            if (!is_string($text)) {
                continue;
            }
            $matched = array();
            $pattern = '/(?:getenv\s*\(\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\)|\$_SERVER\s*\[\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]|\$_ENV\s*\[\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\])/';
            if (preg_match_all($pattern, $text, $hits, PREG_SET_ORDER)) {
                foreach ($hits as $hit) {
                    $name = $hit[1] !== '' ? $hit[1] : ($hit[2] !== '' ? $hit[2] : $hit[3]);
                    if (!preg_match('/SECRET|PASSWORD|PASSWD|TOKEN|_KEY$/', $name)) {
                        continue;
                    }
                    if (in_array($base . '|' . $name, $keep, true)) {
                        continue;
                    }
                    if (self::env_is_set($name)) {
                        continue;
                    }
                    $matched[$name] = $name;
                }
            }
            if ($matched) {
                $found[] = array('file' => $base, 'vars' => array_values($matched));
            }
        }
        return $found;
    }

    /**
     * @param string $name
     * @return bool
     */
    private static function env_is_set($name) {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            return true;
        }
        if (!empty($_SERVER[$name]) && is_string($_SERVER[$name])) {
            return true;
        }
        if (!empty($_ENV[$name]) && is_string($_ENV[$name])) {
            return true;
        }
        return false;
    }

    /**
     * @param string $base
     * @return string
     */
    private static function mu_plugin_path($base) {
        $base = basename($base);
        if (!preg_match('/^[A-Za-z0-9._-]+\.php$/', $base) || $base === 'vault-warp-restore-guard.php') {
            return '';
        }
        $dir = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        $path = $dir . '/' . $base;
        $real_dir = realpath($dir);
        $real = realpath($path);
        if ($real_dir === false || $real === false) {
            return '';
        }
        if (strpos($real, $real_dir . DIRECTORY_SEPARATOR) !== 0) {
            return '';
        }
        return $real;
    }

    public static function dismiss_2fa() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage backups on this site.', 'vault-warp'));
        }
        check_admin_referer('vault_warp_dismiss_2fa');
        delete_user_meta(get_current_user_id(), 'vault_warp_2fa_reset');
        wp_safe_redirect(admin_url());
        exit;
    }

    /**
     * @param int $user_id
     * @return bool
     */
    private static function user_has_2fa($user_id) {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $wpdb->prefix)) {
            return false;
        }
        $user_id = (int) $user_id;
        foreach (array('wfls_2fa_secrets', 'wfls_passkeys') as $table) {
            $name = $wpdb->prefix . $table;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name));
            if ($found !== $name) {
                continue;
            }
            $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . $name . '` WHERE user_id = %d', $user_id));
            if ($count > 0) {
                return true;
            }
        }
        return false;
    }

    public static function menu() {
        add_management_page('Vault Warp Backup', 'Vault Warp Backup', 'manage_options', 'vault-warp', array(__CLASS__, 'render'));
    }

    /**
     * @param string $hook
     */
    public static function assets($hook) {
        $status = self::status_notice();
        if ($hook !== 'tools_page_vault-warp' && !$status) {
            return;
        }
        wp_enqueue_style('vault-warp-admin', plugins_url('assets/admin.css', VAULT_WARP_FILE), array(), VAULT_WARP_VERSION);
        if ($hook !== 'tools_page_vault-warp') {
            return;
        }
        wp_enqueue_script('vault-warp-admin', plugins_url('assets/admin.js', VAULT_WARP_FILE), array(), VAULT_WARP_VERSION, true);
        $job = Vault_Warp_Job::view();
        $running_copy = is_array($job)
            && in_array(isset($job['type']) ? (string) $job['type'] : '', array('pull', 'restore'), true)
            && !in_array(isset($job['phase']) ? (string) $job['phase'] : '', array('', 'error', 'done'), true);
        if ($running_copy) {
            wp_dequeue_script('wp-auth-check');
        }
        $return = admin_url('admin.php?page=vault-warp&vault_warp_done=1');
        wp_localize_script('vault-warp-admin', 'vaultWarpAdmin', array(
            'nonce' => wp_create_nonce('vault_warp_nudge'),
            'statusNonce' => wp_create_nonce('vault_warp_dismiss_status'),
            'statusAction' => admin_url('admin-post.php'),
            'testNonce' => wp_create_nonce('vault_warp_test'),
            'phase' => is_array($job) && isset($job['phase']) ? (string) $job['phase'] : '',
            'jobType' => is_array($job) && isset($job['type']) ? (string) $job['type'] : '',
            'jobId' => is_array($job) && isset($job['id']) ? (string) $job['id'] : '',
            'cookiePath' => (defined('COOKIEPATH') && COOKIEPATH) ? COOKIEPATH : '/',
            'secureCookie' => is_ssl() ? 1 : 0,
            'adminPost' => admin_url('admin-post.php'),
            'logNonce' => wp_create_nonce('vault_warp_backup_log'),
            'pluginNonce' => wp_create_nonce('vault_warp_plugins'),
            'doneUrl' => $return,
            'loginUrl' => wp_logout_url(wp_login_url($return)),
            'chainToken' => is_array($job) && !empty($job['chain_token']) ? (string) $job['chain_token'] : '',
        ));
    }

    public static function oauth() {
        if (!current_user_can('manage_options') || empty($_GET['code']) || empty($_GET['vault_warp_oauth'])) {
            return;
        }
        $provider = sanitize_text_field(wp_unslash($_GET['vault_warp_oauth']));
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        if (!wp_verify_nonce($state, 'vault_warp_oauth_' . $provider)) {
            return;
        }
        $code = sanitize_text_field(wp_unslash($_GET['code']));
        $settings = Vault_Warp_Options::get();
        if ($provider === 'gdrive') {
            $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
                'redirection' => 0,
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
                Vault_Warp_Options::update($settings);
            }
            self::back('Google Drive is connected.');
        }
        if ($provider === 'dropbox') {
            $response = wp_remote_post('https://api.dropboxapi.com/oauth2/token', array(
                'redirection' => 0,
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
                Vault_Warp_Options::update($settings);
            }
            self::back('Dropbox is connected.');
        }
    }

    /**
     * Review the settings a site copy brought over from the other site.
     *
     * @param array<string, mixed> $settings
     */
    private static function setup_wizard($settings) {
        $setup = get_option('vault_warp_setup');
        if (!$setup) {
            return;
        }
        $from_updraft = is_array($setup) && isset($setup['source']) && $setup['source'] === 'updraft';
        $schedules = Vault_Warp_Options::schedules();
        $schedule_key = isset($settings['schedule']) ? (string) $settings['schedule'] : 'off';
        $schedule_label = isset($schedules[$schedule_key]) ? $schedules[$schedule_key] : 'Never';
        $place = self::remote_place($settings);
        $has_remote = Vault_Warp_Options::remote_list($settings) !== array();
        $email = isset($settings['email']) ? (string) $settings['email'] : '';
        $has_pass = !empty($settings['passphrase']);
        echo '<div class="vault-warp-card vault-warp-setup" id="vault-warp-setup">';
        if ($from_updraft) {
            echo '<h2>Review imported settings</h2>';
            echo '<p>These settings were read from UpdraftPlus. Walk through them before Vault Warp uses them for its own backups.</p>';
            if (!empty($setup['notes']) && is_array($setup['notes'])) {
                echo '<ul>';
                foreach ($setup['notes'] as $note) {
                    echo '<li>' . esc_html((string) $note) . '</li>';
                }
                echo '</ul>';
            }
        } else {
            echo '<h2>Review this copy</h2>';
            echo '<p>These settings came from the other site. Walk through them before this copy starts making its own backups.</p>';
        }
        echo '<p class="vault-warp-meta" id="vault-warp-setup-count">Step 1 of 4</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_setup" />';

        echo '<div data-setup-step="1">';
        echo '<h3>Database passphrase</h3>';
        if ($has_pass) {
            echo $from_updraft
                ? '<p>A passphrase is saved. It is the one from UpdraftPlus. New Vault Warp backups can use it. UpdraftPlus archive files stay in their own format.</p>'
                : '<p>A passphrase is saved. It is the one from the other site. Backups already made with it still need that passphrase. New backups use whatever you choose here.</p>';
        } else {
            echo '<p>No passphrase is saved. Turn encryption on only if new database backups should be encrypted.</p>';
        }
        echo '<label><input type="radio" name="setup_pass" value="keep" checked /> Keep the saved passphrase</label>';
        echo '<label><input type="radio" name="setup_pass" value="new" /> Save a new passphrase for this copy</label>';
        echo '<p><input type="password" name="setup_passphrase" value="" autocomplete="new-password" class="regular-text" /></p>';
        echo '<label><input type="radio" name="setup_pass" value="off" /> Do not encrypt new database backups</label>';
        echo '</div>';

        echo '<div data-setup-step="2" hidden>';
        echo '<h3>Where backups are stored</h3>';
        if ($has_remote) {
            $suggested = self::suggested_folder($settings);
            $saved_login = (string) $settings['sftp_pass'] !== '' || (string) $settings['ftp_pass'] !== '' || (string) $settings['s3_secret'] !== '';
            echo '<p>' . ($from_updraft ? 'Backups are sent here: ' : 'The other site sends backups here: ') . '<strong>' . esc_html($place) . '</strong></p>';
            if ($saved_login) {
                echo '<p>The login was copied, including the password. It is not shown here.</p>';
            } else {
                echo '<p>The host was copied, but no password was saved. Add it on the Remote storage tab before the next backup is sent.</p>';
            }
            echo '<label><input type="radio" name="setup_remote" value="path"' . ($from_updraft ? '' : ' checked') . ' /> Keep that login, and store this copy in its own folder</label>';
            echo '<p><label>Folder <input type="text" name="setup_path" value="' . esc_attr($suggested) . '" class="regular-text" /></label></p>';
            echo '<label><input type="radio" name="setup_remote" value="keep"' . ($from_updraft ? ' checked' : '') . ' /> ' . ($from_updraft ? 'Keep the imported folder' : 'Keep sending them to the other site’s folder') . '</label>';
            echo '<label><input type="radio" name="setup_remote" value="local" /> Keep new backups on this server only</label>';
            echo '<p class="vault-warp-meta">Saving checks that the login works. The password stays on the Remote storage tab.</p>';
        } else {
            echo '<p>Backups stay on this server. No remote folder came over with the copy.</p>';
            echo '<input type="hidden" name="setup_remote" value="local" />';
        }
        echo '</div>';

        echo '<div data-setup-step="3" hidden>';
        echo '<h3>Backup schedule</h3>';
        echo '<p>The copied schedule is <strong>' . esc_html($schedule_label) . '</strong>.';
        if (!empty($settings['preupdate'])) {
            echo ' A backup also runs before WordPress updates.';
        }
        echo '</p>';
        echo '<label><input type="radio" name="setup_schedule" value="off" /> Turn automatic backups off on this copy</label>';
        echo '<label><input type="radio" name="setup_schedule" value="keep" checked /> Keep the copied schedule</label>';
        echo '</div>';

        echo '<div data-setup-step="4" hidden>';
        echo '<h3>Mail</h3>';
        if ($email !== '') {
            echo '<p>Reports go to <strong>' . esc_html($email) . '</strong>.</p>';
        } else {
            echo '<p>No report address is saved.</p>';
        }
        echo '<label><input type="radio" name="setup_mail" value="off" /> Do not mail reports from this copy</label>';
        echo '<label><input type="radio" name="setup_mail" value="keep" checked /> Keep that address</label>';
        echo '</div>';

        echo '<p class="vault-warp-setup-nav">';
        echo '<button type="button" class="button" id="vault-warp-setup-back" hidden>Back</button> ';
        echo '<button type="button" class="button button-primary" id="vault-warp-setup-next">Next</button> ';
        echo '<button type="submit" class="button button-primary" id="vault-warp-setup-save" hidden>Save these choices</button> ';
        echo '<button type="submit" class="button-link" name="setup_skip" value="1">Skip for now</button>';
        echo '</p></form></div>';
    }

    /**
     * @param array<string, mixed> $settings
     * @return string
     */
    private static function remote_place($settings) {
        $places = array();
        foreach (Vault_Warp_Options::remote_list($settings) as $dest) {
            if ($dest === 'sftp') {
                $places[] = 'SFTP ' . $settings['sftp_host'] . ' ' . $settings['sftp_path'];
            } elseif ($dest === 'ftp') {
                $places[] = 'FTP ' . $settings['ftp_host'] . ' ' . $settings['ftp_path'];
            } elseif ($dest === 's3') {
                $places[] = 'S3 ' . $settings['s3_bucket'] . '/' . $settings['s3_prefix'];
            } elseif ($dest === 'gdrive') {
                $places[] = 'Google Drive ' . $settings['gd_folder'];
            } elseif ($dest === 'dropbox') {
                $places[] = 'Dropbox ' . $settings['dbx_folder'];
            }
        }
        return $places ? implode('; ', $places) : 'This server only';
    }

    /**
     * Folder for this copy. The last part of the other site's path becomes this site's address.
     *
     * @param array<string, mixed> $settings
     * @return string
     */
    private static function suggested_folder($settings) {
        $path = '';
        foreach (Vault_Warp_Options::remote_list($settings) as $dest) {
            if ($dest === 'sftp' || $dest === 'ftp') {
                $path = (string) $settings[$dest . '_path'];
            } elseif ($dest === 's3') {
                $path = (string) $settings['s3_prefix'];
            } elseif ($dest === 'gdrive') {
                $path = (string) $settings['gd_folder'];
            } elseif ($dest === 'dropbox') {
                $path = (string) $settings['dbx_folder'];
            }
            if ($path !== '') {
                break;
            }
        }
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if ($host === '') {
            return $path;
        }
        $trim = trim(str_replace('\\', '/', $path), '/');
        if ($trim === '') {
            return '/' . $host;
        }
        $parts = explode('/', $trim);
        $parts[count($parts) - 1] = $host;
        return '/' . implode('/', $parts);
    }

    public static function migrate_updraft() {
        self::guard();
        $imported = Vault_Warp_Migrate::import();
        if (is_wp_error($imported)) {
            self::back($imported->get_error_message());
        }
        self::back('Imported the UpdraftPlus settings. Review the schedule, storage, and mail before Vault Warp uses them.');
    }

    public static function setup() {
        self::guard();
        if (!empty($_POST['setup_skip'])) {
            delete_option('vault_warp_setup');
            self::back('The review was skipped. The copied backup settings are unchanged.');
        }
        $settings = Vault_Warp_Options::get();
        $pass = isset($_POST['setup_pass']) ? sanitize_key(wp_unslash($_POST['setup_pass'])) : 'keep';
        if ($pass === 'new') {
            self::require_passphrase_download();
            $phrase = isset($_POST['setup_passphrase']) ? (string) wp_unslash($_POST['setup_passphrase']) : '';
            if ($phrase === '') {
                self::back('Type a passphrase, or keep the saved one.');
            }
            $settings['passphrase'] = $phrase;
            $settings['encrypt'] = 1;
        } elseif ($pass === 'off') {
            $settings['encrypt'] = 0;
        }
        $remote = isset($_POST['setup_remote']) ? sanitize_key(wp_unslash($_POST['setup_remote'])) : 'path';
        if ($remote === 'local') {
            $settings['destinations'] = array('local');
            $settings['remote'] = 'none';
            $settings['keep_local'] = 1;
        } elseif ($remote === 'path') {
            $path = isset($_POST['setup_path']) ? sanitize_text_field(wp_unslash($_POST['setup_path'])) : '';
            if ($path === '') {
                self::back('Type the folder, or keep backups on this server only.');
            }
            if (in_array('sftp', Vault_Warp_Options::remote_list($settings), true) || in_array('ftp', Vault_Warp_Options::remote_list($settings), true)) {
                $settings['sftp_path'] = $path;
                $settings['ftp_path'] = $path;
            }
            if (in_array('s3', Vault_Warp_Options::remote_list($settings), true)) {
                $settings['s3_prefix'] = trim($path, '/');
            }
            if (in_array('gdrive', Vault_Warp_Options::remote_list($settings), true)) {
                $settings['gd_folder'] = $path;
            }
            if (in_array('dropbox', Vault_Warp_Options::remote_list($settings), true)) {
                $settings['dbx_folder'] = $path;
            }
        }
        $schedule = isset($_POST['setup_schedule']) ? sanitize_key(wp_unslash($_POST['setup_schedule'])) : 'keep';
        if ($schedule !== 'keep') {
            $settings['schedule'] = 'off';
            $settings['preupdate'] = 0;
        }
        $mail = isset($_POST['setup_mail']) ? sanitize_key(wp_unslash($_POST['setup_mail'])) : 'keep';
        if ($mail !== 'keep') {
            $settings['email'] = '';
            $settings['email_success'] = 0;
        }
        $checked = array();
        if ($remote !== 'local') {
            foreach (Vault_Warp_Options::remote_list($settings) as $dest) {
                $result = Vault_Warp_Storage::test($dest, $settings, 'connect');
                if (!empty($result['error'])) {
                    Vault_Warp_Options::update($settings);
                    self::back((string) $result['error']);
                }
                if (!empty($result['ok'])) {
                    $checked[] = (string) $result['ok'];
                }
            }
        }
        Vault_Warp_Options::update($settings);
        delete_option('vault_warp_setup');
        Vault_Warp_Log::write('Reviewed the settings brought over by the site copy.');
        $note = $checked ? ' ' . implode(' ', $checked) : '';
        self::back('Saved. This copy will use these backup settings.' . $note);
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = Vault_Warp_Options::get();
        echo '<div class="wrap vault-warp-wrap" data-home-url="' . esc_attr(home_url()) . '">';
        echo '<h1 class="vault-warp-title"><img class="vault-warp-logo" src="' . esc_url(plugins_url('assets/vault_warp_logo.jpeg', VAULT_WARP_FILE)) . '" alt="Vault Warp" /></h1>';
        echo '<p>Back up this site’s files and database. Restore that backup here, or on another WordPress site that has Vault Warp installed.</p>';
        self::flashes();
        if (Vault_Warp_Paths::exposed()) {
            $folder = '/' . ltrim(substr(Vault_Warp_Paths::storage_dir(), strlen(rtrim(ABSPATH, '/'))), '/') . '/';
            echo '<div class="notice notice-error"><p>Anyone on the internet can open files in the backup folder, including the log. The web server ignores the .htaccess file in ' . esc_html($folder) . '. On nginx, add this to the site and reload:</p>';
            echo '<p><code>location ^~ ' . esc_html($folder) . ' { deny all; }</code></p></div>';
        }
        self::setup_wizard($settings);
        self::job_card();
        self::tab_nav();
        echo '<div class="' . esc_attr(self::panel_class('backup')) . '" data-vault-warp-panel="backup">';
        self::backup_forms();
        echo '</div>';
        echo '<div class="' . esc_attr(self::panel_class('central')) . '" data-vault-warp-panel="central">';
        Vault_Warp_Central::form();
        echo '</div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-settings-form">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_save" />';
        self::schedule_panel($settings);
        self::files_panel($settings);
        self::storage_panel($settings);
        echo '</form>';
        echo '<div class="' . esc_attr(self::panel_class('advanced')) . '" data-vault-warp-panel="advanced">';
        self::advanced_panel();
        echo '</div>';
        echo '<div class="' . esc_attr(self::panel_class('copy')) . '" data-vault-warp-panel="copy">';
        self::transfer_form($settings);
        echo '</div>';
        echo '</div>';
    }

    /**
     * @return string
     */
    private static function active_tab() {
        $allowed = array('backup', 'central', 'schedule', 'files', 'storage', 'copy', 'advanced');
        $tab = isset($_COOKIE['vault_warp_tab']) ? sanitize_key(wp_unslash($_COOKIE['vault_warp_tab'])) : 'backup';
        if ($tab === 'restore') {
            $tab = 'backup';
        }
        return in_array($tab, $allowed, true) ? $tab : 'backup';
    }

    /**
     * @param string $id
     * @return string
     */
    private static function panel_class($id) {
        return 'vault-warp-panel' . (self::active_tab() === $id ? ' is-active' : '');
    }

    private static function tab_nav() {
        $tabs = array(
            'backup' => 'Backup/Restore',
            'central' => 'Central',
            'schedule' => 'Schedule',
            'files' => 'Files',
            'storage' => 'Remote storage',
            'copy' => 'Site copy',
            'advanced' => 'Advanced',
        );
        $active = self::active_tab();
        echo '<div class="vault-warp-tabs" role="tablist">';
        foreach ($tabs as $id => $label) {
            $on = $id === $active;
            $feature = $id === 'central' ? ' vault-warp-tab-central' : '';
            echo '<button type="button" class="vault-warp-tab' . $feature . ($on ? ' is-active' : '') . '" data-vault-warp-tab="' . esc_attr($id) . '" role="tab" aria-selected="' . ($on ? 'true' : 'false') . '">' . esc_html($label) . '</button>';
        }
        echo '</div>';
    }

    public static function test_remote() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'You cannot manage backups on this site.'), 403);
        }
        check_ajax_referer('vault_warp_test');
        $settings = Vault_Warp_Options::apply_storage_fields(wp_unslash($_POST), Vault_Warp_Options::get());
        if (is_wp_error($settings)) {
            wp_send_json_error(array('message' => $settings->get_error_message()));
        }
        $probe = isset($_POST['probe']) && $_POST['probe'] === 'files' ? 'files' : 'connect';
        $target = isset($_POST['test_target']) ? sanitize_key(wp_unslash($_POST['test_target'])) : '';
        $chosen = Vault_Warp_Options::remote_list($settings);
        if ($target === 'ftp' && in_array('sftp', $chosen, true)) {
            $target = 'sftp';
        }
        if (!in_array($target, array('ftp', 'sftp', 's3', 'gdrive', 'dropbox'), true)) {
            $target = $chosen ? $chosen[0] : 'none';
        }
        $result = Vault_Warp_Storage::test($target, $settings, $probe);
        if (!empty($result['error'])) {
            Vault_Warp_Log::write('Remote ' . $probe . ' test failed. ' . $result['error']);
            wp_send_json_error(array('message' => $result['error']));
        }
        if (isset($result['can_delete'])) {
            $settings['remote_can_delete'] = (int) $result['can_delete'];
            $settings['remote_test_path'] = isset($result['path']) ? (string) $result['path'] : '';
        }
        Vault_Warp_Options::update($settings);
        $ok = isset($result['ok']) ? $result['ok'] : 'Connection succeeded.';
        $note = '';
        if (isset($result['can_delete']) && (int) $result['can_delete'] === 0) {
            $note = 'This remote user cannot delete files, so remote retention will not remove old backups. The test file is still at ' . $settings['remote_test_path'] . '.';
        } elseif (isset($result['can_delete']) && (int) $result['can_delete'] === 1) {
            $note = 'This remote user can delete files. Remote retention will remove old backups using the rule below.';
        }
        Vault_Warp_Log::write('Remote ' . $probe . ' test for ' . $target . '. ' . $ok);
        wp_send_json_success(array(
            'message' => $ok . ' Settings saved.',
            'saved' => 1,
            'warning' => empty($result['warning']) ? 0 : 1,
            'retentionNote' => $note,
        ));
    }

    public static function nudge_open() {
        $token = isset($_REQUEST['token']) ? (string) wp_unslash($_REQUEST['token']) : '';
        $job = Vault_Warp_Job::open_job();
        $expected = is_array($job) && isset($job['chain_token']) ? (string) $job['chain_token'] : '';
        if ($token === '' || $expected === '' || !hash_equals($expected, $token)) {
            wp_send_json_error(array('message' => 'This copy is not waiting for an update.'), 403);
        }
        wp_send_json_success(self::nudge_payload());
    }

    public static function nudge() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'You cannot manage backups on this site.'), 403);
        }
        check_ajax_referer('vault_warp_nudge');
        wp_send_json_success(self::nudge_payload());
    }

    /**
     * @return array<string, mixed>
     */
    private static function nudge_payload() {
        Vault_Warp_Job::tick();
        $job = Vault_Warp_Job::view();
        $failed = is_array($job) && isset($job['phase']) && $job['phase'] === 'error';
        $done = !is_array($job) || $failed;
        $status = get_option('vault_warp_status');
        $reload = 0;
        if ($done && !$failed && is_array($status) && in_array(isset($status['kind']) ? $status['kind'] : '', array('pull', 'restore'), true)) {
            $at = isset($status['at']) ? (int) $status['at'] : 0;
            if ($at > 0 && (time() - $at) < 120) {
                $reload = 1;
            }
        }
        return array(
            'log' => Vault_Warp_Log::readable(Vault_Warp_Log::tail(30)),
            'done' => $done ? 1 : 0,
            'failed' => $failed ? 1 : 0,
            'reload' => $reload,
            'message' => $failed && isset($job['message']) ? (string) $job['message'] : '',
            'phase' => is_array($job) && isset($job['phase']) ? Vault_Warp_Job::phase_label($job['phase']) : 'Finished',
            'progress' => is_array($job) ? Vault_Warp_Job::progress($job) : array('title' => 'Finished', 'steps' => array(), 'bars' => array()),
            'completeTitle' => Vault_Warp_Job::complete_title(),
            'completeMessage' => is_array($status) && isset($status['message']) ? (string) $status['message'] : '',
        );
    }

    public static function dismiss_status() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage backups on this site.', 'vault-warp'));
        }
        check_admin_referer('vault_warp_dismiss_status');
        delete_option('vault_warp_status');
        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url('admin.php?page=vault-warp'));
        exit;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function status_notice() {
        $status = get_option('vault_warp_status');
        if (!is_array($status) || empty($status['title'])) {
            return null;
        }
        $job = get_option('vault_warp_job');
        if (is_array($job) && isset($job['phase']) && $job['phase'] !== 'error' && $job['phase'] !== 'done') {
            return null;
        }
        return $status;
    }

    /**
     * Finished restore, still visible after the next sign-in.
     */
    public static function status_modal() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $status = self::status_notice();
        if (!$status) {
            return;
        }
        $title = (string) $status['title'];
        $message = isset($status['message']) ? (string) $status['message'] : 'Close this window to use the site.';
        echo '<div class="vault-warp-modal" id="vault-warp-modal">';
        echo '<div class="vault-warp-modal-panel vault-warp-card is-complete" role="dialog" aria-modal="true" aria-labelledby="vault-warp-phase">';
        echo '<h2 id="vault-warp-phase" class="vault-warp-complete">' . esc_html($title) . '</h2>';
        echo '<p>' . esc_html($message) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vault_warp_dismiss_status');
        echo '<input type="hidden" name="action" value="vault_warp_dismiss_status" />';
        echo '<button type="submit" class="button button-primary vault-warp-close">Close</button>';
        echo '</form>';
        echo '</div></div>';
    }

    /**
     * A finished copy should load as a new page, not a cached one.
     */
    public static function fresh_page() {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (empty($_GET['vault_warp_done']) && $page !== 'vault-warp') {
            return;
        }
        nocache_headers();
    }

    /**
     * @param string $message
     * @return string
     */
    public static function login_notice($message) {
        $status = self::status_notice();
        if (!$status) {
            return $message;
        }
        $kind = isset($status['kind']) ? (string) $status['kind'] : '';
        if (!in_array($kind, array('pull', 'restore'), true)) {
            return $message;
        }
        $line = trim((string) $status['title']);
        if ($line === '') {
            $line = 'Copy complete';
        }
        return $message . '<p class="message">' . esc_html($line . '. Log in to the admin panel.') . '</p>';
    }

    public static function clear_status_after_login() {
        $status = get_option('vault_warp_status');
        if (!is_array($status)) {
            return;
        }
        $kind = isset($status['kind']) ? (string) $status['kind'] : '';
        if (in_array($kind, array('pull', 'restore'), true)) {
            delete_option('vault_warp_status');
        }
    }

    public static function dismiss() {
        self::guard();
        Vault_Warp_Log::write('Dismissed the job.');
        Vault_Warp_Job::dismiss();
        self::back('');
    }

    public static function save() {
        self::guard();
        self::require_passphrase_download();
        $result = Vault_Warp_Options::from_post(wp_unslash($_POST), Vault_Warp_Options::get());
        if (is_wp_error($result)) {
            self::back($result->get_error_message());
        }
        Vault_Warp_Options::update($result);
        $saved_remotes = Vault_Warp_Options::remote_list($result);
        Vault_Warp_Log::write('Settings saved. Remote storage is ' . ($saved_remotes ? implode(', ', $saved_remotes) : 'none') . '.');
        self::back('Settings saved.');
    }

    public static function backup() {
        self::guard();
        $settings = Vault_Warp_Options::get();
        $components = array();
        if (!empty($_POST['components']) && is_array($_POST['components'])) {
            foreach ($_POST['components'] as $component) {
                $component = sanitize_key(wp_unslash($component));
                if (in_array($component, Vault_Warp_Job::default_components(), true)) {
                    $components[] = $component;
                }
            }
        }
        if (!$components) {
            self::back('Choose the database or at least one group of files.');
        }
        $send_remote = !empty($_POST['send_remote']) && Vault_Warp_Options::remote_list($settings);
        $pin = !empty($_POST['pin']);
        Vault_Warp_Log::write('Manual backup requested. Parts: ' . implode(', ', $components) . '. Remote copy is ' . ($send_remote ? 'on' : 'off') . '. Retention ' . ($pin ? 'will keep it.' : 'can remove it.'));
        $started = Vault_Warp_Job::start(array(
            'type' => 'backup',
            'incremental' => !empty($_POST['incremental']),
            'reason' => 'manual',
            'send_remote' => $send_remote ? 1 : 0,
            'components' => $components,
            'pin' => $pin ? 1 : 0,
        ));
        if (is_wp_error($started)) {
            Vault_Warp_Log::write('Backup was not started. ' . $started->get_error_message());
            self::back($started->get_error_message());
        }
        self::back('Backup started. Leave this screen open so it keeps moving.');
    }

    public static function send() {
        self::guard();
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        if ($id === '' && !empty($_POST['backup_ids']) && is_array($_POST['backup_ids'])) {
            $ids = array();
            foreach ($_POST['backup_ids'] as $raw) {
                $raw = sanitize_text_field(wp_unslash($raw));
                if (vault_warp_safe_id($raw)) {
                    $ids[] = $raw;
                }
            }
            if (count($ids) !== 1) {
                self::back('Select one backup to copy to remote storage.');
            }
            $id = $ids[0];
        }
        $started = Vault_Warp_Job::start(array(
            'type' => 'send',
            'backup_id' => $id,
            'reason' => 'manual',
            'send_remote' => 1,
        ));
        if (is_wp_error($started)) {
            Vault_Warp_Log::write('Remote copy was not started. ' . $started->get_error_message());
            self::back($started->get_error_message());
        }
        Vault_Warp_Log::write('Copy of ' . $id . ' to remote storage requested.');
        self::back('Copy to remote storage started.');
    }

    public static function note() {
        self::guard();
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        if (!vault_warp_safe_id($id) || !is_array(Vault_Warp_Options::find_backup($id))) {
            self::back('That backup is not in the list.');
        }
        $note = isset($_POST['note']) ? Vault_Warp_Options::clean_note(wp_unslash($_POST['note'])) : '';
        Vault_Warp_Options::set_backup_note($id, $note);
        Vault_Warp_Log::write('Saved a note on backup ' . $id . '.');
        self::back($note === '' ? 'Note cleared.' : 'Note saved.');
    }

    public static function restore() {
        self::guard();
        self::require_proceed();
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        $components = array();
        if (!empty($_POST['components']) && is_array($_POST['components'])) {
            foreach ($_POST['components'] as $component) {
                $component = sanitize_text_field(wp_unslash($component));
                if (in_array($component, Vault_Warp_Job::default_components(), true)) {
                    $components[] = $component;
                }
            }
        }
        if (!$components) {
            self::back('Tick at least one part to restore.');
        }
        $plugin_slugs = array();
        if (in_array('plugins', $components, true) && !empty($_POST['plugin_slugs']) && is_array($_POST['plugin_slugs'])) {
            foreach ($_POST['plugin_slugs'] as $slug) {
                $slug = sanitize_text_field(wp_unslash($slug));
                if (Vault_Warp_Job::safe_plugin_slug($slug)) {
                    $plugin_slugs[$slug] = $slug;
                }
            }
            $plugin_slugs = array_values($plugin_slugs);
            if (count($plugin_slugs) > 200) {
                self::back('Choose 200 plugins or fewer.');
            }
        }
        $started = Vault_Warp_Job::start(array(
            'type' => 'restore',
            'backup_id' => $id,
            'components' => $components,
            'old_url' => isset($_POST['old_url']) ? esc_url_raw(wp_unslash($_POST['old_url'])) : '',
            'new_url' => isset($_POST['new_url']) ? esc_url_raw(wp_unslash($_POST['new_url'])) : '',
            'passphrase' => isset($_POST['restore_pass']) ? (string) wp_unslash($_POST['restore_pass']) : '',
            'clear_2fa' => !empty($_POST['clear_2fa']),
            'plugin_slugs' => $plugin_slugs,
            'clean' => !empty($_POST['clean']),
            'table_prefix' => self::restore_prefix(),
            'reason' => 'manual',
        ));
        if (is_wp_error($started)) {
            Vault_Warp_Log::write('Restore was not started. ' . $started->get_error_message());
            self::back($started->get_error_message());
        }
        $plugin_note = $plugin_slugs ? ' Plugins: ' . implode(', ', $plugin_slugs) . '.' : '';
        Vault_Warp_Log::write('Restore requested for ' . $id . '. Parts: ' . implode(', ', $components) . '.' . $plugin_note . ' Clean is ' . (!empty($_POST['clean']) ? 'on' : 'off') . '. Prefix ' . self::restore_prefix() . '.');
        self::back('Restore started. Visitors see the WordPress maintenance screen until it finishes.');
    }

    public static function delete() {
        self::guard();
        $ids = array();
        if (!empty($_POST['backup_ids']) && is_array($_POST['backup_ids'])) {
            foreach ($_POST['backup_ids'] as $id) {
                $id = sanitize_text_field(wp_unslash($id));
                if (vault_warp_safe_id($id)) {
                    $ids[] = $id;
                }
            }
        }
        if (!$ids) {
            self::back('Select at least one backup to delete.');
        }
        foreach ($ids as $id) {
            Vault_Warp_Log::write('Deleted backup ' . $id . '.');
            Vault_Warp_Job::delete_backup_files($id);
            Vault_Warp_Options::remove_backup($id);
        }
        self::back(count($ids) === 1 ? '1 backup deleted.' : count($ids) . ' backups deleted.');
    }

    public static function download() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot download this backup.', 'vault-warp'));
        }
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        check_admin_referer('vault_warp_download_' . $id);
        if (!vault_warp_safe_id($id)) {
            wp_die(esc_html__('That backup id is not valid.', 'vault-warp'));
        }
        $available = self::backup_parts($id);
        $raw = isset($_POST['parts']) ? sanitize_text_field(wp_unslash($_POST['parts'])) : 'all';
        $explicit_all = ($raw === 'all' || $raw === '');
        $wanted = array();
        if ($explicit_all) {
            $wanted = array_keys($available);
        } else {
            foreach (explode(',', $raw) as $part) {
                $part = sanitize_key($part);
                if (isset($available[$part])) {
                    $wanted[] = $part;
                }
            }
        }
        if (!$wanted) {
            wp_die(esc_html__('Choose a part of the backup to download.', 'vault-warp'));
        }
        Vault_Warp_Log::write('Downloaded ' . $id . ' parts: ' . implode(',', $wanted) . '.');
        $dir = Vault_Warp_Paths::set_dir($id);
        if ($explicit_all) {
            $bundle = $dir . '/bundle.zip';
            if (is_file($bundle) && Vault_Warp_Paths::is_inside_storage($bundle)) {
                self::send_download($bundle, self::download_filename($id, 'backup', 'bundle.zip'), 'application/zip', false);
            }
        }
        if (!$explicit_all && count($wanted) === 1) {
            $part = $available[$wanted[0]];
            $path = $dir . '/' . $part['file'];
            if (!is_file($path) || !Vault_Warp_Paths::is_inside_storage($path)) {
                wp_die(esc_html__('That file is not on this server.', 'vault-warp'));
            }
            $type = substr($part['file'], -4) === '.zip' ? 'application/zip' : 'application/octet-stream';
            self::send_download($path, self::download_filename($id, $wanted[0], $part['file']), $type, false);
        }
        if (!class_exists('ZipArchive')) {
            wp_die(esc_html__('PHP zip is not installed, so these parts cannot be packed together.', 'vault-warp'));
        }
        $tmp = wp_tempnam('vault-warp-' . $id);
        if (!$tmp) {
            wp_die(esc_html__('Could not create the download.', 'vault-warp'));
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            unlink($tmp);
            wp_die(esc_html__('Could not create the download.', 'vault-warp'));
        }
        foreach ($wanted as $key) {
            $path = $dir . '/' . $available[$key]['file'];
            if (is_file($path) && Vault_Warp_Paths::is_inside_storage($path)) {
                $zip->addFile($path, $available[$key]['file']);
            }
        }
        $manifest = $dir . '/manifest.json';
        if (is_file($manifest) && Vault_Warp_Paths::is_inside_storage($manifest)) {
            $zip->addFile($manifest, 'manifest.json');
        }
        $zip->close();
        Vault_Warp_Paths::private_file($tmp);
        self::send_download($tmp, self::download_filename($id, 'backup', 'bundle.zip'), 'application/zip', true);
    }

    /**
     * @param string $path
     * @param string $filename
     * @param string $type
     * @param bool $delete_after
     */
    /**
     * Saved name: domain, part, date, and time. Example: yesitsmedoug.com-plugins-2026-11-30-3-21-pm.zip
     *
     * @param string $id
     * @param string $module
     * @param string $stored_file
     * @return string
     */
    private static function download_filename($id, $module, $stored_file) {
        $slugs = array(
            'database' => 'database',
            'plugins' => 'plugins',
            'themes' => 'themes',
            'uploads' => 'uploads',
            'muplugins' => 'mu-plugins',
            'extra' => 'others',
            'changes' => 'changes',
            'backup' => 'backup',
        );
        $part = isset($slugs[$module]) ? $slugs[$module] : 'backup';
        $ext = 'zip';
        if (substr($stored_file, -8) === '.sql.enc') {
            $ext = 'sql.enc';
        } elseif (substr($stored_file, -4) === '.sql') {
            $ext = 'sql';
        }
        return self::backup_file_base($id) . '-' . $part . '.' . $ext;
    }

    /**
     * @param string $id
     * @return string
     */
    private static function backup_log_filename($id) {
        return self::backup_file_base($id) . '-log.txt';
    }

    /**
     * Domain, date, and time. Example: yesitsmedoug.com-2026-11-30-7-32-pm
     *
     * @param string $id
     * @return string
     */
    private static function backup_file_base($id) {
        return Vault_Warp_Options::backup_name($id);
    }

    /**
     * @param string $filename
     * @return string
     */
    private static function download_header_name($filename) {
        $filename = str_replace(array('"', "\r", "\n"), '', (string) $filename);
        return $filename === '' ? 'vault-warp-download' : $filename;
    }

    /**
     * @param string $path
     * @param string $filename
     * @param string $type
     * @param bool $delete_after
     */
    private static function send_download($path, $filename, $type, $delete_after) {
        $filename = self::download_header_name($filename);
        nocache_headers();
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        if ($delete_after) {
            unlink($path);
        }
        exit;
    }

    /**
     * Files in one backup that a person can download on their own.
     *
     * @param string $id
     * @return array<string, array{file:string,label:string}>
     */
    /**
     * Prefix chosen on the restore form. The site prefix, or a new one.
     *
     * @return string
     */
    private static function restore_prefix() {
        global $wpdb;
        $mode = isset($_POST['prefix_mode']) ? sanitize_key(wp_unslash($_POST['prefix_mode'])) : 'site';
        if ($mode !== 'new') {
            return $wpdb->prefix;
        }
        $typed = isset($_POST['table_prefix']) ? (string) wp_unslash($_POST['table_prefix']) : '';
        $typed = preg_replace('/\s+/', '', $typed);
        if (!is_string($typed) || !vault_warp_prefix_new($typed)) {
            self::back('A new table prefix must start with a letter, end with an underscore, and use only letters, numbers, and underscores.');
        }
        return $typed;
    }

    /**
     * @param string $id
     * @return string
     */
    private static function backup_table_prefix($id) {
        $path = Vault_Warp_Paths::set_dir($id) . '/manifest.json';
        if (!is_file($path)) {
            return '';
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || empty($data['table_prefix']) || !vault_warp_prefix_safe((string) $data['table_prefix'])) {
            return '';
        }
        return (string) $data['table_prefix'];
    }

    private static function backup_parts($id) {
        $dir = Vault_Warp_Paths::set_dir($id);
        $labels = self::component_labels();
        $map = array(
            'database' => array('files' => array('database.sql.enc', 'database.sql'), 'label' => $labels['database']),
            'plugins' => array('files' => array('plugins.zip'), 'label' => $labels['plugins']),
            'themes' => array('files' => array('themes.zip'), 'label' => $labels['themes']),
            'uploads' => array('files' => array('uploads.zip'), 'label' => $labels['uploads']),
            'muplugins' => array('files' => array('muplugins.zip'), 'label' => $labels['muplugins']),
            'extra' => array('files' => array('extra.zip'), 'label' => $labels['extra']),
            'changes' => array('files' => array('increment.zip'), 'label' => $labels['changes']),
        );
        $found = array();
        foreach ($map as $key => $item) {
            foreach ($item['files'] as $name) {
                if (is_file($dir . '/' . $name)) {
                    $found[$key] = array('file' => $name, 'label' => $item['label']);
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * @param string $key
     * @return string
     */
    private static function place_label($key) {
        $labels = array(
            'local' => 'This server',
            'ftp' => 'FTP',
            'sftp' => 'SFTP',
            's3' => 'Amazon S3',
            'gdrive' => 'Google Drive',
            'dropbox' => 'Dropbox',
        );
        return isset($labels[$key]) ? $labels[$key] : $key;
    }

    public static function upload() {
        self::guard();
        if (empty($_FILES['bundle']['tmp_name']) || !is_uploaded_file($_FILES['bundle']['tmp_name'])) {
            self::back('Choose a Vault Warp zip to upload.');
        }
        $result = Vault_Warp_Job::import_bundle($_FILES['bundle']['tmp_name']);
        if (is_wp_error($result)) {
            Vault_Warp_Log::write('Zip upload failed. ' . $result->get_error_message());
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
        if (!vault_warp_safe_id($id) || !Vault_Warp_Options::find_backup($id)) {
            self::back('Choose a backup to share.');
        }
        $settings = Vault_Warp_Options::get();
        $passphrase = '';
        $manifest_path = Vault_Warp_Paths::set_dir($id) . '/manifest.json';
        $manifest = is_file($manifest_path) ? json_decode((string) file_get_contents($manifest_path), true) : array();
        if (is_array($manifest) && !empty($manifest['encrypted']) && !empty($settings['passphrase'])) {
            $passphrase = (string) $settings['passphrase'];
        }
        $key = vault_warp_share_token(home_url(), $passphrase);
        $settings['pull_hash'] = hash_hmac('sha256', $key, wp_salt('auth'));
        $settings['pull_expires'] = time() + 30 * MINUTE_IN_SECONDS;
        $settings['pull_started'] = 0;
        $settings['pull_backup'] = $id;
        Vault_Warp_Options::update($settings);
        $once = wp_json_encode(array(
            'uid' => get_current_user_id(),
            'key' => $key,
        ));
        set_transient('vault_warp_pull_once', Vault_Warp_Options::seal_text($once, 'pull.once'), 10 * MINUTE_IN_SECONDS);
        Vault_Warp_Log::write('Created a 30-minute share key for ' . $id . '.');
        self::back('Share key created. Start the copy within 30 minutes. It works for one backup. Copy it now.');
    }

    public static function unshare() {
        self::guard();
        $settings = Vault_Warp_Options::get();
        $settings['pull_hash'] = '';
        $settings['pull_expires'] = 0;
        $settings['pull_started'] = 0;
        $settings['pull_backup'] = '';
        Vault_Warp_Options::update($settings);
        delete_transient('vault_warp_pull_once');
        Vault_Warp_Log::write('Turned off the share key.');
        self::back('The share key is off.');
    }

    public static function pull() {
        self::guard();
        self::require_proceed();
        $raw_key = isset($_POST['pull_key']) ? (string) wp_unslash($_POST['pull_key']) : '';
        $raw_key = preg_replace('/\s+/', '', $raw_key);
        $parsed = vault_warp_read_share_token(is_string($raw_key) ? $raw_key : '');
        if ($parsed['url'] === '') {
            self::back('That key does not include a site address. On the source, stop sharing and create a new key.');
        }
        if (!vault_warp_public_https_url($parsed['url'])) {
            self::back('The key points at an address that is not a public HTTPS site. Vault Warp only copies from public sites.');
        }
        $started = Vault_Warp_Job::start(array(
            'type' => 'pull',
            'pull_url' => $parsed['url'],
            'pull_key' => is_string($raw_key) ? $raw_key : '',
            'old_url' => '',
            'new_url' => home_url(),
            'source_passphrase' => $parsed['pass'],
            'reason' => 'pull',
        ));
        if (is_wp_error($started)) {
            Vault_Warp_Log::write('Site copy was not started. ' . $started->get_error_message());
            self::back($started->get_error_message());
        }
        $host = (string) wp_parse_url($parsed['url'], PHP_URL_HOST);
        Vault_Warp_Log::write('Site copy requested from ' . ($host !== '' ? $host : 'the other site') . '.');
        self::back('Copy from the other site started.');
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function schedule_panel($settings) {
        echo '<div class="' . esc_attr(self::panel_class('schedule')) . '" data-vault-warp-panel="schedule"><div class="vault-warp-card"><h2>Schedule</h2>';
        echo '<p>This tab starts backups on a timer. A backup you start yourself stays on the Backup/Restore tab.</p>';
        echo '<h3>How times are shown</h3>';
        echo '<p><label>Timezone <select name="time_zone">';
        echo '<option value="local"' . selected(isset($settings['time_zone']) ? $settings['time_zone'] : 'local', 'local', false) . '>Site timezone</option>';
        echo '<option value="utc"' . selected(isset($settings['time_zone']) ? $settings['time_zone'] : 'local', 'utc', false) . '>UTC</option>';
        echo '</select></label></p>';
        $shown_zone = Vault_Warp_Options::display_timezone($settings);
        $now_24 = wp_date('H:i', time(), $shown_zone);
        $now_12 = wp_date('g:i a', time(), $shown_zone);
        echo '<p><label>Clock <select name="time_clock">';
        echo '<option value="24"' . selected(isset($settings['time_clock']) ? $settings['time_clock'] : '24', '24', false) . '>24-hour, ' . esc_html($now_24) . '</option>';
        echo '<option value="12"' . selected(isset($settings['time_clock']) ? $settings['time_clock'] : '24', '12', false) . '>12-hour, ' . esc_html($now_12) . '</option>';
        echo '</select></label></p>';
        echo '<p>Backup dates, the next run, share times, and download names use this. The time in each choice is the current time. The schedule hour below stays in the site timezone.</p>';
        echo '<h3>How often</h3>';
        echo '<p>Vault Warp looks for a due backup about once an hour. That check runs when someone visits the site, or when the server runs WordPress cron.</p>';
        echo '<p><label>Run <select name="schedule" id="vault-warp-schedule">';
        foreach (Vault_Warp_Options::schedules() as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($settings['schedule'], $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p>';
        $timed = in_array($settings['schedule'], array('daily', 'weekly', 'fortnightly', 'monthly'), true);
        echo '<div id="vault-warp-clock"' . ($timed ? '' : ' hidden') . '>';
        echo '<p><label>Hour <input type="number" min="0" max="23" name="schedule_hour" value="' . esc_attr((string) $settings['schedule_hour']) . '" /></label> ';
        echo '<label>Minute <input type="number" min="0" max="59" name="schedule_minute" value="' . esc_attr((string) $settings['schedule_minute']) . '" /></label></p>';
        echo '<p>Use the site timezone. The hour runs from 0 through 23. 0 is 12:00 AM. 20 is 8:00 PM.</p>';
        echo '</div>';
        $schedule_notes = array(
            'off' => 'Vault Warp will not start a backup on a timer. Use Backup now on the Backup/Restore tab when you want a copy.',
            '2h' => 'The next run starts 2 hours after the last backup that finished. The hour and minute do not apply. The hourly check can begin later.',
            '4h' => 'The next run starts 4 hours after the last backup that finished. The hour and minute do not apply. The hourly check can begin later.',
            '8h' => 'The next run starts 8 hours after the last backup that finished. The hour and minute do not apply. The hourly check can begin later.',
            '12h' => 'The next run starts 12 hours after the last backup that finished. The hour and minute do not apply.',
            'daily' => 'A run starts at this time each day. The hourly check can begin later in that hour.',
            'weekly' => 'A run starts at this time once six days have passed since the last backup.',
            'fortnightly' => 'A run starts at this time once 14 days have passed since the last backup.',
            'monthly' => 'A run starts at this time once during each calendar month.',
        );
        $schedule_note = isset($schedule_notes[$settings['schedule']]) ? $schedule_notes[$settings['schedule']] : $schedule_notes['off'];
        echo '<p id="vault-warp-schedule-note">' . esc_html($schedule_note) . '</p>';
        echo '<h3>What that backup includes</h3>';
        echo '<p><label><input type="checkbox" name="incremental_default" value="1"' . checked(!empty($settings['incremental_default']), true, false) . ' /> On a scheduled run, copy the whole database and only the files that changed. The first run copies every file.</label></p>';
        echo '<p><label><input type="checkbox" name="preupdate" value="1"' . checked(!empty($settings['preupdate']), true, false) . ' /> Take a full backup before WordPress, a plugin, or a theme updates. The update waits up to 90 seconds. This backup runs when an update starts.</label></p>';
        echo '<h3>How many copies to keep</h3>';
        echo '<p class="vault-warp-lead">A backup stays while any count still includes it. The newest copy is always kept. Daily keeps every backup from that many days. Weekly, monthly, and yearly each keep the newest backup from that period.</p>';
        echo '<p class="vault-warp-keep-rule"><label>Rule <select id="vault-warp-retention-preset">';
        echo '<option value="">Custom</option>';
        foreach (Vault_Warp_Options::retention_presets() as $id => $preset) {
            echo '<option value="' . esc_attr($id) . '" data-local="' . esc_attr(implode(',', $preset['local'])) . '" data-remote="' . esc_attr(implode(',', $preset['remote'])) . '">' . esc_html($preset['label']) . '</option>';
        }
        echo '</select></label></p>';
        echo '<p class="vault-warp-lead" id="vault-warp-retention-preset-note">A rule fills both sides. Change a number and it becomes Custom.</p>';
        echo '<div class="vault-warp-keep">';
        echo '<div class="vault-warp-keep-side"><h4>On this server</h4>';
        self::retention_fields('retention', $settings);
        echo '</div>';
        echo '<div class="vault-warp-keep-side"><h4>On the remote</h4>';
        self::retention_fields('remote_retention', $settings);
        echo '</div></div>';
        $remote_note = self::remote_retention_note($settings);
        echo '<p id="vault-warp-retention-remote-note" class="vault-warp-warn"' . ($remote_note === '' ? ' hidden' : '') . '>' . esc_html($remote_note) . '</p>';
        echo '<p class="vault-warp-lead">An incremental backup also keeps the full backup it was built from.</p>';
        echo '<h3>Email</h3>';
        echo '<p class="vault-warp-email-line"><label>Address <input type="email" name="email" value="' . esc_attr($settings['email']) . '" /></label></p>';
        echo '<p class="vault-warp-email-line"><label><input type="checkbox" name="email_success" value="1"' . checked(!empty($settings['email_success']), true, false) . ' /> Mail when a backup, restore, or copy finishes. The log is attached. A failure is mailed whenever this address is filled in.</label></p>';
        submit_button('Save settings');
        echo '</div></div>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    /**
     * @param array<string, mixed> $settings
     * @return bool
     */
    private static function remote_secrets_saved($settings) {
        foreach (array('ftp_pass', 'sftp_pass', 's3_secret', 'gd_client_secret', 'gd_refresh', 'dbx_secret', 'dbx_refresh') as $field) {
            if (!empty($settings[$field])) {
                return true;
            }
        }
        return false;
    }

    private static function files_panel($settings) {
        echo '<div class="' . esc_attr(self::panel_class('files')) . '" data-vault-warp-panel="files"><div class="vault-warp-card"><h2>Files and database</h2>';
        echo '<p><label>Skip folders <textarea name="exclude" rows="4" class="large-text">' . esc_textarea($settings['exclude']) . '</textarea></label><br />One folder name per line, such as cache.</p>';
        self::table_picker($settings);
        echo '<p><label>Also include paths under the WordPress folder <textarea name="extra_paths" rows="3" class="large-text">' . esc_textarea($settings['extra_paths']) . '</textarea></label><br />One relative path per line. Leave this empty unless you need a file such as wp-config.php. That file holds database passwords.</p>';
        if (stripos((string) $settings['extra_paths'], 'wp-config.php') !== false) {
            echo '<p class="vault-warp-warn">wp-config.php is in the extra paths. That file holds database passwords, and it will be inside the backup.</p>';
        }
        if (empty($settings['encrypt']) && self::remote_secrets_saved($settings)) {
            echo '<p class="vault-warp-warn">Encryption is off, and remote passwords are saved. A database backup will contain those passwords in a readable form.</p>';
        }
        if (Vault_Warp_Options::auth_keys_weak()) {
            echo '<p class="vault-warp-warn">This site\'s AUTH_KEY or AUTH_SALT is still the WordPress sample. Change both in wp-config.php. Stored remote passwords cannot be read after you do that, so type them again on the Storage tab.</p>';
        }
        echo '<p class="vault-warp-warn"><label><input type="checkbox" name="anonymize" value="1"' . checked(!empty($settings['anonymize']), true, false) . ' /> Rewrite user names, emails, and passwords in the backup.</label> This changes users and a few name fields in user meta. Comments, orders, and form entries keep their text. It is a blunt export, not a privacy audit.</p>';
        echo '<p class="vault-warp-warn"><label><input type="checkbox" name="encrypt" value="1"' . checked(!empty($settings['encrypt']), true, false) . ' /> Encrypt the database archive</label><br />';
        $pass_shown = !empty($settings['passphrase']) ? Vault_Warp_Options::PASSPHRASE_MASK : '';
        echo '<label>Passphrase <input type="password" name="passphrase" id="vault-warp-passphrase" value="' . esc_attr($pass_shown) . '" autocomplete="new-password" data-mask="' . esc_attr(Vault_Warp_Options::PASSPHRASE_MASK) . '" /></label> ';
        echo '<label><input type="checkbox" name="clear_passphrase" value="1" /> Clear the saved passphrase</label><br />';
        echo 'Scheduled backups need the passphrase saved in the database. Anyone with that database can decrypt the archive. If you lose the passphrase, Vault Warp cannot restore the archive.</p>';
        submit_button('Save settings');
        echo '</div></div>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function storage_panel($settings) {
        $chosen = Vault_Warp_Options::remote_list($settings);
        echo '<div class="' . esc_attr(self::panel_class('storage')) . '" data-vault-warp-panel="storage"><div class="vault-warp-card"><h2>Remote storage</h2>';
        echo '<p id="vault-warp-storage-status" class="vault-warp-saved" hidden></p>';
        echo '<p><label><input type="checkbox" name="keep_local" value="1"' . checked(!empty($settings['keep_local']), true, false) . ' /> Keep a copy on this server</label></p>';
        echo '<p>Turn on every place that should receive a backup. A backup is sent to each one. Leave them all off to keep the copy on this server only.</p>';
        $choices = array(
            'ftp' => 'FTP',
            's3' => 'Amazon S3',
            'gdrive' => 'Google Drive',
            'dropbox' => 'Dropbox',
        );
        echo '<div class="vault-warp-choices">';
        foreach ($choices as $value => $label) {
            $on = $value === 'ftp' ? (in_array('ftp', $chosen, true) || in_array('sftp', $chosen, true)) : in_array($value, $chosen, true);
            echo '<label class="vault-warp-choice"><input type="checkbox" class="vault-warp-remote-toggle" name="remote_' . esc_attr($value) . '" value="' . esc_attr($value) . '"' . checked($on, true, false) . ' /> ' . esc_html($label) . '</label>';
        }
        echo '</div>';
        self::ftp_fields($settings, '');
        self::s3_fields($settings, '');
        self::google_fields($settings, '');
        self::dropbox_fields($settings, '');
        submit_button('Save settings');
        echo '</div></div>';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $remote
     */
    /**
     * Host, user, and folder for the FTP form. SFTP uses the same values.
     *
     * @param array<string, mixed> $settings
     * @return array{sftp:bool,host:string,port:int,user:string,path:string}
     */
    private static function file_account($settings) {
        $sftp = in_array('sftp', Vault_Warp_Options::remote_list($settings), true);
        $primary = $sftp ? 'sftp' : 'ftp';
        $fallback = $sftp ? 'ftp' : 'sftp';
        if ((string) $settings[$primary . '_host'] === '' && (string) $settings[$fallback . '_host'] !== '') {
            $primary = $fallback;
        }
        $port = (int) $settings[$primary . '_port'];
        if ($port < 1) {
            $port = $sftp ? 22 : 21;
        }
        return array(
            'sftp' => $sftp,
            'host' => (string) $settings[$primary . '_host'],
            'port' => $port,
            'user' => (string) $settings[$primary . '_user'],
            'path' => (string) $settings[$primary . '_path'],
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $remote
     */
    private static function ftp_fields($settings, $remote) {
        $account = self::file_account($settings);
        $chosen = Vault_Warp_Options::remote_list($settings);
        $open = in_array('ftp', $chosen, true) || in_array('sftp', $chosen, true);
        echo '<div class="vault-warp-remote-panel' . ($open ? ' is-open' : '') . '" data-remote="ftp">';
        echo '<p><label><input type="checkbox" name="use_sftp" id="vault-warp-use-sftp" value="1"' . checked($account['sftp'], true, false) . ' /> SFTP (port 22)</label></p>';
        echo '<p class="vault-warp-warn" id="vault-warp-ftp-warn"' . ($account['sftp'] ? ' hidden' : '') . '>FTP sends the password and the backup files without encryption. Anyone who can watch the traffic between this server and the FTP host can read them.</p>';
        echo '<p><label><input type="checkbox" name="ftp_tls" value="1"' . checked(!empty($settings['ftp_tls']), true, false) . ' /> Use FTPS instead of plain FTP</label></p>';
        if (!empty($settings['sftp_hostkey'])) {
            echo '<p><label><input type="checkbox" name="sftp_replace_key" value="1" /> Replace the saved SFTP host key</label><br /><span class="description">Tick this only after you confirm the server key really changed.</span></p>';
        }
        if (!function_exists('ssh2_connect')) {
            $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            echo '<div class="vault-warp-warn" id="vault-warp-sftp-warn"' . ($account['sftp'] ? '' : ' hidden') . '><p>This server PHP has no ssh2 extension, so SFTP uploads cannot run.</p>';
            echo '<p>Install the extension, then reload Apache. On this Debian server:</p>';
            echo '<pre class="vault-warp-log">apt-get update' . "\n" . 'apt-get install php' . esc_html($php) . '-ssh2' . "\n" . 'systemctl reload apache2</pre></div>';
        }
        if (!function_exists('ftp_connect')) {
            echo '<p class="vault-warp-warn" id="vault-warp-ftp-ext"' . ($account['sftp'] ? ' hidden' : '') . '>This server PHP has no ftp extension, so FTP uploads cannot run.</p>';
        }
        echo '<p><label>Host <input name="ftp_host" value="' . esc_attr($account['host']) . '" /></label> ';
        echo '<label>Port <input type="number" min="1" max="65535" name="ftp_port" id="vault-warp-ftp-port" value="' . esc_attr((string) $account['port']) . '" /></label></p>';
        echo '<p><label>User <input name="ftp_user" value="' . esc_attr($account['user']) . '" /></label> ';
        echo '<label>Password <input type="password" name="ftp_pass" value="" autocomplete="new-password" /></label>';
        if ((string) $settings['sftp_pass'] !== '' || (string) $settings['ftp_pass'] !== '') {
            echo ' <span class="description">A password is already saved. Leave this blank to keep it.</span>';
        }
        echo '</p>';
        echo '<p><label>Remote folder <input name="ftp_path" value="' . esc_attr($account['path']) . '" class="regular-text" /></label></p>';
        self::test_button('ftp');
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $remote
     */
    private static function s3_fields($settings, $remote) {
        $chosen = Vault_Warp_Options::remote_list($settings);
        echo '<div class="vault-warp-remote-panel' . (in_array('s3', $chosen, true) ? ' is-open' : '') . '" data-remote="s3">';
        echo '<p><label>Bucket <input name="s3_bucket" value="' . esc_attr($settings['s3_bucket']) . '" /></label> ';
        echo '<label>Region <input name="s3_region" value="' . esc_attr($settings['s3_region']) . '" /></label></p>';
        echo '<p><label>Access key <input name="s3_key" value="' . esc_attr($settings['s3_key']) . '" class="regular-text" /></label></p>';
        echo '<p><label>Secret <input type="password" name="s3_secret" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Prefix <input name="s3_prefix" value="' . esc_attr($settings['s3_prefix']) . '" /></label></p>';
        echo '<p><label>Endpoint <input name="s3_endpoint" value="' . esc_attr($settings['s3_endpoint']) . '" class="regular-text" /></label><br />Leave the endpoint empty for Amazon. For another S3-compatible host, paste its HTTPS endpoint.</p>';
        echo '<p><label><input type="checkbox" name="s3_allow_http" value="1"' . checked(!empty($settings['s3_allow_http']), true, false) . ' /> Allow an http endpoint for a server on this network</label></p>';
        echo '<p><label><input type="checkbox" name="s3_sse" value="1"' . checked(!empty($settings['s3_sse']), true, false) . ' /> Ask the bucket for server-side AES256 encryption</label></p>';
        echo '<p><label><input type="checkbox" name="s3_ia" value="1"' . checked(!empty($settings['s3_ia']), true, false) . ' /> Use the Infrequent Access storage class</label></p>';
        self::test_button('s3');
        echo '</div>';
    }

    /**
     * @param string $prefix retention or remote_retention
     * @param array<string, mixed> $settings
     */
    private static function retention_fields($prefix, $settings) {
        $fields = array(
            'daily' => array('Daily', 'Daily backups to keep', 3650),
            'weekly' => array('Weekly', 'Weekly backups to keep', 520),
            'monthly' => array('Monthly', 'Monthly backups to keep', 240),
            'yearly' => array('Yearly', 'Yearly backups to keep', 50),
        );
        echo '<div class="vault-warp-keep-grid">';
        foreach ($fields as $tier => $field) {
            $key = $prefix . '_' . $tier;
            $value = isset($settings[$key]) ? (int) $settings[$key] : 0;
            echo '<label><span>' . esc_html($field[0]) . '</span><input type="number" min="0" max="' . (int) $field[2] . '" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '" title="' . esc_attr($field[1]) . '" /></label>';
        }
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $settings
     * @return string
     */
    private static function remote_retention_note($settings) {
        if (!isset($settings['remote_can_delete']) || (string) $settings['remote_can_delete'] !== '0') {
            return '';
        }
        $path = isset($settings['remote_test_path']) ? (string) $settings['remote_test_path'] : '';
        $note = 'This remote user cannot delete files, so remote retention will not remove old backups.';
        if ($path !== '') {
            $note .= ' The test file is still at ' . $path . '.';
        }
        return $note;
    }

    private static function test_button($remote) {
        echo '<p><button type="button" class="button vault-warp-test" data-probe="connect" data-remote="' . esc_attr($remote) . '">Test connection</button> ';
        echo '<button type="button" class="button vault-warp-test" data-probe="files" data-remote="' . esc_attr($remote) . '">Test write and delete</button></p>';
        echo '<p class="vault-warp-meta">Test connection only logs in. Test write and delete sends one small file, reads it back, and deletes it.</p>';
        echo '<p class="vault-warp-test-result" hidden></p>';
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
     * @param string $remote
     */
    private static function google_fields($settings, $remote) {
        $redirect = self::redirect_uri('gdrive');
        $url = 'https://accounts.google.com/o/oauth2/v2/auth?response_type=code&access_type=offline&prompt=consent';
        $url .= '&scope=' . rawurlencode('https://www.googleapis.com/auth/drive.file');
        $url .= '&client_id=' . rawurlencode($settings['gd_client_id']);
        $url .= '&redirect_uri=' . rawurlencode($redirect);
        $url .= '&state=' . rawurlencode(wp_create_nonce('vault_warp_oauth_gdrive'));
        $chosen = Vault_Warp_Options::remote_list($settings);
        echo '<div class="vault-warp-remote-panel' . (in_array('gdrive', $chosen, true) ? ' is-open' : '') . '" data-remote="gdrive">';
        echo '<p>Create an OAuth client in Google Cloud. Set the redirect URL to <code>' . esc_html($redirect) . '</code>. Vault Warp stores the refresh token in this site’s database.</p>';
        echo '<p><label>Client ID <input name="gd_client_id" value="' . esc_attr($settings['gd_client_id']) . '" class="regular-text" /></label></p>';
        echo '<p><label>Client secret <input type="password" name="gd_client_secret" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Folder ID <input name="gd_folder" value="' . esc_attr($settings['gd_folder']) . '" class="regular-text" /></label></p>';
        echo '<p>' . (!empty($settings['gd_refresh']) ? 'A refresh token is saved. ' : 'No refresh token yet. ');
        if ($settings['gd_client_id'] !== '') {
            echo '<a class="button" href="' . esc_url($url) . '">Connect Google Drive</a>';
        }
        echo '</p>';
        self::test_button('gdrive');
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $remote
     */
    private static function dropbox_fields($settings, $remote) {
        $redirect = self::redirect_uri('dropbox');
        $url = 'https://www.dropbox.com/oauth2/authorize?response_type=code&token_access_type=offline';
        $url .= '&scope=' . rawurlencode('files.content.read files.content.write');
        $url .= '&client_id=' . rawurlencode($settings['dbx_key']);
        $url .= '&redirect_uri=' . rawurlencode($redirect);
        $url .= '&state=' . rawurlencode(wp_create_nonce('vault_warp_oauth_dropbox'));
        $chosen = Vault_Warp_Options::remote_list($settings);
        echo '<div class="vault-warp-remote-panel' . (in_array('dropbox', $chosen, true) ? ' is-open' : '') . '" data-remote="dropbox">';
        echo '<p>Create a Dropbox app and set the redirect URL to <code>' . esc_html($redirect) . '</code>. Enable files.content.read and files.content.write.</p>';
        echo '<p><label>App key <input name="dbx_key" value="' . esc_attr($settings['dbx_key']) . '" /></label></p>';
        echo '<p><label>App secret <input type="password" name="dbx_secret" value="" autocomplete="new-password" /></label></p>';
        echo '<p><label>Folder <input name="dbx_folder" value="' . esc_attr($settings['dbx_folder']) . '" /></label></p>';
        echo '<p>' . (!empty($settings['dbx_refresh']) ? 'A refresh token is saved. ' : 'No refresh token yet. ');
        if ($settings['dbx_key'] !== '') {
            echo '<a class="button" href="' . esc_url($url) . '">Connect Dropbox</a>';
        }
        echo '</p>';
        self::test_button('dropbox');
        echo '</div>';
    }

    /**
     * @return array<string, string>
     */
    private static function component_labels() {
        return array(
            'database' => 'Database',
            'plugins' => 'Plugins',
            'themes' => 'Themes',
            'uploads' => 'Uploads',
            'muplugins' => 'Must-use plugins',
            'extra' => 'Others',
            'changes' => 'Changed files',
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @return string
     */
    private static function next_run_text($settings) {
        if ($settings['schedule'] === 'off') {
            return 'Not scheduled. Set a time on the Schedule tab.';
        }
        if (Vault_Warp_Options::due($settings, time())) {
            return 'Due the next time WordPress checks the schedule.';
        }
        $hour = (int) $settings['schedule_hour'];
        $minute = (int) $settings['schedule_minute'];
        $intervals = array('2h' => 2, '4h' => 4, '8h' => 8, '12h' => 12);
        if (isset($intervals[$settings['schedule']])) {
            $last = (int) $settings['last_success'];
            if ($last === 0) {
                return 'Due the next time WordPress checks the schedule.';
            }
            return Vault_Warp_Options::format_when($last + $intervals[$settings['schedule']] * HOUR_IN_SECONDS, 'D, F j, Y');
        }
        $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
        $dt = new DateTime('now', $tz);
        $dt->setTime($hour, $minute, 0);
        if ($settings['schedule'] === 'daily') {
            if ($dt->getTimestamp() <= time()) {
                $dt->modify('+1 day');
            }
            return Vault_Warp_Options::format_when($dt->getTimestamp(), 'D, F j, Y');
        }
        if ($settings['schedule'] === 'weekly' || $settings['schedule'] === 'fortnightly') {
            $last = (int) $settings['last_success'];
            $span = $settings['schedule'] === 'fortnightly' ? 14 : 6;
            $at = $last > 0 ? $last + $span * DAY_IN_SECONDS : time();
            $when = new DateTime('@' . $at);
            $when->setTimezone($tz);
            $when->setTime($hour, $minute, 0);
            return Vault_Warp_Options::format_when($when->getTimestamp(), 'D, F j, Y');
        }
        if ($settings['schedule'] === 'monthly') {
            $dt->modify('first day of next month');
            $dt->setTime($hour, $minute, 0);
            return Vault_Warp_Options::format_when($dt->getTimestamp(), 'D, F j, Y');
        }
        return 'Not scheduled.';
    }

    private static function job_card() {
        $job = Vault_Warp_Job::view();
        $running = is_array($job) && isset($job['phase']) && $job['phase'] !== 'error' && $job['phase'] !== 'done';
        if ($running) {
            $progress = Vault_Warp_Job::progress($job);
            echo '<div class="vault-warp-modal" id="vault-warp-modal">';
            echo '<div class="vault-warp-modal-panel vault-warp-card vault-warp-running" role="dialog" aria-modal="true" aria-labelledby="vault-warp-phase">';
            echo '<h2 id="vault-warp-phase">' . esc_html($progress['title']) . ' is still running</h2>';
            if (isset($job['type']) && in_array($job['type'], array('pull', 'restore'), true)) {
                echo '<p class="vault-warp-warn">This window stays up until the restore finishes. Do not close this tab before then. Leaving can stop the restore with this site only partly restored.</p>';
            } else {
                echo '<p class="vault-warp-warn">This window stays up until the backup finishes.</p>';
            }
            echo '<ol id="vault-warp-steps" class="vault-warp-job-steps">';
            foreach ($progress['steps'] as $step) {
                echo '<li class="is-' . esc_attr($step['state']) . '">' . esc_html($step['label']) . '</li>';
            }
            echo '</ol>';
            echo '<div id="vault-warp-bars" class="vault-warp-bars">';
            foreach ($progress['bars'] as $bar) {
                echo '<div class="vault-warp-bar is-' . esc_attr($bar['state']) . '">';
                echo '<span class="vault-warp-bar-label">' . esc_html($bar['label']) . '</span>';
                echo '<span class="vault-warp-bar-note">' . esc_html($bar['note']) . '</span>';
                echo '<span class="vault-warp-bar-track"><span style="width:' . (int) $bar['percent'] . '%"></span></span>';
                echo '</div>';
            }
            echo '</div>';
            echo '<pre id="vault-warp-live" class="vault-warp-log">' . esc_html(Vault_Warp_Log::readable(Vault_Warp_Log::tail(6))) . '</pre>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_dismiss" />';
            echo '<button type="submit" class="button-link">Stop watching this job</button>';
            echo '</form></div></div>';
            return;
        }
        if (is_array($job) && isset($job['phase']) && $job['phase'] === 'error') {
            echo '<div class="vault-warp-card vault-warp-warn"><p><strong>Stopped.</strong> ' . esc_html(isset($job['message']) ? (string) $job['message'] : 'The last job stopped.') . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_dismiss" />';
            submit_button('Clear this job', 'secondary', 'submit', false);
            echo '</form></div>';
        }
    }

    private static function backup_forms() {
        global $wpdb;
        $settings = Vault_Warp_Options::get();
        $when = self::next_run_text($settings);
        $rows = Vault_Warp_Options::catalog();
        $count = 0;
        foreach ($rows as $row) {
            if (!empty($row['id'])) {
                $count++;
            }
        }
        echo '<div class="vault-warp-card vault-warp-now">';
        echo '<div><h2>Next scheduled backup</h2>';
        echo '<p class="vault-warp-when"><span>Files</span> ' . esc_html($when) . '</p>';
        echo '<p class="vault-warp-when"><span>Database</span> ' . esc_html($when) . '</p>';
        echo '<p class="vault-warp-meta">Files and the database run as one backup, at the same time.</p></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-backup-form">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_backup" />';
        echo '<p class="vault-warp-now-actions">';
        echo '<button type="button" class="button button-primary button-hero" id="vault-warp-backup-open" aria-expanded="false" aria-controls="vault-warp-backup-menu">Backup now</button></p>';
        echo '<div id="vault-warp-backup-menu" class="vault-warp-backup-menu" hidden>';
        echo '<h3>What to copy</h3>';
        foreach (self::component_labels() as $component => $component_label) {
            if ($component === 'changes') {
                continue;
            }
            $label = $component === 'extra' ? 'Other WordPress files' : $component_label;
            echo '<label><input type="checkbox" name="components[]" value="' . esc_attr($component) . '" checked /> ' . esc_html($label) . '</label>';
        }
        echo '<h3>After it finishes</h3>';
        if (Vault_Warp_Options::remote_list($settings)) {
            echo '<label><input type="checkbox" name="send_remote" value="1" /> Copy it to remote storage</label>';
        } else {
            echo '<p class="vault-warp-meta">Remote storage is not set up, so this copy stays on this server.</p>';
        }
        echo '<label><input type="checkbox" name="pin" value="1" /> Keep it when older backups are removed</label>';
        echo '<label><input type="checkbox" name="incremental" value="1" /> Only pack files that changed since the last full backup</label>';
        echo '<p class="vault-warp-backup-actions"><button type="submit" class="button button-primary">Start this backup</button> ';
        echo '<button type="button" class="button" id="vault-warp-backup-cancel">Cancel</button></p>';
        echo '</div>';
        if (!empty($settings['encrypt']) && !empty($settings['passphrase'])) {
            echo '<p class="vault-warp-meta">The database will be encrypted with the passphrase saved on the Files tab.</p>';
        } elseif (!empty($settings['encrypt'])) {
            echo '<p class="vault-warp-warn">Encryption is on, and the Files tab has no passphrase. Save one there before backing up.</p>';
        }
        echo '</form></div>';
        echo '<div class="vault-warp-card">';
        echo '<h2>Existing backups <span class="vault-warp-count">' . esc_html((string) $count) . '</span></h2>';
        echo '<p>Each part name downloads that part. Download saves the whole backup. Copy to remote sends a backup that is already on this server. Restore asks which parts to put back, so you can restore themes and leave everything else.</p>';
        if (!$rows) {
            echo '<p>No backups yet.</p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-delete-form">';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_delete" />';
            echo '<table class="vault-warp-table"><thead><tr>';
            echo '<th class="vault-warp-check"><input type="checkbox" id="vault-warp-select-backups" aria-label="Select all backups" /></th>';
            echo '<th>Backup date</th><th>Backup data (click to download)</th><th>Actions</th>';
            echo '</tr></thead><tbody>';
            $order = array('database', 'plugins', 'themes', 'uploads', 'muplugins', 'extra', 'changes');
            foreach ($rows as $row) {
                if (empty($row['id'])) {
                    continue;
                }
                $id = (string) $row['id'];
                $when = Vault_Warp_Options::format_when((int) $row['time']);
                $parts = self::backup_parts($id);
                $download_nonce = wp_create_nonce('vault_warp_download_' . $id);
                $log_nonce = wp_create_nonce('vault_warp_log_' . $id);
                echo '<tr data-backup="' . esc_attr($id) . '" data-when="' . esc_attr($when) . '" data-download="' . esc_attr($parts ? '1' : '') . '" data-download-nonce="' . esc_attr($download_nonce) . '" data-log-nonce="' . esc_attr($log_nonce) . '" data-incremental="' . (!empty($row['incremental']) ? '1' : '0') . '" data-prefix="' . esc_attr(self::backup_table_prefix($id)) . '" data-parts="' . esc_attr(implode(',', array_keys($parts))) . '">';
                echo '<td class="vault-warp-check"><input type="checkbox" class="vault-warp-backup-check" name="backup_ids[]" value="' . esc_attr($id) . '" aria-label="Select backup from ' . esc_attr($when) . '" /></td>';
                echo '<td class="vault-warp-date"><span class="dashicons dashicons-portfolio" aria-hidden="true"></span> ' . esc_html($when);
                if (!empty($row['incremental'])) {
                    echo '<br /><span class="vault-warp-meta">Changed files only. Keep the earlier full backup.</span>';
                }
                if (!empty($row['pinned'])) {
                    echo '<br /><span class="vault-warp-meta">Retention will not remove this backup.</span>';
                }
                if (!empty($row['encrypted'])) {
                    if (!empty($settings['passphrase'])) {
                        echo '<br /><span class="vault-warp-meta">Database encrypted with the passphrase saved on the Files tab.</span>';
                    } else {
                        echo '<br /><span class="vault-warp-meta">Database is encrypted. Save the passphrase on the Files tab, or type it when you restore.</span>';
                    }
                }
                $places = isset($row['destinations']) && is_array($row['destinations']) ? $row['destinations'] : array();
                $on_remote = false;
                foreach ($places as $place) {
                    if ($place !== 'local') {
                        $on_remote = true;
                    }
                }
                if ($on_remote && !empty($parts)) {
                    echo '<br /><span class="vault-warp-meta">Also on remote storage.</span>';
                }
                $note = isset($row['note']) ? (string) $row['note'] : '';
                echo '<div class="vault-warp-note">';
                echo '<label class="screen-reader-text" for="vault-warp-note-' . esc_attr($id) . '">Note for ' . esc_html($when) . '</label>';
                echo '<input type="text" class="vault-warp-note-input" id="vault-warp-note-' . esc_attr($id) . '" maxlength="200" value="' . esc_attr($note) . '" placeholder="Add a note" />';
                echo '<button type="button" class="button vault-warp-note-save">Save</button>';
                echo '</div>';
                echo '</td><td class="vault-warp-parts">';
                if (!$parts) {
                    echo '<span class="vault-warp-meta">Files are not on this server.</span>';
                } else {
                    foreach ($order as $key) {
                        if (!isset($parts[$key])) {
                            continue;
                        }
                        $saved = self::download_filename($id, $key, $parts[$key]['file']);
                        echo '<button type="button" class="vault-warp-part" data-parts="' . esc_attr($key) . '" title="' . esc_attr($saved) . '">' . esc_html($parts[$key]['label']) . '</button>';
                    }
                }
                echo '</td><td class="vault-warp-actions">';
                echo '<button type="button" class="button vault-warp-restore">Restore</button> ';
                if ($parts) {
                    echo '<button type="button" class="button vault-warp-download">Download</button> ';
                }
                if (Vault_Warp_Options::remote_list($settings) && $parts) {
                    echo '<button type="button" class="button vault-warp-send">Copy to remote</button> ';
                }
                echo '<button type="button" class="button vault-warp-row-delete">Delete</button> ';
                echo '<button type="button" class="button vault-warp-view-log" data-backup="' . esc_attr($id) . '" data-log-name="' . esc_attr(self::backup_log_filename($id)) . '" data-log-nonce="' . esc_attr($log_nonce) . '">View log</button>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
            echo '<p class="vault-warp-table-actions"><span>Actions upon selected backups</span> ';
            echo '<button type="submit" class="button">Delete</button> ';
            echo '<button type="button" class="button" id="vault-warp-download-selected">Download</button> ';
            if (Vault_Warp_Options::remote_list($settings)) {
                echo '<button type="button" class="button" id="vault-warp-send-selected">Copy to remote</button> ';
            }
            echo '<button type="button" class="button" id="vault-warp-select-all">Select all</button> ';
            echo '<button type="button" class="button" id="vault-warp-deselect">Deselect</button> ';
            echo '<span class="vault-warp-meta">Hold Shift and click a checkbox to select the rows in between.</span></p>';
            echo '</form>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-note-form" hidden>';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_note" />';
            echo '<input type="hidden" name="backup_id" id="vault-warp-note-id" value="" />';
            echo '<input type="hidden" name="note" id="vault-warp-note-value" value="" />';
            echo '</form>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-send-form" hidden>';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_send" />';
            echo '<input type="hidden" name="backup_id" id="vault-warp-send-id" value="" />';
            echo '</form>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-restore-form" hidden>';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_restore" />';
            echo '<input type="hidden" name="backup_id" id="vault-warp-restore-id" value="" />';
            echo '<h3 id="vault-warp-restore-title">Restore</h3>';
            echo '<p>Tick the parts to put back. Leave Themes ticked and clear the rest to restore themes only. Under Plugins, leave every plugin selected or clear the ones you want to keep as they are.</p>';
            echo '<p class="vault-warp-choices">';
            foreach (self::component_labels() as $component => $component_label) {
                if ($component === 'changes') {
                    continue;
                }
                echo '<label class="vault-warp-choice"><input type="checkbox" name="components[]" value="' . esc_attr($component) . '" data-component="' . esc_attr($component) . '" /> ' . esc_html($component_label) . '</label> ';
            }
            echo '</p>';
            echo '<div id="vault-warp-plugin-picker" class="vault-warp-plugin-picker" hidden>';
            echo '<p class="vault-warp-meta" id="vault-warp-plugin-status">Loading the plugins in this backup.</p>';
            echo '<label class="vault-warp-choice"><input type="checkbox" id="vault-warp-plugins-all" checked /> All plugins in this backup</label>';
            echo '<div id="vault-warp-plugin-list" class="vault-warp-plugin-list"></div>';
            echo '<p class="vault-warp-meta">Vault Warp stays when the copy in the backup is older than the one running on this site.</p>';
            echo '</div>';
            echo '<p><label><input type="checkbox" name="clean" id="vault-warp-clean" value="1" /> Clean the ticked parts so only this backup remains</label></p>';
            echo '<p class="vault-warp-meta" id="vault-warp-clean-note">Plugins other than Vault Warp, themes, uploads, and must-use plugins are removed before those parts are unpacked. Choosing individual plugins does not remove the others. Tables this backup does not contain are dropped after the database loads. A changed-files backup cannot be cleaned.</p>';
            echo '<p><label>Old URL <input name="old_url" class="regular-text" placeholder="https://old.example" /></label></p>';
            echo '<p class="vault-warp-meta">Fill Old URL only when this backup came from a different address. Leave it blank to keep the addresses already in the database.</p>';
            echo '<p><label>New URL <input name="new_url" class="regular-text" value="' . esc_attr(home_url()) . '" /></label></p>';
            echo '<div id="vault-warp-prefix" data-site-prefix="' . esc_attr($wpdb->prefix) . '">';
            echo '<p id="vault-warp-prefix-note">This site uses the table prefix ' . esc_html($wpdb->prefix) . '.</p>';
            echo '<p><label><input type="radio" name="prefix_mode" value="site" checked /> Restore into this site\'s prefix (' . esc_html($wpdb->prefix) . ')</label></p>';
            echo '<p><label><input type="radio" name="prefix_mode" value="new" /> Use a new prefix</label> <input name="table_prefix" class="small-text" value="" autocomplete="off" /></p>';
            echo '<p class="vault-warp-meta">Table names are rewritten to the prefix you choose. WordPress role and user keys are rewritten with them. A new prefix is saved in wp-config.php.</p>';
            echo '</div>';
            echo '<p><label>Database passphrase <input type="password" name="restore_pass" value="" autocomplete="new-password" /></label></p>';
            echo '<p class="vault-warp-meta">Leave this blank to use the passphrase saved on the Files tab. Type one only when this backup used a different passphrase.</p>';
            echo '<p><label><input type="checkbox" name="clear_2fa" value="1" /> Turn off two-factor sign-in for administrators</label></p>';
            echo '<div class="vault-warp-danger">';
            echo '<p><strong>This restore overwrites this site.</strong> The parts you ticked are replaced by the backup. That cannot be undone from here.</p>';
            echo '<p>Type PROCEED to continue. The restore does not start until that word is in the box.</p>';
            echo '<p><label>Type PROCEED <input name="confirm_proceed" value="" autocomplete="off" spellcheck="false" /></label></p>';
            echo '</div>';
            echo '<p class="vault-warp-meta">A copy from another address does this on its own. A restore of this site leaves two-factor sign-in in place unless you tick this.</p>';
            submit_button('Restore these parts', 'primary');
            echo ' <button type="button" class="button" id="vault-warp-restore-cancel">Cancel</button>';
            echo '</form>';
        }
        echo '<h3>Upload a zip</h3>';
        echo '<p>Upload a Vault Warp zip from your computer. It is added to the list. Restoring it is a separate step.</p>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '" class="vault-warp-upload">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_upload" />';
        echo '<input type="file" name="bundle" id="vault-warp-bundle" class="vault-warp-file" accept=".zip,application/zip" tabindex="-1" />';
        echo '<button type="button" class="button" id="vault-warp-choose-zip">Choose a zip</button> ';
        echo '<span id="vault-warp-zip-name" class="vault-warp-meta">No file chosen</span> ';
        echo '<button type="submit" class="button">Upload</button>';
        echo '</form></div>';
        echo '<div id="vault-warp-log-modal" class="vault-warp-modal" hidden>';
        echo '<div class="vault-warp-modal-panel vault-warp-card" role="dialog" aria-modal="true" aria-labelledby="vault-warp-log-title">';
        echo '<h2 id="vault-warp-log-title">Backup log</h2>';
        echo '<pre id="vault-warp-log-body" class="vault-warp-log vault-warp-audit"></pre>';
        echo '<p class="vault-warp-log-actions"><button type="button" class="button button-primary" id="vault-warp-log-download">Download log file</button> ';
        echo '<button type="button" class="button" id="vault-warp-log-close">Close</button></p>';
        echo '</div></div>';
    }

    /**
     * Environment facts, grouped for the Advanced tab.
     *
     * @return array<string, array<string, string>>
     */
    private static function server_groups() {
        global $wpdb, $wp_version;
        $packet = '';
        $mode = '';
        $row = $wpdb->get_row("SHOW VARIABLES LIKE 'max_allowed_packet'", ARRAY_A);
        if (is_array($row) && isset($row['Value'])) {
            $packet = self::server_bytes((int) $row['Value']);
        }
        $row = $wpdb->get_row("SHOW VARIABLES LIKE 'sql_mode'", ARRAY_A);
        if (is_array($row) && isset($row['Value'])) {
            $mode = (string) $row['Value'];
            if ($mode === '') {
                $mode = 'none';
            }
        }
        $curl = function_exists('curl_version') ? curl_version() : array();
        $curl_text = is_array($curl) && !empty($curl['version']) ? (string) $curl['version'] : 'Not available';
        if (is_array($curl) && !empty($curl['ssl_version'])) {
            $curl_text .= ' (' . $curl['ssl_version'] . ')';
        }
        $storage = Vault_Warp_Paths::storage_dir();
        $free = @disk_free_space($storage);
        $total = @disk_total_space($storage);
        $mu = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        return array(
            'Vault Warp' => array(
                'Version' => VAULT_WARP_VERSION,
                'Backup storage' => $storage,
                'Storage used' => self::server_bytes(self::directory_bytes($storage)),
                'Backups listed' => (string) count(Vault_Warp_Options::catalog()),
            ),
            'PHP' => array(
                'Version' => PHP_VERSION,
                'Memory limit' => (string) ini_get('memory_limit'),
                'Memory in use' => self::server_bytes(memory_get_usage(true)),
                'Peak memory' => self::server_bytes(memory_get_peak_usage(true)),
                'Max run time' => (string) ini_get('max_execution_time') . ' seconds',
                'Upload limit' => (string) ini_get('upload_max_filesize'),
                'Zip support' => class_exists('ZipArchive') ? 'ZipArchive is available' : 'ZipArchive is missing',
                'Curl' => $curl_text,
                'OpenSSL' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'Not reported',
            ),
            'Database' => array(
                'Server' => (string) $wpdb->get_var('SELECT VERSION()'),
                'Table prefix' => $wpdb->prefix,
                'Max packet' => $packet !== '' ? $packet : 'Not reported',
                'SQL mode' => $mode !== '' ? $mode : 'Not reported',
            ),
            'WordPress' => array(
                'Version' => (string) $wp_version,
                'Address' => home_url(),
                'Install path' => ABSPATH,
                'Content path' => WP_CONTENT_DIR,
                'Plugins path' => WP_PLUGIN_DIR,
                'Must-use path' => $mu,
                'Debug display' => (defined('WP_DEBUG') && WP_DEBUG) ? 'On' : 'Off',
                'Multisite' => is_multisite() ? 'Yes' : 'No',
            ),
            'Disk and web server' => array(
                'Software' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : 'Not reported',
                'Free space' => $free === false ? 'Not reported' : self::server_bytes((int) $free),
                'Disk size' => $total === false ? 'Not reported' : self::server_bytes((int) $total),
            ),
        );
    }

    /**
     * @param string $dir
     * @return int
     */
    private static function directory_bytes($dir) {
        if (!is_dir($dir)) {
            return 0;
        }
        $total = 0;
        try {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($items as $item) {
                if ($item->isFile()) {
                    $total += (int) $item->getSize();
                }
            }
        } catch (Exception $e) {
            return $total;
        }
        return $total;
    }

    /**
     * @param int $bytes
     * @return string
     */
    private static function server_bytes($bytes) {
        $bytes = (int) $bytes;
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1) . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return (string) (int) round($bytes / 1024) . ' KB';
        }
        return (string) $bytes . ' bytes';
    }

    private static function advanced_panel() {
        $text = Vault_Warp_Log::readable(Vault_Warp_Log::tail(400));
        if ($text === '') {
            $text = 'No log lines yet.';
        }
        $audit_nonce = wp_create_nonce('vault_warp_audit');
        echo '<div class="vault-warp-card"><h2>This server</h2>';
        echo '<p><button type="button" class="button" id="vault-warp-server-open" aria-expanded="false" aria-controls="vault-warp-server">Show server details</button></p>';
        echo '<div id="vault-warp-server" class="vault-warp-server" hidden>';
        foreach (self::server_groups() as $group => $facts) {
            echo '<section class="vault-warp-fact-group"><h3>' . esc_html($group) . '</h3><dl>';
            foreach ($facts as $label => $value) {
                echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd>';
            }
            echo '</dl></section>';
        }
        echo '</div></div>';
        echo '<div class="vault-warp-card"><h2>Product migration</h2>';
        if (Vault_Warp_Migrate::available()) {
            echo '<p>Read the schedule, retention, mail, and remote storage saved by UpdraftPlus. Vault Warp then opens the review so you can keep or change them before the next backup.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_migrate_updraft" />';
            echo '<p><button type="submit" class="button button-primary">Import UpdraftPlus settings</button></p></form>';
        } else {
            echo '<p>UpdraftPlus settings were not found on this site.</p>';
        }
        echo '</div>';
        echo '<div class="vault-warp-card"><h2>Install count</h2>';
        echo '<div class="vault-warp-count-row">';
        echo Vault_Warp_Count::mark();
        echo '<div><p>Recommended. This counts installs that update. It stays off until you turn it on. When an update finishes, Vault Warp sends its name, the version that was running, the version that was installed, and the time. It does not send this site’s address, the server address, or anything that identifies this server. The totals are on <a href="https://www.technologist.services/index.php/plugin-counts/">Plugin counts</a>.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_count" />';
        echo '<input type="hidden" name="count_form" value="1" />';
        echo '<p class="vault-warp-count-choice"><label><input type="checkbox" name="count_allow" value="1"' . checked(Vault_Warp_Count::allowed(), true, false) . ' /> Allow install to be counted but not tracked</label></p>';
        echo '<p><button type="submit" class="button button-primary">Save counting</button></p></form></div></div>';
        echo '</div>';
        echo '<div class="vault-warp-card"><h2>License and data</h2>';
        echo '<p>Vault Warp is free software under the <a href="https://www.gnu.org/licenses/gpl-2.0.html">GNU General Public License, version 2 or later</a>.</p>';
        echo '<p>It stores backups of this site’s files and database, the settings you save here, and an activity log. Settings can include remote passwords and the encryption passphrase. A backup is sent to a remote only when you choose one. The update check asks GitHub whether a newer release exists. No account is created, no payment is taken, and no cookie is set on the public site. If you allow install counting, an update also sends the plugin name, the version that was running, the version that was installed, and the time. That report does not include this site’s address, the server address, or anything that identifies this server. Counting stays off until you turn it on. The totals are published at https://www.technologist.services/index.php/plugin-counts/ . If you connect Central, a report also sends this site’s address, the schedule, and the last backup result to the server you name. Central stays off until you enroll.</p>';
        echo '<p>A backup contains whatever this site stores, including personal data. If people in the EU or California use this site, you decide why those backups exist and how long they are kept. Delete a backup from the list when you no longer need it. Removing the plugin deletes its settings and schedule. The backup files stay on disk until you delete them.</p>';
        echo '<p>Encrypt the database archive on the Files tab if that copy should not be readable. There is no way to restore that archive without the passphrase.</p>';
        echo '</div>';
        echo '<div class="vault-warp-card"><h2>Advanced</h2>';
        echo '<p>Updates install from GitHub releases of hesseltined/vaultwarpbackup when that release includes vault-warp.zip. Add <code>define(\'VAULT_WARP_AUTO_UPDATE\', false);</code> to wp-config.php to leave updates for the Plugins screen.</p>';
        echo '<p>Every backup, restore, site copy, remote send, settings save, and test is written here. Times are UTC. Passwords and keys are not stored. The screen shows the newest 400 lines. Download the file for the rest.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="vault_warp_audit" />';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($audit_nonce) . '" />';
        echo '<p><button type="submit" class="button">Download the log</button></p></form>';
        echo '<pre class="vault-warp-log vault-warp-audit">' . esc_html($text) . '</pre></div>';
    }

    public static function audit() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot view this log.', 'vault-warp'));
        }
        check_admin_referer('vault_warp_audit');
        $path = Vault_Warp_Paths::log_file();
        if (!is_file($path) || !Vault_Warp_Paths::is_inside_storage($path)) {
            wp_die(esc_html__('No log file yet.', 'vault-warp'));
        }
        Vault_Warp_Log::write('Downloaded the activity log.');
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="vault-warp-log.txt"');
        readfile($path);
        exit;
    }

    /**
     * @param string $id
     * @return string
     */
    private static function backup_log_text($id) {
        if (!vault_warp_safe_id($id)) {
            return 'That backup id is not valid.';
        }
        $path = Vault_Warp_Paths::storage_dir() . '/sets/' . $id . '/log.txt';
        if (is_file($path) && Vault_Warp_Paths::is_inside_storage($path)) {
            return Vault_Warp_Log::readable((string) file_get_contents($path));
        }
        $matched = array();
        foreach (explode("\n", Vault_Warp_Log::tail(400)) as $line) {
            if ($line !== '' && strpos($line, $id) !== false) {
                $matched[] = $line;
            }
        }
        return Vault_Warp_Log::readable($matched ? implode("\n", $matched) : 'No log was saved with this backup.');
    }

    public static function backup_plugins() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'You cannot view this backup.'), 403);
        }
        check_ajax_referer('vault_warp_plugins');
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        if (!vault_warp_safe_id($id)) {
            wp_send_json_error(array('message' => 'That backup is not on this server.'), 400);
        }
        $plugins = Vault_Warp_Job::plugins_in_backup($id);
        $rows = array();
        foreach ($plugins as $plugin) {
            $version = (string) $plugin['version'];
            $leave = $plugin['slug'] === 'vault-warp' && ($version === '' || version_compare($version, VAULT_WARP_VERSION, '<'));
            $rows[] = array(
                'slug' => $plugin['slug'],
                'name' => $plugin['name'],
                'version' => $version,
                'leave' => $leave ? 1 : 0,
            );
        }
        wp_send_json_success(array(
            'plugins' => $rows,
            'current' => VAULT_WARP_VERSION,
        ));
    }

    /**
     * The share key for the user who just created it. Anyone else sees nothing.
     *
     * @return string
     */
    private static function share_key_once() {
        $once = get_transient('vault_warp_pull_once');
        if (!is_string($once) || $once === '') {
            return '';
        }
        if (Vault_Warp_Options::is_sealed($once)) {
            $once = Vault_Warp_Options::unseal_text($once, 'pull.once');
            $data = json_decode($once, true);
            if (!is_array($data) || (int) $data['uid'] !== get_current_user_id() || empty($data['key']) || !is_string($data['key'])) {
                return '';
            }
            return $data['key'];
        }
        if (strpos($once, 'hf1.') !== 0) {
            delete_transient('vault_warp_pull_once');
            return '';
        }
        return $once;
    }

    public static function backup_log() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'You cannot view this log.'), 403);
        }
        check_ajax_referer('vault_warp_backup_log');
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        wp_send_json_success(array(
            'title' => self::backup_log_filename($id),
            'text' => self::backup_log_text($id),
        ));
    }

    public static function log() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot view this log.', 'vault-warp'));
        }
        $id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        check_admin_referer('vault_warp_log_' . $id);
        if (!vault_warp_safe_id($id)) {
            wp_die(esc_html__('That backup id is not valid.', 'vault-warp'));
        }
        $text = self::backup_log_text($id);
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        $log_name = self::download_header_name(self::backup_log_filename($id));
        header('Content-Disposition: attachment; filename="' . $log_name . '"; filename*=UTF-8\'\'' . rawurlencode($log_name));
        echo $text;
        exit;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function transfer_form($settings) {
        $once = self::share_key_once();
        $here = home_url();
        $rows = array();
        foreach (Vault_Warp_Options::catalog() as $row) {
            if (!empty($row['id'])) {
                $rows[] = $row;
            }
        }
        $showing_key = is_string($once) && $once !== '';
        $role = self::copy_role($showing_key, $rows);
        echo '<div class="vault-warp-card vault-warp-copy"><h2>Copy a site</h2>';
        echo '<p>You are on <strong>' . esc_html($here) . '</strong>. Choose the role of this site.</p>';
        echo '<div class="vault-warp-roles" role="tablist">';
        echo '<button type="button" class="vault-warp-role' . ($role === 'source' ? ' is-active' : '') . '" data-vault-warp-role="source">Source</button>';
        echo '<button type="button" class="vault-warp-role' . ($role === 'destination' ? ' is-active' : '') . '" data-vault-warp-role="destination">Destination</button>';
        echo '</div>';

        echo '<div class="vault-warp-role-panel' . ($role === 'source' ? ' is-active' : '') . '" data-vault-warp-role-panel="source">';
        echo '<h3>Source</h3>';
        echo '<p>This site already has the backup. Create a key, then paste it into the destination.</p>';
        $sharing = (int) $settings['pull_expires'] > time();
        if (is_string($once) && $once !== '') {
            delete_transient('vault_warp_pull_once');
            echo '<p class="vault-warp-warn">Copy this key now. It is shown only once.</p>';
            self::copy_row('Copy share key', $once, 'On the destination, paste this into Key from that site. It includes this site\'s address and the database passphrase.');
        }
        if ($sharing) {
            $until = Vault_Warp_Options::format_when((int) $settings['pull_expires']);
            echo '<p>This site is sharing the ' . esc_html(self::backup_title((string) $settings['pull_backup'])) . ' until ' . esc_html($until) . '.</p>';
        }
        if (!$rows) {
            echo '<p>This site has no backup yet. Take one on the Backup/Restore tab, then come back.</p>';
        } elseif (!$sharing) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_share" />';
            echo '<label class="vault-warp-field">Backup <select name="backup_id">';
            foreach ($rows as $row) {
                $label = Vault_Warp_Options::format_when((int) $row['time']);
                echo '<option value="' . esc_attr($row['id']) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            submit_button('Create a 30-minute key', 'secondary', 'submit', false);
            echo '</form>';
        }
        if ($sharing) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('vault_warp_action');
            echo '<input type="hidden" name="action" value="vault_warp_unshare" />';
            submit_button('Stop sharing', 'secondary', 'submit', false);
            echo '</form>';
        }
        echo '</div>';

        echo '<div class="vault-warp-role-panel' . ($role === 'destination' ? ' is-active' : '') . '" data-vault-warp-role-panel="destination">';
        echo '<h3>Destination</h3>';
        echo '<p>This site will be replaced by the backup. Paste the key from the source.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vault-warp-pull-form">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_pull" />';
        echo '<label class="vault-warp-field">Key from that site<textarea name="pull_key" rows="3" required="required"></textarea></label>';
        echo '<div class="vault-warp-danger">';
        echo '<p><strong>This copy replaces the destination. It cannot be undone.</strong></p>';
        echo '<p>Source: <strong id="vault-warp-copy-source">Paste the key. The source address appears here.</strong></p>';
        echo '<p>Destination: <strong>' . esc_html($here) . '</strong></p>';
        echo '<p>The backup from the source overwrites this destination. Database rows and files in that backup replace what is here now. There is no undo.</p>';
        echo '<p>Type PROCEED to continue. The copy does not start until that word is in the box.</p>';
        echo '<p><label>Type PROCEED <input name="confirm_proceed" value="" autocomplete="off" spellcheck="false" /></label></p>';
        echo '</div>';
        submit_button('Copy that backup onto this site');
        echo '</form></div></div>';
    }

    /**
     * A name a person can read. The storage id stays inside the backup.
     *
     * @param string $id
     * @return string
     */
    private static function backup_title($id) {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : 'this site';
        foreach (Vault_Warp_Options::catalog() as $row) {
            if (isset($row['id']) && (string) $row['id'] === $id && !empty($row['time'])) {
                return $host . ' backup from ' . Vault_Warp_Options::format_when((int) $row['time']);
            }
        }
        return $host . ' backup';
    }

    /**
     * @param string $label
     * @param string $value
     */
    private static function copy_button($label, $value) {
        echo '<button type="button" class="button vault-warp-copy-url" data-copy="' . esc_attr($value) . '" data-label="' . esc_attr($label) . '">';
        echo '<svg class="vault-warp-copy-icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="1.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M6 16H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1" fill="none" stroke="currentColor" stroke-width="2"/></svg>';
        echo esc_html($label) . '</button>';
    }

    /**
     * @param string $label
     * @param string $value
     * @param string $hint
     */
    private static function copy_row($label, $value, $hint) {
        echo '<div class="vault-warp-copy-row">';
        self::copy_button($label, $value);
        echo '<code class="vault-warp-copy-value">' . esc_html($value) . '</code>';
        echo '</div>';
        echo '<p class="vault-warp-meta">' . esc_html($hint) . '</p>';
    }

    /**
     * @param bool $showing_key
     * @param array<int, array<string, mixed>> $rows
     * @return string
     */
    private static function copy_role($showing_key, $rows) {
        if ($showing_key) {
            return 'source';
        }
        $cookie = isset($_COOKIE['vault_warp_copy_role']) ? sanitize_key(wp_unslash($_COOKIE['vault_warp_copy_role'])) : '';
        if ($cookie === 'source' || $cookie === 'destination') {
            return $cookie;
        }
        return $rows ? 'source' : 'destination';
    }

    private static function flashes() {
        $messages = get_transient('vault_warp_flash');
        if (!is_array($messages)) {
            return;
        }
        delete_transient('vault_warp_flash');
        foreach ($messages as $message) {
            if ($message === '') {
                continue;
            }
            echo '<div class="notice notice-info"><p>' . esc_html($message) . '</p></div>';
        }
    }

    /**
     * A new passphrase is saved only after the browser has downloaded the one-time file.
     */
    private static function require_passphrase_download() {
        if (!empty($_POST['clear_passphrase'])) {
            return;
        }
        $posted = isset($_POST['passphrase']) ? (string) wp_unslash($_POST['passphrase']) : '';
        $phrase = ($posted !== '' && $posted !== Vault_Warp_Options::PASSPHRASE_MASK) ? $posted : '';
        $setup_choice = isset($_POST['setup_pass']) ? sanitize_key(wp_unslash($_POST['setup_pass'])) : '';
        if ($phrase === '' && $setup_choice === 'new') {
            $phrase = isset($_POST['setup_passphrase']) ? (string) wp_unslash($_POST['setup_passphrase']) : '';
        }
        if ($phrase === '') {
            return;
        }
        $flag = isset($_POST['passphrase_downloaded']) ? (string) wp_unslash($_POST['passphrase_downloaded']) : '';
        if ($flag !== '1') {
            self::back('Download the passphrase file before saving it. That download is offered once. Vault Warp cannot restore an encrypted database if the passphrase is lost.');
        }
    }

    /**
     * Restore and site copy stop unless the box contains PROCEED.
     */
    private static function require_proceed() {
        $typed = isset($_POST['confirm_proceed']) ? trim((string) wp_unslash($_POST['confirm_proceed'])) : '';
        if ($typed !== 'PROCEED') {
            self::back('Type PROCEED in the box. Nothing was changed.');
        }
    }

    private static function guard() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage backups on this site.', 'vault-warp'));
        }
        check_admin_referer('vault_warp_action');
    }

    /**
     * @param string $message
     */
    private static function back($message = '') {
        if ($message !== '') {
            set_transient('vault_warp_flash', array($message), 120);
        }
        wp_safe_redirect(admin_url('admin.php?page=vault-warp'));
        exit;
    }

    /**
     * @param string $provider
     * @return string
     */
    private static function redirect_uri($provider) {
        return admin_url('admin.php?page=vault-warp&vault_warp_oauth=' . $provider);
    }
}
