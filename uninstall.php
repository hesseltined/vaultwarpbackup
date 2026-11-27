<?php
/**
 * Purpose: Remove Holdfast settings and schedules. Backup files stay on disk.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('holdfast_settings');
delete_option('holdfast_catalog');
delete_option('holdfast_job');
delete_option('holdfast_lock');
wp_clear_scheduled_hook('holdfast_cron');
wp_clear_scheduled_hook('holdfast_tick');
