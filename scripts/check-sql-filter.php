<?php
/**
 * Purpose: Confirm every live table's CREATE and one INSERT still pass the restore filter. Prints no row data.
 * Author: Doug Hesseltine
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Version: 1.0.0
 *
 * Run: wp --path=<wp> eval-file wp-content/plugins/vault-warp/scripts/check-sql-filter.php
 */

if (!defined('ABSPATH')) {
    exit;
}

global $wpdb;
$bad = 0;
$n = 0;
foreach ($wpdb->get_col('SHOW TABLES') as $table) {
    if (strpos($table, $wpdb->prefix) !== 0) {
        continue;
    }
    $n++;
    $created = $wpdb->get_row("SHOW CREATE TABLE `$table`", ARRAY_N);
    $row = $wpdb->get_row("SELECT * FROM `$table` LIMIT 1", ARRAY_A);
    $cols = $row ? array_keys($row) : array('a');
    $vals = array();
    if ($row) {
        foreach ($row as $value) {
            $vals[] = $value === null ? 'NULL' : "'" . esc_sql((string) $value) . "'";
        }
    } else {
        $vals[] = "'x'";
    }
    $insert = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ')';
    foreach (array('DROP TABLE IF EXISTS `' . $table . '`', $created[1], $insert) as $statement) {
        if (!vault_warp_sql_allowed($statement, $wpdb->prefix)) {
            $bad++;
            echo 'REFUSED ' . $table . ': ' . substr(preg_replace('/\s+/', ' ', $statement), 0, 160) . "\n";
        }
    }
}
echo $n . ' tables checked, ' . $bad . " refused\n";
echo 'version ' . VAULT_WARP_VERSION . "\n";
