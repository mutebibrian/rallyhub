<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once 'config/database.php';
require_once __DIR__ . '/vendor/autoload.php';
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

$sid = intval($_GET['section_id'] ?? 0);
if (!$sid) die('Missing section_id');

$s = $pdo->prepare("SELECT s.*, e.event_name FROM rally_sections s LEFT JOIN rally_events e ON s.event_id=e.id WHERE s.id=?");
$s->execute([$sid]);
$sec = $s->fetch(PDO::FETCH_ASSOC);
if (!$sec) die('Section not found');

$w = $pdo->prepare("SELECT entry_number,cumulative_distance,partial_distance,tulip_type,instruction,note,notes,cap_heading,gps_lat,gps_lng,hazard_icons FROM roadbook_entries WHERE section_id=? ORDER BY entry_number");
$w->execute([$sid]);
$waypoints = $w->fetchAll(PDO::FETCH_ASSOC);
if (!$waypoints) die('No roadbook entries. Build the roadbook first.');

function get_icon_map() {
    static $m = null;
    if ($m !== null) return $m;
    $m = [];
    $t = ['T1'=>'jump.svg','T2'=>'crest.svg','T3'=>'dip.svg','T4'=>'water.svg','T5'=>'ruts.svg','T6'=>'bumpy.svg','T7'=>'rough.svg','T8'=>'rocks.svg','T9'=>'sand.svg','T10'=>'mud.svg','T11'=>'grass.svg','T12'=>'dir_straight.svg','T13'=>'dir_left.svg','T14'=>'dir_right.svg','T15'=>'curve_easy.svg','T16'=>'curve_medium.svg','T17'=>'curve_tight.svg','T18'=>'t_left.svg','T19'=>'t_right.svg','T20'=>'y_junction.svg','T21'=>'x_junction.svg','T22'=>'narrow.svg','T23'=>'drop.svg'];
    foreach ($t as $k=>$v) $m[$k] = 'terrain/'.$v;
    $sg = ['A1'=>'warn_generic.svg','A2'=>'warn_curve_right.svg','A3'=>'warn_curve_left.svg','A4'=>'warn_bumpy.svg','A5'=>'warn_bump.svg','A6'=>'warn_dip.svg','A7'=>'warn_narrow_left.svg','A8'=>'warn_narrow_right.svg','A9'=>'warn_steep_down.svg','A10'=>'warn_steep_up.svg','A11'=>'warn_slippery.svg','A12'=>'warn_rocks.svg','A13'=>'warn_pedestrian.svg','A14'=>'warn_children.svg','A15'=>'warn_animals.svg','A16'=>'warn_roadworks.svg','A17'=>'warn_rail_crossing.svg','A18'=>'warn_bridge.svg','A19'=>'warn_wind.svg','A20'=>'warn_twoway.svg'];
    foreach ($sg as $k=>$v) $m[$k] = 'signs/'.$v;
    $d = ['D0'=>'warn.svg','D1'=>'dng1.svg','D2'=>'dng2.svg','D3'=>'dng3.svg','D4'=>'stop.svg','D5'=>'arrow_left.svg','D6'=>'arrow_right.svg'];
    foreach ($d as $k=>$v) $m[$k] = 'danger/'.$v;
    $c = ['C1'=>'mand_straight.svg','C2'=>'mand_right.svg','C3'=>'mand_left.svg','C4'=>'mand_roundabout.svg','C5'=>'mand_pedestrian.svg','C6'=>'prohibit_all.svg','C7'=>'prohibit_noentry.svg','C8'=>'prohibit_noovertake.svg','C9'=>'prohibit_nopark.svg','C10'=>'prohibit_nostop.svg'];
    foreach ($c as $k=>$v) $m[$k] = 'control/'.$v;
    $l = ['L1'=>'village_left.svg','L2'=>'take_straight.svg','L3'=>'fuel.svg','L4'=>'medical.svg','L5'=>'radio.svg','L6'=>'spectators.svg','L7'=>'tree.svg','L8'=>'house.svg','L9'=>'bridge.svg','L10'=>'water.svg','L11'=>'windmill.svg','L12'=>'railway.svg'];
    foreach ($l as $k=>$v) $m[$k] = 'landmarks/'.$v;
    foreach ([5,10,15,20,25,30,35,40,45,50,55,60,65,70,75,80,85,90,95,100,110,120,125,130,135,140,145,150,155,160,165,170,175,180] as $n) $m['S'.$n] = 'speed/spd'.$n.'.svg';
    $m['S0'] = 'speed/nospeed.svg';
    foreach (['25m','50m','75m','100m','125m','150m','175m','200m','225m','250m','275m','300m','325m','350m','375m','400m','500m','1km','2km','3km','4km','5km','10km'] as $dd) $m['D'.$dd] = 'distance/'.$dd.'.svg';
    for ($deg=0;$deg<360;$deg+=15) $m['CAP'.$deg] = 'cap/cap'.str_pad($deg,3,'0',STR_PAD_LEFT).'.svg';
    return $m;
}

