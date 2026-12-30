<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
/**
 * Teltonika FMB920 TCP Server � Fix v4 (persistent connections + Codec8 Extended)
 *
 * WHY THE CAR NEVER SHOWED UP ON THE MAP
 * ---------------------------------------
 * The previous version (v3) did the IMEI handshake, then read and parsed
 * EXACTLY ONE AVL data packet, ACKed it, and the moment handleClient()
 * returned, the server loop called socket_close() on the connection.
 *
 * Real Teltonika devices don't reconnect for every packet. After the IMEI
 * handshake they keep the SAME TCP connection open and stream AVL data
 * packets down it for as long as the link stays up, only reconnecting if
 * the connection actually drops. By force-closing the socket after the
 * first packet, this server was hanging up on the tracker almost
 * immediately � so most of the time index.php's "online" check
 * (last GPS row newer than 5 minutes) never had fresh data to work with,
 * even though the device itself was happily powered on and trying to send.
 *
 * This version keeps the connection open in a loop and keeps reading/
 * ACKing packets until the device actually disconnects or goes quiet for
 * IDLE_TIMEOUT_SEC seconds (so a dead connection can't block the server
 * forever � important since this is still a single-threaded server that
 * can only actively service one device connection at a time).
 *
 * SECOND LIKELY CAUSE: CODEC MISMATCH
 * ------------------------------------
 * Out of the box, a lot of FMB920 units are configured (or default) to use
 * "Codec 8 Extended" (0x8E) rather than plain "Codec 8" (0x08). The old
 * parser only understood 0x08 and would log "Unsupported codec" and ACK 0
 * records for anything else. This version understands both. Check
 * teltonika_raw.log / teltonika_debug.log after deploying � if you still
 * see "Unsupported codec" for some other value, paste that line and we'll
 * add it.
 *
 * Everything else (CRC, timestamp parsing, GPS element layout) is
 * unchanged from the already-fixed v3 � that part was correct.
 */

set_time_limit(0);
error_reporting(E_ALL);
ini_set('display_errors', 1);

define('TCP_HOST', '0.0.0.0');
define('TCP_PORT', 5000);
define('LOG_FILE', '/var/www/html/teltonika_debug.log');
define('RAW_LOG_FILE', '/var/www/html/teltonika_raw.log');
// Per-field DEBUG lines and raw packet dumps fill the disk at an event (about 20
// lines per record per car). Off by default; to turn on while fault-finding:
//   touch /var/www/html/config/tracker_debug && systemctl restart teltonika.service
// and remove the file again afterwards.
define('TRACKER_DEBUG', getenv('RH_TRACKER_DEBUG') === '1' || is_file(__DIR__ . '/config/tracker_debug'));

// Max seconds to wait for the NEXT packet on an already-open connection
// before we give up and let another connection attempt through. Make sure
// this is comfortably longer than the device's configured "data sending
// period" (Teltonika Configurator -> Data Acquisition).
define('IDLE_TIMEOUT_SEC', 120);

// A new connection must send its IMEI within this many seconds (frees the
// worker quickly if something connects and says nothing, e.g. a port scan).
define('HANDSHAKE_TIMEOUT_SEC', 20);

// Most simultaneous tracker connections (one worker process each).
define('MAX_CLIENTS', 300);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/tracker_timing_lib.php';   // GPS line-crossing stage timing

// -------------------------------------------------------
// LOGGING
// -------------------------------------------------------
function logMsg($msg, $type = 'INFO') {
    if ($type === 'DEBUG' && !TRACKER_DEBUG) return;
    $line = "[" . date('Y-m-d H:i:s') . "] [$type] $msg" . PHP_EOL;
    file_put_contents(LOG_FILE, $line, FILE_APPEND | LOCK_EX);
    echo $line;
}

