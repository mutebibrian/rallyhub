<?php
/**
 * Loads a stage route from a KML file (Google Earth track or line) onto one or more stages:
 *   - each stage gets the route: start point, finish point and the line (route_waypoints),
 *     used by stage timing (trackers), the stage map and the team-manager page
 *   - the event map file kml/<event>.kml gets the route as one line (added, or replaced if it is
 *     already there under the same name); the old file is kept as kml/<event>.kml.bak-<date-time>
 *   - the stage distance is NOT changed: the official itinerary distance stays (a GPS track always
 *     measures a little longer). Add --set-distance to use the KML length instead.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/set_stage_route.php --event=14 --kml=kml/routes/14_yaobai_cement.kml --stages=SS1,SS3,SS5
 *        # shows what it would do, changes nothing
 *   php tools/set_stage_route.php --event=14 --kml=kml/routes/14_yaobai_cement.kml --stages=SS1,SS3,SS5 --apply
 * Options:
 *   --name="SS1 / SS3 / SS5 Yaobai Cement"   name of the line on the event map (default: the stage codes + KML name)
 *   --set-distance                             set the stages' distance to the KML length
 *   --placemark="walts auto"                   use the line with this name (default: the longest line in the file)
 *   --start=LAT,LNG  --finish=LAT,LNG          exact start / finish boards: the route is cut at the nearest
 *                                              points and starts / ends exactly there
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$opt = getopt('', ['event:', 'kml:', 'stages:', 'name:', 'apply', 'set-distance', 'placemark:', 'start:', 'finish:']);
$APPLY = isset($opt['apply']);
$eid = (int)($opt['event'] ?? 0);
$file = (string)($opt['kml'] ?? '');
$codes = array_values(array_filter(array_map(fn($s) => strtoupper(trim($s)), explode(',', (string)($opt['stages'] ?? '')))));
if (!$eid || $file === '' || !$codes) { fwrite(STDERR, "Usage: php tools/set_stage_route.php --event=ID --kml=FILE --stages=SS1,SS3 [--apply]\n"); exit(1); }
if (!is_file($file) && is_file(__DIR__ . '/../' . $file)) $file = __DIR__ . '/../' . $file;
if (!is_readable($file)) { fwrite(STDERR, "Cannot read $file\n"); exit(1); }

// ── Route points from the KML: gx:Track (lon lat alt) or LineString coordinates (lon,lat,alt) ──
$xml = @simplexml_load_file($file);
if (!$xml) { fwrite(STDERR, "Not a valid KML file: $file\n"); exit(1); }
$pts = []; $kmlName = ''; $want = strtolower(trim((string)($opt['placemark'] ?? '')));
foreach ($xml->xpath('//*[local-name()="Placemark"]') as $pm) {
    $nm = $pm->xpath('*[local-name()="name"]'); $nm = $nm ? trim((string)$nm[0]) : '';
    if ($want !== '' && strtolower($nm) !== $want) continue;
    $c = [];
    foreach ($pm->xpath('.//*[local-name()="Track"]/*[local-name()="coord"]') as $g) {
        $p = preg_split('/\s+/', trim((string)$g)); if (count($p) >= 2) $c[] = [(float)$p[1], (float)$p[0]];
    }
    if (!$c) foreach ($pm->xpath('.//*[local-name()="LineString"]/*[local-name()="coordinates"]') as $ls)
        foreach (preg_split('/\s+/', trim((string)$ls)) as $t) { $p = explode(',', $t); if (count($p) >= 2) $c[] = [(float)$p[1], (float)$p[0]]; }
    if (count($c) > count($pts)) { $pts = $c; $n = $pm->xpath('*[local-name()="name"]'); $kmlName = $n ? trim((string)$n[0]) : ''; }   // the longest line in the file
}
if (count($pts) < 2) { fwrite(STDERR, "No route line" . ($want !== '' ? " named \"{$opt['placemark']}\"" : '') . " found in $file\n"); exit(1); }
$hv = function ($a, $b) { $R = 6371; $x = deg2rad($b[0] - $a[0]); $y = deg2rad($b[1] - $a[1]);
    $z = sin($x / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($y / 2) ** 2; return 2 * $R * asin(min(1, sqrt($z))); };
// Exact start / finish boards: cut the line at the nearest points (the finish is looked for after the start)
$ll = function ($v, $what) { $p = array_map('trim', explode(',', (string)$v));
    if (count($p) !== 2 || !is_numeric($p[0]) || !is_numeric($p[1]) || abs((float)$p[0]) > 90 || abs((float)$p[1]) > 180) { fwrite(STDERR, "--$what must be LAT,LNG\n"); exit(1); }
    return [(float)$p[0], (float)$p[1]]; };
$near = function ($pt, $from) use (&$pts, $hv) { $bi = $from; $bd = INF;
    for ($i = $from; $i < count($pts); $i++) { $d = $hv($pt, $pts[$i]); if ($d <= $bd) { $bd = $d; $bi = $i; } }   // <= : the later point wins a tie (loops)
    return [$bi, $bd]; };
foreach (['start', 'finish'] as $w) if (isset($opt[$w])) {
    $b = $ll($opt[$w], $w);
    [$i, $d] = $near($b, 0);
    if ($w === 'start') { $pts = array_merge([$b], array_slice($pts, $i + ($d < 0.005 ? 1 : 0))); }
    else { [$i, $d] = $near($b, 1); $pts = array_merge(array_slice($pts, 0, $i + ($d < 0.005 ? 0 : 1)), [$b]); }
    printf("  %s board %.6f,%.6f: route cut at the nearest point, %d m away%s\n", $w, $b[0], $b[1], round($d * 1000), $d > 0.2 ? '  (WARNING: far from the line, check the position)' : '');
}
$km = 0; $jump = 0; for ($i = 1; $i < count($pts); $i++) { $d = $hv($pts[$i - 1], $pts[$i]); $km += $d; $jump = max($jump, $d); }
[$sLat, $sLng] = $pts[0]; [$eLat, $eLng] = $pts[count($pts) - 1];
printf("%s\nKML \"%s\": %d points, %.2f km, start %.6f,%.6f, finish %.6f,%.6f%s\n", $APPLY ? '=== APPLYING ===' : '=== DRY RUN: nothing is changed. Add --apply ===',
    $kmlName, count($pts), $km, $sLat, $sLng, $eLat, $eLng, $jump > 0.5 ? sprintf("  (WARNING: a gap of %.1f km in the line)", $jump) : '');

$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id = ?"); $ev->execute([$eid]); $evName = $ev->fetchColumn();
if (!$evName) { fwrite(STDERR, "No event $eid\n"); exit(1); }
echo "Event $eid: $evName\n";

// ── Stages ──
$cols = []; foreach ($pdo->query("SHOW COLUMNS FROM rally_sections") as $c) $cols[$c['Field']] = strtolower($c['Type']);
foreach (['start_lat', 'start_lng', 'end_lat', 'end_lng'] as $c) if (!isset($cols[$c])) { fwrite(STDERR, "rally_sections has no $c column\n"); exit(1); }
$wp = json_encode(array_map(fn($p) => ['lat' => round($p[0], 6), 'lng' => round($p[1], 6)], $pts));
if (isset($cols['route_waypoints']) && $cols['route_waypoints'] === 'text' && strlen($wp) > 65000) {
    echo "~ route column is TEXT (64 KB), the route needs " . round(strlen($wp) / 1024) . " KB: widened to MEDIUMTEXT\n";
    if ($APPLY) $pdo->exec("ALTER TABLE rally_sections MODIFY route_waypoints MEDIUMTEXT NULL");
} elseif (!isset($cols['route_waypoints'])) {
    echo "+ route column added (MEDIUMTEXT)\n";
    if ($APPLY) $pdo->exec("ALTER TABLE rally_sections ADD COLUMN route_waypoints MEDIUMTEXT NULL");
}
$q = $pdo->prepare("SELECT id, section_code, section_name, distance_km, start_lat, start_lng FROM rally_sections WHERE event_id = ? AND section_code = ?");
$names = [];
foreach ($codes as $code) {
    $q->execute([$eid, $code]); $s = $q->fetch();
    if (!$s) { echo "! $code: no such stage in event $eid — skipped\n"; continue; }
    $names[] = $s['section_code'];
    $had = $s['start_lat'] !== null && (float)$s['start_lat'] != 0.0;
    printf("~ %s %s: route %s, start/finish set%s\n", $s['section_code'], $s['section_name'], $had ? 'replaced' : 'added',
        isset($opt['set-distance']) ? sprintf(", distance %.2f -> %.2f km", $s['distance_km'], $km) : sprintf(", distance stays %.2f km (official)", $s['distance_km']));
    if ($APPLY) {
        $set = "start_lat = ?, start_lng = ?, end_lat = ?, end_lng = ?, route_waypoints = ?"; $args = [$sLat, $sLng, $eLat, $eLng, $wp];
        if (isset($opt['set-distance'])) { $set .= ", distance_km = ?"; $args[] = round($km, 2); }
        $args[] = $s['id'];
        $pdo->prepare("UPDATE rally_sections SET $set WHERE id = ?")->execute($args);
    }
}
if (!$names) { echo "No stage updated.\n"; exit(1); }

// ── Event map: kml/<event>.kml, one line for these stages ──
$label = (string)($opt['name'] ?? (implode(' / ', $names) . ($kmlName !== '' ? ' ' . preg_replace('/\s*\d+\s*$/', '', $kmlName) : '')));
$evFile = __DIR__ . '/../kml/' . $eid . '.kml';
$doc = new DOMDocument('1.0', 'UTF-8'); $doc->preserveWhiteSpace = false; $doc->formatOutput = true;
$NS = 'http://www.opengis.net/kml/2.2';
if (is_file($evFile) && @$doc->load($evFile)) {
    $d = $doc->getElementsByTagNameNS('*', 'Document')->item(0) ?: $doc->documentElement;
} else {
    $doc->loadXML('<?xml version="1.0" encoding="UTF-8"?><kml xmlns="' . $NS . '"><Document><name></name></Document></kml>');
    $d = $doc->getElementsByTagName('Document')->item(0);
    $d->getElementsByTagName('name')->item(0)->nodeValue = htmlspecialchars($evName, ENT_XML1);
}
// Replace this line, and any older route line drawn for one of these stages
// (e.g. "SS1 Yaobai Cement 1"), so the map does not show two routes. Points are kept.
$replaced = 0; $oldLines = [];
$codeRe = '/^(' . implode('|', array_map(fn($c) => preg_quote($c, '/'), $names)) . ')(?![0-9])/i';
foreach (iterator_to_array($doc->getElementsByTagNameNS('*', 'Placemark')) as $pm) {
    $nm = '';
    foreach ($pm->childNodes as $ch) if ($ch->localName === 'name') { $nm = trim($ch->textContent); break; }
    $isLine = $pm->getElementsByTagNameNS('*', 'LineString')->length > 0;
    if ($nm === $label || ($isLine && preg_match($codeRe, $nm))) {
        if ($nm !== $label) $oldLines[] = $nm;
        $pm->parentNode->removeChild($pm); $replaced++;
    }
}
foreach ($oldLines as $o) echo "- event map kml/$eid.kml: older line \"$o\" removed\n";
$pm = $doc->createElementNS($NS, 'Placemark');
$pm->appendChild($doc->createElementNS($NS, 'name', htmlspecialchars($label, ENT_XML1)));
$pm->appendChild($doc->createElementNS($NS, 'description', htmlspecialchars('Stage route from ' . basename($file) . ', ' . round($km, 2) . ' km (GPS)', ENT_XML1)));
$ls = $doc->createElementNS($NS, 'LineString');
$ls->appendChild($doc->createElementNS($NS, 'tessellate', '1'));
$ls->appendChild($doc->createElementNS($NS, 'coordinates', implode(' ', array_map(fn($p) => round($p[1], 6) . ',' . round($p[0], 6) . ',0', $pts))));
$pm->appendChild($ls);
$d->appendChild($pm);
echo ($replaced ? '~' : '+') . " event map kml/$eid.kml: line \"$label\" " . ($replaced ? 'replaced' : 'added') . (is_file($evFile) ? '' : ' (new file)') . "\n";
if ($APPLY) {
    if (is_file($evFile)) copy($evFile, $evFile . '.bak-' . date('Ymd_His'));
    if (!is_dir(dirname($evFile))) mkdir(dirname($evFile), 0755, true);
    $doc->save($evFile);
    @chmod($evFile, 0644);
}
echo $APPLY ? "Done. Open the dashboard and pick the event to see the route.\n" : "Dry run only. Run again with --apply.\n";
