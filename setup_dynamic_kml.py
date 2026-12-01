#!/usr/bin/env python3
import os

# 1. Create kml folder
kml_dir = '/var/www/html/kml'
os.makedirs(kml_dir, exist_ok=True)
print("Created /var/www/html/kml/")

# 2. Create get_kml_routes.php
php = r"""<?php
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
"""
with open('/var/www/html/get_kml_routes.php', 'w') as f:
    f.write(php)
print("Created get_kml_routes.php")

# 3. Patch index.php
php_path = '/var/www/html/index.php'
content = open(php_path, 'rb').read()

# Remove old hardcoded KML script block if present
# Find the script block by looking for its known start patterns
for start_sig in [b'<script>\n// -- KML Stage', b'<script>\n// KML Stage',
                   b'\n<script>\n// \xe2\x94\x80\xe2\x94\x80 KML Stage',
                   b'\n<script>\n// -- Stage Route']:
    if start_sig in content:
        s = content.find(start_sig)
        end_tag = b'</script>'
        e = content.find(end_tag, s) + len(end_tag)
        content = content[:s] + content[e:]
        print("Removed old hardcoded overlay script.")
        break

# Remove addKMLStageOverlays call from initMap
content = content.replace(b'    addKMLStageOverlays(map);\n', b'')

# Build new JS as ASCII lines joined together
js_lines = [
    b'\n<script>\n',
    b'// Dynamic KML Stage Overlays\n',
    b'(function(){\n',
    b'  var _kmlPoly = [];\n',
    b'  var _kmlMark = [];\n',
    b'\n',
    b'  function clearKml() {\n',
    b'    _kmlPoly.forEach(function(p){ p.setMap(null); });\n',
    b'    _kmlMark.forEach(function(m){ m.setMap(null); });\n',
    b'    _kmlPoly = []; _kmlMark = [];\n',
    b'    var old = document.getElementById("kml-legend");\n',
    b'    if (old) old.remove();\n',
    b'  }\n',
    b'\n',
    b'  window.loadKmlForEvent = function(eventId) {\n',
    b'    clearKml();\n',
    b'    if (!eventId) return;\n',
    b'    fetch("/get_kml_routes.php?event_id=" + eventId)\n',
    b'      .then(function(r){ return r.json(); })\n',
    b'      .then(function(data){\n',
    b'        if (!data.routes || !data.routes.length) return;\n',
    b'        var bounds = new google.maps.LatLngBounds();\n',
    b'        data.routes.forEach(function(stage){\n',
    b'          var poly = new google.maps.Polyline({\n',
    b'            path: stage.path, geodesic: true,\n',
    b'            strokeColor: stage.color, strokeOpacity: 0.9,\n',
    b'            strokeWeight: 5, map: map, zIndex: 5\n',
    b'          });\n',
    b'          _kmlPoly.push(poly);\n',
    b'          stage.path.forEach(function(pt){ bounds.extend(pt); });\n',
    b'        });\n',
    b'        data.markers.forEach(function(m){\n',
    b'          var r = m.label.length > 1 ? 15 : 18;\n',
    b'          var fs = m.label.length > 2 ? 9 : m.label.length > 1 ? 11 : 14;\n',
    b'          var svg = \'<svg xmlns="http://www.w3.org/2000/svg" width="\' + (r*2) + \'" height="\' + (r*2) + \'" viewBox="0 0 \' + (r*2) + \' \' + (r*2) + \'">\'\n',
    b'            + \'<circle cx="\' + r + \'" cy="\' + r + \'" r="\' + (r-1) + \'" fill="\' + m.bg + \'" stroke="#fff" stroke-width="2"/>\'\n',
    b'            + \'<text x="\' + r + \'" y="\' + (r+4) + \'" font-family="Arial" font-weight="bold" font-size="\' + fs + \'" fill="#fff" text-anchor="middle">\' + m.label + \'</text>\'\n',
    b'            + \'</svg>\';\n',
    b'          var mk = new google.maps.Marker({\n',
    b'            position: m.pos, map: map, title: m.title, zIndex: 10,\n',
    b'            icon: { url: "data:image/svg+xml;charset=UTF-8," + encodeURIComponent(svg),\n',
    b'              scaledSize: new google.maps.Size(r*2, r*2),\n',
    b'              anchor: new google.maps.Point(r, r) }\n',
    b'          });\n',
    b'          _kmlMark.push(mk);\n',
    b'        });\n',
    b'        var legend = document.createElement("div");\n',
    b'        legend.id = "kml-legend";\n',
    b'        legend.style.cssText = "background:rgba(255,255,255,0.93);padding:8px 12px;border-radius:8px;font-size:12px;font-family:Arial,sans-serif;line-height:1.6;box-shadow:0 2px 8px rgba(0,0,0,0.3);max-width:200px;";\n',
    b'        legend.innerHTML = "<b style=\'font-size:13px\'>Stage Routes</b><br>";\n',
    b'        data.routes.forEach(function(stage){\n',
    b'          legend.innerHTML += "<span style=\'display:inline-block;width:20px;height:4px;background:" + stage.color + ";vertical-align:middle;margin-right:5px;border-radius:2px\'></span>" + stage.label + "<br>";\n',
    b'        });\n',
    b'        map.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);\n',
    b'        if (!bounds.isEmpty()) map.fitBounds(bounds);\n',
    b'      })\n',
    b'      .catch(function(e){ console.warn("KML load failed:", e); });\n',
    b'  };\n',
    b'\n',
    b'  function hookSelector() {\n',
    b'    var sel = document.getElementById("eventSelector");\n',
    b'    if (!sel) { setTimeout(hookSelector, 500); return; }\n',
    b'    sel.addEventListener("change", function(){ window.loadKmlForEvent(this.value); });\n',
    b'    setTimeout(function(){\n',
    b'      if (typeof map !== "undefined" && map && sel.value) {\n',
    b'        window.loadKmlForEvent(sel.value);\n',
    b'      }\n',
    b'    }, 1500);\n',
    b'  }\n',
    b'  hookSelector();\n',
    b'})();\n',
    b'// End Dynamic KML Stage Overlays\n',
    b'</script>\n',
]
new_js = b''.join(js_lines)

marker = b'</body>'
if marker not in content:
    marker = b'</html>'

idx = content.rfind(marker)
content = content[:idx] + new_js + content[idx:]
open(php_path, 'wb').write(content)
print("SUCCESS: index.php patched with dynamic KML loader.")
print()
print("Now upload your KML files to /var/www/html/kml/")
print("  Example: 12.kml and 13.kml for Hoima 2026")