function render_hazard_html($hazards, $size = 20) {
    if (empty($hazards)) return '';
    $map = get_icon_map();
    $base = '/var/www/html/roadbook_icons/';
    $out = '<div style="text-align:center;">';
    $n = 0;
    foreach ($hazards as $code) {
        $code = strtoupper(trim((string)$code));
        $rel = $map[$code] ?? null;
        if (!$rel) continue;
        $abs = $base . $rel;
        if (!is_file($abs)) continue;
        $out .= '<img src="'.$abs.'" width="'.$size.'" height="'.$size.'" style="margin:1px;vertical-align:middle;">';
        $n++;
    }
    $out .= '</div>';
    return $n ? $out : '';
}

function render_tulip_svg($tulip, $cap, $distNext, $num, $size = 120, $hazardLevel = 'none') {
    $w = $size; $h = $size;
    $cx = $w / 2;
    $dotY = $h - 22;
    $t = strtolower($tulip ?: 'straight');

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '">';
    $svg .= '<rect width="' . $w . '" height="' . $h . '" fill="#d0d0d0"/>';

    // ── COMPASS STRIP at top ──
    if ($cap !== null) {
        $compassY = 12;
        $svg .= '<line x1="10" y1="' . $compassY . '" x2="' . ($w - 10) . '" y2="' . $compassY . '" stroke="#000" stroke-width="0.8"/>';
        // Tick marks for N/E/S/W
        $svg .= '<line x1="' . $cx . '" y1="' . ($compassY - 3) . '" x2="' . $cx . '" y2="' . ($compassY + 3) . '" stroke="#000" stroke-width="0.8"/>';
        // Arrow pointing to CAP direction (rotate around center)
        $capRad = deg2rad($cap - 90);
        $needleLen = 14;
        $needleX = $cx + $needleLen * cos($capRad);
        $needleY = $compassY + $needleLen * sin($capRad);
        $svg .= '<line x1="' . $cx . '" y1="' . $compassY . '" x2="' . $needleX . '" y2="' . $needleY . '" stroke="#c81e1e" stroke-width="2.5" stroke-linecap="round"/>';
        // Arrowhead on needle
        $perpAngle = $capRad + M_PI/2;
        $svg .= '<polygon points="' . $needleX . ',' . $needleY . ' ' .
                ($needleX - 4*cos($capRad) + 3*cos($perpAngle)) . ',' . ($needleY - 4*sin($capRad) + 3*sin($perpAngle)) . ' ' .
                ($needleX - 4*cos($capRad) - 3*cos($perpAngle)) . ',' . ($needleY - 4*sin($capRad) - 3*sin($perpAngle)) . '" fill="#c81e1e"/>';
        // CAP text
        $svg .= '<text x="' . ($w - 4) . '" y="' . ($compassY + 3) . '" text-anchor="end" font-family="Helvetica" font-size="7" font-weight="bold">CAP ' . $cap . '°</text>';
    }

    // ── DANGER BARS (!!! marks) at top-right ──
    if ($hazardLevel === 'danger' || $hazardLevel === 'extreme') {
        $bars = $hazardLevel === 'extreme' ? 3 : 2;
        for ($i = 0; $i < $bars; $i++) {
            $barX = $w - 12 - $i * 6;
            $svg .= '<rect x="' . $barX . '" y="22" width="4" height="14" fill="#c81e1e"/>';
        }
    } elseif ($hazardLevel === 'caution') {
        $svg .= '<text x="' . ($w - 6) . '" y="34" text-anchor="end" font-family="Helvetica" font-size="12" font-weight="bold" fill="#c81e1e">!</text>';
    }

    // ── START ──
    if ($t === 'start') {
        $r = 26;
        $svg .= '<circle cx="' . $cx . '" cy="' . ($h/2) . '" r="' . $r . '" fill="#c81e1e"/>';
        $d = 12;
        $svg .= '<polygon points="' . $cx . ',' . ($h/2 - $d) . ' ' . ($cx + $d) . ',' . ($h/2) . ' ' . $cx . ',' . ($h/2 + $d) . ' ' . ($cx - $d) . ',' . ($h/2) . '" fill="#000"/>';
        $svg .= '<line x1="' . ($cx - 18) . '" y1="' . ($h/2 - 18) . '" x2="' . ($cx + 18) . '" y2="' . ($h/2 + 18) . '" stroke="#000" stroke-width="2"/>';
        $svg .= '<line x1="' . $cx . '" y1="' . ($h/2 - $r - 6) . '" x2="' . $cx . '" y2="' . ($h/2 - $r) . '" stroke="#000" stroke-width="3"/>';
        return $svg . render_cell_footer($w, $h, $num, $distNext) . '</svg>';
    }

    // ── FINISH ──
    if ($t === 'finish') {
        $fx = $cx - 22; $fy = $h/2 - 16; $cs = 8;
        for ($r = 0; $r < 4; $r++) for ($cc = 0; $cc < 6; $cc++) {
            $f = (($r + $cc) % 2 === 0) ? '#000' : '#fff';
            $svg .= '<rect x="' . ($fx + $cc*$cs) . '" y="' . ($fy + $r*$cs) . '" width="' . $cs . '" height="' . $cs . '" fill="' . $f . '"/>';
        }
        $svg .= '<rect x="' . $fx . '" y="' . $fy . '" width="48" height="32" fill="none" stroke="#000" stroke-width="1.5"/>';
        return $svg . render_cell_footer($w, $h, $num, $distNext) . '</svg>';
    }

    // ── TC / STOP ──
    if ($t === 'tc' || $t === 'stop') {
        $r = 22;
        $svg .= '<polygon points="' . ($cx-$r*0.9) . ',' . ($h/2-$r) . ' ' . ($cx+$r*0.9) . ',' . ($h/2-$r) . ' ' . ($cx+$r) . ',' . ($h/2) . ' ' . ($cx+$r*0.9) . ',' . ($h/2+$r) . ' ' . ($cx-$r*0.9) . ',' . ($h/2+$r) . ' ' . ($cx-$r) . ',' . ($h/2) . '" fill="#c81e1e" stroke="#fff" stroke-width="2"/>';
        $svg .= '<text x="' . $cx . '" y="' . ($h/2 + 6) . '" text-anchor="middle" font-family="Helvetica" font-weight="bold" font-size="15" fill="#fff">STOP</text>';
        return $svg . render_cell_footer($w, $h, $num, $distNext) . '</svg>';
    }

    // ── Regular turns ──
    $angleMap = [
        'straight'=>0, 'slight_left'=>-20, 'slight_right'=>20,
        'easy_left'=>-45, 'easy_right'=>45,
        'medium_left'=>-80, 'medium_right'=>80,
        'tight_left'=>-120, 'tight_right'=>120,
        'hairpin_left'=>-165, 'hairpin_right'=>165,
        't_left'=>-90, 't_right'=>90, 't_straight'=>0,
        'crossroads_left'=>-90, 'crossroads_right'=>90, 'crossroads_straight'=>0,
        'roundabout_left'=>-180, 'roundabout_right'=>180,
        'keep_left'=>-25, 'keep_right'=>25,
    ];
    $angle = $angleMap[$t] ?? 0;
    $angleRad = deg2rad($angle);

    $riseLen = 40;
    $midY = $dotY - $riseLen;
    $curveLen = 40;
    $endX = $cx + $curveLen * sin($angleRad);
    $endY = $midY - $curveLen * cos($angleRad);

    // Draw incoming line from dot up
    $svg .= '<line x1="' . $cx . '" y1="' . $dotY . '" x2="' . $cx . '" y2="' . $midY . '" stroke="#000" stroke-width="5" stroke-linecap="round"/>';

    // Side branch stub (for t-junction / crossroads / y-fork)
    $branchMap = [
        't_left'  => 'left',
        't_right' => 'right',
        'crossroads_left'  => 'left',
        'crossroads_right' => 'right',
        'crossroads_straight' => 'both',
    ];
    if (isset($branchMap[$t])) {
        $b = $branchMap[$t];
        $branchY = $dotY - 22;
        $branchLen = 22;
        if ($b === 'left' || $b === 'both') {
            $svg .= '<line x1="' . $cx . '" y1="' . $branchY . '" x2="' . ($cx - $branchLen) . '" y2="' . $branchY . '" stroke="#000" stroke-width="3" stroke-dasharray="4,3"/>';
        }
        if ($b === 'right' || $b === 'both') {
            $svg .= '<line x1="' . $cx . '" y1="' . $branchY . '" x2="' . ($cx + $branchLen) . '" y2="' . $branchY . '" stroke="#000" stroke-width="3" stroke-dasharray="4,3"/>';
        }
    }

    // Outgoing arrow
    if (abs($angle) < 5) {
        // straight — extend the incoming line
        $svg .= '<line x1="' . $cx . '" y1="' . $midY . '" x2="' . $cx . '" y2="' . ($midY - 34) . '" stroke="#000" stroke-width="5" stroke-linecap="round"/>';
        $arrowX = $cx;
        $arrowY = $midY - 34;
        $svg .= '<polygon points="' . $arrowX . ',' . ($arrowY - 12) . ' ' . ($arrowX + 8) . ',' . ($arrowY + 6) . ' ' . ($arrowX - 8) . ',' . ($arrowY + 6) . '" fill="#000"/>';
    } else {
        // Bezier curve
        $cp1x = $cx;
        $cp1y = $midY - $curveLen * 0.5;
        $cp2x = $cx + ($endX - $cx) * 0.35;
        $cp2y = $midY - $curveLen * 0.5;

        // Hairpin: almost full reversal
        if (abs($angle) >= 150) {
            $svg .= '<path d="M ' . $cx . ' ' . $midY .
                    ' C ' . ($cx + 25 * sin($angleRad) + 20) . ' ' . ($midY - 25) . ', ' .
                    ($endX - 15 * sin($angleRad)) . ' ' . ($endY - 15) . ', ' .
                    $endX . ' ' . $endY .
                    '" stroke="#000" stroke-width="5" fill="none" stroke-linecap="round"/>';
        } else {
            $svg .= '<path d="M ' . $cx . ' ' . $midY .
                    ' C ' . $cp1x . ' ' . $cp1y . ', ' .
                    $cp2x . ' ' . $cp2y . ', ' .
                    $endX . ' ' . $endY .
                    '" stroke="#000" stroke-width="5" fill="none" stroke-linecap="round"/>';
        }
        // Arrowhead
        $tipX = $endX + 10 * sin($angleRad);
        $tipY = $endY - 10 * cos($angleRad);
        $perpX = cos($angleRad);
        $perpY = sin($angleRad);
        $svg .= '<polygon points="' . $tipX . ',' . $tipY . ' ' .
                ($endX + 7 * $perpX) . ',' . ($endY + 7 * $perpY) . ' ' .
                ($endX - 7 * $perpX) . ',' . ($endY - 7 * $perpY) . '" fill="#000"/>';
    }

    // Junction dot
    $svg .= '<circle cx="' . $cx . '" cy="' . $dotY . '" r="6.5" fill="#000"/>';

    return $svg . render_cell_footer($w, $h, $num, $distNext) . '</svg>';
}

