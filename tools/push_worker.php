<?php
/**
 * push_worker.php — sends "car stopped on stage" push alerts to team phones.
 *
 * Runs as a service (tools/rallyhub-push.service). Every 10 seconds it checks each
 * car that a phone has asked alerts for (push_subs), using the same rule as the
 * tracking page (trk_stage_alert). For a new alert it sends a push at once, then a
 * reminder every 60 s (5 at most) until the manager taps "Seen". When the car moves
 * again it sends one "moving again" notice.
 *
 *   php tools/push_worker.php          run for ever
 *   php tools/push_worker.php --once   one check (testing)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'config/database.php';
require_once 'track_lib.php';
require_once 'rh_webpush.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const PW_INTERVAL = 10, PW_REMIND = 60, PW_MAX_SENDS = 6;

if (!rh_vapid()) { fwrite(STDERR, "No push keys: run  php tools/make_vapid.php  first\n"); exit(1); }
rh_push_schema($pdo);
$once = in_array('--once', $argv, true);

function pw_log(string $m): void { echo date('Y-m-d H:i:s') . " $m\n"; }

function pw_message(string $car, array $a, array $stages, array $prog): array {
    $run = array_values(array_filter($prog, fn($p) => $p['state'] === 'running'))[0] ?? null;
    $where = 'the stage';
    foreach ($stages as $s) if ($run && $s['key'] === $run['key']) $where = trim($s['section_code'] . ' ' . $s['section_name']);
    $m = intdiv($a['seconds'], 60) . ':' . str_pad((string)($a['seconds'] % 60), 2, '0', STR_PAD_LEFT);
    if ($a['type'] === 'stopped') {
        return ['title' => "#$car stopped on stage", 'body' => "Not moving for $m on $where. Tap for the car's location.",
                'car' => $car, 'key' => "$car:stopped:{$a['since']}", 'kind' => 'stopped'];
    }
    return ['title' => "#$car no signal on stage", 'body' => "No position for $m on $where (often a coverage black spot).",
            'car' => $car, 'key' => "$car:no_signal:{$a['since']}", 'kind' => 'no_signal'];
}

$lastPing = 0;
do {
    $t0 = microtime(true);
    try {
        $pdo->query('SELECT 1');
        $subs = $pdo->query("SELECT * FROM push_subs")->fetchAll(PDO::FETCH_ASSOC);
        if ($subs) {
            $ev = trk_event($pdo);
            $stages = trk_stages($pdo, $ev);
            $byCar = [];
            foreach ($subs as $s) $byCar[$s['car_number']][] = $s;
            foreach ($byCar as $car => $rows) {
                $car = (string)$car;
                $devs = trk_devices($pdo, $car);
                $pos  = trk_position($pdo, $devs);
                $prog = trk_progress($pdo, $stages, $car, $devs);
                $a = trk_stage_alert($pdo, $prog, $pos);
                foreach ($rows as $r) {
                    $sub = ['endpoint' => $r['endpoint'], 'p256dh' => $r['p256dh'], 'auth' => $r['auth']];
                    $msg = null; $newKey = $r['last_key']; $sends = (int)$r['sends'];
                    if ($a) {
                        $m = pw_message($car, $a, $stages, $prog);
                        if ($m['key'] === $r['acked_key']) continue;                       // manager tapped Seen
                        if ($m['key'] !== $r['last_key']) { $msg = $m; $newKey = $m['key']; $sends = 1; }
                        elseif ($sends < PW_MAX_SENDS && time() - strtotime((string)$r['last_sent']) >= PW_REMIND) { $msg = $m; $sends++; $msg['title'] .= ' (reminder)'; }
                    } elseif ($r['last_key'] !== null) {                                    // alert over
                        if (str_contains($r['last_key'], ':stopped:')) {
                            $still = in_array('running', array_column($prog, 'state'), true);
                            $msg = ['title' => "#$car " . ($still ? 'moving again' : 'alert ended'),
                                    'body' => $still ? 'The car is moving again on the stage.' : 'The car is no longer stopped on a stage.',
                                    'car' => $car, 'key' => '', 'kind' => 'clear'];
                        }
                        $newKey = null; $sends = 0;
                    }
                    if ($msg) {
                        $code = rh_push_send($sub, $msg, 'car' . $car, $msg['kind'] === 'clear' ? 600 : 300);
                        pw_log("car $car -> sub {$r['id']}: {$msg['title']} [$code]");
                        if ($code === 404 || $code === 410) { $pdo->prepare("DELETE FROM push_subs WHERE id = ?")->execute([$r['id']]); continue; }
                    }
                    if ($newKey !== $r['last_key'] || $msg)
                        $pdo->prepare("UPDATE push_subs SET last_key = ?, sends = ?, last_sent = IF(?, NOW(), last_sent) WHERE id = ?")
                            ->execute([$newKey, $sends, $msg ? 1 : 0, $r['id']]);
                }
            }
        }
        // Forget phones that have not opened the page for 30 days
        if (time() - $lastPing > 3600) { $pdo->exec("DELETE FROM push_subs WHERE seen_at < NOW() - INTERVAL 30 DAY"); $lastPing = time(); }
    } catch (Throwable $e) {
        pw_log('error: ' . $e->getMessage());
        sleep(5);
        try { require 'config/database.php'; $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e2) {}
    }
    if (!$once) usleep((int)max(1, PW_INTERVAL - (microtime(true) - $t0)) * 1000000);
} while (!$once);
