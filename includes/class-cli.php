<?php
/**
 * Purpose: WP-CLI commands for backup, list, and restore.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Holdfast_CLI {

    /**
     * Copy the site now.
     *
     * ## OPTIONS
     *
     * [--incremental]
     * : Copy the database in full and only the files that changed.
     *
     * @param array<int, string> $args
     * @param array<string, string> $assoc
     */
    public function backup($args, $assoc) {
        $started = Holdfast_Job::start(array(
            'type' => 'backup',
            'incremental' => isset($assoc['incremental']),
            'reason' => 'cli',
        ));
        if (is_wp_error($started)) {
            WP_CLI::error($started->get_error_message());
        }
        $this->pump();
    }

    /**
     * List backups recorded on this site.
     *
     * @subcommand list
     */
    public function list_backups() {
        $rows = array();
        foreach (Holdfast_Options::catalog() as $row) {
            $rows[] = array(
                'id' => isset($row['id']) ? $row['id'] : '',
                'created' => isset($row['time']) ? gmdate('c', (int) $row['time']) : '',
                'bytes' => isset($row['bytes']) ? (string) $row['bytes'] : '0',
                'incremental' => !empty($row['incremental']) ? 'yes' : 'no',
                'where' => isset($row['destinations']) ? implode(',', $row['destinations']) : '',
            );
        }
        if (!$rows) {
            WP_CLI::log('No backups yet.');
            return;
        }
        WP_CLI\Utils\format_items('table', $rows, array('id', 'created', 'bytes', 'incremental', 'where'));
    }

    /**
     * Restore a backup over this site.
     *
     * ## OPTIONS
     *
     * <id>
     * : Backup id from `wp holdfast list`.
     *
     * [--components=<list>]
     * : Comma-separated: database,plugins,themes,uploads,extra
     *
     * [--old-url=<url>]
     * : URL stored in the backup.
     *
     * [--new-url=<url>]
     * : URL of this site.
     *
     * [--passphrase=<passphrase>]
     * : Required when the database archive is encrypted. Visible in the process list.
     *
     * [--yes]
     * : Required. Restore replaces the current site.
     *
     * @param array<int, string> $args
     * @param array<string, string> $assoc
     */
    public function restore($args, $assoc) {
        if (empty($assoc['yes'])) {
            WP_CLI::error('Add --yes to restore this backup over the current site.');
        }
        $id = isset($args[0]) ? $args[0] : '';
        if (!holdfast_safe_id($id)) {
            WP_CLI::error('That backup id is not valid.');
        }
        $components = array('database', 'plugins', 'themes', 'uploads', 'extra');
        if (!empty($assoc['components'])) {
            $components = array_map('trim', explode(',', $assoc['components']));
        }
        $started = Holdfast_Job::start(array(
            'type' => 'restore',
            'backup_id' => $id,
            'components' => $components,
            'old_url' => isset($assoc['old-url']) ? $assoc['old-url'] : '',
            'new_url' => isset($assoc['new-url']) ? $assoc['new-url'] : '',
            'passphrase' => isset($assoc['passphrase']) ? $assoc['passphrase'] : '',
            'reason' => 'cli',
        ));
        if (is_wp_error($started)) {
            WP_CLI::error($started->get_error_message());
        }
        $this->pump();
    }

    private function pump() {
        $guard = 0;
        while ($guard < 100000) {
            $guard++;
            $job = get_option('holdfast_job');
            if (!is_array($job)) {
                WP_CLI::success('Done.');
                return;
            }
            if ($job['phase'] === 'error') {
                WP_CLI::error(isset($job['message']) ? $job['message'] : 'The job stopped.');
            }
            Holdfast_Job::tick();
        }
        WP_CLI::error('The job is still running. Start it again with wp holdfast backup or wait for WP-Cron.');
    }
}
