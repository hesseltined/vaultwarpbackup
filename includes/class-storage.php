<?php
/**
 * Purpose: Send and fetch backup files over SFTP, S3, Google Drive, and Dropbox.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_Storage {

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
    public static function sftp_remote_path($settings, $backup_id, $filename) {
        $base = trim((string) $settings['sftp_path'], '/');
        $path = ($base === '' ? '' : '/' . $base) . '/holdfast/' . $backup_id;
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
        $out = fopen($remote, $offset === 0 ? 'wb' : 'ab');
        $in = fopen($local, 'rb');
        if (!$out || !$in) {
            return array('error' => 'Could not open the SFTP file ' . $filename);
        }
        fseek($in, $offset);
        $buf = fread($in, self::CHUNK);
        if ($buf === false) {
            fclose($in);
            fclose($out);
            return array('error' => 'Could not read ' . $filename);
        }
        if ($buf !== '') {
            fwrite($out, $buf);
        }
        $offset += strlen($buf);
        fclose($in);
        fclose($out);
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
        $remote = self::sftp_url($sftp, self::sftp_remote_path($settings, $backup_id, $filename));
        $in = fopen($remote, 'rb');
        $out = fopen($local, $offset === 0 ? 'wb' : 'ab');
        if (!$in || !$out) {
            return array('error' => 'Could not download ' . $filename . ' over SFTP.');
        }
        fseek($in, $offset);
        $buf = fread($in, self::CHUNK);
        if ($buf === false) {
            fclose($in);
            fclose($out);
            return array('error' => 'SFTP read failed for ' . $filename);
        }
        if ($buf !== '') {
            fwrite($out, $buf);
        }
        $offset += strlen($buf);
        $stat = fstat($in);
        fclose($in);
        fclose($out);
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
        foreach ($files as $filename) {
            ssh2_sftp_unlink($sftp, self::sftp_remote_path($settings, $backup_id, $filename));
        }
        ssh2_sftp_rmdir($sftp, self::sftp_remote_path($settings, $backup_id, ''));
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
        $hash = hash('sha256', $body);
        $signed = holdfast_s3_sign(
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
            'timeout' => 120,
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
            $etag = $part['etag'];
            if ($etag !== '' && $etag[0] !== '"') {
                $etag = '"' . $etag . '"';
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
        $signed = holdfast_s3_sign(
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
            'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'S3 download returned HTTP ' . $code);
        }
        $body = (string) wp_remote_retrieve_body($response);
        file_put_contents($local, $body, $offset === 0 ? 0 : FILE_APPEND);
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
        $cached = get_transient('holdfast_tok_' . $provider);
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
        $response = wp_remote_post($url, array('body' => $body, 'timeout' => 30));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if (empty($data['access_token'])) {
            return array('error' => $provider === 'gdrive' ? 'Google Drive refused the refresh token.' : 'Dropbox refused the refresh token.');
        }
        set_transient('holdfast_tok_' . $provider, $data['access_token'], 45 * MINUTE_IN_SECONDS);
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
                'timeout' => 60,
            ));
            if (is_wp_error($response)) {
                return array('error' => $response->get_error_message());
            }
            $session = (string) wp_remote_retrieve_header($response, 'location');
            if ($session === '') {
                return array('error' => 'Google Drive did not start an upload.');
            }
            return array('session' => $session, 'offset' => 0, 'done' => false);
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
            'timeout' => 120,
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
            'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'Google Drive download returned HTTP ' . $code);
        }
        $body = (string) wp_remote_retrieve_body($response);
        file_put_contents($local, $body, $offset === 0 ? 0 : FILE_APPEND);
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
                'timeout' => 30,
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
            $folder = '/Holdfast';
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
                'timeout' => 120,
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
                'timeout' => 120,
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
            'timeout' => 120,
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
            'timeout' => 120,
        ));
        if (is_wp_error($response)) {
            return array('error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300) {
            return array('error' => 'Dropbox download returned HTTP ' . $code);
        }
        $body = (string) wp_remote_retrieve_body($response);
        file_put_contents($local, $body, $offset === 0 ? 0 : FILE_APPEND);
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
            'timeout' => 30,
        ));
        return '';
    }
}
