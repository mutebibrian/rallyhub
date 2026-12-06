<?php
/**
 * track.php — public live tracking for team managers and fans.
 *
 *   track.php              list of cars in the active event
 *   track.php?car=14       open car 14 straight away (link to give a team manager)
 *   track.php?event=12     a specific event instead of the active one
 *
 * Shows the car on the map, the stages it has done (with times), the stage it is
 * on now and the next one, with the car's live GPS speed. Public page: no alerts, SOS or
 * crew messages are exposed here.
 */
require_once 'config/database.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

require_once __DIR__ . '/track_lib.php';
require_once __DIR__ . '/rh_webpush.php';

$api = $_GET['api'] ?? '';
if ($api !== '') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $ev = trk_event($pdo);
    try {
        // ── Cars in the event (one card per car number) ──
        if ($api === 'cars') {
            $rows = $pdo->query("SELECT d.id, d.car_number, d.driver_name, d.vehicle_name,
                                        TIMESTAMPDIFF(SECOND, l.updated_at, NOW()) AS seconds_ago
                                 FROM devices d LEFT JOIN latest_gps l ON l.device_id = d.id
                                 WHERE d.status = 'active' AND d.car_number IS NOT NULL AND d.car_number <> ''")
                        ->fetchAll(PDO::FETCH_ASSOC);
            $extra = [];
            try {
                foreach ($pdo->query("SELECT car_number, co_driver_name, team_name, class_category FROM cars WHERE status = 'active'") as $r)
                    $extra[(string)$r['car_number']] = $r;
            } catch (Throwable $e) {}
            $cars = [];
            foreach ($rows as $r) {
                $n = (string)$r['car_number'];
                $fresh = $r['seconds_ago'] !== null ? (int)$r['seconds_ago'] : null;
                if (!isset($cars[$n]) || ($fresh !== null && ($cars[$n]['seconds_ago'] === null || $fresh < $cars[$n]['seconds_ago']))) {
                    $cars[$n] = ['car_number' => $n, 'driver_name' => $r['driver_name'] ?: ('Car #' . $n),
                                 'vehicle_name' => $r['vehicle_name'], 'seconds_ago' => $fresh,
                                 'co_driver' => $extra[$n]['co_driver_name'] ?? '', 'team' => $extra[$n]['team_name'] ?? '',
                                 'class' => $extra[$n]['class_category'] ?? ''];
                }
            }
            $cars = array_values($cars);
            usort($cars, fn($a, $b) => [(int)$a['car_number'], $a['car_number']] <=> [(int)$b['car_number'], $b['car_number']]);
            foreach ($cars as &$c) { $c['live'] = $c['seconds_ago'] !== null && $c['seconds_ago'] <= 120; unset($c['seconds_ago']); }
            unset($c);
            echo json_encode(['event' => $ev, 'cars' => $cars]);
            exit;
        }

        // ── Stages of the event, with routes (loaded once) ──
        if ($api === 'stages') {
            $stages = trk_stages($pdo, $ev);
            foreach ($stages as &$s) {
                foreach (['start_lat','start_lng','end_lat','end_lng','distance_km'] as $k) $s[$k] = $s[$k] === null ? null : (float)$s[$k];
                unset($s['id'], $s['rhl_id'], $s['status']);
            }
            unset($s);
            echo json_encode(['event' => $ev, 'stages' => $stages]);
            exit;
        }

        // ── One car: position + stage progress (polled every few seconds) ──
        if ($api === 'car') {
            $car = trim((string)($_GET['car'] ?? ''));
            if ($car === '' || !preg_match('/^[A-Za-z0-9-]{1,10}$/', $car)) { http_response_code(400); echo json_encode(['error' => 'car required']); exit; }
            $devs = trk_devices($pdo, $car);
            $pos  = trk_position($pdo, $devs);
            $prog = trk_progress($pdo, trk_stages($pdo, $ev), $car, $devs);
            $onStage = in_array('running', array_column($prog, 'state'), true);
            $out = ['car_number' => $car, 'server_time' => time(), 'on_stage' => $onStage, 'progress' => $prog, 'position' => null];
            if ($pos) {
                $out['position'] = [
                    'lat' => (float)$pos['latitude'], 'lng' => (float)$pos['longitude'],
                    'angle' => (int)$pos['angle'], 'seconds_ago' => (int)$pos['seconds_ago'],
                    // Live GPS speed (shown on stages and road sections, by the organiser's choice)
                    'speed' => round((float)$pos['speed']),
                    'sats'  => isset($pos['satellites']) ? (int)$pos['satellites'] : null,
                ];
            }
            $out['stage_alert'] = trk_stage_alert($pdo, $prog, $pos);
            echo json_encode($out);
            exit;
        }

        // ── Push alerts to the team's phones (see rh_webpush.php, tools/push_worker.php) ──
        if ($api === 'push_key') {
            $v = rh_vapid();
            echo json_encode(['key' => $v ? $v['public'] : null]);
            exit;
        }
        if (in_array($api, ['push_sub', 'push_unsub', 'push_ack'], true)) {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }
            $in = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true) ?: [];
            $parsed = rh_push_parse_sub($in['sub'] ?? null);
            if (!$parsed) { http_response_code(400); echo json_encode(['error' => 'bad subscription']); exit; }
            [$ep, $p256, $auth] = $parsed;
            $hash = hash('sha256', $ep);
            rh_push_schema($pdo);
            $cars = array_values(array_filter(array_map('strval', (array)($in['cars'] ?? [])), fn($c) => preg_match('/^[A-Za-z0-9-]{1,10}$/', $c)));
            if ($api === 'push_sub') {
                if (!$cars || count($cars) > 10) { http_response_code(400); echo json_encode(['error' => 'cars required']); exit; }
                $q = $pdo->prepare("INSERT INTO push_subs (ep_hash, endpoint, p256dh, auth, car_number) VALUES (?, ?, ?, ?, ?)
                                    ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), seen_at = NOW()");
                foreach ($cars as $c) $q->execute([$hash, $ep, $p256, $auth, $c]);
                // A phone follows at most 10 cars: drop the ones it no longer lists
                $in_ = implode(',', array_fill(0, count($cars), '?'));
                $pdo->prepare("DELETE FROM push_subs WHERE ep_hash = ? AND car_number NOT IN ($in_)")->execute(array_merge([$hash], $cars));
            } elseif ($api === 'push_unsub') {
                $pdo->prepare("DELETE FROM push_subs WHERE ep_hash = ?")->execute([$hash]);
            } else {   // push_ack: the manager tapped "Seen" - stop the reminders for this alert
                $key = (string)($in['key'] ?? '');
                if (!preg_match('/^[A-Za-z0-9-]{1,10}:(stopped|no_signal):\d{0,12}$/', $key)) { http_response_code(400); echo json_encode(['error' => 'bad key']); exit; }
                $pdo->prepare("UPDATE push_subs SET acked_key = ? WHERE ep_hash = ? AND car_number = ?")
                    ->execute([$key, $hash, explode(':', $key)[0]]);
            }
            echo json_encode(['ok' => true]);
            exit;
        }

        // ── Time controls of the event (road book points) ──
        if ($api === 'route') {
            $q = $pdo->prepare("SELECT latitude AS lat, longitude AS lng, tc_type, tc_code, tc_name
                                FROM time_controls WHERE event_id = ? AND latitude IS NOT NULL AND longitude IS NOT NULL
                                ORDER BY order_number ASC");
            $q->execute([$ev['id']]);
            echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));
            exit;
        }
    } catch (Throwable $e) {
        error_log('[track.php] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Tracking data is not available right now']);
        exit;
    }
    http_response_code(400);
    echo json_encode(['error' => 'Unknown request']);
    exit;
}

