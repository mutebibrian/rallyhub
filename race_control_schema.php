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
