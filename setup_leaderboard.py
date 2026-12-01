#!/usr/bin/env python3
"""
Adds a Stage Leaderboard panel to the rally map.
1. Creates /var/www/html/get_stage_leaderboard.php
2. Patches index.php to show the leaderboard panel on the map
"""
import os

# ── 1. PHP endpoint ───────────────────────────────────────────────────────────
php = r"""<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$pdo = new PDO('mysql:host=localhost;dbname=waltvdzj_timing;charset=utf8',
    'walts_user', 'WaltsRally2026!',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$action = $_GET['action'] ?? 'sections';
$event_id = intval($_GET['event_id'] ?? 0);
$section_id = intval($_GET['section_id'] ?? 0);

// Return list of sections that have results for this event
if ($action === 'sections') {
    // rhl_sections has no event_id, but section IDs for the event
    // come from rhl_ff_times. Get sections that have results,
    // filtered by rally_section_id if event_id known.
    $sql = "
        SELECT DISTINCT s.id, s.section_code, s.section_name, s.distance_km,
               COUNT(f.id) as result_count
        FROM rhl_sections s
        JOIN rhl_ff_times f ON f.section_id = s.id
        WHERE s.id IN (
            SELECT DISTINCT section_id FROM rhl_ff_times
        )
    ";
    if ($event_id) {
        // Filter via rally_section_id linkage
        $sql .= " AND s.rally_section_id IN (
            SELECT id FROM rally_sections WHERE event_id = $event_id
        )";
    }
    $sql .= " GROUP BY s.id ORDER BY s.id";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['sections' => $rows]);
    exit;
}

// Return leaderboard for a section
if ($action === 'leaderboard' && $section_id) {
    $sql = "
        SELECT
            f.car_number,
            COALESCE(c.driver_name, CONCAT('Car #', f.car_number)) as driver_name,
            COALESCE(c.co_driver_name, '') as co_driver_name,
            COALESCE(c.class_category, '') as class_cat,
            f.elapsed_seconds,
            f.is_dnf,
            f.is_jump_start,
            f.status,
            s.section_code,
            s.section_name,
            s.distance_km
        FROM rhl_ff_times f
        LEFT JOIN cars c ON c.car_number = f.car_number
        LEFT JOIN rhl_sections s ON s.id = f.section_id
        WHERE f.section_id = ?
        ORDER BY f.is_dnf ASC, f.elapsed_seconds ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$section_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Add position and gap
    $leader = null;
    foreach ($rows as $i => &$r) {
        $r['pos'] = $i + 1;
        $secs = (float)$r['elapsed_seconds'];
        if ($r['is_dnf']) {
            $r['time_str'] = 'DNF';
            $r['gap_str'] = '';
        } else {
            $m = floor($secs / 60);
            $s = $secs - $m * 60;
            $r['time_str'] = sprintf('%d:%05.2f', $m, $s);
            if ($leader === null) {
                $leader = $secs;
                $r['gap_str'] = '';
            } else {
                $gap = $secs - $leader;
                $r['gap_str'] = '+' . number_format($gap, 1) . 's';
            }
        }
    }
    echo json_encode(['results' => $rows]);
    exit;
}

echo json_encode(['error' => 'Invalid request']);
"""
with open('/var/www/html/get_stage_leaderboard.php', 'w') as f:
    f.write(php)
print("Created get_stage_leaderboard.php")

# ── 2. Patch index.php — inject leaderboard panel + JS ───────────────────────
php_path = '/var/www/html/index.php'
content = open(php_path, 'rb').read()

# Remove old leaderboard injection if present
for sig in [b'<!-- Stage Leaderboard Panel -->', b'id="stage-leaderboard-panel"']:
    if sig in content:
        # Find the surrounding block
        start = content.rfind(b'\n<!-- Stage Leaderboard', 0, content.find(sig))
        end   = content.find(b'<!-- /Stage Leaderboard -->', content.find(sig))
        if start != -1 and end != -1:
            end += len(b'<!-- /Stage Leaderboard -->\n')
            content = content[:start] + content[end:]
            print("Removed old leaderboard block.")
        break

