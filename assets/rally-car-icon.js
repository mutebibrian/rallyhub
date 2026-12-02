/**
 * Rally Hub — top-down rally car marker.
 *
 *   rallyCarSvg(number, colour, angleDeg)  → SVG markup (string)
 *   rallyCarIconUrl(number, colour, angle) → data: URL for <img> / Google Maps icons
 *
 * The car points "up" at angle 0 and is rotated around the centre of a
 * square 80×80 canvas, so it can turn to any heading without clipping.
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
    var c = /^#[0-9a-f]{6}$/i.test(colour || '') ? colour : '#D9831E';
    var dk = shade(c, -0.35), lt = shade(c, 0.25);
    var num = esc(number).slice(0, 3);
    var fs = num.length >= 3 ? 7.5 : 9.5;
    angle = +angle || 0;
    var id = 'rc' + (++seq), B = id + 'b', G = id + 'g';   // unique gradient ids per car
    return "<svg xmlns='http://www.w3.org/2000/svg' width='80' height='80' viewBox='0 0 80 80'>" +
      "<defs><linearGradient id='" + B + "' x1='0' x2='1'><stop offset='0' stop-color='" + dk + "'/><stop offset='.5' stop-color='" + lt + "'/><stop offset='1' stop-color='" + dk + "'/></linearGradient>" +
      "<linearGradient id='" + G + "' x1='0' y1='0' x2='0' y2='1'><stop offset='0' stop-color='#2b3a4d'/><stop offset='1' stop-color='#0f1722'/></linearGradient></defs>" +
      "<g transform='rotate(" + angle + " 40 40)'>" +
        // ground shadow
        "<ellipse cx='41' cy='42' rx='15' ry='30' fill='rgba(0,0,0,.28)'/>" +
        // tyres (stick out past the arches)
        "<rect x='22' y='16' width='6' height='12' rx='2' fill='#151515'/><rect x='52' y='16' width='6' height='12' rx='2' fill='#151515'/>" +
        "<rect x='22' y='52' width='6' height='12' rx='2' fill='#151515'/><rect x='52' y='52' width='6' height='12' rx='2' fill='#151515'/>" +
        // mud flaps behind the rear wheels
        "<rect x='23' y='65' width='5' height='3' rx='.8' fill='#e11d2a'/><rect x='52' y='65' width='5' height='3' rx='.8' fill='#e11d2a'/>" +
        // body with flared arches
        "<path d='M32 8 Q40 5.5 48 8 L51 13 Q55 14 55 18 L55 27 Q55 30 52.5 31 L52.5 49 Q55 50 55 53 L55 63 Q55 67 51 68 L29 68 Q25 67 25 63 L25 53 Q25 50 27.5 49 L27.5 31 Q25 30 25 27 L25 18 Q25 14 29 13 Z' fill='url(#" + B + ")' stroke='" + dk + "' stroke-width='.8'/>" +
        // front light pod + headlights
        "<rect x='31' y='6.6' width='18' height='3.2' rx='1.4' fill='#111'/>" +
        "<circle cx='34' cy='8.2' r='1.2' fill='#fff7c2'/><circle cx='38' cy='8.2' r='1.2' fill='#fff7c2'/><circle cx='42' cy='8.2' r='1.2' fill='#fff7c2'/><circle cx='46' cy='8.2' r='1.2' fill='#fff7c2'/>" +
        // racing stripes over bonnet, roof and boot
        "<rect x='36.2' y='10' width='2.4' height='57' fill='#fff' opacity='.92'/><rect x='41.4' y='10' width='2.4' height='57' fill='#fff' opacity='.92'/>" +
        // bonnet vents
        "<rect x='31' y='15' width='4' height='6' rx='1' fill='" + dk + "'/><rect x='45' y='15' width='4' height='6' rx='1' fill='" + dk + "'/>" +
        // windscreen
        "<path d='M30 25 Q40 22 50 25 L48.5 32 Q40 30.5 31.5 32 Z' fill='url(#" + G + ")'/>" +
        // roof + roof scoop
        "<rect x='31' y='32' width='18' height='17' rx='2.5' fill='" + c + "' stroke='" + dk + "' stroke-width='.6'/>" +
        "<rect x='37' y='31.2' width='6' height='3' rx='1' fill='#1b1b1b'/>" +
        // number roundel on the roof
        "<circle cx='40' cy='41' r='6.3' fill='#fff' stroke='#111' stroke-width='.8'/>" +
        // number stays upright whatever the heading
        "<text x='40' y='" + (41 + fs * 0.36) + "' transform='rotate(" + (-angle) + " 40 41)' text-anchor='middle' font-family='Arial Black,Arial,sans-serif' font-weight='900' font-size='" + fs + "' fill='#111'>" + num + "</text>" +
        // side windows
        "<rect x='28.4' y='33' width='2' height='14' rx='1' fill='url(#" + G + ")'/><rect x='49.6' y='33' width='2' height='14' rx='1' fill='url(#" + G + ")'/>" +
        // rear window
        "<path d='M31.5 49.5 L48.5 49.5 L47.5 55 Q40 56 32.5 55 Z' fill='url(#" + G + ")'/>" +
        // rear wing with end plates
        "<rect x='26' y='61' width='28' height='4.2' rx='1.2' fill='#151515'/>" +
        "<rect x='25' y='59.6' width='2.4' height='7' rx='.6' fill='" + dk + "'/><rect x='52.6' y='59.6' width='2.4' height='7' rx='.6' fill='" + dk + "'/>" +
        // tail lights
        "<rect x='28' y='67' width='4' height='1.4' rx='.6' fill='#ff2a2a'/><rect x='48' y='67' width='4' height='1.4' rx='.6' fill='#ff2a2a'/>" +
      "</g></svg>";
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
    size = size || 64;
    return {
      url: rallyCarIconUrl(number, colour || rallyCarColour(number), angle || 0),
      scaledSize: new google.maps.Size(size, size),
      anchor: new google.maps.Point(size / 2, size / 2)
    };
  }

  global.rallyCarColour = rallyCarColour;
  global.rallyCarBearing = rallyCarBearing;
  global.rallyCarMapIcon = rallyCarMapIcon;
  global.rallyCarSvg = rallyCarSvg;
  global.rallyCarIconUrl = rallyCarIconUrl;
})(window);
