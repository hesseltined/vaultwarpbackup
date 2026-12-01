<?php
/**
 * Purpose: Send and fetch backup files over FTP, SFTP, S3, Google Drive, and Dropbox.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-30
 * Version: 1.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Storage {

    const COLLECTION = 'vault-warp';
    const COLLECTION_PREVIOUS = 'holdfast';

    const CHUNK = 8388608;

    /**
     * Upload the next chunk of one file.
     *
     * @param string $dest
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function upload_chunk($dest, $settings, $backup_id, $filename, $local, $state) {
        if (!file_exists($local)) {
            return array('error' => 'Missing local file ' . $filename);
        }
        if ($dest === 'local') {
            return array('done' => true, 'offset' => filesize($local));
        }
        if ($dest === 'ftp') {
            return self::ftp_upload($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 'sftp') {
            return self::sftp_upload($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 's3') {
            return self::s3_upload($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 'gdrive') {
            return self::gdrive_upload($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 'dropbox') {
            return self::dropbox_upload($settings, $backup_id, $filename, $local, $state);
        }
        return array('error' => 'Unknown storage destination.');
    }

    /**
     * @param string $dest
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @param array<string, mixed> $remote_meta
     * @return array<string, mixed>
     */
    public static function download_chunk($dest, $settings, $backup_id, $filename, $local, $state, $remote_meta) {
        if ($dest === 'ftp') {
            return self::ftp_download($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 'sftp') {
            return self::sftp_download($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 's3') {
            return self::s3_download($settings, $backup_id, $filename, $local, $state);
        }
        if ($dest === 'gdrive') {
            $file_id = isset($remote_meta[$filename]) ? $remote_meta[$filename] : '';
            return self::gdrive_download($settings, $file_id, $local, $state);
        }
        if ($dest === 'dropbox') {
            return self::dropbox_download($settings, $backup_id, $filename, $local, $state);
        }
        return array('error' => 'This backup has no remote copy to download.');
    }

    /**
     * @param string $dest
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param array<int, string> $files
     * @param array<string, string> $remote_meta
     * @return string Empty on success, otherwise an error.
     */
    public static function delete_remote($dest, $settings, $backup_id, $files, $remote_meta) {
        if ($dest === 'local') {
            return '';
        }
        if ($dest === 'ftp') {
            return self::ftp_delete($settings, $backup_id, $files);
        }
        if ($dest === 'sftp') {
            return self::sftp_delete($settings, $backup_id, $files);
        }
        if ($dest === 's3') {
            return self::s3_delete($settings, $backup_id, $files);
        }
        if ($dest === 'gdrive') {
            return self::gdrive_delete($settings, $remote_meta);
        }
        if ($dest === 'dropbox') {
            return self::dropbox_delete($settings, $backup_id);
        }
        return '';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @return string
     */
    public static function sftp_remote_path($settings, $backup_id, $filename, $folder = self::COLLECTION) {
        $base = trim((string) $settings['sftp_path'], '/');
        $path = ($base === '' ? '' : '/' . $base) . '/' . $folder . '/' . $backup_id;
        if ($filename !== '') {
            $path .= '/' . $filename;
        }
        return $path;
    }

    /**
     * @param array<string, mixed> $settings
     * @return resource|string
     */
    private static function sftp_connect($settings) {
        if (!function_exists('ssh2_connect')) {
            return 'This server PHP has no ssh2 extension, so SFTP cannot run.';
        }
        $port = (int) $settings['sftp_port'];
        if ($port < 1) {
            $port = 22;
        }
        $conn = ssh2_connect((string) $settings['sftp_host'], $port);
        if (!$conn) {
            return 'SFTP could not connect to the host.';
        }
        $flags = SSH2_FINGERPRINT_HEX;
        $flags |= defined('SSH2_FINGERPRINT_SHA256') ? SSH2_FINGERPRINT_SHA256 : SSH2_FINGERPRINT_MD5;
        $finger = ssh2_fingerprint($conn, $flags);
        if (!is_string($finger) || $finger === '') {
            return 'SFTP did not provide a host key.';
        }
        $saved = isset($settings['sftp_hostkey']) ? (string) $settings['sftp_hostkey'] : '';
        if ($saved !== '' && !hash_equals($saved, $finger)) {
            return 'The SFTP host key changed. On the Storage tab, tick Replace the saved host key, save, and try again.';
        }
        if ($saved === '') {
            $settings['sftp_hostkey'] = $finger;
            Vault_Warp_Options::update($settings);
        }
        if (!ssh2_auth_password($conn, (string) $settings['sftp_user'], (string) $settings['sftp_pass'])) {
            return 'SFTP rejected the user or password.';
        }
        $sftp = ssh2_sftp($conn);
        if (!$sftp) {
            return 'SFTP opened a session but file access failed.';
        }
        return $sftp;
    }

    /**
     * @param resource $sftp
     * @param string $path
     * @return string
     */
    private static function sftp_url($sftp, $path) {
        return 'ssh2.sftp://' . intval($sftp) . $path;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function sftp_upload($settings, $backup_id, $filename, $local, $state) {
        $sftp = self::sftp_connect($settings);
        if (is_string($sftp)) {
            return array('error' => $sftp);
        }
        $dir = self::sftp_remote_path($settings, $backup_id, '');
        ssh2_sftp_mkdir($sftp, $dir, 0755, true);
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $remote = self::sftp_url($sftp, self::sftp_remote_path($settings, $backup_id, $filename));
        // Append mode on php-ssh2 blocks or writes nothing. Resume by seeking.
        $out = fopen($remote, $offset === 0 ? 'wb' : 'r+');
        $in = fopen($local, 'rb');
        if (!$out || !$in) {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_resource($in)) {
                fclose($in);
            }
            return array('error' => 'Could not open the SFTP file ' . $filename);
        }
        stream_set_timeout($out, 20);
        stream_set_timeout($in, 20);
        if ($offset > 0 && fseek($out, $offset) !== 0) {
            fclose($in);
            fclose($out);
            return array('error' => 'SFTP could not resume ' . $filename . ' at byte ' . $offset . '.');
        }
        fseek($in, $offset);
        $buf = fread($in, self::CHUNK);
        if ($buf === false) {
            fclose($in);
            fclose($out);
            return array('error' => 'Could not read ' . $filename);
        }
        $wrote = 0;
        if ($buf !== '') {
            $wrote = fwrite($out, $buf);
        }
        $meta = stream_get_meta_data($out);
        fclose($in);
        fclose($out);
        if ($buf !== '' && ($wrote === false || $wrote < strlen($buf))) {
            $got = $wrote === false ? 0 : (int) $wrote;
            return array('error' => 'SFTP wrote ' . $got . ' of ' . strlen($buf) . ' bytes of ' . $filename . ' at byte ' . $offset . ' and then stopped.');
        }
        $offset += $buf === '' ? 0 : (int) $wrote;
        if (!empty($meta['timed_out'])) {
            return array('error' => 'SFTP stopped answering while sending ' . $filename . ' at byte ' . $offset . '.');
        }
        $size = filesize($local);
        return array('offset' => $offset, 'done' => $offset >= $size);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function sftp_download($settings, $backup_id, $filename, $local, $state) {
        $sftp = self::sftp_connect($settings);
        if (is_string($sftp)) {
            return array('error' => $sftp);
        }
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $remote_path = self::sftp_remote_path($settings, $backup_id, $filename);
        $remote = self::sftp_url($sftp, $remote_path);
        $in = @fopen($remote, 'rb');
        if (!$in) {
            $remote_path = self::sftp_remote_path($settings, $backup_id, $filename, self::COLLECTION_PREVIOUS);
            $remote = self::sftp_url($sftp, $remote_path);
            $in = @fopen($remote, 'rb');
        }
        $out = fopen($local, $offset === 0 ? 'wb' : 'ab');
        if (!$in || !$out) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            Vault_Warp_Paths::private_file($local);
            return array('error' => 'Could not download ' . $filename . ' over SFTP.');
        }
        fseek($in, $offset);
        $buf = fread($in, self::CHUNK);
        if ($buf === false) {
            fclose($in);
            fclose($out);
            Vault_Warp_Paths::private_file($local);
            return array('error' => 'SFTP read failed for ' . $filename);
        }
        if ($buf !== '') {
            fwrite($out, $buf);
        }
        $offset += strlen($buf);
        $stat = fstat($in);
        fclose($in);
        fclose($out);
        Vault_Warp_Paths::private_file($local);
        $size = is_array($stat) && isset($stat['size']) ? (int) $stat['size'] : $offset;
        $done = $buf === '' || $offset >= $size;
        return array('offset' => $offset, 'done' => $done);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param array<int, string> $files
     * @return string
     */
    private static function sftp_delete($settings, $backup_id, $files) {
        $sftp = self::sftp_connect($settings);
        if (is_string($sftp)) {
            return $sftp;
        }
        foreach (array(self::COLLECTION, self::COLLECTION_PREVIOUS) as $folder) {
            foreach ($files as $filename) {
                ssh2_sftp_unlink($sftp, self::sftp_remote_path($settings, $backup_id, $filename, $folder));
            }
            ssh2_sftp_rmdir($sftp, self::sftp_remote_path($settings, $backup_id, '', $folder));
        }
        return '';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $key
     * @param string $query
     * @return string
     */
    private static function s3_url($settings, $key, $query) {
        $bucket = (string) $settings['s3_bucket'];
        $region = (string) $settings['s3_region'];
        if ($region === '') {
            $region = 'us-east-1';
        }
        $endpoint = trim((string) $settings['s3_endpoint']);
        $key = ltrim($key, '/');
        if ($endpoint !== '') {
            if (strpos($endpoint, 'http://') !== 0 && strpos($endpoint, 'https://') !== 0) {
                $endpoint = 'https://' . $endpoint;
            }
            if (strpos($endpoint, 'http://') === 0 && empty($settings['s3_allow_http'])) {
                return '';
            }
            $url = rtrim($endpoint, '/') . '/' . $bucket . '/' . $key;
        } else {
            $url = 'https://' . $bucket . '.s3.' . $region . '.amazonaws.com/' . $key;
        }
        if ($query !== '') {
            $url .= '?' . $query;
        }
        return $url;
    }

    /**
     * @param string $etag
     * @return string
     */
    private static function s3_etag($etag) {
        $etag = trim($etag);
        if (!preg_match('/^"?[A-Fa-f0-9-]+"?$/', $etag)) {
            return '';
        }
        if ($etag !== '' && $etag[0] !== '"') {
            $etag = '"' . $etag . '"';
        }
        return $etag;
    }

    /**
     * @param string $url
     * @return bool
     */
    private static function drive_session_ok($url) {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || strtolower((string) $parts['scheme']) !== 'https' || empty($parts['host'])) {
            return false;
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        return $host === 'googleapis.com' || substr($host, -strlen('.googleapis.com')) === '.googleapis.com';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @return string
     */
    private static function s3_key($settings, $backup_id, $filename) {
        $prefix = trim((string) $settings['s3_prefix'], '/');
        $prefix = preg_replace('/[^A-Za-z0-9._\/-]/', '', $prefix);
        $key = $backup_id . '/' . $filename;
        if ($prefix !== '') {
            $key = $prefix . '/' . $key;
        }
        return $key;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function s3_extra_headers($settings) {
        $headers = array();
        if (!empty($settings['s3_sse'])) {
            $headers['x-amz-server-side-encryption'] = 'AES256';
        }
        if (!empty($settings['s3_ia'])) {
            $headers['x-amz-storage-class'] = 'STANDARD_IA';
        }
        return $headers;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $method
     * @param string $url
     * @param array<string, string> $headers
     * @param string $body
     * @return array<string, mixed>
     */
    private static function s3_request($settings, $method, $url, $headers, $body) {
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', (string) $settings['s3_bucket'])) {
            return array('error' => 'The S3 bucket name is not valid.');
        }
        if ($url === '') {
            return array('error' => 'The S3 endpoint must use HTTPS. Tick the local-test option only for a server on this network.');
        }
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);
        $scheme = is_string($scheme) ? strtolower($scheme) : '';
        if ($scheme !== 'https' && !($scheme === 'http' && !empty($settings['s3_allow_http']))) {
            return array('error' => 'The S3 endpoint must use HTTPS.');
        }
        $hash = hash('sha256', $body);
        $signed = vault_warp_s3_sign(
            $method,
            $url,
            $headers,
            $hash,
            (string) $settings['s3_region'] === '' ? 'us-east-1' : (string) $settings['s3_region'],
            (string) $settings['s3_key'],
            (string) $settings['s3_secret'],
            gmdate('Ymd\THis\Z')
        );
        $response = wp_remote_request($url, array(
            'method' => $method,
            'headers' => $signed,
            'body' => $body,
            'redirection' => 0, 'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $raw = (string) wp_remote_retrieve_body($response);
        if ($code >= 300) {
            $snippet = trim(wp_strip_all_tags($raw));
            if (strlen($snippet) > 300) {
                $snippet = substr($snippet, 0, 300);
            }
            return array('error' => 'S3 returned HTTP ' . $code . ($snippet !== '' ? ': ' . $snippet : ''));
        }
        return array(
            'code' => $code,
            'body' => $raw,
            'etag' => trim((string) wp_remote_retrieve_header($response, 'etag')),
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function s3_upload($settings, $backup_id, $filename, $local, $state) {
        $size = filesize($local);
        $key = self::s3_key($settings, $backup_id, $filename);
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $upload_id = isset($state['upload_id']) ? (string) $state['upload_id'] : '';
        $parts = isset($state['parts']) && is_array($state['parts']) ? $state['parts'] : array();
        if ($size <= self::CHUNK && $upload_id === '') {
            $body = file_get_contents($local);
            if ($body === false) {
                return array('error' => 'Could not read ' . $filename);
            }
            $result = self::s3_request($settings, 'PUT', self::s3_url($settings, $key, ''), self::s3_extra_headers($settings), $body);
            if (!empty($result['error'])) {
                return $result;
            }
            return array('done' => true, 'offset' => $size);
        }
        if ($upload_id === '') {
            $headers = self::s3_extra_headers($settings);
            $result = self::s3_request($settings, 'POST', self::s3_url($settings, $key, 'uploads'), $headers, '');
            if (!empty($result['error'])) {
                return $result;
            }
            if (!preg_match('/<UploadId>([^<]+)<\/UploadId>/', $result['body'], $match)) {
                return array('error' => 'S3 did not return an upload id.');
            }
            return array('upload_id' => $match[1], 'offset' => 0, 'parts' => array(), 'done' => false);
        }
        if ($offset < $size) {
            $length = (int) min(self::CHUNK, $size - $offset);
            $body = file_get_contents($local, false, null, $offset, $length);
            if ($body === false) {
                return array('error' => 'Could not read a piece of ' . $filename);
            }
            $part_number = count($parts) + 1;
            $result = self::s3_request(
                $settings,
                'PUT',
                self::s3_url($settings, $key, 'partNumber=' . $part_number . '&uploadId=' . rawurlencode($upload_id)),
                array(),
                $body
            );
            if (!empty($result['error'])) {
                return $result;
            }
            $parts[] = array('n' => $part_number, 'etag' => $result['etag']);
            return array(
                'upload_id' => $upload_id,
                'offset' => $offset + strlen($body),
                'parts' => $parts,
                'done' => false,
            );
        }
        $xml = "<CompleteMultipartUpload>";
        foreach ($parts as $part) {
            $etag = self::s3_etag(isset($part['etag']) ? (string) $part['etag'] : '');
            if ($etag === '') {
                return array('error' => 'S3 returned an ETag Vault Warp will not store.');
            }
            $xml .= '<Part><PartNumber>' . (int) $part['n'] . '</PartNumber><ETag>' . $etag . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $result = self::s3_request(
            $settings,
            'POST',
            self::s3_url($settings, $key, 'uploadId=' . rawurlencode($upload_id)),
            array('content-type' => 'application/xml'),
            $xml
        );
        if (!empty($result['error'])) {
            return $result;
        }
        return array('done' => true, 'offset' => $size);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function s3_download($settings, $backup_id, $filename, $local, $state) {
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $key = self::s3_key($settings, $backup_id, $filename);
        $url = self::s3_url($settings, $key, '');
        $end = $offset + self::CHUNK - 1;
        $signed = vault_warp_s3_sign(
            'GET',
            $url,
            array('range' => 'bytes=' . $offset . '-' . $end),
            hash('sha256', ''),
            (string) $settings['s3_region'] === '' ? 'us-east-1' : (string) $settings['s3_region'],
            (string) $settings['s3_key'],
            (string) $settings['s3_secret'],
            gmdate('Ymd\THis\Z')
        );
        $response = wp_remote_request($url, array(
            'method' => 'GET',
            'headers' => $signed,
            'redirection' => 0, 'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'S3 download returned HTTP ' . $code);
        }
        $body = (string) wp_remote_retrieve_body($response);
        Vault_Warp_Paths::write_private($local, $body, $offset === 0 ? 0 : FILE_APPEND);
        $offset += strlen($body);
        return array('offset' => $offset, 'done' => self::download_done($code, $body, $offset, $response));
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param array<int, string> $files
     * @return string
     */
    private static function s3_delete($settings, $backup_id, $files) {
        foreach ($files as $filename) {
            $url = self::s3_url($settings, self::s3_key($settings, $backup_id, $filename), '');
            $result = self::s3_request($settings, 'DELETE', $url, array(), '');
            if (!empty($result['error']) && strpos($result['error'], '404') === false) {
                return $result['error'];
            }
        }
        return '';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $provider
     * @return string|array<string, mixed>
     */
    private static function access_token($settings, $provider) {
        $cached = get_transient('vault_warp_tok_' . $provider);
        if (is_string($cached) && Vault_Warp_Options::is_sealed($cached)) {
            $cached = Vault_Warp_Options::unseal_text($cached, 'oauth.' . $provider);
        }
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        if ($provider === 'gdrive') {
            $body = array(
                'client_id' => $settings['gd_client_id'],
                'client_secret' => $settings['gd_client_secret'],
                'refresh_token' => $settings['gd_refresh'],
                'grant_type' => 'refresh_token',
            );
            $url = 'https://oauth2.googleapis.com/token';
        } else {
            $body = array(
                'client_id' => $settings['dbx_key'],
                'client_secret' => $settings['dbx_secret'],
                'refresh_token' => $settings['dbx_refresh'],
                'grant_type' => 'refresh_token',
            );
            $url = 'https://api.dropboxapi.com/oauth2/token';
        }
        $response = wp_remote_post($url, array('body' => $body, 'redirection' => 0, 'timeout' => 30));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if (empty($data['access_token'])) {
            return array('error' => $provider === 'gdrive' ? 'Google Drive refused the refresh token.' : 'Dropbox refused the refresh token.');
        }
        set_transient('vault_warp_tok_' . $provider, Vault_Warp_Options::seal_text((string) $data['access_token'], 'oauth.' . $provider), 45 * MINUTE_IN_SECONDS);
        return $data['access_token'];
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function gdrive_upload($settings, $backup_id, $filename, $local, $state) {
        $token = self::access_token($settings, 'gdrive');
        if (is_array($token)) {
            return $token;
        }
        $size = filesize($local);
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $session = isset($state['session']) ? (string) $state['session'] : '';
        if ($session === '') {
            $meta = array('name' => $backup_id . '--' . $filename);
            if ($settings['gd_folder'] !== '') {
                $meta['parents'] = array($settings['gd_folder']);
            }
            $response = wp_remote_post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable', array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json; charset=UTF-8',
                    'X-Upload-Content-Type' => 'application/octet-stream',
                    'X-Upload-Content-Length' => (string) $size,
                ),
                'body' => wp_json_encode($meta),
                'redirection' => 0, 'timeout' => 60,
            ));
            if (is_wp_error($response)) {
                return array('error' => $response->get_error_message());
            }
            $session = (string) wp_remote_retrieve_header($response, 'location');
            if (!self::drive_session_ok($session)) {
                return array('error' => 'Google Drive returned an upload address Vault Warp will not use.');
            }
            return array('session' => $session, 'offset' => 0, 'done' => false);
        }
        if (!self::drive_session_ok($session)) {
            return array('error' => 'Google Drive returned an upload address Vault Warp will not use.');
        }
        $length = (int) min(self::CHUNK, $size - $offset);
        if ($length < 1) {
            return array('done' => true, 'offset' => $offset, 'file_id' => isset($state['file_id']) ? $state['file_id'] : '');
        }
        $body = file_get_contents($local, false, null, $offset, $length);
        $end = $offset + strlen($body) - 1;
        $response = wp_remote_request($session, array(
            'method' => 'PUT',
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Length' => (string) strlen($body),
                'Content-Range' => 'bytes ' . $offset . '-' . $end . '/' . $size,
            ),
            'body' => $body,
            'redirection' => 0, 'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $offset += strlen($body);
        if ($code === 200 || $code === 201) {
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            $file_id = is_array($data) && isset($data['id']) ? $data['id'] : '';
            return array('done' => true, 'offset' => $offset, 'file_id' => $file_id, 'session' => $session);
        }
        if ($code === 308 || ($code >= 200 && $code < 300)) {
            return array('session' => $session, 'offset' => $offset, 'done' => $offset >= $size);
        }
        return array('error' => 'Google Drive upload returned HTTP ' . $code);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $file_id
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function gdrive_download($settings, $file_id, $local, $state) {
        if ($file_id === '') {
            return array('error' => 'This backup has no Google Drive file id.');
        }
        $token = self::access_token($settings, 'gdrive');
        if (is_array($token)) {
            return $token;
        }
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $end = $offset + self::CHUNK - 1;
        $response = wp_remote_get('https://www.googleapis.com/drive/v3/files/' . rawurlencode($file_id) . '?alt=media', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Range' => 'bytes=' . $offset . '-' . $end,
            ),
            'redirection' => 0, 'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'Google Drive download returned HTTP ' . $code);
        }
        $body = (string) wp_remote_retrieve_body($response);
        Vault_Warp_Paths::write_private($local, $body, $offset === 0 ? 0 : FILE_APPEND);
        $offset += strlen($body);
        return array('offset' => $offset, 'done' => self::download_done($code, $body, $offset, $response));
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, string> $remote_meta
     * @return string
     */
    private static function gdrive_delete($settings, $remote_meta) {
        $token = self::access_token($settings, 'gdrive');
        if (is_array($token)) {
            return $token['error'];
        }
        foreach ($remote_meta as $file_id) {
            if ($file_id === '') {
                continue;
            }
            wp_remote_request('https://www.googleapis.com/drive/v3/files/' . rawurlencode($file_id), array(
                'method' => 'DELETE',
                'headers' => array('Authorization' => 'Bearer ' . $token),
                'redirection' => 0, 'timeout' => 30,
            ));
        }
        return '';
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @return string
     */
    private static function dropbox_path($settings, $backup_id, $filename) {
        $folder = trim((string) $settings['dbx_folder']);
        if ($folder === '') {
            $folder = '/Vault Warp';
        }
        if ($folder[0] !== '/') {
            $folder = '/' . $folder;
        }
        return rtrim($folder, '/') . '/' . $backup_id . '/' . $filename;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function dropbox_upload($settings, $backup_id, $filename, $local, $state) {
        $token = self::access_token($settings, 'dropbox');
        if (is_array($token)) {
            return $token;
        }
        $size = filesize($local);
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $session = isset($state['session']) ? (string) $state['session'] : '';
        $path = self::dropbox_path($settings, $backup_id, $filename);
        $length = (int) min(self::CHUNK, $size - $offset);
        $body = $length > 0 ? file_get_contents($local, false, null, $offset, $length) : '';
        if ($session === '' && $size <= self::CHUNK) {
            $response = wp_remote_post('https://content.dropboxapi.com/2/files/upload', array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/octet-stream',
                    'Dropbox-API-Arg' => wp_json_encode(array('path' => $path, 'mode' => 'overwrite')),
                ),
                'body' => $body,
                'redirection' => 0, 'timeout' => 120,
            ));
            return self::dropbox_result($response, $offset + strlen((string) $body), true, '');
        }
        if ($session === '') {
            $response = wp_remote_post('https://content.dropboxapi.com/2/files/upload_session/start', array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/octet-stream',
                    'Dropbox-API-Arg' => wp_json_encode(array('close' => false)),
                ),
                'body' => $body,
                'redirection' => 0, 'timeout' => 120,
            ));
            if (is_wp_error($response)) {
                return array('error' => $response->get_error_message());
            }
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if (empty($data['session_id'])) {
                return array('error' => 'Dropbox did not start an upload session.');
            }
            return array('session' => $data['session_id'], 'offset' => strlen((string) $body), 'done' => false);
        }
        $finish = ($offset + strlen((string) $body)) >= $size;
        $endpoint = $finish ? 'https://content.dropboxapi.com/2/files/upload_session/finish' : 'https://content.dropboxapi.com/2/files/upload_session/append_v2';
        $arg = array('cursor' => array('session_id' => $session, 'offset' => $offset));
        if ($finish) {
            $arg['commit'] = array('path' => $path, 'mode' => 'overwrite');
        } else {
            $arg['close'] = false;
        }
        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/octet-stream',
                'Dropbox-API-Arg' => wp_json_encode($arg),
            ),
            'body' => $body,
            'redirection' => 0, 'timeout' => 120,
        ));
        return self::dropbox_result($response, $offset + strlen((string) $body), $finish, $session);
    }

    /**
     * @param array<string, mixed>|WP_Error $response
     * @param int $offset
     * @param bool $done
     * @param string $session
     * @return array<string, mixed>
     */
    private static function dropbox_result($response, $offset, $done, $session) {
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'Dropbox returned HTTP ' . $code);
        }
        return array('offset' => $offset, 'done' => $done, 'session' => $session);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function dropbox_download($settings, $backup_id, $filename, $local, $state) {
        $token = self::access_token($settings, 'dropbox');
        if (is_array($token)) {
            return $token;
        }
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $end = $offset + self::CHUNK - 1;
        $response = wp_remote_post('https://content.dropboxapi.com/2/files/download', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Dropbox-API-Arg' => wp_json_encode(array('path' => self::dropbox_path($settings, $backup_id, $filename))),
                'Range' => 'bytes=' . $offset . '-' . $end,
            ),
            'redirection' => 0, 'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'Dropbox download returned HTTP ' . $code);
        }
        $body = (string) wp_remote_retrieve_body($response);
        Vault_Warp_Paths::write_private($local, $body, $offset === 0 ? 0 : FILE_APPEND);
        $offset += strlen($body);
        return array('offset' => $offset, 'done' => self::download_done($code, $body, $offset, $response));
    }

    /**
     * @param int $code
     * @param string $body
     * @param int $offset
     * @param array<string, mixed> $response
     * @return bool
     */
    private static function download_done($code, $body, $offset, $response) {
        if ($code === 200 || $body === '') {
            return true;
        }
        $range = (string) wp_remote_retrieve_header($response, 'content-range');
        if (preg_match('/\/(\d+)\s*$/', $range, $match) && $offset >= (int) $match[1]) {
            return true;
        }
        return strlen($body) < self::CHUNK;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @return string
     */
    private static function dropbox_delete($settings, $backup_id) {
        $token = self::access_token($settings, 'dropbox');
        if (is_array($token)) {
            return $token['error'];
        }
        $folder = self::dropbox_path($settings, $backup_id, '');
        $folder = rtrim($folder, '/');
        wp_remote_post('https://api.dropboxapi.com/2/files/delete_v2', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode(array('path' => $folder)),
            'redirection' => 0, 'timeout' => 30,
        ));
        return '';
    }

    /**
     * Check that a remote accepts the saved login. Returns an error string or an ok message.
     *
     * @param string $dest
     * @param array<string, mixed> $settings
     * @param string $probe connect, or files to write, read, and delete one file
     * @return array<string, mixed>
     */
    public static function test($dest, $settings, $probe = 'connect') {
        $connected = self::test_connect($dest, $settings);
        if ($probe !== 'files' || !empty($connected['error'])) {
            return $connected;
        }
        $round = self::test_roundtrip($dest, $settings);
        if (!empty($round['error'])) {
            return $round;
        }
        $round['ok'] = $connected['ok'] . ' ' . $round['ok'];
        return $round;
    }

    /**
     * @param string $dest
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function test_connect($dest, $settings) {
        if ($dest === 'ftp') {
            $conn = self::ftp_connect($settings);
            if (is_string($conn)) {
                return array('error' => $conn);
            }
            $folder = trim((string) $settings['ftp_path'], '/');
            $folder_note = '';
            if ($folder !== '' && !@ftp_chdir($conn, '/' . $folder)) {
                $folder_note = ' Login worked. The folder you named is not there yet. Vault Warp creates it on the first backup.';
            }
            ftp_close($conn);
            return array('ok' => 'FTP login succeeded.' . $folder_note);
        }
        if ($dest === 'sftp') {
            $sftp = self::sftp_connect($settings);
            if (is_string($sftp)) {
                return array('error' => $sftp);
            }
            $folder = trim((string) $settings['sftp_path'], '/');
            $folder_note = '';
            if ($folder !== '' && !@is_dir(self::sftp_url($sftp, '/' . $folder))) {
                $folder_note = ' Login worked. The folder you named is not there yet. Vault Warp creates it on the first backup.';
            } elseif ($folder !== '') {
                $folder_note = ' The folder is there.';
            }
            return array('ok' => 'SFTP login succeeded.' . $folder_note);
        }
        if ($dest === 's3') {
            $url = self::s3_url($settings, '', 'list-type=2&max-keys=1');
            $result = self::s3_request($settings, 'GET', $url, array(), '');
            if (!empty($result['error'])) {
                return array('error' => $result['error']);
            }
            return array('ok' => 'The bucket accepted the S3 credentials.');
        }
        if ($dest === 'gdrive') {
            $token = self::access_token($settings, 'gdrive');
            if (is_array($token)) {
                return $token;
            }
            $response = wp_remote_get('https://www.googleapis.com/drive/v3/about?fields=user', array(
                'headers' => array('Authorization' => 'Bearer ' . $token),
                'redirection' => 0, 'timeout' => 30,
            ));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) >= 300) {
                return array('error' => 'Google Drive refused the saved token.');
            }
            return array('ok' => 'Google Drive accepted the token.');
        }
        if ($dest === 'dropbox') {
            $token = self::access_token($settings, 'dropbox');
            if (is_array($token)) {
                return $token;
            }
            $response = wp_remote_post('https://api.dropboxapi.com/2/users/get_current_account', array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                ),
                'body' => 'null',
                'redirection' => 0, 'timeout' => 30,
            ));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) >= 300) {
                return array('error' => 'Dropbox refused the saved token.');
            }
            return array('ok' => 'Dropbox accepted the token.');
        }
        return array('error' => 'Choose a remote storage method first.');
    }

    /**
     * Write one small file, read it back, then delete it.
     *
     * @param string $dest
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function test_roundtrip($dest, $settings) {
        $id = 'hf-write-test';
        $name = 'vault-warp-write-test.txt';
        $body = 'vault warp write test ' . gmdate('c');
        $path = self::test_display_path($dest, $settings, $id, $name);
        $service = self::service_label($dest);
        $local = wp_tempnam('vault-warp-write-test');
        $read = wp_tempnam('vault-warp-write-read');
        if (!$local || !$read) {
            return array('error' => 'Could not create a temporary file for the test.');
        }
        Vault_Warp_Paths::write_private($local, $body);
        $state = array('offset' => 0);
        $sent = array('done' => false);
        $guard = 0;
        do {
            $sent = self::upload_chunk($dest, $settings, $id, $name, $local, $state);
            if (!empty($sent['error'])) {
                @unlink($local);
                @unlink($read);
                return array('error' => $sent['error']);
            }
            $state = array_merge($state, $sent);
            $guard++;
        } while (empty($sent['done']) && $guard < 6);
        if (empty($sent['done'])) {
            @unlink($local);
            @unlink($read);
            return array('error' => 'The test file did not finish uploading.');
        }
        $meta = array();
        if (!empty($sent['file_id'])) {
            $meta[$name] = $sent['file_id'];
        }
        $got = self::download_chunk($dest, $settings, $id, $name, $read, array('offset' => 0), $meta);
        $read_body = is_file($read) ? (string) file_get_contents($read) : '';
        if (!empty($got['error']) || $read_body !== $body) {
            self::delete_remote($dest, $settings, $id, array($name), $meta);
            @unlink($local);
            @unlink($read);
            $detail = !empty($got['error']) ? $got['error'] : 'The file that came back did not match.';
            return array('error' => 'The test file was sent, but it could not be read back. ' . $detail);
        }
        $deleted = self::delete_remote($dest, $settings, $id, array($name), $meta);
        @unlink($read);
        $again = self::download_chunk($dest, $settings, $id, $name, $read, array('offset' => 0), $meta);
        $left = is_file($read) ? (string) file_get_contents($read) : '';
        @unlink($local);
        @unlink($read);
        if ($deleted !== '' || $left === $body) {
            return array(
                'ok' => 'Wrote the test file and read it back. The test file could not be deleted because the ' . $service . ' user is not allowed to delete files on that server. The file is still at ' . $path . '.',
                'warning' => 1,
                'can_delete' => 0,
                'path' => $path,
            );
        }
        return array(
            'ok' => 'Wrote the test file, read it back, and deleted it.',
            'can_delete' => 1,
            'path' => '',
        );
    }

    /**
     * @param string $dest
     * @return string
     */
    private static function service_label($dest) {
        $labels = array(
            'ftp' => 'FTP',
            'sftp' => 'SFTP',
            's3' => 'S3',
            'gdrive' => 'Google Drive',
            'dropbox' => 'Dropbox',
        );
        return isset($labels[$dest]) ? $labels[$dest] : 'remote';
    }

    /**
     * @param string $dest
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @return string
     */
    private static function test_display_path($dest, $settings, $backup_id, $filename) {
        if ($dest === 'ftp') {
            return 'ftp://' . $settings['ftp_host'] . self::ftp_remote_path($settings, $backup_id, $filename);
        }
        if ($dest === 'sftp') {
            return 'sftp://' . $settings['sftp_host'] . self::sftp_remote_path($settings, $backup_id, $filename);
        }
        if ($dest === 's3') {
            return 's3://' . $settings['s3_bucket'] . '/' . self::s3_key($settings, $backup_id, $filename);
        }
        if ($dest === 'gdrive') {
            $folder = $settings['gd_folder'] !== '' ? $settings['gd_folder'] . '/' : '';
            return 'Google Drive ' . $folder . $backup_id . '--' . $filename;
        }
        if ($dest === 'dropbox') {
            return 'dropbox:' . self::dropbox_path($settings, $backup_id, $filename);
        }
        return $filename;
    }

    /**
     * @param array<string, mixed> $settings
     * @return FTP\Connection|resource|string
     */
    private static function ftp_connect($settings) {
        if (!function_exists('ftp_connect')) {
            return 'This server PHP has no ftp extension, so FTP cannot run.';
        }
        $port = (int) $settings['ftp_port'];
        if ($port < 1) {
            $port = 21;
        }
        if (!empty($settings['ftp_tls'])) {
            if (!function_exists('ftp_ssl_connect')) {
                return 'This server PHP cannot make an FTPS connection.';
            }
            $conn = @ftp_ssl_connect((string) $settings['ftp_host'], $port, 20);
        } else {
            $conn = @ftp_connect((string) $settings['ftp_host'], $port, 20);
        }
        if (!$conn) {
            return 'FTP could not open port ' . $port . ' on that host.';
        }
        if (!@ftp_login($conn, (string) $settings['ftp_user'], (string) $settings['ftp_pass'])) {
            ftp_close($conn);
            return 'FTP rejected the user or password.';
        }
        ftp_pasv($conn, true);
        return $conn;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @return string
     */
    private static function ftp_remote_path($settings, $backup_id, $filename, $folder = self::COLLECTION) {
        $base = trim((string) $settings['ftp_path'], '/');
        $path = '/' . ($base === '' ? '' : $base . '/') . $folder . '/' . $backup_id;
        if ($filename !== '') {
            $path .= '/' . $filename;
        }
        return $path;
    }

    /**
     * @param FTP\Connection|resource $conn
     * @param string $dir
     * @return bool
     */
    private static function ftp_ensure_dir($conn, $dir) {
        $dir = trim($dir, '/');
        if ($dir === '') {
            return true;
        }
        $built = '';
        foreach (explode('/', $dir) as $part) {
            if ($part === '') {
                continue;
            }
            $built .= '/' . $part;
            if (@ftp_chdir($conn, $built)) {
                continue;
            }
            if (!@ftp_mkdir($conn, $built)) {
                return false;
            }
        }
        @ftp_chdir($conn, '/');
        return true;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function ftp_upload($settings, $backup_id, $filename, $local, $state) {
        $conn = self::ftp_connect($settings);
        if (is_string($conn)) {
            return array('error' => $conn);
        }
        $remote_dir = self::ftp_remote_path($settings, $backup_id, '');
        if (!self::ftp_ensure_dir($conn, $remote_dir)) {
            ftp_close($conn);
            return array('error' => 'FTP could not create the backup folder.');
        }
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $remote = self::ftp_remote_path($settings, $backup_id, $filename);
        $result = @ftp_nb_put($conn, $remote, $local, FTP_BINARY, $offset);
        $deadline = time() + 12;
        while ($result === FTP_MOREDATA && time() < $deadline) {
            $result = ftp_nb_continue($conn);
        }
        $size = @ftp_size($conn, $remote);
        ftp_close($conn);
        if ($result === FTP_FAILED) {
            return array('error' => 'FTP could not write ' . $filename);
        }
        $sent = $size > 0 ? (int) $size : $offset;
        return array('offset' => $sent, 'done' => $result === FTP_FINISHED || $sent >= filesize($local));
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param string $filename
     * @param string $local
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function ftp_download($settings, $backup_id, $filename, $local, $state) {
        $conn = self::ftp_connect($settings);
        if (is_string($conn)) {
            return array('error' => $conn);
        }
        $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
        $remote = self::ftp_remote_path($settings, $backup_id, $filename);
        if (@ftp_size($conn, $remote) < 0) {
            $previous = self::ftp_remote_path($settings, $backup_id, $filename, self::COLLECTION_PREVIOUS);
            if (@ftp_size($conn, $previous) >= 0) {
                $remote = $previous;
            }
        }
        $out = fopen($local, $offset === 0 ? 'wb' : 'ab');
        if (!$out) {
            ftp_close($conn);
            return array('error' => 'Could not write ' . $filename);
        }
        $result = @ftp_nb_fget($conn, $out, $remote, FTP_BINARY, $offset);
        $deadline = time() + 12;
        while ($result === FTP_MOREDATA && time() < $deadline) {
            $result = ftp_nb_continue($conn);
        }
        fclose($out);
        Vault_Warp_Paths::private_file($local);
        ftp_close($conn);
        if ($result === FTP_FAILED) {
            return array('error' => 'FTP could not read ' . $filename);
        }
        $sent = filesize($local);
        return array('offset' => $sent, 'done' => $result === FTP_FINISHED);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $backup_id
     * @param array<int, string> $files
     * @return string
     */
    private static function ftp_delete($settings, $backup_id, $files) {
        $conn = self::ftp_connect($settings);
        if (is_string($conn)) {
            return $conn;
        }
        foreach (array(self::COLLECTION, self::COLLECTION_PREVIOUS) as $folder) {
            foreach ($files as $filename) {
                $path = self::ftp_remote_path($settings, $backup_id, $filename, $folder);
                if (@ftp_delete($conn, $path)) {
                    continue;
                }
                $size = @ftp_size($conn, $path);
                if ($size >= 0) {
                    ftp_close($conn);
                    return 'FTP could not delete ' . $path . '. This FTP user is not allowed to delete files.';
                }
            }
            @ftp_rmdir($conn, self::ftp_remote_path($settings, $backup_id, '', $folder));
        }
        ftp_close($conn);
        return '';
    }
}