function render_cell_footer($w, $h, $num, $distNext) {
    $out = '';
    // Waypoint number box
    if ($num !== null) {
        $out .= '<rect x="2" y="' . ($h - 18) . '" width="22" height="16" fill="#fff" stroke="#000" stroke-width="1"/>';
        $out .= '<text x="13" y="' . ($h - 6) . '" text-anchor="middle" font-family="Helvetica" font-weight="bold" font-size="11">' . $num . '</text>';
    }
    // Distance box
    if ($distNext !== null) {
        $out .= '<rect x="' . ($w - 32) . '" y="' . ($h - 18) . '" width="30" height="16" fill="#fff" stroke="#000" stroke-width="1"/>';
        $out .= '<text x="' . ($w - 17) . '" y="' . ($h - 6) . '" text-anchor="middle" font-family="Helvetica" font-size="10" font-weight="bold">' . number_format($distNext, 2) . '</text>';
    }
    return $out;
}



function decode_hazards($raw) {
    if (!$raw) return [];
    $a = json_decode($raw, true);
    return is_array($a) ? $a : [];
}

$eventName   = htmlspecialchars($sec['event_name'] ?? 'RALLY');
$sectionName = htmlspecialchars($sec['section_name'] ?? '');
$sectionCode = htmlspecialchars($sec['section_code'] ?? '');
$distanceKm  = number_format((float)$sec['distance_km'], 2);
$dayNumber   = (int)($sec['day_number'] ?? 1);
$sectionRef  = htmlspecialchars($sec['section_ref'] ?? $sectionCode);
$fromTc      = htmlspecialchars($sec['from_tc'] ?? '—');
$toTc        = htmlspecialchars($sec['to_tc'] ?? '—');
$timeAllowed = htmlspecialchars($sec['time_allowed_hr'] ?? '—');

