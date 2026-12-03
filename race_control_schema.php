<?php
/**
 * Shared red_flags table used by BOTH the FIA Race Control panel (fia_ajax.php)
 * and the Red Flags incident page (red_flag.php).
 *
 * Before this, each page assumed a different table layout, so whichever page
 * created the table first worked and the other one failed with SQL errors.
 * The table now holds the columns both need; `status` ('active'/'cleared')
 * is the single source of truth for whether a flag is live.
 */
function rc_ensure_red_flags(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $pdo->exec("CREATE TABLE IF NOT EXISTS red_flags (
        id INT AUTO_INCREMENT PRIMARY KEY,
        car_number VARCHAR(10) NOT NULL DEFAULT '',
        stage_name VARCHAR(100) NOT NULL DEFAULT '',
        incident_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        location VARCHAR(200),
        description TEXT,
        severity ENUM('red','yellow','safety_car') NOT NULL DEFAULT 'red',
        status ENUM('active','cleared') NOT NULL DEFAULT 'active',
        reported_by VARCHAR(100),
        cleared_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    // Columns used by the FIA Race Control panel (stage-wide red flags).
    $extra = [
        'event_id'       => 'INT NULL',
        'section_id'     => 'INT NULL',
        'distance_km'    => 'DECIMAL(7,2) NULL',
        'issued_by'      => 'INT NULL',
        'issued_at'      => 'DATETIME NULL',
        'deactivated_by' => 'INT NULL',
        'deactivated_at' => 'DATETIME NULL',
    ];
    $have = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'red_flags'")
                ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($extra as $col => $def) {
        if (!in_array($col, $have, true)) {
            $pdo->exec("ALTER TABLE red_flags ADD COLUMN `$col` $def");
        }
    }

    // Columns the tracker SOS/OK endpoint writes on devices.
    $dev = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devices'")
               ->fetchAll(PDO::FETCH_COLUMN);
    if ($dev) {
        foreach (['safety_status' => 'VARCHAR(30) NULL', 'safety_updated_at' => 'DATETIME NULL'] as $col => $def) {
            if (!in_array($col, $dev, true)) {
                $pdo->exec("ALTER TABLE devices ADD COLUMN `$col` $def");
            }
        }
    }
}

/**
 * Close stage runs left "in_progress" for longer than any stage takes (a car that
 * never reached the finish zone, a test run, a retired car). Without this the car
 * counts as "on stage" for ever: stopped-on-stage alerts every few minutes, a
 * yellow map icon, and red flags for a stage it is no longer on.
 * Marks them 'abandoned' (added to the status ENUM if the column is an ENUM).
 * Returns the number of runs closed.
 */
function rc_close_stale_runs(PDO $pdo, int $hours = 3): int {
    try {
        $col = $pdo->query("SHOW COLUMNS FROM active_section_runs LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) return 0;
        if (stripos($col['Type'], 'enum(') === 0 && stripos($col['Type'], "'abandoned'") === false) {
            $type = substr($col['Type'], 0, -1) . ",'abandoned')";
            $null = $col['Null'] === 'YES' ? 'NULL' : 'NOT NULL';
            $def  = $col['Default'] !== null ? ' DEFAULT ' . $pdo->quote($col['Default']) : '';
            $pdo->exec("ALTER TABLE active_section_runs MODIFY status $type $null$def");
        }
        $st = $pdo->prepare("UPDATE active_section_runs SET status = 'abandoned'
                             WHERE status IN ('in_progress', 'pending_launch')
                               AND COALESCE(start_time, created_at) < NOW() - INTERVAL ? HOUR");
        $st->execute([$hours]);
        return $st->rowCount();
    } catch (Throwable $e) {
        // Older table without created_at: fall back to start_time only
        try {
            $st = $pdo->prepare("UPDATE active_section_runs SET status = 'abandoned'
                                 WHERE status IN ('in_progress', 'pending_launch')
                                   AND start_time < NOW() - INTERVAL ? HOUR");
            $st->execute([$hours]);
            return $st->rowCount();
        } catch (Throwable $e2) {
            error_log('[rc_close_stale_runs] ' . $e2->getMessage());
            return 0;
        }
    }
}
