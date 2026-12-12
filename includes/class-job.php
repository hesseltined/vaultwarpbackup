<?php
/**
 * Purpose: Run resumable backup, restore, and site-to-site copy jobs.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-12-11
 * Version: 1.4.9
 */

if (!defined('ABSPATH')) {
    exit;
}

class Vault_Warp_Job {

    const JOB = 'vault_warp_job';
    const LOCK = 'vault_warp_lock';
    const BUNDLE_BYTES = 8589934592;

    /** @var string */
    private static $mail_plain = '';

    /**
     * @param array<string, mixed> $args
     * @return true|WP_Error
     */
    public static function start($args) {
        $current = get_option(self::JOB);
        if (is_array($current) && isset($current['phase']) && $current['phase'] !== 'error') {
            return new WP_Error('vault_warp_busy', 'A backup or restore is already running.');
        }
        $type = isset($args['type']) ? $args['type'] : 'backup';
        $job = array(
            'id' => 'hf-' . gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4),
            'type' => $type,
            'phase' => $type === 'backup' ? 'prepare' : ($type === 'pull' ? 'pull' : 'fetch'),
            'created' => time(),
            'reason' => isset($args['reason']) ? sanitize_text_field($args['reason']) : 'manual',
            'incremental' => !empty($args['incremental']) ? 1 : 0,
            'backup_id' => isset($args['backup_id']) ? sanitize_text_field($args['backup_id']) : '',
            'components' => isset($args['components']) && is_array($args['components']) ? array_values($args['components']) : self::default_components(),
            'old_url' => isset($args['old_url']) ? esc_url_raw($args['old_url']) : '',
            'new_url' => isset($args['new_url']) ? esc_url_raw($args['new_url']) : '',
            'self_url' => untrailingslashit(home_url()),
            'pull_url' => isset($args['pull_url']) ? esc_url_raw($args['pull_url']) : '',
            'up_dest' => 0,
            'up_file' => 0,
            'clean' => !empty($args['clean']) ? 1 : 0,
        );
        if (array_key_exists('send_remote', $args)) {
            $job['send_remote'] = !empty($args['send_remote']) ? 1 : 0;
        }
        if (!empty($args['passphrase'])) {
            $job['passphrase'] = (string) $args['passphrase'];
        }
        if (!empty($args['source_passphrase'])) {
            $job['source_passphrase'] = (string) $args['source_passphrase'];
        }
        if (!empty($args['pull_key'])) {
            $job['pull_key'] = (string) $args['pull_key'];
        }
        if (!empty($args['pin'])) {
            $job['pin'] = 1;
        }
        if (!empty($args['clear_2fa'])) {
            $job['clear_2fa'] = 1;
        }
        if (in_array($type, array('pull', 'restore'), true)) {
            $job['chain_token'] = bin2hex(random_bytes(16));
            $site_prefix = $GLOBALS['wpdb']->prefix;
            $chosen = isset($args['table_prefix']) ? (string) $args['table_prefix'] : $site_prefix;
            if (!vault_warp_prefix_safe($chosen) || ($chosen !== $site_prefix && !vault_warp_prefix_new($chosen))) {
                return new WP_Error('vault_warp_prefix', 'That table prefix cannot be used. A new prefix starts with a letter and ends with an underscore.');
            }
            $job['site_prefix'] = $site_prefix;
            $job['table_prefix'] = $chosen;
        }
        if (!empty($args['plugin_slugs']) && is_array($args['plugin_slugs'])) {
            $slugs = array();
            foreach ($args['plugin_slugs'] as $slug) {
                $slug = (string) $slug;
                if (self::safe_plugin_slug($slug)) {
                    $slugs[$slug] = $slug;
                }
            }
            if ($slugs) {
                $job['plugin_slugs'] = array_values($slugs);
            }
        }
        if ($type === 'pull') {
            $parts = wp_parse_url($job['pull_url']);
            if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https') {
                return new WP_Error('vault_warp_https', 'Site-to-site copy needs an https address.');
            }
        }
        if ($type === 'send') {
            $backup_id = isset($args['backup_id']) ? sanitize_text_field($args['backup_id']) : '';
            $manifest = Vault_Warp_Paths::storage_dir() . '/sets/' . $backup_id . '/manifest.json';
            if (!vault_warp_safe_id($backup_id) || !is_file($manifest)) {
                return new WP_Error('vault_warp_send', 'That backup is not on this server.');
            }
            $remote = Vault_Warp_Options::get();
            if (!Vault_Warp_Options::remote_list($remote)) {
                return new WP_Error('vault_warp_send', 'Choose a remote on the Remote storage tab first.');
            }
            $job['id'] = $backup_id;
            $job['backup_id'] = $backup_id;
            $job['phase'] = 'upload';
            $job['send_remote'] = 1;
        }
        self::save_job($job);
        if (in_array($type, array('pull', 'restore'), true)) {
            self::arm_plugin_guard();
        }
        $started = 'backup';
        if ($type === 'pull') {
            $started = 'site copy';
        } elseif ($type === 'restore') {
            $started = 'restore';
        } elseif ($type === 'send') {
            $started = 'remote copy';
        } elseif ($job['reason'] === 'schedule') {
            $started = 'scheduled backup';
        } elseif ($job['reason'] === 'pre-update') {
            $started = 'pre-update backup';
        }
        Vault_Warp_Log::write($job['id'] . ' Started a ' . $started . '.');
        wp_schedule_single_event(time() + 1, 'vault_warp_tick');
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }
        return true;
    }

    /**
     * @return bool
     */
    public static function active() {
        $job = get_option(self::JOB);
        return is_array($job) && isset($job['phase']) && $job['phase'] !== 'error';
    }

    public static function dismiss() {
        $job = get_option(self::JOB);
        if (is_array($job)) {
            self::clear_maintenance();
        }
        delete_option(self::JOB);
        delete_option(self::LOCK);
        self::delete_job_file();
        self::disarm_plugin_guard();
    }

    public static function tick() {
        ignore_user_abort(true);
        $lock = (int) get_option(self::LOCK, 0);
        if ($lock && (time() - $lock) < 90) {
            return;
        }
        update_option(self::LOCK, time(), false);
        $job = self::current_job();
        if (is_array($job) && in_array(isset($job['type']) ? $job['type'] : '', array('pull', 'restore'), true)) {
            $phase = isset($job['phase']) ? (string) $job['phase'] : '';
            if ($phase !== '' && $phase !== 'error' && $phase !== 'done') {
                self::arm_plugin_guard();
            }
        }
        if (is_array($job) && self::already_finished($job)) {
            delete_option(self::JOB);
            self::delete_job_file();
            delete_option(self::LOCK);
            return;
        }
        if (!is_array($job) || empty($job['phase']) || $job['phase'] === 'error' || $job['phase'] === 'done') {
            delete_option(self::LOCK);
            return;
        }
        if (in_array($job['phase'], array('pull', 'fetch', 'verify'), true)) {
            self::remove_core_maintenance();
        }
        $deadline = time() + ((defined('WP_CLI') && WP_CLI) ? 25 : 12);
        $network = array('upload', 'fetch');
        do {
            $job = self::step($job, $deadline);
            if (!is_array($job) || $job['phase'] === 'error') {
                break;
            }
            if (in_array($job['phase'], $network, true)) {
                break;
            }
        } while (time() < $deadline && $job['phase'] !== 'done');
        delete_option(self::LOCK);
        $left = self::read_job_file();
        if (!is_array($left) || $left['phase'] === 'error' || $left['phase'] === 'done') {
            return;
        }
        wp_schedule_single_event(time() + 15, 'vault_warp_tick');
        if (in_array(isset($left['type']) ? (string) $left['type'] : '', array('pull', 'restore'), true)) {
            self::chain_tick($left);
        }
    }

    /**
     * Keep a site copy or restore moving after the browser leaves this page.
     * The request goes to the destination address, not whatever the database currently says.
     *
     * @param array<string, mixed> $job
     */
    private static function chain_tick($job) {
        if (defined('WP_CLI') && WP_CLI) {
            return;
        }
        $url = isset($job['self_url']) ? (string) $job['self_url'] : '';
        $url = esc_url_raw($url);
        if ($url === '' || stripos($url, 'https://') !== 0) {
            return;
        }
        $token = isset($job['chain_token']) ? (string) $job['chain_token'] : '';
        if ($token === '') {
            return;
        }
        wp_remote_post(untrailingslashit($url) . '/wp-admin/admin-ajax.php', array(
            'timeout' => 0.01,
            'blocking' => false,
            'sslverify' => true,
            'redirection' => 0,
            'body' => array(
                'action' => 'vault_warp_chain',
                'token' => $token,
            ),
        ));
    }

    /**
     * Next slice of a copy or restore. The token is the one stored for this job.
     */
    public static function chain_request() {
        $token = isset($_REQUEST['token']) ? (string) wp_unslash($_REQUEST['token']) : '';
        $job = self::read_job_file();
        $expected = is_array($job) && isset($job['chain_token']) ? (string) $job['chain_token'] : '';
        if ($token === '' || $expected === '' || !hash_equals($expected, $token)) {
            status_header(403);
            exit;
        }
        self::tick();
        exit;
    }

    /**
     * While a copy or restore is unfinished, WordPress must stay on this server.
     * The database dump writes the source address before the rewrite step.
     */
    public static function pin_destination() {
        $job = self::read_job_file();
        if (!is_array($job)) {
            return;
        }
        $type = isset($job['type']) ? (string) $job['type'] : '';
        $phase = isset($job['phase']) ? (string) $job['phase'] : '';
        if (!in_array($type, array('pull', 'restore'), true) || $phase === '' || $phase === 'error' || $phase === 'done') {
            return;
        }
        $url = isset($job['self_url']) ? esc_url_raw((string) $job['self_url']) : '';
        if ($url === '' || stripos($url, 'https://') !== 0) {
            return;
        }
        $url = untrailingslashit($url);
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return;
        }
        add_filter('pre_option_home', static function () use ($url) {
            return $url;
        });
        add_filter('pre_option_siteurl', static function () use ($url) {
            return $url;
        });
        add_filter('redirect_canonical', '__return_false', 99);
        add_filter('wp_redirect', static function ($location) use ($url, $host, $job) {
            $target = wp_parse_url((string) $location, PHP_URL_HOST);
            if (!is_string($target) || $target === '' || strcasecmp($target, $host) === 0) {
                return $location;
            }
            if (!in_array(strtolower($target), self::source_hosts($job), true)) {
                return $location;
            }
            $path = wp_parse_url((string) $location, PHP_URL_PATH);
            $query = wp_parse_url((string) $location, PHP_URL_QUERY);
            $rebuilt = $url . (is_string($path) && $path !== '' ? $path : '/');
            if (is_string($query) && $query !== '') {
                $rebuilt .= '?' . $query;
            }
            return $rebuilt;
        }, 99);
    }

    /**
     * Hosts of the site being copied in: the job's own record plus whatever address the imported rows hold.
     *
     * @param array<string, mixed> $job
     * @return array<int, string>
     */
    private static function source_hosts($job) {
        global $wpdb;
        $urls = array();
        foreach (array('old_url', 'pull_url') as $key) {
            if (!empty($job[$key])) {
                $urls[] = (string) $job[$key];
            }
        }
        $stored = $wpdb->get_col("SELECT option_value FROM {$wpdb->options} WHERE option_name IN ('home', 'siteurl')");
        if (is_array($stored)) {
            $urls = array_merge($urls, $stored);
        }
        $hosts = array();
        foreach ($urls as $one) {
            $found = wp_parse_url((string) $one, PHP_URL_HOST);
            if (is_string($found) && $found !== '') {
                $hosts[] = strtolower($found);
            }
        }
        return array_values(array_unique($hosts));
    }

    /**
     * The job the screen should show. The file wins when the database import replaced the option.
     *
     * @return array<string, mixed>|null
     */
    public static function view() {
        $job = self::current_job();
        if (is_array($job)) {
            return $job;
        }
        $option = get_option(self::JOB);
        if (is_array($option) && isset($option['phase']) && $option['phase'] === 'error') {
            return self::open_job_secrets($option);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function step($job, $deadline) {
        if (in_array($job['phase'], array('files', 'db', 'replace', 'finish'), true)) {
            self::touch_maintenance();
        }
        $phase = (string) $job['phase'];
        $seen = isset($job['logged_phase']) ? (string) $job['logged_phase'] : '';
        if ($seen !== $phase) {
            self::note($job, self::phase_label($phase) . '.');
            $job['logged_phase'] = $phase;
            self::save_job($job);
        }
        switch ($job['phase']) {
            case 'prepare':
                return self::prepare($job);
            case 'dump':
                return self::dump($job, $deadline);
            case 'encrypt':
                return self::encrypt($job);
            case 'archive':
                return self::archive($job, $deadline, false);
            case 'archive_inc':
                return self::archive($job, $deadline, true);
            case 'checksum':
                return self::checksum($job);
            case 'bundle':
                return self::bundle($job);
            case 'upload':
                return self::upload($job);
            case 'retain':
                return self::retain($job);
            case 'report':
                return self::report($job);
            case 'pull':
                return self::pull($job, $deadline);
            case 'fetch':
                return self::fetch($job);
            case 'verify':
                return self::verify($job);
            case 'decrypt':
                return self::decrypt($job);
            case 'files':
                return self::restore_files($job, $deadline);
            case 'db':
                return self::restore_db($job, $deadline);
            case 'replace':
                return self::replace_urls($job, $deadline);
            case 'finish':
                return self::finish($job);
            default:
                return self::fail($job, 'Unknown job phase.');
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function prepare($job) {
        $settings = Vault_Warp_Options::get();
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        Vault_Warp_Paths::protect(Vault_Warp_Paths::storage_dir());
        $parent = '';
        if (!empty($job['incremental']) && $job['reason'] !== 'pre-update') {
            $parent = self::latest_inventory_id();
            if ($parent === '') {
                $job['incremental'] = 0;
                Vault_Warp_Log::write('No earlier file list. This run copies every file.');
            }
        } else {
            $job['incremental'] = 0;
        }
        $job['parent_id'] = $parent;
        $job['anonymized'] = !empty($settings['anonymize']) ? 1 : 0;
        $wanted = isset($job['components']) && is_array($job['components']) ? $job['components'] : self::default_components();
        $plan = array();
        foreach (self::component_plan($settings) as $comp) {
            if (in_array($comp['name'], $wanted, true)) {
                $plan[] = $comp;
            }
        }
        $want_db = in_array('database', $wanted, true);
        if (!$want_db && !$plan) {
            return self::fail($job, 'Choose the database or at least one group of files.');
        }
        if (!$plan) {
            $job['incremental'] = 0;
        }
        $state = array(
            'dump_started' => 0,
            'table_i' => 0,
            'pk' => '',
            'comp_i' => 0,
            'stack' => array(),
            'components' => $plan,
        );
        self::save_state($dir, $state);
        $manifest = self::blank_manifest($job, $settings);
        self::write_manifest($dir, $manifest);
        if ($want_db) {
            $job['phase'] = 'dump';
        } elseif (!empty($job['incremental'])) {
            $job['phase'] = 'archive_inc';
        } else {
            $job['phase'] = 'archive';
        }
        $destinations = implode(',', self::job_destinations($job));
        self::note($job, 'Prepared a ' . (!empty($job['incremental']) ? 'changes' : 'full') . ' backup. Destinations: ' . $destinations . '.');
        self::save_job($job);
        return $job;
    }

    /**
     * Files still to pack follow the database. A database-only backup skips that.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function after_database($job) {
        $state = self::state(Vault_Warp_Paths::set_dir($job['id']));
        $files = isset($state['components']) && is_array($state['components']) && $state['components'];
        if (!$files) {
            $job['phase'] = 'checksum';
            return $job;
        }
        $job['phase'] = !empty($job['incremental']) ? 'archive_inc' : 'archive';
        return $job;
    }

    private static function dump($job, $deadline) {
        global $wpdb;
        $settings = Vault_Warp_Options::get();
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $state = self::state($dir);
        $file = $dir . '/database.sql';
        if (empty($state['dump_started'])) {
            $state['tables'] = self::tables($settings);
            $fh = fopen($file, 'wb');
            if (!$fh) {
                return self::fail($job, 'Could not create the database dump.');
            }
            fwrite($fh, "-- Vault Warp dump\nSET foreign_key_checks = 0;\n");
            if (!empty($wpdb->charset) && preg_match('/^[A-Za-z0-9]+$/', $wpdb->charset)) {
                fwrite($fh, 'SET NAMES ' . $wpdb->charset . ";\n");
            }
            fclose($fh);
            Vault_Warp_Paths::private_file($file);
            $state['dump_started'] = 1;
            $state['table_i'] = 0;
            $state['pk'] = '';
        }
        $fh = fopen($file, 'ab');
        if (!$fh) {
            return self::fail($job, 'Could not append to the database dump.');
        }
        $tables = isset($state['tables']) ? $state['tables'] : array();
        while (time() < $deadline && $state['table_i'] < count($tables)) {
            $table = $tables[$state['table_i']];
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                $state['table_i']++;
                continue;
            }
            if (empty($state['schema'][$table])) {
                $create = $wpdb->get_row('SHOW CREATE TABLE `' . $table . '`', ARRAY_N);
                fwrite($fh, 'DROP TABLE IF EXISTS `' . $table . "`;\n");
                if ($create && isset($create[1])) {
                    fwrite($fh, $create[1] . ";\n");
                }
                $state['schema'][$table] = 1;
            }
            $pk = self::numeric_pk($table);
            if ($pk !== '' && $state['pk'] !== '') {
                $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $table . '` WHERE `' . $pk . '` > %d ORDER BY `' . $pk . '` ASC LIMIT 80', (int) $state['pk']), ARRAY_A);
            } elseif ($pk !== '') {
                $rows = $wpdb->get_results('SELECT * FROM `' . $table . '` ORDER BY `' . $pk . '` ASC LIMIT 80', ARRAY_A);
            } else {
                $offset = isset($state['offset'][$table]) ? (int) $state['offset'][$table] : 0;
                $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $table . '` LIMIT 80 OFFSET %d', $offset), ARRAY_A);
                $state['offset'][$table] = $offset;
            }
            if (!is_array($rows)) {
                fclose($fh);
                Vault_Warp_Paths::private_file($file);
                return self::fail($job, 'Database read failed on ' . $table . '.');
            }
            if (!$rows) {
                $state['table_i']++;
                $state['pk'] = '';
                continue;
            }
            foreach ($rows as $row) {
                if (!empty($settings['anonymize'])) {
                    $row = self::anonymize_row($table, $row, $wpdb->prefix);
                }
                if ($table === $wpdb->prefix . 'options' && isset($row['option_name'], $row['option_value']) && $row['option_name'] === Vault_Warp_Options::KEY) {
                    $row['option_value'] = Vault_Warp_Options::portable_value((string) $row['option_value']);
                }
                fwrite($fh, self::insert_sql($table, $row));
                if ($pk !== '' && isset($row[$pk])) {
                    $state['pk'] = (string) $row[$pk];
                }
            }
            if ($pk === '') {
                $state['offset'][$table] += count($rows);
            }
            if (count($rows) < 80) {
                $state['table_i']++;
                $state['pk'] = '';
            }
            if ($state['pk'] === '' && $pk !== '') {
                continue;
            }
        }
        fclose($fh);
        Vault_Warp_Paths::private_file($file);
        self::save_state($dir, $state);
        if ($state['table_i'] >= count($tables)) {
            if (!empty($settings['encrypt'])) {
                $job['phase'] = 'encrypt';
            } else {
                $job = self::after_database($job);
            }
            self::note($job, 'Copied ' . count($tables) . ' database tables.');
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function encrypt($job) {
        $settings = Vault_Warp_Options::get();
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $result = vault_warp_encrypt_file($dir . '/database.sql', $dir . '/database.sql.enc', (string) $settings['passphrase']);
        if ($result !== true) {
            return self::fail($job, $result);
        }
        unlink($dir . '/database.sql');
        $job['encrypted'] = 1;
        $job = self::after_database($job);
        self::save_job($job);
        Vault_Warp_Log::write('Encrypted the database archive.');
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @param bool $incremental
     * @return array<string, mixed>
     */
    private static function archive($job, $deadline, $incremental) {
        if (!class_exists('ZipArchive')) {
            return self::fail($job, 'PHP zip is not installed, so files cannot be packed.');
        }
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $state = self::state($dir);
        $components = isset($state['components']) ? $state['components'] : array();
        if ($incremental && empty($state['parent_map'])) {
            $parent_dir = Vault_Warp_Paths::set_dir($job['parent_id']);
            $raw = file_exists($parent_dir . '/files.json') ? file_get_contents($parent_dir . '/files.json') : '';
            $map = json_decode((string) $raw, true);
            if (!is_array($map)) {
                return self::fail($job, 'The earlier file list is missing. Run a full backup.');
            }
            $state['parent_map'] = $map;
        }
        if ($state['comp_i'] >= count($components)) {
            return self::finish_archive($job, $dir, $state, $incremental);
        }
        $comp = $components[$state['comp_i']];
        $zip_name = $incremental ? 'increment.zip' : $comp['zip'];
        $zip_path = $dir . '/' . $zip_name;
        $zip = new ZipArchive();
        if ($zip->open($zip_path, ZipArchive::CREATE) !== true) {
            return self::fail($job, 'Could not open ' . $zip_name);
        }
        $exclude = self::exclude_lines();
        if (empty($state['stack']) && empty($state['stack_ready'])) {
            $state['stack'] = self::initial_stack($comp);
            $state['stack_ready'] = 1;
            self::note($job, 'Packing ' . $comp['name'] . ' into ' . $zip_name . '.');
        }
        while (time() < $deadline && !empty($state['stack'])) {
            $top = count($state['stack']) - 1;
            $frame = $state['stack'][$top];
            if (!empty($frame['file'])) {
                self::add_file($zip, $frame['file'], $frame['rel'], $comp['prefix'], $dir, $incremental, $state);
                array_pop($state['stack']);
                continue;
            }
            if (!isset($frame['entries'])) {
                $entries = scandir($frame['dir']);
                $frame['entries'] = is_array($entries) ? array_values(array_diff($entries, array('.', '..'))) : array();
                $frame['index'] = 0;
                $state['stack'][$top] = $frame;
            }
            if ($frame['index'] >= count($frame['entries'])) {
                array_pop($state['stack']);
                continue;
            }
            $name = $frame['entries'][$frame['index']];
            $frame['index']++;
            $state['stack'][$top] = $frame;
            $full = $frame['dir'] . '/' . $name;
            $rel = $frame['rel'] === '' ? $name : $frame['rel'] . '/' . $name;
            $keep_code = in_array($comp['name'], array('plugins', 'themes', 'muplugins'), true);
            if (is_link($full) || (!$keep_code && self::excluded($rel, $exclude)) || self::in_storage($full)) {
                continue;
            }
            if (is_dir($full)) {
                $state['stack'][] = array('dir' => $full, 'rel' => $rel);
                continue;
            }
            if (is_file($full)) {
                self::add_file($zip, $full, $rel, $comp['prefix'], $dir, $incremental, $state);
            }
        }
        $zip->close();
        Vault_Warp_Paths::private_file($zip_path);
        if (empty($state['stack'])) {
            $bytes = is_file($zip_path) ? (int) filesize($zip_path) : 0;
            self::note($job, 'Packed ' . $comp['name'] . ' (' . $bytes . ' bytes).');
            $state['comp_i']++;
            $state['stack_ready'] = 0;
        }
        self::save_state($dir, $state);
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param string $dir
     * @param array<string, mixed> $state
     * @param bool $incremental
     * @return array<string, mixed>
     */
    private static function finish_archive($job, $dir, $state, $incremental) {
        if ($incremental) {
            $parent = isset($state['parent_map']) && is_array($state['parent_map']) ? $state['parent_map'] : array();
            $seen = array();
            if (file_exists($dir . '/seen.txt')) {
                $lines = file($dir . '/seen.txt', FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $seen[$line] = true;
                    }
                }
            }
            $changed = array();
            if (file_exists($dir . '/changed.jsonl')) {
                $lines = file($dir . '/changed.jsonl', FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $row = json_decode($line, true);
                        if (is_array($row) && isset($row['p'])) {
                            $changed[$row['p']] = array('size' => $row['s'], 'sha256' => $row['h']);
                        }
                    }
                }
            }
            $deleted = array();
            $merged = $parent;
            foreach ($parent as $path => $meta) {
                if (!isset($seen[$path])) {
                    $deleted[] = $path;
                    unset($merged[$path]);
                }
            }
            foreach ($changed as $path => $meta) {
                $merged[$path] = $meta;
            }
            Vault_Warp_Paths::write_private($dir . '/files.json', wp_json_encode($merged));
            Vault_Warp_Paths::write_private($dir . '/increment.json', wp_json_encode(array(
                'parent_id' => $job['parent_id'],
                'deleted' => $deleted,
            )));
        } else {
            $map = array();
            if (file_exists($dir . '/files.jsonl')) {
                $lines = file($dir . '/files.jsonl', FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $row = json_decode($line, true);
                        if (is_array($row) && isset($row['p'])) {
                            $map[$row['p']] = array('size' => $row['s'], 'sha256' => $row['h']);
                        }
                    }
                }
            }
            Vault_Warp_Paths::write_private($dir . '/files.json', wp_json_encode($map));
        }
        unset($state['parent_map']);
        self::save_state($dir, $state);
        $job['phase'] = 'checksum';
        self::save_job($job);
        return $job;
    }

    /**
     * @param ZipArchive $zip
     * @param string $full
     * @param string $rel
     * @param string $prefix
     * @param string $dir
     * @param bool $incremental
     * @param array<string, mixed> $state
     */
    private static function add_file($zip, $full, $rel, $prefix, $dir, $incremental, &$state) {
        $rel = str_replace('\\', '/', $rel);
        $key = $prefix . '/' . $rel;
        $hash = hash_file('sha256', $full);
        $size = filesize($full);
        Vault_Warp_Paths::write_private($dir . '/seen.txt', $key . "\n", FILE_APPEND);
        if ($incremental) {
            $parent = isset($state['parent_map'][$key]) ? $state['parent_map'][$key] : null;
            $same = is_array($parent) && isset($parent['sha256']) && $parent['sha256'] === $hash && (int) $parent['size'] === (int) $size;
            if ($same) {
                return;
            }
            $zip->addFile($full, $key);
            Vault_Warp_Paths::write_private($dir . '/changed.jsonl', wp_json_encode(array('p' => $key, 's' => $size, 'h' => $hash)) . "\n", FILE_APPEND);
            return;
        }
        $zip->addFile($full, $rel);
        Vault_Warp_Paths::write_private($dir . '/files.jsonl', wp_json_encode(array('p' => $key, 's' => $size, 'h' => $hash)) . "\n", FILE_APPEND);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function checksum($job) {
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        $files = array();
        foreach (self::payload_names() as $name) {
            $path = $dir . '/' . $name;
            if (!file_exists($path)) {
                continue;
            }
            $files[$name] = array(
                'sha256' => hash_file('sha256', $path),
                'bytes' => filesize($path),
            );
        }
        $manifest['files'] = $files;
        foreach ($files as $name => $info) {
            self::note($job, 'Checksum ' . $name . ' ' . (isset($info['bytes']) ? (int) $info['bytes'] : 0) . ' bytes.');
        }
        $manifest['complete'] = true;
        $manifest['incremental'] = !empty($job['incremental']);
        $manifest['parent_id'] = isset($job['parent_id']) ? $job['parent_id'] : '';
        $manifest['encrypted'] = !empty($job['encrypted']);
        $manifest['anonymized'] = !empty($job['anonymized']);
        self::write_manifest($dir, $manifest);
        $job['phase'] = 'bundle';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function bundle($job) {
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        if (!class_exists('ZipArchive')) {
            return self::fail($job, 'PHP zip is not installed, so the download bundle cannot be built.');
        }
        $zip = new ZipArchive();
        if ($zip->open($dir . '/bundle.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return self::fail($job, 'Could not create the download bundle.');
        }
        $manifest = self::read_manifest($dir);
        $zip->addFile($dir . '/manifest.json', 'manifest.json');
        foreach ($manifest['files'] as $name => $info) {
            if (vault_warp_safe_filename($name) && file_exists($dir . '/' . $name)) {
                $zip->addFile($dir . '/' . $name, $name);
            }
        }
        $zip->close();
        $bundle = $dir . '/bundle.zip';
        Vault_Warp_Paths::private_file($bundle);
        self::note($job, 'Packed the download (' . (is_file($bundle) ? (int) filesize($bundle) : 0) . ' bytes).');
        $job['phase'] = 'upload';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function upload($job) {
        $settings = Vault_Warp_Options::get();
        $destinations = self::job_destinations($job);
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        $files = array_keys($manifest['files']);
        $files[] = 'manifest.json';
        $dest_i = isset($job['up_dest']) ? (int) $job['up_dest'] : 0;
        $file_i = isset($job['up_file']) ? (int) $job['up_file'] : 0;
        if ($dest_i >= count($destinations)) {
            if (isset($job['type']) && $job['type'] === 'send') {
                return self::finish_send($job);
            }
            $job['phase'] = 'retain';
            self::save_job($job);
            return $job;
        }
        $dest = $destinations[$dest_i];
        if ($dest === 'local') {
            $job['up_dest'] = $dest_i + 1;
            $job['up_file'] = 0;
            self::clear_upload_state($job);
            self::save_job($job);
            return $job;
        }
        if ($file_i >= count($files)) {
            $job['up_dest'] = $dest_i + 1;
            $job['up_file'] = 0;
            self::clear_upload_state($job);
            self::save_job($job);
            return $job;
        }
        $name = $files[$file_i];
        $local = $dir . '/' . $name;
        $size = is_file($local) ? (int) filesize($local) : 0;
        $offset_now = isset($job['up_offset']) ? (int) $job['up_offset'] : 0;
        $mark = isset($job['up_mark']) ? (int) $job['up_mark'] : 0;
        if ($mark === 0) {
            $job['up_mark'] = time();
            self::save_job($job);
        } elseif ((time() - $mark) > 120) {
            if (!isset($job['type']) || $job['type'] !== 'send') {
                self::record_catalog($job, array('local'));
            }
            return self::fail($job, 'Sending ' . $name . ' to ' . $dest . ' stopped at byte ' . $offset_now . ' of ' . $size . '. The copy on this server is kept.');
        }
        $state = array(
            'offset' => $offset_now,
            'upload_id' => isset($job['up_id']) ? $job['up_id'] : '',
            'parts' => isset($job['up_parts']) ? $job['up_parts'] : array(),
            'session' => isset($job['up_session']) ? $job['up_session'] : '',
        );
        self::note($job, 'Sending ' . $name . ' to ' . $dest . ' at byte ' . $offset_now . ' of ' . $size . '.');
        $result = Vault_Warp_Storage::upload_chunk($dest, $settings, $job['id'], $name, $local, $state);
        if (!empty($result['error'])) {
            return self::fail($job, $result['error']);
        }
        if (empty($result['done'])) {
            $next_offset = isset($result['offset']) ? (int) $result['offset'] : 0;
            if ($next_offset > (int) $state['offset']) {
                $job['up_mark'] = time();
            }
            $job['up_offset'] = $next_offset;
            $job['up_id'] = isset($result['upload_id']) ? $result['upload_id'] : '';
            $job['up_parts'] = isset($result['parts']) ? $result['parts'] : array();
            $job['up_session'] = isset($result['session']) ? $result['session'] : '';
            self::note($job, 'Sent ' . $name . ' to ' . $dest . '. Now at byte ' . $next_offset . ' of ' . $size . '.');
            self::save_job($job);
            return $job;
        }
        self::note($job, 'Finished ' . $name . ' to ' . $dest . ' (' . $size . ' bytes).');
        if (!empty($result['file_id'])) {
            if (!isset($job['remote']) || !is_array($job['remote'])) {
                $job['remote'] = array();
            }
            if (!isset($job['remote'][$dest])) {
                $job['remote'][$dest] = array();
            }
            $job['remote'][$dest][$name] = $result['file_id'];
        }
        $job['up_file'] = $file_i + 1;
        self::clear_upload_state($job);
        self::save_job($job);
        return $job;
    }

    /**
     * Where this backup is copied. A manual run stays on this server unless remote was requested.
     *
     * @param array<string, mixed> $job
     * @return array<int, string>
     */
    private static function job_destinations($job) {
        $settings = Vault_Warp_Options::get();
        $saved = isset($settings['destinations']) && is_array($settings['destinations']) ? array_values($settings['destinations']) : array('local');
        if (!$saved) {
            $saved = array('local');
        }
        if (!isset($job['send_remote'])) {
            return $saved;
        }
        if (empty($job['send_remote'])) {
            return array('local');
        }
        if (!in_array('local', $saved, true)) {
            array_unshift($saved, 'local');
        }
        return $saved;
    }

    private static function clear_upload_state(&$job) {
        $job['up_offset'] = 0;
        $job['up_id'] = '';
        $job['up_parts'] = array();
        $job['up_session'] = '';
        $job['up_mark'] = 0;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function retain($job) {
        self::record_catalog($job, self::job_destinations($job));
        $settings = Vault_Warp_Options::get();
        $zone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $local_rules = array(
            'daily' => $settings['retention_daily'],
            'weekly' => $settings['retention_weekly'],
            'monthly' => $settings['retention_monthly'],
            'yearly' => $settings['retention_yearly'],
            'timezone' => $zone,
        );
        $remote_rules = array(
            'daily' => $settings['remote_retention_daily'],
            'weekly' => $settings['remote_retention_weekly'],
            'monthly' => $settings['remote_retention_monthly'],
            'yearly' => $settings['remote_retention_yearly'],
            'timezone' => $zone,
        );
        $protected = array($job['id'], (string) $settings['pull_backup']);
        foreach (Vault_Warp_Options::catalog() as $row) {
            if (!empty($row['pinned']) && !empty($row['id'])) {
                $protected[] = (string) $row['id'];
            }
        }
        $catalog = Vault_Warp_Options::catalog();
        $local_drop = vault_warp_retention_plan($catalog, $local_rules, time(), $protected);
        $remote_drop = vault_warp_retention_plan($catalog, $remote_rules, time(), $protected);
        $flag = isset($settings['remote_can_delete']) ? (string) $settings['remote_can_delete'] : '';
        $can_delete = $flag !== '0';
        if (!$can_delete && $remote_drop) {
            Vault_Warp_Log::write('Remote retention was skipped. This remote user cannot delete files.');
            $remote_drop = array();
        }
        $rows = array();
        foreach ($catalog as $row) {
            if (!empty($row['id'])) {
                $rows[$row['id']] = $row;
            }
        }
        foreach ($local_drop as $id) {
            if (!isset($rows[$id]) || !self::copy_present($rows[$id], 'local')) {
                continue;
            }
            $dir = Vault_Warp_Paths::storage_dir() . '/sets/' . $id;
            if (is_dir($dir)) {
                Vault_Warp_Paths::delete_tree($dir);
            }
            $rows[$id]['local_kept'] = 0;
            Vault_Warp_Log::write('Removed the local copy of ' . $id);
        }
        foreach ($remote_drop as $id) {
            if (!isset($rows[$id]) || !self::copy_present($rows[$id], 'remote')) {
                continue;
            }
            $files = isset($rows[$id]['files']) && is_array($rows[$id]['files']) ? $rows[$id]['files'] : array();
            $files[] = 'manifest.json';
            $destinations = isset($rows[$id]['destinations']) && is_array($rows[$id]['destinations']) ? $rows[$id]['destinations'] : array();
            $delete_error = '';
            foreach ($destinations as $dest) {
                if ($dest === 'local') {
                    continue;
                }
                $meta = isset($rows[$id]['remote'][$dest]) ? $rows[$id]['remote'][$dest] : array();
                $one = Vault_Warp_Storage::delete_remote($dest, $settings, $id, $files, $meta);
                if ($one !== '') {
                    $delete_error = $one;
                }
            }
            if ($delete_error !== '') {
                Vault_Warp_Log::write('Could not delete the remote copy of ' . $id . '. ' . $delete_error);
                continue;
            }
            $rows[$id]['remote_kept'] = 0;
            Vault_Warp_Log::write('Removed the remote copy of ' . $id);
        }
        foreach ($rows as $id => $row) {
            $local_here = self::copy_present($row, 'local');
            $remote_here = self::copy_present($row, 'remote');
            if (!$local_here && !$remote_here) {
                Vault_Warp_Options::remove_backup($id);
                continue;
            }
            Vault_Warp_Options::add_backup($row);
        }
        $job['phase'] = 'report';
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $row
     * @param string $place local or remote
     * @return bool
     */
    private static function copy_present($row, $place) {
        if ($place === 'local') {
            if (isset($row['local_kept'])) {
                return !empty($row['local_kept']);
            }
            $destinations = isset($row['destinations']) && is_array($row['destinations']) ? $row['destinations'] : array();
            if (in_array('local', $destinations, true)) {
                return true;
            }
            $id = isset($row['id']) ? (string) $row['id'] : '';
            return $id !== '' && is_dir(Vault_Warp_Paths::storage_dir() . '/sets/' . $id);
        }
        if (isset($row['remote_kept'])) {
            return !empty($row['remote_kept']);
        }
        $destinations = isset($row['destinations']) && is_array($row['destinations']) ? $row['destinations'] : array();
        foreach ($destinations as $dest) {
            if ($dest !== 'local') {
                return true;
            }
        }
        return false;
    }

    /**
     * Record that an existing local backup was copied to the remote, and leave the local files in place.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function finish_send($job) {
        $row = Vault_Warp_Options::find_backup($job['id']);
        if (!is_array($row)) {
            $row = array(
                'id' => $job['id'],
                'time' => isset($job['created']) ? (int) $job['created'] : time(),
            );
        }
        $destinations = isset($row['destinations']) && is_array($row['destinations']) ? $row['destinations'] : array();
        if (!in_array('local', $destinations, true)) {
            $destinations[] = 'local';
        }
        foreach (self::job_destinations($job) as $dest) {
            if (!in_array($dest, $destinations, true)) {
                $destinations[] = $dest;
            }
        }
        $row['destinations'] = $destinations;
        $row['local_kept'] = 1;
        $row['remote_kept'] = 1;
        if (!empty($job['remote']) && is_array($job['remote'])) {
            $row['remote'] = $job['remote'];
        }
        Vault_Warp_Options::add_backup($row);
        Vault_Warp_Log::write($job['id'] . ' Copied ' . Vault_Warp_Options::backup_name($job['id']) . ' to remote storage.');
        $dir = Vault_Warp_Paths::storage_dir() . '/sets/' . $job['id'];
        if (is_dir($dir)) {
            Vault_Warp_Paths::write_private($dir . '/log.txt', Vault_Warp_Log::for_job($job['id']));
        }
        self::send_report($job, true, '');
        set_transient('vault_warp_flash', array('Copied the backup to remote storage.'), 120);
        delete_option(self::JOB);
        self::delete_job_file();
        $job['phase'] = 'done';
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function report($job) {
        $settings = Vault_Warp_Options::get();
        $settings['last_success'] = time();
        Vault_Warp_Options::update($settings);
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        Vault_Warp_Log::write($job['id'] . ' Finished backup ' . Vault_Warp_Options::backup_name($job['id']) . '.');
        $log = Vault_Warp_Log::for_job($job['id']);
        Vault_Warp_Paths::write_private($dir . '/log.txt', $log);
        self::send_report($job, true, '');
        if (!in_array('local', $settings['destinations'], true)) {
            Vault_Warp_Paths::delete_tree($dir);
        }
        set_transient('vault_warp_flash', array('Backup ' . Vault_Warp_Options::backup_name($job['id']) . ' finished.'), 120);
        delete_option(self::JOB);
        self::delete_job_file();
        $job['phase'] = 'done';
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function pull($job, $deadline) {
        $base = rtrim($job['pull_url'], '/');
        if (!vault_warp_public_https_url($base)) {
            return self::fail($job, 'The source address is not a public HTTPS site.');
        }
        $job['backup_id'] = $job['id'];
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $state = self::state($dir);
        if (empty($state['pull_files'])) {
            $response = wp_safe_remote_get($base . '/wp-json/vault-warp/v1/pull', array(
                'headers' => array('X-Vault-Warp-Key' => $job['pull_key']),
                'timeout' => 60,
                'redirection' => 0,
            ));
            if (is_wp_error($response)) {
                return self::fail($job, $response->get_error_message());
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if ($code >= 300 || !is_array($data) || empty($data['files'])) {
                return self::fail($job, 'The other site did not share a backup. HTTP ' . $code);
            }
            $state['pull_files'] = $data['files'];
            $state['pull_i'] = 0;
            $state['pull_offset'] = 0;
            if (!empty($data['database_passphrase']) && is_string($data['database_passphrase'])) {
                $job['source_passphrase'] = $data['database_passphrase'];
                self::note($job, 'The source site included the database passphrase for this copy.');
            }
            $host = (string) wp_parse_url($base, PHP_URL_HOST);
            self::note($job, 'The other site ' . $host . ' offered ' . count($data['files']) . ' files.');
            self::save_state($dir, $state);
            self::save_job($job);
            return $job;
        }
        $files = $state['pull_files'];
        $index = (int) $state['pull_i'];
        if ($index >= count($files)) {
            wp_safe_remote_post($base . '/wp-json/vault-warp/v1/pull-done', array(
                'headers' => array('X-Vault-Warp-Key' => isset($job['pull_key']) ? (string) $job['pull_key'] : ''),
                'timeout' => 20,
                'redirection' => 0,
            ));
            unset($job['pull_key']);
            $job['phase'] = 'verify';
            self::note($job, 'All files are on this server. Checking them before the restore.');
            self::save_job($job);
            return $job;
        }
        $file = $files[$index];
        $name = isset($file['name']) ? $file['name'] : '';
        if (!vault_warp_safe_filename($name)) {
            return self::fail($job, 'The other site offered an unsafe file name.');
        }
        $offset = (int) $state['pull_offset'];
        self::note($job, 'Copying ' . $name . ' from the other site at byte ' . $offset . '.');
        $timeout = max(8, $deadline - time());
        $response = wp_safe_remote_get($base . '/wp-json/vault-warp/v1/pull-bytes?file=' . rawurlencode($name) . '&offset=' . $offset, array(
            'headers' => array('X-Vault-Warp-Key' => $job['pull_key']),
            'timeout' => $timeout,
            'redirection' => 0,
        ));
        if (is_wp_error($response)) {
            return self::fail($job, $response->get_error_message());
        }
        if ((int) wp_remote_retrieve_response_code($response) >= 300) {
            return self::fail($job, 'Download from the other site failed for ' . $name);
        }
        $body = (string) wp_remote_retrieve_body($response);
        $target = Vault_Warp_Paths::set_dir($job['backup_id']) . '/' . $name;
        Vault_Warp_Paths::write_private($target, $body, $offset === 0 ? 0 : FILE_APPEND);
        $offset += strlen($body);
        $total = (int) wp_remote_retrieve_header($response, 'x-vault-warp-size');
        if ($total > 0) {
            $state['pull_size'] = $total;
        }
        if ($body === '' || ($total > 0 && $offset >= $total) || strlen($body) < 4194304) {
            $state['pull_i'] = $index + 1;
            $state['pull_offset'] = 0;
        } else {
            $state['pull_offset'] = $offset;
        }
        self::save_state(Vault_Warp_Paths::set_dir($job['backup_id']), $state);
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function fetch($job) {
        $id = $job['backup_id'];
        if (!vault_warp_safe_id($id)) {
            return self::fail($job, 'That backup id is not valid.');
        }
        $row = Vault_Warp_Options::find_backup($id);
        $dir = Vault_Warp_Paths::set_dir($id);
        if (file_exists($dir . '/manifest.json')) {
            $job['phase'] = 'verify';
            self::save_job($job);
            return $job;
        }
        if (!$row) {
            return self::fail($job, 'That backup is not in the catalog.');
        }
        $dest = '';
        $destinations = isset($row['destinations']) ? $row['destinations'] : array();
        foreach ($destinations as $candidate) {
            if ($candidate !== 'local') {
                $dest = $candidate;
                break;
            }
        }
        if ($dest === '') {
            return self::fail($job, 'The backup files are not on this server.');
        }
        $files = isset($row['files']) ? $row['files'] : array();
        if (!in_array('manifest.json', $files, true)) {
            array_unshift($files, 'manifest.json');
        }
        $index = isset($job['fetch_i']) ? (int) $job['fetch_i'] : 0;
        if ($index >= count($files)) {
            $job['phase'] = 'verify';
            self::save_job($job);
            return $job;
        }
        $name = $files[$index];
        if (!vault_warp_safe_filename($name)) {
            return self::fail($job, 'Refusing to fetch ' . $name);
        }
        $meta = isset($row['remote'][$dest]) ? $row['remote'][$dest] : array();
        $state = array('offset' => isset($job['fetch_offset']) ? (int) $job['fetch_offset'] : 0);
        $result = Vault_Warp_Storage::download_chunk($dest, Vault_Warp_Options::get(), $id, $name, $dir . '/' . $name, $state, $meta);
        if (!empty($result['error'])) {
            return self::fail($job, $result['error']);
        }
        if (empty($result['done'])) {
            $job['fetch_offset'] = isset($result['offset']) ? $result['offset'] : 0;
            self::save_job($job);
            return $job;
        }
        $job['fetch_i'] = $index + 1;
        $job['fetch_offset'] = 0;
        self::save_job($job);
        return $job;
    }

    /**
     * Backups written before the rename keep the previous product id.
     *
     * @param mixed $manifest
     * @return bool
     */
    private static function known_archive($manifest) {
        if (!is_array($manifest) || (int) (isset($manifest['format']) ? $manifest['format'] : 0) !== 1) {
            return false;
        }
        $product = isset($manifest['product']) ? (string) $manifest['product'] : '';
        return $product === 'vault-warp' || $product === 'holdfast';
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function verify($job) {
        $id = $job['backup_id'] !== '' ? $job['backup_id'] : $job['id'];
        $dir = Vault_Warp_Paths::set_dir($id);
        $manifest = self::read_manifest($dir);
        if (!self::known_archive($manifest)) {
            return self::fail($job, 'This archive is not a Vault Warp backup.');
        }
        $names = array_keys(isset($manifest['files']) ? $manifest['files'] : array());
        $index = isset($job['verify_i']) ? (int) $job['verify_i'] : 0;
        if ($index >= count($names)) {
            $job['phase'] = !empty($manifest['encrypted']) ? 'decrypt' : 'files';
            $job['backup_id'] = $id;
            self::save_job($job);
            return $job;
        }
        $name = $names[$index];
        if (!vault_warp_safe_filename($name) || !file_exists($dir . '/' . $name)) {
            return self::fail($job, 'Missing ' . $name . ' in the backup.');
        }
        $expect = isset($manifest['files'][$name]['sha256']) ? (string) $manifest['files'][$name]['sha256'] : '';
        $actual = hash_file('sha256', $dir . '/' . $name);
        if ($expect === '' || !hash_equals($expect, $actual)) {
            return self::fail($job, 'Checksum mismatch for ' . $name);
        }
        $job['verify_i'] = $index + 1;
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function decrypt($job) {
        $dir = Vault_Warp_Paths::set_dir($job['backup_id']);
        $enc = $dir . '/database.sql.enc';
        if (!is_file($enc)) {
            $job['phase'] = 'files';
            self::save_job($job);
            return $job;
        }
        $typed = isset($job['passphrase']) ? (string) $job['passphrase'] : '';
        $from_source = isset($job['source_passphrase']) ? (string) $job['source_passphrase'] : '';
        $settings = Vault_Warp_Options::get();
        $saved = isset($settings['passphrase']) ? (string) $settings['passphrase'] : '';
        $tries = array();
        if ($typed !== '') {
            $tries['typed'] = $typed;
        }
        if ($from_source !== '' && !in_array($from_source, $tries, true)) {
            $tries['source'] = $from_source;
        }
        if ($saved !== '' && !in_array($saved, $tries, true)) {
            $tries['saved'] = $saved;
        }
        if (!$tries) {
            return self::fail($job, 'This database is encrypted. The passphrase box was empty, and the Files tab has no passphrase saved.');
        }
        $last = 'The passphrase did not decrypt this archive.';
        foreach ($tries as $which => $pass) {
            $result = vault_warp_decrypt_file($enc, $dir . '/database.sql', $pass);
            if ($result === true) {
                if ($which === 'source' && $typed !== '') {
                    self::note($job, 'The typed passphrase did not match. Used the passphrase from the source site.');
                } elseif ($which === 'source') {
                    self::note($job, 'Decrypted the database with the passphrase from the source site.');
                } elseif ($which === 'saved' && $typed !== '') {
                    self::note($job, 'The typed passphrase did not match. Used the passphrase saved on the Files tab.');
                } elseif ($which === 'saved') {
                    self::note($job, 'Decrypted the database with the passphrase saved on the Files tab.');
                }
                unset($job['passphrase'], $job['source_passphrase']);
                $job['phase'] = 'files';
                self::save_job($job);
                return $job;
            }
            $last = is_string($result) ? $result : $last;
        }
        if (isset($tries['saved']) && count($tries) > 1) {
            $last = 'Neither the typed passphrase nor the one saved on the Files tab decrypted this archive.';
        } elseif (isset($tries['saved'])) {
            $last = 'The passphrase saved on the Files tab did not decrypt this archive.';
        } elseif ($typed !== '' && $from_source !== '') {
            $last = 'Neither the typed passphrase nor the one stored on the source site decrypted this archive.';
        }
        return self::fail($job, $last);
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function restore_files($job, $deadline) {
        $dir = Vault_Warp_Paths::set_dir($job['backup_id']);
        $manifest = self::read_manifest($dir);
        if (!isset($job['chain'])) {
            $job['chain'] = self::chain($job['backup_id']);
            $job['chain_i'] = 0;
            $job['zip_slot'] = 0;
            $job['zip_i'] = 0;
            $job['delete_i'] = 0;
        }
        $wants_files = false;
        foreach (self::file_components() as $component) {
            if (in_array($component, $job['components'], true)) {
                $wants_files = true;
                break;
            }
        }
        if (in_array('plugins', $job['components'], true)) {
            self::arm_plugin_guard();
            if (empty($job['vault_warp_checked'])) {
                self::decide_vault_warp($job);
            }
        }
        if (!$wants_files) {
            $job['phase'] = 'db';
            self::save_job($job);
            return $job;
        }
        if ($job['chain_i'] >= count($job['chain'])) {
            $job['phase'] = 'db';
            self::save_job($job);
            return $job;
        }
        $current = $job['chain'][$job['chain_i']];
        $current_dir = Vault_Warp_Paths::set_dir($current);
        $current_manifest = self::read_manifest($current_dir);
        if (empty($current_manifest['product'])) {
            return self::fail($job, 'Backup ' . $current . ' is not on this server. Restore the full backup it depends on first.');
        }
        if (!empty($current_manifest['incremental'])) {
            $deleted = array();
            if (file_exists($current_dir . '/increment.json')) {
                $info = json_decode((string) file_get_contents($current_dir . '/increment.json'), true);
                if (is_array($info) && isset($info['deleted'])) {
                    $deleted = $info['deleted'];
                }
            }
            $done = self::extract_increment($current_dir . '/increment.zip', (int) $job['zip_i'], $deadline, function ($name) use ($job) {
                return self::restore_this_entry($name, $job);
            });
            if (is_string($done)) {
                return self::fail($job, $done);
            }
            if ($done >= 0) {
                $job['zip_i'] = $done;
                self::save_job($job);
                return $job;
            }
            $delete_i = (int) $job['delete_i'];
            while ($delete_i < count($deleted) && time() < $deadline) {
                if (self::restore_this_entry($deleted[$delete_i], $job)) {
                    self::delete_mapped($deleted[$delete_i]);
                }
                $delete_i++;
            }
            $job['delete_i'] = $delete_i;
            if ($delete_i < count($deleted)) {
                self::save_job($job);
                return $job;
            }
        } else {
            $slots = array(
                'plugins' => 'plugins.zip',
                'themes' => 'themes.zip',
                'uploads' => 'uploads.zip',
                'muplugins' => 'muplugins.zip',
                'extra' => 'extra.zip',
            );
            $names = array_keys($slots);
            $slot = (int) $job['zip_slot'];
            if ($slot >= count($names)) {
                $job['chain_i']++;
                $job['zip_slot'] = 0;
                $job['zip_i'] = 0;
                $job['delete_i'] = 0;
                self::save_job($job);
                return $job;
            }
            $component = $names[$slot];
            $selected = in_array($component, $job['components'], true);
            $zip_path = $current_dir . '/' . $slots[$component];
            $subset = $component === 'plugins' && !empty($job['plugin_slugs']) && is_array($job['plugin_slugs']);
            if (!empty($job['clean']) && $selected && $subset && empty($job['plugin_clean_noted'])) {
                $job['plugin_clean_noted'] = 1;
                self::note($job, 'Other plugins stay. Only the plugins you picked are replaced.');
            }
            if (!empty($job['clean']) && $selected && !$subset && $component !== 'extra' && empty($job['cleaned'][$component])) {
                if (self::clean_component($job, $component, $deadline) !== true) {
                    self::save_job($job);
                    return $job;
                }
                if (!isset($job['cleaned']) || !is_array($job['cleaned'])) {
                    $job['cleaned'] = array();
                }
                $job['cleaned'][$component] = 1;
            }
            if ((int) $job['zip_i'] === 0 && $selected && file_exists($zip_path)) {
                if ($subset) {
                    $count = count($job['plugin_slugs']);
                    self::note($job, 'Restoring ' . $count . ' plugin' . ($count === 1 ? '' : 's') . '.');
                } else {
                    self::note($job, 'Restoring ' . $component . '.');
                }
            }
            if (!$selected || !file_exists($zip_path)) {
                $job['zip_slot'] = $slot + 1;
                $job['zip_i'] = 0;
                self::save_job($job);
                return $job;
            }
            $root = self::component_root($component);
            $allow = null;
            if ($component === 'plugins') {
                $allow = function ($name) use ($job) {
                    return self::restore_this_plugin($name, $job);
                };
            }
            $next = self::extract_zip($zip_path, $root, (int) $job['zip_i'], $deadline, $allow);
            if (is_string($next)) {
                return self::fail($job, $next);
            }
            if ($next >= 0) {
                $job['zip_i'] = $next;
                self::save_job($job);
                return $job;
            }
            $job['zip_slot'] = $slot + 1;
            $job['zip_i'] = 0;
        }
        if (!empty($current_manifest['incremental'])) {
            $job['chain_i']++;
            $job['zip_i'] = 0;
            $job['delete_i'] = 0;
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function restore_db($job, $deadline) {
        if (!in_array('database', $job['components'], true)) {
            $job['phase'] = 'replace';
            self::save_job($job);
            return $job;
        }
        global $wpdb;
        $dir = Vault_Warp_Paths::set_dir($job['backup_id']);
        $sql_path = $dir . '/database.sql';
        if (!file_exists($sql_path)) {
            return self::fail($job, 'The database dump is not in this backup.');
        }
        self::snapshot_catalog($job);
        $carry_path = $dir . '/carry.sql';
        $buffer = file_exists($carry_path) ? (string) file_get_contents($carry_path) : '';
        $offset = isset($job['sql_offset']) ? (int) $job['sql_offset'] : 0;
        $sql_size = (int) filesize($sql_path);
        $target = isset($job['table_prefix']) && vault_warp_prefix_safe((string) $job['table_prefix'])
            ? (string) $job['table_prefix']
            : $wpdb->prefix;
        $site_prefix = isset($job['site_prefix']) && vault_warp_prefix_safe((string) $job['site_prefix'])
            ? (string) $job['site_prefix']
            : $wpdb->prefix;
        if ($target !== $site_prefix && empty($job['prefix_checked'])) {
            $ready = self::prefix_config_ready();
            if (is_wp_error($ready)) {
                return self::fail($job, $ready->get_error_message());
            }
            $job['prefix_checked'] = 1;
        }
        self::note($job, 'Restoring the database at byte ' . $offset . ' of ' . $sql_size . '.');
        $fh = fopen($sql_path, 'rb');
        if (!$fh) {
            return self::fail($job, 'Could not read the database dump.');
        }
        fseek($fh, $offset);
        $chunk = fread($fh, 524288);
        $job['sql_offset'] = ftell($fh);
        $at_end = $chunk === '' || feof($fh);
        fclose($fh);
        if ($chunk === false) {
            return self::fail($job, 'Could not read the database dump.');
        }
        $buffer .= $chunk;
        while (time() < $deadline) {
            $split = vault_warp_sql_next($buffer);
            if ($split[0] === null) {
                break;
            }
            $buffer = $split[1];
            $statement = $split[0];
            $trim = ltrim($statement);
            if ($trim === '' || strpos($trim, '--') === 0 || strpos($trim, '#') === 0) {
                continue;
            }
            if (empty($job['source_prefix'])) {
                $job['source_prefix'] = self::backup_prefix($job, $statement);
            }
            $source = isset($job['source_prefix']) ? (string) $job['source_prefix'] : '';
            if ($source !== '' && $source !== $target) {
                $rewritten = vault_warp_sql_retarget($statement, $source, $target);
                if ($rewritten !== $statement && empty($job['prefix_noted'])) {
                    self::note($job, 'Database tables from prefix ' . $source . ' are restored as ' . $target . '.');
                    $job['prefix_noted'] = 1;
                }
                $statement = $rewritten;
            }
            if (!vault_warp_sql_allowed($statement, $target)) {
                Vault_Warp_Paths::write_private($carry_path, $buffer);
                if (vault_warp_sql_allowed($statement)) {
                    $table = '';
                    if (preg_match('/`([A-Za-z0-9_]+)`/', $statement, $found_table)) {
                        $table = $found_table[1];
                    }
                    $which = $table !== '' ? 'table ' . $table : 'tables';
                    return self::fail($job, 'The backup writes ' . $which . ', which does not use the prefix ' . $target . '. Choose this site\'s prefix or type a new one on the restore form.');
                }
                Vault_Warp_Log::write('Refused statement: ' . substr(preg_replace('/\s+/', ' ', $statement), 0, 120));
                return self::fail($job, 'The dump contained a statement Vault Warp will not run.');
            }
            if (preg_match('/^(?:DROP TABLE(?: IF EXISTS)?|CREATE TABLE(?: IF NOT EXISTS)?)\s+`([A-Za-z0-9_]+)`/i', ltrim($statement), $found)) {
                if (!isset($job['dump_tables']) || !is_array($job['dump_tables'])) {
                    $job['dump_tables'] = array();
                }
                $job['dump_tables'][$found[1]] = 1;
            }
            $wpdb->query($statement);
            if (!empty($wpdb->last_error)) {
                $duplicate = stripos($wpdb->last_error, 'Duplicate entry') !== false
                    || stripos($wpdb->last_error, 'already exists') !== false;
                if (!$duplicate) {
                    Vault_Warp_Paths::write_private($carry_path, $buffer);
                    return self::fail($job, 'Database restore stopped: ' . $wpdb->last_error);
                }
                $wpdb->last_error = '';
            }
        }
        Vault_Warp_Paths::write_private($carry_path, $buffer);
        $pending = vault_warp_sql_next($buffer);
        if ($at_end && trim($buffer) === '') {
            if (!empty($job['clean']) && empty($job['tables_cleaned'])) {
                self::drop_extra_tables($job);
                $job['tables_cleaned'] = 1;
            }
            if ($target !== $site_prefix && empty($job['prefix_written'])) {
                $wrote = self::write_site_prefix($target);
                if (is_wp_error($wrote)) {
                    return self::fail($job, $wrote->get_error_message());
                }
                $switched = $wpdb->set_prefix($target);
                if (is_wp_error($switched)) {
                    return self::fail($job, 'The tables were restored, and wp-config.php was updated, but this request could not switch to prefix ' . $target . '.');
                }
                $job['prefix_written'] = 1;
                self::note($job, 'wp-config.php now uses table prefix ' . $target . '.');
            }
            $job['phase'] = 'replace';
            if (in_array('database', $job['components'], true) && self::should_clear_2fa($job)) {
                self::clear_admin_2fa();
            }
            if (file_exists($carry_path)) {
                unlink($carry_path);
            }
        } elseif ($at_end && $pending[0] === null && trim($buffer) !== '') {
            return self::fail($job, 'The database dump ended in the middle of a statement.');
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param int $deadline
     * @return array<string, mixed>
     */
    private static function replace_urls($job, $deadline) {
        $from = isset($job['old_url']) ? $job['old_url'] : '';
        $to = isset($job['new_url']) ? $job['new_url'] : '';
        if ($from === '') {
            $manifest = self::read_manifest(Vault_Warp_Paths::set_dir($job['backup_id']));
            if (!empty($manifest['home_url'])) {
                $from = (string) $manifest['home_url'];
                $job['old_url'] = $from;
            }
        }
        if ($from === '' || $from === $to || !in_array('database', $job['components'], true)) {
            $job['phase'] = 'finish';
            self::save_job($job);
            return $job;
        }
        global $wpdb;
        $tables = self::tables(array('tables' => array()));
        $table_i = isset($job['rep_table']) ? (int) $job['rep_table'] : 0;
        $offset = isset($job['rep_offset']) ? (int) $job['rep_offset'] : 0;
        if ($table_i >= count($tables)) {
            $job['phase'] = 'finish';
            self::save_job($job);
            return $job;
        }
        $table = $tables[$table_i];
        $pk = self::any_pk($table);
        if ($pk === '' || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            $job['rep_table'] = $table_i + 1;
            $job['rep_offset'] = 0;
            self::save_job($job);
            return $job;
        }
        $columns = array();
        $info = $wpdb->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        if (is_array($info)) {
            foreach ($info as $col) {
                $type = strtolower($col['Type']);
                if (preg_match('/char|text|blob|json/', $type)) {
                    $columns[] = $col['Field'];
                }
            }
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $table . '` LIMIT 30 OFFSET %d', $offset), ARRAY_A);
        if (!is_array($rows) || !$rows) {
            $job['rep_table'] = $table_i + 1;
            $job['rep_offset'] = 0;
            self::save_job($job);
            return $job;
        }
        foreach ($rows as $row) {
            if (time() >= $deadline) {
                break;
            }
            $changed = array();
            foreach ($columns as $column) {
                if (!isset($row[$column]) || !is_string($row[$column])) {
                    continue;
                }
                $updated = vault_warp_replace_text($row[$column], $from, $to);
                if ($updated !== $row[$column]) {
                    $changed[$column] = $updated;
                }
            }
            if ($changed && isset($row[$pk])) {
                $wpdb->update($table, $changed, array($pk => $row[$pk]));
            }
            $offset++;
        }
        $job['rep_offset'] = $offset;
        if (count($rows) < 30) {
            $job['rep_table'] = $table_i + 1;
            $job['rep_offset'] = 0;
        }
        self::save_job($job);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function finish($job) {
        self::keep_local_catalog($job);
        $dir = Vault_Warp_Paths::set_dir($job['backup_id']);
        $manifest = self::read_manifest($dir);
        if (!empty($manifest['encrypted']) && file_exists($dir . '/database.sql')) {
            unlink($dir . '/database.sql');
        }
        self::clear_maintenance();
        Vault_Warp_Paths::delete_inc_tmp();
        self::delete_job_file();
        self::disarm_plugin_guard();
        if (in_array(isset($job['type']) ? $job['type'] : '', array('restore', 'pull'), true) && in_array('database', $job['components'], true) && self::should_clear_2fa($job)) {
            self::clear_admin_2fa();
        }
        Vault_Warp_Log::write($job['id'] . ' Finished restoring ' . Vault_Warp_Options::backup_name($job['backup_id']) . '.');
        self::send_report($job, true, '');
        $kind = isset($job['type']) ? (string) $job['type'] : 'restore';
        if ($kind === 'pull') {
            self::remember_status('pull', 'Site copy complete', 'The site copy finished. Log in, then review the backup settings that came from the other site.');
            if (in_array('database', $job['components'], true)) {
                update_option('vault_warp_setup', time(), false);
            }
        } else {
            self::remember_status('restore', 'Restore complete', 'The restore finished. Close this window to use the site.');
        }
        set_transient('vault_warp_flash', array('Restore of ' . Vault_Warp_Options::backup_name($job['backup_id']) . ' finished.'), 120);
        delete_option(self::JOB);
        $job['phase'] = 'done';
        unset($job['passphrase'], $job['source_passphrase'], $job['pull_key']);
        return $job;
    }

    /**
     * A restored database still has the other site's authenticator codes.
     * Those codes do not match this server, so sign-in goes back to the password.
     *
     * @return int
     */
    public static function clear_admin_2fa() {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $wpdb->prefix)) {
            return 0;
        }
        $cleared = 0;
        foreach (array('wfls_2fa_secrets', 'wfls_passkeys') as $table) {
            $name = $wpdb->prefix . $table;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name));
            if ($found !== $name) {
                continue;
            }
            $cleared += (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . $name . '`');
            $wpdb->query('DELETE FROM `' . $name . '`');
        }
        $settings = $wpdb->prefix . 'wfls_settings';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $settings));
        if ($found === $settings) {
            $wpdb->query(
                'DELETE FROM `' . $settings . '` WHERE `name` = \'require-2fa.administrator\''
                . ' OR `name` = \'require-2fa-grace-period\''
                . ' OR `name` = \'require-2fa-grace-period-enabled\''
                . ' OR `name` LIKE \'required-2fa-role.%\''
                . ' OR `name` LIKE \'required-passkey-role.%\''
            );
        }
        $config = $wpdb->prefix . 'wfconfig';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $config));
        if ($found === $config) {
            $wpdb->query('UPDATE `' . $config . '` SET val = \'0\' WHERE name = \'loginSec_requireAdminTwoFactor\'');
        }
        $users = get_users(array(
            'role' => 'administrator',
            'fields' => array('ID'),
        ));
        if (is_array($users)) {
            foreach ($users as $user) {
                update_user_meta((int) $user->ID, 'vault_warp_2fa_reset', '1');
            }
        }
        if ($cleared > 0) {
            Vault_Warp_Log::write('Turned off two-factor sign-in. The password is enough until you set it up again.');
        }
        return $cleared;
    }

    /**
     * @param string $id
     */
    public static function delete_backup_files($id) {
        if (!vault_warp_safe_id($id)) {
            return;
        }
        $row = Vault_Warp_Options::find_backup($id);
        $settings = Vault_Warp_Options::get();
        if ($row && !empty($row['destinations'])) {
            $files = isset($row['files']) ? $row['files'] : array();
            $files[] = 'manifest.json';
            foreach ($row['destinations'] as $dest) {
                $meta = isset($row['remote'][$dest]) ? $row['remote'][$dest] : array();
                Vault_Warp_Storage::delete_remote($dest, $settings, $id, $files, $meta);
            }
        }
        $dir = Vault_Warp_Paths::storage_dir() . '/sets/' . $id;
        if (is_dir($dir)) {
            Vault_Warp_Paths::delete_tree($dir);
        }
    }

    /**
     * @param string $phase
     * @return string
     */
    /**
     * Parts a full restore replaces. Must-use plugins are included when that folder was packed.
     *
     * @return array<int, string>
     */
    public static function default_components() {
        return array('database', 'plugins', 'themes', 'uploads', 'muplugins', 'extra');
    }

    /**
     * File groups, in the order a restore writes them.
     *
     * @return array<int, string>
     */
    public static function file_components() {
        return array('plugins', 'themes', 'uploads', 'muplugins', 'extra');
    }

    /**
     * Steps and per-part bars for the screen while a job runs.
     *
     * @param array<string, mixed> $job
     * @return array{title:string,steps:array<int,array<string,string>>,bars:array<int,array<string,mixed>>}
     */
    public static function progress($job) {
        $phase = isset($job['phase']) ? (string) $job['phase'] : '';
        $type = isset($job['type']) ? (string) $job['type'] : '';
        if ($type === 'backup' || $type === 'send') {
            return self::backup_progress($job, $phase);
        }
        if ($type === 'pull') {
            return self::copy_progress($job, $phase);
        }
        return self::restore_progress($job, $phase);
    }

    /**
     * @param array<string, mixed> $job
     * @param string $phase
     * @return array{title:string,steps:array<int,array<string,string>>,bars:array<int,array<string,mixed>>}
     */
    private static function backup_progress($job, $phase) {
        if (isset($job['type']) && $job['type'] === 'send') {
            $bars = array();
            $remote_bar = self::remote_send_bar($job, $phase);
            if ($remote_bar) {
                $bars[] = $remote_bar;
            }
            $steps = array(
                array('id' => 'upload', 'label' => 'Send the backup to remote storage', 'state' => self::step_state($phase, in_array($phase, array('report', 'done'), true), $phase === 'upload')),
                array('id' => 'finish', 'label' => 'Finish', 'state' => self::step_state($phase, $phase === 'done', $phase === 'report')),
            );
            return array('title' => 'Copy to remote', 'steps' => $steps, 'bars' => $bars);
        }
        $dir = Vault_Warp_Paths::set_dir(isset($job['id']) ? (string) $job['id'] : '');
        $state = self::state($dir);
        $components = isset($state['components']) && is_array($state['components']) ? $state['components'] : array();
        $comp_i = isset($state['comp_i']) ? (int) $state['comp_i'] : 0;
        $incremental = !empty($job['incremental']) || $phase === 'archive_inc';
        $settings = Vault_Warp_Options::get();
        $encrypts = $phase === 'encrypt' || !empty($job['encrypted']) || !empty($settings['encrypt']);
        $packed = in_array($phase, array('checksum', 'bundle', 'upload', 'retain', 'report', 'done'), true);
        $db_done = in_array($phase, array('archive', 'archive_inc', 'checksum', 'bundle', 'upload', 'retain', 'report', 'done'), true);
        $labels = array(
            'database' => 'Database',
            'plugins' => 'Plugins',
            'themes' => 'Themes',
            'uploads' => 'Uploads',
            'muplugins' => 'Must-use plugins',
            'extra' => 'Others',
            'changes' => 'Changed files',
        );
        $bars = array();
        $table_i = isset($state['table_i']) ? (int) $state['table_i'] : 0;
        $table_count = isset($state['tables']) && is_array($state['tables']) ? count($state['tables']) : 0;
        $db_percent = 0;
        $db_note = 'Waiting';
        $db_state = 'wait';
        if ($phase === 'dump') {
            $db_percent = $table_count > 0 ? (int) min(99, floor(($table_i / $table_count) * 100)) : 15;
            $db_note = 'Copying';
            $db_state = 'active';
        } elseif ($phase === 'encrypt') {
            $db_percent = 80;
            $db_note = 'Encrypting';
            $db_state = 'active';
        } elseif ($db_done) {
            $db_percent = 100;
            $db_note = 'Copied';
            $db_state = 'done';
        }
        $bars[] = self::progress_bar('database', $labels['database'], $db_percent, $db_note, $db_state, $phase);
        if ($incremental) {
            $note = 'Waiting';
            $percent = 0;
            $bar_state = 'wait';
            if ($phase === 'archive_inc') {
                $note = 'Packing';
                $percent = 60;
                $bar_state = 'active';
            } elseif ($packed) {
                $note = 'Packed';
                $percent = 100;
                $bar_state = 'done';
            }
            $bars[] = self::progress_bar('changes', $labels['changes'], $percent, $note, $bar_state, $phase);
        } else {
            $names = array();
            foreach ($components as $comp) {
                if (isset($comp['name'])) {
                    $names[] = (string) $comp['name'];
                }
            }
            if (!$names) {
                $names = self::file_components();
            }
            foreach ($names as $index => $name) {
                if (!isset($labels[$name])) {
                    continue;
                }
                $note = 'Waiting';
                $percent = 0;
                $bar_state = 'wait';
                if ($packed || ($phase === 'archive' && $index < $comp_i)) {
                    $note = 'Packed';
                    $percent = 100;
                    $bar_state = 'done';
                } elseif ($phase === 'archive' && $index === $comp_i) {
                    $note = 'Packing';
                    $percent = 60;
                    $bar_state = 'active';
                }
                $bars[] = self::progress_bar($name, $labels[$name], $percent, $note, $bar_state, $phase);
            }
        }
        $remote_bar = self::remote_send_bar($job, $phase);
        if ($remote_bar) {
            array_unshift($bars, $remote_bar);
        }
        $file_phase = $incremental ? 'archive_inc' : 'archive';
        $steps = array(
            array('id' => 'prepare', 'label' => 'Prepare the backup', 'state' => self::step_state($phase, $phase !== 'prepare' && $phase !== '', $phase === 'prepare')),
            array('id' => 'dump', 'label' => 'Copy the database', 'state' => self::step_state($phase, $db_done || $phase === 'encrypt', $phase === 'dump')),
        );
        if ($encrypts) {
            $steps[] = array('id' => 'encrypt', 'label' => 'Encrypt the database', 'state' => self::step_state($phase, $db_done, $phase === 'encrypt'));
        }
        $steps[] = array('id' => 'archive', 'label' => $incremental ? 'Pack the files that changed' : 'Pack each part', 'state' => self::step_state($phase, $packed, $phase === $file_phase));
        $steps[] = array('id' => 'checksum', 'label' => 'Check the files', 'state' => self::step_state($phase, in_array($phase, array('bundle', 'upload', 'retain', 'report', 'done'), true), $phase === 'checksum'));
        $steps[] = array('id' => 'bundle', 'label' => 'Pack the download', 'state' => self::step_state($phase, in_array($phase, array('upload', 'retain', 'report', 'done'), true), $phase === 'bundle'));
        $sends_remote = false;
        foreach (self::job_destinations($job) as $dest) {
            if ($dest !== 'local') {
                $sends_remote = true;
            }
        }
        if ($sends_remote) {
            $steps[] = array('id' => 'upload', 'label' => 'Send the backup to remote storage', 'state' => self::step_state($phase, in_array($phase, array('retain', 'report', 'done'), true), $phase === 'upload'));
        }
        $steps[] = array('id' => 'retain', 'label' => 'Remove old backups', 'state' => self::step_state($phase, in_array($phase, array('report', 'done'), true), $phase === 'retain'));
        $steps[] = array('id' => 'finish', 'label' => 'Finish', 'state' => self::step_state($phase, $phase === 'done', $phase === 'report'));
        return array('title' => 'Backup', 'steps' => $steps, 'bars' => $bars);
    }

    /**
     * @param array<string, mixed> $job
     * @param string $phase
     * @return array{title:string,steps:array<int,array<string,string>>,bars:array<int,array<string,mixed>>}
     */
    private static function restore_progress($job, $phase) {
        $labels = array(
            'database' => 'Database',
            'plugins' => 'Plugins',
            'themes' => 'Themes',
            'uploads' => 'Uploads',
            'muplugins' => 'Must-use plugins',
            'extra' => 'Others',
            'changes' => 'Changed files',
        );
        $wanted = isset($job['components']) && is_array($job['components']) ? $job['components'] : self::default_components();
        $id = !empty($job['backup_id']) ? (string) $job['backup_id'] : (string) $job['id'];
        $dir = Vault_Warp_Paths::set_dir($id);
        $manifest = self::read_manifest($dir);
        $encrypted = $phase === 'decrypt' || !empty($manifest['encrypted']);
        $decrypt_known = in_array($phase, array('decrypt', 'files', 'db', 'replace', 'finish', 'done'), true) || !empty($manifest['product']);
        $past_open = in_array($phase, array('verify', 'decrypt', 'files', 'db', 'replace', 'finish', 'done'), true);
        $past_check = in_array($phase, array('decrypt', 'files', 'db', 'replace', 'finish', 'done'), true);
        $restoring = in_array($phase, array('files', 'db'), true);
        $restored = in_array($phase, array('replace', 'finish', 'done'), true);
        $slot_names = self::file_components();
        $slot = isset($job['zip_slot']) ? (int) $job['zip_slot'] : 0;
        $sql_offset = isset($job['sql_offset']) ? (int) $job['sql_offset'] : 0;
        $sql_size = file_exists($dir . '/database.sql') ? (int) filesize($dir . '/database.sql') : 0;
        $show = self::known_parts($id);
        if (!$show) {
            $show = array('database', 'plugins', 'themes', 'uploads', 'muplugins', 'extra');
        }
        $bars = array();
        foreach ($show as $part) {
            if (!isset($labels[$part])) {
                continue;
            }
            if (!in_array($part, $wanted, true)) {
                $bars[] = self::progress_bar($part, $labels[$part], 0, 'Not selected', 'skip', $phase);
                continue;
            }
            $note = 'Waiting';
            $percent = 0;
            $bar_state = 'wait';
            if ($part === 'database') {
                if ($phase === 'decrypt') {
                    $note = 'Decrypting';
                    $percent = 60;
                    $bar_state = 'active';
                } elseif ($phase === 'db') {
                    $note = 'Restoring';
                    $percent = $sql_size > 0 ? (int) min(99, floor(($sql_offset / $sql_size) * 100)) : 50;
                    $bar_state = 'active';
                } elseif ($restored) {
                    $note = 'Restored';
                    $percent = 100;
                    $bar_state = 'done';
                }
            } elseif ($phase === 'files') {
                $part_slot = array_search($part, $slot_names, true);
                if ($part_slot !== false && $part_slot < $slot) {
                    $note = 'Restored';
                    $percent = 100;
                    $bar_state = 'done';
                } elseif ($part_slot === $slot) {
                    $note = 'Restoring';
                    $percent = 70;
                    $bar_state = 'active';
                }
            } elseif ($part !== 'database' && in_array($phase, array('db', 'replace', 'finish', 'done'), true)) {
                $note = 'Restored';
                $percent = 100;
                $bar_state = 'done';
            }
            $bars[] = self::progress_bar($part, $labels[$part], $percent, $note, $bar_state, $phase);
        }
        $decrypt_label = ($decrypt_known && !$encrypted) ? 'Database is not encrypted' : 'Decrypt the database';
        $decrypt_done = $decrypt_known && $phase !== 'decrypt' && ($encrypted ? in_array($phase, array('files', 'db', 'replace', 'finish', 'done'), true) : $past_check);
        $steps = array(
            array('id' => 'open', 'label' => 'Open the backup', 'state' => self::step_state($phase, $past_open, $phase === 'fetch')),
            array('id' => 'check', 'label' => 'Check the files', 'state' => self::step_state($phase, $past_check, $phase === 'verify')),
            array('id' => 'decrypt', 'label' => $decrypt_label, 'state' => self::step_state($phase, $decrypt_done, $phase === 'decrypt')),
            array('id' => 'restore', 'label' => 'Restore each part', 'state' => self::step_state($phase, $restored, $restoring)),
            array('id' => 'addresses', 'label' => 'Update the site address', 'state' => self::step_state($phase, in_array($phase, array('finish', 'done'), true), $phase === 'replace')),
            array('id' => 'finish', 'label' => 'Finish', 'state' => self::step_state($phase, $phase === 'done', $phase === 'finish')),
        );
        return array('title' => 'Restore', 'steps' => $steps, 'bars' => $bars);
    }

    /**
     * One bar for the remote send. It stays at zero until that step, then fills by bytes sent.
     *
     * @param array<string, mixed> $job
     * @param string $phase
     * @return array<string, mixed>|null
     */
    private static function remote_send_bar($job, $phase) {
        $destinations = self::job_destinations($job);
        $remote_count = 0;
        foreach ($destinations as $dest) {
            if ($dest !== 'local') {
                $remote_count++;
            }
        }
        if ($remote_count < 1) {
            return null;
        }
        $dir = Vault_Warp_Paths::set_dir(isset($job['id']) ? (string) $job['id'] : '');
        $manifest = self::read_manifest($dir);
        $files = array();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            $files = array_keys($manifest['files']);
        }
        $files[] = 'manifest.json';
        $one = 0;
        foreach ($files as $name) {
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                $one += (int) filesize($path);
            }
        }
        $total = $one * $remote_count;
        $past = in_array($phase, array('retain', 'report', 'done'), true);
        $file_i = isset($job['up_file']) ? (int) $job['up_file'] : 0;
        $offset = isset($job['up_offset']) ? (int) $job['up_offset'] : 0;
        $sent = 0;
        if ($past) {
            $sent = $total;
        } elseif ($phase === 'upload' && $total > 0) {
            $dest_i = isset($job['up_dest']) ? (int) $job['up_dest'] : 0;
            $done_remotes = 0;
            $on_remote = false;
            foreach ($destinations as $index => $dest) {
                if ($dest === 'local') {
                    continue;
                }
                if ($index < $dest_i) {
                    $done_remotes++;
                } elseif ($index === $dest_i) {
                    $on_remote = true;
                }
            }
            $sent = $done_remotes * $one;
            if ($on_remote) {
                for ($i = 0; $i < $file_i && $i < count($files); $i++) {
                    $path = $dir . '/' . $files[$i];
                    if (is_file($path)) {
                        $sent += (int) filesize($path);
                    }
                }
                $sent += max(0, $offset);
            }
            if ($sent > $total) {
                $sent = $total;
            }
        }
        if ($past) {
            return self::progress_bar('remote', 'Remote copy', 100, 'Sent', 'done', $phase);
        }
        if ($phase !== 'upload') {
            return self::progress_bar('remote', 'Remote copy', 0, 'Waiting', 'wait', $phase);
        }
        $percent = $total > 0 ? (int) min(99, floor(($sent / $total) * 100)) : 1;
        $name = isset($files[$file_i]) ? (string) $files[$file_i] : '';
        $label = self::upload_file_label($name);
        $file_size = ($name !== '' && is_file($dir . '/' . $name)) ? (int) filesize($dir . '/' . $name) : 0;
        $note = $label !== '' ? $label . ', ' . self::byte_note($offset, $file_size) : self::byte_note($sent, $total);
        return self::progress_bar('remote', 'Remote copy', $percent, $note, 'active', $phase);
    }

    /**
     * @param string $name
     * @return string
     */
    private static function upload_file_label($name) {
        $labels = array(
            'database.sql' => 'Database',
            'database.sql.enc' => 'Database',
            'plugins.zip' => 'Plugins',
            'themes.zip' => 'Themes',
            'uploads.zip' => 'Uploads',
            'muplugins.zip' => 'Must-use plugins',
            'extra.zip' => 'Others',
            'increment.zip' => 'Changed files',
            'manifest.json' => 'File list',
            'files.json' => 'File list',
            'increment.json' => 'File list',
        );
        return isset($labels[$name]) ? $labels[$name] : '';
    }

    /**
     * @param int $sent
     * @param int $total
     * @return string
     */
    private static function byte_note($sent, $total) {
        return self::byte_progress($sent, $total);
    }

    /**
     * Percent, bytes still to copy, and the total, with commas.
     *
     * @param int $done
     * @param int $total
     * @return string
     */
    private static function byte_progress($done, $total) {
        $done = max(0, (int) $done);
        $total = max(0, (int) $total);
        if ($total < 1) {
            return 'Waiting for the size';
        }
        if ($done > $total) {
            $done = $total;
        }
        $percent = (int) floor(($done / $total) * 100);
        $left = $total - $done;
        $text = $percent . '% · ' . number_format($left) . ' bytes remaining · ' . number_format($total) . ' bytes total';
        if ($total >= 1048576) {
            $text .= ' (' . self::byte_size($left) . ' of ' . self::byte_size($total) . ')';
        }
        return $text;
    }

    /**
     * @param int $bytes
     * @return string
     */
    private static function byte_size($bytes) {
        $bytes = max(0, (int) $bytes);
        if ($bytes >= 1048576) {
            $value = $bytes / 1048576;
            return (abs($value - round($value)) < 0.05 ? (string) (int) round($value) : number_format($value, 1)) . ' MB';
        }
        if ($bytes >= 1024) {
            return (string) (int) round($bytes / 1024) . ' KB';
        }
        return (string) $bytes . ' B';
    }

    private static function progress_bar($id, $label, $percent, $note, $state, $phase) {
        if ($phase === 'error' && $state === 'active') {
            $state = 'error';
            $note = 'Stopped';
        }
        return array(
            'id' => $id,
            'label' => $label,
            'percent' => $percent,
            'note' => $note,
            'state' => $state,
        );
    }

    /**
     * @param array<string, mixed> $job
     * @param string $phase
     * @return array{title:string,steps:array<int,array<string,string>>,bars:array<int,array<string,mixed>>}
     */
    private static function copy_progress($job, $phase) {
        $id = !empty($job['backup_id']) ? (string) $job['backup_id'] : (string) $job['id'];
        $state = $id !== '' ? self::state(Vault_Warp_Paths::set_dir($id)) : array();
        $files = isset($state['pull_files']) && is_array($state['pull_files']) ? $state['pull_files'] : array();
        $pull_i = isset($state['pull_i']) ? (int) $state['pull_i'] : 0;
        $offset = isset($state['pull_offset']) ? (int) $state['pull_offset'] : 0;
        $labels = array(
            'database' => 'Database',
            'plugins' => 'Plugins',
            'themes' => 'Themes',
            'uploads' => 'Uploads',
            'muplugins' => 'Must-use plugins',
            'extra' => 'Others',
            'changes' => 'Changed files',
        );
        $part_indexes = array();
        foreach ($files as $index => $file) {
            $name = isset($file['name']) ? (string) $file['name'] : '';
            $part = self::part_for_file($name);
            if ($part === '') {
                continue;
            }
            if (!isset($part_indexes[$part])) {
                $part_indexes[$part] = array();
            }
            $part_indexes[$part][] = (int) $index;
        }
        $show = $part_indexes ? array_keys($part_indexes) : array('database', 'plugins', 'themes', 'uploads', 'muplugins', 'extra');
        $slot_names = self::file_components();
        $slot = isset($job['zip_slot']) ? (int) $job['zip_slot'] : 0;
        $past_download = in_array($phase, array('verify', 'decrypt', 'files', 'db', 'replace', 'finish', 'done'), true);
        $restoring = in_array($phase, array('decrypt', 'files', 'db'), true);
        $bars = array();
        $all_done = 0;
        $all_total = 0;
        foreach ($files as $index => $file) {
            $bytes = isset($file['bytes']) ? (int) $file['bytes'] : 0;
            $all_total += $bytes;
            if ($past_download || (int) $index < $pull_i) {
                $all_done += $bytes;
            } elseif ((int) $index === $pull_i && $phase === 'pull') {
                $all_done += $bytes > 0 ? min($bytes, $offset) : $offset;
            }
        }
        if ($files) {
            $all_percent = $all_total > 0 ? (int) min(100, floor(($all_done / $all_total) * 100)) : 0;
            $all_state = ($all_total > 0 && $all_done >= $all_total) ? 'done' : ($phase === 'pull' ? 'active' : 'wait');
            $bars[] = self::progress_bar('all', 'All files', $all_percent, self::byte_progress($all_done, $all_total), $all_state, $phase);
        }
        foreach ($show as $part) {
            if (!isset($labels[$part])) {
                continue;
            }
            $note = 'Waiting';
            $percent = 0;
            $bar_state = 'wait';
            $indexes = isset($part_indexes[$part]) ? $part_indexes[$part] : array();
            $part_done = 0;
            $part_total = 0;
            foreach ($indexes as $index) {
                $bytes = isset($files[$index]['bytes']) ? (int) $files[$index]['bytes'] : 0;
                $part_total += $bytes;
                if ($past_download || $index < $pull_i) {
                    $part_done += $bytes;
                } elseif ($index === $pull_i && $phase === 'pull') {
                    $part_done += $bytes > 0 ? min($bytes, $offset) : $offset;
                }
            }
            if (!$files && $phase === 'pull') {
                $note = 'Waiting to connect';
            } elseif ($part_total > 0 && ($past_download || ($indexes && max($indexes) < $pull_i))) {
                $note = self::byte_progress($part_total, $part_total);
                $percent = 100;
                $bar_state = 'done';
            } elseif ($indexes && in_array($pull_i, $indexes, true) && $phase === 'pull') {
                $percent = $part_total > 0 ? (int) min(99, floor(($part_done / $part_total) * 100)) : 0;
                $note = self::byte_progress($part_done, $part_total);
                $bar_state = 'active';
            } elseif ($past_download && $indexes) {
                $note = $part_total > 0 ? self::byte_progress($part_total, $part_total) : 'Downloaded';
                $percent = 100;
                $bar_state = 'done';
            } elseif ($part_total > 0) {
                $note = self::byte_progress(0, $part_total);
            }
            if ($part === 'database' && $phase === 'decrypt') {
                $note = 'Decrypting';
                $percent = 60;
                $bar_state = 'active';
            } else            if ($part === 'database' && $phase === 'db') {
                $sql_path = Vault_Warp_Paths::set_dir($id) . '/database.sql';
                $sql_size = is_file($sql_path) ? (int) filesize($sql_path) : 0;
                $sql_off = isset($job['sql_offset']) ? (int) $job['sql_offset'] : 0;
                if ($sql_size > 0) {
                    $percent = (int) min(99, floor((min($sql_off, $sql_size) / $sql_size) * 100));
                    $note = self::byte_progress(min($sql_off, $sql_size), $sql_size);
                } else {
                    $note = 'Restoring';
                    $percent = 70;
                }
                $bar_state = 'active';
            } elseif ($part === 'database' && in_array($phase, array('replace', 'finish', 'done'), true) && ($indexes || $past_download)) {
                $note = 'Restored';
                $percent = 100;
                $bar_state = 'done';
            }
            if ($part !== 'database' && $restoring && $phase === 'files') {
                $part_slot = array_search($part, $slot_names, true);
                if ($part_slot !== false && $indexes) {
                    if ($part_slot < $slot) {
                        $note = 'Restored';
                        $percent = 100;
                        $bar_state = 'done';
                    } elseif ($part_slot === $slot) {
                        $note = 'Restoring';
                        $percent = 75;
                        $bar_state = 'active';
                    }
                }
            }
            if ($part !== 'database' && in_array($phase, array('db', 'replace', 'finish', 'done'), true) && $indexes) {
                $note = 'Restored';
                $percent = 100;
                $bar_state = 'done';
            }
            if ($phase === 'error' && $bar_state === 'active') {
                $bar_state = 'error';
                $note = 'Stopped';
            }
            $bars[] = array(
                'id' => $part,
                'label' => $labels[$part],
                'percent' => $percent,
                'note' => $note,
                'state' => $bar_state,
            );
        }
        $connected = $files || $past_download;
        $downloaded = $past_download || ($files && $pull_i >= count($files) && $phase !== 'pull');
        $checked = in_array($phase, array('decrypt', 'files', 'db', 'replace', 'finish', 'done'), true);
        $restored = in_array($phase, array('replace', 'finish', 'done'), true);
        $addressed = in_array($phase, array('finish', 'done'), true);
        $finished = $phase === 'done';
        $steps = array(
            array('id' => 'connect', 'label' => 'Connect to the source', 'state' => self::step_state($phase, $connected, $phase === 'pull' && !$files)),
            array('id' => 'download', 'label' => 'Download each part', 'state' => self::step_state($phase, $downloaded, $phase === 'pull' && $files)),
            array('id' => 'check', 'label' => 'Check the files', 'state' => self::step_state($phase, $checked, $phase === 'verify')),
            array('id' => 'restore', 'label' => 'Restore each part', 'state' => self::step_state($phase, $restored, $restoring)),
            array('id' => 'addresses', 'label' => 'Update the site address', 'state' => self::step_state($phase, $addressed, $phase === 'replace')),
            array('id' => 'finish', 'label' => 'Finish', 'state' => self::step_state($phase, $finished, $phase === 'finish')),
        );
        $title = 'Restoring';
        if ($phase === 'pull') {
            $title = $files ? 'Copying files' : 'Connecting';
        } elseif ($phase === 'verify') {
            $title = 'Checking files';
        }
        return array('title' => $title, 'steps' => $steps, 'bars' => $bars);
    }

    /**
     * @param string $phase
     * @param bool $done
     * @param bool $active
     * @return string
     */
    private static function step_state($phase, $done, $active) {
        if ($phase === 'error' && $active) {
            return 'error';
        }
        if ($done) {
            return 'done';
        }
        if ($active) {
            return 'active';
        }
        return 'wait';
    }

    /**
     * Every part this backup contains, in display order. Empty when the file list is not on this server yet.
     *
     * @param string $backup_id
     * @return array<int, string>
     */
    private static function known_parts($backup_id) {
        $names = array();
        $dir = Vault_Warp_Paths::set_dir($backup_id);
        $manifest = self::read_manifest($dir);
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            $names = array_keys($manifest['files']);
        }
        if (!$names && is_dir($dir)) {
            $scan = scandir($dir);
            if (is_array($scan)) {
                $names = array_values(array_diff($scan, array('.', '..')));
            }
        }
        if (!$names) {
            foreach (Vault_Warp_Options::catalog() as $row) {
                if (isset($row['id']) && (string) $row['id'] === $backup_id && !empty($row['files']) && is_array($row['files'])) {
                    $names = $row['files'];
                    break;
                }
            }
        }
        $order = array('database', 'plugins', 'themes', 'uploads', 'muplugins', 'extra', 'changes');
        $found = array();
        foreach ($names as $name) {
            $part = self::part_for_file((string) $name);
            if ($part !== '' && !in_array($part, $found, true)) {
                $found[] = $part;
            }
        }
        $sorted = array();
        foreach ($order as $part) {
            if (in_array($part, $found, true)) {
                $sorted[] = $part;
            }
        }
        return $sorted;
    }

    /**
     * @param string $name
     * @return string
     */
    private static function part_for_file($name) {
        $map = array(
            'database.sql' => 'database',
            'database.sql.enc' => 'database',
            'plugins.zip' => 'plugins',
            'themes.zip' => 'themes',
            'uploads.zip' => 'uploads',
            'muplugins.zip' => 'muplugins',
            'extra.zip' => 'extra',
            'increment.zip' => 'changes',
        );
        return isset($map[$name]) ? $map[$name] : '';
    }

    public static function phase_label($phase) {
        $labels = array(
            'prepare' => 'Preparing',
            'dump' => 'Dumping the database',
            'encrypt' => 'Encrypting the database archive',
            'archive' => 'Copying files',
            'archive_inc' => 'Copying files that changed',
            'checksum' => 'Writing checksums',
            'bundle' => 'Packing the download',
            'upload' => 'Uploading',
            'retain' => 'Removing old backups',
            'report' => 'Sending the report',
            'pull' => 'Copying from the other site',
            'fetch' => 'Downloading the backup',
            'verify' => 'Checking checksums',
            'decrypt' => 'Decrypting the database archive',
            'files' => 'Restoring files',
            'db' => 'Restoring the database',
            'replace' => 'Updating the site address',
            'finish' => 'Finishing the restore',
            'error' => 'Stopped',
            'done' => 'Finished',
        );
        return isset($labels[$phase]) ? $labels[$phase] : $phase;
    }

    /**
     * @param PHPMailer $phpmailer
     */
    public static function mail_plain_part($phpmailer) {
        if (self::$mail_plain !== '') {
            $phpmailer->AltBody = self::$mail_plain;
        }
    }

    /**
     * @param array<string, mixed> $job
     * @param bool $ok
     * @param string $message
     */
    private static function send_report($job, $ok, $message) {
        if (class_exists('Vault_Warp_Central')) {
            Vault_Warp_Central::after_job($job, $ok);
        }
        $settings = Vault_Warp_Options::get();
        $email = isset($settings['email']) ? (string) $settings['email'] : '';
        if ($email === '' || !is_email($email)) {
            return;
        }
        if ($ok && empty($settings['email_success'])) {
            return;
        }
        $type = isset($job['type']) ? (string) $job['type'] : 'backup';
        $kind = self::report_kind($type);
        $backup_id = !empty($job['backup_id']) ? (string) $job['backup_id'] : (isset($job['id']) ? (string) $job['id'] : '');
        $name = ($backup_id !== '' && vault_warp_safe_id($backup_id)) ? Vault_Warp_Options::backup_name($backup_id) : '';
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : 'this site';
        $when = Vault_Warp_Options::format_when(time());
        $headline = $kind . ($ok ? ' finished' : ' stopped');
        $incremental = !empty($job['incremental']);
        $reason = isset($job['reason']) ? (string) $job['reason'] : '';
        $lead = self::report_lead($type, $ok, $host, $when, $name, $reason, $incremental);
        $manifest = array();
        if ($backup_id !== '' && vault_warp_safe_id($backup_id)) {
            $manifest = self::read_manifest(Vault_Warp_Paths::set_dir($backup_id));
        }
        $facts = self::report_facts($job, $manifest, $host, $when, $name);
        $files = self::report_files($manifest);
        $log_id = isset($job['id']) ? (string) $job['id'] : '';
        $log = $log_id !== '' ? Vault_Warp_Log::for_job($log_id) : Vault_Warp_Log::tail(40);
        $lines = self::report_log_lines(Vault_Warp_Log::readable($log), 8);
        $html = self::report_html($headline, $lead, $ok, $message, $facts, $files, $lines);
        $plain = self::report_plain($headline, $lead, $message, $facts, $files, $lines);
        $subject = $headline . ': ' . ($name !== '' ? $name : $host);
        $attach = self::report_attachment($backup_id, $log);
        self::$mail_plain = $plain;
        add_action('phpmailer_init', array(__CLASS__, 'mail_plain_part'));
        $sent = wp_mail($email, $subject, $html, array('Content-Type: text/html; charset=UTF-8'), $attach);
        foreach ($attach as $path) {
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }
        }
        remove_action('phpmailer_init', array(__CLASS__, 'mail_plain_part'));
        self::$mail_plain = '';
        Vault_Warp_Log::write($sent
            ? 'Mailed the ' . strtolower($kind) . ' report.'
            : 'The mailer did not accept the ' . strtolower($kind) . ' report.');
    }

    /**
     * @param string $type
     * @return string
     */
    private static function report_kind($type) {
        if ($type === 'restore') {
            return 'Restore';
        }
        if ($type === 'pull') {
            return 'Site copy';
        }
        if ($type === 'send') {
            return 'Remote copy';
        }
        return 'Backup';
    }

    /**
     * @param string $type
     * @param bool $ok
     * @param string $host
     * @param string $when
     * @param string $name
     * @param string $reason
     * @param bool $incremental
     * @return string
     */
    private static function report_lead($type, $ok, $host, $when, $name, $reason, $incremental) {
        $kind = strtolower(self::report_kind($type));
        if (!$ok) {
            return 'Vault Warp stopped the ' . $kind . ' on ' . $host . ' at ' . $when . '.';
        }
        if ($type === 'restore') {
            return 'Vault Warp restored ' . ($name !== '' ? $name : 'the backup') . ' onto ' . $host . ' at ' . $when . '.';
        }
        if ($type === 'pull') {
            return 'Vault Warp copied ' . ($name !== '' ? $name : 'the backup') . ' onto ' . $host . ' at ' . $when . '.';
        }
        if ($type === 'send') {
            return 'Vault Warp copied ' . ($name !== '' ? $name : 'the backup') . ' to remote storage at ' . $when . '.';
        }
        if ($reason === 'pre-update') {
            return 'Vault Warp finished the pre-update backup of ' . $host . ' at ' . $when . '.';
        }
        if ($reason === 'schedule' && $incremental) {
            return 'Vault Warp finished the scheduled backup of files that changed on ' . $host . ' at ' . $when . '.';
        }
        if ($reason === 'schedule') {
            return 'Vault Warp finished the scheduled full backup of ' . $host . ' at ' . $when . '.';
        }
        if ($incremental) {
            return 'Vault Warp finished a backup of the files that changed on ' . $host . ' at ' . $when . '.';
        }
        return 'Vault Warp finished a full backup of ' . $host . ' at ' . $when . '.';
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $manifest
     * @param string $host
     * @param string $when
     * @param string $name
     * @return array<int, array{0:string,1:string}>
     */
    private static function report_facts($job, $manifest, $host, $when, $name) {
        $type = isset($job['type']) ? (string) $job['type'] : 'backup';
        $facts = array(
            array('Site', $host),
            array('When', $when),
        );
        if ($name !== '') {
            $facts[] = array('Backup', $name);
        }
        if (!empty($manifest['created']) && in_array($type, array('restore', 'pull', 'send'), true)) {
            $facts[] = array('Backup from', Vault_Warp_Options::format_when((int) $manifest['created']));
        }
        if ($type === 'backup' || $type === 'send') {
            $facts[] = array('Scope', !empty($job['incremental']) || !empty($manifest['incremental']) ? 'Changed files' : 'Full backup');
        }
        if (in_array($type, array('restore', 'pull'), true) && !empty($job['components']) && is_array($job['components'])) {
            $labels = array(
                'database' => 'Database',
                'plugins' => 'Plugins',
                'themes' => 'Themes',
                'uploads' => 'Uploads',
                'muplugins' => 'Must-use plugins',
                'extra' => 'Others',
            );
            $parts = array();
            foreach ($job['components'] as $component) {
                $component = (string) $component;
                if (isset($labels[$component])) {
                    $parts[] = $labels[$component];
                }
            }
            if ($parts) {
                $facts[] = array('Parts', implode(', ', $parts));
            }
        }
        $database = 'Not included';
        $files = isset($manifest['files']) && is_array($manifest['files']) ? $manifest['files'] : array();
        if (!empty($manifest['encrypted']) || isset($files['database.sql.enc'])) {
            $database = 'Encrypted';
        } elseif (isset($files['database.sql'])) {
            $database = 'Not encrypted';
        }
        $facts[] = array('Database', $database);
        if ($type === 'backup' || $type === 'send') {
            $places = array();
            foreach (self::job_destinations($job) as $dest) {
                $places[] = self::report_place($dest);
            }
            if ($places) {
                $facts[] = array('Saved on', implode(', ', $places));
            }
        } else {
            $facts[] = array('Saved on', 'This server');
        }
        return $facts;
    }

    /**
     * @param string $dest
     * @return string
     */
    private static function report_place($dest) {
        $labels = array(
            'local' => 'This server',
            'ftp' => 'FTP',
            'sftp' => 'SFTP',
            's3' => 'Amazon S3',
            'gdrive' => 'Google Drive',
            'dropbox' => 'Dropbox',
        );
        return isset($labels[$dest]) ? $labels[$dest] : $dest;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<int, array{0:string,1:string,2:string}>
     */
    private static function report_files($manifest) {
        $rows = array();
        if (empty($manifest['files']) || !is_array($manifest['files'])) {
            return $rows;
        }
        foreach ($manifest['files'] as $filename => $info) {
            $label = self::upload_file_label((string) $filename);
            if ($label === '' || $label === 'File list') {
                continue;
            }
            if ((string) $filename === 'database.sql.enc') {
                $label = 'Database, encrypted';
            }
            $bytes = isset($info['bytes']) ? self::byte_size((int) $info['bytes']) : '';
            $sha = isset($info['sha256']) ? (string) $info['sha256'] : '';
            $rows[] = array($label, $bytes, $sha);
        }
        return $rows;
    }

    /**
     * @param string $log
     * @param int $count
     * @return array<int, string>
     */
    private static function report_log_lines($log, $count) {
        $lines = preg_split('/\r\n|\r|\n/', (string) $log);
        if (!is_array($lines)) {
            return array();
        }
        $kept = array();
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $kept[] = $line;
            }
        }
        if (count($kept) > $count) {
            $kept = array_slice($kept, -$count);
        }
        return $kept;
    }

    /**
     * @param string $backup_id
     * @param string $log
     * @return array<int, string>
     */
    private static function report_attachment($backup_id, $log) {
        unset($backup_id);
        if ($log === '') {
            return array();
        }
        $path = wp_tempnam('vault-warp-report');
        if (!is_string($path) || $path === '') {
            return array();
        }
        $fixed = Vault_Warp_Paths::storage_dir() . '/vault-warp-report.txt';
        if (is_file($fixed)) {
            unlink($fixed);
        }
        Vault_Warp_Paths::write_private($path, Vault_Warp_Log::readable($log));
        return is_file($path) ? array($path) : array();
    }

    /**
     * @param string $headline
     * @param string $lead
     * @param bool $ok
     * @param string $message
     * @param array<int, array{0:string,1:string}> $facts
     * @param array<int, array{0:string,1:string,2:string}> $files
     * @param array<int, string> $lines
     * @return string
     */
    private static function report_html($headline, $lead, $ok, $message, $facts, $files, $lines) {
        $status_color = $ok ? '#d7eadc' : '#f6d3c4';
        $html = '<div style="margin:0;padding:0;background:#f3faf6;">';
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3faf6;"><tr><td align="center" style="padding:28px 12px;">';
        $html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:600px;background:#ffffff;border:1px solid #c5ddd4;">';
        $html .= '<tr><td style="background:#012e65;padding:22px 24px;">';
        $html .= '<div style="font-family:Georgia,serif;font-size:12px;letter-spacing:0.14em;color:#f3faf6;">VAULT WARP</div>';
        $html .= '<div style="font-family:Georgia,serif;font-size:26px;line-height:1.25;color:' . $status_color . ';margin-top:8px;">' . esc_html($headline) . '</div>';
        $html .= '</td></tr>';
        $html .= '<tr><td style="background:#01bf69;height:4px;font-size:0;line-height:0;">&nbsp;</td></tr>';
        $html .= '<tr><td style="padding:22px 24px 8px;font-family:Georgia,serif;font-size:16px;line-height:1.5;color:#02142c;">' . esc_html($lead) . '</td></tr>';
        if ($message !== '') {
            $html .= '<tr><td style="padding:8px 24px 0;">';
            $html .= '<div style="background:#e7f6ee;border:1px solid #c5ddd4;padding:12px 14px;font-family:Georgia,serif;font-size:15px;line-height:1.45;color:#02142c;">' . esc_html($message) . '</div>';
            $html .= '</td></tr>';
        }
        $html .= '<tr><td style="padding:18px 24px 0;">';
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
        foreach ($facts as $fact) {
            $html .= '<tr>';
            $html .= '<td style="width:120px;padding:8px 12px 8px 0;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:13px;color:#3d5a66;vertical-align:top;">' . esc_html($fact[0]) . '</td>';
            $html .= '<td style="padding:8px 0;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:15px;color:#02142c;">' . esc_html($fact[1]) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table></td></tr>';
        if ($files) {
            $html .= '<tr><td style="padding:22px 24px 0;font-family:Georgia,serif;font-size:13px;letter-spacing:0.08em;color:#3d5a66;">FILES</td></tr>';
            $html .= '<tr><td style="padding:8px 24px 0;">';
            $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
            $html .= '<tr>';
            $html .= '<td style="padding:6px 8px;background:#e7f6ee;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:12px;color:#3d5a66;">Part</td>';
            $html .= '<td style="padding:6px 8px;background:#e7f6ee;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:12px;color:#3d5a66;">Size</td>';
            $html .= '<td style="padding:6px 8px;background:#e7f6ee;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:12px;color:#3d5a66;">Checksum</td>';
            $html .= '</tr>';
            foreach ($files as $file) {
                $html .= '<tr>';
                $html .= '<td style="padding:8px;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:14px;color:#02142c;vertical-align:top;">' . esc_html($file[0]) . '</td>';
                $html .= '<td style="padding:8px;border-bottom:1px solid #d5e6df;font-family:Georgia,serif;font-size:14px;color:#02142c;white-space:nowrap;vertical-align:top;">' . esc_html($file[1]) . '</td>';
                $html .= '<td style="padding:8px;border-bottom:1px solid #d5e6df;font-family:Consolas,Menlo,monospace;font-size:11px;line-height:1.4;color:#3d5a66;word-break:break-all;">' . esc_html($file[2]) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</table></td></tr>';
        }
        if ($lines) {
            $html .= '<tr><td style="padding:22px 24px 0;font-family:Georgia,serif;font-size:13px;letter-spacing:0.08em;color:#3d5a66;">RECENT LOG</td></tr>';
            $html .= '<tr><td style="padding:8px 24px 0;">';
            $html .= '<div style="background:#e7f6ee;border:1px solid #d5e6df;padding:12px 14px;font-family:Consolas,Menlo,monospace;font-size:12px;line-height:1.55;color:#3d5a66;">';
            $html .= esc_html(implode("\n", $lines));
            $html .= '</div></td></tr>';
        }
        $html .= '<tr><td style="padding:18px 24px 24px;font-family:Georgia,serif;font-size:13px;line-height:1.45;color:#3d5a66;">The full log is attached.</td></tr>';
        $html .= '</table></td></tr></table></div>';
        return $html;
    }

    /**
     * @param string $headline
     * @param string $lead
     * @param string $message
     * @param array<int, array{0:string,1:string}> $facts
     * @param array<int, array{0:string,1:string,2:string}> $files
     * @param array<int, string> $lines
     * @return string
     */
    private static function report_plain($headline, $lead, $message, $facts, $files, $lines) {
        $text = $headline . "\n\n" . $lead . "\n";
        if ($message !== '') {
            $text .= "\n" . $message . "\n";
        }
        $text .= "\n";
        foreach ($facts as $fact) {
            $text .= $fact[0] . ': ' . $fact[1] . "\n";
        }
        if ($files) {
            $text .= "\nFiles\n";
            foreach ($files as $file) {
                $text .= $file[0] . '  ' . $file[1] . "\n" . $file[2] . "\n";
            }
        }
        if ($lines) {
            $text .= "\nRecent log\n" . implode("\n", $lines) . "\n";
        }
        $text .= "\nThe full log is attached.\n";
        return $text;
    }

    /**
     * @param array<string, mixed> $job
     * @param string $line
     */
    private static function note($job, $line) {
        $id = isset($job['id']) ? (string) $job['id'] : '';
        Vault_Warp_Log::write(($id !== '' ? $id . ' ' : '') . $line);
    }

    private static function fail($job, $message) {
        $job['phase'] = 'error';
        $job['message'] = $message;
        unset($job['passphrase'], $job['source_passphrase'], $job['pull_key']);
        self::save_job($job);
        self::disarm_plugin_guard();
        Vault_Warp_Paths::delete_inc_tmp();
        self::clear_maintenance();
        Vault_Warp_Log::write('Error: ' . $message);
        self::send_report($job, false, $message);
        return $job;
    }

    /**
     * A backup that already logged its finish must not be started again from a leftover file.
     *
     * @param array<string, mixed> $job
     * @return bool
     */
    private static function already_finished($job) {
        $type = isset($job['type']) ? (string) $job['type'] : '';
        if (!in_array($type, array('backup', 'send'), true)) {
            return false;
        }
        $id = isset($job['id']) ? (string) $job['id'] : '';
        if ($id === '') {
            return false;
        }
        $log = Vault_Warp_Log::for_job($id);
        if ($type === 'send') {
            return strpos($log, 'Copied ' . $id . ' to remote storage.') !== false;
        }
        return strpos($log, 'Finished backup ' . $id) !== false;
    }

    /**
     * The job to run. A restore file wins over the option, because the database
     * import replaces wp_options with whatever job the backup contained.
     * A finished backup must not be resumed from the file after its option is removed.
     *
     * @return array<string, mixed>|null
     */
    private static function current_job() {
        $option = get_option(self::JOB);
        $file = self::read_job_file();
        $file_type = is_array($file) && isset($file['type']) ? (string) $file['type'] : '';
        $file_phase = is_array($file) && isset($file['phase']) ? (string) $file['phase'] : '';
        $file_open = is_array($file) && $file_phase !== '' && $file_phase !== 'error' && $file_phase !== 'done';
        if ($file_open && in_array($file_type, array('restore', 'pull'), true)) {
            $option_id = is_array($option) && isset($option['id']) ? (string) $option['id'] : '';
            $file_id = isset($file['id']) ? (string) $file['id'] : '';
            if ($option_id === '' || $option_id !== $file_id) {
                return $file;
            }
        }
        if (is_array($option) && !empty($option['phase']) && $option['phase'] !== 'error') {
            return self::open_job_secrets($option);
        }
        if (is_array($file) && !in_array($file_type, array('restore', 'pull'), true)) {
            self::delete_job_file();
        }
        return null;
    }

    /**
     * Remember a finished restore so the next login can close it.
     * A later backup must not replace that notice.
     *
     * @param string $kind
     * @param string $title
     * @param string $message
     */
    public static function remember_status($kind, $title, $message) {
        $existing = get_option('vault_warp_status');
        $existing_kind = is_array($existing) && isset($existing['kind']) ? (string) $existing['kind'] : '';
        if (in_array($existing_kind, array('restore', 'pull'), true) && !in_array($kind, array('restore', 'pull'), true)) {
            return;
        }
        update_option('vault_warp_status', array(
            'kind' => $kind,
            'title' => $title,
            'message' => $message,
            'at' => time(),
        ), false);
    }

    /**
     * @return string
     */
    public static function complete_title() {
        $status = get_option('vault_warp_status');
        if (is_array($status) && !empty($status['title'])) {
            return (string) $status['title'];
        }
        return '';
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function save_job($job) {
        $path = self::job_file();
        $stored = self::seal_job_secrets($job);
        Vault_Warp_Paths::write_private($path, wp_json_encode($stored), LOCK_EX);
        update_option(self::JOB, $stored, false);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function seal_job_secrets($job) {
        foreach (array('passphrase', 'source_passphrase', 'pull_key') as $field) {
            if (!isset($job[$field]) || !is_string($job[$field]) || $job[$field] === '' || Vault_Warp_Options::is_sealed($job[$field])) {
                continue;
            }
            $job[$field] = Vault_Warp_Options::seal_text($job[$field], 'job.' . $field);
        }
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function open_job_secrets($job) {
        foreach (array('passphrase', 'source_passphrase', 'pull_key') as $field) {
            if (!isset($job[$field]) || !is_string($job[$field]) || !Vault_Warp_Options::is_sealed($job[$field])) {
                continue;
            }
            $job[$field] = Vault_Warp_Options::unseal_text($job[$field], 'job.' . $field);
        }
        return $job;
    }

    /**
     * Same-site restores keep two-factor sign-in unless the form asked to clear it.
     *
     * @param array<string, mixed> $job
     * @return bool
     */
    private static function should_clear_2fa($job) {
        if (!empty($job['clear_2fa']) || (isset($job['type']) && $job['type'] === 'pull')) {
            return true;
        }
        $id = isset($job['backup_id']) ? (string) $job['backup_id'] : '';
        $manifest = $id !== '' ? self::read_manifest(Vault_Warp_Paths::set_dir($id)) : array();
        $from = '';
        if (!empty($manifest['home_url'])) {
            $from = (string) $manifest['home_url'];
        } elseif (!empty($manifest['site_url'])) {
            $from = (string) $manifest['site_url'];
        }
        $here = isset($job['self_url']) ? (string) $job['self_url'] : home_url();
        $from_host = wp_parse_url($from, PHP_URL_HOST);
        $here_host = wp_parse_url($here, PHP_URL_HOST);
        if (!is_string($from_host) || $from_host === '' || !is_string($here_host) || $here_host === '') {
            return false;
        }
        return strcasecmp($from_host, $here_host) !== 0;
    }

    /**
     * The database restore replaces wp_options, which deletes the job row.
     * The file lets the next step find the job again.
     *
     * @return string
     */
    private static function job_file() {
        return Vault_Warp_Paths::storage_dir() . '/active-job.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function open_job() {
        return self::read_job_file();
    }

    private static function read_job_file() {
        $path = self::job_file();
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? self::open_job_secrets($data) : null;
    }

    private static function delete_job_file() {
        $path = self::job_file();
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * @param string $dir
     * @return array<string, mixed>
     */
    private static function state($dir) {
        $path = $dir . '/state.json';
        if (!file_exists($path)) {
            return array();
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : array();
    }

    /**
     * @param string $dir
     * @param array<string, mixed> $state
     */
    private static function save_state($dir, $state) {
        Vault_Warp_Paths::write_private($dir . '/state.json', wp_json_encode($state));
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function blank_manifest($job, $settings) {
        return array(
            'product' => 'vault-warp',
            'format' => 1,
            'id' => $job['id'],
            'site_url' => site_url(),
            'home_url' => home_url(),
            'table_prefix' => $GLOBALS['wpdb']->prefix,
            'created' => time(),
            'complete' => false,
            'incremental' => !empty($job['incremental']),
            'parent_id' => isset($job['parent_id']) ? $job['parent_id'] : '',
            'encrypted' => false,
            'anonymized' => !empty($settings['anonymize']),
            'files' => array(),
        );
    }

    /**
     * @param string $dir
     * @return array<string, mixed>
     */
    private static function read_manifest($dir) {
        $path = $dir . '/manifest.json';
        if (!file_exists($path)) {
            return array();
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : array();
    }

    /**
     * @param string $dir
     * @param array<string, mixed> $manifest
     */
    private static function write_manifest($dir, $manifest) {
        Vault_Warp_Paths::write_private($dir . '/manifest.json', wp_json_encode($manifest));
    }

    private static function arm_plugin_guard() {
        if (!defined('WPMU_PLUGIN_DIR') || !defined('VAULT_WARP_DIR')) {
            return;
        }
        if (!is_dir(WPMU_PLUGIN_DIR)) {
            wp_mkdir_p(WPMU_PLUGIN_DIR);
        }
        $src = VAULT_WARP_DIR . 'includes/restore-guard.php';
        $dest = WPMU_PLUGIN_DIR . '/vault-warp-restore-guard.php';
        if (is_file($src)) {
            copy($src, $dest);
        }
    }

    private static function disarm_plugin_guard() {
        if (!defined('WPMU_PLUGIN_DIR')) {
            return;
        }
        $dest = WPMU_PLUGIN_DIR . '/vault-warp-restore-guard.php';
        if (is_file($dest)) {
            unlink($dest);
        }
    }

    /**
     * The database dump replaces the catalog. Save this server's list first.
     *
     * @param array<string, mixed> $job
     */
    private static function snapshot_catalog($job) {
        $path = self::catalog_snapshot_path($job);
        if ($path === '' || is_file($path)) {
            return;
        }
        Vault_Warp_Paths::write_private($path, wp_json_encode(Vault_Warp_Options::catalog()));
    }

    /**
     * Put this server's backups back after the dump, and keep retention off them.
     *
     * @param array<string, mixed> $job
     */
    private static function keep_local_catalog($job) {
        $saved = array();
        $path = self::catalog_snapshot_path($job);
        if ($path !== '' && is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            unlink($path);
            if (is_array($decoded)) {
                $saved = $decoded;
            }
        }
        $destination = isset($job['new_url']) ? (string) $job['new_url'] : '';
        if ($destination === '') {
            $destination = home_url();
        }
        $also = isset($job['backup_id']) ? (string) $job['backup_id'] : '';
        $kept_count = self::merge_local_catalog($saved, $destination, $also);
        if ($kept_count === 1) {
            self::note($job, 'Kept 1 backup from before this copy. Retention will not remove it.');
        } elseif ($kept_count > 1) {
            self::note($job, 'Kept ' . $kept_count . ' backups from before this copy. Retention will not remove them.');
        } else {
            self::note($job, 'No backups from before this copy were still on this server.');
        }
    }

    /**
     * Put this server's own backups back into the list and pin them.
     *
     * @return int How many were pinned.
     */
    public static function relist_local_backups() {
        return self::merge_local_catalog(array(), home_url(), '');
    }

    /**
     * @param array<int, mixed> $saved
     * @param string $destination
     * @param string $also_id
     * @return int
     */
    private static function merge_local_catalog($saved, $destination, $also_id) {
        $prior = array();
        foreach ($saved as $row) {
            if (!is_array($row) || empty($row['id']) || !vault_warp_safe_id((string) $row['id'])) {
                continue;
            }
            $prior[(string) $row['id']] = $row;
        }
        $rows = array();
        $pinned = 0;
        foreach (self::sets_on_disk() as $id => $row) {
            $keep = isset($prior[$id]) || self::same_site(isset($row['site_url']) ? (string) $row['site_url'] : '', $destination);
            if (!$keep && $id !== $also_id) {
                continue;
            }
            if ($keep) {
                if (isset($prior[$id]) && is_array($prior[$id])) {
                    $row = array_merge($row, $prior[$id]);
                }
                $row['pinned'] = 1;
                $pinned++;
            }
            $row['id'] = $id;
            $rows[] = $row;
        }
        usort($rows, function ($a, $b) {
            $at = isset($a['time']) ? (int) $a['time'] : 0;
            $bt = isset($b['time']) ? (int) $b['time'] : 0;
            if ($at === $bt) {
                return 0;
            }
            return $at > $bt ? -1 : 1;
        });
        update_option(Vault_Warp_Options::CATALOG, $rows, false);
        return $pinned;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function sets_on_disk() {
        $root = Vault_Warp_Paths::storage_dir() . '/sets';
        $found = array();
        if (!is_dir($root)) {
            return $found;
        }
        $items = scandir($root);
        if (!is_array($items)) {
            return $found;
        }
        foreach ($items as $id) {
            if (!vault_warp_safe_id($id)) {
                continue;
            }
            $dir = $root . '/' . $id;
            if (!is_file($dir . '/manifest.json')) {
                continue;
            }
            $found[$id] = self::row_from_set($id, $dir);
        }
        return $found;
    }

    /**
     * @param string $id
     * @param string $dir
     * @return array<string, mixed>
     */
    private static function row_from_set($id, $dir) {
        $manifest = self::read_manifest($dir);
        $bytes = 0;
        $files = array();
        $checksums = array();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $name => $info) {
                if (!is_string($name)) {
                    continue;
                }
                $files[] = $name;
                $checksums[$name] = is_array($info) && isset($info['sha256']) ? $info['sha256'] : '';
                $bytes += is_array($info) && isset($info['bytes']) ? (int) $info['bytes'] : 0;
            }
        }
        $files[] = 'manifest.json';
        $site = '';
        if (!empty($manifest['home_url'])) {
            $site = (string) $manifest['home_url'];
        } elseif (!empty($manifest['site_url'])) {
            $site = (string) $manifest['site_url'];
        }
        return array(
            'id' => $id,
            'time' => isset($manifest['created']) ? (int) $manifest['created'] : time(),
            'site_url' => $site,
            'incremental' => !empty($manifest['incremental']) ? 1 : 0,
            'parent_id' => isset($manifest['parent_id']) ? (string) $manifest['parent_id'] : '',
            'bytes' => $bytes,
            'destinations' => array('local'),
            'encrypted' => !empty($manifest['encrypted']) ? 1 : 0,
            'anonymized' => !empty($manifest['anonymized']) ? 1 : 0,
            'files' => $files,
            'checksums' => $checksums,
            'remote' => array(),
            'pinned' => 0,
            'note' => self::note_on_disk($dir),
        );
    }

    /**
     * @param string $url
     * @param string $destination
     * @return bool
     */
    private static function same_site($url, $destination) {
        $left = wp_parse_url($url, PHP_URL_HOST);
        $right = wp_parse_url($destination, PHP_URL_HOST);
        return is_string($left) && $left !== '' && is_string($right) && strcasecmp($left, $right) === 0;
    }

    /**
     * @param array<string, mixed> $job
     * @return string
     */
    private static function catalog_snapshot_path($job) {
        $id = isset($job['id']) ? (string) $job['id'] : '';
        if (!vault_warp_safe_id($id)) {
            return '';
        }
        return Vault_Warp_Paths::storage_dir() . '/catalog-before-' . $id . '.json';
    }

    /**
     * @param array<string, mixed> $job
     * @param array<int, string>|null $destinations
     */
    private static function record_catalog($job, $destinations = null) {
        $dir = Vault_Warp_Paths::set_dir($job['id']);
        $manifest = self::read_manifest($dir);
        $bytes = 0;
        $files = array();
        $checksums = array();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $name => $info) {
                $files[] = $name;
                $checksums[$name] = isset($info['sha256']) ? $info['sha256'] : '';
                $bytes += isset($info['bytes']) ? (int) $info['bytes'] : 0;
            }
        }
        $files[] = 'manifest.json';
        $note = self::note_on_disk($dir);
        $existing = Vault_Warp_Options::find_backup($job['id']);
        if ($note === '' && is_array($existing) && !empty($existing['note'])) {
            $note = Vault_Warp_Options::clean_note($existing['note']);
        }
        Vault_Warp_Options::add_backup(array(
            'id' => $job['id'],
            'time' => time(),
            'site_url' => site_url(),
            'incremental' => !empty($job['incremental']) ? 1 : 0,
            'parent_id' => isset($job['parent_id']) ? $job['parent_id'] : '',
            'bytes' => $bytes,
            'destinations' => $destinations === null ? Vault_Warp_Options::get()['destinations'] : $destinations,
            'encrypted' => !empty($job['encrypted']) ? 1 : 0,
            'anonymized' => !empty($job['anonymized']) ? 1 : 0,
            'files' => $files,
            'checksums' => $checksums,
            'remote' => isset($job['remote']) ? $job['remote'] : array(),
            'pinned' => !empty($job['pin']) ? 1 : 0,
            'note' => $note,
        ));
    }

    /**
     * @param string $dir
     * @return string
     */
    private static function note_on_disk($dir) {
        $path = $dir . '/note.txt';
        if (!is_file($path)) {
            return '';
        }
        return Vault_Warp_Options::clean_note((string) file_get_contents($path));
    }

    /**
     * @return string
     */
    private static function latest_inventory_id() {
        foreach (Vault_Warp_Options::catalog() as $row) {
            if (empty($row['id']) || !vault_warp_safe_id($row['id'])) {
                continue;
            }
            $path = Vault_Warp_Paths::storage_dir() . '/sets/' . $row['id'] . '/files.json';
            if (file_exists($path)) {
                return $row['id'];
            }
        }
        return '';
    }

    /**
     * @param string $id
     * @return array<int, string>
     */
    private static function chain($id) {
        $ids = array();
        $guard = 0;
        while ($id !== '' && $guard < 40) {
            array_unshift($ids, $id);
            $manifest = self::read_manifest(Vault_Warp_Paths::set_dir($id));
            if (empty($manifest['incremental']) || empty($manifest['parent_id'])) {
                break;
            }
            $id = (string) $manifest['parent_id'];
            $guard++;
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int, string>
     */
    private static function tables($settings) {
        global $wpdb;
        $all = $wpdb->get_col('SHOW TABLES');
        $chosen = isset($settings['tables']) && is_array($settings['tables']) ? $settings['tables'] : array();
        $out = array();
        if (!is_array($all)) {
            return $out;
        }
        foreach ($all as $table) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                continue;
            }
            if (strpos($table, $wpdb->prefix) !== 0) {
                continue;
            }
            if ($chosen && !in_array($table, $chosen, true)) {
                continue;
            }
            $out[] = $table;
        }
        return $out;
    }

    /**
     * @param string $table
     * @return string
     */
    private static function numeric_pk($table) {
        global $wpdb;
        $cols = $wpdb->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        $pk = '';
        if (!is_array($cols)) {
            return '';
        }
        foreach ($cols as $col) {
            if ($col['Key'] !== 'PRI') {
                continue;
            }
            if ($pk !== '') {
                return '';
            }
            $pk = $col['Field'];
            if (strpos(strtolower($col['Type']), 'int') === false) {
                return '';
            }
        }
        return preg_match('/^[A-Za-z0-9_]+$/', $pk) ? $pk : '';
    }

    /**
     * @param string $table
     * @return string
     */
    private static function any_pk($table) {
        global $wpdb;
        $cols = $wpdb->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        $pk = '';
        if (!is_array($cols)) {
            return '';
        }
        foreach ($cols as $col) {
            if ($col['Key'] !== 'PRI') {
                continue;
            }
            if ($pk !== '') {
                return '';
            }
            $pk = $col['Field'];
        }
        return preg_match('/^[A-Za-z0-9_]+$/', $pk) ? $pk : '';
    }

    /**
     * @param string $table
     * @param array<string, mixed> $row
     * @param string $prefix
     * @return array<string, mixed>
     */
    private static function anonymize_row($table, $row, $prefix) {
        if ($table === $prefix . 'users') {
            $id = isset($row['ID']) ? $row['ID'] : '0';
            $row['user_email'] = 'user' . $id . '@example.invalid';
            $row['user_pass'] = wp_hash_password(wp_generate_password(24, true, true));
            $row['display_name'] = 'User ' . $id;
            $row['user_nicename'] = 'user-' . $id;
            $row['user_url'] = '';
            if (isset($row['user_activation_key'])) {
                $row['user_activation_key'] = '';
            }
        }
        if ($table === $prefix . 'usermeta' && isset($row['meta_key'])) {
            $blank = array('first_name', 'last_name', 'nickname', 'description', 'session_tokens');
            if (in_array($row['meta_key'], $blank, true)) {
                $row['meta_value'] = '';
            }
        }
        return $row;
    }

    /**
     * @param string $table
     * @param array<string, mixed> $row
     * @return string
     */
    private static function insert_sql($table, $row) {
        $cols = array();
        $vals = array();
        foreach ($row as $col => $value) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $col)) {
                continue;
            }
            $cols[] = '`' . $col . '`';
            if ($value === null) {
                $vals[] = 'NULL';
            } else {
                $vals[] = "'" . esc_sql((string) $value) . "'";
            }
        }
        return 'INSERT INTO `' . $table . '` (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n";
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    private static function component_plan($settings) {
        $uploads = wp_upload_dir();
        $plan = array(
            array('name' => 'plugins', 'root' => WP_PLUGIN_DIR, 'prefix' => 'plugins', 'zip' => 'plugins.zip'),
            array('name' => 'themes', 'root' => get_theme_root(), 'prefix' => 'themes', 'zip' => 'themes.zip'),
            array('name' => 'uploads', 'root' => $uploads['basedir'], 'prefix' => 'uploads', 'zip' => 'uploads.zip'),
        );
        $mu = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        if (is_dir($mu)) {
            $plan[] = array('name' => 'muplugins', 'root' => $mu, 'prefix' => 'muplugins', 'zip' => 'muplugins.zip');
        }
        $extra = self::extra_items($settings);
        if ($extra) {
            $plan[] = array('name' => 'extra', 'root' => ABSPATH, 'prefix' => 'extra', 'zip' => 'extra.zip', 'items' => $extra);
        }
        return $plan;
    }

    /**
     * @param array<string, mixed> $comp
     * @return array<int, array<string, mixed>>
     */
    private static function initial_stack($comp) {
        if ($comp['name'] !== 'extra') {
            return array(array('dir' => $comp['root'], 'rel' => ''));
        }
        $stack = array();
        foreach ($comp['items'] as $item) {
            $stack[] = $item;
        }
        return $stack;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    private static function extra_items($settings) {
        $items = array();
        $root = realpath(ABSPATH);
        if (!$root) {
            return $items;
        }
        $lines = preg_split('/\r\n|\r|\n/', (string) $settings['extra_paths']);
        if (!is_array($lines)) {
            return $items;
        }
        foreach ($lines as $line) {
            $line = trim(str_replace('\\', '/', $line), '/');
            if ($line === '' || strpos($line, '..') !== false) {
                continue;
            }
            $full = realpath(ABSPATH . $line);
            if (!$full || ($full !== $root && strpos($full, $root . '/') !== 0)) {
                continue;
            }
            if (self::in_storage($full)) {
                continue;
            }
            if (is_file($full)) {
                $items[] = array('file' => $full, 'rel' => $line, 'dir' => dirname($full));
            } elseif (is_dir($full)) {
                $items[] = array('dir' => $full, 'rel' => $line);
            }
        }
        return $items;
    }

    /**
     * @return array<int, string>
     */
    private static function exclude_lines() {
        $settings = Vault_Warp_Options::get();
        $lines = preg_split('/\r\n|\r|\n/', (string) $settings['exclude']);
        return is_array($lines) ? $lines : array();
    }

    /**
     * @param string $rel
     * @param array<int, string> $lines
     * @return bool
     */
    private static function excluded($rel, $lines) {
        $rel = str_replace('\\', '/', $rel);
        $segments = explode('/', $rel);
        foreach ($lines as $line) {
            $line = trim(str_replace('\\', '/', (string) $line), '/');
            if ($line === '') {
                continue;
            }
            if (in_array($line, $segments, true)) {
                return true;
            }
            if ($rel === $line || strpos($rel, $line . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function in_storage($path) {
        $storage = realpath(Vault_Warp_Paths::storage_dir());
        $real = realpath($path);
        if (!$storage || !$real) {
            return false;
        }
        return $real === $storage || strpos($real, $storage . '/') === 0;
    }

    /**
     * @return array<int, string>
     */
    private static function payload_names() {
        return array('database.sql', 'database.sql.enc', 'plugins.zip', 'themes.zip', 'uploads.zip', 'muplugins.zip', 'extra.zip', 'increment.zip', 'files.json', 'increment.json');
    }

    /**
     * @param string $name
     * @return string
     */
    /**
     * Remove files in one restored area that the backup will replace.
     * Vault Warp stays on disk so this request can finish.
     *
     * @param array<string, mixed> $job
     * @param string $component
     * @param int $deadline
     * @return bool True when this area is empty of old files.
     */
    private static function clean_component(&$job, $component, $deadline) {
        $root = self::component_root($component);
        if ($root === '' || !is_dir($root)) {
            return true;
        }
        $key = 'clean_left_' . $component;
        if (!isset($job[$key]) || !is_array($job[$key])) {
            $items = scandir($root);
            $job[$key] = array();
            if (is_array($items)) {
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') {
                        continue;
                    }
                    if ($component === 'plugins' && ($item === 'vault-warp' || $item === 'holdfast')) {
                        continue;
                    }
                    $job[$key][] = $item;
                }
            }
            self::note($job, 'Cleaning ' . $component . ' before restore.');
        }
        while (!empty($job[$key]) && time() < $deadline) {
            $item = array_shift($job[$key]);
            $path = rtrim($root, '/') . '/' . $item;
            if (self::in_storage($path)) {
                continue;
            }
            self::remove_path($path, $root);
        }
        if (!empty($job[$key])) {
            return false;
        }
        unset($job[$key]);
        return true;
    }

    /**
     * @param string $path
     * @param string $root
     */
    private static function remove_path($path, $root) {
        if ($path === '' || $path === $root || !file_exists($path) && !is_link($path)) {
            return;
        }
        if (!Vault_Warp_Paths::is_under($path, $root)) {
            return;
        }
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        $items = scandir($path);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            self::remove_path($path . '/' . $item, $root);
        }
        rmdir($path);
    }

    /**
     * Prefix recorded in the backup, or the prefix of the first core table in this statement.
     *
     * @param array<string, mixed> $job
     * @param string $statement
     * @return string
     */
    private static function backup_prefix($job, $statement) {
        $id = isset($job['backup_id']) ? (string) $job['backup_id'] : '';
        if ($id !== '') {
            $manifest = self::read_manifest(Vault_Warp_Paths::set_dir($id));
            if (!empty($manifest['table_prefix']) && vault_warp_prefix_safe((string) $manifest['table_prefix'])) {
                return (string) $manifest['table_prefix'];
            }
        }
        if (preg_match('/`([A-Za-z0-9_]+)`/', $statement, $found)) {
            return vault_warp_prefix_from_table($found[1]);
        }
        return '';
    }

    /**
     * @return true|WP_Error
     */
    private static function prefix_config_ready() {
        $path = self::config_path();
        if ($path === '' || !is_file($path) || !is_writable($path)) {
            return new WP_Error('vault_warp_prefix', 'wp-config.php cannot be updated, so a new table prefix was not used. Restore into this site\'s prefix instead.');
        }
        $text = (string) file_get_contents($path);
        if (!preg_match('/^\$table_prefix\s*=\s*[\'"][A-Za-z0-9_]*[\'"]\s*;/m', $text)) {
            return new WP_Error('vault_warp_prefix', 'The table prefix line in wp-config.php was not found. Restore into this site\'s prefix instead.');
        }
        return true;
    }

    /**
     * @param string $prefix
     * @return true|WP_Error
     */
    private static function write_site_prefix($prefix) {
        if (!vault_warp_prefix_new($prefix)) {
            return new WP_Error('vault_warp_prefix', 'That table prefix cannot be written to wp-config.php.');
        }
        $path = self::config_path();
        if ($path === '' || !is_file($path) || !is_writable($path)) {
            return new WP_Error('vault_warp_prefix', 'The tables were restored, but wp-config.php could not be updated to prefix ' . $prefix . '.');
        }
        $text = (string) file_get_contents($path);
        $count = 0;
        $next = preg_replace(
            '/^(\$table_prefix\s*=\s*)([\'"])[A-Za-z0-9_]*([\'"])(\s*;)/m',
            '${1}${2}' . $prefix . '${3}${4}',
            $text,
            1,
            $count
        );
        if (!is_string($next) || $count !== 1) {
            return new WP_Error('vault_warp_prefix', 'The tables were restored, but the table prefix line in wp-config.php was not found.');
        }
        if (file_put_contents($path, $next) === false) {
            return new WP_Error('vault_warp_prefix', 'The tables were restored, but wp-config.php could not be saved.');
        }
        return true;
    }

    /**
     * @return string
     */
    private static function config_path() {
        if (defined('ABSPATH') && is_file(ABSPATH . 'wp-config.php')) {
            return ABSPATH . 'wp-config.php';
        }
        if (defined('ABSPATH') && is_file(dirname(ABSPATH) . '/wp-config.php')) {
            return dirname(ABSPATH) . '/wp-config.php';
        }
        return '';
    }

    /**
     * Drop tables this site still has that the loaded dump did not replace.
     *
     * @param array<string, mixed> $job
     */
    private static function drop_extra_tables($job) {
        global $wpdb;
        $keep = isset($job['dump_tables']) && is_array($job['dump_tables']) ? $job['dump_tables'] : array();
        $tables = $wpdb->get_col('SHOW TABLES');
        if (!is_array($tables)) {
            return;
        }
        $prefix = isset($job['table_prefix']) && vault_warp_prefix_safe((string) $job['table_prefix'])
            ? (string) $job['table_prefix']
            : $wpdb->prefix;
        foreach ($tables as $table) {
            if (!is_string($table) || strpos($table, $prefix) !== 0) {
                continue;
            }
            if (isset($keep[$table]) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                continue;
            }
            $wpdb->query('DROP TABLE `' . $table . '`');
            self::note($job, 'Dropped table ' . $table . '. It was not in the backup.');
        }
    }

    private static function component_root($name) {
        if ($name === 'plugins') {
            return WP_PLUGIN_DIR;
        }
        if ($name === 'themes') {
            return get_theme_root();
        }
        if ($name === 'uploads') {
            $uploads = wp_upload_dir();
            return $uploads['basedir'];
        }
        if ($name === 'muplugins') {
            return defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        }
        if ($name === 'extra') {
            return ABSPATH;
        }
        return '';
    }

    /**
     * A plugin directory or single-file plugin name from a backup.
     *
     * @param string $slug
     * @return bool
     */
    public static function safe_plugin_slug($slug) {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,180}$/', (string) $slug);
    }

    /**
     * Plugins stored in one backup, including the full set an incremental backup still represents.
     *
     * @param string $id
     * @return array<int, array<string, string>>
     */
    public static function plugins_in_backup($id) {
        if (!vault_warp_safe_id($id)) {
            return array();
        }
        $slugs = self::plugin_slugs_in_backup($id);
        $headers = self::plugin_headers_in_backup($id);
        $rows = array();
        foreach ($slugs as $slug) {
            $name = $slug;
            $version = '';
            if (isset($headers[$slug])) {
                if ($headers[$slug]['name'] !== '') {
                    $name = $headers[$slug]['name'];
                }
                $version = $headers[$slug]['version'];
            }
            $rows[] = array(
                'slug' => $slug,
                'name' => $name,
                'version' => $version,
            );
        }
        usort($rows, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $rows;
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function decide_vault_warp(&$job) {
        $job['vault_warp_checked'] = 1;
        $job['skip_vault_warp'] = 0;
        $headers = self::plugin_headers_in_backup($job['backup_id']);
        $slugs = self::plugin_slugs_in_backup($job['backup_id']);
        $present = in_array('vault-warp', $slugs, true) || in_array('holdfast', $slugs, true);
        if (!$present && !isset($headers['vault-warp']) && !isset($headers['holdfast'])) {
            return;
        }
        $version = '';
        if (isset($headers['vault-warp']['version'])) {
            $version = (string) $headers['vault-warp']['version'];
        } elseif (isset($headers['holdfast']['version'])) {
            $version = (string) $headers['holdfast']['version'];
        }
        if ($version === '' || version_compare($version, VAULT_WARP_VERSION, '<')) {
            $job['skip_vault_warp'] = 1;
            if ($version === '') {
                self::note($job, 'Left Vault Warp ' . VAULT_WARP_VERSION . ' in place. The backup copy has no version number.');
            } else {
                self::note($job, 'Left Vault Warp ' . VAULT_WARP_VERSION . ' in place. The backup has Vault Warp ' . $version . '.');
            }
        }
    }

    /**
     * @param string $name
     * @param array<string, mixed> $job
     * @return bool
     */
    private static function restore_this_entry($name, $job) {
        $name = str_replace('\\', '/', (string) $name);
        if (basename($name) === 'vault-warp-restore-guard.php') {
            return false;
        }
        $selected = isset($job['components']) && is_array($job['components']) ? $job['components'] : array();
        $map = array(
            'plugins/' => 'plugins',
            'themes/' => 'themes',
            'uploads/' => 'uploads',
            'muplugins/' => 'muplugins',
            'extra/' => 'extra',
        );
        foreach ($map as $prefix => $component) {
            if (strpos($name, $prefix) !== 0) {
                continue;
            }
            if (!in_array($component, $selected, true)) {
                return false;
            }
            if ($component === 'plugins') {
                return self::restore_this_plugin($name, $job);
            }
            return true;
        }
        return true;
    }

    /**
     * @param string $name Path inside plugins.zip, or the part after plugins/.
     * @param array<string, mixed> $job
     * @return bool
     */
    private static function restore_this_plugin($name, $job) {
        $name = str_replace('\\', '/', (string) $name);
        if (strpos($name, 'plugins/') === 0) {
            $name = substr($name, 8);
        }
        $slug = strpos($name, '/') === false ? $name : substr($name, 0, strpos($name, '/'));
        if (!self::safe_plugin_slug($slug)) {
            return false;
        }
        if ($slug === 'holdfast' || ($slug === 'vault-warp' && !empty($job['skip_vault_warp']))) {
            return false;
        }
        if (!empty($job['plugin_slugs']) && is_array($job['plugin_slugs']) && !in_array($slug, $job['plugin_slugs'], true)) {
            return false;
        }
        return true;
    }

    /**
     * @param string $id
     * @return array<int, string>
     */
    private static function plugin_slugs_in_backup($id) {
        $slugs = array();
        $map = self::file_map($id);
        foreach ($map as $path => $meta) {
            unset($meta);
            $slug = self::slug_from_plugin_path((string) $path);
            if ($slug !== '') {
                $slugs[$slug] = $slug;
            }
        }
        if (!$slugs) {
            foreach (self::chain($id) as $set_id) {
                $dir = Vault_Warp_Paths::set_dir($set_id);
                self::slugs_from_zip($dir . '/plugins.zip', $slugs);
                self::slugs_from_zip($dir . '/increment.zip', $slugs);
            }
        }
        return array_values($slugs);
    }

    /**
     * @param string $id
     * @return array<string, array{name: string, version: string}>
     */
    private static function plugin_headers_in_backup($id) {
        $headers = array();
        if (!vault_warp_safe_id($id) || !class_exists('ZipArchive')) {
            return $headers;
        }
        foreach (self::chain($id) as $set_id) {
            $dir = Vault_Warp_Paths::set_dir($set_id);
            self::headers_from_zip($dir . '/plugins.zip', $headers);
            self::headers_from_zip($dir . '/increment.zip', $headers);
        }
        return $headers;
    }

    /**
     * @param string $id
     * @return array<string, mixed>
     */
    private static function file_map($id) {
        if (!vault_warp_safe_id($id)) {
            return array();
        }
        $path = Vault_Warp_Paths::set_dir($id) . '/files.json';
        if (!is_file($path)) {
            return array();
        }
        $map = json_decode((string) file_get_contents($path), true);
        return is_array($map) ? $map : array();
    }

    /**
     * @param string $path
     * @return string
     */
    private static function slug_from_plugin_path($path) {
        $path = str_replace('\\', '/', $path);
        if (strpos($path, 'plugins/') !== 0) {
            return '';
        }
        $rest = substr($path, 8);
        if ($rest === '' || strpos($rest, '../') !== false) {
            return '';
        }
        $slug = strpos($rest, '/') === false ? $rest : substr($rest, 0, strpos($rest, '/'));
        return self::safe_plugin_slug($slug) ? $slug : '';
    }

    /**
     * @param string $zip_path
     * @param array<string, string> $slugs
     */
    private static function slugs_from_zip($zip_path, &$slugs) {
        if (!is_file($zip_path) || !class_exists('ZipArchive')) {
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name)) {
                continue;
            }
            $rel = str_replace('\\', '/', $name);
            if (strpos($rel, 'plugins/') === 0) {
                $rel = substr($rel, 8);
            } elseif (basename($zip_path) !== 'plugins.zip') {
                continue;
            }
            $slug = strpos($rel, '/') === false ? $rel : substr($rel, 0, strpos($rel, '/'));
            if (self::safe_plugin_slug($slug)) {
                $slugs[$slug] = $slug;
            }
        }
        $zip->close();
    }

    /**
     * @param string $zip_path
     * @param array<string, array{name: string, version: string}> $headers
     */
    private static function headers_from_zip($zip_path, &$headers) {
        if (!is_file($zip_path)) {
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return;
        }
        $from_plugins = basename($zip_path) === 'plugins.zip';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || substr($name, -4) !== '.php') {
                continue;
            }
            $rel = str_replace('\\', '/', $name);
            if (strpos($rel, 'plugins/') === 0) {
                $rel = substr($rel, 8);
            } elseif (!$from_plugins) {
                continue;
            }
            if (!preg_match('#^([^/]+\.php|([^/]+)/\2\.php)$#', $rel, $match)) {
                continue;
            }
            $slug = (substr($rel, -4) === '.php' && strpos($rel, '/') === false) ? $rel : $match[2];
            if (!self::safe_plugin_slug($slug)) {
                continue;
            }
            $chunk = $zip->getFromIndex($i, 8192);
            if (!is_string($chunk)) {
                continue;
            }
            $parsed = self::plugin_header($chunk);
            if ($parsed['name'] === '' && $parsed['version'] === '') {
                continue;
            }
            $headers[$slug] = $parsed;
        }
        $zip->close();
    }

    /**
     * @param string $chunk
     * @return array{name: string, version: string}
     */
    private static function plugin_header($chunk) {
        $name = '';
        $version = '';
        if (preg_match('/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $chunk, $match)) {
            $name = trim(wp_strip_all_tags($match[1]));
        }
        if (preg_match('/^[ \t\/*#@]*Version:\s*([0-9A-Za-z._+-]+)/mi', $chunk, $match)) {
            $version = $match[1];
        }
        if (strlen($name) > 80) {
            $name = substr($name, 0, 80);
        }
        return array('name' => $name, 'version' => $version);
    }

    /**
     * @param string $zip_path
     * @param string $root
     * @param int $index
     * @param int $deadline
     * @param callable|null $allow
     * @return int|string Next index, -1 when finished, or an error string.
     */
    private static function extract_zip($zip_path, $root, $index, $deadline, $allow = null) {
        if (!file_exists($zip_path)) {
            return -1;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return 'Could not open ' . basename($zip_path);
        }
        $total = $zip->numFiles;
        $count = 0;
        while ($index < $total && $count < 40 && time() < $deadline) {
            $name = $zip->getNameIndex($index);
            $index++;
            $count++;
            if (!is_string($name) || !self::safe_zip_name($name) || vault_warp_zip_entry_is_link($zip, $index - 1) || basename($name) === 'vault-warp-restore-guard.php') {
                continue;
            }
            if (is_callable($allow) && !$allow($name)) {
                continue;
            }
            $target = rtrim($root, '/') . '/' . $name;
            $parent = dirname($target);
            if (!wp_mkdir_p($parent)) {
                $zip->close();
                return 'Could not create the folder for ' . $name . '. The web server is not allowed to write there.';
            }
            if (!Vault_Warp_Paths::is_under($target, $root)) {
                $zip->close();
                return 'Refusing to write outside the restore folder: ' . $name;
            }
            if (is_link($target)) {
                unlink($target);
            }
            $zip->extractTo($root, $name);
            if (is_link($target)) {
                unlink($target);
            }
        }
        $zip->close();
        if ($index >= $total) {
            return -1;
        }
        return $index;
    }

    /**
     * @param string $zip_path
     * @param int $index
     * @param int $deadline
     * @return int|string
     */
    private static function extract_increment($zip_path, $index, $deadline, $allow = null) {
        if (!file_exists($zip_path)) {
            return -1;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return 'Could not open the incremental archive.';
        }
        $total = $zip->numFiles;
        $count = 0;
        $tmp = Vault_Warp_Paths::storage_dir() . '/inc-tmp';
        wp_mkdir_p($tmp);
        while ($index < $total && $count < 20 && time() < $deadline) {
            $name = $zip->getNameIndex($index);
            $index++;
            $count++;
            if (!is_string($name) || !self::safe_zip_name($name) || vault_warp_zip_entry_is_link($zip, $index - 1) || basename($name) === 'vault-warp-restore-guard.php') {
                continue;
            }
            if (is_callable($allow) && !$allow($name)) {
                continue;
            }
            $extracted = $tmp . '/' . $name;
            if (is_link($extracted)) {
                unlink($extracted);
            }
            $zip->extractTo($tmp, $name);
            $extracted = $tmp . '/' . $name;
            $target = self::mapped_target($name);
            if (is_link($extracted)) {
                unlink($extracted);
                continue;
            }
            if ($target === '' || !file_exists($extracted)) {
                continue;
            }
            $root = self::root_for_key($name);
            if (!wp_mkdir_p(dirname($target))) {
                $zip->close();
                return 'Could not create the folder for ' . $name . '. The web server is not allowed to write there.';
            }
            if (!Vault_Warp_Paths::is_under($target, $root)) {
                $zip->close();
                return 'Refusing to write ' . $name;
            }
            if (is_link($target)) {
                unlink($target);
            }
            rename($extracted, $target);
        }
        $zip->close();
        if ($index >= $total) {
            return -1;
        }
        return $index;
    }

    /**
     * @param string $key
     */
    private static function delete_mapped($key) {
        $target = self::mapped_target($key);
        $root = self::root_for_key($key);
        if ($target === '' || !is_file($target) || !Vault_Warp_Paths::is_under($target, $root)) {
            return;
        }
        unlink($target);
    }

    /**
     * @param string $key
     * @return string
     */
    private static function mapped_target($key) {
        $key = str_replace('\\', '/', $key);
        if (strpos($key, 'plugins/') === 0) {
            return WP_PLUGIN_DIR . '/' . substr($key, 8);
        }
        if (strpos($key, 'themes/') === 0) {
            return get_theme_root() . '/' . substr($key, 7);
        }
        if (strpos($key, 'uploads/') === 0) {
            $uploads = wp_upload_dir();
            return $uploads['basedir'] . '/' . substr($key, 8);
        }
        if (strpos($key, 'muplugins/') === 0) {
            $root = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
            return $root . '/' . substr($key, 10);
        }
        if (strpos($key, 'extra/') === 0) {
            return ABSPATH . substr($key, 6);
        }
        return '';
    }

    /**
     * @param string $key
     * @return string
     */
    private static function root_for_key($key) {
        if (strpos($key, 'plugins/') === 0) {
            return WP_PLUGIN_DIR;
        }
        if (strpos($key, 'themes/') === 0) {
            return get_theme_root();
        }
        if (strpos($key, 'uploads/') === 0) {
            $uploads = wp_upload_dir();
            return $uploads['basedir'];
        }
        if (strpos($key, 'muplugins/') === 0) {
            return defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        }
        return ABSPATH;
    }

    /**
     * @param string $name
     * @return bool
     */
    private static function safe_zip_name($name) {
        return vault_warp_safe_entry_name($name);
    }

    private static function touch_maintenance() {
        update_option('vault_warp_front_down', time(), false);
        self::remove_core_maintenance();
    }

    private static function clear_maintenance() {
        delete_option('vault_warp_front_down');
        self::remove_core_maintenance();
    }

    /**
     * WordPress stops admin requests, including this job, while .maintenance exists.
     */
    private static function remove_core_maintenance() {
        $path = ABSPATH . '.maintenance';
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Visitors see a short notice while files are being restored. Admin and the job stay up.
     */
    public static function front_notice() {
        if (!get_option('vault_warp_front_down')) {
            return;
        }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        status_header(503);
        header('Retry-After: 600');
        wp_die('This site is being restored. Check back in a minute.', 'Maintenance', array('response' => 503));
    }

    /**
     * Unpack a Vault Warp bundle into local storage.
     *
     * @param string $tmp
     * @return string|WP_Error Backup id.
     */
    public static function import_bundle($tmp) {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('vault_warp_zip', 'PHP zip is not installed.');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            return new WP_Error('vault_warp_zip', 'Could not open that zip.');
        }
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        if (!self::known_archive($manifest)) {
            $zip->close();
            return new WP_Error('vault_warp_zip', 'That zip is not a Vault Warp bundle.');
        }
        $id = isset($manifest['id']) ? (string) $manifest['id'] : '';
        if (!vault_warp_safe_id($id)) {
            $zip->close();
            return new WP_Error('vault_warp_zip', 'The bundle id is not valid.');
        }
        if (Vault_Warp_Options::find_backup($id)) {
            $zip->close();
            return new WP_Error('vault_warp_zip', 'This backup is already on the site.');
        }
        $dir = Vault_Warp_Paths::storage_dir() . '/sets/' . $id;
        if (file_exists($dir)) {
            $zip->close();
            return new WP_Error('vault_warp_zip', 'This backup is already on the server.');
        }
        if (!wp_mkdir_p($dir)) {
            $zip->close();
            return new WP_Error('vault_warp_zip', 'Could not create the backup folder.');
        }
        @chmod($dir, 0700);
        $absolute = apply_filters('vault_warp_max_bundle_bytes', self::BUNDLE_BYTES);
        $cap = vault_warp_bundle_byte_cap(is_file($tmp) ? (int) filesize($tmp) : 0, (int) $absolute);
        $total = 0;
        $allowed = array_flip(self::bundle_names());
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || !isset($allowed[$name])) {
                continue;
            }
            $error = self::extract_bundle_entry($zip, $i, $name, $dir, $total, $cap);
            if ($error !== '') {
                $zip->close();
                Vault_Warp_Paths::delete_tree($dir);
                return new WP_Error('vault_warp_zip', $error);
            }
        }
        $zip->close();
        $checked = self::verify_bundle_files($dir, $manifest);
        if (is_string($checked)) {
            Vault_Warp_Paths::delete_tree($dir);
            return new WP_Error('vault_warp_zip', $checked);
        }
        $files = $checked['files'];
        $checksums = $checked['checksums'];
        $bytes = $checked['bytes'];
        $files[] = 'manifest.json';
        Vault_Warp_Options::add_backup(array(
            'id' => $id,
            'time' => isset($manifest['created']) ? (int) $manifest['created'] : time(),
            'site_url' => isset($manifest['site_url']) ? $manifest['site_url'] : '',
            'incremental' => !empty($manifest['incremental']) ? 1 : 0,
            'parent_id' => isset($manifest['parent_id']) ? (string) $manifest['parent_id'] : '',
            'bytes' => $bytes,
            'destinations' => array('local'),
            'encrypted' => !empty($manifest['encrypted']) ? 1 : 0,
            'anonymized' => !empty($manifest['anonymized']) ? 1 : 0,
            'files' => $files,
            'checksums' => $checksums,
            'remote' => array(),
        ));
        Vault_Warp_Log::write('Imported bundle ' . $id);
        return $id;
    }

    /**
     * @return array<int, string>
     */
    private static function bundle_names() {
        return array_merge(array('manifest.json'), self::payload_names());
    }

    /**
     * Stream one allowlisted entry. The running total stops a zip that expands too far.
     *
     * @param ZipArchive $zip
     * @param int $index
     * @param string $name
     * @param string $dir
     * @param int $total
     * @param int $cap
     * @return string Empty when the file was written.
     */
    private static function extract_bundle_entry($zip, $index, $name, $dir, &$total, $cap) {
        if (vault_warp_zip_entry_is_link($zip, $index)) {
            return 'That zip contains a link. Vault Warp will not unpack it.';
        }
        $stat = $zip->statIndex($index);
        $claimed = is_array($stat) && isset($stat['size']) ? (int) $stat['size'] : 0;
        if ($claimed < 0 || $claimed > $cap || $total > $cap - $claimed) {
            return 'That zip expands too far to upload.';
        }
        $in = $zip->getStream($name);
        if (!is_resource($in)) {
            return 'Could not read a file in that zip.';
        }
        $path = $dir . '/' . $name;
        $out = fopen($path, 'wb');
        if (!$out) {
            fclose($in);
            return 'Could not write a file from that zip.';
        }
        $written = 0;
        while (!feof($in)) {
            $buf = fread($in, 1048576);
            if ($buf === false) {
                fclose($in);
                fclose($out);
                if (is_file($path)) {
                    unlink($path);
                }
                return 'Could not read a file in that zip.';
            }
            if ($buf === '') {
                break;
            }
            $written += strlen($buf);
            if ($written > $claimed || $total + $written > $cap) {
                fclose($in);
                fclose($out);
                if (is_file($path)) {
                    unlink($path);
                }
                return 'That zip expands too far to upload.';
            }
            if (fwrite($out, $buf) === false) {
                fclose($in);
                fclose($out);
                if (is_file($path)) {
                    unlink($path);
                }
                return 'Could not write a file from that zip.';
            }
        }
        fclose($in);
        fclose($out);
        if (is_link($path)) {
            unlink($path);
            return 'That zip contains a link. Vault Warp will not unpack it.';
        }
        $total += $written;
        Vault_Warp_Paths::private_file($path);
        return '';
    }

    /**
     * @param string $dir
     * @param array<string, mixed> $manifest
     * @return array{files: array<int, string>, checksums: array<string, string>, bytes: int}|string
     */
    private static function verify_bundle_files($dir, $manifest) {
        if (empty($manifest['files']) || !is_array($manifest['files'])) {
            return 'That zip has no file list.';
        }
        $files = array();
        $checksums = array();
        $bytes = 0;
        $allowed = array_flip(self::payload_names());
        foreach ($manifest['files'] as $name => $info) {
            if (!is_string($name) || !isset($allowed[$name]) || !is_array($info)) {
                return 'That zip lists a file Vault Warp will not accept.';
            }
            $expect = isset($info['sha256']) && is_string($info['sha256']) ? $info['sha256'] : '';
            $path = $dir . '/' . $name;
            $actual = is_file($path) && !is_link($path) ? hash_file('sha256', $path) : '';
            if (!preg_match('/^[a-f0-9]{64}$/', $expect) || !is_string($actual) || !hash_equals($expect, $actual)) {
                return 'A file in that zip does not match its checksum.';
            }
            $files[] = $name;
            $checksums[$name] = $expect;
            $bytes += isset($info['bytes']) ? (int) $info['bytes'] : 0;
        }
        foreach (self::payload_names() as $name) {
            if (is_file($dir . '/' . $name) && !isset($checksums[$name])) {
                return 'That zip contains a file that is not in its list.';
            }
        }
        return array(
            'files' => $files,
            'checksums' => $checksums,
            'bytes' => $bytes,
        );
    }
}