$wpPerPage = 6;
$totalWp = count($waypoints);
$pages = max(1, ceil($totalWp / $wpPerPage));

$html = '';
for ($p = 0; $p < $pages; $p++) {
    $chunk = array_slice($waypoints, $p * $wpPerPage, $wpPerPage);
    if ($p > 0) $html .= '<pagebreak />';
    $html .= '<div class="page">';
    $html .= '<table class="hdr" cellpadding="0" cellspacing="0" width="100%">';
    $html .= '<tr><td class="hdr-day" width="18mm">DAY '.$dayNumber.'</td>';
    $html .= '<td class="hdr-rally">'.$eventName.'</td>';
    $html .= '<td class="hdr-ref" width="25mm">'.$sectionRef.'</td></tr>';
    $html .= '<tr><td class="hdr-lbl">From TC</td><td class="hdr-val">'.$fromTc.'</td>';
    $html .= '<td class="hdr-kv"><b>Distance (km):</b> '.$distanceKm.'</td></tr>';
    $html .= '<tr><td class="hdr-lbl">To TC</td><td class="hdr-val">'.$toTc.'</td>';
    $html .= '<td class="hdr-kv"><b>Time allowed:</b> '.$timeAllowed.'</td></tr>';
    $html .= '<tr><td class="hdr-comp" colspan="3">COMPETITIVE SECTION: <b>'.$sectionName.' '.$sectionCode.'</b></td></tr>';
    $html .= '</table>';
    $html .= '<table class="rb" cellpadding="0" cellspacing="0" width="100%">';
    $html .= '<thead><tr>';
    $html .= '<th class="col-dist">Distance<br><span class="small">Total</span></th>';
    $html .= '<th class="col-part">Partial</th>';
    $html .= '<th class="col-dir">Direction</th>';
    $html .= '<th class="col-info">Information</th>';
    $html .= '<th class="col-togo">Distance<br><span class="small">to go</span></th>';
    $html .= '</tr></thead><tbody>';

    foreach ($chunk as $w) {
        $num = (int)$w['entry_number'];
        $distTot = (float)$w['cumulative_distance'];
        $distPart = (float)$w['partial_distance'];
        $tulip = $w['tulip_type'] ?: 'straight';
        $cap = is_numeric($w['cap_heading']) ? (int)$w['cap_heading'] : null;
        $hazards = decode_hazards($w['hazard_icons']);
        $info = trim((string)($w['note'] ?? ''));
        if ($info === '') $info = trim((string)($w['notes'] ?? ''));
        if ($info === '') $info = trim((string)($w['instruction'] ?? ''));
        
        // Prepend special markers
        $markers = [
            'start'  => 'START',
            'finish' => 'FF (Flying Finish)',
            'tc'     => 'STOP — Time Control',
            'stop'   => 'STOP',
            'service'=> 'SERVICE — IN',
        ];
        if (isset($markers[$tulip]) && strpos($info, $markers[$tulip]) === false) {
            $info = ($info ? $info . "\n" : '') . $markers[$tulip];
        }
        // GPS coords hidden (reference-style layout)
        // if ($w['gps_lat'] && $w['gps_lng']) {
        //     $info = "E".number_format((float)$w['gps_lng'],3,'.','')."'\nN".number_format((float)$w['gps_lat'],3,'.','')."'\n".$info;
        // }
        $distToGo = max(0, (float)$sec['distance_km'] - $distTot);
        $distNext = null;
        foreach ($waypoints as $idx => $cand) {
            if ((int)$cand['entry_number'] === $num && isset($waypoints[$idx+1])) {
                $distNext = (float)$waypoints[$idx+1]['partial_distance'];
                break;
            }
        }
        if ($distNext === null) $distNext = $distToGo;
        $svg = render_tulip_svg($tulip, $cap, $distNext, $num, 120, $w['hazard_level'] ?? 'none');
        $hazHtml = render_hazard_html($hazards, 24);
        $html .= '<tr>';
        $html .= '<td class="c-dist">'.number_format($distTot,2).'</td>';
        $html .= '<td class="c-part">'.number_format($distPart,2).'</td>';
        $html .= '<td class="c-dir">'.$hazHtml.$svg.'</td>';
        $html .= '<td class="c-info">'.nl2br(htmlspecialchars($info)).'</td>';
        $html .= '<td class="c-togo">'.number_format($distToGo,2).'</td>';
        $html .= '</tr>';
    }
    for ($i = count($chunk); $i < $wpPerPage; $i++) {
        $html .= '<tr><td class="c-dist">&nbsp;</td><td class="c-part"></td><td class="c-dir"></td><td class="c-info"></td><td class="c-togo"></td></tr>';
    }
    $html .= '</tbody></table>';
    $html .= '<div class="pgnum">Page '.($p+1).' / '.$pages.'</div>';
    $html .= '</div>';
}

