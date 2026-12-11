<?php
/**
 * Purpose: Accept plugin update reports and render the public count page.
 * Author: Doug Hesseltine
 * Created: 2026-12-10
 * Modified: 2026-12-10
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Plugin_Tally {

    const TOKEN = 'plugintally1';

    /**
     * Plugins shown even before the first report. Slug, then the name on the page.
     *
     * @return array<string, string>
     */
    public static function catalog() {
        return array(
            'vault-warp' => 'Vault Warp Backup',
        );
    }

    /**
     * The count page and the report address stay public. The rest of the site still asks for a login.
     *
     * @param bool $bypass
     * @param string $url
     * @return bool
     */
    public static function public_page($bypass, $url) {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if (strpos($path, '/plugin-counts') !== false) {
            return true;
        }
        if (strpos($path, '/wp-json/plugin-tally/v1/count') !== false) {
            return true;
        }
        if (strpos($query, 'rest_route=/plugin-tally/v1/count') !== false) {
            return true;
        }
        return $bypass;
    }

    /**
     * Let an update report through. Every other REST route still requires a login.
     *
     * @param mixed $result
     * @return mixed
     */
    public static function rest_public($result) {
        $route = isset($_GET['rest_route']) ? (string) wp_unslash($_GET['rest_route']) : '';
        if ($route === '' && isset($_SERVER['REQUEST_URI'])) {
            $route = (string) wp_unslash($_SERVER['REQUEST_URI']);
        }
        if (strpos($route, '/plugin-tally/v1/count') !== false) {
            return true;
        }
        return $result;
    }

    public static function register() {
        register_rest_route('plugin-tally/v1', '/count', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'receive'),
            'permission_callback' => '__return_true',
        ));
    }

    public static function register_shortcode() {
        add_shortcode('plugin_tally', array(__CLASS__, 'shortcode'));
    }

    public static function assets() {
        if (!is_page('plugin-counts')) {
            return;
        }
        wp_enqueue_style('plugin-tally', plugins_url('assets/tally.css', PLUGIN_TALLY_FILE), array(), PLUGIN_TALLY_VERSION);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function receive($request) {
        $quiet = new WP_REST_Response(null, 204);
        $raw = isset($GLOBALS['plugin_tally_raw']) && is_string($GLOBALS['plugin_tally_raw']) ? $GLOBALS['plugin_tally_raw'] : '';
        if ($raw === '') {
            $raw = $request->get_body();
        }
        if (!is_string($raw) || $raw === '' || strlen($raw) > 300) {
            return $quiet;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $quiet;
        }
        $keys = array_keys($data);
        sort($keys);
        if ($keys !== array('at', 'from', 'plugin', 'to')) {
            return $quiet;
        }
        $at = is_string($data['at']) ? $data['at'] : '';
        $when = strtotime($at);
        if ($when === false || abs(time() - $when) > 2 * DAY_IN_SECONDS) {
            $at = gmdate('c');
        }
        $row = self::row(isset($data['plugin']) ? $data['plugin'] : '', isset($data['from']) ? $data['from'] : '', isset($data['to']) ? $data['to'] : '', $at);
        if ($row === null) {
            return $quiet;
        }
        self::append($row);
        return $quiet;
    }

    /**
     * @param mixed $plugin
     * @param mixed $from
     * @param mixed $to
     * @param mixed $at
     * @return array{plugin:string,from:string,to:string,at:string}|null
     */
    public static function row($plugin, $from, $to, $at) {
        $plugin = is_string($plugin) ? $plugin : '';
        $from = is_string($from) ? $from : '';
        $to = is_string($to) ? $to : '';
        $at = is_string($at) ? $at : '';
        if (!preg_match('/^[a-z0-9-]{1,40}$/', $plugin)) {
            return null;
        }
        if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/', $from) || !preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/', $to) || $from === $to) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $at)) {
            return null;
        }
        return array(
            'plugin' => $plugin,
            'from' => $from,
            'to' => $to,
            'at' => $at,
        );
    }

    /**
     * @return string
     */
    public static function file() {
        $dir = dirname(ABSPATH) . '/plugin-tally-data';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (is_dir($dir) && is_writable($dir)) {
            return $dir . '/counts.jsonl';
        }
        $fallback = WP_CONTENT_DIR . '/plugin-tally-private';
        wp_mkdir_p($fallback);
        return $fallback . '/counts.jsonl';
    }

    /**
     * @param array{plugin:string,from:string,to:string,at:string} $row
     */
    private static function append($row) {
        $path = self::file();
        if (is_file($path) && filesize($path) > 1048576) {
            return;
        }
        $handle = fopen($path, 'ab');
        if ($handle === false) {
            return;
        }
        if (flock($handle, LOCK_EX)) {
            fwrite($handle, wp_json_encode($row) . "\n");
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        chmod($path, 0600);
    }

    /**
     * @return array<string, array{total:int,pairs:array<string,int>}>
     */
    public static function totals() {
        $out = array();
        foreach (self::catalog() as $slug => $label) {
            $out[$slug] = array('total' => 0, 'pairs' => array());
        }
        $path = self::file();
        if (!is_file($path)) {
            return $out;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return $out;
        }
        while (($line = fgets($handle)) !== false) {
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                continue;
            }
            $row = self::row(
                isset($decoded['plugin']) ? $decoded['plugin'] : '',
                isset($decoded['from']) ? $decoded['from'] : '',
                isset($decoded['to']) ? $decoded['to'] : '',
                isset($decoded['at']) ? $decoded['at'] : ''
            );
            if ($row === null) {
                continue;
            }
            $slug = $row['plugin'];
            if (!isset($out[$slug])) {
                $out[$slug] = array('total' => 0, 'pairs' => array());
            }
            $pair = $row['from'] . ' to ' . $row['to'];
            if (!isset($out[$slug]['pairs'][$pair])) {
                $out[$slug]['pairs'][$pair] = 0;
            }
            $out[$slug]['pairs'][$pair]++;
            $out[$slug]['total']++;
        }
        fclose($handle);
        return $out;
    }

    /**
     * @return string
     */
    public static function shortcode() {
        $totals = self::totals();
        $catalog = self::catalog();
        $html = '<div class="plugin-tally">';
        $html .= '<p>Doug’s WordPress plugins send an update report here after you allow it on that site. You turn counting on in the plugin. The report stores the plugin name, the version that was running, the version that was installed, and the time.</p>';
        $html .= '<p>Each row counts those reports. One report is one install that moved from one version to the next.</p>';
        $html .= '<table><thead><tr><th>Plugin</th><th>Reports</th><th>Versions</th></tr></thead><tbody>';
        foreach ($totals as $slug => $row) {
            $name = isset($catalog[$slug]) ? $catalog[$slug] : $slug;
            $versions = 'None yet';
            if ($row['pairs']) {
                $bits = array();
                foreach ($row['pairs'] as $pair => $count) {
                    $bits[] = $pair . ' (' . (int) $count . ')';
                }
                $versions = implode(', ', $bits);
            }
            $html .= '<tr><td>' . esc_html($name) . '</td><td>' . (int) $row['total'] . '</td><td>' . esc_html($versions) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
        return $html;
    }
}
