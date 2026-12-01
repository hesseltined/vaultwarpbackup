<?php
/**
 * Purpose: Confirm a backup download responds as a private attachment.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

$host = wp_parse_url(home_url(), PHP_URL_HOST);
if (!is_string($host) || strcasecmp($host, 'clone.yesitsmedoug.com') !== 0) {
    echo "refused\n";
    return;
}

$id = 'hf-20261201-055730-0d3a';
$expiration = time() + 120;
$manager = WP_Session_Tokens::get_instance(1);
$token = $manager->create($expiration);
$logged = wp_generate_auth_cookie(1, $expiration, 'logged_in', $token);
$_COOKIE[LOGGED_IN_COOKIE] = $logged;
wp_set_current_user(1);
$nonce = wp_create_nonce('vault_warp_download_' . $id);
$response = wp_remote_post(admin_url('admin-post.php'), array(
    'redirection' => 0,
    'sslverify' => false,
    'timeout' => 60,
    'headers' => array(
        'Cookie' => LOGGED_IN_COOKIE . '=' . $logged,
    ),
    'body' => array(
        'action' => 'vault_warp_download',
        '_wpnonce' => $nonce,
        'backup_id' => $id,
        'parts' => 'all',
    ),
));
$manager->destroy($token);
if (is_wp_error($response)) {
    echo 'error=' . $response->get_error_message() . "\n";
    return;
}
$code = (int) wp_remote_retrieve_response_code($response);
$type = (string) wp_remote_retrieve_header($response, 'content-type');
$disp = (string) wp_remote_retrieve_header($response, 'content-disposition');
$sniff = (string) wp_remote_retrieve_header($response, 'x-content-type-options');
$body = (string) wp_remote_retrieve_body($response);
echo 'code=' . $code . "\n";
echo 'type=' . $type . "\n";
echo 'bytes=' . strlen($body) . "\n";
echo 'attachment=' . (stripos($disp, 'attachment') !== false ? 'yes' : 'no') . "\n";
echo 'nosniff=' . ($sniff === 'nosniff' ? 'yes' : 'no') . "\n";
echo 'zip=' . (strncmp($body, "PK", 2) === 0 ? 'yes' : 'no') . "\n";
