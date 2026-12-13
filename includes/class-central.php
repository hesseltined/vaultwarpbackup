<?php
/**
 * Purpose: Opt-in backup status for a Vault Warp Central server.
 * Author: Doug Hesseltine
 * Created: 2026-12-11
 * Modified: 2026-12-12
 * Version: 1.1.3
 *
 * Off until an administrator connects this site. The private key stays here.
 * A report is the site address, versions, schedule, retention, last backup
 * result, and the backups that are still on the site. File names and remote
 * paths stay here. Commands are pulled from Central and checked before they run.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Central {

    const OPTION = 'vault_warp_central';

    /**
     * @param array<string, mixed> $job
     * @param bool $ok
     */
    public static function after_job($job, $ok) {
        $type = isset($job['type']) ? (string) $job['type'] : '';
        if (!in_array($type, array('backup', 'send'), true)) {
            return;
        }
        self::send($ok);
    }

    public static function heartbeat() {
        self::pull_tick();
        self::send(null);
    }

    public static function pull_tick() {
        if (!self::connected()) {
            return;
        }
        $state = self::state();
        if ($state['central'] === '' || $state['poke_sent'] !== '1') {
            self::send(null);
            $state = self::state();
            if ($state['result'] === 'Last report was recorded.') {
                self::remember(array('poke_sent' => '1'));
                $state = self::state();
            }
        }
        if ($state['central'] === '') {
            return;
        }
        if (self::take_job($state)) {
            self::send(null);
        }
    }

    public static function register_wake() {
        register_rest_route('vault-warp/v1', '/wake', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'wake'),
            'permission_callback' => '__return_true',
        ));
    }

    /**
     * @param WP_REST_Request $request
     * @return array<string, bool>|WP_Error
     */
    public static function wake($request) {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
        $bucket = 'vault_warp_wake_' . md5($ip);
        $hits = (int) get_transient($bucket);
        if ($hits >= 30) {
            return new WP_Error('vault_warp_wake', '', array('status' => 404));
        }
        set_transient($bucket, $hits + 1, 10 * MINUTE_IN_SECONDS);
        $given = $request->get_header('x-vault-warp-wake');
        $saved = self::poke_token();
        if (!is_string($given) || $saved === '' || !hash_equals($saved, $given)) {
            return new WP_Error('vault_warp_wake', '', array('status' => 404));
        }
        if (!self::connected()) {
            return new WP_Error('vault_warp_wake', '', array('status' => 404));
        }
        self::send(null);
        self::pull_tick();
        return array('ok' => true);
    }

    /**
     * @return string
     */
    private static function poke_token() {
        $state = self::state();
        $open = Vault_Warp_Options::unseal_text($state['poke'], 'central.poke');
        if (preg_match('/^[a-f0-9]{48}$/', $open)) {
            return $open;
        }
        try {
            $token = bin2hex(random_bytes(24));
        } catch (Exception $error) {
            return '';
        }
        self::remember(array(
            'poke' => Vault_Warp_Options::seal_text($token, 'central.poke'),
            'poke_sent' => '',
        ));
        return $token;
    }

    /**
     * @return array{url:string,site_id:string,public:string,private:string,claim:string,account:string,result:string,central:string,last_job:string,poke:string,poke_sent:string}
     */
    public static function state() {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) {
            $saved = array();
        }
        return array(
            'url' => isset($saved['url']) ? (string) $saved['url'] : '',
            'site_id' => isset($saved['site_id']) ? (string) $saved['site_id'] : '',
            'public' => isset($saved['public']) ? (string) $saved['public'] : '',
            'private' => isset($saved['private']) ? (string) $saved['private'] : '',
            'claim' => isset($saved['claim']) ? (string) $saved['claim'] : '',
            'account' => isset($saved['account']) ? (string) $saved['account'] : '',
            'result' => isset($saved['result']) ? (string) $saved['result'] : '',
            'central' => isset($saved['central']) ? (string) $saved['central'] : '',
            'last_job' => isset($saved['last_job']) ? (string) $saved['last_job'] : '',
            'poke' => isset($saved['poke']) ? (string) $saved['poke'] : '',
            'poke_sent' => isset($saved['poke_sent']) ? (string) $saved['poke_sent'] : '',
        );
    }

    public static function connected() {
        $state = self::state();
        return $state['site_id'] !== '' && $state['public'] !== '' && $state['private'] !== '';
    }

    public static function form() {
        $state = self::state();
        $open = $state['url'] !== '' ? $state['url'] : 'https://vaultwarp.technologist.services';
        echo '<div class="vault-warp-central-hero">';
        echo '<img class="vault-warp-central-logo" src="' . esc_url(plugins_url('assets/vault_warp_logo.jpeg', VAULT_WARP_FILE)) . '" alt="Vault Warp" width="140" height="140" />';
        echo '<div><h2>Vault Warp Central</h2>';
        echo '<p>See this site’s backups next to your other sites. Nothing is sent until you connect.</p>';
        echo '<p><a class="button button-primary" href="' . esc_url($open) . '" target="_blank" rel="noopener noreferrer">Open Vault Warp Central</a></p>';
        echo '</div></div>';
        self::finish_if_approved();
        if (self::connected()) {
            self::pull_tick();
        }
        $state = self::state();
        echo '<div class="vault-warp-card"><h2>' . (self::connected() ? 'Connected' : 'Connect this site') . '</h2>';
        echo '<p>A report sends the site address, the plugin and WordPress versions, the schedule, how many copies are kept, and the last backup result. It does not send passwords, the passphrase, or backup files.</p>';
        if (!self::connected() && $state['claim'] !== '') {
            echo '<p>Paste this key on the Vault Warp Central Sites page and choose Add. The site joins the account you are signed in as. The key works once and expires in 15 minutes.</p>';
            echo '<p class="vault-warp-key-row"><input type="text" id="vault-warp-connection-key" readonly="readonly" value="' . esc_attr($state['claim']) . '" />';
            echo '<button type="button" class="button vault-warp-copy-key" id="vault-warp-copy-key" aria-label="Copy connection key"><span class="dashicons dashicons-clipboard" aria-hidden="true"></span></button></p>';
        }
        if (!function_exists('sodium_crypto_sign_keypair')) {
            echo '<p>This server’s PHP does not include sodium, so Central cannot connect.</p></div>';
            return;
        }
        if (!self::connected() && $state['claim'] !== '') {
            if ($state['result'] !== '') {
                echo '<p>' . esc_html($state['result']) . '</p>';
            }
            echo '</div>';
            return;
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_central" />';
        if (self::connected()) {
            $who = $state['account'] !== '' ? $state['account'] : $state['url'];
            echo '<p>Connected to <code>' . esc_html($who) . '</code>. This site checks Central for a backup, schedule, or retention command about every five minutes.</p>';
            if ($state['result'] !== '') {
                echo '<p>' . esc_html($state['result']) . '</p>';
            }
            echo '<input type="hidden" name="central_do" value="disconnect" />';
            echo '<p><button type="submit" class="button">Disconnect</button></p>';
        } elseif ($state['claim'] === '') {
            $shown = $state['url'] !== '' ? $state['url'] : 'https://vaultwarp.technologist.services';
            echo '<p>Create a key here, then paste it into Vault Warp Central while you are signed in. The site joins that account.</p>';
            echo '<p><label>Central address<br><input type="url" name="central_url" class="regular-text" value="' . esc_attr($shown) . '" /></label></p>';
            echo '<input type="hidden" name="central_do" value="start" />';
            echo '<p><button type="submit" class="button button-primary">Create connection key</button></p>';
            if ($state['result'] !== '') {
                echo '<p>' . esc_html($state['result']) . '</p>';
            }
        }
        echo '</form></div>';
    }

    public static function save() {
        $do = isset($_POST['central_do']) ? sanitize_key(wp_unslash($_POST['central_do'])) : '';
        if ($do === 'disconnect') {
            delete_option(self::OPTION);
            wp_clear_scheduled_hook('vault_warp_central_pull');
            Vault_Warp_Log::write('Disconnected from Central.');
            return 'This site will no longer report to Central.';
        }
        if ($do === 'start') {
            return self::start();
        }
        if ($do !== 'enroll') {
            return '';
        }
        $url = vault_warp_central_address(isset($_POST['central_url']) ? trim(wp_unslash($_POST['central_url'])) : '');
        $code = isset($_POST['central_code']) ? trim(wp_unslash($_POST['central_code'])) : '';
        if ($url === '' || !preg_match('/^[A-Za-z0-9_-]{20,120}$/', $code)) {
            self::remember(array('url' => $url, 'result' => 'Enter an HTTPS server address and the enrollment code.'));
            return 'Central did not connect. Check the address and the code.';
        }
        if (!function_exists('sodium_crypto_sign_keypair')) {
            return 'This server’s PHP does not include sodium, so Central cannot connect.';
        }
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $secret = Vault_Warp_Options::seal_text(base64_encode(sodium_crypto_sign_secretkey($pair)), 'central.private');
        $address = vault_warp_central_address(home_url());
        if ($address === '') {
            return 'Central needs this site’s address to be a public HTTPS address.';
        }
        $body = wp_json_encode(array(
            'code' => $code,
            'public_key' => $public,
            'address' => $address,
        ));
        $response = self::post($url . '/v1/enroll', $body, array());
        $data = self::json_body($response);
        if (!is_array($data) || empty($data['site_id']) || !preg_match('/^[0-9a-f-]{36}$/', (string) $data['site_id'])) {
            self::remember(array('url' => $url, 'result' => 'Central did not accept the enrollment code.'));
            Vault_Warp_Log::write('Central did not accept the enrollment.');
            return 'Central did not accept the enrollment code.';
        }
        $saved_url = self::canonical($url, $data);
        self::remember(array(
            'url' => $saved_url,
            'site_id' => (string) $data['site_id'],
            'public' => $public,
            'private' => $secret,
            'result' => 'Connected.',
        ));
        Vault_Warp_Log::write('Connected to Central.');
        self::send(null);
        return 'This site will report backup status to Central.';
    }

    /**
     * @return array{redirect:string}|string
     */
    private static function start() {
        $url = vault_warp_central_address(isset($_POST['central_url']) ? trim(wp_unslash($_POST['central_url'])) : '');
        if ($url === '') {
            self::remember(array('result' => 'Enter the Central address. It has to be HTTPS.'));
            return 'Central did not connect. Check the address.';
        }
        if (!function_exists('sodium_crypto_sign_keypair')) {
            return 'This server’s PHP does not include sodium, so Central cannot connect.';
        }
        $address = vault_warp_central_address(home_url());
        if ($address === '') {
            return 'Central needs this site’s address to be a public HTTPS address.';
        }
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $secret = Vault_Warp_Options::seal_text(base64_encode(sodium_crypto_sign_secretkey($pair)), 'central.private');
        $response = self::post($url . '/v1/pair', wp_json_encode(array(
            'public_key' => $public,
            'address' => $address,
        )), array());
        $data = self::json_body($response);
        $claim = is_array($data) && isset($data['claim']) ? (string) $data['claim'] : '';
        if (!preg_match('/^[A-Za-z0-9_-]{20,120}$/', $claim)) {
            self::remember(array('url' => $url, 'result' => 'Central did not start the connection.'));
            return 'Central did not start the connection.';
        }
        $saved_url = self::canonical($url, $data);
        self::remember(array(
            'url' => $saved_url,
            'site_id' => '',
            'public' => $public,
            'private' => $secret,
            'claim' => $claim,
            'result' => 'Copy this key into Vault Warp Central while you are signed in.',
        ));
        return 'Copy the connection key into Vault Warp Central. The site joins the account you are signed in as.';
    }

    private static function finish_if_approved() {
        $state = self::state();
        if (self::connected() || $state['claim'] === '' || $state['url'] === '') {
            return;
        }
        $response = wp_remote_get($state['url'] . '/v1/pair/' . rawurlencode($state['claim']), array(
            'timeout' => 8,
            'redirection' => 0,
            'user-agent' => 'VaultWarpCentral',
        ));
        $data = self::json_body($response);
        if (!is_array($data) || empty($data['status'])) {
            return;
        }
        if ($data['status'] === 'approved' && !empty($data['site_id']) && preg_match('/^[0-9a-f-]{36}$/', (string) $data['site_id'])) {
            $account = isset($data['account']) && is_string($data['account']) ? strtolower($data['account']) : '';
            if (!preg_match('/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/', $account)) {
                $account = '';
            }
            self::remember(array(
                'url' => self::canonical($state['url'], $data),
                'site_id' => (string) $data['site_id'],
                'account' => $account,
                'claim' => '',
                'result' => 'Connected.',
            ));
            self::pin_central($data);
            Vault_Warp_Log::write('Connected to Central.');
            self::send(null);
            return;
        }
        if ($data['status'] === 'expired') {
            self::remember(array('claim' => '', 'result' => 'That connection expired. Choose Connect again.'));
        }
    }

    /**
     * @param bool|null $ok True, false, or null to use the last finished backup.
     */
    private static function send($ok) {
        $state = self::state();
        if ($state['site_id'] === '' || $state['private'] === '') {
            return;
        }
        $fields = self::fields($ok);
        if ($fields === null) {
            Vault_Warp_Log::write('Central report was not sent.');
            return;
        }
        $body = json_encode($fields, JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return;
        }
        $response = self::post_signed('/v1/report', $body);
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $data = self::json_body($response);
        if ($code === 200 && is_array($data) && !empty($data['ok'])) {
            self::pin_central($data);
            $state = self::state();
            $state['url'] = self::canonical($state['url'], $data);
            $state['result'] = 'Last report was recorded.';
            self::remember($state);
            self::send_catalog();
            return;
        }
        $state['result'] = 'The last report was not recorded.';
        self::remember($state);
        Vault_Warp_Log::write('Central report was not recorded.');
    }

    private static function send_catalog() {
        $present = array();
        foreach (Vault_Warp_Options::catalog() as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $dir = Vault_Warp_Paths::set_path((string) $row['id']);
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }
            $row['local_kept'] = 1;
            $present[] = $row;
        }
        $rows = vault_warp_central_catalog($present);
        $body = json_encode(array('backups' => $rows), JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return;
        }
        $response = self::post_signed('/v1/catalog', $body);
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $data = self::json_body($response);
        if ($code === 200 && is_array($data) && !empty($data['ok'])) {
            return;
        }
        $state = self::state();
        $state['result'] = 'The backup list was not recorded.';
        self::remember($state);
        Vault_Warp_Log::write('Central backup list was not recorded.');
    }

    /**
     * @param string $path
     * @param string $body
     * @return array<string, mixed>|WP_Error|null
     */
    private static function post_signed($path, $body) {
        $state = self::state();
        if ($state['site_id'] === '' || $state['private'] === '' || $state['url'] === '') {
            return null;
        }
        $secret = base64_decode(Vault_Warp_Options::unseal_text($state['private'], 'central.private'), true);
        if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return null;
        }
        $stamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = "POST\n" . $path . "\n" . $stamp . "\n" . $nonce . "\n" . hash('sha256', $body) . "\n";
        $signature = sodium_crypto_sign_detached($message, $secret);
        return self::post($state['url'] . $path, $body, array(
            'X-Vault-Warp-Site' => $state['site_id'],
            'X-Vault-Warp-Time' => $stamp,
            'X-Vault-Warp-Nonce' => $nonce,
            'X-Vault-Warp-Signature' => base64_encode($signature),
        ));
    }

    /**
     * @param bool|null $ok
     * @return array<string, mixed>|null
     */
    private static function fields($ok) {
        if ($ok === null) {
            $job = get_option('vault_warp_job');
            if (is_array($job) && isset($job['phase']) && $job['phase'] === 'error') {
                $type = isset($job['type']) ? (string) $job['type'] : '';
                if (in_array($type, array('backup', 'send'), true)) {
                    $ok = false;
                }
            }
        }
        $settings = Vault_Warp_Options::get();
        $latest = null;
        foreach (Vault_Warp_Options::catalog() as $row) {
            if (!is_array($row) || empty($row['time'])) {
                continue;
            }
            if ($latest === null || (int) $row['time'] > (int) $latest['time']) {
                $latest = $row;
            }
        }
        $schedule = isset($settings['schedule']) ? (string) $settings['schedule'] : 'off';
        $destinations = self::destination_types($latest, $settings);
        if ($ok === false) {
            $error = 'failed';
            $backup_at = gmdate('Y-m-d\TH:i:s\+00:00');
            $bytes = 0;
            $success = false;
            $destinations = self::destination_types(null, $settings);
        } elseif (is_array($latest)) {
            $error = '';
            $backup_at = gmdate('Y-m-d\TH:i:s\+00:00', (int) $latest['time']);
            $bytes = isset($latest['bytes']) ? (int) $latest['bytes'] : 0;
            $success = true;
        } else {
            $error = 'none';
            $backup_at = '';
            $bytes = 0;
            $success = false;
            $destinations = array();
        }
        $counts = array(
            isset($settings['retention_daily']) ? (int) $settings['retention_daily'] : 0,
            isset($settings['retention_weekly']) ? (int) $settings['retention_weekly'] : 0,
            isset($settings['retention_monthly']) ? (int) $settings['retention_monthly'] : 0,
            isset($settings['retention_yearly']) ? (int) $settings['retention_yearly'] : 0,
            isset($settings['remote_retention_daily']) ? (int) $settings['remote_retention_daily'] : 0,
            isset($settings['remote_retention_weekly']) ? (int) $settings['remote_retention_weekly'] : 0,
            isset($settings['remote_retention_monthly']) ? (int) $settings['remote_retention_monthly'] : 0,
            isset($settings['remote_retention_yearly']) ? (int) $settings['remote_retention_yearly'] : 0,
        );
        $capped = array();
        foreach ($counts as $count) {
            $capped[] = max(0, min(3650, $count));
        }
        $hour = max(0, min(23, isset($settings['schedule_hour']) ? (int) $settings['schedule_hour'] : 0));
        $minute = max(0, min(59, isset($settings['schedule_minute']) ? (int) $settings['schedule_minute'] : 0));
        $overdue = $schedule !== 'off' && Vault_Warp_Options::due($settings, time());
        $wordpress = self::runtime_version((string) get_bloginfo('version'));
        $php = self::runtime_version(PHP_VERSION);
        return vault_warp_central_report(array(
            'address' => vault_warp_central_address(home_url()),
            'at' => gmdate('Y-m-d\TH:i:s\+00:00'),
            'backup_at' => $backup_at,
            'bytes' => $bytes,
            'clock' => sprintf('%02d:%02d', $hour, $minute),
            'destinations' => $destinations,
            'keep' => implode(',', $capped),
            'error' => $error,
            'ok' => $success,
            'overdue' => $overdue,
            'php' => $php,
            'plugin' => VAULT_WARP_VERSION,
            'poke' => self::poke_token(),
            'schedule' => $schedule,
            'wake' => rest_url('vault-warp/v1/wake'),
            'wordpress' => $wordpress,
        ));
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $settings
     * @return array<int, string>
     */
    private static function destination_types($row, $settings) {
        $allowed = array('local', 'ftp', 'sftp', 's3', 'gdrive', 'dropbox');
        $source = array();
        if (is_array($row) && isset($row['destinations']) && is_array($row['destinations'])) {
            $source = $row['destinations'];
        } elseif (isset($settings['destinations']) && is_array($settings['destinations'])) {
            $source = $settings['destinations'];
        }
        $out = array();
        foreach ($source as $dest) {
            if (is_string($dest) && in_array($dest, $allowed, true) && !in_array($dest, $out, true)) {
                $out[] = $dest;
            }
        }
        return $out;
    }

    /**
     * @param string $version
     * @return string
     */
    private static function runtime_version($version) {
        if (preg_match('/^(\d{1,2}\.\d{1,3}(?:\.\d{1,4})?)/', $version, $match)) {
            return $match[1];
        }
        return '0.0';
    }

    /**
     * @param array<string, string> $state
     */
    private static function remember($state) {
        $current = self::state();
        foreach ($state as $key => $value) {
            $current[$key] = $value;
        }
        update_option(self::OPTION, $current, false);
    }

    /**
     * @param string $url
     * @param array<string, mixed> $data
     * @return string
     */
    private static function canonical($url, $data) {
        if (empty($data['canonical_url']) || !is_string($data['canonical_url'])) {
            return $url;
        }
        $next = vault_warp_central_address($data['canonical_url']);
        return $next !== '' ? $next : $url;
    }

    /**
     * @param string $url
     * @param string $body
     * @param array<string, string> $headers
     * @return array<string, mixed>|WP_Error
     */
    private static function post($url, $body, $headers) {
        $headers['Content-Type'] = 'application/json';
        $headers['User-Agent'] = 'VaultWarpCentral';
        return wp_remote_post($url, array(
            'timeout' => 8,
            'redirection' => 0,
            'user-agent' => 'VaultWarpCentral',
            'headers' => $headers,
            'body' => $body,
            'cookies' => array(),
        ));
    }

    /**
     * @param array<string, mixed>|WP_Error $response
     * @return array<string, mixed>|null
     */
    private static function json_body($response) {
        if (is_wp_error($response)) {
            return null;
        }
        $raw = wp_remote_retrieve_body($response);
        if (!is_string($raw) || strlen($raw) > 4096) {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function pin_central($data) {
        if (empty($data['central_key']) || !is_string($data['central_key'])) {
            return;
        }
        if (self::state()['central'] !== '') {
            return;
        }
        $raw = base64_decode($data['central_key'], true);
        if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return;
        }
        self::remember(array('central' => $data['central_key']));
    }

    /**
     * @param array<string, string> $state
     * @return bool
     */
    private static function take_job($state) {
        $response = self::post_signed('/v1/jobs/pull', '{}');
        $data = self::json_body($response);
        if (!is_array($data) || empty($data['jobs']) || !is_array($data['jobs'])) {
            return false;
        }
        $job = $data['jobs'][0];
        if (!is_array($job)) {
            return false;
        }
        $id = isset($job['id']) ? (string) $job['id'] : '';
        $action = isset($job['action']) ? (string) $job['action'] : '';
        $payload = isset($job['payload']) && is_string($job['payload']) ? $job['payload'] : '';
        $sig = isset($job['sig']) ? (string) $job['sig'] : '';
        $exp = isset($job['exp']) ? $job['exp'] : 0;
        if (!preg_match('/^hfj-[a-f0-9]{20}$/', $id) || !in_array($action, array('backup', 'schedule', 'retention', 'update'), true)) {
            return false;
        }
        if (!is_int($exp)) {
            return false;
        }
        $now = time();
        if ($exp < $now || $exp > $now + 3600 || strlen($payload) > 400) {
            return false;
        }
        if (!self::verify_job($state, $id, $action, $exp, $payload, $sig)) {
            Vault_Warp_Log::write('A Central command was ignored because the signature did not match.');
            return false;
        }
        if ($id === $state['last_job']) {
            self::ack_job($id, true, '');
            return false;
        }
        $parsed = json_decode($payload, true);
        $result = self::apply_job($action, $parsed);
        if ($result === 'busy') {
            return false;
        }
        if ($result === '') {
            self::remember(array('last_job' => $id));
        }
        self::ack_job($id, $result === '', $result === '' ? '' : $result);
        return true;
    }

    /**
     * @param array<string, string> $state
     * @param string $id
     * @param string $action
     * @param int $exp
     * @param string $payload
     * @param string $sig
     * @return bool
     */
    private static function verify_job($state, $id, $action, $exp, $payload, $sig) {
        $public = base64_decode($state['central'], true);
        $signature = base64_decode($sig, true);
        if (!is_string($public) || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        if (!is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        $message = "VAULTWARP-JOB\n" . $state['site_id'] . "\n" . $id . "\n" . $action . "\n" . $exp . "\n" . $payload . "\n";
        return sodium_crypto_sign_verify_detached($signature, $message, $public);
    }

    /**
     * @param string $action
     * @param mixed $parsed
     * @return string
     */
    private static function apply_job($action, $parsed) {
        if ($action === 'backup') {
            if (!is_array($parsed) || $parsed !== array()) {
                return 'rejected';
            }
            if (Vault_Warp_Job::active()) {
                return 'busy';
            }
            $settings = Vault_Warp_Options::get();
            $started = Vault_Warp_Job::start(array(
                'type' => 'backup',
                'incremental' => !empty($settings['incremental_default']),
                'reason' => 'central',
                'components' => Vault_Warp_Job::default_components(),
            ));
            if (is_wp_error($started)) {
                return 'busy';
            }
            Vault_Warp_Log::write('Central asked for a backup. It started.');
            return '';
        }
        if ($action === 'update') {
            if (!is_array($parsed) || $parsed !== array()) {
                return 'rejected';
            }
            return Vault_Warp_Update::install_now();
        }
        if (!is_array($parsed)) {
            return 'rejected';
        }
        $settings = Vault_Warp_Options::get();
        if ($action === 'schedule') {
            $keys = array_keys($parsed);
            sort($keys);
            $schedule = isset($parsed['schedule']) ? (string) $parsed['schedule'] : '';
            $allowed = array('off', '2h', '4h', '8h', '12h', 'daily', 'weekly', 'fortnightly', 'monthly');
            if ($keys !== array('hour', 'minute', 'schedule') || !in_array($schedule, $allowed, true)) {
                return 'rejected';
            }
            if (!is_int($parsed['hour']) || !is_int($parsed['minute']) || $parsed['hour'] < 0 || $parsed['hour'] > 23 || $parsed['minute'] < 0 || $parsed['minute'] > 59) {
                return 'rejected';
            }
            $settings['schedule'] = $schedule;
            $settings['schedule_hour'] = $parsed['hour'];
            $settings['schedule_minute'] = $parsed['minute'];
            Vault_Warp_Options::update($settings);
            Vault_Warp_Log::write('Central changed the backup schedule to ' . $schedule . '.');
            return '';
        }
        $keys = array_keys($parsed);
        sort($keys);
        if ($keys !== array('local', 'remote') || !self::four_counts(isset($parsed['local']) ? $parsed['local'] : null) || !self::four_counts(isset($parsed['remote']) ? $parsed['remote'] : null)) {
            return 'rejected';
        }
        $map = array('retention_daily', 'retention_weekly', 'retention_monthly', 'retention_yearly');
        foreach ($map as $index => $field) {
            $settings[$field] = $parsed['local'][$index];
            $settings['remote_' . $field] = $parsed['remote'][$index];
        }
        Vault_Warp_Options::update($settings);
        Vault_Warp_Log::write('Central changed how many backups are kept.');
        return '';
    }

    /**
     * @param mixed $values
     * @return bool
     */
    private static function four_counts($values) {
        if (!is_array($values) || count($values) !== 4) {
            return false;
        }
        foreach ($values as $value) {
            if (!is_int($value) || $value < 0 || $value > 3650) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string $id
     * @param bool $ok
     * @param string $error
     */
    private static function ack_job($id, $ok, $error) {
        $body = wp_json_encode(array(
            'error' => $error,
            'id' => $id,
            'ok' => $ok,
        ));
        if (!is_string($body)) {
            return;
        }
        self::post_signed('/v1/jobs/result', $body);
    }
}