function logRaw($label, $bytes) {
    if (!TRACKER_DEBUG) return;
    $hex = strtoupper(bin2hex($bytes));
    $formatted = implode(' ', str_split($hex, 2));
    $line = "[" . date('H:i:s') . "] $label (" . strlen($bytes) . " bytes): $formatted" . PHP_EOL;
    file_put_contents(RAW_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

// -------------------------------------------------------
// SOCKET: Read exactly N bytes.
// With SO_RCVTIMEO set on the socket (see runServer), socket_read()
// returns false once IDLE_TIMEOUT_SEC elapses with nothing arriving, and
// returns '' when the peer cleanly closes the connection. Either case
// means "nothing more is coming right now" so we return false immediately
// instead of busy-retrying.
// -------------------------------------------------------
function readBytes($sock, $n) {
    $buf = '';
    $left = $n;
    while ($left > 0) {
        $chunk = @socket_read($sock, $left);
        if ($chunk === false || $chunk === '') {
            return false;
        }
        $buf .= $chunk;
        $left -= strlen($chunk);
    }
    return $buf;
}

// -------------------------------------------------------
// READ SIGNED 32-BIT BIG-ENDIAN from string at offset
// -------------------------------------------------------
function s32be($data, $off) {
    $u = unpack('N', substr($data, $off, 4))[1];
    return ($u >= 0x80000000) ? (int)($u - 0x100000000) : (int)$u;
}

// -------------------------------------------------------
// READ UNSIGNED 16-BIT BIG-ENDIAN
// -------------------------------------------------------
function u16be($data, $off) {
    return unpack('n', substr($data, $off, 2))[1];
}

// -------------------------------------------------------
// READ 8-BYTE TIMESTAMP � byte by byte to avoid float precision
// -------------------------------------------------------
function readTimestamp($data, $off) {
    $hi = unpack('N', substr($data, $off, 4))[1];
    $lo = unpack('N', substr($data, $off + 4, 4))[1];
    $ms = bcadd(bcmul((string)$hi, '4294967296'), (string)$lo);
    $sec = bcdiv($ms, '1000', 0);
    return (int)$sec;
}
// Same 8 bytes as epoch milliseconds (GPS line timing works in thousandths of a second)
function readTimestampMs($data, $off) {
    $hi = unpack('N', substr($data, $off, 4))[1];
    $lo = unpack('N', substr($data, $off + 4, 4))[1];
    return (int)bcadd(bcmul((string)$hi, '4294967296'), (string)$lo);
}

// -------------------------------------------------------
// CRC-16/IBM (Teltonika)
// -------------------------------------------------------
function crc16($data) {
    // CRC-16/IBM as Teltonika specifies it: reflected, polynomial 0xA001, initial value 0.
    $crc = 0;
    $n = strlen($data);
    for ($i = 0; $i < $n; $i++) {
        $crc ^= ord($data[$i]);
        for ($j = 0; $j < 8; $j++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0xA001) : ($crc >> 1);
        }
    }
    return $crc & 0xFFFF;
}

/** Codec 12 command packet (e.g. "setdigout 1" switches output 1 on). */
function codec12Packet(string $cmd): string {
    $body = "\x0C\x01\x05" . pack('N', strlen($cmd)) . $cmd . "\x01";
    return "\x00\x00\x00\x00" . pack('N', strlen($body)) . $body . pack('N', crc16($body));
}

// -------------------------------------------------------
// DEVICE MANAGEMENT
// -------------------------------------------------------
function getOrCreateDevice($imei, &$pdo) {
    // Reconnect if MySQL dropped the connection
    try { $pdo->query("SELECT 1"); } catch (PDOException $e) {
        logMsg("DB gone, reconnecting: " . $e->getMessage(), 'WARNING');
        $dsn = "mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=".DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        logMsg("DB reconnected", 'INFO');
    }
    try {
        $s = $pdo->prepare("SELECT id FROM devices WHERE imei = ?");
        $s->execute([$imei]);
        $row = $s->fetch();
        if ($row) {
            $pdo->prepare("UPDATE devices SET last_connection = NOW() WHERE id = ?")->execute([$row['id']]);
            return $row['id'];
        }
        $name = "Rally Car " . substr($imei, -4);
        $ins = $pdo->prepare("INSERT INTO devices (imei, vehicle_name, status, last_connection) VALUES (?,?,'active',NOW())");
        $ins->execute([$imei, $name]);
        $id = $pdo->lastInsertId();
        logMsg("New device: IMEI=$imei ID=$id", 'INFO');
        return $id;
    } catch (PDOException $e) {
        logMsg("DB error in getOrCreateDevice: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

// -------------------------------------------------------
// SAVE GPS RECORD
// -------------------------------------------------------
function saveGPSData($deviceId, $record, &$pdo) {
    $params = [];
    // Auto-reconnect if MySQL dropped the long-running connection
    try { $pdo->query("SELECT 1"); } catch (PDOException $e) {
        logMsg("DB gone in saveGPSData, reconnecting: " . $e->getMessage(), 'WARNING');
        $dsn = "mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=".DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        logMsg("DB reconnected in saveGPSData", 'INFO');
    }
    try {
        $rawLat     = isset($record['latitude']) ? $record['latitude'] : 0;
        $rawLng     = isset($record['longitude']) ? $record['longitude'] : 0;
        $speed      = isset($record['speed']) ? $record['speed'] : 0;
        $angle      = isset($record['angle']) ? $record['angle'] : 0;
        $satellites = isset($record['satellites']) ? $record['satellites'] : 0;

        if ($rawLat == 0 && $rawLng == 0) {
            logMsg("Skipping zero coordinates for device $deviceId", 'DEBUG');
            return false;
        }

        $lat = $rawLat / 10000000;
        $lng = $rawLng / 10000000;

        logMsg("Attempting to save - Device: $deviceId, Lat: $lat, Lng: $lng", 'DEBUG');

        // NOTE: angle/satellites are included because index.php's dashboard
        // query already selects g.angle and g.satellites � if those columns
        // didn't exist on your gps_data table, that query would already be
        // failing today. If this INSERT errors below, it'll be logged and
        // simply skipped (server keeps running) rather than crashing.
        // FIX: store the device's own fix time (the timestamp actually encoded
        // in the AVL record) in addition to created_at (server receipt time).
        // created_at correctly drives the "is this device online right now"
        // check (it's always "now" the instant a packet arrives), but during
        // backlog catch-up the device sends weeks of old positions back to
        // back, each inserted with created_at = NOW(). Without this column,
        // the dashboard had no way to tell "the newest row we just inserted"
        // apart from "the newest position the device has actually been to" �
        // those are very different things while a backlog is draining.
        $gpsTimestamp = isset($record['timestamp']) ? (int)$record['timestamp'] : null;

        $axisX   = $record['axis_x']           ?? null;
        $axisY   = $record['axis_y']           ?? null;
        $axisZ   = $record['axis_z']           ?? null;
        $extVolt = $record['external_voltage'] ?? null;
        $batVolt = $record['battery_voltage']  ?? null;
        $hdop    = $record['gnss_hdop']        ?? null;
        $pdop    = $record['gnss_pdop']        ?? null;
        $ign     = $record['ignition']         ?? null;
        $mov     = $record['movement']         ?? null;
        $altVal  = isset($record['altitude'])  ? intval($record['altitude']) : null;

        // FIA crash detection: any axis > 15g (15000 mG)
        $impactDetected = 0;
        $impactGforce   = 0.0;
        if ($axisX !== null || $axisY !== null || $axisZ !== null) {
            $gX = abs(intval($axisX)) / 1000.0;
            $gY = abs(intval($axisY)) / 1000.0;
            $gZ = abs(intval($axisZ)) / 1000.0;
            $maxG = max($gX, $gY, $gZ);
            if ($maxG >= 15.0) {
                $impactDetected = 1;
                $impactGforce   = round($maxG, 2);
                logMsg("FIA CRASH: {$maxG}g device=$deviceId lat=$lat lng=$lng speed=$speed", 'ERROR');
            }
        }

        $sql = "INSERT INTO gps_data (
            device_id, latitude, longitude, speed, angle, satellites, altitude, `timestamp`,
            axis_x, axis_y, axis_z, external_voltage, battery_voltage,
            gnss_hdop, gnss_pdop, ignition, movement,
            impact_detected, impact_g_force, created_at
        ) VALUES (
            :did, :lat, :lng, :spd, :ang, :sat, :alt, :gts,
            :ax, :ay, :az, :extv, :batv,
            :hdop, :pdop, :ign, :mov,
            :imp, :impg, NOW()
        )";
        $stmt = $pdo->prepare($sql);
        $params = [
            'did'  => $deviceId, 'lat' => $lat,    'lng' => $lng,
            'spd'  => $speed,    'ang' => $angle,   'sat' => $satellites,
            'alt'  => $altVal,   'gts' => $gpsTimestamp,
            'ax'   => $axisX,    'ay'  => $axisY,   'az'  => $axisZ,
            'extv' => $extVolt,  'batv'=> $batVolt,
            'hdop' => $hdop,     'pdop'=> $pdop,
            'ign'  => $ign,      'mov' => $mov,
            'imp'  => $impactDetected, 'impg' => $impactGforce,
        ];
        $stmt->execute($params);

        if ($impactDetected) {
            // Reported as 'impact' (separate from crew SOS) - FIA 2.4.2.
            insertAlert($pdo, $deviceId, 'impact',
                "IMPACT DETECTED {$impactGforce}g - Speed: {$speed}km/h", $lat, $lng, $speed);
        }
        // latest_gps feeds the live maps (gps_live.php). Each placeholder is used once:
        // the tracker connection uses native prepares, which reject a repeated name.
        try {
            $pdo->prepare("INSERT INTO latest_gps (device_id,latitude,longitude,speed,angle,satellites,updated_at)
                           VALUES (:d,:la,:lo,:s,:a,:sat,NOW())
                           ON DUPLICATE KEY UPDATE latitude=:la2,longitude=:lo2,speed=:s2,angle=:a2,satellites=:sat2,updated_at=NOW()")
                ->execute(['d'=>$deviceId,'la'=>$lat,'lo'=>$lng,'s'=>$speed,'a'=>$angle,'sat'=>$satellites,
                           'la2'=>$lat,'lo2'=>$lng,'s2'=>$speed,'a2'=>$angle,'sat2'=>$satellites]);
        } catch (Exception $e) {
            logMsg("latest_gps update failed for device $deviceId: " . $e->getMessage(), 'ERROR');
        }
logMsg("GPS SAVED Device:$deviceId Lat:$lat Lng:$lng Speed:$speed", 'INFO');
        return true;

    } catch (PDOException $e) {
        logMsg("DB ERROR: " . $e->getMessage(), 'ERROR');
        logMsg("Error code: " . $e->getCode(), 'ERROR');
        logMsg("Failed params: " . json_encode($params), 'ERROR');
        return false;
    }
}

// -------------------------------------------------------
// SECTION GEOFENCING � start/finish detection + mid-section stop alerts
// -------------------------------------------------------

// Great-circle distance between two lat/lng points, in meters.
function haversineMeters($lat1, $lng1, $lat2, $lng2) {
    $earthRadius = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function insertAlert($pdo, $deviceId, $type, $value, $lat, $lng, $speed) {
    // Alerts used to be switched off here entirely ("NOTIFICATIONS DISABLED"),
    // which also silenced SOS and impact alerts. Safety alerts must always reach
    // Race Control (FIA 2.4.2); only the informational geofence messages stay off.
    if (!in_array($type, ['sos', 'impact', 'section_stopped', 'overtake', 'jump_start'], true)) return;
    try {
        $stmt = $pdo->prepare("
            INSERT INTO alerts (device_id, alert_type, alert_value, latitude, longitude, speed, is_acknowledged, created_at)
            VALUES (:device_id, :alert_type, :alert_value, :lat, :lng, :speed, 0, NOW())
        ");
        $stmt->execute([
            'device_id'  => $deviceId,
            'alert_type' => $type,
            'alert_value'=> $value,
            'lat'        => $lat,
            'lng'        => $lng,
            'speed'      => $speed
        ]);
        logMsg("ALERT [$type] device=$deviceId: $value", 'INFO');
    } catch (Throwable $e) {
        logMsg("Could not insert alert: " . $e->getMessage(), 'ERROR');
    }
}

// Your alerts.alert_type enum didn't originally include a value for "car
// stopped mid-stage" � this adds one the first time the server starts, the
// same self-healing pattern already used elsewhere (description, route_waypoints).
function ensureAlertTypeEnum($pdo) {
    try {
        foreach (['section_stopped', 'impact', 'jump_start'] as $want) {
            $col = $pdo->query("SHOW COLUMNS FROM alerts LIKE 'alert_type'")->fetch(PDO::FETCH_ASSOC);
            if ($col && stripos($col['Type'], "'$want'") === false && preg_match('/^enum\((.*)\)$/i', $col['Type'], $m)) {
                $pdo->exec("ALTER TABLE alerts MODIFY COLUMN alert_type ENUM({$m[1]},'$want') NOT NULL");
                logMsg("Extended alerts.alert_type enum with '$want'", 'INFO');
            }
        }
    } catch (Throwable $e) {
        logMsg("Could not extend alert_type enum: " . $e->getMessage(), 'ERROR');
    }
}

// Tracks, per device+section, the GPS-time a vehicle first dropped below the
// "stopped" speed threshold. In-memory only (resets if the server restarts),
// which is fine � it's just a debounce for live detection, not data we need
// to keep. Run state itself (active_section_runs) IS persisted to the DB.
function checkSectionGeofencing($deviceId, $record, &$pdo) {
    static $stoppedSince = [];
    // GPS line timing (tracker_timing_lib.php) once tools/tracker_timing_setup.php --apply has added its columns
    if (rtl_schema_ready($pdo)) { checkSectionLineTiming($deviceId, $record, $pdo); return; }

    $rawLat = isset($record['latitude']) ? $record['latitude'] : 0;
    $rawLng = isset($record['longitude']) ? $record['longitude'] : 0;
    if ($rawLat == 0 && $rawLng == 0) return;

    $lat = $rawLat / 10000000;
    $lng = $rawLng / 10000000;
    $speed = isset($record['speed']) ? (float)$record['speed'] : 0;
    $gpsTime = isset($record['timestamp']) ? (int)$record['timestamp'] : time();

    try {
        $sections = $pdo->query("
            SELECT id, section_name, event_id, start_lat, start_lng, start_radius,
                   end_lat, end_lng, end_radius
            FROM rally_sections
            WHERE status = 'active'
              AND start_lat IS NOT NULL AND start_lng IS NOT NULL
              AND end_lat IS NOT NULL AND end_lng IS NOT NULL
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        logMsg("Geofence check skipped, could not load sections: " . $e->getMessage(), 'ERROR');
        return;
    }

    foreach ($sections as $section) {
        $sectionId = (int)$section['id'];
        $inStartZone = haversineMeters($lat, $lng, $section['start_lat'], $section['start_lng']) <= (int)$section['start_radius'];
        $inFinishZone = haversineMeters($lat, $lng, $section['end_lat'], $section['end_lng']) <= (int)$section['end_radius'];

        $runStmt = $pdo->prepare("
            SELECT id, start_time FROM active_section_runs
            WHERE device_id = :device_id AND section_id = :section_id AND status = 'in_progress'
            ORDER BY id DESC LIMIT 1
        ");
        $runStmt->execute(['device_id' => $deviceId, 'section_id' => $sectionId]);
        $activeRun = $runStmt->fetch(PDO::FETCH_ASSOC);
        $key = "{$deviceId}_{$sectionId}";

        if (!$activeRun && $inStartZone) {
            // 1) Car entered the START zone -> begin timing this stage.
            $pdo->prepare("
                INSERT INTO active_section_runs (device_id, section_id, start_time, start_lat, start_lng, status)
                VALUES (:device_id, :section_id, NOW(), :lat, :lng, 'in_progress')
            ")->execute(['device_id' => $deviceId, 'section_id' => $sectionId, 'lat' => $lat, 'lng' => $lng]);

            insertAlert($pdo, $deviceId, 'geofence', "Stage started: {$section['section_name']}", $lat, $lng, $speed);
            unset($stoppedSince[$key]);

        } elseif ($activeRun && $inFinishZone) {
            // 2) Car reached the FINISH zone -> close out the run and record the time.
            $startTime = strtotime($activeRun['start_time']);
            $elapsedSeconds = max(0, time() - $startTime);

            $pdo->prepare("UPDATE active_section_runs SET status = 'completed' WHERE id = :id")
                ->execute(['id' => $activeRun['id']]);

            $pdo->prepare("
                INSERT INTO section_times (device_id, section_id, event_id, start_time, end_time, total_seconds, status)
                VALUES (:device_id, :section_id, :event_id, :start_time, NOW(), :total_seconds, 'completed')
            ")->execute([
                'device_id'      => $deviceId,
                'section_id'     => $sectionId,
                'event_id'       => $section['event_id'],
                'start_time'     => $activeRun['start_time'],
                'total_seconds'  => $elapsedSeconds
            ]);

            $timeStr = sprintf('%d:%02d', intdiv($elapsedSeconds, 60), $elapsedSeconds % 60);
            insertAlert($pdo, $deviceId, 'geofence', "Finished {$section['section_name']} in {$timeStr}", $lat, $lng, $speed);
            unset($stoppedSince[$key]);

        } elseif ($activeRun && !$inStartZone && !$inFinishZone) {
            // 3) Mid-stage, neither zone -> watch for the car sitting still.
            if ($speed < 3) {
                if (!isset($stoppedSince[$key])) {
                    $stoppedSince[$key] = $gpsTime;
                }
                $stoppedFor = $gpsTime - $stoppedSince[$key];
                if ($stoppedFor >= 60) {
                    // Debounce: don't re-alert if we already raised this in the last 5 minutes.
                    $recent = $pdo->prepare("
                        SELECT id FROM alerts
                        WHERE device_id = :device_id AND alert_type = 'section_stopped'
                          AND created_at >= (NOW() - INTERVAL 5 MINUTE)
                        LIMIT 1
                    ");
                    $recent->execute(['device_id' => $deviceId]);
                    if (!$recent->fetch()) {
                        insertAlert($pdo, $deviceId, 'section_stopped',
                            "Car stopped inside {$section['section_name']} � possible incident", $lat, $lng, $speed);
                    }
                }
            } else {
                unset($stoppedSince[$key]);
            }
        }
    }
}


// -------------------------------------------------------
// GPS LINE TIMING: finish = moment the car crosses the flying-finish line (worked out between
// two fixes), start = official start from the marshal app. See tracker_timing_lib.php.
// -------------------------------------------------------
function checkSectionLineTiming($deviceId, $record, &$pdo) {
    static $prev = [], $cars = [], $carsAt = [], $stoppedSince = [];

    $rawLat = $record['latitude'] ?? 0; $rawLng = $record['longitude'] ?? 0;
    if ($rawLat == 0 && $rawLng == 0) return;
    $cur = ['lat' => $rawLat / 10000000, 'lng' => $rawLng / 10000000,
            'speed' => (float)($record['speed'] ?? 0),
            'ms' => (int)($record['timestamp_ms'] ?? (($record['timestamp'] ?? time()) * 1000))];

    try {
        if (!isset($cars[$deviceId]) || time() - $carsAt[$deviceId] > 60) {
            $q = $pdo->prepare("SELECT car_number FROM devices WHERE id = ?"); $q->execute([$deviceId]);
            $cars[$deviceId] = trim((string)$q->fetchColumn()); $carsAt[$deviceId] = time();
        }
        $car = $cars[$deviceId];

        // previous fix: kept in memory; after a reconnect, the last one saved in gps_data
        if (!isset($prev[$deviceId])) {
            $q = $pdo->prepare("SELECT latitude, longitude, speed, `timestamp` FROM gps_data WHERE device_id = ? ORDER BY id DESC LIMIT 1 OFFSET 1");
            $q->execute([$deviceId]);
            if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                $prev[$deviceId] = ['lat' => (float)$r['latitude'], 'lng' => (float)$r['longitude'],
                                    'speed' => (float)$r['speed'], 'ms' => (int)$r['timestamp'] * 1000];
            }
        }
        if (isset($prev[$deviceId]) && $cur['ms'] > $prev[$deviceId]['ms']) {
            rtl_handle_move($pdo, (int)$deviceId, $car, $prev[$deviceId], $cur, [
                'alert' => function ($type, $msg, $fix) use ($pdo, $deviceId) { insertAlert($pdo, $deviceId, $type, $msg, $fix['lat'], $fix['lng'], $fix['speed']); },
                'log'   => function ($msg) { logMsg($msg, 'INFO'); },
            ]);
        }
        if (!isset($prev[$deviceId]) || $cur['ms'] > $prev[$deviceId]['ms']) $prev[$deviceId] = $cur;

        // car stopped for 60 s or more inside a stage it is running -> Race Control alert (as before)
        $runs = $pdo->prepare("SELECT r.section_id, s.section_name FROM active_section_runs r JOIN rally_sections s ON s.id = r.section_id
                                WHERE r.device_id = ? AND r.status = 'in_progress' AND s.status = 'active'");
        $runs->execute([$deviceId]);
        foreach ($runs->fetchAll(PDO::FETCH_ASSOC) as $run) {
            $key = $deviceId . '_' . $run['section_id'];
            if ($cur['speed'] >= 3) { unset($stoppedSince[$key]); continue; }
            $stoppedSince[$key] = $stoppedSince[$key] ?? intdiv($cur['ms'], 1000);
            if (intdiv($cur['ms'], 1000) - $stoppedSince[$key] < 60) continue;
            $recent = $pdo->prepare("SELECT id FROM alerts WHERE device_id = ? AND alert_type = 'section_stopped' AND created_at >= (NOW() - INTERVAL 5 MINUTE) LIMIT 1");
            $recent->execute([$deviceId]);
            if (!$recent->fetch()) insertAlert($pdo, $deviceId, 'section_stopped', "Car stopped inside {$run['section_name']} - possible incident", $cur['lat'], $cur['lng'], $cur['speed']);
        }
    } catch (Throwable $e) {
        logMsg("GPS line timing error for device $deviceId: " . $e->getMessage(), 'ERROR');
    }
}

// -------------------------------------------------------
// SOS / PANIC BUTTON DETECTION
// Fired after every successful GPS save.
//
// The FMB920 exposes two hardware signals we treat as SOS:
//   IO element ID 1   = Digital Input 1 (DIN1)
//     � wire the physical panic/SOS button here in Teltonika Configurator
//     � value becomes 1 when the button is pressed
//   IO element ID 247 = Crash Detection
//     � built-in g-force algorithm, activates on violent deceleration
//     � value becomes 1 on a crash event
//
// A 30-second cooldown per device prevents a held button or bouncing
// signal from flooding the alerts table with hundreds of identical rows.
// -------------------------------------------------------
function checkSOS($deviceId, $record, $pdo) {
    static $lastSOSTime = [];

    $din1    = intval($record['din1']     ?? 0);
    $din2    = intval($record['din2']     ?? 0);
    $crashIO = intval($record['crash_io'] ?? 0);

    if (!$din1 && !$din2 && !$crashIO) return;

    // 30-second cooldown per device AND per alert type, so a held button doesn't
    // flood the table, but an impact never suppresses the crew's SOS (or vice versa).
    $now = time();
    $due = function ($type) use (&$lastSOSTime, $deviceId, $now) {
        $k = $deviceId . ':' . $type;
        if (isset($lastSOSTime[$k]) && ($now - $lastSOSTime[$k]) < 30) return false;
        $lastSOSTime[$k] = $now;
        return true;
    };
    $din2    = $din2    && $due('overtake');
    $crashIO = $crashIO && $due('impact');
    $din1    = $din1    && $due('sos');
    if (!$din1 && !$din2 && !$crashIO) return;

    $rawLat = isset($record['latitude'])  ? $record['latitude']  : 0;
    $rawLng = isset($record['longitude']) ? $record['longitude'] : 0;
    $lat    = $rawLat / 10000000.0;
    $lng    = $rawLng / 10000000.0;
    $speed  = isset($record['speed']) ? floatval($record['speed']) : 0;

    // Look up driver name so the alert message is human-readable
    try {
        $driver = $pdo->prepare("SELECT driver_name, vehicle_name, car_number FROM devices WHERE id=?");
        $driver->execute([$deviceId]);
        $driver = $driver->fetch(PDO::FETCH_ASSOC);
        $who = $driver['driver_name'] ?: ($driver['vehicle_name'] ?: "Device $deviceId");
        $car = $driver['car_number'] ? " (Car #".$driver['car_number'].")" : '';
    } catch (Throwable $e) {
        $who = "Device $deviceId"; $car = '';
    }

    if ($din2) {
        // Overtake button pressed on hardware COM box (DIN2)
        insertAlert($pdo, $deviceId, 'overtake', "? OVERTAKE REQUEST � $who$car", $lat, $lng, $speed);
        logMsg("OVERTAKE: $who$car", 'INFO');
    }

    // FIA 2.1.1 / 2.4.2: never raise an SOS without crew input; report impacts
    // separately. Crash flag (IO 247) -> 'impact'; crew panic button (DIN1) -> 'sos'.
    if ($crashIO) {
        insertAlert($pdo, $deviceId, 'impact', "IMPACT DETECTED - $who$car - Speed at impact: {$speed}km/h", $lat, $lng, $speed);
        logMsg("IMPACT: $who$car", 'INFO');
    }
    if ($din1) {
        $msg = "SOS button pressed - $who$car - Speed: {$speed}km/h";
        insertAlert($pdo, $deviceId, 'sos', $msg, $lat, $lng, $speed);
        logMsg("SOS ALERT: $msg", 'INFO');
    }
}


function parsePacket($raw, $devId, $pdo) {
    $len = strlen($raw);
    $o   = 0;
    $saved = 0;

    logRaw("PACKET device=$devId", $raw);

    if ($len < 8) { logMsg("Packet too short: $len bytes", 'ERROR'); return 0; }
    $preamble = unpack('N', substr($raw, 0, 4))[1];
    if ($preamble !== 0) { logMsg("Bad preamble: 0x" . dechex($preamble), 'ERROR'); return 0; }
    $o = 4;

    $dataLen = unpack('N', substr($raw, $o, 4))[1];
    $o += 4;
    logMsg("Data length: $dataLen  Total packet: $len", 'DEBUG');

    if ($len < 8 + $dataLen + 4) {
        logMsg("Packet truncated: need " . (8 + $dataLen + 4) . " have $len", 'ERROR');
        return 0;
    }

    $crcData = substr($raw, 8, $dataLen);
    $rxCRC   = unpack('N', substr($raw, 8 + $dataLen, 4))[1];
    $calcCRC = crc16($crcData);
    if ($calcCRC !== $rxCRC) {
        logMsg("CRC mismatch: calc=0x" . sprintf('%04X', $calcCRC) . " rx=0x" . sprintf('%04X', $rxCRC), 'WARNING');
    } else {
        logMsg("CRC OK 0x" . sprintf('%04X', $calcCRC), 'DEBUG');
    }

    $codecId = ord($raw[$o]); $o++;
    if ($codecId !== 0x08 && $codecId !== 0x8E) {
        logMsg("Unsupported codec: 0x" . sprintf('%02X', $codecId) .
               " � only Codec8 (0x08) and Codec8 Extended (0x8E) are handled. " .
               "Check teltonika_raw.log for the actual bytes your device is sending.", 'ERROR');
        return 0;
    }
    $isExtended = ($codecId === 0x8E);

    $numRec = ord($raw[$o]); $o++;
    logMsg("Records: $numRec  Codec: 0x" . sprintf('%02X', $codecId) . ($isExtended ? ' (Extended)' : ''), 'DEBUG');

    // Minimum bytes for one record with zero IO entries in every group:
    // ts(8) + priority(1) + gps(15) = 24, plus IO header.
    // Codec8:     +1(event) +1(total) +1+1+1+1 (n1,n2,n4,n8 counts) = 30
    // Codec8 Ext: +2(event) +2(total) +2+2+2+2+2 (n1,n2,n4,n8,nx counts) = 38
    $minRecSize = $isExtended ? 38 : 30;

    $records = [];
    for ($i = 0; $i < $numRec; $i++) {
        logMsg("  +- Record $i at byte offset $o -----------------", 'DEBUG');

        if ($o + $minRecSize > $len) {
            logMsg("  Buffer underflow at record $i (offset $o, len $len)", 'ERROR');
            break;
        }

        // -- Timestamp (8 bytes) --
        logRaw("  Timestamp bytes", substr($raw, $o, 8));
        $unixSec = readTimestamp($raw, $o);
        $unixMs  = readTimestampMs($raw, $o);
        $o += 8;
        logMsg("  Timestamp: " . date('Y-m-d H:i:s', $unixSec), 'DEBUG');

        // -- Priority (1 byte) --
        $priority = ord($raw[$o]); $o++;
        logMsg("  Priority: $priority", 'DEBUG');

        // -- GPS element (15 bytes, identical in both codecs) --
        // Longitude comes BEFORE latitude per the Teltonika spec.
        logRaw("  GPS element", substr($raw, $o, 15));
        $rawLng = s32be($raw, $o); $o += 4;
        $rawLat = s32be($raw, $o); $o += 4;
        $alt    = u16be($raw, $o); $o += 2;
        $angle  = u16be($raw, $o); $o += 2;
        $sats   = ord($raw[$o]);   $o++;
        $speed  = u16be($raw, $o); $o += 2;

        $lat = $rawLat / 10000000.0;
        $lng = $rawLng / 10000000.0;

        logMsg("  GPS raw: lng=$rawLng lat=$rawLat", 'DEBUG');
        logMsg("  GPS dec: lat=$lat lng=$lng alt={$alt}m angle={$angle}deg sats=$sats speed={$speed}km/h", 'DEBUG');

        // -- IO element --
        // We capture two specific element IDs that drive SOS detection:
        //   ID 1   = Digital Input 1 (DIN1) � physical panic/SOS button wired to the FMB920
        //   ID 247 = Crash Detection    � g-force threshold exceeded (built-in algorithm)
        // All other IO values are logged but not stored (the gps_data table has individual
        // columns for them that were populated by older versions of this script; we now
        // focus only on what we actually need for geofencing and SOS detection).
        $din1    = 0;  // Digital Input 1 � SOS/panic button
        $din2    = 0;  // Digital Input 2 � overtake button
        $crashIO = 0;  // Crash detection flag
        $ignV = null; $movV = null;

        if ($isExtended) {
            // Codec 8 Extended: 2-byte IDs, 2-byte counts, extra NX (variable length) group
            $eventIO = u16be($raw, $o); $o += 2;
            $totalIO = u16be($raw, $o); $o += 2;

            $n1 = u16be($raw, $o); $o += 2;
            for ($j = 0; $j < $n1; $j++) {
                $ioId  = u16be($raw, $o); $o += 2;
                $ioVal = ord($raw[$o]);   $o++;
                logMsg("    IO1 id=$ioId val=$ioVal", 'DEBUG');
                if ($ioId === 1)   $din1    = $ioVal;
                if ($ioId === 2)   $din2    = $ioVal;
                if ($ioId === 247) $crashIO = $ioVal;
                if ($ioId === 239) $ignV    = $ioVal;   // ignition
                if ($ioId === 240) $movV    = $ioVal;   // movement
            }

            $n2 = u16be($raw, $o); $o += 2;
            $axX=$axY=$axZ=$batV=$hdopV=$pdopV=$extV=null;
            for ($j = 0; $j < $n2; $j++) {
                $ioId  = u16be($raw, $o); $o += 2;
                $ioVal = u16be($raw, $o); $o += 2;
                $ioS   = ($ioVal>=0x8000)?$ioVal-0x10000:$ioVal;
                if ($ioId===17) $axX=$ioS;
                if ($ioId===18) $axY=$ioS;
                if ($ioId===19) $axZ=$ioS;
                if ($ioId===67) $batV=$ioVal;
                if ($ioId===66)  $extV=$ioVal;          // external (car) voltage, mV
                if ($ioId===182) $hdopV=$ioVal / 10;    // GNSS HDOP (Teltonika sends x10)
                if ($ioId===181) $pdopV=$ioVal / 10;    // GNSS PDOP (x10)
                logMsg("    IO2 id=$ioId val=$ioVal", 'DEBUG');
            }

            $n4 = u16be($raw, $o); $o += 2;
            for ($j = 0; $j < $n4; $j++) {
                $ioId  = u16be($raw, $o); $o += 2;
                $ioVal = unpack('N', substr($raw, $o, 4))[1]; $o += 4;
                if ($ioId===66) $extV=$ioVal;
                logMsg("    IO4 id=$ioId val=$ioVal", 'DEBUG');
            }

            $n8 = u16be($raw, $o); $o += 2;
            for ($j = 0; $j < $n8; $j++) {
                $ioId = u16be($raw, $o); $o += 2;
                $ioHi = unpack('N', substr($raw, $o, 4))[1]; $o += 4;
                $ioLo = unpack('N', substr($raw, $o, 4))[1]; $o += 4;
                logMsg("    IO8 id=$ioId val_hi=$ioHi val_lo=$ioLo", 'DEBUG');
            }

            $nx = u16be($raw, $o); $o += 2;
            for ($j = 0; $j < $nx; $j++) {
                $ioId  = u16be($raw, $o); $o += 2;
                $ioLen = u16be($raw, $o); $o += 2;
                $o += $ioLen; // skip the variable-length value, just need to stay in sync
                logMsg("    IOX id=$ioId len=$ioLen", 'DEBUG');
            }

            logMsg("  +- IO(ext): event=$eventIO total=$totalIO n1=$n1 n2=$n2 n4=$n4 n8=$n8 nx=$nx", 'DEBUG');
        } else {
            // Codec 8: 1-byte IDs, 1-byte counts
            $eventIO = ord($raw[$o]); $o++;
            $totalIO = ord($raw[$o]); $o++;

            $n1 = ord($raw[$o]); $o++;
            for ($j = 0; $j < $n1; $j++) {
                $ioId  = ord($raw[$o]); $o++;
                $ioVal = ord($raw[$o]); $o++;
                logMsg("    IO1 id=$ioId val=$ioVal", 'DEBUG');
                if ($ioId === 1)   $din1    = $ioVal;
                if ($ioId === 2)   $din2    = $ioVal;
                if ($ioId === 247) $crashIO = $ioVal;
                if ($ioId === 239) $ignV    = $ioVal;   // ignition
                if ($ioId === 240) $movV    = $ioVal;   // movement
            }

            $n2 = ord($raw[$o]); $o++;
            $axX=$axY=$axZ=$batV=$hdopV=$pdopV=$extV=null;
            for ($j = 0; $j < $n2; $j++) {
                $ioId  = ord($raw[$o]); $o++;
                $ioVal = u16be($raw, $o); $o += 2;
                $ioS   = ($ioVal>=0x8000)?$ioVal-0x10000:$ioVal;
                if ($ioId===17) $axX=$ioS;
                if ($ioId===18) $axY=$ioS;
                if ($ioId===19) $axZ=$ioS;
                if ($ioId===67) $batV=$ioVal;
                if ($ioId===66)  $extV=$ioVal;          // external (car) voltage, mV
                if ($ioId===182) $hdopV=$ioVal / 10;    // GNSS HDOP (Teltonika sends x10)
                if ($ioId===181) $pdopV=$ioVal / 10;    // GNSS PDOP (x10)
                logMsg("    IO2 id=$ioId val=$ioVal", 'DEBUG');
            }

            $n4 = ord($raw[$o]); $o++;
            for ($j = 0; $j < $n4; $j++) {
                $ioId  = ord($raw[$o]); $o++;
                $ioVal = unpack('N', substr($raw, $o, 4))[1]; $o += 4;
                if ($ioId===66) $extV=$ioVal;
                logMsg("    IO4 id=$ioId val=$ioVal", 'DEBUG');
            }

            $n8 = ord($raw[$o]); $o++;
            for ($j = 0; $j < $n8; $j++) {
                $ioId = ord($raw[$o]); $o++;
                $ioHi = unpack('N', substr($raw, $o, 4))[1]; $o += 4;
                $ioLo = unpack('N', substr($raw, $o, 4))[1]; $o += 4;
                logMsg("    IO8 id=$ioId val_hi=$ioHi val_lo=$ioLo", 'DEBUG');
            }

            logMsg("  +- IO: event=$eventIO total=$totalIO n1=$n1 n2=$n2 n4=$n4 n8=$n8", 'DEBUG');
        }

        $record = [
            'timestamp'        => $unixSec,
            'timestamp_ms'     => $unixMs,
            'latitude'         => $rawLat,
            'longitude'        => $rawLng,
            'altitude'         => $alt,
            'angle'            => $angle,
            'satellites'       => $sats,
            'speed'            => $speed,
            'din1'             => $din1,
            'din2'             => $din2,
            'crash_io'         => $crashIO,
            'axis_x'           => $axX ?? null,
            'axis_y'           => $axY ?? null,
            'axis_z'           => $axZ ?? null,
            'external_voltage' => $extV ?? null,
            'battery_voltage'  => $batV ?? null,
            'gnss_hdop'        => $hdopV ?? null,
            'gnss_pdop'        => $pdopV ?? null,
            'ignition'         => $ignV,                                  // IO 239 (was wrongly the SOS input DIN1)
            'movement'         => $movV ?? (($speed > 0) ? 1 : 0),        // IO 240
        ];

        $records[] = $record;
    }

    // Oldest first, so the GPS line timing always joins fixes that follow each other in time
    usort($records, function ($a, $b) { return $a['timestamp_ms'] <=> $b['timestamp_ms']; });
    foreach ($records as $record) {
        if (saveGPSData($devId, $record, $pdo)) {
            $saved++;
            checkSectionGeofencing($devId, $record, $pdo);
            checkSOS($devId, $record, $pdo);
        }
    }

    logMsg("Done: saved $saved/$numRec for device $devId", 'INFO');
    return $numRec;
}

// -------------------------------------------------------
// HANDLE CLIENT CONNECTION � now loops to handle MANY packets per
// connection instead of closing after the first one.
// -------------------------------------------------------
function handleClient($sock, $addr, $pdo) {
    logMsg("=== Connection from $addr ===", 'INFO');

    // -- IMEI Handshake (once per connection) --
    $lenBytes = readBytes($sock, 2);
    if (!$lenBytes) { logMsg("No IMEI received from $addr (idle timeout or closed)", 'WARNING'); return; }

    $imeiLen = unpack('n', $lenBytes)[1];
    if ($imeiLen < 10 || $imeiLen > 20) {
        logMsg("Bad IMEI length: $imeiLen", 'ERROR');
        @socket_write($sock, chr(0x00));
        return;
    }

    $imeiRaw = readBytes($sock, $imeiLen);
    if ($imeiRaw === false) { logMsg("Failed to read IMEI", 'ERROR'); @socket_write($sock, chr(0x00)); return; }

    $imei = preg_replace('/\D/', '', $imeiRaw);
    logMsg("IMEI: $imei", 'INFO');

    if (!preg_match('/^\d{15,16}$/', $imei)) {
        logMsg("Invalid IMEI: '$imei'", 'ERROR');
        @socket_write($sock, chr(0x00));
        return;
    }

    $devId = getOrCreateDevice($imei, $pdo);
    if (!$devId) { @socket_write($sock, chr(0x00)); return; }

    @socket_write($sock, chr(0x01)); // Accept
    socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => IDLE_TIMEOUT_SEC, 'usec' => 0]);
    logMsg("Accepted IMEI=$imei devId=$devId � keeping connection open for further packets", 'INFO');

    // -- Read AVL packets in a loop until the device disconnects or goes
    //    quiet for IDLE_TIMEOUT_SEC seconds. This is the core fix: the old
    //    code handled exactly one packet here and returned, which caused
    //    the server loop to immediately close the socket on the device.
    $packetsHandled = 0;
    while (true) {
        $hdr = readBytes($sock, 8);
        if ($hdr === false) {
            logMsg("IMEI=$imei: no further data within " . IDLE_TIMEOUT_SEC . "s, closing connection ($packetsHandled packet(s) handled this session)", 'INFO');
            break;
        }

        $preamble = unpack('N', substr($hdr, 0, 4))[1];
        $dataLen  = unpack('N', substr($hdr, 4, 4))[1];

        if ($preamble !== 0) { logMsg("IMEI=$imei: bad preamble 0x" . sprintf('%08X', $preamble) . ", dropping connection", 'ERROR'); break; }
        if ($dataLen < 2 || $dataLen > 65535) { logMsg("IMEI=$imei: bad data length $dataLen, dropping connection", 'ERROR'); break; }

        $body = readBytes($sock, $dataLen + 4);
        if ($body === false) { logMsg("IMEI=$imei: failed to read packet body, dropping connection", 'ERROR'); break; }

        $count = parsePacket($hdr . $body, $devId, $pdo);
        $packetsHandled++;

        @socket_write($sock, pack('N', $count));
        logMsg("IMEI=$imei: ACK $count record(s) for packet #$packetsHandled", 'INFO');

        // Check for pending GPRS command
        $cmdFile = '/tmp/gprs_cmd_' . $devId . '.txt';
        if (file_exists($cmdFile)) {
            $cmd = trim(file_get_contents($cmdFile));
            unlink($cmdFile);
            if ($cmd !== '') {
                $pkt = codec12Packet($cmd);
                @socket_write($sock, $pkt);
                logMsg("GPRS CMD sent to device $devId: $cmd", 'INFO');
            }
        }

        try {
            $pdo->prepare("UPDATE devices SET last_connection = NOW() WHERE id = ?")->execute([$devId]);
        } catch (PDOException $e) {
            logMsg("DB error updating last_connection: " . $e->getMessage(), 'ERROR');
        }
    }
}

// -------------------------------------------------------
// SERVER LOOP
// -------------------------------------------------------
function runServer($pdo) {
    logMsg("+---------------------------------------+", 'INFO');
    logMsg("  Teltonika FMB920 Server - Fix v6 (multi)", 'INFO');
    logMsg("  " . TCP_HOST . ":" . TCP_PORT, 'INFO');
    logMsg("+---------------------------------------+", 'INFO');
    logMsg("Raw hex log: " . RAW_LOG_FILE, 'INFO');

    $srv = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    if (!$srv) die("socket_create: " . socket_strerror(socket_last_error()) . "\n");

    socket_set_option($srv, SOL_SOCKET, SO_REUSEADDR, 1);
    socket_bind($srv, TCP_HOST, TCP_PORT) or die("socket_bind failed\n");
    socket_listen($srv, 128)              or die("socket_listen failed\n");

    // Every tracker connection is served by its own worker process, so all
    // cars are handled at the same time (FIA 2.2.4: 4 s end-to-end latency).
    // Before this, one open connection made every other tracker wait.
    $canFork = function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
    if ($canFork) {
        logMsg("Listening - one worker process per tracker connection (max " . MAX_CLIENTS . ")", 'INFO');
        // The main process keeps no database connection: a worker exiting would
        // otherwise close the connection it shares with us. Workers open their own.
        $pdo = null; $GLOBALS['pdo'] = null;
    } else {
        logMsg("WARNING: PHP pcntl extension not available - handling ONE connection at a time. " .
               "Install/enable pcntl for the php CLI so all trackers are served at once.", 'ERROR');
    }

    $children = [];
    while (true) {
        if ($canFork) {
            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) unset($children[$pid]);
        }
        // Wait up to 1 s for a new connection (lets us reap finished workers regularly)
        $r = [$srv]; $w = null; $e = null;
        if (@socket_select($r, $w, $e, 1) < 1) continue;
        $cli = @socket_accept($srv);
        if ($cli === false) continue;
        socket_getpeername($cli, $ip, $port);
        socket_set_option($cli, SOL_SOCKET, SO_RCVTIMEO, ['sec' => HANDSHAKE_TIMEOUT_SEC, 'usec' => 0]);

        if (!$canFork) {
            try { handleClient($cli, "$ip:$port", $pdo); }
            catch (Throwable $ex) { logMsg("Exception: " . $ex->getMessage() . " @ " . $ex->getFile() . ":" . $ex->getLine(), 'ERROR'); }
            socket_close($cli);
            continue;
        }

        if (count($children) >= MAX_CLIENTS) {
            logMsg("Too many connections (" . count($children) . "), refusing $ip:$port", 'WARNING');
            socket_close($cli);
            continue;
        }

        $pid = pcntl_fork();
        if ($pid === -1) {                       // fork failed: serve inline rather than drop it
            logMsg("fork failed - handling $ip:$port inline", 'ERROR');
            try { handleClient($cli, "$ip:$port", rh_tracker_pdo()); }
            catch (Throwable $ex) { logMsg("Exception: " . $ex->getMessage(), 'ERROR'); }
            socket_close($cli);
        } elseif ($pid === 0) {                  // worker: serve this one tracker, then exit
            socket_close($srv);
            try { handleClient($cli, "$ip:$port", rh_tracker_pdo()); }
            catch (Throwable $ex) { logMsg("Exception: " . $ex->getMessage() . " @ " . $ex->getFile() . ":" . $ex->getLine(), 'ERROR'); }
            socket_close($cli);
            exit(0);
        } else {                                 // main process: keep listening
            $children[$pid] = time();
            socket_close($cli);
        }
    }
}

// Database connection for one worker (same settings as config/database.php).
function rh_tracker_pdo(): PDO {
    return rh_new_pdo([
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

// Check bcmath is available (needed for timestamp)
if (!function_exists('bcadd')) {
    die("[FATAL] PHP bcmath extension is required. Run: apt-get install php-bcmath\n");
}

global $pdo;
ensureAlertTypeEnum($pdo);
runServer($pdo);