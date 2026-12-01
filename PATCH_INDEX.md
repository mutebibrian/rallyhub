# How to Patch index.php for FIA Compliance

Upload all 4 files to /var/www/html/ first:
  - fia_migration.php
  - fia_auth.php
  - fia_ajax.php
  - fia_panel.php

Then run the migration: http://104.236.102.47/fia_migration.php
(Delete it after!)

---

## 2 Small Changes Needed in index.php

### Change 1 — Add at the very top of index.php (line 1)

Find the opening `<?php` line (should be line 1) and add right after it:

```php
require_once __DIR__ . '/fia_auth.php';
if (!fia_logged_in()) {
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Rally Control</title>
    <style>
    body{margin:0;background:#1a1a2e;font-family:system-ui}
    .fia-login-overlay,.fia-login-box,.fia-login-logo,.fia-login-title,
    .fia-login-subtitle,.fia-login-error,.fia-field,.fia-login-btn,
    .fia-roles-hint{all:unset;display:block}
    </style>
    </head><body>';
    echo fia_login_form();
    // Inline the login CSS — the form won't look right without it
    echo '<style>
    :root{--fia-bg:#1a1a2e;--fia-bg2:#16213e;--fia-accent:#e94560;--fia-fg:#e0e0e0;--fia-fg2:#a0a0b0;--fia-radius:6px}
    .fia-login-overlay{position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:20000;display:flex;align-items:center;justify-content:center}
    .fia-login-box{background:var(--fia-bg);border:1px solid var(--fia-accent);border-radius:10px;padding:36px 32px;width:320px;max-width:94vw;box-shadow:0 8px 40px rgba(0,0,0,.7)}
    .fia-login-logo{text-align:center;font-size:32px;margin-bottom:6px}
    .fia-login-title{text-align:center;font-size:18px;font-weight:700;color:#fff}
    .fia-login-subtitle{text-align:center;font-size:12px;color:var(--fia-fg2);margin-bottom:20px}
    .fia-login-error{background:#d6303122;border:1px solid var(--fia-red);color:var(--fia-red);border-radius:4px;padding:8px;margin-bottom:12px;font-size:12px}
    .fia-field{margin-bottom:12px}
    .fia-field label{display:block;font-size:11px;color:var(--fia-fg2);margin-bottom:4px;font-weight:600}
    .fia-field input{display:block;width:100%;background:var(--fia-bg2);border:1px solid #444;color:var(--fia-fg);border-radius:var(--fia-radius);padding:7px 10px;font-size:12px;box-sizing:border-box}
    .fia-login-btn{display:block;width:100%;padding:11px;background:var(--fia-accent);color:#fff;border:none;border-radius:var(--fia-radius);cursor:pointer;font-size:14px;font-weight:700}
    .fia-roles-hint{text-align:center;font-size:10px;color:var(--fia-fg2);margin-top:14px}
    </style>';
    echo '</body></html>';
    exit;
}
```

### Change 2 — Add FIA Panel just before closing </body> tag

Find the very last `</body>` in index.php and add before it:

```php
<?php require_once __DIR__ . '/fia_panel.php'; ?>
```

---

## FIA-Aware Vehicle Colours on the Map

The existing map already renders vehicles. To add FIA colour-coding,
find the JavaScript section that sets each vehicle's icon/marker colour.
It will look something like this (colour may be in a `createMarker` or
`updateMarker` function):

```js
// FIND something like this:
var color = vehicle.online ? '#00ff00' : '#ff0000';
// OR
marker.setIcon({ ... fillColor: vehicle.status === 'online' ? 'green' : 'red' ... });
```

Replace with FIA colour logic:

```js
function fiaMarkerColor(vehicle) {
    // FIA Regional Rally colour standard (s4.3)
    const mode   = vehicle.vehicle_mode   || 'unknown';
    const safety = vehicle.safety_status  || 'unknown';
    const silent = vehicle.seconds_silent > 60;

    if (silent) return '#888888'; // transport stopped / no signal = grey

    // Safety overrides mode colour
    if (safety === 'sos' || safety === 'sos_fire' || safety === 'sos_medical') return '#FF0000'; // red
    if (safety === 'ok' || safety === 'ok_road_clear' || safety === 'ok_road_blocked')  return '#00AA00'; // green

    // Mode-based colours
    if (mode === 'stage')     return vehicle.speed_kph > 0 ? '#000000' : '#FFFF00'; // moving=black, stopped=yellow
    if (mode === 'transport') return vehicle.speed_kph > 0 ? '#FFFFFF' : '#888888'; // moving=white, stopped=grey
    return '#888888'; // default grey
}
```

Then use `fiaMarkerColor(vehicle)` wherever colour was previously set.

---

## GPS Data Extended Fields (for Trackers)

Tracker devices should now POST to the existing marshal/GPS endpoint with these additional fields:
  - speed_kph     — speed in km/h (decimal)
  - bearing       — heading in degrees
  - altitude      — metres
  - g_force_x, g_force_y, g_force_z — in g
  - device_voltage, car_voltage — in volts
  - satellites    — count
  - hdop          — dilution of precision

If the existing GPS insert query is in a file like `marshal.php` or `api.php`,
find the INSERT INTO gps_data statement and extend it to include these columns.
Example addition:

```php
// After getting $lat, $lon, $timestamp from $_POST:
$speed    = floatval($_POST['speed_kph']     ?? 0);
$bearing  = floatval($_POST['bearing']       ?? 0);
$alt      = floatval($_POST['altitude']      ?? 0);
$gx       = floatval($_POST['g_force_x']     ?? 0);
$gy       = floatval($_POST['g_force_y']     ?? 0);
$gz       = floatval($_POST['g_force_z']     ?? 0);
$dvolt    = floatval($_POST['device_voltage'] ?? 0);
$cvolt    = floatval($_POST['car_voltage']   ?? 0);
$sats     = intval($_POST['satellites']      ?? 0);
$hdop     = floatval($_POST['hdop']          ?? 0);

// Then add to your INSERT:
// speed_kph=?, bearing=?, altitude=?, g_force_x=?, g_force_y=?, g_force_z=?,
// device_voltage=?, car_voltage=?, satellites=?, hdop=?
// and append the matching values to your execute() array
```

---

## Default Logins (change these passwords!)

| Username | Password    | Role   |
|----------|-------------|--------|
| coc      | Rally2026!  | COC    |
| admin    | Rally2026!  | Admin  |
| viewer   | Rally2026!  | Viewer |

Add more users via phpMyAdmin or SQL:
```sql
INSERT INTO fia_users (username, password_hash, full_name, role)
VALUES ('john', MD5('YourPassword'), 'John Smith', 'admin');
```
