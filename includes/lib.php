<?php
/**
 * Purpose: Pure helpers for URL replace, archive encryption, retention, SQL splitting, and S3 signing.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pairs of strings to swap, including the JSON-escaped slash form.
 *
 * @param string $from
 * @param string $to
 * @return array<int, array{0:string,1:string}>
 */
function holdfast_replace_pairs($from, $to) {
    $pairs = array(array($from, $to));
    $esc_from = str_replace('/', '\\/', $from);
    $esc_to = str_replace('/', '\\/', $to);
    if ($esc_from !== $from) {
        $pairs[] = array($esc_from, $esc_to);
    }
    return $pairs;
}

/**
 * Apply replacements to a string that may contain PHP serialized values.
 * Length prefixes are rewritten. Objects are not unserialized.
 *
 * @param string $text
 * @param string $from
 * @param string $to
 * @return string
 */
function holdfast_replace_text($text, $from, $to) {
    if (!is_string($text) || $from === '' || $from === $to) {
        return $text;
    }
    if (strpos($text, $from) === false && strpos($text, str_replace('/', '\\/', $from)) === false) {
        return $text;
    }
    return holdfast_replace_walk($text, holdfast_replace_pairs($from, $to));
}

/**
 * @param string $text
 * @param array<int, array{0:string,1:string}> $pairs
 * @return string
 */
function holdfast_replace_walk($text, $pairs) {
    $out = '';
    $span = '';
    $len = strlen($text);
    $i = 0;
    while ($i < $len) {
        if ($text[$i] === 's' && preg_match('/\Gs:(\d+):"/', $text, $match, 0, $i)) {
            $size = (int) $match[1];
            $start = $i + strlen($match[0]);
            $end = $start + $size;
            if ($end + 1 < $len && $text[$end] === '"' && $text[$end + 1] === ';') {
                if ($span !== '') {
                    $out .= holdfast_apply_pairs($span, $pairs);
                    $span = '';
                }
                $payload = holdfast_replace_walk(substr($text, $start, $size), $pairs);
                $out .= 's:' . strlen($payload) . ':"' . $payload . '";';
                $i = $end + 2;
                continue;
            }
        }
        $span .= $text[$i];
        $i++;
    }
    if ($span !== '') {
        $out .= holdfast_apply_pairs($span, $pairs);
    }
    return $out;
}

/**
 * @param string $text
 * @param array<int, array{0:string,1:string}> $pairs
 * @return string
 */
function holdfast_apply_pairs($text, $pairs) {
    foreach ($pairs as $pair) {
        if ($pair[0] !== '' && strpos($text, $pair[0]) !== false) {
            $text = str_replace($pair[0], $pair[1], $text);
        }
    }
    return $text;
}

/**
 * Encrypt a file with AES-256-GCM. The passphrase is stretched with PBKDF2.
 *
 * @param string $source
 * @param string $dest
 * @param string $passphrase
 * @return true|string True, or an error string.
 */
function holdfast_encrypt_file($source, $dest, $passphrase) {
    if (!function_exists('openssl_encrypt')) {
        return 'PHP openssl is not available, so the database archive cannot be encrypted.';
    }
    if ($passphrase === '') {
        return 'Set a passphrase before encrypting the database archive.';
    }
    $in = fopen($source, 'rb');
    $out = fopen($dest, 'wb');
    if (!$in || !$out) {
        return 'Could not open the database archive for encryption.';
    }
    $salt = random_bytes(16);
    $key = hash_pbkdf2('sha256', $passphrase, $salt, 120000, 32, true);
    fwrite($out, "HFENC1\n");
    fwrite($out, $salt);
    fwrite($out, pack('N', 1048576));
    while (!feof($in)) {
        $plain = fread($in, 1048576);
        if ($plain === '' || $plain === false) {
            break;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false || strlen($tag) !== 16) {
            fclose($in);
            fclose($out);
            return 'Encryption failed while writing the database archive.';
        }
        fwrite($out, $iv);
        fwrite($out, pack('N', strlen($cipher)));
        fwrite($out, $cipher);
        fwrite($out, $tag);
    }
    fclose($in);
    fclose($out);
    return true;
}

/**
 * @param string $source
 * @param string $dest
 * @param string $passphrase
 * @return true|string
 */
