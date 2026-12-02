<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff();   // tracking data: signed-in users only (FIA 2.3.3-2.3.4)
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$event_id = intval($_GET['event_id'] ?? 0);
if (!$event_id) { echo json_encode(['routes'=>[],'markers'=>[]]); exit; }

$kml_path = __DIR__ . '/kml/' . $event_id . '.kml';
if (!file_exists($kml_path)) {
    echo json_encode(['routes'=>[],'markers'=>[],'error'=>'No KML for event '.$event_id]);
    exit;
}

$xml = @simplexml_load_file($kml_path);
if (!$xml) { echo json_encode(['routes'=>[],'markers'=>[],'error'=>'Invalid KML']); exit; }

$stage_colors = ['#1976D2','#E65100','#2E7D32','#C62828','#7B1FA2','#F57F17','#00838F','#AD1457'];
$routes = [];
$markers = [];
$color_idx = 0;

function parse_coords($str) {
    $pts = [];
    $triples = preg_split('/\s+/', trim($str));
    $count = count($triples);
    $step = max(1, (int)($count / 300));
    for ($i = 0; $i < $count; $i += $step) {
        $parts = explode(',', $triples[$i]);
        if (count($parts) >= 2) {
            $pts[] = ['lat' => (float)$parts[1], 'lng' => (float)$parts[0]];
        }
    }
    return $pts;
}

foreach ($xml->xpath('//*[local-name()="Placemark"]') as $pm) {
    $name = (string)($pm->name ?? '');
    if (!$name) {
        $n = $pm->xpath('*[local-name()="name"]');
        if ($n) $name = (string)$n[0];
    }

    $ls = $pm->xpath('.//*[local-name()="LineString"]/*[local-name()="coordinates"]');
    if ($ls) {
        $pts = parse_coords((string)$ls[0]);
        if (count($pts) >= 2) {
            $col = $stage_colors[$color_idx % count($stage_colors)];
            $color_idx++;
            $routes[] = ['label' => $name, 'color' => $col, 'path' => $pts];
            $markers[] = ['label'=>'S','title'=>$name.' START','pos'=>$pts[0],'bg'=>$col];
            $markers[] = ['label'=>'FF','title'=>$name.' FINISH','pos'=>$pts[count($pts)-1],'bg'=>$col];
        }
        continue;
    }

    $pt = $pm->xpath('.//*[local-name()="Point"]/*[local-name()="coordinates"]');
    if ($pt) {
        $parts = explode(',', trim((string)$pt[0]));
        if (count($parts) >= 2) {
            $lbl = 'PT'; $bg = '#607D8B';
            $nl = strtolower($name);
            if (strpos($nl,'service')!==false||strpos($nl,'sp ')!==false){$lbl='SP';$bg='#555';}
            elseif(strpos($nl,'regroup')!==false||strpos($nl,'parc')!==false){$lbl='RG';$bg='#6A1B9A';}
            elseif(strpos($nl,'refuel')!==false){$lbl='RF';$bg='#E65100';}
            elseif(strpos($nl,'start')!==false){$lbl='S';$bg='#388E3C';}
            elseif(strpos($nl,'finish')!==false||strpos($nl,' ff')!==false){$lbl='FF';$bg='#D32F2F';}
            $markers[] = ['label'=>$lbl,'title'=>$name,
                'pos'=>['lat'=>(float)$parts[1],'lng'=>(float)$parts[0]],'bg'=>$bg];
        }
    }
}

echo json_encode(['routes'=>$routes,'markers'=>$markers]);
