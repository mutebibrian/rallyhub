#!/usr/bin/env python3
"""
1. Removes the bottom-left stage-lb-panel overlay
2. Wires marshal leaderboard data into the existing right sidebar #leaderboard div
"""

php_path = '/var/www/html/index.php'
content = open(php_path, 'rb').read()

# ── Remove old bottom-left panel CSS block ────────────────────────────────────
css_start = b'\n<style>\n#stage-lb-panel {'
css_end   = b'</style>\n'
if css_start in content:
    s = content.find(css_start)
    e = content.find(css_end, s) + len(css_end)
    content = content[:s] + content[e:]
    print("Removed stage-lb-panel CSS.")

# ── Remove old bottom-left panel HTML block ───────────────────────────────────
html_start = b'\n<!-- Stage Leaderboard Panel -->'
html_end   = b'<!-- /Stage Leaderboard -->\n'
if html_start in content:
    s = content.find(html_start)
    e = content.find(html_end, s) + len(html_end)
    content = content[:s] + content[e:]
    print("Removed stage-lb-panel HTML.")

# ── Remove old bottom-left panel JS block ────────────────────────────────────
js_start = b'\n<script>\n// Stage Leaderboard JS\n'
js_end   = b'// End Stage Leaderboard JS\n</script>\n'
if js_start in content:
    s = content.find(js_start)
    e = content.find(js_end, s) + len(js_end)
    content = content[:s] + content[e:]
    print("Removed stage-lb-panel JS.")

