<?php
/**
 * Purpose: Remove Vault Warp settings and schedules. Backup files stay on disk.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-11
 * Version: 1.4.13
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('vault_warp_settings');
delete_option('vault_warp_catalog');
delete_option('vault_warp_job');
delete_option('vault_warp_lock');
delete_option('vault_warp_status');
delete_option('vault_warp_setup');
delete_option('vault_warp_front_down');
delete_option('vault_warp_migrated');
delete_option('vault_warp_env_keep');
delete_option('vault_warp_auto_ready');
delete_option('vault_warp_update_try');
delete_option('vault_warp_count_ok');
delete_option('vault_warp_count_ask');
delete_option('vault_warp_central');
delete_site_transient('vault_warp_release');
delete_transient('vault_warp_pull_once');
delete_transient('vault_warp_flash');
delete_transient('vault_warp_exposed');
delete_transient('vault_warp_rl_global');
delete_transient('vault_warp_tok_gdrive');
delete_transient('vault_warp_tok_dropbox');
wp_clear_scheduled_hook('vault_warp_cron');
wp_clear_scheduled_hook('vault_warp_tick');
delete_metadata('user', 0, 'vault_warp_2fa_reset', '', true);
$guard = WP_CONTENT_DIR . '/mu-plugins/vault-warp-restore-guard.php';
if (is_file($guard)) {
    unlink($guard);
}
