<?php
/**
 * Purpose: Pure helpers for URL replace, archive encryption, retention, SQL splitting, and S3 signing.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-12
 * Version: 1.4.19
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
function vault_warp_replace_pairs($from, $to) {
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
function vault_warp_replace_text($text, $from, $to) {
    if (!is_string($text) || $from === '' || $from === $to) {
        return $text;
    }
    if (strpos($text, $from) === false && strpos($text, str_replace('/', '\\/', $from)) === false) {
        return $text;
    }
    return vault_warp_replace_walk($text, vault_warp_replace_pairs($from, $to));
}

/**
 * @param string $text
 * @param array<int, array{0:string,1:string}> $pairs
 * @return string
 */
function vault_warp_replace_walk($text, $pairs) {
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
                    $out .= vault_warp_apply_pairs($span, $pairs);
                    $span = '';
                }
                $payload = vault_warp_replace_walk(substr($text, $start, $size), $pairs);
                $out .= 's:' . strlen($payload) . ':"' . $payload . '";';
                $i = $end + 2;
                continue;
            }
        }
        $span .= $text[$i];
        $i++;
    }
    if ($span !== '') {
        $out .= vault_warp_apply_pairs($span, $pairs);
    }
    return $out;
}

/**
 * @param string $text
 * @param array<int, array{0:string,1:string}> $pairs
 * @return string
 */
function vault_warp_apply_pairs($text, $pairs) {
    foreach ($pairs as $pair) {
        if ($pair[0] !== '' && strpos($text, $pair[0]) !== false) {
            $text = str_replace($pair[0], $pair[1], $text);
        }
    }
    return $text;
}

/**
 * Close one side of an encrypt or decrypt. A failed destination is deleted.
 *
 * @param resource|false $handle
 * @param string $path
 * @param bool $discard
 */
function vault_warp_private_end($handle, $path, $discard) {
    if (is_resource($handle)) {
        fclose($handle);
    }
    if (!is_string($path) || $path === '' || is_link($path)) {
        return;
    }
    if ($discard) {
        if (is_file($path)) {
            unlink($path);
        }
        return;
    }
    if (is_file($path)) {
        @chmod($path, 0600);
        clearstatcache(true, $path);
    }
}

/**
 * Uncompressed-byte cap for an uploaded bundle.
 * The smaller of the absolute cap and 50 times the zip size, with a 1 MiB floor
 * so a small real backup is not refused. A cap below 1 MiB is kept as given.
 *
 * @param int $zip_bytes
 * @param int $absolute
 * @return int
 */
function vault_warp_bundle_byte_cap($zip_bytes, $absolute) {
    $zip_bytes = max(0, (int) $zip_bytes);
    $absolute = (int) $absolute;
    if ($absolute < 1) {
        $absolute = 8589934592;
    }
    $ratio = $zip_bytes > 0 ? $zip_bytes * 50 : $absolute;
    $cap = $ratio < $absolute ? $ratio : $absolute;
    $floor = 1048576;
    if ($cap < $floor && $floor < $absolute) {
        $cap = $floor;
    }
    return $cap;
}

/**
 * Encrypt a file with AES-256-GCM. The passphrase is stretched with PBKDF2.
 *
 * @param string $source
 * @param string $dest
 * @param string $passphrase
 * @return true|string True, or an error string.
 */
/**
 * @param resource $out
 * @param string $key
 * @param string $header
 * @param int $index
 * @param string $plain
 * @param bool $final
 * @return bool
 */
function vault_warp_write_chunk($out, $key, $header, $index, $plain, $final) {
    $flag = $final ? chr(1) : chr(0);
    $iv = random_bytes(12);
    $tag = '';
    $aad = $header . pack('N', $index) . $flag;
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if ($cipher === false || strlen($tag) !== 16) {
        return false;
    }
    fwrite($out, $iv);
    fwrite($out, $flag);
    fwrite($out, pack('N', strlen($cipher)));
    fwrite($out, $cipher);
    fwrite($out, $tag);
    return true;
}

function vault_warp_encrypt_file($source, $dest, $passphrase) {
    if (!function_exists('openssl_encrypt')) {
        return 'PHP openssl is not available, so the database archive cannot be encrypted.';
    }
    if ($passphrase === '') {
        return 'Set a passphrase before encrypting the database archive.';
    }
    $in = fopen($source, 'rb');
    $out = fopen($dest, 'wb');
    if (!$in || !$out) {
        if (is_resource($in)) {
            fclose($in);
        }
        vault_warp_private_end($out, $dest, true);
        return 'Could not open the database archive for encryption.';
    }
    $chunk = 1048576;
    $key = '';
    $header = '';
    if (function_exists('sodium_crypto_pwhash')) {
        try {
            $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
            $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $stretched = sodium_crypto_pwhash(32, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            if (is_string($stretched) && strlen($stretched) === 32) {
                $key = $stretched;
                $header = "HFENC2\n" . chr(2) . pack('N', $ops) . pack('N', $mem) . $salt . pack('N', $chunk);
            }
        } catch (Exception $e) {
            $key = '';
        }
    }
    if ($key === '') {
        $salt = random_bytes(16);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, 600000, 32, true);
        $header = "HFENC2\n" . chr(1) . pack('N', 600000) . $salt . pack('N', $chunk);
    }
    fwrite($out, $header);
    $index = 0;
    $pending = null;
    while (!feof($in)) {
        $plain = fread($in, $chunk);
        if ($plain === '' || $plain === false) {
            break;
        }
        if ($pending !== null) {
            if (!vault_warp_write_chunk($out, $key, $header, $index, $pending, false)) {
                fclose($in);
                vault_warp_private_end($out, $dest, true);
                return 'Encryption failed while writing the database archive.';
            }
            $index++;
        }
        $pending = $plain;
    }
    if ($pending === null) {
        $pending = '';
    }
    if (!vault_warp_write_chunk($out, $key, $header, $index, $pending, true)) {
        fclose($in);
        vault_warp_private_end($out, $dest, true);
        return 'Encryption failed while writing the database archive.';
    }
    fclose($in);
    vault_warp_private_end($out, $dest, false);
    return true;
}

