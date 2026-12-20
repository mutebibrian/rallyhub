<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
/**
 * roadbook_pdf.php — road book PDF in the FMU / national rally format:
 * portrait, header (day, title, From/To TC, distance, time allowed, competitive section),
 * then 6 boxes per page: Total | Partial | Direction (tulip, box no., distance to FF) | Information | Distance to go.
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once 'config/database.php';
require_once __DIR__ . '/roadbook_lib.php';
require_once __DIR__ . '/vendor/autoload.php';
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

rb_schema($pdo);
$sid = intval($_GET['section_id'] ?? 0);
if (!$sid) die('Missing section_id');

$s = $pdo->prepare("SELECT s.*, e.event_name FROM rally_sections s LEFT JOIN rally_events e ON s.event_id=e.id WHERE s.id=?");
$s->execute([$sid]);
$sec = $s->fetch(PDO::FETCH_ASSOC);
if (!$sec) die('Section not found');
$meta = rb_meta($pdo, $sec);

$w = $pdo->prepare("SELECT * FROM roadbook_entries WHERE section_id=? ORDER BY entry_number, id");
$w->execute([$sid]);
$entries = $w->fetchAll(PDO::FETCH_ASSOC);
if (!$entries) die('No roadbook entries. Build the roadbook first.');

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$km = fn($v) => number_format((float)$v, 2);
$svgImg = fn(string $svg, string $wmm, string $hmm) =>
    '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" style="width:' . $wmm . ';height:' . $hmm . ';" />';

// Column widths (mm) taken from the FMU road book
$COL = [24.3, 25.4, 51.4, 3.4, 59.3, 25.0];
$ROW_H = 37.0;
$TW = 166; $TH = 120;          // tulip picture units (same aspect as the 51.4 x 37 mm box)
$PER_PAGE = 6;

$compKm  = (float)$meta['comp_km'];
$totalKm = (float)$meta['total_km'];

// Build rows
$rows = [];
foreach ($entries as $i => $e) {
    $m = rb_tulip_model($e);
    if ($m['kind'] === 'normal' && in_array(strtolower((string)$e['tulip_type']), ['finish', 'ff'], true)) $m['kind'] = 'ff';
    $tot = (float)$e['cumulative_distance'];
    $boxDist = null;
    if ($m['kind'] === 'ff') $boxDist = 0;
    elseif ($m['kind'] !== 'stop' && $tot <= $compKm + 0.004) $boxDist = max(0, $compKm - $tot);
    $icons = json_decode((string)($e['hazard_icons'] ?? ''), true) ?: [];
    $infoIcons = json_decode((string)($e['info_icons'] ?? ''), true) ?: [];
    $info = trim((string)($e['note'] ?? ''));
    if ($info === '') $info = trim((string)($e['notes'] ?? ''));
    if ($info === '') $info = trim((string)($e['instruction'] ?? ''));
    $rows[] = [
        'num' => $i + 1, 'tot' => $tot, 'part' => (float)$e['partial_distance'], 'm' => $m,
        'box' => $boxDist, 'icons' => $icons, 'infoIcons' => $infoIcons, 'info' => $info,
        'togo' => max(0, $totalKm - $tot),
    ];
}

$titleColor = preg_match('/^#[0-9a-f]{3,8}$/i', (string)$meta['title_color']) ? $meta['title_color'] : '#00B050';
$pages = (int)max(1, ceil(count($rows) / $PER_PAGE));
$html = '';
for ($p = 0; $p < $pages; $p++) {
    if ($p > 0) $html .= '<pagebreak />';
    $html .= '<table class="rb" cellpadding="0" cellspacing="0"><colgroup>';
    foreach ($COL as $c) $html .= '<col style="width:' . $c . 'mm" />';
    $html .= '</colgroup>';
    // Header
    $html .= '<tr><td class="day" style="width:' . $COL[0] . 'mm">' . $h($meta['day_label']) . '</td>'
           . '<td colspan="4" class="title" style="background:' . $titleColor . '">' . $h($meta['title']) . '</td>'
           . '<td class="blank" style="width:' . $COL[5] . 'mm"></td></tr>';
    // From / To block: one bordered cell holding a borderless grid (as in the Excel book)
    $hw = function ($i) use ($COL) { return 'width:' . $COL[$i] . 'mm'; };
    $html .= '<tr><td colspan="6" class="ft"><table class="ftt" cellpadding="0" cellspacing="0">'
           . '<tr><td class="lbl" style="' . $hw(0) . '">From TC</td><td class="val" style="width:' . ($COL[1] + $COL[2] + $COL[3]) . 'mm">' . $h($meta['from_tc']) . '</td>'
           . '<td class="klbl" style="' . $hw(4) . '">Distance (km):</td><td class="kval" style="' . $hw(5) . '">' . $km($totalKm) . '</td></tr>'
           . '<tr><td class="lbl">To TC:</td><td class="val">' . $h($meta['to_tc']) . '</td>'
           . '<td class="klbl">Time allowed (hr:min):</td><td class="kval">' . $h($meta['time_allowed']) . '</td></tr>'
           . '</table></td></tr>';
    $html .= '<tr><td colspan="2" class="comp">COMP SECTION :</td>'
           . '<td class="compv"><div class="cn">' . $h($meta['comp_name']) . '</div><div class="ck">' . $km($compKm) . '</div></td>'
           . '<td colspan="3" class="compr"></td></tr>';
    $html .= '<tr><td colspan="2" class="th thd">Distance</td><td rowspan="2" class="th">Direction</td><td rowspan="2" class="bar"></td>'
           . '<td rowspan="2" class="th">Information</td><td rowspan="2" class="th">Distance<br>to go</td></tr>';
    $html .= '<tr><td class="th ths">Total</td><td class="th ths">Partial</td></tr>';
    // Boxes
    $chunk = array_slice($rows, $p * $PER_PAGE, $PER_PAGE);
    foreach ($chunk as $r) {
        $svg = str_replace('Verdana,Arial,Helvetica,sans-serif', 'dejavusans', rb_tulip_svg($r['m'], $r['num'], $r['box'], $TW, $TH, $r['icons']));
        $infoHtml = '';
        if ($r['m']['kind'] === 'ff') $infoHtml .= '<div class="sym">' . $svgImg(rb_ff_symbol_svg(56), '17mm', '17mm') . '</div>';
        foreach ($r['infoIcons'] as $code) {
            $rel = rb_icon_map()[strtoupper((string)$code)] ?? null;
            if ($rel && is_file(__DIR__ . '/roadbook_icons/' . $rel)) $infoHtml .= '<img src="' . __DIR__ . '/roadbook_icons/' . $rel . '" style="width:11mm;height:11mm;margin:0 1mm;" />';
        }
        if ($r['info'] !== '') $infoHtml .= '<div class="itxt">' . nl2br($h($r['info'])) . '</div>';
        $html .= '<tr class="box">'
               . '<td class="num" style="width:' . $COL[0] . 'mm">' . $km($r['tot']) . '</td>'
               . '<td class="num" style="width:' . $COL[1] . 'mm">' . $km($r['part']) . '</td>'
               . '<td class="dir" style="width:' . $COL[2] . 'mm">' . $svgImg($svg, $COL[2] . 'mm', $ROW_H . 'mm') . '</td>'
               . '<td class="bar" style="width:' . $COL[3] . 'mm"></td>'
               . '<td class="info" style="width:' . $COL[4] . 'mm">' . $infoHtml . '</td>'
               . '<td class="num" style="width:' . $COL[5] . 'mm">' . $km($r['togo']) . '</td></tr>';
    }
    // Empty boxes keep the page grid, as in the printed book
    $empty = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $TW . '" height="' . $TH . '" viewBox="0 0 ' . $TW . ' ' . $TH . '"><rect width="' . $TW . '" height="' . $TH . '" fill="#fff"/>'
           . '<rect x="0.6" y="' . ($TH - 15.6) . '" width="19" height="15" fill="#fff" stroke="#000" stroke-width="1.2"/></svg>';
    for ($i = count($chunk); $i < $PER_PAGE; $i++) {
        $html .= '<tr class="box"><td class="num" style="width:' . $COL[0] . 'mm"></td><td class="num" style="width:' . $COL[1] . 'mm"></td><td class="dir" style="width:' . $COL[2] . 'mm">' . $svgImg($empty, $COL[2] . 'mm', $ROW_H . 'mm') . '</td>'
               . '<td class="bar" style="width:' . $COL[3] . 'mm"></td><td class="info" style="width:' . $COL[4] . 'mm"></td><td class="num" style="width:' . $COL[5] . 'mm"></td></tr>';
    }
    $html .= '</table>';
}

$css = '
body{font-family:freesans,sans-serif;font-size:9.5pt;color:#000;}
table.rb{border-collapse:collapse;width:188.8mm;table-layout:fixed;}
table.rb td{border:0.35mm solid #000;vertical-align:middle;padding:0;}
.day{font-weight:bold;font-size:11pt;text-align:center;height:7mm;}
.title{font-weight:bold;font-style:italic;font-size:11pt;text-align:center;}
.blank{}
.lbl{text-align:right;padding-right:2mm !important;font-size:9pt;}
.val{font-weight:bold;font-size:9pt;padding-left:1mm !important;}
.klbl{text-align:center;font-size:9pt;}
.kval{text-align:center;font-weight:bold;font-size:9.5pt;}
.ft{padding:0.6mm 0 !important;}
table.ftt{border-collapse:collapse;width:188.8mm;}
table.rb table.ftt td{border:none;height:4.6mm;padding:0;}
table.rb table.ftt td.val{padding-left:2.5mm;}
.comp{background:#a6a6a6;font-weight:bold;font-size:9.5pt;text-align:center;height:9mm;}
.compv{background:#a6a6a6;text-align:center;}
.cn{font-weight:bold;font-size:8.5pt;line-height:1;}
.ck{font-weight:bold;font-size:13pt;line-height:1;}
.compr{}
.th{text-align:center;font-size:9.5pt;height:5mm;}
.thd{border-bottom:none !important;height:4.5mm;}
.ths{border-top:none !important;height:4.5mm;}
.bar{background:#000;}
tr.box td{height:' . $ROW_H . 'mm;}
.num{text-align:center;font-weight:bold;font-size:14pt;}
.dir{text-align:left;line-height:0;}
.info{text-align:center;font-size:10pt;padding:1mm 1.5mm !important;}
.itxt{margin-top:1mm;}
.sym{margin-bottom:1mm;}
';

try {
    $paper = strtoupper((string)$meta['paper']) === 'A4' ? 'A4' : 'Letter';
    $mpdf = new Mpdf([
        'mode' => 'utf-8',
        'format' => $paper,
        'tempDir' => is_dir('/var/www/html/tmp/mpdf') ? '/var/www/html/tmp/mpdf' : sys_get_temp_dir(),
        'margin_left' => $paper === 'A4' ? 10.6 : 13.5,
        'margin_right' => $paper === 'A4' ? 10.6 : 13.5,
        'margin_top' => 12.5,
        'margin_bottom' => 6,
        'default_font' => 'freesans',
    ]);
    $mpdf->SetTitle($meta['title'] . ' — ' . $meta['comp_name'] . ' road book');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $fn = 'Roadbook_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', trim(($sec['section_code'] ?? '') . '_' . ($sec['section_name'] ?? ''), '_')) . '.pdf';
    $mpdf->Output($fn, isset($_GET['download']) ? Destination::DOWNLOAD : Destination::INLINE);
} catch (\Mpdf\MpdfException $e) {
    die('PDF error: ' . $h($e->getMessage()));
}