# Remove old leaderboard script if present
for sig in [b'// Stage Leaderboard JS', b'window.loadLeaderboard']:
    if sig in content:
        s = content.rfind(b'\n<script>\n// Stage Leaderboard', 0, content.find(sig))
        e = content.find(b'</script>', content.find(sig)) + len(b'</script>') + 1
        if s != -1:
            content = content[:s] + content[e:]
            print("Removed old leaderboard script.")
        break

# Build leaderboard CSS + HTML panel as ASCII bytes
panel_html = (
    b'\n<!-- Stage Leaderboard Panel -->\n'
    b'<style>\n'
    b'#stage-lb-panel {\n'
    b'  position:fixed; bottom:20px; left:10px; z-index:1000;\n'
    b'  background:rgba(10,10,30,0.93); color:#fff;\n'
    b'  border-radius:10px; padding:10px 14px;\n'
    b'  font-family:Arial,sans-serif; font-size:12px;\n'
    b'  min-width:300px; max-width:380px;\n'
    b'  box-shadow:0 4px 20px rgba(0,0,0,0.5);\n'
    b'  max-height:420px; display:flex; flex-direction:column;\n'
    b'}\n'
    b'#stage-lb-panel h3 { margin:0 0 6px; font-size:13px; color:#FFD700; letter-spacing:.5px; }\n'
    b'#stage-lb-select { width:100%; background:#1a1a3a; color:#fff; border:1px solid #444;\n'
    b'  border-radius:5px; padding:4px 6px; font-size:12px; margin-bottom:8px; }\n'
    b'#stage-lb-table-wrap { overflow-y:auto; flex:1; }\n'
    b'#stage-lb-table { width:100%; border-collapse:collapse; font-size:11px; }\n'
    b'#stage-lb-table th { background:#1a1a4a; color:#aaa; padding:4px 5px;\n'
    b'  text-align:left; position:sticky; top:0; }\n'
    b'#stage-lb-table td { padding:4px 5px; border-bottom:1px solid #222; }\n'
    b'#stage-lb-table tr:hover td { background:rgba(255,255,255,0.05); }\n'
    b'.lb-pos { color:#FFD700; font-weight:bold; width:22px; }\n'
    b'.lb-time { font-weight:bold; color:#4fc3f7; }\n'
    b'.lb-gap { color:#aaa; }\n'
    b'.lb-dnf { color:#ef5350; }\n'
    b'.lb-class { color:#80cbc4; font-size:10px; }\n'
    b'</style>\n'
    b'\n'
    b'<div id="stage-lb-panel">\n'
    b'  <h3>&#127942; Stage Leaderboard</h3>\n'
    b'  <select id="stage-lb-select"><option value="">-- Select Stage --</option></select>\n'
    b'  <div id="stage-lb-table-wrap">\n'
    b'    <table id="stage-lb-table">\n'
    b'      <thead><tr>\n'
    b'        <th>#</th><th>Car</th><th>Driver</th><th>Class</th>\n'
    b'        <th>Time</th><th>Gap</th>\n'
    b'      </tr></thead>\n'
    b'      <tbody id="stage-lb-body"><tr><td colspan="6" style="color:#666;text-align:center">Select a stage above</td></tr></tbody>\n'
    b'    </table>\n'
    b'  </div>\n'
    b'</div>\n'
    b'<!-- /Stage Leaderboard -->\n'
)

