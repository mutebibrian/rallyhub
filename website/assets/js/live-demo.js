/* Live tracking demo: moves the car along the stage route and drives the speed gauge */
(function () {
  var NS = 'http://www.w3.org/2000/svg';
  var ROUTE = [[-10,556],[0,552],[12,541],[24,532],[36,526],[48,522],[60,519],[72,515],[84,512],[96,508],[108,506],[120,507],[138,508],[156,510],[174,511],[192,512],[210,513],[228,511],[246,508],[264,500],[282,488],[296,476],[306,462],[312,446],[316,430],[319,414],[322,398],[326,382],[331,366],[336,350],[345,334],[353,318],[359,302],[359,286],[355,270],[349,254],[344,238],[339,222],[334,206],[329,190],[326,174],[328,158],[334,142],[342,128],[352,114],[362,102],[374,86],[388,70]];
  function el(tag, attrs, parent) { var e = document.createElementNS(NS, tag); for (var k in attrs) e.setAttribute(k, attrs[k]); if (parent) parent.appendChild(e); return e; }
  function arcPath(cx, cy, r, a0, a1) {
    var p0 = [cx + r * Math.cos(a0), cy + r * Math.sin(a0)], p1 = [cx + r * Math.cos(a1), cy + r * Math.sin(a1)];
    return 'M' + p0[0].toFixed(1) + ',' + p0[1].toFixed(1) + ' A' + r + ',' + r + ' 0 ' + (a1 - a0 > Math.PI ? 1 : 0) + ' 1 ' + p1[0].toFixed(1) + ',' + p1[1].toFixed(1);
  }
  function build(box) {
    var svg = el('svg', { viewBox: '0 0 540 919', 'aria-hidden': 'true', class: 'live-demo-svg' }, box);
    // route
    var d = 'M' + ROUTE.map(function (p) { return p.join(','); }).join(' L');
    el('path', { d: d, fill: 'none', stroke: '#2263d6', 'stroke-width': 10, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }, svg);
    var path = el('path', { d: d, fill: 'none', stroke: 'none' }, svg);
    var trail = el('path', { d: d, fill: 'none', stroke: '#7c3aed', 'stroke-width': 4, 'stroke-linecap': 'round', opacity: .85 }, svg);
    // start flag (green arrow) at the stage start
    el('path', { d: 'M222,527 L236,500 L247,527 L235,520 Z', fill: '#22c55e', stroke: '#fff', 'stroke-width': 2 }, svg);
    // car
    var car = el('g', {}, svg);
    var body = el('g', { transform: 'scale(1.35)' }, car);
    el('rect', { x: -27, y: -14, width: 54, height: 28, rx: 9, fill: '#7e22ce', stroke: '#fff', 'stroke-width': 2 }, body);
    el('rect', { x: -10, y: -11, width: 20, height: 22, rx: 4, fill: '#581c87' }, body);
    el('rect', { x: 10, y: -11, width: 7, height: 22, rx: 2, fill: '#c4b5fd', opacity: .9 }, body);
    el('rect', { x: -19, y: -10, width: 5, height: 20, rx: 2, fill: '#c4b5fd', opacity: .7 }, body);
    el('circle', { cx: 0, cy: 0, r: 6.5, fill: '#fff' }, body);
    var t = el('text', { x: 0, y: 3.5, 'text-anchor': 'middle', 'font-size': 9.5, 'font-weight': 800, fill: '#581c87', 'font-family': 'Arial,sans-serif' }, body); t.textContent = '4';
    el('rect', { x: 24, y: -11, width: 3, height: 5, fill: '#fde68a' }, body); el('rect', { x: 24, y: 6, width: 3, height: 5, fill: '#fde68a' }, body);
    el('rect', { x: -27, y: -11, width: 3, height: 5, fill: '#ef4444' }, body); el('rect', { x: -27, y: 6, width: 3, height: 5, fill: '#ef4444' }, body);
    var tag = el('g', {}, svg);
    el('rect', { x: -21, y: -14, width: 42, height: 28, rx: 6, fill: '#111', stroke: '#7e22ce', 'stroke-width': 3 }, tag);
    var tt = el('text', { x: 0, y: 6, 'text-anchor': 'middle', 'font-size': 17, 'font-weight': 800, fill: '#fff', 'font-family': 'Arial,sans-serif' }, tag); tt.textContent = '#4';
    // gauge (covers the still one in the picture)
    var g = el('g', {}, svg), cx = 111, cy = 645, R = 62, A0 = Math.PI * 0.75, A1 = Math.PI * 2.25;
    el('rect', { x: 14, y: 555, width: 194, height: 167, rx: 20, fill: '#18191c' }, g);
    el('path', { d: arcPath(cx, cy, R, A0, A1), fill: 'none', stroke: '#3a3b40', 'stroke-width': 9, 'stroke-linecap': 'round' }, g);
    var prog = el('path', { d: arcPath(cx, cy, R, A0, A0 + 0.01), fill: 'none', stroke: '#e8891c', 'stroke-width': 9, 'stroke-linecap': 'round' }, g);
    for (var v = 0; v <= 200; v += 20) {
      var a = A0 + (A1 - A0) * v / 200, big = v % 40 === 0;
      el('line', { x1: cx + (R - 15) * Math.cos(a), y1: cy + (R - 15) * Math.sin(a), x2: cx + (R - (big ? 24 : 20)) * Math.cos(a), y2: cy + (R - (big ? 24 : 20)) * Math.sin(a), stroke: '#fff', 'stroke-width': big ? 2.5 : 1.5 }, g);
      if (big) { var lt = el('text', { x: cx + (R - 34) * Math.cos(a), y: cy + (R - 34) * Math.sin(a) + 3.5, 'text-anchor': 'middle', 'font-size': 9.5, fill: '#cfd2d8', 'font-family': 'Arial,sans-serif' }, g); lt.textContent = v; }
    }
    var needle = el('g', {}, g);
    el('line', { x1: 0, y1: 0, x2: R - 20, y2: 0, stroke: '#fff', 'stroke-width': 3, 'stroke-linecap': 'round' }, needle);
    el('circle', { cx: cx, cy: cy, r: 6, fill: '#fff' }, g);
    var num = el('text', { x: cx, y: 698, 'text-anchor': 'middle', 'font-size': 22, 'font-weight': 800, fill: '#fff', 'font-family': 'ui-monospace,Menlo,Consolas,monospace' }, g);
    var sub = el('text', { x: cx, y: 714, 'text-anchor': 'middle', 'font-size': 11.5, fill: '#cfd2d8', 'font-family': 'Arial,sans-serif' }, g); sub.textContent = 'km/h · live';
    // status panel (covers the still text in the picture)
    var s = el('g', {}, svg);
    el('rect', { x: 0, y: 760, width: 540, height: 159, fill: '#fff' }, s);
    var lab = el('text', { x: 25, y: 779, 'font-size': 14, 'letter-spacing': 1.5, fill: '#555', 'font-family': 'Arial,sans-serif', 'font-weight': 700 }, s); lab.textContent = 'STATUS';
    var st = el('text', { x: 25, y: 815, 'font-size': 30, 'font-weight': 800, fill: '#111', 'font-family': 'Arial,sans-serif' }, s);
    var sp = el('text', { x: 25, y: 868, 'font-size': 24, 'font-weight': 800, fill: '#111', 'font-family': 'ui-monospace,Menlo,Consolas,monospace' }, s);
    var u1 = el('text', { x: 25, y: 889, 'font-size': 13, 'letter-spacing': 1, fill: '#666', 'font-family': 'Arial,sans-serif' }, s); u1.textContent = 'KM/H';
    var pc = el('text', { x: 125, y: 868, 'font-size': 24, 'font-weight': 800, fill: '#111', 'font-family': 'ui-monospace,Menlo,Consolas,monospace' }, s);
    var u2 = el('text', { x: 125, y: 889, 'font-size': 13, 'letter-spacing': 1, fill: '#666', 'font-family': 'Arial,sans-serif' }, s); u2.textContent = 'PROGRESS';
    var sd = el('text', { x: 280, y: 868, 'font-size': 24, 'font-weight': 800, fill: '#111', 'font-family': 'ui-monospace,Menlo,Consolas,monospace' }, s); sd.textContent = '0/8';
    var u3 = el('text', { x: 280, y: 889, 'font-size': 13, 'letter-spacing': 1, fill: '#666', 'font-family': 'Arial,sans-serif' }, s); u3.textContent = 'STAGES DONE';

    // speed profile: fast on straights, slower in bends
    var L = path.getTotalLength(), N = 300, prof = [];
    function heading(l) { var a = path.getPointAtLength(Math.max(0, l - 4)), b = path.getPointAtLength(Math.min(L, l + 4)); return Math.atan2(b.y - a.y, b.x - a.x); }
    for (var i = 0; i <= N; i++) {
      var l = L * i / N, d1 = heading(Math.min(L, l + 25)) - heading(Math.max(0, l - 25));
      while (d1 > Math.PI) d1 -= 2 * Math.PI; while (d1 < -Math.PI) d1 += 2 * Math.PI;
      prof.push(Math.max(58, 168 - Math.abs(d1) * 150));
    }
    for (var k = 0; k < 6; k++) for (var j = 1; j < N; j++) prof[j] = (prof[j - 1] + prof[j] + prof[j + 1]) / 3;
    var pos = 0, speed = 0, shown = 0, wait = 1.2, last = null, visible = true, reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    trail.setAttribute('stroke-dasharray', L + ' ' + L);
    function draw() {
      var p = path.getPointAtLength(pos), h = heading(pos) * 180 / Math.PI;
      car.setAttribute('transform', 'translate(' + p.x.toFixed(1) + ',' + p.y.toFixed(1) + ') rotate(' + h.toFixed(1) + ')');
      tag.setAttribute('transform', 'translate(' + (p.x + 8).toFixed(1) + ',' + (p.y - 44).toFixed(1) + ')');
      trail.setAttribute('stroke-dashoffset', (L - pos).toFixed(1));
      shown += (speed - shown) * 0.25;
      var v = Math.max(0, Math.min(200, shown)), a = A0 + (A1 - A0) * v / 200;
      needle.setAttribute('transform', 'translate(' + cx + ',' + cy + ') rotate(' + (a * 180 / Math.PI).toFixed(1) + ')');
      prog.setAttribute('d', arcPath(cx, cy, R, A0, Math.max(A0 + 0.01, a)));
      num.textContent = Math.round(v); sp.textContent = Math.round(v);
      pc.textContent = Math.round(pos / L * 100) + '%';
      st.textContent = pos <= 0.5 && wait > 0 ? 'Waiting to start' : (pos >= L - 1 ? 'Finished SS1' : 'On stage · SS1');
    }
    function tick(ts) {
      if (last === null) last = ts;
      var dt = Math.min(0.05, (ts - last) / 1000); last = ts;
      if (visible) {
        if (wait > 0) { wait -= dt; speed = Math.max(0, speed - 120 * dt); if (pos >= L - 1 && wait <= 0) { pos = 0; wait = 1.2; } }
        else {
          var target = prof[Math.min(N, Math.round(pos / L * N))];
          speed += Math.max(-90, Math.min(45, (target - speed) * 2)) * dt;
          pos += speed * dt * 0.42;            // map units per (km/h · s), tuned for a ~14 s run
          if (pos >= L) { pos = L; wait = 2.2; }
        }
        draw();
      }
      requestAnimationFrame(tick);
    }
    if (reduce) { pos = L * 0.55; speed = shown = 96; wait = 0; draw(); return; }
    if ('IntersectionObserver' in window) new IntersectionObserver(function (es) { visible = es[0].isIntersecting; if (visible) last = null; }).observe(box);
    draw(); requestAnimationFrame(tick);
  }
  function init() { Array.prototype.forEach.call(document.querySelectorAll('[data-live-demo]'), build); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