function holdfast_decrypt_file($source, $dest, $passphrase) {
    if (!function_exists('openssl_decrypt')) {
        return 'PHP openssl is not available, so this archive cannot be decrypted.';
    }
    $in = fopen($source, 'rb');
    $out = fopen($dest, 'wb');
    if (!$in || !$out) {
        return 'Could not open the encrypted archive.';
    }
    $magic = fread($in, 7);
    if ($magic !== "HFENC1\n") {
        fclose($in);
        fclose($out);
        return 'This file is not a Holdfast encrypted archive.';
    }
    $salt = fread($in, 16);
    $chunk_info = unpack('Nsize', fread($in, 4));
    $chunk_size = isset($chunk_info['size']) ? (int) $chunk_info['size'] : 0;
    if (strlen($salt) !== 16 || $chunk_size < 1 || $chunk_size > 8388608) {
        fclose($in);
        fclose($out);
        return 'The encrypted archive header is unreadable.';
    }
    $key = hash_pbkdf2('sha256', $passphrase, $salt, 120000, 32, true);
    while (!feof($in)) {
        $iv = fread($in, 12);
        if ($iv === '' || $iv === false) {
            break;
        }
        if (strlen($iv) !== 12) {
            fclose($in);
            fclose($out);
            return 'The encrypted archive ended early.';
        }
        $len_info = unpack('Nsize', fread($in, 4));
        $clen = isset($len_info['size']) ? (int) $len_info['size'] : 0;
        $cipher = $clen > 0 ? fread($in, $clen) : '';
        $tag = fread($in, 16);
        if (strlen($cipher) !== $clen || strlen($tag) !== 16) {
            fclose($in);
            fclose($out);
            return 'The encrypted archive is incomplete.';
        }
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            fclose($in);
            fclose($out);
            return 'The passphrase did not decrypt this archive.';
        }
        fwrite($out, $plain);
    }
    fclose($in);
    fclose($out);
    return true;
}

/**
 * Decide which backup ids to delete.
 * Kept incrementals keep their parent chain even if that exceeds the count.
 *
 * @param array<int, array<string, mixed>> $backups
 * @param array<string, mixed> $rules
 * @param int $now
 * @param array<int, string> $protected_ids
 * @return array<int, string>
 */
function holdfast_retention_plan($backups, $rules, $now, $protected_ids) {
    $by_id = array();
    foreach ($backups as $row) {
        if (!empty($row['id'])) {
            $by_id[$row['id']] = $row;
        }
    }
    $ordered = array_values($by_id);
    usort($ordered, 'holdfast_retention_sort');
    $keep = array();
    $mode = isset($rules['mode']) ? $rules['mode'] : 'count';
    if ($mode === 'age') {
        $daily = max(1, (int) $rules['daily_days']) * 86400;
        $weekly_span = max(0, (int) $rules['weekly_weeks']) * 7 * 86400;
        $week_kept = array();
        foreach ($ordered as $row) {
            $age = $now - (int) $row['time'];
            if ($age <= $daily) {
                $keep[$row['id']] = true;
                continue;
            }
            if ($age <= $daily + $weekly_span) {
                $week = gmdate('o-W', (int) $row['time']);
                if (!isset($week_kept[$week])) {
                    $week_kept[$week] = true;
                    $keep[$row['id']] = true;
                }
            }
        }
    } else {
        $count = max(1, (int) $rules['count']);
        $n = 0;
        foreach ($ordered as $row) {
            if ($n >= $count) {
                break;
            }
            $keep[$row['id']] = true;
            $n++;
        }
    }
    foreach (array_keys($keep) as $id) {
        $guard = 0;
        $cursor = $id;
        while ($cursor !== '' && isset($by_id[$cursor]) && $guard < 40) {
            $keep[$cursor] = true;
            $parent = isset($by_id[$cursor]['parent_id']) ? (string) $by_id[$cursor]['parent_id'] : '';
            if ($parent === '' || $parent === $cursor) {
                break;
            }
            $cursor = $parent;
            $guard++;
        }
    }
    foreach ($protected_ids as $id) {
        if ($id !== '') {
            $keep[$id] = true;
        }
    }
    $drop = array();
    foreach ($by_id as $id => $row) {
        if (!isset($keep[$id])) {
            $drop[] = $id;
        }
    }
    return $drop;
}

/**
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 * @return int
 */
function holdfast_retention_sort($a, $b) {
    $at = isset($a['time']) ? (int) $a['time'] : 0;
    $bt = isset($b['time']) ? (int) $b['time'] : 0;
    if ($at === $bt) {
        return 0;
    }
    return ($at > $bt) ? -1 : 1;
}

/**
 * Split the next complete SQL statement off a buffer.
 * Quotes and backslash escapes stay intact. Incomplete input returns null.
 *
 * @param string $buffer
 * @return array{0:?string,1:string}
 */