$css = 'body{font-family:dejavusanscondensed,sans-serif;font-size:10pt;margin:0;}';
$css .= '.page{padding:5mm;}';
$css .= '.hdr{width:100%;border-collapse:collapse;}';
$css .= '.hdr td{border:0.5pt solid #000;padding:1.5mm 2mm;vertical-align:middle;}';
$css .= '.hdr-day{background:#111;color:#fff;font-weight:bold;text-align:center;}';
$css .= '.hdr-rally{background:#d9ead3;font-weight:bold;text-align:center;font-size:13pt;}';
$css .= '.hdr-ref{background:#111;color:#fff;font-weight:bold;text-align:center;}';
$css .= '.hdr-lbl{background:#f0f0f0;font-weight:bold;width:18mm;}';
$css .= '.hdr-val{width:80mm;}';
$css .= '.hdr-kv{background:#f8f8f8;}';
$css .= '.hdr-comp{background:#d9ead3;text-align:center;font-weight:bold;padding:1.5mm;}';
$css .= '.rb{width:100%;border-collapse:collapse;margin-top:3mm;}';
$css .= '.rb th,.rb td{border:0.5pt solid #000;padding:1.5mm 2mm;vertical-align:middle;}';
$css .= '.rb th{background:#f0f0f0;font-weight:bold;text-align:center;font-size:9pt;}';
$css .= '.small{font-size:8pt;}';
$css .= '.c-dist{width:18mm;text-align:center;font-family:monospace;font-weight:bold;font-size:11pt;}';
$css .= '.c-part{width:18mm;text-align:center;font-family:monospace;font-size:11pt;}';
$css .= '.c-dir{width:30mm;text-align:center;background:#d0d0d0;padding:2px !important;}';
$css .= '.c-info{width:115mm;font-size:9pt;line-height:1.3;}';
$css .= '.c-togo{width:20mm;text-align:center;font-family:monospace;font-weight:bold;font-size:11pt;}';
$css .= '.pgnum{text-align:right;font-size:8pt;margin-top:2mm;color:#666;}';

try {
    $mpdf = new Mpdf([
        'mode' => 'utf-8',
        'format' => 'A4-L',
        'tempDir' => '/var/www/html/tmp/mpdf',
        'margin_left' => 6,
        'margin_right' => 6,
        'margin_top' => 6,
        'margin_bottom' => 10,
        'default_font' => 'dejavusanscondensed',
    ]);
    $mpdf->SetTitle($eventName.' — '.$sectionName);
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $mpdf->Output('Roadbook_'.preg_replace('/[^A-Za-z0-9_-]/','_',$sectionCode.'_'.$sectionName).'.pdf', Destination::INLINE);
} catch (\Mpdf\MpdfException $e) {
    die('PDF error: '.$e->getMessage());
}
