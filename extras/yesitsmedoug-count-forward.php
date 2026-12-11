<?php
/**
 * Purpose: Forward Vault Warp 1.4.10 count posts to the technologist tally.
 * Author: Doug Hesseltine
 * Created: 2026-12-10
 * Modified: 2026-12-10
 * Version: 1.0.0
 *
 * Sites still on 1.4.10 post to this site. This file adds the plugin name and
 * sends the report on. It does not store the request.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'vault_warp_count_forward_route');

function vault_warp_count_forward_route() {
    register_rest_route('vault-warp/v1', '/count', array(
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => 'vault_warp_count_forward',
    ));
}

/**
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function vault_warp_count_forward($request) {
    $quiet = new WP_REST_Response(null, 204);
    if ($request->get_header('x-vault-warp-count') !== 'vwcount1') {
        return $quiet;
    }
    $raw = $request->get_body();
    if (!is_string($raw) || strlen($raw) > 300) {
        return $quiet;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return $quiet;
    }
    $body = array(
        'plugin' => 'vault-warp',
        'from' => isset($data['from']) ? $data['from'] : '',
        'to' => isset($data['to']) ? $data['to'] : '',
        'at' => isset($data['at']) ? $data['at'] : '',
    );
    wp_remote_post('https://www.technologist.services/wp-json/plugin-tally/v1/count', array(
        'timeout' => 5,
        'redirection' => 0,
        'user-agent' => 'PluginTally',
        'headers' => array(
            'Content-Type' => 'application/json',
            'User-Agent' => 'PluginTally',
            'X-Plugin-Tally' => 'plugintally1',
        ),
        'body' => wp_json_encode($body),
        'cookies' => array(),
    ));
    return $quiet;
}
