<?php
/**
 * Public data for the Rally Hub fan app (Android / iPhone). JSON only, read-only.
 *
 *   GET ?a=events                      events for the app (newest first) and the featured one
 *   GET ?a=event&id=15                 one event: details, stages, sponsors
 *   GET ?a=results&id=15&cat=All       overall classification and each stage's times (cat: All, NRC, Prem, Div.1, Div.2, 2WD, CRC, X Cars)
 *
 * Start list: api/fan_start_list.php · latest starts and finishes: api/fan_live_feed.php · alerts: results_push.php?api=app_sub
 * Busy race day: answers are shared for a few seconds, so many phones cost about the same as one.
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache');

$a = (string)($_GET['a'] ?? '');
$id = (int)($_GET['id'] ?? 0);
$cat = (string)($_GET['cat'] ?? 'All');
if (!in_array($a, ['events', 'event', 'results'], true)) { http_response_code(400); echo '{"error":"unknown request"}'; exit; }

// Shared copy for a few seconds (results: 4 s, event: 30 s, events: 60 s)
$ttl = ['results' => 4, 'event' => 30, 'events' => 60][$a];
$dir = sys_get_temp_dir() . '/rh_fan_app_cache';
$file = $dir . '/' . md5($a . '|' . $id . '|' . $cat) . '.json';
$mt = @filemtime($file);
if ($mt && time() - $mt < $ttl && ($c = @file_get_contents($file)) !== false && $c !== '') { header('X-RH-Cache: HIT'); echo $c; exit; }

require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_fan_app_lib.php';

function fa_send(string $file, string $dir, array $out): void {
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $t = $file . '.' . getmypid(); if (@file_put_contents($t, $json) !== false) @rename($t, $file);
    echo $json;
}

try {
    $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $tz = new DateTimeZone('Africa/Kampala');
    $server = (new DateTime('now', $tz))->format('c');
    require_once __DIR__ . '/../rh_fan_hub_lib.php';
    $extras = fh_event_extras($pdo);   // code + what organisers typed in fan_app_admin.php

    if ($a === 'events') {
        $rows = $pdo->query("SELECT e.id, e.event_name, e.event_date, e.location, e.status FROM rally_events e
            WHERE e.event_date IS NOT NULL AND e.event_date > '2000-01-01'   -- undated events (drafts, duplicates) are left out
              AND EXISTS (SELECT 1 FROM rally_sections s WHERE s.event_id = e.id) ORDER BY e.event_date DESC, e.id DESC LIMIT 60")->fetchAll();
        $list = [];
        foreach ($rows as $ev) { if (!empty($extras[(int)$ev['id']]['hide'])) continue; $list[] = fa_event_card($ev, $extras); }
        // Featured: an event running now or coming next, else the latest one
        $featured = null;
        foreach ($list as $e) if (in_array($e['state'], ['live', 'today'], true)) { $featured = $e['id']; break; }
        if (!$featured) { $up = array_values(array_filter($list, fn($e) => $e['state'] === 'upcoming')); if ($up) $featured = end($up)['id']; }
        if (!$featured && $list) $featured = $list[0]['id'];
        fa_send($file, $dir, ['server' => $server, 'featured' => $featured, 'events' => $list]);
        exit;
    }

    $q = $pdo->prepare("SELECT id, event_name, event_date, location, status FROM rally_events WHERE id = ?"); $q->execute([$id]);
    $ev = $q->fetch();
    if (!$ev || !empty($extras[$id]['hide'])) { http_response_code(404); echo '{"error":"event not found"}'; exit; }

    if ($a === 'event') {
        $x = $extras[$id] ?? [];
        $q = $pdo->prepare("SELECT id, section_code, section_name, distance_km, day_number, COALESCE(status,'') AS status FROM rally_sections WHERE event_id = ?
            ORDER BY day_number, sort_order, CAST(SUBSTRING(section_code,3) AS UNSIGNED), section_code");
        $q->execute([$id]);
        $stages = array_map(fn($s) => ['id' => (int)$s['id'], 'code' => (string)$s['section_code'], 'name' => trim((string)$s['section_name']),
            'km' => (float)$s['distance_km'], 'day' => (int)($s['day_number'] ?: 1), 'cancelled' => $s['status'] === 'cancelled'], $q->fetchAll());
        $br = [];
        try { $q = $pdo->prepare("SELECT championship_name, venue, date_range FROM rally_branding WHERE event_id = ?"); $q->execute([$id]); $br = $q->fetch() ?: []; } catch (Throwable $e) {}
        $times = 0;
        try { $q = $pdo->prepare("SELECT COUNT(*) FROM section_times st JOIN rally_sections s ON s.id = st.section_id WHERE s.event_id = ?"); $q->execute([$id]); $times = (int)$q->fetchColumn(); } catch (Throwable $e) {}
        $card = fa_event_card($ev, $extras);
        fa_send($file, $dir, ['server' => $server, 'event' => $card + [
            'championship' => trim((string)($br['championship_name'] ?? '')) ?: 'Uganda National Rally Championship',
            'venue' => $x['venue'] ?? (trim((string)($br['venue'] ?? '')) ?: $card['venue']),
            'date_text' => $x['date_text'] ?? (trim((string)($br['date_range'] ?? '')) ?: $card['date_text']),
            'start' => $x['start'] ?? null,
            'tagline' => $x['tagline'] ?? null,
            'organiser' => $x['organiser'] ?? null,
            'about' => $x['about'] ?? null,
            'notice' => $x['notice'] ?? null,
            'map_query' => $x['map_query'] ?? ($card['venue'] !== '' ? $card['venue'] . ', Uganda' : null),
            'sponsors' => array_map(fn($s) => ['name' => $s[1], 'logo' => fa_sponsor_logo($s[0])], $x['sponsors'] ?? []),
            'results_url' => 'https://tracking.rally-hub.app/results_public.php?event_id=' . $id,
            'has_times' => $times > 0,
        ], 'stages' => $stages]);
        exit;
    }

    // results
    if (!in_array($cat, rh_result_categories(), true)) $cat = 'All';
    require_once __DIR__ . '/../auto_penalties_lib.php';
    rh_auto_run($pdo, $id);   // automatic penalties, when switched on (at most once a minute), as on the results page
    [$sections, $devices, $results] = rh_results_load($pdo, $id);
    $payload = fa_results_payload($sections, $devices, $results, $cat);
    $status = [];
    try { $status = fh_result_status($pdo, $ev, $cat === 'All' ? $payload : fa_results_payload($sections, $devices, $results, 'All')); }
    catch (Throwable $e) { error_log('[fan_app] result status: ' . $e->getMessage()); }
    fa_send($file, $dir, ['server' => $server, 'event_id' => $id, 'state' => fa_event_state($ev)] + $status + $payload);
} catch (Throwable $e) {
    error_log('[fan_app] ' . $e->getMessage());
    http_response_code(500);
    echo '{"error":"temporarily unavailable"}';
}
