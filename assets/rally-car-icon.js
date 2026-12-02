/**
 * Rally Hub — top-down rally car marker.
 *
 *   rallyCarSvg(number, colour, angleDeg)  → SVG markup (string)
 *   rallyCarIconUrl(number, colour, angle) → data: URL for <img> / Google Maps icons
 *
 * The car points "up" at angle 0 and is rotated around the centre of a
 * 140×140 canvas (car + arrow rotate; the number badge underneath stays upright), so it can turn to any heading without clipping.
 */
(function (global) {
  function shade(hex, pct) {            // darken (pct<0) or lighten (pct>0) a #rrggbb colour
    var n = parseInt(hex.replace('#', ''), 16);
    var r = n >> 16, g = (n >> 8) & 255, b = n & 255;
    var t = pct < 0 ? 0 : 255, p = Math.abs(pct);
    r = Math.round((t - r) * p) + r; g = Math.round((t - g) * p) + g; b = Math.round((t - b) * p) + b;
    return '#' + ((1 << 24) + (r << 16) + (g << 8) + b).toString(16).slice(1);
  }
  var seq = 0;
  function esc(s) { return String(s == null ? '' : s).replace(/[<>&'"]/g, ''); }

  function rallyCarSvg(number, colour, angle) {
    var c  = /^#[0-9a-f]{6}$/i.test(colour || '') ? colour : '#D9831E';
    var dk = shade(c, -0.45), md = shade(c, -0.18), lt = shade(c, 0.35);
    var num = esc(number).slice(0, 3);
    var fs = num.length >= 3 ? 5.2 : 6.6;
    angle = +angle || 0;
    var id = 'rc' + (++seq);
    // Car drawn in a 100x100 box, nose up, ~30 wide x 64 long (real hatchback proportions).
    var label = '#' + num, lw = 14 + label.length * 10.6;
    return "<svg xmlns='http://www.w3.org/2000/svg' width='140' height='140' viewBox='0 0 140 140'>" +
      "<defs>" +
        // paint: dark edges, bright crown -> rounded, glossy body
        "<linearGradient id='" + id + "p' x1='0' x2='1'><stop offset='0' stop-color='" + dk + "'/><stop offset='.18' stop-color='" + md + "'/><stop offset='.5' stop-color='" + lt + "'/><stop offset='.82' stop-color='" + md + "'/><stop offset='1' stop-color='" + dk + "'/></linearGradient>" +
        // tinted glass with a sky reflection
        "<linearGradient id='" + id + "g' x1='0' y1='0' x2='1' y2='1'><stop offset='0' stop-color='#5b7088'/><stop offset='.35' stop-color='#1c2836'/><stop offset='1' stop-color='#0a1018'/></linearGradient>" +
        // soft ground shadow
        "<radialGradient id='" + id + "s'><stop offset='.55' stop-color='#000' stop-opacity='.45'/><stop offset='1' stop-color='#000' stop-opacity='0'/></radialGradient>" +
        // tyre tread
        "<linearGradient id='" + id + "t' x1='0' x2='1'><stop offset='0' stop-color='#0c0c0c'/><stop offset='.5' stop-color='#2e2e2e'/><stop offset='1' stop-color='#0c0c0c'/></linearGradient>" +
      "</defs>" +
      "<g transform='translate(20 12) rotate(" + angle + " 50 50)'>" +
        // green direction arrow ahead of the nose
        "<path d='M50 -1 L61 15.5 L50 11.2 L39 15.5 Z' fill='#22c55e' stroke='#fff' stroke-width='1.6' stroke-linejoin='round'/>" +
        "<ellipse cx='51.5' cy='52' rx='21' ry='38' fill='url(#" + id + "s)'/>" +
        // wheels (mostly hidden under the arches)
        "<rect x='33.2' y='26' width='5' height='11' rx='1.6' fill='url(#" + id + "t)'/><rect x='61.8' y='26' width='5' height='11' rx='1.6' fill='url(#" + id + "t)'/>" +
        "<rect x='33.2' y='64' width='5' height='11' rx='1.6' fill='url(#" + id + "t)'/><rect x='61.8' y='64' width='5' height='11' rx='1.6' fill='url(#" + id + "t)'/>" +
        // body shell: front bumper, wide arches, tapered cabin, square rear
        "<path d='M41 18.5 C44 17.2 56 17.2 59 18.5 C62.5 19.8 64.3 22.5 64.7 26 L65.2 37 C65.3 39.5 64 40.6 63.6 43 L63.6 60 C64 62 65.3 63 65.2 65.5 L64.8 75 C64.6 79.8 62.5 82 59.5 82.6 L40.5 82.6 C37.5 82 35.4 79.8 35.2 75 L34.8 65.5 C34.7 63 36 62 36.4 60 L36.4 43 C36 40.6 34.7 39.5 34.8 37 L35.3 26 C35.7 22.5 37.5 19.8 41 18.5 Z' fill='url(#" + id + "p)'/>" +
        // front splitter + light pod (4 spot lamps)
        "<path d='M40 18.6 C45 17.4 55 17.4 60 18.6 L59.4 20 C54.8 19 45.2 19 40.6 20 Z' fill='#111'/>" +
        "<rect x='41.5' y='20.6' width='17' height='3.4' rx='1.4' fill='#141414'/>" +
        "<circle cx='44' cy='22.3' r='1.25' fill='#fffbe0'/><circle cx='48.2' cy='22.3' r='1.25' fill='#fffbe0'/><circle cx='51.8' cy='22.3' r='1.25' fill='#fffbe0'/><circle cx='56' cy='22.3' r='1.25' fill='#fffbe0'/>" +
        // bonnet: central vent + louvres
        "<path d='M46.5 27 L53.5 27 L52.8 33 L47.2 33 Z' fill='#151515' opacity='.85'/>" +
        "<g stroke='#111' stroke-width='.55' opacity='.7'><line x1='39.5' y1='28' x2='42.5' y2='28'/><line x1='39.5' y1='29.6' x2='42.5' y2='29.6'/><line x1='39.5' y1='31.2' x2='42.5' y2='31.2'/><line x1='57.5' y1='28' x2='60.5' y2='28'/><line x1='57.5' y1='29.6' x2='60.5' y2='29.6'/><line x1='57.5' y1='31.2' x2='60.5' y2='31.2'/></g>" +
        // livery: white band across bonnet and boot + thin side stripes
        "<path d='M36.6 34.5 L63.4 34.5 L63.5 36.2 L36.5 36.2 Z' fill='#fff' opacity='.9'/>" +
        "<path d='M36.4 67 L63.6 67 L63.6 68.6 L36.4 68.6 Z' fill='#fff' opacity='.9'/>" +
        // windscreen with reflection
        "<path d='M38.6 38.2 C44 36.4 56 36.4 61.4 38.2 L59.6 46 C55 45.1 45 45.1 40.4 46 Z' fill='url(#" + id + "g)'/>" +
        "<path d='M42 38.4 C45 37.6 49 37.4 51 37.5 L46 44.6 C44.4 44.7 43 44.9 41.8 45.1 Z' fill='#fff' opacity='.14'/>" +
        // mirrors
        "<path d='M36.3 43.2 L33.4 42.4 L33.2 44.6 L36.3 45.4 Z' fill='" + dk + "'/><path d='M63.7 43.2 L66.6 42.4 L66.8 44.6 L63.7 45.4 Z' fill='" + dk + "'/>" +
        // side glass
        "<path d='M38.6 47 L40 46.4 L40 58.4 L38.6 58 Z' fill='url(#" + id + "g)'/><path d='M61.4 47 L60 46.4 L60 58.4 L61.4 58 Z' fill='url(#" + id + "g)'/>" +
        // roof panel (slightly lighter, sunlit) with air scoop
        "<path d='M40.6 46.2 C46 45.4 54 45.4 59.4 46.2 L59.4 58.6 C54 59.2 46 59.2 40.6 58.6 Z' fill='" + lt + "' opacity='.55'/>" +
        "<path d='M46.6 45.6 L53.4 45.6 L52.8 48.6 L47.2 48.6 Z' fill='#161616'/>" +
        // roof number roundel (stays upright)
        "<circle cx='50' cy='53.2' r='4.6' fill='#fff' stroke='#1a1a1a' stroke-width='.5'/>" +
        "<text x='50' y='" + (53.2 + fs * 0.36) + "' transform='rotate(" + (-angle) + " 50 53.2)' text-anchor='middle' font-family='Arial Black,Arial,sans-serif' font-weight='900' font-size='" + fs + "' fill='#111'>" + num + "</text>" +
        // rear screen
        "<path d='M40.8 59.4 C46 60 54 60 59.2 59.4 L58.4 64.6 C54 65.2 46 65.2 41.6 64.6 Z' fill='url(#" + id + "g)'/>" +
        // rear wing: blade + endplates + supports
        "<rect x='47' y='72.4' width='1.2' height='3' fill='#222'/><rect x='51.8' y='72.4' width='1.2' height='3' fill='#222'/>" +
        "<path d='M35.6 74.4 C42 73.6 58 73.6 64.4 74.4 L64.2 78.2 C58 77.4 42 77.4 35.8 78.2 Z' fill='#171717'/>" +
        "<path d='M36.2 74.6 C42 74 58 74 63.8 74.6 L63.8 75.4 C58 74.9 42 74.9 36.2 75.4 Z' fill='#fff' opacity='.12'/>" +
        "<rect x='34.6' y='72.6' width='1.8' height='7' rx='.5' fill='" + dk + "'/><rect x='63.6' y='72.6' width='1.8' height='7' rx='.5' fill='" + dk + "'/>" +
        // tail lights + mud flaps
        "<rect x='37.6' y='81.2' width='4.6' height='1.3' rx='.6' fill='#ff3030'/><rect x='57.8' y='81.2' width='4.6' height='1.3' rx='.6' fill='#ff3030'/>" +
        "<rect x='33.6' y='76' width='4.2' height='2.4' rx='.4' fill='#c8102e'/><rect x='62.2' y='76' width='4.2' height='2.4' rx='.4' fill='#c8102e'/>" +
      "</g>" +
      // number badge under the car - always upright
      "<rect x='" + (70 - lw / 2) + "' y='111' width='" + lw + "' height='25' rx='6' fill='#111318' stroke='" + c + "' stroke-width='2.6'/>" +
      "<text x='70' y='129.5' text-anchor='middle' font-family='Arial Black,Arial,sans-serif' font-weight='900' font-size='17' fill='#fff'>" + label + "</text>" +
      "</svg>";
  }

  function rallyCarIconUrl(number, colour, angle) {
    return 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(rallyCarSvg(number, colour, angle));
  }

  // Same colour for the same car number on every page.
  var PALETTE = ['#D9831E','#1E88E5','#E53935','#1E9E5A','#8E24AA','#00897B','#D81B60','#C99A00'];
  function rallyCarColour(number) {
    var n = parseInt(String(number).replace(/\D/g, ''), 10);
    if (isNaN(n)) { n = 0; String(number).split('').forEach(function (ch) { n += ch.charCodeAt(0); }); }
    return PALETTE[n % PALETTE.length];
  }

  // Compass bearing (degrees) from one point to the next — used when the
  // tracker doesn't send a heading. Returns null if the car hasn't moved.
  function rallyCarBearing(lat1, lng1, lat2, lng2) {
    if (Math.abs(lat1 - lat2) < 1e-6 && Math.abs(lng1 - lng2) < 1e-6) return null;
    var r = Math.PI / 180, y = Math.sin((lng2 - lng1) * r) * Math.cos(lat2 * r),
        x = Math.cos(lat1 * r) * Math.sin(lat2 * r) - Math.sin(lat1 * r) * Math.cos(lat2 * r) * Math.cos((lng2 - lng1) * r);
    return (Math.atan2(y, x) / r + 360) % 360;
  }

  // Ready-made Google Maps icon object.
  function rallyCarMapIcon(number, angle, colour, size) {
    size = size || 124;
    return {
      url: rallyCarIconUrl(number, colour || rallyCarColour(number), angle || 0),
      scaledSize: new google.maps.Size(size, size),
      anchor: new google.maps.Point(size / 2, size * 62 / 140)
    };
  }

  // FIA table 2-6 icon colours by vehicle state (Race Control maps only).
  var STATE_COLOURS = {
    transport_moving: '#FFFFFF', transport_stopped: '#9CA3AF',
    stage_moving: '#1F2328',     stage_stopped: '#F2C200',
    ok: '#1E9E5A',               sos: '#D7263D'
  };
  var STATE_LABELS = {
    transport_moving: 'Transport \u00b7 moving', transport_stopped: 'Transport \u00b7 stopped',
    stage_moving: 'Stage \u00b7 moving', stage_stopped: 'Stage \u00b7 stopped (no button)',
    ok: 'OK pressed', sos: 'SOS'
  };
  function rallyCarStateColour(state) { return STATE_COLOURS[state] || STATE_COLOURS.transport_stopped; }

  // Small colour key for Race Control maps: rallyCarLegend(element)
  function rallyCarLegend(el) {
    if (!el) return;
    var order = ['transport_moving','transport_stopped','stage_moving','stage_stopped','ok','sos'];
    el.innerHTML = order.map(function (k) {
      return "<span style='display:inline-flex;align-items:center;gap:5px;white-space:nowrap'>" +
             "<i style='width:11px;height:11px;border-radius:3px;display:inline-block;border:1px solid rgba(0,0,0,.35);background:" + STATE_COLOURS[k] + "'></i>" +
             STATE_LABELS[k] + "</span>";
    }).join('');
  }

  global.rallyCarLegend = rallyCarLegend;
  global.rallyCarStateColour = rallyCarStateColour;
  global.RALLY_CAR_STATE_COLOURS = STATE_COLOURS;
  global.RALLY_CAR_STATE_LABELS = STATE_LABELS;
  global.rallyCarColour = rallyCarColour;
  global.rallyCarBearing = rallyCarBearing;
  global.rallyCarMapIcon = rallyCarMapIcon;
  global.rallyCarSvg = rallyCarSvg;
  global.rallyCarIconUrl = rallyCarIconUrl;
})(window);
