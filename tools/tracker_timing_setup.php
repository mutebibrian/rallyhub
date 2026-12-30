<?php
/**
 * tracker_timing_setup.php: adds the database columns for GPS line-crossing stage timing.
 *
 *   php tools/tracker_timing_setup.php            preview: lists what would be added
 *   php tools/tracker_timing_setup.php --apply    adds them
 *
 * Only ADDS columns (and widens section_times.total_seconds to thousandths of a second).
 * Nothing is deleted and no existing time changes. Safe to run again: it skips what exists.
 * Until it has been run, the tracker server keeps timing stages the old way.
 */
require_once __DIR__ . '/../rh_guard.php'; rh_cli_only();
require_once __DIR__ . '/../config/database.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$apply = in_array('--apply', $argv, true);

$want = [
    'rally_sections' => [
        'ff_lat1'       => 'DOUBLE NULL COMMENT "flying-finish line, road edge 1"',
        'ff_lng1'       => 'DOUBLE NULL',
        'ff_lat2'       => 'DOUBLE NULL COMMENT "flying-finish line, road edge 2"',
        'ff_lng2'       => 'DOUBLE NULL',
        'sl_lat1'       => 'DOUBLE NULL COMMENT "start line, road edge 1"',
        'sl_lng1'       => 'DOUBLE NULL',
        'sl_lat2'       => 'DOUBLE NULL COMMENT "start line, road edge 2"',
        'sl_lng2'       => 'DOUBLE NULL',
        'line_margin_m' => 'INT NULL DEFAULT 10 COMMENT "metres the lines are lengthened at each end for GPS error"',
        'window_start'  => 'DATETIME NULL COMMENT "optional: GPS times only between these"',
        'window_end'    => 'DATETIME NULL',
    ],
    'section_times' => [
        'timing_method' => 'VARCHAR(20) NULL COMMENT "gps_line, gps_zone; empty = old tracker timing"',
        'start_source'  => 'VARCHAR(20) NULL COMMENT "marshal = official start from the marshal app, gps = start-line crossing"',
        'start_exact'   => 'DATETIME(3) NULL',
        'finish_exact'  => 'DATETIME(3) NULL',
        'fix_gap_s'     => 'DECIMAL(6,2) NULL COMMENT "seconds between the GPS fixes either side of the finish line"',
    ],
    'active_section_runs' => [
        'start_exact'   => 'DATETIME(3) NULL',
    ],
];

function cols(PDO $pdo, string $t): array {
    $out = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC) as $c) $out[$c['Field']] = $c['Type'];
    return $out;
}

echo $apply ? "=== APPLYING ===\n" : "=== PREVIEW: nothing is changed. Add --apply to make the changes ===\n";
$todo = [];
foreach ($want as $t => $list) {
    $have = cols($pdo, $t);
    foreach ($list as $c => $def) {
        if (isset($have[$c])) { echo "  ok    $t.$c already there\n"; continue; }
        echo "  add   $t.$c\n";
        $todo[] = "ALTER TABLE `$t` ADD COLUMN `$c` $def";
    }
}
$tc = $pdo->query("SHOW COLUMNS FROM section_times LIKE 'total_seconds'")->fetch(PDO::FETCH_ASSOC);
if ($tc && !preg_match('/decimal\(\d+,3\)/i', $tc['Type'])) {
    echo "  widen section_times.total_seconds {$tc['Type']} -> decimal(10,3) (thousandths of a second; existing times keep their value)\n";
    $def = $tc['Null'] === 'NO' ? ' NOT NULL' : ' NULL';                     // keep its NULL / default settings
    if ($tc['Default'] !== null) $def .= ' DEFAULT ' . $pdo->quote($tc['Default']);
    $todo[] = "ALTER TABLE section_times MODIFY COLUMN total_seconds DECIMAL(10,3)$def";
}
if (!$todo) { echo "\nNothing to do: GPS line timing is ready.\n"; exit(0); }
if (!$apply) { echo "\n" . count($todo) . " change(s). Run again with --apply.\n"; exit(0); }
foreach ($todo as $sql) { $pdo->exec($sql); echo "  done  $sql\n"; }
echo "\nDone. Restart the tracker server so it starts using line timing:\n  systemctl restart teltonika.service\n";
