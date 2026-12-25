<?php
/**
 * fan_map.php — adds the stage routes and spectator layers to the fan site's map
 * (fan.rally-hub.app), like spectators.php: red stage roads with S / FF, numbered viewing
 * points, dashed green spectator roads, parking / service / VIP areas and a legend.
 *
 * The fan site loads it with one line before </body> in its index.php:
 *   <script src="https://tracking.rally-hub.app/fan_map.php?rally=<?php echo urlencode($selected_rally_key ?? ''); ?>"></script>
 * It returns JavaScript. For a fan-site rally that is not linked to an event below, it does nothing.
 * Public data only (routes, viewing points, times); no cars, alerts or crews.
 */
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/rh_spectator_lib.php';
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: public, max-age=120');

// fan-site rally key  =>  tracking event id
$LINK = [
    'kcb_jinja_nrc8_2026' => 14,
];
$rk = (string)($_GET['rally'] ?? '');
$eid = (int)($_GET['event'] ?? ($LINK[$rk] ?? 0));
if (!$eid) { echo "/* Rally Hub: no tracking event linked to this rally */\n"; exit; }
try {
    $pdo = rh_new_pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $d = rh_spectator_data($pdo, $eid);
} catch (Throwable $e) { echo "/* Rally Hub: data not available */\n"; exit; }
// stage roads far from the viewing points (> 60 km, e.g. a wrong old route) are left out
$vs = array_values(array_filter($d['spots'], fn($x) => $x['kind'] === 'view'));
if ($vs) {
    $cLa = array_sum(array_column($vs, 'lat')) / count($vs); $cLo = array_sum(array_column($vs, 'lng')) / count($vs);
    $d['routes'] = array_values(array_filter($d['routes'], fn($r) => hypot(($r['pts'][0][0] - $cLa) * 110.57, ($r['pts'][0][1] - $cLo) * 111.32) < 60));
}
$data = ['routes' => array_map(fn($r) => ['label' => implode('/', $r['codes']) . ' ' . $r['name'], 'pts' => $r['pts']], $d['routes']),
         'lines' => $d['lines'], 'areas' => $d['areas']];
