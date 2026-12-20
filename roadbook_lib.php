<?php
/**
 * roadbook_lib.php — shared road book model and tulip drawing (PDF side).
 *
 * A tulip is stored as JSON in roadbook_entries.tulip_json:
 *   { "exit": deg, "roads": [deg, ...], "marks": [deg, ...], "island": bool, "kind": "normal|ff|stop" }
 *   marks = white circles beside the junction (tree, rock, obstacle) at that angle.
 * Angles are measured clockwise from straight ahead: 0 = straight on, 90 = right, -90 = left,
 * ±180 = back the way you came. The car always enters from the bottom (the dot).
 * roadbook_tulip.js draws exactly the same picture in the builder; keep the two in step.
 */

function rb_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS roadbook_entries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            section_id INT NOT NULL,
            entry_number INT NOT NULL DEFAULT 0,
            cumulative_distance DECIMAL(9,3) NOT NULL DEFAULT 0,
            partial_distance DECIMAL(9,3) NOT NULL DEFAULT 0,
            tulip_type VARCHAR(40) NULL,
            instruction VARCHAR(255) NULL,
            hazard_level VARCHAR(20) NULL,
            note TEXT NULL,
            notes TEXT NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY (section_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {}
    foreach ([
        "ALTER TABLE roadbook_entries ADD COLUMN cap_heading INT NULL",
        "ALTER TABLE roadbook_entries ADD COLUMN gps_lat DECIMAL(10,7) NULL",
        "ALTER TABLE roadbook_entries ADD COLUMN gps_lng DECIMAL(10,7) NULL",
        "ALTER TABLE roadbook_entries ADD COLUMN hazard_icons TEXT NULL",
        "ALTER TABLE roadbook_entries ADD COLUMN tulip_json TEXT NULL",
        "ALTER TABLE roadbook_entries ADD COLUMN info_icons TEXT NULL",
    ] as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) {}
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS roadbook_meta (
            section_id INT PRIMARY KEY,
            day_label VARCHAR(40) NULL,
            title VARCHAR(160) NULL,
            from_tc VARCHAR(120) NULL,
            to_tc VARCHAR(120) NULL,
            total_km DECIMAL(8,2) NULL,
            time_allowed VARCHAR(20) NULL,
            comp_name VARCHAR(80) NULL,
            comp_km DECIMAL(8,2) NULL,
            title_color VARCHAR(9) NULL,
            paper VARCHAR(10) NULL,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {}
}

/** Header settings for a stage, with sensible defaults from the stage itself. */
function rb_meta(PDO $pdo, array $sec): array {
    rb_schema($pdo);
    $m = [];
    try {
        $q = $pdo->prepare("SELECT * FROM roadbook_meta WHERE section_id=?");
        $q->execute([(int)$sec['id']]);
        $m = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $e) {}
    $km = (float)($sec['distance_km'] ?? 0);
    $name = trim((string)($sec['section_name'] ?? ''));
    $code = trim((string)($sec['section_code'] ?? ''));
    $nz = fn($v) => ($v === null || $v === '') ? null : $v;
    return [
        'day_label'    => $nz($m['day_label'] ?? null) ?? ('DAY ' . max(1, (int)($sec['day_number'] ?? 1))),
        'title'        => $nz($m['title'] ?? null) ?? strtoupper((string)($sec['event_name'] ?? 'RALLY')),
        'from_tc'      => $nz($m['from_tc'] ?? null) ?? strtoupper('START - ' . ($name ?: $code)),
        'to_tc'        => $nz($m['to_tc'] ?? null) ?? strtoupper('FF - ' . ($name ?: $code)),
        'total_km'     => $nz($m['total_km'] ?? null) !== null ? (float)$m['total_km'] : $km,
        'time_allowed' => $nz($m['time_allowed'] ?? null) ?? '',
        'comp_name'    => $nz($m['comp_name'] ?? null) ?? strtoupper($name ?: $code),
        'comp_km'      => $nz($m['comp_km'] ?? null) !== null ? (float)$m['comp_km'] : $km,
        'title_color'  => $nz($m['title_color'] ?? null) ?? '#00B050',
        'paper'        => $nz($m['paper'] ?? null) ?? 'Letter',
    ];
}

/** Old fixed tulip types -> the angle model, so road books built before keep working. */
function rb_legacy_tulip(?string $type): array {
    $t = strtolower((string)$type);
    $exit = ['straight'=>0,'slight_left'=>-20,'slight_right'=>20,'easy_left'=>-45,'easy_right'=>45,'keep_left'=>-25,'keep_right'=>25,
             'medium_left'=>-80,'medium_right'=>80,'tight_left'=>-120,'tight_right'=>120,'hairpin_left'=>-165,'hairpin_right'=>165,
             't_left'=>-90,'t_right'=>90,'t_straight'=>0,'crossroads_left'=>-90,'crossroads_right'=>90,'crossroads_straight'=>0,
             'roundabout_left'=>-90,'roundabout_right'=>90][$t] ?? 0;
    $roads = ['t_left'=>[90],'t_right'=>[-90],'t_straight'=>[-90,90],'crossroads_left'=>[0,90],'crossroads_right'=>[0,-90],
              'crossroads_straight'=>[-90,90],'keep_left'=>[25],'keep_right'=>[-25]][$t] ?? [];
    $kind = in_array($t, ['finish','ff'], true) ? 'ff' : (in_array($t, ['tc','stop'], true) ? 'stop' : 'normal');
    return ['exit'=>$exit, 'roads'=>$roads, 'marks'=>[], 'island'=>strpos($t,'roundabout')===0, 'kind'=>$kind];
}

function rb_tulip_model(array $row): array {
    $j = json_decode((string)($row['tulip_json'] ?? ''), true);
    if (!is_array($j)) return rb_legacy_tulip($row['tulip_type'] ?? 'straight');
    return [
        'exit'   => (float)($j['exit'] ?? 0),
        'roads'  => array_values(array_map('floatval', (array)($j['roads'] ?? []))),
        'marks'  => array_values(array_map('floatval', (array)($j['marks'] ?? []))),
        'island' => !empty($j['island']),
        'kind'   => in_array($j['kind'] ?? '', ['ff','stop'], true) ? $j['kind'] : 'normal',
    ];
}

/** Old tulip_type name for the angle (kept so older pages still show something sensible). */
function rb_tulip_name(array $m): string {
    if ($m['kind'] === 'ff') return 'finish';
    if ($m['kind'] === 'stop') return 'stop';
    $a = $m['exit']; $x = abs($a); $s = $a < 0 ? 'left' : 'right';
    if ($x >= 150) return 'hairpin_' . $s;
    if ($x >= 100) return 'tight_' . $s;
    if ($x >= 55)  return 'medium_' . $s;
    if ($x >= 25)  return 'easy_' . $s;
    if ($x >= 10)  return 'slight_' . $s;
    return 'straight';
}

function rb_f($n) { return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.'); }

/**
 * The tulip picture, FMU style: grey box, black road lines, dot where you enter, arrow where you leave,
 * box number bottom-left, distance to the flying finish bottom-right.
 * $num = box number (null = none), $boxDist = number printed bottom-right (null = none).
 */
function rb_tulip_svg(array $m, $num = null, $boxDist = null, int $W = 160, int $H = 120, array $icons = []): string {
    $f = 'rb_f';
    $kind = $m['kind'] ?? 'normal';
    $bg = $kind === 'stop' ? '#ffffff' : '#808080';
    $o = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $W . '" height="' . $H . '" viewBox="0 0 ' . $W . ' ' . $H . '">';
    $o .= '<rect x="0" y="0" width="' . $W . '" height="' . $H . '" fill="' . $bg . '"/>';

    if ($kind === 'stop') {
        $cx = $W / 2; $cy = $H / 2 - 6;
        $o .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="27" fill="#e3262f" stroke="#3a3a3a" stroke-width="2.2"/>';
        $o .= '<text x="' . $cx . '" y="' . ($cy + 6.5) . '" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-weight="bold" font-size="18" fill="#e3262f" stroke="#4a0508" stroke-width="1.1" letter-spacing="0.5">STOP</text>';
    } else {
        $g = rb_tulip_geometry($m, $W, $H);
        $sw = 2.6;
        foreach ($g['roads'] as $r) {
            $o .= '<line x1="' . $f($r[0]) . '" y1="' . $f($r[1]) . '" x2="' . $f($r[2]) . '" y2="' . $f($r[3]) . '" stroke="#000" stroke-width="' . $sw . '" stroke-linecap="round"/>';
        }
        $o .= '<path d="' . $g['path'] . '" fill="none" stroke="#000" stroke-width="' . $sw . '" stroke-linecap="round" stroke-linejoin="round"/>';
        if ($g['island']) {
            $i = $g['island'];
            $o .= '<ellipse cx="' . $f($i[0]) . '" cy="' . $f($i[1]) . '" rx="' . $f($i[2]) . '" ry="' . $f($i[3]) . '" fill="#fff" stroke="#000" stroke-width="2.2"/>';
        }
        foreach ($g['marks'] as $c) {
            $o .= '<ellipse cx="' . $f($c[0]) . '" cy="' . $f($c[1]) . '" rx="8" ry="7" fill="#fff" stroke="#000" stroke-width="2.2"/>';
        }
        $o .= '<polygon points="' . $g['arrow'] . '" fill="#000"/>';
        $o .= '<circle cx="' . $f($g['dot'][0]) . '" cy="' . $f($g['dot'][1]) . '" r="3.6" fill="#000"/>';
    }
    $ix = 7;
    foreach (array_slice($icons, 0, 4) as $code) {
        $piece = rb_icon_inline((string)$code, $ix, 7, 22);
        if ($piece !== '') { $o .= $piece; $ix += 26; }
    }
    if ($num !== null) {
        $o .= '<rect x="0.6" y="' . ($H - 15.6) . '" width="19" height="15" fill="#fff" stroke="#000" stroke-width="1.2"/>';
        $o .= '<text x="10" y="' . ($H - 4.2) . '" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-weight="bold" font-size="9.5" fill="#000">' . (int)$num . '</text>';
    }
    if ($boxDist !== null && $kind !== 'stop') {
        $o .= '<text x="' . ($W - 3) . '" y="' . ($H - 3.5) . '" text-anchor="end" font-family="Verdana,Arial,Helvetica,sans-serif" font-weight="bold" font-size="14.5" fill="#000">' . number_format((float)$boxDist, 2) . '</text>';
    }
    return $o . '</svg>';
}

/** Geometry shared by the PDF and (mirrored in JS) the builder. */
function rb_tulip_geometry(array $m, int $W = 160, int $H = 120): array {
    $f = 'rb_f';
    $a = max(-180, min(180, (float)($m['exit'] ?? 0)));
    $hair = abs($a) > 112;
    $s = $a < 0 ? -1 : 1;
    $jx = $W / 2 - ($hair ? $s * 13 : 0);
    $jy = $H * 0.50;
    $dot = [$jx, $H * 0.84];
    $u = [sin(deg2rad($a)), -cos(deg2rad($a))];
    $path = 'M ' . $f($dot[0]) . ' ' . $f($dot[1]) . ' L ' . $f($jx) . ' ' . $f($jy);
    $island = null;
    if ($hair) {
        $ax = $jx + $s * 26; $top = $jy - 46;
        $bx = $ax; $by = $jy - 8;
        $ex = $bx + 18 * $u[0]; $ey = $by + 18 * $u[1];
        $path .= ' C ' . $f($jx) . ' ' . $f($top) . ' ' . $f($ax) . ' ' . $f($top) . ' ' . $f($bx) . ' ' . $f($by) . ' L ' . $f($ex) . ' ' . $f($ey);
        if (!empty($m['island'])) $island = [$jx + $s * 13, $jy - 19, 7.5, 7];
        $tan = $u;
    } else {
        $L = 36;
        $ex = $jx + $L * $u[0]; $ey = $jy + $L * $u[1];
        if (abs($a) < 4) {
            $path .= ' L ' . $f($ex) . ' ' . $f($ey);
        } else {
            $k1 = min(18, 6 + abs($a) / 8);
            $path .= ' C ' . $f($jx) . ' ' . $f($jy - $k1) . ' ' . $f($ex - 12 * $u[0]) . ' ' . $f($ey - 12 * $u[1]) . ' ' . $f($ex) . ' ' . $f($ey);
        }
        if (!empty($m['island'])) $island = [$jx, $jy, 9, 7.5];
        $tan = $u;
    }
    $tip = [$ex + 8 * $tan[0], $ey + 8 * $tan[1]];
    $p = [-$tan[1], $tan[0]];
    $arrow = $f($tip[0]) . ',' . $f($tip[1]) . ' ' . $f($ex + 4.6 * $p[0]) . ',' . $f($ey + 4.6 * $p[1]) . ' ' . $f($ex - 4.6 * $p[0]) . ',' . $f($ey - 4.6 * $p[1]);
    $roads = [];
    foreach ((array)($m['roads'] ?? []) as $r) {
        $r = (float)$r; $v = [sin(deg2rad($r)), -cos(deg2rad($r))];
        $r0 = $island && !$hair ? 9 : 0;
        $roads[] = [$jx + $r0 * $v[0], $jy + $r0 * $v[1], $jx + 32 * $v[0], $jy + 32 * $v[1]];
    }
    $marks = [];
    foreach ((array)($m['marks'] ?? []) as $r) {
        $r = (float)$r;
        $marks[] = [$jx + 30 * sin(deg2rad($r)), $jy - 30 * cos(deg2rad($r))];
    }
    return ['path' => $path, 'arrow' => $arrow, 'dot' => $dot, 'roads' => $roads, 'island' => $island, 'marks' => $marks, 'j' => [$jx, $jy]];
}

/** Flying-finish symbol for the Information column (yellow disc, chequered flag). */
function rb_ff_symbol_svg(int $S = 56): string {
    $c = $S / 2; $r = $S / 2 - 3;
    $o = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $S . '" height="' . $S . '" viewBox="0 0 ' . $S . ' ' . $S . '">';
    $o .= '<circle cx="' . $c . '" cy="' . $c . '" r="' . $r . '" fill="#ffe600" stroke="#111" stroke-width="2.4"/>';
    $o .= '<g transform="rotate(-35 ' . $c . ' ' . $c . ')">';
    $x0 = $c - 12; $y0 = $c - 9; $q = 4;
    for ($i = 0; $i < 4; $i++) for ($j = 0; $j < 6; $j++)
        $o .= '<rect x="' . ($x0 + $j * $q) . '" y="' . ($y0 + $i * $q) . '" width="' . $q . '" height="' . $q . '" fill="' . (($i + $j) % 2 ? '#fff' : '#111') . '"/>';
    $o .= '<rect x="' . $x0 . '" y="' . $y0 . '" width="24" height="16" fill="none" stroke="#111" stroke-width="1"/>';
    $o .= '<line x1="' . ($x0 + 24) . '" y1="' . ($y0 - 1) . '" x2="' . ($x0 + 24) . '" y2="' . ($y0 + 22) . '" stroke="#111" stroke-width="2"/>';
    $o .= '</g></svg>';
    return $o;
}

/** Icon code (A1, T4, L6, S50 ...) -> file under roadbook_icons/. */
function rb_icon_map(): array {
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

/** An icon's SVG markup placed at (x, y) with size $sz, for embedding inside the tulip picture. */
function rb_icon_inline(string $code, float $x, float $y, float $sz): string {
    static $cache = [];
    $rel = rb_icon_map()[strtoupper(trim($code))] ?? null;
    if (!$rel) return '';
    if (!array_key_exists($rel, $cache)) {
        $raw = @file_get_contents(__DIR__ . '/roadbook_icons/' . $rel);
        $cache[$rel] = null;
        if ($raw && preg_match('~<svg\b([^>]*)>(.*)</svg>~is', $raw, $mm)) {
            $vb = preg_match('~viewBox="\s*([\d.\-]+)[\s,]+([\d.\-]+)[\s,]+([\d.]+)[\s,]+([\d.]+)~i', $mm[1], $v) ? [(float)$v[1], (float)$v[2], (float)$v[3], (float)$v[4]] : [0, 0, 60, 60];
            $cache[$rel] = [$vb, preg_replace('~<\?xml.*?\?>|<!--.*?-->~s', '', $mm[2])];
        }
    }
    if (!$cache[$rel]) return '';
    [$vb, $inner] = $cache[$rel];
    $k = $sz / max($vb[2], $vb[3]);
    return '<rect x="' . rb_f($x - 1) . '" y="' . rb_f($y - 1) . '" width="' . rb_f($sz + 2) . '" height="' . rb_f($sz + 2) . '" fill="#fff"/>' .
           '<g transform="translate(' . rb_f($x - $vb[0] * $k) . ',' . rb_f($y - $vb[1] * $k) . ') scale(' . round($k, 4) . ')">' . $inner . '</g>';
}