$ev = trk_event($pdo);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#FFFFFF">
<title><?= htmlspecialchars($ev['name']) ?> · Live Tracking — Rally Hub</title>
<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2">
<link rel="manifest" href="track_manifest.php">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Rally Hub">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<script src="assets/rally-car-icon.js"></script>
<style>
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
:root{
  --bg:#F3F0EA;--card:#FFFFFF;--line:#E6E1D7;--ink:#14161B;--sub:#6B7280;--faint:#9CA3AF;
  --accent:#D9831E;--accent-soft:#FDF1E2;--green:#1E9E5A;--green-soft:#E7F6EE;--blue:#1E6FD9;--blue-soft:#E8F0FC;
  --red:#D7263D;--shadow:0 6px 24px rgba(20,22,27,.10);
  --cond:'Barlow Condensed',sans-serif;--mono:'JetBrains Mono',ui-monospace,monospace;
}
html,body{height:100%;background:var(--bg);color:var(--ink);font-family:'Barlow',system-ui,sans-serif;font-size:15px}
body{overflow:hidden}
button{font:inherit;color:inherit;cursor:pointer}
.hidden{display:none!important}

/* ── Car list ── */
#screen-list{position:fixed;inset:0;display:flex;flex-direction:column}
.list-head{background:#fff;border-bottom:1px solid var(--line);padding:calc(env(safe-area-inset-top) + 14px) 18px 14px}
.brand{display:flex;align-items:center;gap:12px}
.brand img{height:34px;width:auto}
.brand .ev{font-family:var(--cond);font-weight:800;font-size:1.25rem;letter-spacing:.03em;text-transform:uppercase;line-height:1.1}
.brand .ev small{display:block;font-family:'Barlow';font-weight:500;font-size:.8rem;letter-spacing:0;text-transform:none;color:var(--sub)}
.search{margin-top:12px;display:flex;align-items:center;gap:8px;background:var(--bg);border:1px solid var(--line);border-radius:10px;padding:0 12px}
.search input{flex:1;border:0;background:transparent;padding:11px 0;font:inherit;outline:none;min-width:0}
.list-body{flex:1;overflow-y:auto;padding:14px;max-width:1200px;width:100%;margin:0 auto}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px}
.car-card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px;display:flex;gap:12px;align-items:center;text-align:left;transition:border-color .15s,box-shadow .15s,transform .1s}
.car-card:hover{border-color:var(--accent);box-shadow:var(--shadow)}
.car-card:active{transform:scale(.98)}
.num{flex:0 0 auto;width:50px;height:50px;border-radius:12px;color:#fff;font-family:var(--cond);font-weight:900;font-size:1.5rem;display:flex;align-items:center;justify-content:center;box-shadow:inset 0 -3px 0 rgba(0,0,0,.18)}
.car-card .who{min-width:0;flex:1}
.car-card .drv{font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.car-card .co,.car-card .veh{font-size:.8rem;color:var(--sub);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--faint);margin-right:5px;vertical-align:1px}
.dot.live{background:var(--green);box-shadow:0 0 0 0 rgba(30,158,90,.5);animation:ping 1.8s infinite}
@keyframes ping{0%{box-shadow:0 0 0 0 rgba(30,158,90,.5)}80%,100%{box-shadow:0 0 0 7px rgba(30,158,90,0)}}
.state-line{font-size:.75rem;color:var(--sub);margin-top:3px}
.empty{color:var(--sub);text-align:center;padding:48px 16px}

/* ── Tracking screen ── */
#screen-track{position:fixed;inset:0;display:grid;grid-template-rows:auto 1fr;grid-template-columns:minmax(0,1fr) 390px}
.t-head{grid-column:1/-1;background:#fff;border-bottom:1px solid var(--line);padding:calc(env(safe-area-inset-top) + 8px) 14px 8px;display:flex;align-items:center;gap:12px;z-index:5}
.back{border:1px solid var(--line);background:#fff;border-radius:9px;padding:7px 11px;font-weight:600;font-size:.85rem;white-space:nowrap}
.t-head .logo{height:28px;width:auto}
.t-head .num{width:44px;height:44px;font-size:1.3rem;border-radius:10px}
.t-head .who{min-width:0;flex:1}
.t-head .drv{font-weight:800;font-size:1.05rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.t-head .sub{font-size:.8rem;color:var(--sub);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pill{display:inline-flex;align-items:center;gap:6px;border-radius:999px;padding:5px 11px;font-size:.78rem;font-weight:700;white-space:nowrap;background:var(--bg);color:var(--sub)}
.pill.live{background:var(--green-soft);color:var(--green)}
.pill.stale{background:#FDECEE;color:var(--red)}
.share{border:1px solid var(--line);background:#fff;border-radius:9px;padding:7px 11px;font-size:.82rem;font-weight:600;white-space:nowrap}

.map-wrap{position:relative;min-height:0}
#map{position:absolute;inset:0;background:#E9E5DC}
.map-types{position:absolute;top:12px;left:12px;display:flex;background:#fff;border-radius:10px;box-shadow:var(--shadow);overflow:hidden;z-index:2}
.map-types button{border:0;background:#fff;padding:8px 13px;font-family:var(--cond);font-weight:700;font-size:.88rem;letter-spacing:.04em;text-transform:uppercase;color:var(--sub)}
.map-types button+button{border-left:1px solid var(--line)}
.map-types button.on{background:var(--ink);color:#fff}
.map-tools{position:absolute;top:12px;right:12px;display:flex;flex-direction:column;gap:8px;z-index:2}
.map-tools button{border:0;background:#fff;border-radius:10px;box-shadow:var(--shadow);padding:9px 12px;font-size:.8rem;font-weight:700;display:flex;align-items:center;gap:6px;white-space:nowrap}
.map-tools button.on{background:var(--accent);color:#fff}
.gauge{position:absolute;right:12px;bottom:12px;z-index:2;width:176px;background:rgba(20,22,27,.88);border-radius:16px;box-shadow:var(--shadow);padding:8px 10px 6px;color:#fff;pointer-events:none}
.gauge svg{display:block;width:100%;height:auto}
.gauge .needle{transition:transform .9s cubic-bezier(.3,1.4,.5,1);transform-origin:80px 80px}
.gauge .arc-val{transition:stroke-dashoffset .9s ease}
.gauge.off{opacity:.8}
.gauge .g-note{font-size:.66rem;text-align:center;color:#AEB4BE;margin-top:-2px;letter-spacing:.02em}
.arm{position:fixed;inset:0;z-index:60;background:rgba(20,22,27,.62);display:flex;align-items:center;justify-content:center;padding:18px}
.arm.hidden{display:none}
.arm-card{background:#fff;border-radius:22px;max-width:400px;width:100%;padding:26px 22px 20px;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.35)}
.arm-ic{width:76px;height:76px;border-radius:50%;background:var(--accent);color:#fff;font-size:2.2rem;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;animation:armRing 1.6s ease-in-out infinite}
@keyframes armRing{0%,60%,100%{transform:rotate(0)}10%,30%,50%{transform:rotate(-14deg)}20%,40%{transform:rotate(14deg)}}
.arm-card h3{font-family:var(--cond);font-size:1.6rem;font-weight:800;line-height:1.15}
.arm-card p{color:var(--muted);font-size:.95rem;margin:8px 0 18px;line-height:1.45}
.arm-card .btn{width:100%;justify-content:center;padding:14px;font-size:1.05rem}
.arm-card .later{background:none;border:0;color:var(--muted);font-weight:600;margin-top:10px;padding:8px;font-size:.92rem}
.arm-card .ios{background:var(--blue-soft);color:#1c3d6e;border-radius:12px;padding:10px 12px;font-size:.85rem;text-align:left;margin:-6px 0 16px}
.legend{position:absolute;left:12px;bottom:12px;background:rgba(255,255,255,.95);border-radius:10px;box-shadow:var(--shadow);padding:8px 11px;font-size:.75rem;display:flex;gap:12px;z-index:2;flex-wrap:wrap}
.legend i{display:inline-block;width:18px;height:4px;border-radius:2px;vertical-align:middle;margin-right:5px}

.panel{background:#fff;border-left:1px solid var(--line);overflow-y:auto;min-height:0;display:flex;flex-direction:column}
.sheet-handle{display:none}
.now{padding:16px 18px;border-bottom:1px solid var(--line)}
.label{font-family:var(--cond);font-weight:700;font-size:.78rem;letter-spacing:.12em;text-transform:uppercase;color:var(--sub)}
.now-title{font-family:var(--cond);font-weight:800;font-size:1.6rem;line-height:1.1;margin-top:4px}
.now-title .code{color:var(--accent)}
.now-meta{display:flex;gap:18px;margin-top:12px;flex-wrap:wrap}
.metric .v{font-family:var(--mono);font-weight:700;font-size:1.35rem}
.metric .k{font-size:.72rem;color:var(--sub);text-transform:uppercase;letter-spacing:.06em}
.next-card{margin:14px 18px 0;border-radius:12px;background:var(--blue-soft);padding:12px 14px;display:flex;gap:12px;align-items:center}
.next-card .ic{width:34px;height:34px;border-radius:9px;background:var(--blue);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:900}
.next-card .t{font-weight:700}
.next-card .s{font-size:.8rem;color:var(--sub)}
.stages{padding:14px 18px 22px}
.stages .label{margin-bottom:8px;display:flex;justify-content:space-between}
.st-row{display:grid;grid-template-columns:22px 52px 1fr auto;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid var(--line);font-size:.9rem}
.st-row:last-child{border-bottom:0}
.st-ic{width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.7rem;font-weight:900;border:2px solid var(--line);color:transparent}
.st-row.done .st-ic{background:var(--green);border-color:var(--green);color:#fff}
.st-row.dnf .st-ic{background:var(--red);border-color:var(--red);color:#fff}
.st-row.running .st-ic{border-color:var(--accent);background:var(--accent);box-shadow:0 0 0 4px var(--accent-soft)}
.st-row.next .st-ic{border-color:var(--blue)}
.st-code{font-family:var(--cond);font-weight:800;font-size:1rem}
.st-name{min-width:0}
.st-name b{display:block;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.st-name small{color:var(--sub);font-size:.75rem}
.st-res{font-family:var(--mono);font-weight:700;font-size:.85rem;text-align:right;white-space:nowrap}
.tag{font-family:'Barlow';font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;padding:3px 8px;border-radius:999px}
.tag.run{background:var(--accent-soft);color:var(--accent)}
.tag.nxt{background:var(--blue-soft);color:var(--blue)}
.tag.dnf{background:#FDECEE;color:var(--red)}
.st-row.running{background:linear-gradient(90deg,var(--accent-soft),transparent);margin:0 -18px;padding-left:18px;padding-right:18px}
.foot{margin-top:auto;padding:12px 18px;font-size:.72rem;color:var(--faint);border-top:1px solid var(--line)}
.loc{margin:14px 18px 0;border:1px solid var(--line);border-radius:12px;padding:12px 14px}
.loc-coords{font-family:var(--mono);font-weight:700;font-size:1rem;margin-top:4px;user-select:all;word-break:break-all}
.loc-age{font-size:.75rem;color:var(--sub);margin-top:2px}
.loc-btns{display:flex;gap:8px;margin-top:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;border-radius:9px;padding:9px 12px;font-weight:700;font-size:.82rem;text-decoration:none;border:1px solid var(--line);background:#fff;color:var(--ink);white-space:nowrap}
.btn.primary{background:var(--ink);border-color:var(--ink);color:#fff}
.btn.blue{background:var(--blue);border-color:var(--blue);color:#fff}
.iw{font-family:'Barlow',system-ui,sans-serif;min-width:220px;padding:2px 2px 4px}
.iw h4{font-family:var(--cond);font-size:1.15rem;font-weight:800;margin:0 0 2px}
.iw .c{font-family:var(--mono);font-weight:700;font-size:.92rem;margin:6px 0 10px}
.iw .loc-btns{margin-top:0}
.install{display:flex;align-items:center;gap:10px;margin-top:12px;background:var(--accent-soft);border:1px solid #F3D3AA;border-radius:10px;padding:10px 12px;font-size:.85rem}
.install b{display:block}
.install .grow{flex:1;min-width:0}
.install .x{border:0;background:transparent;font-size:1.2rem;color:var(--sub);padding:0 4px}
.ios-help{position:fixed;inset:0;background:rgba(20,22,27,.45);z-index:60;display:flex;align-items:flex-end;justify-content:center}
.ios-help .box{background:#fff;border-radius:18px 18px 0 0;padding:20px 20px calc(env(safe-area-inset-bottom) + 20px);max-width:520px;width:100%}
.ios-help ol{margin:12px 0 16px 20px;line-height:1.7}
.stop-alert{position:absolute;left:12px;right:12px;top:62px;z-index:6;background:#FFF8DB;border:2px solid #F2C200;border-radius:14px;box-shadow:0 10px 30px rgba(20,22,27,.25);padding:12px 14px;display:flex;gap:12px;align-items:center;max-width:560px;margin:0 auto}
.stop-alert.vibrate{animation:rhShake .55s ease-in-out 3}
.stop-alert.nosig{background:#F3F4F6;border-color:#9CA3AF}
.stop-alert .ic{flex:0 0 auto;width:42px;height:42px;border-radius:50%;background:#F2C200;display:flex;align-items:center;justify-content:center;font-size:1.3rem}
.stop-alert.nosig .ic{background:#D1D5DB}
.stop-alert .t{font-family:var(--cond);font-weight:800;font-size:1.15rem;text-transform:uppercase;letter-spacing:.02em}
.stop-alert .s{font-size:.82rem;color:#4B5563}
.stop-alert .grow{flex:1;min-width:0}
@keyframes rhShake{0%,100%{transform:translateX(0)}15%{transform:translateX(-7px)}30%{transform:translateX(6px)}45%{transform:translateX(-5px)}60%{transform:translateX(4px)}75%{transform:translateX(-2px)}}
body.rh-screen-shake #screen-track{animation:rhShake .45s ease-in-out 2}
.alerts-btn.on{background:var(--green);color:#fff}
.toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:var(--ink);color:#fff;padding:10px 16px;border-radius:10px;font-size:.85rem;z-index:50;opacity:0;transition:opacity .2s;pointer-events:none}
.toast.show{opacity:1}

/* ── Phone: map on top, progress as a bottom sheet ── */
@media (max-width:860px){
  #screen-track{grid-template-columns:minmax(0,1fr);grid-template-rows:auto 1fr}
  .t-head{gap:9px;padding-left:10px;padding-right:10px}
  .t-head .logo,.share .txt,.back .txt{display:none}
  .t-head .num{width:38px;height:38px;font-size:1.1rem}
  .t-head .drv{font-size:.95rem}
  .pill{padding:4px 8px;font-size:.72rem}
  .back,.share{padding:7px 9px}
  .map-types{top:10px;left:10px}
  .map-types button{padding:7px 9px;font-size:.78rem}
  .map-tools{top:10px;right:10px}
  .map-tools button .txt{display:none}
  .legend{display:none}
  .gauge{right:auto;left:10px;bottom:142px;width:140px;padding:6px 8px 4px}
  .panel{position:fixed;left:0;right:0;bottom:0;max-height:62vh;border-left:0;border-radius:18px 18px 0 0;box-shadow:0 -8px 30px rgba(20,22,27,.18);z-index:10;transition:transform .25s;padding-bottom:env(safe-area-inset-bottom)}
  .panel.collapsed{transform:translateY(calc(100% - 132px))}
  .sheet-handle{display:block;border:0;background:transparent;width:100%;padding:8px 0 0}
  .sheet-handle span{display:block;width:42px;height:5px;border-radius:3px;background:var(--line);margin:0 auto}
  .now{padding-top:8px}
}
</style>
</head>
<body>

<!-- ── Car list ── -->
<section id="screen-list">
  <header class="list-head">
    <div class="brand">
      <img src="uploads/rallyhublogo.png" alt="Rally Hub">
      <div class="ev"><?= htmlspecialchars($ev['name']) ?><small>Live tracking · choose a car</small></div>
    </div>
    <div class="install hidden" id="installBar">
      <img src="assets/icons/track-192.png" alt="" width="40" height="40" style="border-radius:9px">
      <div class="grow"><b>Install Rally Hub on your phone</b>Open it from your home screen like an app.</div>
      <button class="btn primary" id="installBtn">Install</button>
      <button class="x" id="installClose" aria-label="Not now">&times;</button>
    </div>
    <label class="search"><span aria-hidden="true">&#128269;</span><input id="q" type="search" placeholder="Car number, driver or team" autocomplete="off"></label>
  </header>
  <main class="list-body"><div class="grid" id="grid"><div class="empty">Loading cars…</div></div></main>
</section>

<!-- ── Tracking ── -->
<section id="screen-track" class="hidden">
  <header class="t-head">
    <button class="back" id="backBtn" aria-label="Back to cars">&larr;<span class="txt"> Cars</span></button>
    <img class="logo" src="uploads/rallyhublogo.png" alt="Rally Hub">
    <div class="num" id="tNum">–</div>
    <div class="who"><div class="drv" id="tDrv">–</div><div class="sub" id="tSub">–</div></div>
    <span class="pill" id="tLive"><span class="dot"></span>Waiting…</span>
    <button class="share" id="shareBtn" title="Copy a link to this car">&#128279;<span class="txt"> Copy link</span></button>
  </header>

  <div class="map-wrap">
    <div id="map"></div>
    <div class="map-types" id="mapTypes">
      <button data-t="roadmap">Map</button>
      <button data-t="satellite">Earth</button>
      <button data-t="hybrid">Hybrid</button>
      <button data-t="terrain">Terrain</button>
    </div>
    <div class="map-tools">
      <button id="followBtn" class="on" title="Keep the car in view">&#127919;<span class="txt"> Follow car</span></button>
      <button id="fitBtn" title="Show the stage the car is on">&#128506;<span class="txt"> Show stage</span></button>
      <button id="alertsBtn" class="alerts-btn" title="Vibrate and beep if the car stops on a stage">&#128276;<span class="txt"> Alerts</span></button>
    </div>
    <div class="stop-alert hidden" id="stopAlert" role="alert">
      <div class="ic">&#9888;&#65039;</div>
      <div class="grow"><div class="t" id="saT">Car stopped on stage</div><div class="s" id="saS"></div></div>
      <button class="btn primary" id="saAck">Seen</button>
    </div>
    <div class="gauge off" id="gauge" aria-label="Speed">
      <svg viewBox="0 0 160 132">
        <path d="M39 121 A58 58 0 1 1 121 121" fill="none" stroke="rgba(255,255,255,.14)" stroke-width="10" stroke-linecap="round"/>
        <path class="arc-val" id="gArc" d="M39 121 A58 58 0 1 1 121 121" fill="none" stroke="#D9831E" stroke-width="10" stroke-linecap="round" pathLength="100" stroke-dasharray="100" stroke-dashoffset="100"/>
        <g id="gTicks"></g>
        <g class="needle" id="gNeedle"><line x1="80" y1="80" x2="80" y2="40" stroke="#fff" stroke-width="3" stroke-linecap="round"/></g>
        <circle cx="80" cy="80" r="6" fill="#fff"/>
        <text id="gVal" x="80" y="126" text-anchor="middle" font-family="JetBrains Mono,monospace" font-weight="700" font-size="22" fill="#fff">–</text>
      </svg>
      <div class="g-note" id="gNote">km/h</div>
    </div>
    <div class="legend">
      <span><i style="background:var(--green)"></i>Done</span>
      <span><i style="background:var(--accent)"></i>Now</span>
      <span><i style="background:var(--blue)"></i>Next</span>
      <span><i style="background:#9CA3AF"></i>Other stages</span>
    </div>
  </div>

  <aside class="panel collapsed" id="panel">
    <button class="sheet-handle" id="sheetHandle" aria-label="Show or hide stages"><span></span></button>
    <div class="now">
      <div class="label" id="nowLabel">Status</div>
      <div class="now-title" id="nowTitle">–</div>
      <div class="now-meta">
        <div class="metric" id="mElapsed"><div class="v" id="vElapsed">–</div><div class="k">Stage time</div></div>
        <div class="metric" id="mSpeed"><div class="v" id="vSpeed">–</div><div class="k">km/h</div></div>
        <div class="metric"><div class="v" id="vDone">–</div><div class="k">Stages done</div></div>
      </div>
    </div>
    <div class="loc hidden" id="locBox">
      <div class="label">Car location</div>
      <div class="loc-coords" id="locCoords">–</div>
      <div class="loc-age" id="locAge"></div>
      <div class="loc-btns">
        <a class="btn primary" id="locOpen" target="_blank" rel="noopener">&#128205; Open in Google Maps</a>
        <a class="btn blue" id="locDir" target="_blank" rel="noopener">&#129517; Directions</a>
        <button class="btn" id="locCopy">Copy</button>
      </div>
    </div>
    <div class="next-card hidden" id="nextCard">
      <div class="ic">&rarr;</div>
      <div><div class="label" style="color:var(--blue)">Next stage</div><div class="t" id="nextT">–</div><div class="s" id="nextS"></div></div>
    </div>
    <div class="stages">
      <div class="label"><span>Stages</span><span id="stCount"></span></div>
      <div id="stList"></div>
    </div>
    <div class="foot">Speed comes from the car's GPS tracker. Times are provisional until published by the organiser.</div>
  </aside>
</section>
<div class="arm hidden" id="arm" role="dialog" aria-modal="true" aria-labelledby="armT">
  <div class="arm-card">
    <div class="arm-ic">&#128276;</div>
    <h3 id="armT">Turn on alerts</h3>
    <p id="armP"></p>
    <div class="ios hidden" id="armIOS">On iPhone, alerts with the phone locked need the app on your home screen: tap <b>Share</b> &rarr; <b>Add to Home Screen</b>, then open it from there.</div>
    <button class="btn primary" id="armGo">Turn on alerts</button>
    <button class="later" id="armLater">Not now</button>
  </div>
</div>
<div class="toast" id="toast"></div>

<script>
const EVENT_Q = <?= json_encode(isset($_GET['event']) ? '&event=' . (int)$_GET['event'] : '') ?>;
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const api = (q) => fetch('track.php?api=' + q + EVENT_Q, {cache:'no-store'}).then(r => { if (!r.ok) throw r; return r.json(); });
const store = { get(k){ try { return localStorage.getItem(k); } catch(e){ return null; } }, set(k,v){ try { localStorage.setItem(k,v); } catch(e){} } };
function fmtTime(s){
  if (s == null || isNaN(s)) return '–';
  s = Math.max(0, s); const h = Math.floor(s/3600), m = Math.floor(s%3600/60), sec = s%60;
  const ss = (sec < 10 ? '0' : '') + sec.toFixed(1);
  return (h ? h + ':' + String(m).padStart(2,'0') : m) + ':' + ss;
}
function fmtClock(s){ s = Math.max(0, Math.floor(s)); const h=Math.floor(s/3600), m=Math.floor(s%3600/60), x=s%60; return (h? h+':'+String(m).padStart(2,'0') : m) + ':' + String(x).padStart(2,'0'); }
function ago(s){ if (s == null) return 'No signal yet'; if (s < 60) return s + 's ago'; if (s < 3600) return Math.floor(s/60) + ' min ago'; return Math.floor(s/3600) + ' h ago'; }
function toast(t){ const el=$('toast'); el.textContent=t; el.classList.add('show'); setTimeout(()=>el.classList.remove('show'), 2200); }

// ── Car list ────────────────────────────────────────────────────────────────
let cars = [], current = null;
function renderList(){
  const q = $('q').value.trim().toLowerCase();
  const list = cars.filter(c => !q || [c.car_number, c.driver_name, c.co_driver, c.team, c.vehicle_name].join(' ').toLowerCase().includes(q));
  $('grid').innerHTML = list.length ? list.map(c => `
    <button class="car-card" data-car="${esc(c.car_number)}">
      <div class="num" style="background:${rallyCarColour(c.car_number)}">${esc(c.car_number)}</div>
      <div class="who">
        <div class="drv">${esc(c.driver_name)}</div>
        ${c.co_driver ? `<div class="co">/ ${esc(c.co_driver)}</div>` : ''}
        <div class="veh">${esc([c.vehicle_name, c.team].filter(Boolean).join(' · '))}</div>
        <div class="state-line"><span class="dot ${c.live ? 'live' : ''}"></span>${c.live ? 'Live' : 'No recent signal'}</div>
      </div>
    </button>`).join('') : `<div class="empty">${cars.length ? 'No car matches your search.' : 'No cars in this event yet.'}</div>`;
}
function loadCars(){
  return api('cars').then(d => { cars = d.cars || []; renderList(); })
    .catch(() => { $('grid').innerHTML = '<div class="empty">Could not load the cars. Pull down or reload to try again.</div>'; });
}
$('grid').addEventListener('click', e => { const b = e.target.closest('.car-card'); if (b) openCar(b.dataset.car, true); });
$('q').addEventListener('input', renderList);

// ── Tracking screen ─────────────────────────────────────────────────────────
let stages = [], progress = [], lastData = null, pollTimer = null, tickTimer = null, follow = true;
function openCar(num, push){
  const c = cars.find(x => String(x.car_number) === String(num)) || {car_number:num, driver_name:'Car #'+num};
  current = c;
  $('tNum').textContent = c.car_number; $('tNum').style.background = rallyCarColour(c.car_number);
  $('tDrv').textContent = c.driver_name + (c.co_driver ? ' / ' + c.co_driver : '');
  $('tSub').textContent = [c.vehicle_name, c.team, c.class].filter(Boolean).join(' · ') || ' ';
  document.title = '#' + c.car_number + ' ' + c.driver_name + ' · Live Tracking — Rally Hub';
  $('screen-list').classList.add('hidden'); $('screen-track').classList.remove('hidden');
  if (push) history.pushState({car:num}, '', '?car=' + encodeURIComponent(num) + EVENT_Q);
  if (carMarker) { carMarker.setMap(null); carMarker = null; }
  if (infoWin) infoWin.close();
  stopAlarm(); ackedKey = null; $('stopAlert').classList.add('hidden'); if (pulse) { pulse.setMap(null); pulse = null; }
  firstFix = true; lastData = null; progress = [];
  loadStages(); ensureMap(); poll();
  clearInterval(pollTimer); pollTimer = setInterval(poll, 2000);
  clearInterval(tickTimer); tickTimer = setInterval(tick, 1000);
  setTimeout(maybeArm, 400);
}
function closeCar(push){
  clearInterval(pollTimer); clearInterval(tickTimer); stopAlarm(); current = null;
  $('screen-track').classList.add('hidden'); $('screen-list').classList.remove('hidden');
  document.title = <?= json_encode($ev['name'] . ' · Live Tracking — Rally Hub') ?>;
  if (push) history.pushState({}, '', '?' + EVENT_Q.replace(/^&/, ''));
  loadCars();
}
$('backBtn').onclick = () => closeCar(true);
window.onpopstate = () => { const c = new URLSearchParams(location.search).get('car'); c ? openCar(c, false) : closeCar(false); };
$('shareBtn').onclick = () => {
  const url = location.origin + location.pathname + '?car=' + encodeURIComponent(current.car_number) + EVENT_Q;
  (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(() => toast('Link copied — send it to the team'))
    .catch(() => prompt('Copy this link:', url));
};
$('sheetHandle').onclick = () => $('panel').classList.toggle('collapsed');

function poll(){
  if (!current) return;
  const num = current.car_number;
  api('car&car=' + encodeURIComponent(num)).then(d => {
    if (!current || current.car_number !== num) return;
    lastData = d; lastData._recv = Date.now(); progress = d.progress || [];
    renderProgress(); renderPosition(); renderLocation(); drawStageStyles(); handleStageAlert(d);
  }).catch(() => { $('tLive').className = 'pill stale'; $('tLive').innerHTML = '<span class="dot"></span>Connection lost'; });
}

let stagesLoading = null;
function loadStages(){
  if (stages.length || stagesLoading) return stagesLoading;
  stagesLoading = api('stages').then(d => { stages = d.stages || []; if (map) drawStages(); renderProgress(); })
    .catch(() => {}).finally(() => { stagesLoading = null; });
  return stagesLoading;
}
function stageOf(key){ return stages.find(s => s.key === key) || {}; }
function renderProgress(){
  const done = progress.filter(p => p.state === 'done' || p.state === 'dnf').length;
  $('vDone').textContent = done + '/' + progress.length;
  $('stCount').textContent = progress.length ? done + ' of ' + progress.length + ' done' : '';
  const run = progress.find(p => p.state === 'running'), nxt = progress.find(p => p.state === 'next');
  if (run) {
    const s = stageOf(run.key);
    $('nowLabel').textContent = 'On stage now';
    $('nowTitle').innerHTML = `<span class="code">${esc(s.section_code)}</span> ${esc(s.section_name)}`;
  } else {
    $('nowLabel').textContent = 'Status';
    $('nowTitle').textContent = !progress.length ? 'Stages not published yet' : (nxt ? (done ? 'Between stages' : 'Waiting to start') : (done ? 'All stages done' : 'Waiting to start'));
  }
  $('mElapsed').classList.toggle('hidden', !run);
  $('mSpeed').classList.remove('hidden');
  if (nxt) {
    const s = stageOf(nxt.key);
    $('nextCard').classList.remove('hidden');
    $('nextT').textContent = (s.section_code || '') + ' ' + (s.section_name || '');
    $('nextS').textContent = s.distance_km ? s.distance_km + ' km' : '';
  } else $('nextCard').classList.add('hidden');
  $('stList').innerHTML = progress.map(p => {
    const s = stageOf(p.key);
    const res = p.state === 'done' ? esc(fmtTime(p.time))
      : p.state === 'dnf' ? '<span class="tag dnf">DNF</span>'
      : p.state === 'running' ? '<span class="tag run">On stage</span>'
      : p.state === 'next' ? '<span class="tag nxt">Next</span>' : '';
    return `<div class="st-row ${p.state}"><div class="st-ic">${p.state === 'done' ? '&#10003;' : p.state === 'dnf' ? '&times;' : ''}</div>
      <div class="st-code">${esc(s.section_code)}</div>
      <div class="st-name"><b>${esc(s.section_name)}</b><small>${s.distance_km ? esc(s.distance_km) + ' km' : ''}</small></div>
      <div class="st-res">${res}</div></div>`;
  }).join('') || '<div class="empty" style="padding:20px 0">The organiser has not published stages for this event yet.</div>';
  tick();
}
function tick(){
  if (!lastData) return;
  const drift = (Date.now() - lastData._recv) / 1000;
  const run = progress.find(p => p.state === 'running');
  if (run && run.started) $('vElapsed').textContent = fmtClock(lastData.server_time + drift - run.started);
  const pos = lastData.position, pill = $('tLive');
  if (!pos) { pill.className = 'pill'; pill.innerHTML = '<span class="dot"></span>No signal yet'; return; }
  const age = Math.round(pos.seconds_ago + drift);
  pill.className = 'pill ' + (age <= 60 ? 'live' : 'stale');
  pill.innerHTML = `<span class="dot ${age <= 60 ? 'live' : ''}"></span>${age <= 60 ? 'Live' : 'Last seen ' + ago(age)}`;
}

// ── Map ─────────────────────────────────────────────────────────────────────
let map = null, carMarker = null, firstFix = true, stageLines = {}, stageFlags = [], mapsReady = false;
const STAGE_COL = { done:'#1E9E5A', dnf:'#D7263D', running:'#D9831E', next:'#1E6FD9', pending:'#9CA3AF' };
function mapsLoaded(){ mapsReady = true; if (current) ensureMap(); }
function ensureMap(){
  if (!mapsReady || map) return;
  const saved = store.get('rh_map_type') || 'hybrid';
  map = new google.maps.Map($('map'), {
    center:{lat:0.35, lng:32.58}, zoom:12, mapTypeId:saved,
    disableDefaultUI:true, zoomControl:true, scaleControl:true, gestureHandling:'greedy',
    zoomControlOptions:{position: google.maps.ControlPosition.RIGHT_BOTTOM}
  });
  setType(saved);
  map.addListener('dragstart', () => setFollow(false));
  if (stages.length) drawStages();
  api('route').then(drawTCs).catch(() => {});
}
function setType(t){
  if (map) map.setMapTypeId(t);
  store.set('rh_map_type', t);
  document.querySelectorAll('#mapTypes button').forEach(b => b.classList.toggle('on', b.dataset.t === t));
}
document.querySelectorAll('#mapTypes button').forEach(b => b.onclick = () => setType(b.dataset.t));
function setFollow(on){ follow = on; $('followBtn').classList.toggle('on', on); if (on) renderPosition(); }
$('followBtn').onclick = () => setFollow(!follow);
$('fitBtn').onclick = () => {
  const p = progress.find(x => x.state === 'running') || progress.find(x => x.state === 'next');
  const line = p && stageLines[p.key];
  if (line) { const b = new google.maps.LatLngBounds(); line.getPath().forEach(ll => b.extend(ll)); if (carMarker) b.extend(carMarker.getPosition()); setFollow(false); map.fitBounds(b, 60); }
  else toast('No route on the map for this stage yet');
};

function stagePath(s){
  try {
    if (s.route_waypoints) {
      if (s.route_waypoints.trim()[0] === '[') return JSON.parse(s.route_waypoints).map(c => ({lat:+c.lat, lng:+c.lng}));
      if (google.maps.geometry) return google.maps.geometry.encoding.decodePath(s.route_waypoints).map(ll => ({lat:ll.lat(), lng:ll.lng()}));
    }
  } catch (e) {}
  if (s.start_lat != null && s.end_lat != null) return [{lat:s.start_lat, lng:s.start_lng}, {lat:s.end_lat, lng:s.end_lng}];
  return null;
}
function flagIcon(colour, chequered){
  const svg = chequered
    ? `<svg xmlns="http://www.w3.org/2000/svg" width="30" height="38"><line x1="6" y1="36" x2="6" y2="3" stroke="#14161B" stroke-width="2.5"/><rect x="6" y="3" width="20" height="13" fill="#fff" stroke="#14161B"/><rect x="6" y="3" width="5" height="4.3" fill="#14161B"/><rect x="16" y="3" width="5" height="4.3" fill="#14161B"/><rect x="11" y="7.3" width="5" height="4.3" fill="#14161B"/><rect x="21" y="7.3" width="5" height="4.3" fill="#14161B"/><rect x="6" y="11.6" width="5" height="4.4" fill="#14161B"/><rect x="16" y="11.6" width="5" height="4.4" fill="#14161B"/></svg>`
    : `<svg xmlns="http://www.w3.org/2000/svg" width="30" height="38"><line x1="6" y1="36" x2="6" y2="3" stroke="#14161B" stroke-width="2.5"/><rect x="6" y="3" width="20" height="13" rx="2" fill="${colour}" stroke="#14161B"/></svg>`;
  return { url:'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg), scaledSize:new google.maps.Size(30,38), anchor:new google.maps.Point(6,36) };
}
function drawStages(){
  Object.values(stageLines).forEach(l => l.setMap(null)); stageLines = {};
  stages.forEach(s => {
    const path = stagePath(s); if (!path || path.length < 2) return;
    stageLines[s.key] = new google.maps.Polyline({ map, path, geodesic:true, strokeColor:'#9CA3AF', strokeOpacity:.9, strokeWeight:4, zIndex:1 });
  });
  drawStageStyles();
}
function drawStageStyles(){
  if (!map) return;
  stageFlags.forEach(m => m.setMap(null)); stageFlags = [];
  const st = Object.fromEntries(progress.map(p => [p.key, p.state]));
  stages.forEach(s => {
    const line = stageLines[s.key]; if (!line) return;
    const state = st[s.key] || 'pending', strong = state === 'running' || state === 'next';
    line.setOptions({ strokeColor: STAGE_COL[state], strokeWeight: strong ? 7 : 4, strokeOpacity: state === 'pending' ? .55 : .95, zIndex: strong ? 3 : 2 });
    if (strong) {
      const p = line.getPath();
      stageFlags.push(new google.maps.Marker({ map, position:p.getAt(0), icon:flagIcon(STAGE_COL[state], false), title:s.section_code + ' start', zIndex:5 }));
      stageFlags.push(new google.maps.Marker({ map, position:p.getAt(p.getLength()-1), icon:flagIcon('', true), title:s.section_code + ' finish', zIndex:5 }));
    }
  });
}
function drawTCs(tcs){
  (tcs || []).forEach(tc => {
    new google.maps.Marker({ map, position:{lat:+tc.lat, lng:+tc.lng}, title:(tc.tc_code || '') + ' ' + (tc.tc_name || ''), zIndex:4,
      icon:{ path:google.maps.SymbolPath.CIRCLE, scale:5, fillColor:'#fff', fillOpacity:1, strokeColor:'#14161B', strokeWeight:2 } });
  });
}
// ── Speedometer (0–200 km/h over a 270° dial), live from the GPS tracker ──
const G_MAX = 200;
(function buildTicks(){
  let h = '';
  for (let v = 0; v <= G_MAX; v += 20) {
    const a = (-135 + 270 * v / G_MAX) * Math.PI / 180, big = v % 40 === 0;
    const x1 = 80 + Math.sin(a) * 50, y1 = 80 - Math.cos(a) * 50, x2 = 80 + Math.sin(a) * (big ? 43 : 46), y2 = 80 - Math.cos(a) * (big ? 43 : 46);
    h += `<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="rgba(255,255,255,${big ? .8 : .4})" stroke-width="${big ? 2 : 1.2}"/>`;
    if (big) h += `<text x="${(80 + Math.sin(a) * 34).toFixed(1)}" y="${(83 - Math.cos(a) * 34).toFixed(1)}" text-anchor="middle" font-size="8" font-family="Inter,sans-serif" fill="rgba(255,255,255,.65)">${v}</text>`;
  }
  $('gTicks').innerHTML = h;
})();
function renderGauge(speed, note){
  const on = speed != null, v = on ? Math.max(0, Math.min(G_MAX, +speed)) : 0;
  $('gauge').classList.toggle('off', !on);
  $('gVal').textContent = on ? Math.round(speed) : '–';
  $('gNote').textContent = note || 'km/h';
  $('gNeedle').style.transform = `rotate(${-135 + 270 * v / G_MAX}deg)`;
  $('gArc').style.strokeDashoffset = 100 - 100 * v / G_MAX;
  $('gArc').style.stroke = v >= 150 ? '#D7263D' : v >= 100 ? '#F2A100' : '#D9831E';
}
renderGauge(null);
function renderPosition(){
  if (!lastData) return;
  const pos = lastData.position;
  const goodSpeed = pos && pos.speed != null && pos.seconds_ago <= 15 && !(pos.sats != null && pos.sats < 4);
  $('vSpeed').textContent = goodSpeed ? pos.speed : '–';
  // Only a fresh speed from a good GPS fix is shown: older than 15 s or fewer
  // than 4 satellites and the GPS speed is not reliable.
  if (!pos || pos.speed == null) renderGauge(null, 'km/h · no position yet');
  else if (pos.seconds_ago > 15) renderGauge(null, 'km/h · no signal ' + ago(pos.seconds_ago));
  else if (pos.sats != null && pos.sats < 4) renderGauge(null, 'km/h · weak GPS (' + pos.sats + ' sat)');
  else renderGauge(pos.speed, 'km/h · ' + (pos.seconds_ago <= 2 ? 'live' : pos.seconds_ago + 's ago'));
  if (!pos || !map) return;
  const ll = { lat:pos.lat, lng:pos.lng }, n = current.car_number;
  const icon = rallyCarMapIcon(n, pos.angle || 0, rallyCarColour(n), 112);
  if (!carMarker) { carMarker = new google.maps.Marker({ map, position:ll, icon, zIndex:20, title:'#' + n + ' — tap for location', cursor:'pointer' });
    carMarker.addListener('click', openInfo); }
  else { carMarker.setPosition(ll); carMarker.setIcon(icon); }
  if (firstFix) { map.setCenter(ll); map.setZoom(15); firstFix = false; }
  else if (follow) map.panTo(ll);
}

// ── Car location: coordinates and links to Google Maps ─────────────────────
const fix6 = v => (+v).toFixed(6);
const mapsUrl = (lat, lng) => 'https://www.google.com/maps/search/?api=1&query=' + fix6(lat) + ',' + fix6(lng);
const dirUrl  = (lat, lng) => 'https://www.google.com/maps/dir/?api=1&destination=' + fix6(lat) + ',' + fix6(lng) + '&travelmode=driving';
function copyCoords(){
  const pos = lastData && lastData.position; if (!pos) return;
  const t = fix6(pos.lat) + ', ' + fix6(pos.lng);
  (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(() => toast('Coordinates copied: ' + t))
    .catch(() => prompt('Coordinates:', t));
}
$('locCopy').onclick = copyCoords;
function renderLocation(){
  const pos = lastData && lastData.position;
  $('locBox').classList.toggle('hidden', !pos);
  if (!pos) return;
  $('locCoords').textContent = fix6(pos.lat) + ', ' + fix6(pos.lng);
  $('locOpen').href = mapsUrl(pos.lat, pos.lng);
  $('locDir').href  = dirUrl(pos.lat, pos.lng);
  const age = Math.round(pos.seconds_ago + (Date.now() - lastData._recv) / 1000);
  $('locAge').textContent = 'Position ' + ago(age);
  if (infoWin && infoWin.getMap()) infoWin.setContent(infoHtml());
}
let infoWin = null;
function infoHtml(){
  const pos = lastData.position, c = current;
  return `<div class="iw"><h4>#${esc(c.car_number)} ${esc(c.driver_name)}</h4>
    <div style="color:#6B7280;font-size:.8rem">${esc(c.vehicle_name || '')}</div>
    <div class="c">${fix6(pos.lat)}, ${fix6(pos.lng)}</div>
    <div class="loc-btns">
      <a class="btn primary" href="${mapsUrl(pos.lat, pos.lng)}" target="_blank" rel="noopener">&#128205; Open in Maps</a>
      <a class="btn blue" href="${dirUrl(pos.lat, pos.lng)}" target="_blank" rel="noopener">Directions</a>
    </div></div>`;
}
function openInfo(){
  if (!map || !carMarker || !lastData || !lastData.position) return;
  if (!infoWin) infoWin = new google.maps.InfoWindow();
  infoWin.setContent(infoHtml());
  infoWin.open({ map, anchor: carMarker });
}

// ── Team alert: car stopped on a stage (vibrate, beep, shake, notification) ──
// Phones only vibrate while this page is open on screen; iPhones never vibrate for
// web pages (they get the sound, the shaking card and the notification instead).
let alertsOn = store.get('rh_alerts') !== '0', ackedKey = null, repeatTimer = null, pulse = null, audioCtx = null;
function setAlertsBtn(){ $('alertsBtn').classList.toggle('on', alertsOn); }
setAlertsBtn();
$('alertsBtn').onclick = () => {
  if (alertsOn) { alertsOn = false; store.set('rh_alerts', '0'); setAlertsBtn(); stopAlarm(); pushOff(); toast('Alerts off'); }
  else { alertsOn = true; store.set('rh_alerts', '1'); setAlertsBtn(); armNow(); }
};

// ── Push alerts from the server: reach the phone even when it is locked ─────
// The page subscribes the phone (Web Push) for the cars the manager asks for;
// tools/push_worker.php sends the alert, sw-track.js shows it (vibrate + sound).
const pushOK = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
const pushCars = () => { try { return JSON.parse(store.get('rh_push_cars') || '[]'); } catch (e) { return []; } };
const savePushCars = l => store.set('rh_push_cars', JSON.stringify(l.slice(-10)));
const post = (q, body) => fetch('track.php?api=' + q, { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body) });
function b64uToBytes(s){ const b = atob(s.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - s.length % 4) % 4)); return Uint8Array.from(b, c => c.charCodeAt(0)); }
async function pushSubscription(create){
  const reg = await navigator.serviceWorker.ready;
  let sub = await reg.pushManager.getSubscription();
  if (!sub && create) {
    const k = await api('push_key');
    if (!k.key) throw new Error('nokey');
    sub = await reg.pushManager.subscribe({ userVisibleOnly:true, applicationServerKey:b64uToBytes(k.key) });
  }
  return sub;
}
async function pushOn(car){
  if (!pushOK()) return false;
  if (await Notification.requestPermission() !== 'granted') return false;
  const sub = await pushSubscription(true);
  const list = pushCars().filter(c => c !== String(car)); list.push(String(car)); savePushCars(list);
  const r = await post('push_sub', { sub:sub.toJSON(), cars:pushCars() });
  return r.ok;
}
async function pushSync(){                 // refresh the server's copy (keys can change)
  try {
    if (!pushOK() || Notification.permission !== 'granted' || !pushCars().length || !alertsOn) return;
    const sub = await pushSubscription(true);
    if (sub) post('push_sub', { sub:sub.toJSON(), cars:pushCars() });
  } catch (e) {}
}
async function pushOff(){
  try {
    savePushCars([]);
    if (!pushOK()) return;
    const sub = await pushSubscription(false);
    if (sub) { await post('push_unsub', { sub:sub.toJSON() }); await sub.unsubscribe(); }
  } catch (e) {}
}
function pushAck(key){
  if (!pushOK() || !pushCars().length) return;
  pushSubscription(false).then(sub => sub && post('push_ack', { sub:sub.toJSON(), key })).catch(() => {});
}

// ── "Tap to turn on alerts": Chrome needs one tap on the page before it may
// vibrate or play sound, so this appears whenever the app opens on a car.
let tapped = false;
addEventListener('pointerdown', () => { tapped = true; }, { capture:true });
const hasTapped = () => tapped || !!(navigator.userActivation && navigator.userActivation.hasBeenActive);
function maybeArm(){
  if (!current || !alertsOn) return;
  const car = String(current.car_number);
  let skip = false; try { skip = sessionStorage.getItem('rh_arm_later_' + car) === '1'; } catch (e) {}
  const needPush = pushOK() && Notification.permission !== 'denied' && !pushCars().includes(car) && !skip;
  if (hasTapped() && !needPush) return;
  const canPush = pushOK() && Notification.permission !== 'denied';
  const already = canPush && Notification.permission === 'granted' && pushCars().includes(car);
  $('armT').textContent = already || !canPush ? 'Tap to turn on alerts' : 'Turn on alerts for #' + car;
  $('armP').textContent = already
    ? 'Your phone needs one tap before this page can vibrate and beep. Alerts with the phone locked are already on.'
    : canPush ? 'Your phone will vibrate and ring if #' + car + ' stops on a stage — even when the phone is locked or in your pocket.'
              : 'Your phone will beep' + (isIOS ? '' : ' and vibrate') + ' if #' + car + ' stops on a stage while this page is open.'
                + (pushOK() ? ' (Notifications are blocked for this site; allow them in the browser settings for alerts with the phone locked.)' : '');
  $('armIOS').classList.toggle('hidden', !(isIOS && !standalone));
  $('armGo').textContent = already || !canPush ? 'Turn on' : 'Turn on alerts';
  $('arm').classList.remove('hidden');
}
async function armNow(){
  $('arm').classList.add('hidden');
  try { audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)(); audioCtx.resume(); } catch (e) {}
  try { if (navigator.vibrate) navigator.vibrate(120); } catch (e) {}
  if (!current) return;
  const car = String(current.car_number);
  if (pushOK() && Notification.permission !== 'denied') {
    try {
      const ok = await pushOn(car);
      toast(ok ? 'Alerts on for #' + car + ': your phone rings even when locked' : 'Alerts on while this page is open (notifications not allowed)');
    } catch (e) {
      toast(e.message === 'nokey' ? 'Alerts on while this page is open' : 'Alerts on while this page is open (could not reach the alert service)');
    }
  } else toast('Alerts on: keep this page open on screen');
}
$('armGo').onclick = armNow;
$('armLater').onclick = () => {
  $('arm').classList.add('hidden');
  try { audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)(); audioCtx.resume(); } catch (e) {}
  try { sessionStorage.setItem('rh_arm_later_' + current.car_number, '1'); } catch (e) {}
};
if (pushOK()) navigator.serviceWorker.addEventListener('message', e => {
  if (e.data && e.data.type === 'open-car' && e.data.car) openCar(e.data.car, true);
});
function beep(){
  try {
    audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
    const t = audioCtx.currentTime;
    [0, .25, .5].forEach(d => { const o = audioCtx.createOscillator(), g = audioCtx.createGain();
      o.connect(g); g.connect(audioCtx.destination); o.frequency.value = 880;
      g.gain.setValueAtTime(.0001, t + d); g.gain.exponentialRampToValueAtTime(.4, t + d + .02); g.gain.exponentialRampToValueAtTime(.0001, t + d + .2);
      o.start(t + d); o.stop(t + d + .22); });
  } catch (e) {}
}
function buzz(strong){
  try { if (navigator.vibrate) navigator.vibrate(strong ? [400, 150, 400, 150, 800] : [200, 100, 200]); } catch (e) {}
  document.body.classList.remove('rh-screen-shake'); void document.body.offsetWidth; document.body.classList.add('rh-screen-shake');
  setTimeout(() => document.body.classList.remove('rh-screen-shake'), 1000);
}
function notify(title, body){
  try {
    if (!('Notification' in window) || Notification.permission !== 'granted' || !document.hidden) return;
    if (current && pushCars().includes(String(current.car_number))) return;   // the server push covers it
    const opts = { body, icon:'assets/icons/track-192.png', tag:'rh-stop', renotify:true, vibrate:[400,150,400] };
    navigator.serviceWorker && navigator.serviceWorker.getRegistration('track.php').then(r => r ? r.showNotification(title, opts) : new Notification(title, opts));
  } catch (e) {}
}
function startPulse(){
  if (!map || !lastData || !lastData.position) return;
  const ll = { lat:lastData.position.lat, lng:lastData.position.lng };
  if (pulse) { pulse.setPosition(ll); return; }
  const svg = "<svg xmlns='http://www.w3.org/2000/svg' width='130' height='130'><circle cx='65' cy='65' r='16' fill='#F2C200' fill-opacity='.35' stroke='#F2C200' stroke-width='3'><animate attributeName='r' values='16;60' dur='1.2s' repeatCount='indefinite'/><animate attributeName='opacity' values='1;0' dur='1.2s' repeatCount='indefinite'/></circle><circle cx='65' cy='65' r='16' fill='none' stroke='#F2C200' stroke-width='3'><animate attributeName='r' values='16;60' dur='1.2s' begin='.6s' repeatCount='indefinite'/><animate attributeName='opacity' values='1;0' dur='1.2s' begin='.6s' repeatCount='indefinite'/></circle></svg>";
  pulse = new google.maps.Marker({ map, position:ll, clickable:false, optimized:false, zIndex:15,
    icon:{ url:'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg), scaledSize:new google.maps.Size(130,130), anchor:new google.maps.Point(65,65) } });
}
function stopAlarm(){ clearInterval(repeatTimer); repeatTimer = null; $('stopAlert').classList.remove('vibrate'); }
function handleStageAlert(d){
  const a = d.stage_alert, box = $('stopAlert');
  if (!a) { box.classList.add('hidden'); stopAlarm(); if (pulse) { pulse.setMap(null); pulse = null; } ackedKey = null; return; }
  const run = progress.find(p => p.state === 'running'), s = run ? stageOf(run.key) : {};
  const where = (s.section_code ? s.section_code + ' ' + (s.section_name || '') : 'the stage');
  const stopped = a.type === 'stopped';
  box.classList.remove('hidden'); box.classList.toggle('nosig', !stopped);
  $('saT').textContent = stopped ? 'Car stopped on stage' : 'No signal on stage';
  $('saS').textContent = stopped ? `#${current.car_number} has not moved for ${fmtClock(a.seconds)} on ${where}. Tap the car for its location.`
                                 : `No position from #${current.car_number} for ${fmtClock(a.seconds)} on ${where} (often a coverage black spot).`;
  if (stopped) startPulse();
  const key = current.car_number + ':' + a.type + ':' + (a.since || '');
  if (key === ackedKey || !alertsOn) { stopAlarm(); return; }
  if (!repeatTimer) {
    const fire = () => { buzz(stopped); if (stopped) beep();
      box.classList.remove('vibrate'); void box.offsetWidth; box.classList.add('vibrate'); };   // short shake burst, so "Seen" stays tappable
    fire(); notify(stopped ? '#' + current.car_number + ' stopped on stage' : '#' + current.car_number + ' no signal on stage', $('saS').textContent);
    repeatTimer = setInterval(fire, stopped ? 10000 : 30000);   // keep reminding until "Seen"
  }
  box.dataset.key = key;
}
$('saAck').onclick = () => { ackedKey = $('stopAlert').dataset.key; stopAlarm(); pushAck(ackedKey); };

// ── Installable app ────────────────────────────────────────────────────────
let installEvt = null;
const standalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
const isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.MSStream;
function showInstall(){ if (!standalone && store.get('rh_install_dismissed') !== '1') $('installBar').classList.remove('hidden'); }
window.addEventListener('beforeinstallprompt', e => { e.preventDefault(); installEvt = e; showInstall(); });
window.addEventListener('appinstalled', () => { $('installBar').classList.add('hidden'); toast('Rally Hub installed'); });
if (isIOS && !standalone) showInstall();
$('installClose').onclick = () => { $('installBar').classList.add('hidden'); store.set('rh_install_dismissed', '1'); };
$('installBtn').onclick = () => {
  if (installEvt) { installEvt.prompt(); installEvt.userChoice.finally(() => { installEvt = null; $('installBar').classList.add('hidden'); }); return; }
  const d = document.createElement('div'); d.className = 'ios-help';
  d.innerHTML = `<div class="box"><b style="font-size:1.1rem">Install on iPhone / iPad</b>
    <ol><li>Open this page in <b>Safari</b>.</li><li>Tap the <b>Share</b> button (square with an arrow).</li>
    <li>Choose <b>Add to Home Screen</b>, then <b>Add</b>.</li></ol>
    <button class="btn primary" style="width:100%">OK</button></div>`;
  d.onclick = () => d.remove(); document.body.appendChild(d);
};
if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw-track.js', { scope: 'track.php' }).then(pushSync).catch(() => {});

// ── Start ───────────────────────────────────────────────────────────────────
loadCars().then(() => { const c = new URLSearchParams(location.search).get('car'); if (c) openCar(c, false); });
setInterval(() => { if (!current) loadCars(); }, 30000);
</script>
<script async defer src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA&libraries=geometry&callback=mapsLoaded&loading=async"></script>
</body>
</html>