# Build leaderboard JS as ASCII bytes
lb_js = (
    b'\n<script>\n'
    b'// Stage Leaderboard JS\n'
    b'(function(){\n'
    b'  function loadSections(eventId) {\n'
    b'    var url = "/get_stage_leaderboard.php?action=sections";\n'
    b'    if (eventId) url += "&event_id=" + eventId;\n'
    b'    fetch(url).then(function(r){return r.json();}).then(function(d){\n'
    b'      var sel = document.getElementById("stage-lb-select");\n'
    b'      sel.innerHTML = \'<option value="">-- Select Stage --</option>\';\n'
    b'      (d.sections||[]).forEach(function(s){\n'
    b'        var o = document.createElement("option");\n'
    b'        o.value = s.id;\n'
    b'        o.text = s.section_code + " - " + s.section_name + " (" + s.result_count + " cars)";\n'
    b'        sel.appendChild(o);\n'
    b'      });\n'
    b'    }).catch(function(e){ console.warn("leaderboard sections:", e); });\n'
    b'  }\n'
    b'\n'
    b'  window.loadLeaderboard = function(sectionId) {\n'
    b'    if (!sectionId) return;\n'
    b'    var body = document.getElementById("stage-lb-body");\n'
    b'    body.innerHTML = \'<tr><td colspan="6" style="color:#666;text-align:center">Loading...</td></tr>\';\n'
    b'    fetch("/get_stage_leaderboard.php?action=leaderboard&section_id=" + sectionId)\n'
    b'      .then(function(r){return r.json();})\n'
    b'      .then(function(d){\n'
    b'        var rows = d.results || [];\n'
    b'        if (!rows.length) {\n'
    b'          body.innerHTML = \'<tr><td colspan="6" style="color:#666;text-align:center">No results yet</td></tr>\';\n'
    b'          return;\n'
    b'        }\n'
    b'        var html = "";\n'
    b'        rows.forEach(function(r){\n'
    b'          var dnfClass = r.is_dnf ? " lb-dnf" : "";\n'
    b'          html += "<tr>";\n'
    b'          html += "<td class=\'lb-pos\'>" + (r.is_dnf ? "-" : r.pos) + "</td>";\n'
    b'          html += "<td>" + r.car_number + "</td>";\n'
    b'          html += "<td class=\'" + dnfClass + "\'>" + r.driver_name;\n'
    b'          if (r.co_driver_name) html += "<br><span style=\'color:#888\'>" + r.co_driver_name + "</span>";\n'
    b'          html += "</td>";\n'
    b'          html += "<td class=\'lb-class\'>" + r.class_cat + "</td>";\n'
    b'          html += "<td class=\'lb-time" + dnfClass + "\'>" + r.time_str + "</td>";\n'
    b'          html += "<td class=\'lb-gap\'>" + r.gap_str + "</td>";\n'
    b'          html += "</tr>";\n'
    b'        });\n'
    b'        body.innerHTML = html;\n'
    b'      })\n'
    b'      .catch(function(e){\n'
    b'        body.innerHTML = \'<tr><td colspan="6" style="color:#ef5350">Error loading results</td></tr>\';\n'
    b'      });\n'
    b'  };\n'
    b'\n'
    b'  // Wire up section selector\n'
    b'  document.addEventListener("DOMContentLoaded", function(){\n'
    b'    var sel = document.getElementById("stage-lb-select");\n'
    b'    if (sel) sel.addEventListener("change", function(){ window.loadLeaderboard(this.value); });\n'
    b'    // Load sections for current event after a short delay\n'
    b'    setTimeout(function(){\n'
    b'      var evSel = document.getElementById("eventSelector");\n'
    b'      loadSections(evSel ? evSel.value : "");\n'
    b'    }, 1000);\n'
    b'  });\n'
    b'\n'
    b'  // Reload sections when event changes\n'
    b'  document.addEventListener("DOMContentLoaded", function(){\n'
    b'    var evSel = document.getElementById("eventSelector");\n'
    b'    if (evSel) evSel.addEventListener("change", function(){\n'
    b'      loadSections(this.value);\n'
    b'      document.getElementById("stage-lb-body").innerHTML =\n'
    b'        \'<tr><td colspan="6" style="color:#666;text-align:center">Select a stage above</td></tr>\';\n'
    b'    });\n'
    b'  });\n'
    b'})();\n'
    b'// End Stage Leaderboard JS\n'
    b'</script>\n'
)

# Inject panel before </body>
body_marker = b'</body>'
if body_marker not in content:
    body_marker = b'</html>'
idx = content.rfind(body_marker)
content = content[:idx] + panel_html + lb_js + content[idx:]

open(php_path, 'wb').write(content)
print("SUCCESS: Stage leaderboard panel added to index.php")
print()
print("Leaderboard shows:")
print("  - Stage selector (sections that have marshal results)")
print("  - Car#, Driver, Co-driver, Class, Time, Gap to leader")
print("  - Updates when event selector changes")