?>
/* Rally Hub stage routes for the fan map */
(function () {
  var D = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var tries = 0;
  function ready() {
    try { if (typeof L !== 'undefined' && typeof map !== 'undefined' && map && map.addLayer) return start(); } catch (e) {}
    if (++tries < 150) setTimeout(ready, 200);
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function badge(txt, bg, fg, w) {
    w = w || 30;
    return L.divIcon({className: '', iconSize: [w, 30], iconAnchor: [w / 2, 15], popupAnchor: [0, -14],
      html: '<div style="min-width:' + w + 'px;height:30px;padding:0 4px;box-sizing:border-box;border-radius:15px;background:' + bg + ';color:' + fg +
            ';border:2px solid #fff;box-shadow:0 1px 5px rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;font:800 12px Inter,system-ui,sans-serif">' + txt + '</div>'});
  }
  function rhRouteGeo(pts) {
    // pts: [[lat,lng],...] -> cumulative length (m) and a point/bearing at any distance
    var R = 6371000, rad = Math.PI / 180, cum = [0];
    function seg(a, b) { var dx = (b[1] - a[1]) * rad * Math.cos(a[0] * rad) * R, dy = (b[0] - a[0]) * rad * R; return Math.sqrt(dx * dx + dy * dy); }
    for (var i = 1; i < pts.length; i++) cum.push(cum[i - 1] + seg(pts[i - 1], pts[i]));
    return { len: cum[cum.length - 1],
      nearEnds: function (q, m, others) { return (others || [pts[0], pts[pts.length - 1]]).some(function (e) { return seg(q, e) < m; }); },
      at: function (d) {
      for (var i = 1; i < pts.length; i++) if (cum[i] >= d) {
        var a = pts[i - 1], b = pts[i], f = (d - cum[i - 1]) / ((cum[i] - cum[i - 1]) || 1);
        return [a[0] + (b[0] - a[0]) * f, a[1] + (b[1] - a[1]) * f];
      }
      return pts[pts.length - 1];
    } };
  }
  function rhEsc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  // Stage label chip, broadcast style: coloured block with SS number, then name and distance
  function rhChipSvg(code, name, km, col) {
    var t1 = rhEsc(code), t2 = rhEsc(name) + (km ? '  ·  ' + km : '');
    var w1 = Math.max(26, t1.length * 7.4 + 14), w2 = t2.length * 6.1 + 16, w = w1 + w2, h = 24;
    return { w: w, h: h, svg: '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">' +
      '<rect x="0.5" y="0.5" width="' + (w - 1) + '" height="' + (h - 1) + '" rx="4" fill="#0f1720" stroke="#fff" stroke-width="1"/>' +
      '<path d="M4.5 0.5 H' + w1 + ' V' + (h - 0.5) + ' H4.5 A4 4 0 0 1 0.5 ' + (h - 4.5) + ' V4.5 A4 4 0 0 1 4.5 0.5 Z" fill="' + col + '"/>' +
      '<text x="' + (w1 / 2) + '" y="16" font-family="Arial,sans-serif" font-weight="900" font-size="11.5" fill="#fff" text-anchor="middle">' + t1 + '</text>' +
      '<text x="' + (w1 + 8) + '" y="16" font-family="Arial,sans-serif" font-weight="700" font-size="10.5" fill="#fff">' + t2 + '</text></svg>' };
  }
  // Distance board along the route ("0.5 km")
  function rhKmSvg(txt, col) {
    var w = txt.length * 6 + 12, h = 16;
    return { w: w, h: h, svg: '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">' +
      '<rect x="0.75" y="0.75" width="' + (w - 1.5) + '" height="' + (h - 1.5) + '" rx="3" fill="#fff" stroke="' + col + '" stroke-width="1.5"/>' +
      '<text x="' + (w / 2) + '" y="11.5" font-family="Arial,sans-serif" font-weight="800" font-size="9.5" fill="#0f1720" text-anchor="middle">' + txt + '</text></svg>' };
  }
  function rhSplitLabel(label) {
    var m = String(label || '').match(/^\s*((?:SS|PS|SSS)\s*\d+(?:\s*\/\s*(?:SS|PS|SSS)?\s*\d+)*)\s*[-–:·]?\s*(.*)$/i);
    return m ? { code: m[1].replace(/\s+/g, '').toUpperCase(), name: m[2] || '' } : { code: 'SS', name: String(label || '') };
  }
  function rhFlagSvg(kind, col, mirror, code) {
    // Start = green flag, FF = chequered flag, with a tag in the stage colour naming the stage (SS1, SS2 ...).
    // mirror = flag flies to the left (used when another stage's flag stands just to the east)
    var x0 = mirror ? 4 : 8, px = mirror ? 33 : 7, f = '';
    if (kind === 'FF') {
      for (var r = 0; r < 3; r++) for (var c = 0; c < 4; c++)
        f += '<rect x="' + (x0 + c * 7) + '" y="' + (3 + r * 6) + '" width="7" height="6" fill="' + ((r + c) % 2 ? '#111' : '#fff') + '"/>';
      f += '<rect x="' + x0 + '" y="3" width="28" height="18" fill="none" stroke="#111" stroke-width="1.2"/>';
    } else {
      f = '<rect x="' + x0 + '" y="3" width="28" height="18" fill="#12a150" stroke="#0b6b35" stroke-width="1.2"/>' +
          '<text x="' + (x0 + 14) + '" y="15.2" font-family="Arial,sans-serif" font-weight="900" font-size="7.6" fill="#fff" text-anchor="middle" letter-spacing=".3">START</text>';
    }
    if (code) f += '<rect x="' + x0 + '" y="21" width="28" height="10" fill="' + (col || '#e10600') + '" stroke="#fff" stroke-width=".8"/>' +
      '<text x="' + (x0 + 14) + '" y="28.6" font-family="Arial,sans-serif" font-weight="900" font-size="7.6" fill="#fff" text-anchor="middle">' + rhEsc(code) + '</text>';
    else if (col) f += '<rect x="' + x0 + '" y="21" width="28" height="4" fill="' + col + '" stroke="#fff" stroke-width=".8"/>';
    return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="50" viewBox="0 0 40 50">' +
      '<line x1="' + px + '" y1="2" x2="' + px + '" y2="46" stroke="#fff" stroke-width="4.5" stroke-linecap="round"/>' +
      '<line x1="' + px + '" y1="2" x2="' + px + '" y2="46" stroke="#333" stroke-width="2.2" stroke-linecap="round"/>' +
      '<g style="filter:drop-shadow(0 1px 1.5px rgba(0,0,0,.45))">' + f + '</g>' +
      '<circle cx="' + px + '" cy="46" r="3.6" fill="' + (col || '#e10600') + '" stroke="#fff" stroke-width="1.6"/></svg>';
  }
  // Flags of the same kind within ~25 m: the western one flies left, the eastern one right, so both stay readable.
  // items: [{la, lo, k}] -> array of booleans (true = mirror)
  function rhFlagSides(items) {
    return items.map(function (a, i) {
      return items.some(function (b, j) {
        if (i === j || a.k !== b.k) return false;
        var dx = (b.lo - a.lo) * 111320 * Math.cos(a.la * Math.PI / 180), dy = (b.la - a.la) * 110574;
        return Math.sqrt(dx * dx + dy * dy) < 25 && (dx > 0.01 || (Math.abs(dx) <= 0.01 && j > i));
      });
    });
  }
  // Direction-of-travel chevrons every ~70 m along a stage route
  function arrows(pts, layer) {
    // spacing follows the zoom: about one chevron every 110 px on screen (never closer than 70 m),
    // so zoomed out they don't pile up into a white band over the route
    var R = 6371000, rad = Math.PI / 180, placed = [];
    var mpp = 40075016.686 * Math.cos(pts[0][0] * rad) / Math.pow(2, map.getZoom() + 8);
    var step = Math.max(70, 110 * mpp), next = step / 2, gap = Math.max(40, step * 0.6);
    for (var i = 1; i < pts.length; i++) {
      var a = pts[i - 1], b = pts[i];
      var dx = (b[1] - a[1]) * rad * Math.cos(a[0] * rad) * R, dy = (b[0] - a[0]) * rad * R, d = Math.sqrt(dx * dx + dy * dy);
      if (!d) continue;
      var brg = Math.atan2(dx, dy) / rad;
      while (next <= d) {
        var f = next / d, la = a[0] + (b[0] - a[0]) * f, lo = a[1] + (b[1] - a[1]) * f;
        // laps run over the same road: skip a chevron already drawn here in the same direction
        var dup = placed.some(function (q) {
          var ex = (lo - q[1]) * rad * Math.cos(la * rad) * R, ey = (la - q[0]) * rad * R, db = Math.abs(((brg - q[2]) + 540) % 360 - 180);
          return ex * ex + ey * ey < gap * gap && db < 45;
        });
        next += step;
        if (dup) continue;
        placed.push([la, lo, brg]);
        L.marker([la, lo], {interactive: false, keyboard: false,
          icon: L.divIcon({className: '', iconSize: [18, 18], iconAnchor: [9, 9],
            html: '<svg width="18" height="18" viewBox="0 0 14 14" style="transform:rotate(' + brg.toFixed(0) + 'deg);display:block">' +
                  '<path d="M3 10 L7 4 L11 10" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'})
        }).addTo(layer);
      }
      next -= d;
    }
  }
  function start() {
    var base = L.layerGroup().addTo(map), bounds = [], arrowRoutes = [], arrowLayer = L.layerGroup().addTo(map);
    function drawArrows() { arrowLayer.clearLayers(); arrowRoutes.forEach(function (p) { arrows(p, arrowLayer); }); }
    map.on('zoomend', drawArrows);
    D.areas.forEach(function (a) {
      var c = a.kind === 'parking' ? '#1565c0' : a.kind === 'service' ? '#7b1fa2' : '#f2b705';
      L.polygon(a.pts, {color: c, weight: 2, fillOpacity: .25}).bindTooltip(esc(a.name), {sticky: true}).addTo(base);
    });
    D.lines.forEach(function (l) {
      L.polyline(l.pts, {color: '#1f8a4c', weight: 4, dashArray: '8 6'}).bindTooltip(esc(l.name) + ' (spectator access)', {sticky: true}).addTo(base);
      bounds = bounds.concat(l.pts);
    });
    var allEnds = [];
    D.routes.forEach(function (r) { allEnds.push(r.pts[0], r.pts[r.pts.length - 1]); });
    D.routes.forEach(function (r, si) {
      var geo = rhRouteGeo(r.pts), sl = rhSplitLabel(r.label);
      L.polyline(r.pts, {color: '#0f1720', weight: 10, opacity: .5}).addTo(base);
      L.polyline(r.pts, {color: '#fff', weight: 8, opacity: .9}).addTo(base);
      L.polyline(r.pts, {color: '#e10600', weight: 5}).bindTooltip(esc(r.label) + ': closed road, cars racing', {sticky: true}).addTo(base);
      arrowRoutes.push(r.pts);
      var chip = rhChipSvg(sl.code, sl.name, (geo.len / 1000).toFixed(2) + ' km', '#e10600');
      L.marker(r.pts[0], {interactive: false, keyboard: false, zIndexOffset: 900,
        icon: L.divIcon({className: '', iconSize: [chip.w, chip.h], iconAnchor: [chip.w / 2, chip.h + 54 + si * (chip.h + 4)], html: chip.svg})}).addTo(base);
      // (no 0.5 km distance boards on the fan map: they cluttered it)
      bounds = bounds.concat(r.pts);
    });
    // The page's points (viewing points, service, START / FF) drawn with their own symbols
    function pinFor(p) {
      var n = String(p.point_name || ''), lc = n.toLowerCase(), t = p.point_type;
      if (t === 'stage' || / - start$| - ff\b|flying finish/i.test(n))
      {
        var kind = /start$/i.test(n) ? 'S' : 'FF', mir = !!flagMir[p.__fi], fc = rhSplitLabel(p.stage_name || n).code;
        return L.divIcon({className: '', iconSize: [40, 50], iconAnchor: [mir ? 33 : 7, 46], popupAnchor: [mir ? -12 : 8, -44],
          html: rhFlagSvg(kind, '#e10600', mir, fc === 'SS' ? '' : fc)});
      }
      if (lc.indexOf('parking') >= 0) return badge('P', '#1565c0', '#fff');
      if (t === 'service') return badge('&#128295;', '#7b1fa2', '#fff');
      var m = n.match(/(\d+)\s*$/);
      return badge(m ? m[1] : '&#9733;', '#f2b705', '#111');
    }
    var flagMir = [];
    function draw(points) {
      try { (markers || []).forEach(function (m) { map.removeLayer(m); }); } catch (e) {}
      var out = [];
      flagMir = rhFlagSides((points || []).map(function (p, i) {
        var n = String(p.point_name || ''); p.__fi = i;
        return {la: parseFloat(p.latitude), lo: parseFloat(p.longitude),
                k: (p.point_type === 'stage' || / - start$| - ff\b|flying finish/i.test(n)) ? (/start$/i.test(n) ? 'S' : 'FF') : '-'};
      }));
      (points || []).forEach(function (p) {
        var la = parseFloat(p.latitude), lo = parseFloat(p.longitude);
        if (!la || !lo) return;
        var mk = L.marker([la, lo], {icon: pinFor(p)}).addTo(map);
        mk.bindPopup('<div style="font-family:Inter,system-ui;min-width:200px"><b style="color:#e10600;font-size:1rem">' + esc(p.point_name) + '</b><br>' +
          (p.stage_name ? '<span style="font-size:.8rem">Stage: ' + esc(p.stage_name) + '</span><br>' : '') +
          (p.best_for ? '<span style="font-size:.8rem">' + esc(p.best_for) + '</span><br>' : '') +
          '<hr style="margin:8px 0"><a href="https://www.google.com/maps/dir/?api=1&destination=' + la + ',' + lo + '" target="_blank" rel="noopener" ' +
          'style="background:#e10600;color:#fff;padding:5px 12px;border-radius:20px;text-decoration:none;font-size:.7rem;display:inline-block">GET DIRECTIONS</a></div>');
        out.push(mk);
      });
      try { markers = out; } catch (e) {}
      return out;
    }
    window.updateMapMarkers = draw;
    try { updateMapMarkers = draw; } catch (e) {}
    var pts = (typeof allPoints !== 'undefined' && allPoints) ? allPoints : [];
    draw(pts);
    pts.forEach(function (p) { var la = parseFloat(p.latitude), lo = parseFloat(p.longitude); if (la && lo) bounds.push([la, lo]); });
    if (bounds.length) map.fitBounds(L.latLngBounds(bounds), {padding: [30, 30]});
    drawArrows();
    var lg = L.control({position: 'bottomleft'});
    lg.onAdd = function () {
      var el = L.DomUtil.create('div');
      el.style.cssText = 'background:rgba(255,255,255,.95);color:#111;border-radius:8px;font:12px/1.6 Inter,system-ui,sans-serif;box-shadow:0 1px 5px rgba(0,0,0,.3);max-width:190px';
      var row = function (sw, t) { return '<div style="display:flex;align-items:center;gap:6px">' + sw + t + '</div>'; };
      var dot = function (c) { return '<span style="flex:0 0 12px;width:12px;height:12px;border-radius:3px;background:' + c + ';display:inline-block"></span>'; };
      var body = row('<span style="flex:0 0 16px;height:4px;background:#e10600;display:inline-block"></span>', 'Stage (closed road)') +
        row('<span style="flex:0 0 16px;height:0;border-top:3px dashed #1f8a4c;display:inline-block"></span>', 'Spectator road') +
        row(dot('#f2b705'), 'Viewing point') + row(rhFlagSvg('S').replace('width="40" height="50"', 'width="16" height="20" style="vertical-align:middle"'), 'Stage start') + row(rhFlagSvg('FF').replace('width="40" height="50"', 'width="16" height="20" style="vertical-align:middle"'), 'Flying finish (FF)') +
        row(dot('#1565c0'), 'Parking') + row(dot('#7b1fa2'), 'Service park');
      var open = map.getSize().x >= 600;
      var paint = function () {
        el.innerHTML = '<div data-k style="cursor:pointer;font-weight:700;padding:6px 10px">' + (open ? '&#9662; Map key' : '&#9656; Map key') + '</div>' +
          (open ? '<div style="padding:0 10px 8px">' + body + '</div>' : '');
        el.querySelector('[data-k]').onclick = function () { open = !open; paint(); };
      };
      paint();
      L.DomEvent.disableClickPropagation(el);
      return el;
    };
    lg.addTo(map);
  }
  ready();
})();
