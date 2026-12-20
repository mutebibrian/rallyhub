/* roadbook_tulip.js — tulip model and drawing for the road book builder.
 * Mirrors rb_tulip_geometry()/rb_tulip_svg() in roadbook_lib.php; keep the two in step.
 * Model: { exit: deg, roads: [deg...], marks: [deg...], island: bool, kind: 'normal'|'ff'|'stop' }
 * Angles clockwise from straight ahead: 0 straight, 90 right, -90 left, ±180 back. */
(function (g) {
  function f(n) { return (Math.round(n * 100) / 100).toString(); }
  function rad(d) { return d * Math.PI / 180; }

  var EXIT = {straight:0, slight_left:-20, slight_right:20, easy_left:-45, easy_right:45, keep_left:-25, keep_right:25,
    medium_left:-80, medium_right:80, tight_left:-120, tight_right:120, hairpin_left:-165, hairpin_right:165,
    t_left:-90, t_right:90, t_straight:0, crossroads_left:-90, crossroads_right:90, crossroads_straight:0,
    roundabout_left:-90, roundabout_right:90};
  var ROADS = {t_left:[90], t_right:[-90], t_straight:[-90,90], crossroads_left:[0,90], crossroads_right:[0,-90],
    crossroads_straight:[-90,90], keep_left:[25], keep_right:[-25]};

  function legacy(type) {
    var t = String(type || '').toLowerCase();
    return { exit: EXIT[t] || 0, roads: (ROADS[t] || []).slice(), marks: [], island: t.indexOf('roundabout') === 0,
             kind: (t === 'finish' || t === 'ff') ? 'ff' : ((t === 'tc' || t === 'stop') ? 'stop' : 'normal') };
  }
  function norm(m) {
    m = m || {};
    return { exit: Math.max(-180, Math.min(180, +m.exit || 0)), roads: (m.roads || []).map(Number), marks: (m.marks || []).map(Number),
             island: !!m.island, kind: (m.kind === 'ff' || m.kind === 'stop') ? m.kind : 'normal' };
  }
  function name(m) {
    if (m.kind === 'ff') return 'finish';
    if (m.kind === 'stop') return 'stop';
    var a = m.exit, x = Math.abs(a), s = a < 0 ? 'left' : 'right';
    if (x >= 150) return 'hairpin_' + s;
    if (x >= 100) return 'tight_' + s;
    if (x >= 55) return 'medium_' + s;
    if (x >= 25) return 'easy_' + s;
    if (x >= 10) return 'slight_' + s;
    return 'straight';
  }

  function geom(m, W, H) {
    W = W || 160; H = H || 120;
    var a = Math.max(-180, Math.min(180, +m.exit || 0)), hair = Math.abs(a) > 112, s = a < 0 ? -1 : 1;
    var jx = W / 2 - (hair ? s * 13 : 0), jy = H * 0.50, dot = [jx, H * 0.84];
    var u = [Math.sin(rad(a)), -Math.cos(rad(a))];
    var path = 'M ' + f(dot[0]) + ' ' + f(dot[1]) + ' L ' + f(jx) + ' ' + f(jy), island = null, ex, ey;
    if (hair) {
      var ax = jx + s * 26, top = jy - 46, bx = ax, by = jy - 8;
      ex = bx + 18 * u[0]; ey = by + 18 * u[1];
      path += ' C ' + f(jx) + ' ' + f(top) + ' ' + f(ax) + ' ' + f(top) + ' ' + f(bx) + ' ' + f(by) + ' L ' + f(ex) + ' ' + f(ey);
      if (m.island) island = [jx + s * 13, jy - 19, 7.5, 7];
    } else {
      var L = 36; ex = jx + L * u[0]; ey = jy + L * u[1];
      if (Math.abs(a) < 4) path += ' L ' + f(ex) + ' ' + f(ey);
      else {
        var k1 = Math.min(18, 6 + Math.abs(a) / 8);
        path += ' C ' + f(jx) + ' ' + f(jy - k1) + ' ' + f(ex - 12 * u[0]) + ' ' + f(ey - 12 * u[1]) + ' ' + f(ex) + ' ' + f(ey);
      }
      if (m.island) island = [jx, jy, 9, 7.5];
    }
    var tip = [ex + 8 * u[0], ey + 8 * u[1]], p = [-u[1], u[0]];
    var arrow = f(tip[0]) + ',' + f(tip[1]) + ' ' + f(ex + 4.6 * p[0]) + ',' + f(ey + 4.6 * p[1]) + ' ' + f(ex - 4.6 * p[0]) + ',' + f(ey - 4.6 * p[1]);
    var roads = (m.roads || []).map(function (r) {
      var v = [Math.sin(rad(r)), -Math.cos(rad(r))], r0 = (island && !hair) ? 9 : 0;
      return [jx + r0 * v[0], jy + r0 * v[1], jx + 32 * v[0], jy + 32 * v[1]];
    });
    var marks = (m.marks || []).map(function (r) { return [jx + 30 * Math.sin(rad(r)), jy - 30 * Math.cos(rad(r))]; });
    return { path: path, arrow: arrow, dot: dot, roads: roads, island: island, marks: marks, j: [jx, jy], end: [ex, ey], hair: hair };
  }

  function svg(m, num, boxDist, W, H, extra) {
    W = W || 160; H = H || 120; m = norm(m);
    var o = '<svg xmlns="http://www.w3.org/2000/svg" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '">';
    o += '<rect x="0" y="0" width="' + W + '" height="' + H + '" fill="' + (m.kind === 'stop' ? '#fff' : '#808080') + '"/>';
    if (m.kind === 'stop') {
      var cx = W / 2, cy = H / 2 - 6;
      o += '<circle cx="' + cx + '" cy="' + cy + '" r="27" fill="#e3262f" stroke="#3a3a3a" stroke-width="2.2"/>' +
           '<text x="' + cx + '" y="' + (cy + 6.5) + '" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-weight="bold" font-size="18" fill="#e3262f" stroke="#4a0508" stroke-width="1.1" letter-spacing="0.5">STOP</text>';
    } else {
      var gm = geom(m, W, H);
      gm.roads.forEach(function (r) { o += '<line x1="' + f(r[0]) + '" y1="' + f(r[1]) + '" x2="' + f(r[2]) + '" y2="' + f(r[3]) + '" stroke="#000" stroke-width="2.6" stroke-linecap="round"/>'; });
      o += '<path d="' + gm.path + '" fill="none" stroke="#000" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>';
      if (gm.island) o += '<ellipse cx="' + f(gm.island[0]) + '" cy="' + f(gm.island[1]) + '" rx="' + gm.island[2] + '" ry="' + gm.island[3] + '" fill="#fff" stroke="#000" stroke-width="2.2"/>';
      gm.marks.forEach(function (c) { o += '<ellipse cx="' + f(c[0]) + '" cy="' + f(c[1]) + '" rx="8" ry="7" fill="#fff" stroke="#000" stroke-width="2.2"/>'; });
      o += '<polygon points="' + gm.arrow + '" fill="#000"/><circle cx="' + f(gm.dot[0]) + '" cy="' + f(gm.dot[1]) + '" r="3.6" fill="#000"/>';
    }
    if (num != null) o += '<rect x="0.6" y="' + (H - 15.6) + '" width="19" height="15" fill="#fff" stroke="#000" stroke-width="1.2"/>' +
      '<text x="10" y="' + (H - 4.2) + '" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-weight="bold" font-size="9.5">' + (num | 0) + '</text>';
    if (boxDist != null && m.kind !== 'stop') o += '<text x="' + (W - 3) + '" y="' + (H - 3.5) + '" text-anchor="end" font-family="Verdana,Arial,Helvetica,sans-serif" font-weight="bold" font-size="14.5">' + (+boxDist).toFixed(2) + '</text>';
    return o + (extra || '') + '</svg>';
  }

  /** Angle (deg, clockwise from straight ahead) of a point relative to the junction. */
  function angleAt(m, x, y, W, H) {
    var gm = geom(norm(m), W, H), dx = x - gm.j[0], dy = y - gm.j[1];
    return Math.atan2(dx, -dy) * 180 / Math.PI;
  }

  g.RB = { legacy: legacy, norm: norm, name: name, geom: geom, svg: svg, angleAt: angleAt };
})(window);
