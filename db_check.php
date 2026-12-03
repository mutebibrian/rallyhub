<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_or_local();   // cron / maintenance only
/**
 * db_check.php — quick, read-only schema diagnostic.
 *
 * Drop this in the same folder as add_event.php / add_section.php (next to
 * your config/ folder), visit it in the browser, and paste me the output.
 * It only runs SELECT/SHOW/DESCRIBE — it never modifies anything.
 *
 * DELETE THIS FILE once you're done — it reveals your table structure.
 */
require_once 'config/database.php';

header('Content-Type: text/plain');

$tablesToCheck = ['rally_events', 'rally_sections', 'devices', 'gps_data', 'section_times', 'active_section_runs', 'alerts'];

try {
    echo "=== TABLES IN DATABASE ===\n";
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $t) {
        echo "- $t\n";
    }

    foreach ($tablesToCheck as $table) {
        echo "\n=== DESCRIBE $table ===\n";
        if (!in_array($table, $tables, true)) {
            echo "  !! TABLE DOES NOT EXIST !!\n";
            continue;
        }
        $cols = $pdo->query("DESCRIBE `$table`")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            $default = $c['Default'] === null ? 'NULL' : $c['Default'];
            echo "  {$c['Field']}  type={$c['Type']}  null={$c['Null']}  default=$default  key={$c['Key']}\n";
        }
    }

    echo "\n=== ROW COUNTS ===\n";
    foreach ($tablesToCheck as $table) {
        if (!in_array($table, $tables, true)) continue;
        $count = $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        echo "  $table: $count rows\n";
    }

    echo "\n=== PHP / MySQL info ===\n";
    echo "  PHP version: " . phpversion() . "\n";
    echo "  display_errors: " . ini_get('display_errors') . "\n";
    $dbNow = $pdo->query("SELECT VERSION() AS v, NOW() AS now_ts")->fetch(PDO::FETCH_ASSOC);
    echo "  MySQL version: " . $dbNow['v'] . "\n";
    echo "  MySQL server NOW(): " . $dbNow['now_ts'] . "  <-- compare this to your own clock\n";

    // This is the section that actually answers "why is it 0 online":
    // does a device row exist / get updated at all, and has any GPS fix
    // ever landed, and how stale is the newest one.
    if (in_array('devices', $tables, true)) {
        echo "\n=== MOST RECENT DEVICES (up to 5) ===\n";
        $rows = $pdo->query("
            SELECT id, imei, vehicle_name, status, last_connection,
                   TIMESTAMPDIFF(MINUTE, last_connection, NOW()) AS mins_since_contact
            FROM devices ORDER BY last_connection DESC LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            echo "  (no rows at all — the TCP server has NEVER completed an IMEI handshake " .
                 "for any device. Either it isn't running, isn't reachable on port 5000, " .
                 "or the IMEI it received didn't pass validation.)\n";
        }
        foreach ($rows as $r) {
            echo "  id={$r['id']} imei={$r['imei']} name={$r['vehicle_name']} status={$r['status']} " .
                 "last_connection={$r['last_connection']} ({$r['mins_since_contact']} min ago)\n";
        }
    }

    if (in_array('gps_data', $tables, true)) {
        echo "\n=== MOST RECENT GPS_DATA (up to 5) ===\n";
        $rows = $pdo->query("
            SELECT device_id, latitude, longitude, speed, created_at,
                   TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS mins_old
            FROM gps_data ORDER BY created_at DESC LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            echo "  (no rows at all — not a single GPS fix has ever been saved. The connection " .
                 "either never gets past the handshake, or every packet is failing to parse " .
                 "or being skipped as zero coordinates.)\n";
        }
        foreach ($rows as $r) {
            echo "  device_id={$r['device_id']} lat={$r['latitude']} lng={$r['longitude']} " .
                 "speed={$r['speed']} created_at={$r['created_at']} ({$r['mins_old']} min old) " .
                 ($r['mins_old'] > 5 ? " <-- STALE: older than the 5-min online window\n" : " <-- fresh\n");
        }
    }

    if (in_array('active_section_runs', $tables, true)) {
        echo "\n=== SAMPLE active_section_runs ROWS (up to 5) ===\n";
        $rows = $pdo->query("SELECT * FROM active_section_runs ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            echo "  (empty — table exists but nothing has used it yet)\n";
        }
        foreach ($rows as $r) {
            echo "  " . json_encode($r) . "\n";
        }
    }

    if (in_array('alerts', $tables, true)) {
        echo "\n=== SAMPLE alerts ROWS (up to 5) ===\n";
        $rows = $pdo->query("SELECT * FROM alerts ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            echo "  (empty — table exists but nothing has used it yet)\n";
        }
        foreach ($rows as $r) {
            echo "  " . json_encode($r) . "\n";
        }
    }

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}