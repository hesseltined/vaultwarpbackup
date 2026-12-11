<?php
/**
 * Purpose: Keep the plugin-count request body before another plugin reads it.
 * Author: Doug Hesseltine
 * Created: 2026-12-10
 * Modified: 2026-12-10
 * Version: 1.0.0
 */

if (isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], 'plugin-tally/v1/count') !== false) {
    $GLOBALS['plugin_tally_raw'] = file_get_contents('php://input');
}