/**
 * @param string $source
 * @param string $dest
 * @param string $passphrase
 * @return true|string
 */
/**
 * @param resource $in
 * @param resource $out
 * @param string $source
 * @param string $dest
 * @param string $passphrase
 * @return true|string
 */
function vault_warp_decrypt_hfenc1($in, $out, $source, $dest, $passphrase) {
    unset($source);
    $salt = fread($in, 16);
    $size_bytes = fread($in, 4);
    if (!is_string($salt) || strlen($salt) !== 16 || !is_string($size_bytes) || strlen($size_bytes) !== 4) {
        fclose($in);
        vault_warp_private_end($out, $dest, true);
        return 'The encrypted archive header is unreadable.';
    }
    $chunk_info = unpack('Nsize', $size_bytes);
    $chunk_size = isset($chunk_info['size']) ? (int) $chunk_info['size'] : 0;
    if ($chunk_size < 1 || $chunk_size > 8388608) {
        fclose($in);
        vault_warp_private_end($out, $dest, true);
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
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive ended early.';
        }
        $len_bytes = fread($in, 4);
        if (!is_string($len_bytes) || strlen($len_bytes) !== 4) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive is incomplete.';
        }
        $len_info = unpack('Nsize', $len_bytes);
        $clen = isset($len_info['size']) ? (int) $len_info['size'] : 0;
        $cipher = $clen > 0 ? fread($in, $clen) : '';
        $tag = fread($in, 16);
        if (strlen($cipher) !== $clen || strlen($tag) !== 16) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive is incomplete.';
        }
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The passphrase did not decrypt this archive.';
        }
        fwrite($out, $plain);
    }
    fclose($in);
    vault_warp_private_end($out, $dest, false);
    return true;
}

/**
 * @param resource $in
 * @param resource $out
 * @param string $source
 * @param string $dest
 * @param string $passphrase
 * @return true|string
 */
function vault_warp_decrypt_hfenc2($in, $out, $source, $dest, $passphrase) {
    $kdf = fread($in, 1);
    $header = "HFENC2\n" . (is_string($kdf) ? $kdf : '');
    $key = '';
    $chunk_size = 0;
    if ($kdf === chr(1)) {
        $rounds_bytes = fread($in, 4);
        $salt = fread($in, 16);
        $chunk_bytes = fread($in, 4);
        if (!is_string($rounds_bytes) || strlen($rounds_bytes) !== 4 || !is_string($salt) || strlen($salt) !== 16 || !is_string($chunk_bytes) || strlen($chunk_bytes) !== 4) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive header is unreadable.';
        }
        $rounds_info = unpack('Nsize', $rounds_bytes);
        $chunk_info = unpack('Nsize', $chunk_bytes);
        $rounds = isset($rounds_info['size']) ? (int) $rounds_info['size'] : 0;
        $chunk_size = isset($chunk_info['size']) ? (int) $chunk_info['size'] : 0;
        if ($rounds < 100000 || $rounds > 2000000 || $chunk_size < 1 || $chunk_size > 8388608) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive header is unreadable.';
        }
        $key = hash_pbkdf2('sha256', $passphrase, $salt, $rounds, 32, true);
        $header .= $rounds_bytes . $salt . $chunk_bytes;
    } elseif ($kdf === chr(2)) {
        $ops_bytes = fread($in, 4);
        $mem_bytes = fread($in, 4);
        $salt = fread($in, 16);
        $chunk_bytes = fread($in, 4);
        if (!is_string($ops_bytes) || strlen($ops_bytes) !== 4 || !is_string($mem_bytes) || strlen($mem_bytes) !== 4 || !is_string($salt) || strlen($salt) !== 16 || !is_string($chunk_bytes) || strlen($chunk_bytes) !== 4 || !function_exists('sodium_crypto_pwhash')) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive header is unreadable.';
        }
        $ops_info = unpack('Nsize', $ops_bytes);
        $mem_info = unpack('Nsize', $mem_bytes);
        $chunk_info = unpack('Nsize', $chunk_bytes);
        $ops = isset($ops_info['size']) ? (int) $ops_info['size'] : 0;
        $mem = isset($mem_info['size']) ? (int) $mem_info['size'] : 0;
        $chunk_size = isset($chunk_info['size']) ? (int) $chunk_info['size'] : 0;
        if ($ops < 1 || $ops > 16 || $mem < 8388608 || $mem > 1073741824 || $chunk_size < 1 || $chunk_size > 8388608) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive header is unreadable.';
        }
        try {
            $stretched = sodium_crypto_pwhash(32, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        } catch (Exception $e) {
            $stretched = false;
        }
        if (!is_string($stretched) || strlen($stretched) !== 32) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The passphrase did not decrypt this archive.';
        }
        $key = $stretched;
        $header .= $ops_bytes . $mem_bytes . $salt . $chunk_bytes;
    } else {
        fclose($in);
        vault_warp_private_end($out, $dest, true);
        return 'The encrypted archive header is unreadable.';
    }
    $index = 0;
    $saw_final = false;
    $file_size = filesize($source);
    while (true) {
        $iv = fread($in, 12);
        if ($iv === '' || $iv === false) {
            break;
        }
        if (strlen($iv) !== 12) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive ended early.';
        }
        $flag = fread($in, 1);
        $len_bytes = fread($in, 4);
        if (!is_string($flag) || strlen($flag) !== 1 || !is_string($len_bytes) || strlen($len_bytes) !== 4) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive is incomplete.';
        }
        $len_info = unpack('Nsize', $len_bytes);
        $clen = isset($len_info['size']) ? (int) $len_info['size'] : 0;
        if ($clen < 0 || $clen > $chunk_size + 32) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive is incomplete.';
        }
        $cipher = $clen > 0 ? fread($in, $clen) : '';
        $tag = fread($in, 16);
        if (!is_string($cipher) || strlen($cipher) !== $clen || !is_string($tag) || strlen($tag) !== 16) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive is incomplete.';
        }
        $pos = ftell($in);
        $at_end = is_int($pos) && is_int($file_size) && $pos >= $file_size;
        $final = (ord($flag) & 1) === 1;
        if ($final !== $at_end) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The encrypted archive ended early.';
        }
        $aad = $header . pack('N', $index) . $flag;
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if ($plain === false) {
            fclose($in);
            vault_warp_private_end($out, $dest, true);
            return 'The passphrase did not decrypt this archive.';
        }
        fwrite($out, $plain);
        $saw_final = $final;
        $index++;
        if ($final) {
            break;
        }
    }
    if (!$saw_final) {
        fclose($in);
        vault_warp_private_end($out, $dest, true);
        return 'The encrypted archive ended early.';
    }
    fclose($in);
    vault_warp_private_end($out, $dest, false);
    return true;
}