# ── New JS: populate right sidebar #leaderboard ──────────────────────────────
new_js = (
    b'\n<script>\n'
    b'// Marshal Stage Leaderboard (right sidebar)\n'
    b'(function(){\n'
    b'\n'
    b'  function fmtTime(secs) {\n'
    b'    if (!secs) return "--:--";\n'
    b'    var s = parseFloat(secs);\n'
    b'    var m = Math.floor(s / 60);\n'
    b'    var sec = (s - m * 60).toFixed(2);\n'
    b'    return m + ":" + (sec < 10 ? "0" : "") + sec;\n'
    b'  }\n'
    b'\n'
    b'  function renderLeaderboard(sectionId) {\n'
    b'    var lb = document.getElementById("leaderboard");\n'
    b'    if (!lb || !sectionId) return;\n'
    b'    lb.innerHTML = \'<div style="color:var(--mist);text-align:center;padding:16px">Loading...</div>\';\n'
    b'    fetch("/get_stage_leaderboard.php?action=leaderboard&section_id=" + sectionId)\n'
    b'      .then(function(r){ return r.json(); })\n'
    b'      .then(function(d){\n'
    b'        var rows = d.results || [];\n'
    b'        var html = \'<select id="lb-stage-sel" style="width:100%;margin-bottom:8px;padding:5px 8px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);font-size:12px;">\';\n'
    b'        // re-use existing options (preserve select)\n'
    b'        var existingSel = document.getElementById("lb-stage-sel");\n'
    b'        var existingOpts = existingSel ? existingSel.innerHTML : "";\n'
    b'        html = \'<select id="lb-stage-sel" style="width:100%;margin-bottom:8px;padding:5px 8px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);font-size:12px;">\' + existingOpts + \'</select>\';\n'
    b'        if (!rows.length) {\n'
    b'          lb.innerHTML = html + \'<div style="color:var(--mist);text-align:center;padding:16px">No results for this stage</div>\';\n'
    b'          rewireSel(sectionId);\n'
    b'          return;\n'
    b'        }\n'
    b'        html += \'<div style="overflow-y:auto;max-height:280px;">\';\n'
    b'        html += \'<table style="width:100%;border-collapse:collapse;font-size:11px;">\';\n'
    b'        html += \'<thead><tr style="background:var(--surface-alt,#f5f5f5);">\';\n'
    b'        html += \'<th style="padding:5px 4px;text-align:left">#</th>\';\n'
    b'        html += \'<th style="padding:5px 4px;text-align:left">Car</th>\';\n'
    b'        html += \'<th style="padding:5px 4px;text-align:left">Driver</th>\';\n'
    b'        html += \'<th style="padding:5px 4px;text-align:left">Class</th>\';\n'
    b'        html += \'<th style="padding:5px 4px;text-align:right">Time</th>\';\n'
    b'        html += \'<th style="padding:5px 4px;text-align:right">Gap</th>\';\n'
    b'        html += \'</tr></thead><tbody>\';\n'
    b'        rows.forEach(function(r){\n'
    b'          var dnf = r.is_dnf ? \'style="color:#ef5350"\' : "";\n'
    b'          html += "<tr>";\n'
    b'          html += \'<td style="padding:4px;font-weight:700;color:var(--rally-orange)">\' + (r.is_dnf ? "-" : r.pos) + \'</td>\';\n'
    b'          html += \'<td style="padding:4px;font-weight:600">\' + r.car_number + \'</td>\';\n'
    b'          html += \'<td style="padding:4px;\' + (r.is_dnf ? \'color:#ef5350\' : \'\') + \'">\' + r.driver_name;\n'
    b'          if (r.co_driver_name) html += \'<br><span style="color:var(--mist);font-size:10px">\' + r.co_driver_name + \'</span>\';\n'
    b'          html += \'</td>\';\n'
    b'          html += \'<td style="padding:4px;font-size:10px;color:var(--mist)">\' + r.class_cat + \'</td>\';\n'
    b'          html += \'<td style="padding:4px;text-align:right;font-weight:600;font-family:monospace;\' + (r.is_dnf ? \'color:#ef5350\' : \'color:var(--rally-orange)\') + \'">\' + r.time_str + \'</td>\';\n'
    b'          html += \'<td style="padding:4px;text-align:right;color:var(--mist)">\' + r.gap_str + \'</td>\';\n'
    b'          html += "</tr>";\n'
    b'        });\n'
    b'        html += \'</tbody></table></div>\';\n'
    b'        lb.innerHTML = html;\n'
    b'        rewireSel(sectionId);\n'
    b'      })\n'
    b'      .catch(function(){ lb.innerHTML = \'<div style="color:#ef5350;text-align:center;padding:16px">Error loading results</div>\'; });\n'
    b'  }\n'
    b'\n'
    b'  function rewireSel(activeSectionId) {\n'
    b'    var sel = document.getElementById("lb-stage-sel");\n'
    b'    if (!sel) return;\n'
    b'    if (activeSectionId) {\n'
    b'      Array.from(sel.options).forEach(function(o){ if (o.value == activeSectionId) o.selected = true; });\n'
    b'    }\n'
    b'    sel.onchange = function(){ renderLeaderboard(this.value); };\n'
    b'  }\n'
    b'\n'
    b'  window.loadMarshalLeaderboard = function(eventId) {\n'
    b'    var lb = document.getElementById("leaderboard");\n'
    b'    if (!lb) return;\n'
    b'    if (!eventId) {\n'
    b'      lb.innerHTML = \'<div style="color:var(--mist);text-align:center;padding:20px 0">Select an event</div>\';\n'
    b'      return;\n'
    b'    }\n'
    b'    lb.innerHTML = \'<div style="color:var(--mist);text-align:center;padding:16px">Loading stages...</div>\';\n'
    b'    fetch("/get_stage_leaderboard.php?action=sections&event_id=" + eventId)\n'
    b'      .then(function(r){ return r.json(); })\n'
    b'      .then(function(d){\n'
    b'        var secs = d.sections || [];\n'
    b'        if (!secs.length) {\n'
    b'          lb.innerHTML = \'<div style="color:var(--mist);text-align:center;padding:16px">No marshal results yet</div>\';\n'
    b'          return;\n'
    b'        }\n'
    b'        var html = \'<select id="lb-stage-sel" style="width:100%;margin-bottom:8px;padding:5px 8px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);font-size:12px;">\';\n'
    b'        html += \'<option value="">-- Select Stage --</option>\';\n'
    b'        secs.forEach(function(s){\n'
    b'          html += \'<option value="\' + s.id + \'">\' + s.section_code + \' - \' + s.section_name + \' (\' + s.result_count + \' cars)</option>\';\n'
    b'        });\n'
    b'        html += \'</select>\';\n'
    b'        html += \'<div style="color:var(--mist);text-align:center;font-size:11px;padding:12px">Select a stage above</div>\';\n'
    b'        lb.innerHTML = html;\n'
    b'        rewireSel(null);\n'
    b'        // Auto-load first stage\n'
    b'        renderLeaderboard(secs[0].id);\n'
    b'      })\n'
    b'      .catch(function(){\n'
    b'        lb.innerHTML = \'<div style="color:#ef5350;text-align:center;padding:16px">Error loading stages</div>\';\n'
    b'      });\n'
    b'  };\n'
    b'\n'
    b'  // Hook into event selector\n'
    b'  document.addEventListener("DOMContentLoaded", function(){\n'
    b'    var evSel = document.getElementById("eventSelector");\n'
    b'    if (evSel) {\n'
    b'      evSel.addEventListener("change", function(){ window.loadMarshalLeaderboard(this.value); });\n'
    b'      setTimeout(function(){ window.loadMarshalLeaderboard(evSel.value); }, 800);\n'
    b'    }\n'
    b'  });\n'
    b'\n'
    b'})();\n'
    b'// End Marshal Stage Leaderboard\n'
    b'</script>\n'
)

marker = b'</body>'
if marker not in content:
    marker = b'</html>'
idx = content.rfind(marker)
content = content[:idx] + new_js + content[idx:]
open(php_path, 'wb').write(content)
print("SUCCESS: Right sidebar #leaderboard now shows marshal results.")
print("Bottom-left overlay panel removed.")
