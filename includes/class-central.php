<?php
/**
 * Purpose: Opt-in backup status for a Vault Warp Central server.
 * Author: Doug Hesseltine
 * Created: 2026-12-11
 * Modified: 2026-12-11
 * Version: 1.0.0
 *
 * Off until an administrator enrolls this site. The private key stays here.
 * A report is the site address, versions, schedule, and last backup result.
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
        self::send(null);
    }

    /**
     * @return array{url:string,site_id:string,public:string,private:string,result:string}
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
            'result' => isset($saved['result']) ? (string) $saved['result'] : '',
        );
    }

    public static function connected() {
        $state = self::state();
        return $state['site_id'] !== '' && $state['public'] !== '' && $state['private'] !== '';
    }

    public static function form() {
        $state = self::state();
        echo '<div class="vault-warp-card"><h2>Central</h2>';
        echo '<p>Central shows this site’s backup status on a server you choose. It stays off until you enroll. A report sends the site address, the plugin and WordPress versions, the schedule, and the last backup result. It does not send passwords, the passphrase, or backup files.</p>';
        if (!function_exists('sodium_crypto_sign_keypair')) {
            echo '<p>This server’s PHP does not include sodium, so Central cannot connect.</p></div>';
            return;
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vault_warp_action');
        echo '<input type="hidden" name="action" value="vault_warp_central" />';
        if (self::connected()) {
            echo '<p>Connected to <code>' . esc_html($state['url']) . '</code>.</p>';
            if ($state['result'] !== '') {
                echo '<p>' . esc_html($state['result']) . '</p>';
            }
            echo '<input type="hidden" name="central_do" value="disconnect" />';
            echo '<p><button type="submit" class="button">Disconnect</button></p>';
        } else {
            echo '<p><label>Server address<br><input type="url" name="central_url" class="regular-text" placeholder="https://vaultwarp.technologist.services" value="' . esc_attr($state['url']) . '" /></label></p>';
            echo '<p><label>Enrollment code<br><input type="text" name="central_code" class="regular-text" autocomplete="off" /></label></p>';
            echo '<input type="hidden" name="central_do" value="enroll" />';
            echo '<p><button type="submit" class="button button-primary">Connect</button></p>';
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
            Vault_Warp_Log::write('Disconnected from Central.');
            return 'This site will no longer report to Central.';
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
     * @param bool|null $ok True, false, or null to use the last finished backup.
     */
    private static function send($ok) {
        $state = self::state();
        if ($state['site_id'] === '' || $state['private'] === '') {
            return;
        }
        $secret = base64_decode(Vault_Warp_Options::unseal_text($state['private'], 'central.private'), true);
        if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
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
        $stamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = "POST\n/v1/report\n" . $stamp . "\n" . $nonce . "\n" . hash('sha256', $body) . "\n";
        $signature = sodium_crypto_sign_detached($message, $secret);
        $response = self::post($state['url'] . '/v1/report', $body, array(
            'X-Vault-Warp-Site' => $state['site_id'],
            'X-Vault-Warp-Time' => $stamp,
            'X-Vault-Warp-Nonce' => $nonce,
            'X-Vault-Warp-Signature' => base64_encode($signature),
        ));
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $data = self::json_body($response);
        if ($code === 200 && is_array($data) && !empty($data['ok'])) {
            $state['url'] = self::canonical($state['url'], $data);
            $state['result'] = 'Last report was recorded.';
            self::remember($state);
            return;
        }
        $state['result'] = 'The last report was not recorded.';
        self::remember($state);
        Vault_Warp_Log::write('Central report was not recorded.');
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
        $overdue = $schedule !== 'off' && Vault_Warp_Options::due($settings, time());
        $wordpress = self::runtime_version((string) get_bloginfo('version'));
        $php = self::runtime_version(PHP_VERSION);
        return vault_warp_central_report(array(
            'address' => vault_warp_central_address(home_url()),
            'at' => gmdate('Y-m-d\TH:i:s\+00:00'),
            'backup_at' => $backup_at,
            'bytes' => $bytes,
            'destinations' => $destinations,
            'error' => $error,
            'ok' => $success,
            'overdue' => $overdue,
            'php' => $php,
            'plugin' => VAULT_WARP_VERSION,
            'schedule' => $schedule,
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
}