function vault_warp_decrypt_file($source, $dest, $passphrase) {
    if (!function_exists('openssl_decrypt')) {
        return 'PHP openssl is not available, so this archive cannot be decrypted.';
    }
    $in = fopen($source, 'rb');
    $out = fopen($dest, 'wb');
    if (!$in || !$out) {
        if (is_resource($in)) {
            fclose($in);
        }
        vault_warp_private_end($out, $dest, true);
        return 'Could not open the encrypted archive.';
    }
    $magic = fread($in, 7);
    if ($magic === "HFENC2\n") {
        return vault_warp_decrypt_hfenc2($in, $out, $source, $dest, $passphrase);
    }
    if ($magic === "HFENC1\n") {
        return vault_warp_decrypt_hfenc1($in, $out, $source, $dest, $passphrase);
    }
    fclose($in);
    vault_warp_private_end($out, $dest, true);
    return 'This file is not a Vault Warp encrypted archive.';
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
function vault_warp_retention_plan($backups, $rules, $now, $protected_ids) {
    $by_id = array();
    foreach ($backups as $row) {
        if (!empty($row['id'])) {
            $by_id[$row['id']] = $row;
        }
    }
    $ordered = array_values($by_id);
    usort($ordered, 'vault_warp_retention_sort');
    $keep = vault_warp_retention_gfs($ordered, $rules, (int) $now);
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
 * Grandfather-father-son keep set. Daily keeps every backup in the window.
 * Weekly, monthly, and yearly each keep the newest backup of that period.
 * A backup stays when any tier still wants it. The newest backup stays if every tier is 0.
 *
 * @param array<int, array<string, mixed>> $ordered Newest first.
 * @param array<string, mixed> $rules
 * @param int $now
 * @return array<string, bool>
 */
function vault_warp_retention_gfs($ordered, $rules, $now) {
    $daily = max(0, (int) (isset($rules['daily']) ? $rules['daily'] : 0));
    $weekly = max(0, (int) (isset($rules['weekly']) ? $rules['weekly'] : 0));
    $monthly = max(0, (int) (isset($rules['monthly']) ? $rules['monthly'] : 0));
    $yearly = max(0, (int) (isset($rules['yearly']) ? $rules['yearly'] : 0));
    $zone_name = isset($rules['timezone']) ? (string) $rules['timezone'] : 'UTC';
    try {
        $zone = new DateTimeZone($zone_name !== '' ? $zone_name : 'UTC');
    } catch (Exception $e) {
        $zone = new DateTimeZone('UTC');
    }
    $keep = array();
    $newest = '';
    $groups = array(
        'week' => array(),
        'month' => array(),
        'year' => array(),
    );
    $formats = array(
        'week' => 'o-W',
        'month' => 'Y-m',
        'year' => 'Y',
    );
    foreach ($ordered as $row) {
        $time = isset($row['time']) ? (int) $row['time'] : 0;
        if ($time > $now || empty($row['id'])) {
            continue;
        }
        if ($newest === '') {
            $newest = (string) $row['id'];
        }
        $stamp = (new DateTimeImmutable('@' . $time))->setTimezone($zone);
        foreach ($formats as $tier => $format) {
            $key = $stamp->format($format);
            if (!isset($groups[$tier][$key]) || $time > (int) $groups[$tier][$key]['time']) {
                $groups[$tier][$key] = $row;
            }
        }
    }
    $daily_cutoff = vault_warp_retention_cutoff($now, $zone, $daily, 'days');
    if ($daily_cutoff !== null) {
        foreach ($ordered as $row) {
            $time = isset($row['time']) ? (int) $row['time'] : 0;
            if ($time <= $now && $time >= $daily_cutoff && !empty($row['id'])) {
                $keep[(string) $row['id']] = true;
            }
        }
    }
    vault_warp_retention_keep_period($keep, $groups['week'], $now, $zone, $weekly, 'weeks');
    vault_warp_retention_keep_period($keep, $groups['month'], $now, $zone, $monthly, 'months');
    vault_warp_retention_keep_period($keep, $groups['year'], $now, $zone, $yearly, 'years');
    if (!$keep && $newest !== '') {
        $keep[$newest] = true;
    }
    return $keep;
}

/**
 * @param int $now
 * @param DateTimeZone $zone
 * @param int $amount
 * @param string $unit
 * @return int|null
 */
function vault_warp_retention_cutoff($now, $zone, $amount, $unit) {
    if ($amount < 1) {
        return null;
    }
    $when = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->modify('-' . $amount . ' ' . $unit);
    return $when->getTimestamp();
}

/**
 * @param array<string, bool> $keep
 * @param array<string, array<string, mixed>> $groups
 * @param int $now
 * @param DateTimeZone $zone
 * @param int $amount
 * @param string $unit
 */
function vault_warp_retention_keep_period(&$keep, $groups, $now, $zone, $amount, $unit) {
    $cutoff = vault_warp_retention_cutoff($now, $zone, $amount, $unit);
    if ($cutoff === null) {
        return;
    }
    foreach ($groups as $row) {
        $time = isset($row['time']) ? (int) $row['time'] : 0;
        if ($time >= $cutoff && !empty($row['id'])) {
            $keep[(string) $row['id']] = true;
        }
    }
}

/**
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 * @return int
 */
function vault_warp_retention_sort($a, $b) {
    $at = isset($a['time']) ? (int) $a['time'] : 0;
    $bt = isset($b['time']) ? (int) $b['time'] : 0;
    if ($at === $bt) {
        return 0;
    }
    return ($at > $bt) ? -1 : 1;
}

/**
 * Split the next complete SQL statement off a buffer.
 * Quotes, backslash escapes, and comments stay intact. A semicolon or quote inside a comment does not count.
 * Incomplete input, including an unclosed block comment, returns null.
 *
 * @param string $buffer
 * @return array{0:?string,1:string}
 */
function vault_warp_sql_next($buffer) {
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
        if ($ch === '/' && $i + 1 < $len && $buffer[$i + 1] === '*') {
            $end = strpos($buffer, '*/', $i + 2);
            if ($end === false) {
                return array(null, $buffer);
            }
            $i = $end + 1;
            continue;
        }
        if ($ch === '#' || ($ch === '-' && $i + 1 < $len && $buffer[$i + 1] === '-' && ($i + 2 >= $len || strpos(" \t\r\n", $buffer[$i + 2]) !== false))) {
            while ($i < $len && $buffer[$i] !== "\n") {
                $i++;
            }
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
 * Remove comments so a keyword check sees the statement MySQL would run.
 * A MySQL executable comment or an unclosed block comment refuses the statement.
 *
 * @param string $sql
 * @return string|null
 */
function vault_warp_sql_strip_comments($sql) {
    $out = '';
    $len = strlen($sql);
    $quote = '';
    $escape = false;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($escape) {
            $out .= $ch;
            $escape = false;
            continue;
        }
        if ($ch === '\\') {
            $out .= $ch;
            $escape = true;
            continue;
        }
        if ($quote !== '') {
            $out .= $ch;
            if ($ch === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($ch === "'" || $ch === '"') {
            $quote = $ch;
            $out .= $ch;
            continue;
        }
        if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
            if ($i + 2 < $len && $sql[$i + 2] === '!') {
                return null;
            }
            $end = strpos($sql, '*/', $i + 2);
            if ($end === false) {
                return null;
            }
            $out .= ' ';
            $i = $end + 1;
            continue;
        }
        if ($ch === '#' || ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-' && ($i + 2 >= $len || strpos(" \t\r\n", $sql[$i + 2]) !== false))) {
            while ($i < $len && $sql[$i] !== "\n") {
                $i++;
            }
            $out .= "\n";
            continue;
        }
        $out .= $ch;
    }
    return $out;
}

/**
 * Replace quoted strings and backtick names so a keyword search cannot see them.
 *
 * @param string $sql
 * @return string|null Null when a quote is never closed.
 */
function vault_warp_sql_mask_literals($sql) {
    $out = '';
    $len = strlen($sql);
    $i = 0;
    while ($i < $len) {
        $ch = $sql[$i];
        if ($ch !== "'" && $ch !== '"' && $ch !== '`') {
            $out .= $ch;
            $i++;
            continue;
        }
        $quote = $ch;
        $i++;
        $closed = false;
        while ($i < $len) {
            if ($sql[$i] === '\\' && $quote !== '`' && $i + 1 < $len) {
                $i += 2;
                continue;
            }
            if ($sql[$i] === $quote) {
                $i++;
                $closed = true;
                break;
            }
            $i++;
        }
        if (!$closed) {
            return null;
        }
        $out .= ' ';
    }
    return $out;
}

/**
 * The text after VALUES ( may only be literals MySQL stores, not function calls or more SQL.
 * The opening parenthesis of VALUES is already consumed, so depth starts at 1.
 *
 * @param string $tail
 * @return bool
 */
function vault_warp_sql_insert_values_ok($tail) {
    $len = strlen($tail);
    $depth = 1;
    $i = 0;
    while ($i < $len) {
        $ch = $tail[$i];
        if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
            $i++;
            continue;
        }
        if ($ch === '(') {
            $depth++;
            $i++;
            continue;
        }
        if ($ch === ')') {
            $depth--;
            if ($depth < 0) {
                return false;
            }
            $i++;
            continue;
        }
        if ($ch === ',') {
            $i++;
            continue;
        }
        if ($ch === "'") {
            $i++;
            $closed = false;
            while ($i < $len) {
                if ($tail[$i] === '\\' && $i + 1 < $len) {
                    $i += 2;
                    continue;
                }
                if ($tail[$i] === "'") {
                    if ($i + 1 < $len && $tail[$i + 1] === "'") {
                        $i += 2;
                        continue;
                    }
                    $i++;
                    $closed = true;
                    break;
                }
                $i++;
            }
            if (!$closed) {
                return false;
            }
            continue;
        }
        if (preg_match('/\GNULL\b/i', $tail, $match, 0, $i) || preg_match('/\G0x[0-9A-Fa-f]+\b/', $tail, $match, 0, $i) || preg_match('/\G-?(?:[0-9]+\.[0-9]*|\.[0-9]+|[0-9]+)\b/', $tail, $match, 0, $i)) {
            $i += strlen($match[0]);
            continue;
        }
        return false;
    }
    return $depth === 0;
}

/**
 * CREATE TABLE is refused when a dangerous clause survives outside strings and identifiers.
 *
 * @param string $sql
 * @return bool
 */
function vault_warp_sql_create_safe($sql) {
    $masked = vault_warp_sql_mask_literals($sql);
    if ($masked === null) {
        return false;
    }
    return !preg_match('/\bSELECT\b|\bDEFINER\b|\bDATA\s+DIRECTORY\b|\bINDEX\s+DIRECTORY\b|\bCONNECTION\s*=|\bENGINE\s*=\s*(?:FEDERATED|CONNECT)\b/i', $masked);
}

/**
 * Only the statement shapes a Vault Warp dump writes. Table names must start with the prefix when one is given.
 *
 * @param string $sql
 * @param string $prefix
 * @return bool
 */
/**
 * A table prefix Vault Warp will write: letters, numbers, and underscores.
 *
 * @param string $prefix
 * @return bool
 */
function vault_warp_prefix_safe($prefix) {
    return is_string($prefix) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $prefix) === 1;
}

/**
 * A prefix typed on the restore form. It has to start with a letter and end with an underscore.
 *
 * @param string $prefix
 * @return bool
 */
function vault_warp_prefix_new($prefix) {
    return is_string($prefix) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,30}_$/', $prefix) === 1;
}

/**
 * Prefix of a core WordPress table, such as wp_posts. Empty when the name is not a core table.
 *
 * @param string $table
 * @return string
 */
function vault_warp_prefix_from_table($table) {
    $cores = array(
        'term_relationships',
        'term_taxonomy',
        'commentmeta',
        'postmeta',
        'termmeta',
        'usermeta',
        'comments',
        'options',
        'posts',
        'terms',
        'users',
        'links',
    );
    foreach ($cores as $core) {
        $len = strlen($core);
        if (strlen($table) <= $len || substr($table, -$len) !== $core) {
            continue;
        }
        $prefix = substr($table, 0, -$len);
        if (vault_warp_prefix_new($prefix) || vault_warp_prefix_safe($prefix)) {
            return $prefix;
        }
    }
    return '';
}

/**
 * Rewrite one dump statement from the backup prefix to the prefix this restore will use.
 * Table names change. So do the WordPress role and user keys that include the prefix.
 *
 * @param string $sql
 * @param string $from
 * @param string $to
 * @return string
 */
function vault_warp_sql_retarget($sql, $from, $to) {
    if ($from === '' || $from === $to || !vault_warp_prefix_safe($from) || !vault_warp_prefix_safe($to)) {
        return $sql;
    }
    $sql = preg_replace_callback(
        '/`(' . preg_quote($from, '/') . '[A-Za-z0-9_]*)`/',
        function ($match) use ($from, $to) {
            return '`' . $to . substr($match[1], strlen($from)) . '`';
        },
        $sql
    );
    $keys = array(
        'user_roles',
        'capabilities',
        'user_level',
        'user-settings-time',
        'user-settings',
        'dashboard_quick_press_last_post_id',
        'persisted_preferences',
    );
    foreach ($keys as $key) {
        $sql = vault_warp_replace_text($sql, $from . $key, $to . $key);
    }
    return $sql;
}

function vault_warp_sql_allowed($sql, $prefix = '') {
    $sql = trim($sql);
    if ($sql === '' || strpos($sql, '--') === 0 || strpos($sql, '#') === 0) {
        return false;
    }
    $sql = vault_warp_sql_strip_comments($sql);
    if ($sql === null) {
        return false;
    }
    $sql = trim($sql);
    $sql = rtrim($sql, "; \t\r\n");
    if (preg_match('/^SET\s+(?:NAMES\s+[A-Za-z0-9_]+(?:\s+COLLATE\s+[A-Za-z0-9_]+)?|(?:foreign_key_checks|unique_checks)\s*=\s*[01])$/i', $sql)) {
        return true;
    }
    if (preg_match('/^UNLOCK\s+TABLES$/i', $sql)) {
        return true;
    }
    $table = '`([A-Za-z0-9_]+)`';
    $patterns = array(
        '/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?' . $table . '$/i',
        '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $table . '\s*\(/i',
        '/^INSERT\s+(?:IGNORE\s+)?INTO\s+' . $table . '\s*(?:\((?:\s*`[A-Za-z0-9_]+`\s*,?)+\)\s*)?VALUES\s*\(/i',
        '/^LOCK\s+TABLES\s+' . $table . '\s+WRITE$/i',
        '/^ALTER\s+TABLE\s+' . $table . '\s+(?:DISABLE|ENABLE)\s+KEYS$/i',
    );
    foreach ($patterns as $pattern) {
        if (!preg_match($pattern, $sql, $match, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        if ($prefix !== '' && strpos($match[1][0], $prefix) !== 0) {
            return false;
        }
        if (stripos($sql, 'INSERT') === 0) {
            $end = $match[0][1] + strlen($match[0][0]);
            return vault_warp_sql_insert_values_ok(substr($sql, $end));
        }
        if (stripos($sql, 'CREATE') === 0) {
            return vault_warp_sql_create_safe($sql);
        }
        return true;
    }
    return false;
}

/**
 * Site copy may only fetch from a public HTTPS address. Blocks loopback, private, link-local, and reserved hosts.
 *
 * @param string $url
 * @return bool
 */
function vault_warp_public_https_url($url) {
    $parts = function_exists('wp_parse_url') ? wp_parse_url((string) $url) : parse_url((string) $url);
    if (!is_array($parts) || empty($parts['scheme']) || strtolower((string) $parts['scheme']) !== 'https' || empty($parts['host'])) {
        return false;
    }
    if (!empty($parts['user']) || !empty($parts['pass'])) {
        return false;
    }
    if (isset($parts['port']) && (int) $parts['port'] !== 443) {
        return false;
    }
    $host = trim((string) $parts['host'], '[]');
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $addresses = array($host);
    } else {
        $addresses = gethostbynamel($host);
        if (function_exists('dns_get_record')) {
            $six = @dns_get_record($host, DNS_AAAA);
            if (is_array($six)) {
                foreach ($six as $record) {
                    if (!empty($record['ipv6'])) {
                        $addresses = is_array($addresses) ? $addresses : array();
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }
    }
    if (!is_array($addresses) || !$addresses) {
        return false;
    }
    foreach ($addresses as $address) {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

/**
 * A zip entry name that stays inside the folder it is unpacked into.
 *
 * @param string $name
 * @return bool
 */
function vault_warp_safe_entry_name($name) {
    $name = str_replace('\\', '/', (string) $name);
    if ($name === '' || strpos($name, "\0") !== false || $name[0] === '/' || substr($name, -1) === '/' || preg_match('/^[A-Za-z]:/', $name)) {
        return false;
    }
    foreach (explode('/', $name) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
        }
    }
    return true;
}

/**
 * True when a zip entry is stored as a symbolic link.
 *
 * @param ZipArchive $zip
 * @param int $index
 * @return bool
 */
function vault_warp_zip_entry_is_link($zip, $index) {
    $opsys = 0;
    $attr = 0;
    if (!$zip->getExternalAttributesIndex($index, $opsys, $attr)) {
        return false;
    }
    return $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000;
}

/**
 * Encode an S3 path without encoding the slashes.
 *
 * @param string $path
 * @return string
 */
function vault_warp_s3_encode_path($path) {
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
function vault_warp_s3_sign($method, $url, $headers, $payload_hash, $region, $access_key, $secret, $amzdate) {
    $parts = parse_url($url);
    $host = isset($parts['host']) ? $parts['host'] : '';
    $path = isset($parts['path']) ? $parts['path'] : '/';
    $path = vault_warp_s3_encode_path($path);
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
    usort($query_pairs, 'vault_warp_s3_query_sort');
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
function vault_warp_s3_query_sort($a, $b) {
    if ($a[0] === $b[0]) {
        return strcmp($a[1], $b[1]);
    }
    return strcmp($a[0], $b[0]);
}

/**
 * @param string $name
 * @return bool
 */
function vault_warp_safe_filename($name) {
    return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}$/', $name);
}

/**
 * @param string $id
 * @return bool
 */
function vault_warp_safe_id($id) {
    return (bool) preg_match('/^hf-[A-Za-z0-9-]{8,80}$/', $id);
}

/**
 * Short-lived share token. The destination reads the site address and passphrase
 * from it. The source checks the whole token, so a changed copy is rejected.
 *
 * @param string $url
 * @param string $passphrase
 * @return string
 */
function vault_warp_share_token($url, $passphrase) {
    $body = array(
        'k' => bin2hex(random_bytes(16)),
        'u' => $url,
    );
    if ($passphrase !== '') {
        $body['p'] = $passphrase;
    }
    $json = wp_json_encode($body);
    $encoded = rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
    return 'hf1.' . $encoded;
}

/**
 * @param string $token
 * @return array{url:string,pass:string}
 */
function vault_warp_read_share_token($token) {
    $empty = array('url' => '', 'pass' => '');
    $token = preg_replace('/\s+/', '', (string) $token);
    if (!is_string($token) || strpos($token, 'hf1.') !== 0) {
        return $empty;
    }
    $encoded = substr($token, 4);
    $pad = strlen($encoded) % 4;
    if ($pad > 0) {
        $encoded .= str_repeat('=', 4 - $pad);
    }
    $json = base64_decode(strtr($encoded, '-_', '+/'), true);
    if (!is_string($json)) {
        return $empty;
    }
    $data = json_decode($json, true);
    if (!is_array($data) || empty($data['u']) || !is_string($data['u'])) {
        return $empty;
    }
    $url = esc_url_raw($data['u']);
    $parts = wp_parse_url($url);
    if (empty($parts['scheme']) || strtolower((string) $parts['scheme']) !== 'https' || empty($parts['host'])) {
        return $empty;
    }
    $pass = (isset($data['p']) && is_string($data['p'])) ? $data['p'] : '';
    return array('url' => $url, 'pass' => $pass);
}

/**
 * A version string safe to store in the install count. Anything else is empty.
 *
 * @param mixed $version
 * @return string
 */
function vault_warp_count_version($version) {
    $version = is_string($version) ? $version : '';
    if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/', $version)) {
        return '';
    }
    return $version;
}

/**
 * The only fields an install count may contain.
 *
 * @param mixed $from
 * @param mixed $to
 * @param mixed $at UTC time, 2026-12-10T21:00:00+00:00
 * @return array{from:string,to:string,at:string}|null
 */
function vault_warp_count_payload($from, $to, $at) {
    $from = vault_warp_count_version($from);
    $to = vault_warp_count_version($to);
    $at = is_string($at) ? $at : '';
    if ($from === '' || $to === '' || $from === $to) {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $at)) {
        return null;
    }
    return array(
        'from' => $from,
        'to' => $to,
        'at' => $at,
    );
}

/**
 * Install-count body. The plugin slug names the product, not the site.
 *
 * @param mixed $plugin
 * @param mixed $from
 * @param mixed $to
 * @param mixed $at
 * @return array{plugin:string,from:string,to:string,at:string}|null
 */
function vault_warp_count_body($plugin, $from, $to, $at) {
    $plugin = is_string($plugin) ? $plugin : '';
    $payload = vault_warp_count_payload($from, $to, $at);
    if ($payload === null || !preg_match('/^[a-z0-9-]{1,40}$/', $plugin)) {
        return null;
    }
    return array(
        'plugin' => $plugin,
        'from' => $payload['from'],
        'to' => $payload['to'],
        'at' => $payload['at'],
    );
}

/**
 * HTTPS site address for a Central report. An IP address is rejected.
 *
 * @param mixed $url
 * @return string
 */
function vault_warp_central_address($url) {
    $url = is_string($url) ? $url : '';
    if (strlen($url) < 12 || strlen($url) > 200) {
        return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || strtolower((string) $parts['scheme']) !== 'https' || empty($parts['host'])) {
        return '';
    }
    if (!empty($parts['user']) || !empty($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['port'])) {
        return '';
    }
    $host = strtolower((string) $parts['host']);
    if (filter_var($host, FILTER_VALIDATE_IP) || !preg_match('/^[a-z0-9.-]+$/', $host) || strpos($host, '..') !== false) {
        return '';
    }
    $path = isset($parts['path']) ? (string) $parts['path'] : '';
    if ($path !== '' && !preg_match('#^/[A-Za-z0-9._~/-]*$#', $path)) {
        return '';
    }
    return 'https://' . $host . $path;
}

/**
 * The only fields a Central status report may contain.
 *
 * @param mixed $fields
 * @return array<string, mixed>|null
 */
function vault_warp_central_report($fields) {
    if (!is_array($fields)) {
        return null;
    }
    $keys = array_keys($fields);
    sort($keys);
    $expect = array('address', 'at', 'backup_at', 'bytes', 'clock', 'destinations', 'error', 'keep', 'ok', 'overdue', 'php', 'plugin', 'poke', 'schedule', 'wake', 'wordpress');
    if ($keys !== $expect) {
        return null;
    }
    $address = vault_warp_central_address(isset($fields['address']) ? $fields['address'] : '');
    $at = isset($fields['at']) && is_string($fields['at']) ? $fields['at'] : '';
    $backup_at = isset($fields['backup_at']) && is_string($fields['backup_at']) ? $fields['backup_at'] : '';
    $stamp = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/';
    if ($address === '' || !preg_match($stamp, $at) || ($backup_at !== '' && !preg_match($stamp, $backup_at))) {
        return null;
    }
    if (!is_bool($fields['ok']) || !is_bool($fields['overdue'])) {
        return null;
    }
    $error = isset($fields['error']) && is_string($fields['error']) ? $fields['error'] : null;
    if ($fields['ok']) {
        if ($error !== '' || $backup_at === '') {
            return null;
        }
    } elseif ($error === 'none') {
        if ($backup_at !== '') {
            return null;
        }
    } elseif ($error !== 'failed' || $backup_at === '') {
        return null;
    }
    $clock = isset($fields['clock']) ? (string) $fields['clock'] : '';
    $keep = isset($fields['keep']) ? (string) $fields['keep'] : '';
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $clock) || !preg_match('/^\d{1,4}(,\d{1,4}){7}$/', $keep)) {
        return null;
    }
    foreach (explode(',', $keep) as $part) {
        if ((int) $part > 3650) {
            return null;
        }
    }
    $schedules = array('off', '2h', '4h', '8h', '12h', 'daily', 'weekly', 'fortnightly', 'monthly');
    $schedule = isset($fields['schedule']) ? (string) $fields['schedule'] : '';
    if (!in_array($schedule, $schedules, true) || ($schedule === 'off' && $fields['overdue'])) {
        return null;
    }
    if (!is_int($fields['bytes']) || $fields['bytes'] < 0 || $fields['bytes'] > 1099511627776) {
        return null;
    }
    $allowed_dest = array('local', 'ftp', 'sftp', 's3', 'gdrive', 'dropbox');
    $raw_dest = isset($fields['destinations']) ? $fields['destinations'] : null;
    if (!is_array($raw_dest) || count($raw_dest) > 6) {
        return null;
    }
    $destinations = array();
    foreach ($raw_dest as $item) {
        if (!is_string($item) || !in_array($item, $allowed_dest, true) || in_array($item, $destinations, true)) {
            return null;
        }
        $destinations[] = $item;
    }
    $plugin = vault_warp_count_version(isset($fields['plugin']) ? $fields['plugin'] : '');
    $runtime = '/^\d{1,2}\.\d{1,3}(\.\d{1,4})?$/';
    $wordpress = isset($fields['wordpress']) && is_string($fields['wordpress']) ? $fields['wordpress'] : '';
    $php = isset($fields['php']) && is_string($fields['php']) ? $fields['php'] : '';
    if ($plugin === '' || !preg_match($runtime, $wordpress) || !preg_match($runtime, $php)) {
        return null;
    }
    $poke = isset($fields['poke']) ? (string) $fields['poke'] : '';
    $wake = isset($fields['wake']) ? (string) $fields['wake'] : '';
    $checked = vault_warp_central_wake($address, $wake);
    if (!preg_match('/^[a-f0-9]{48}$/', $poke) || $checked === '') {
        return null;
    }
    return array(
        'address' => $address,
        'at' => $at,
        'backup_at' => $backup_at,
        'bytes' => $fields['bytes'],
        'clock' => $clock,
        'destinations' => $destinations,
        'keep' => $keep,
        'error' => $error,
        'ok' => $fields['ok'],
        'overdue' => $fields['overdue'],
        'php' => $php,
        'plugin' => $plugin,
        'poke' => $poke,
        'schedule' => $schedule,
        'wake' => $checked,
        'wordpress' => $wordpress,
    );
}

/**
 * Wake URL for this site only. Pretty, index.php, or the plain REST query.
 *
 * @param string $address
 * @param string $wake
 * @return string
 */
function vault_warp_central_wake($address, $wake) {
    $site = parse_url($address);
    $parts = parse_url($wake);
    if (!is_array($site) || !is_array($parts)) {
        return '';
    }
    $site_host = isset($site['host']) ? strtolower((string) $site['host']) : '';
    $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
    if ($site_host === '' || $host !== $site_host || (isset($parts['scheme']) ? $parts['scheme'] : '') !== 'https') {
        return '';
    }
    if (!empty($parts['user']) || !empty($parts['pass']) || !empty($parts['port']) || !empty($parts['fragment'])) {
        return '';
    }
    $base = rtrim(isset($site['path']) ? (string) $site['path'] : '', '/');
    $path = isset($parts['path']) ? (string) $parts['path'] : '';
    $query = isset($parts['query']) ? (string) $parts['query'] : '';
    if ($query === '' && ($path === $base . '/wp-json/vault-warp/v1/wake' || $path === $base . '/index.php/wp-json/vault-warp/v1/wake')) {
        return 'https://' . $host . $path;
    }
    $plain = $base === '' ? '/' : $base . '/';
    if ($query === 'rest_route=/vault-warp/v1/wake' && ($path === $plain || $path === $base . '/index.php')) {
        return 'https://' . $host . $path . '?' . $query;
    }
    return '';
}

/**
 * Backup rows a site may send to Central. File names, checksums, and remote paths are dropped.
 *
 * @param mixed $rows
 * @return array<int, array<string, mixed>>
 */
function vault_warp_central_catalog($rows) {
    if (!is_array($rows)) {
        return array();
    }
    $clean = array();
    foreach ($rows as $row) {
        $one = vault_warp_central_backup($row);
        if ($one !== null) {
            $clean[] = $one;
        }
    }
    usort($clean, function ($left, $right) {
        return strcmp($right['at'], $left['at']);
    });
    return array_slice($clean, 0, 24);
}

/**
 * @param mixed $row
 * @return array<string, mixed>|null
 */
function vault_warp_central_backup($row) {
    if (!is_array($row)) {
        return null;
    }
    $id = isset($row['id']) ? (string) $row['id'] : '';
    $time = isset($row['time']) ? $row['time'] : 0;
    if (!vault_warp_safe_id($id) || !is_numeric($time)) {
        return null;
    }
    $time = (int) $time;
    if ($time < 1 || $time > 4102444800) {
        return null;
    }
    $bytes = isset($row['bytes']) ? $row['bytes'] : 0;
    if (is_bool($bytes) || !is_numeric($bytes)) {
        return null;
    }
    $bytes = (int) $bytes;
    if ($bytes < 0 || $bytes > 1099511627776) {
        return null;
    }
    $allowed_dest = array('local', 'ftp', 'sftp', 's3', 'gdrive', 'dropbox');
    $raw_dest = isset($row['destinations']) && is_array($row['destinations']) ? $row['destinations'] : array();
    $destinations = array();
    foreach ($raw_dest as $item) {
        if (is_string($item) && in_array($item, $allowed_dest, true) && !in_array($item, $destinations, true)) {
            $destinations[] = $item;
        }
    }
    $local = array_key_exists('local_kept', $row) ? !empty($row['local_kept']) : in_array('local', $destinations, true);
    $remote = array_key_exists('remote_kept', $row) ? !empty($row['remote_kept']) : count(array_diff($destinations, array('local'))) > 0;
    if (!$local && !$remote) {
        return null;
    }
    if ($local && $remote) {
        $where = 'both';
    } elseif ($local) {
        $where = 'local';
    } else {
        $where = 'remote';
    }
    $note = isset($row['note']) ? trim(strip_tags((string) $row['note'])) : '';
    $note = preg_replace('/\s+/', ' ', (string) $note);
    $note = preg_replace('/[^\x20-\x7e]/', '', (string) $note);
    if (strlen($note) > 80) {
        $note = substr($note, 0, 80);
    }
    return array(
        'at' => gmdate('Y-m-d\TH:i:s\+00:00', $time),
        'bytes' => $bytes,
        'destinations' => $destinations,
        'encrypted' => !empty($row['encrypted']),
        'id' => $id,
        'incremental' => !empty($row['incremental']),
        'note' => $note,
        'pinned' => !empty($row['pinned']),
        'where' => $where,
    );
}
