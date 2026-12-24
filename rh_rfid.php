<?php
/**
 * RFID car identification at the flying finish (UHF RFID windscreen stickers + a reader at the line).
 *
 * The reader box (tools/rfid_bridge.py on a Raspberry Pi next to the reader) sends every tag it sees to
 * api/rfid_read.php. Each read is matched to a car (rhl_rfid_tags) and to the stage whose finish the
 * reader is at (rhl_rfid_readers). Several reads of one car in a few seconds are one pass; its time is
 * the read with the strongest signal (the car nearest the antenna, i.e. at the line).
 * The finish marshal's app shows each pass ("Car #12 passed") and the marshal confirms it with one tap;
 * the finish is then recorded with the reader's time. Set up tags and readers on rfid_setup.php.
 */

date_default_timezone_set('Africa/Kampala');   // read times are stored in EAT, like start and finish times

const RFID_PASS_WINDOW = 8;   // seconds: reads of the same tag at the same reader within this are one pass

function rfid_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS rhl_rfid_tags (
        epc VARCHAR(64) PRIMARY KEY,
        car_number VARCHAR(10) NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY k_car (car_number)
    ) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rhl_rfid_readers (
        reader_id VARCHAR(40) PRIMARY KEY,
        label VARCHAR(80) NULL,
        section_id INT NULL,
        last_seen DATETIME NULL,
        last_ip VARCHAR(45) NULL
    ) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rhl_rfid_reads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        reader_id VARCHAR(40) NOT NULL,
        section_id INT NULL,
        epc VARCHAR(64) NOT NULL,
        car_number VARCHAR(10) NULL,
        read_at DATETIME(3) NOT NULL,
        last_read_at DATETIME(3) NOT NULL,
        rssi DECIMAL(6,1) NULL,
        antenna TINYINT NULL,
        hits INT NOT NULL DEFAULT 1,
        status VARCHAR(10) NOT NULL DEFAULT 'new',
        ff_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY k_sec (section_id, read_at), KEY k_epc (epc, reader_id, last_read_at)
    ) DEFAULT CHARSET=utf8mb4");
}

function rfid_epc(string $s): string { return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $s)); }

/** 'Y-m-d H:i:s.mmm' (server time zone) from a Unix time in seconds (with fraction). */
function rfid_dt(float $t): string { return date('Y-m-d H:i:s.', (int)floor($t)) . sprintf('%03d', (int)round(($t - floor($t)) * 1000) % 1000); }

/**
 * Stores reads from one reader. $reads: [['epc'=>…, 'ts'=>unix seconds (float, the reader's clock), 'rssi'=>-55, 'antenna'=>1], …]
 * Returns the number of new passes.
 */
function rfid_ingest(PDO $pdo, string $readerId, array $reads, string $ip = ''): int {
    $pdo->prepare("INSERT INTO rhl_rfid_readers (reader_id, last_seen, last_ip) VALUES (?, NOW(), ?)
                   ON DUPLICATE KEY UPDATE last_seen = NOW(), last_ip = VALUES(last_ip)")->execute([$readerId, $ip]);
    $r = $pdo->prepare("SELECT section_id FROM rhl_rfid_readers WHERE reader_id = ?"); $r->execute([$readerId]);
    $sid = $r->fetchColumn(); $sid = $sid ? (int)$sid : null;
    $tag = $pdo->prepare("SELECT car_number FROM rhl_rfid_tags WHERE epc = ?");
    $last = $pdo->prepare("SELECT id, rssi FROM rhl_rfid_reads WHERE epc = ? AND reader_id = ? AND last_read_at >= ? - INTERVAL " . RFID_PASS_WINDOW . " SECOND ORDER BY id DESC LIMIT 1");
    $ins = $pdo->prepare("INSERT INTO rhl_rfid_reads (reader_id, section_id, epc, car_number, read_at, last_read_at, rssi, antenna, status) VALUES (?,?,?,?,?,?,?,?,?)");
    $hit = $pdo->prepare("UPDATE rhl_rfid_reads SET last_read_at = GREATEST(last_read_at, ?), hits = hits + 1 WHERE id = ?");
    $peak = $pdo->prepare("UPDATE rhl_rfid_reads SET read_at = ?, rssi = ?, antenna = ? WHERE id = ? AND status IN ('new','unknown')");
    usort($reads, fn($a, $b) => ($a['ts'] ?? 0) <=> ($b['ts'] ?? 0));
    $new = 0;
    foreach ($reads as $x) {
        $epc = rfid_epc((string)($x['epc'] ?? ''));
        if (strlen($epc) < 8 || strlen($epc) > 64) continue;
        $ts = (float)($x['ts'] ?? 0);
        if ($ts < 1e9 || abs($ts - microtime(true)) > 86400) $ts = microtime(true);   // missing or broken clock: time received
        $at = rfid_dt($ts);
        $rssi = isset($x['rssi']) && is_numeric($x['rssi']) ? (float)$x['rssi'] : null;
        $ant = isset($x['antenna']) && is_numeric($x['antenna']) ? (int)$x['antenna'] : null;
        $last->execute([$epc, $readerId, $at]);
        if ($p = $last->fetch(PDO::FETCH_ASSOC)) {            // same pass: count it; keep the strongest read as the passing time
            $hit->execute([$at, $p['id']]);
            if ($rssi !== null && ($p['rssi'] === null || $rssi > (float)$p['rssi'])) $peak->execute([$at, $rssi, $ant, $p['id']]);
            continue;
        }
        $tag->execute([$epc]); $car = $tag->fetchColumn() ?: null;
        $ins->execute([$readerId, $sid, $epc, $car, $at, $at, $rssi, $ant, $car ? 'new' : 'unknown']);
        $new++;
    }
    return $new;
}