function holdfast_sql_next($buffer) {
    $len = strlen($buffer);
    $quote = '';
    $escape = false;
    for ($i = 0; $i < $len; $i++) {
        $ch = $buffer[$i];
        if ($escape) {
            $escape = false;
            continue;
        }
        if ($ch === '\\') {
            $escape = true;
            continue;
        }
        if ($quote !== '') {
            if ($ch === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($ch === "'" || $ch === '"') {
            $quote = $ch;
            continue;
        }
        if ($ch === ';') {
            $statement = trim(substr($buffer, 0, $i));
            $rest = substr($buffer, $i + 1);
            return array($statement === '' ? null : $statement, $rest);
        }
    }
    return array(null, $buffer);
}

/**
 * @param string $sql
 * @return bool
 */
function holdfast_sql_allowed($sql) {
    $sql = ltrim($sql);
    if ($sql === '' || strpos($sql, '--') === 0 || strpos($sql, '#') === 0) {
        return false;
    }
    return (bool) preg_match('/^(SET|DROP|CREATE|INSERT|LOCK|UNLOCK|ALTER)\b/i', $sql);
}

/**
 * Encode an S3 path without encoding the slashes.
 *
 * @param string $path
 * @return string
 */
function holdfast_s3_encode_path($path) {
    $parts = explode('/', $path);
    $out = array();
    foreach ($parts as $part) {
        $out[] = rawurlencode($part);
    }
    return implode('/', $out);
}

/**
 * Build signed headers for an S3 request. Returns header map including authorization.
 *
 * @param string $method
 * @param string $url
 * @param array<string, string> $headers
 * @param string $payload_hash
 * @param string $region
 * @param string $access_key
 * @param string $secret
 * @param string $amzdate
 * @return array<string, string>
 */
function holdfast_s3_sign($method, $url, $headers, $payload_hash, $region, $access_key, $secret, $amzdate) {
    $parts = parse_url($url);
    $host = isset($parts['host']) ? $parts['host'] : '';
    $path = isset($parts['path']) ? $parts['path'] : '/';
    $path = holdfast_s3_encode_path($path);
    $query_pairs = array();
    if (!empty($parts['query'])) {
        foreach (explode('&', $parts['query']) as $piece) {
            if ($piece === '') {
                continue;
            }
            $bits = explode('=', $piece, 2);
            $query_pairs[] = array(
                rawurlencode(rawurldecode($bits[0])),
                rawurlencode(isset($bits[1]) ? rawurldecode($bits[1]) : ''),
            );
        }
    }
    usort($query_pairs, 'holdfast_s3_query_sort');
    $canon_query = array();
    foreach ($query_pairs as $pair) {
        $canon_query[] = $pair[0] . '=' . $pair[1];
    }
    $headers['host'] = $host;
    $headers['x-amz-date'] = $amzdate;
    $headers['x-amz-content-sha256'] = $payload_hash;
    $lower = array();
    foreach ($headers as $name => $value) {
        $lower[strtolower($name)] = trim(preg_replace('/\s+/', ' ', (string) $value));
    }
    ksort($lower);
    $canon_headers = '';
    $signed = array();
    foreach ($lower as $name => $value) {
        $canon_headers .= $name . ':' . $value . "\n";
        $signed[] = $name;
    }
    $signed_headers = implode(';', $signed);
    $canonical = $method . "\n" . $path . "\n" . implode('&', $canon_query) . "\n" . $canon_headers . "\n" . $signed_headers . "\n" . $payload_hash;
    $datestamp = substr($amzdate, 0, 8);
    $scope = $datestamp . '/' . $region . '/s3/aws4_request';
    $string_to_sign = "AWS4-HMAC-SHA256\n" . $amzdate . "\n" . $scope . "\n" . hash('sha256', $canonical);
    $date_key = hash_hmac('sha256', $datestamp, 'AWS4' . $secret, true);
    $region_key = hash_hmac('sha256', $region, $date_key, true);
    $service_key = hash_hmac('sha256', 's3', $region_key, true);
    $signing_key = hash_hmac('sha256', 'aws4_request', $service_key, true);
    $signature = hash_hmac('sha256', $string_to_sign, $signing_key);
    $lower['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $access_key . '/' . $scope . ', SignedHeaders=' . $signed_headers . ', Signature=' . $signature;
    return $lower;
}

/**
 * @param array{0:string,1:string} $a
 * @param array{0:string,1:string} $b
 * @return int
 */
function holdfast_s3_query_sort($a, $b) {
    if ($a[0] === $b[0]) {
        return strcmp($a[1], $b[1]);
    }
    return strcmp($a[0], $b[0]);
}

/**
 * @param string $name
 * @return bool
 */
function holdfast_safe_filename($name) {
    return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}$/', $name);
}

/**
 * @param string $id
 * @return bool
 */
function holdfast_safe_id($id) {
    return (bool) preg_match('/^hf-[A-Za-z0-9-]{8,80}$/', $id);
}
