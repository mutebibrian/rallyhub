<?php
/**
 * Control Centre — one page that links to every page in Rally Hub.
 * Admin and COC only.
 */
require_once __DIR__ . '/fia_auth.php';   // session + shared login
if (empty($_SESSION['logged_in'])) { header('Location: login.php?redirect=control_centre.php'); exit; }
if (!in_array($_SESSION['role'] ?? '', ['admin', 'coc'], true)) { header('Location: index.php?error=access_denied'); exit; }

// Event the marshal app is on (for links that need an event)
$activeEv = 0; try { $activeEv = rh_active_event_id(fia_db()); } catch (Throwable $e) {}

// [file, label, description, icon]
$groups = [
    'Race Control & Safety' => [
        ['index.php',         'Dashboard & Race Control', 'Live map, timing and the FIA Race Control panel', 'fa-gauge-high'],
        ['red_flag.php',      'Red Flags',                'Log and clear red / yellow flag incidents',       'fa-flag'],
        ['blocked_stage.php', 'Blocked Stage',            'Handle a blocked or stopped stage',               'fa-road-barrier'],
        ['compensation.php',  'Time Compensation',        'Compensate cars delayed by an incident',          'fa-clock-rotate-left'],
        ['driver_panel.php',  'Driver / COM Panel',       'Messages and alerts to crews',                    'fa-tower-broadcast'],
        ['map.php',           'Live Map',                 'Full-screen live tracker',                        'fa-map-location-dot'],
    ],
    'Event Setup' => [
        ['events.php',      'Events',     'All rally events',                 'fa-calendar'],
        ['add_event.php',   'Add Event',  'Create a new event',               'fa-calendar-plus'],
        ['sections.php',    'Stages',     'All stages / sections',            'fa-route'],
        ['add_section.php', 'Add Stage',  'Create a stage',                   'fa-plus'],
        ['cars.php',        'Cars & Crews','Entry list',                      'fa-car'],
        ['add_car.php',     'Add Car',    'Add a crew to the entry list',     'fa-car-side'],
        ['whatsapp_numbers.php', 'WhatsApp Numbers', 'Crew phone numbers for instant stage-time messages', 'fa-comment-dots'],
        ['fan_subscribers.php', 'Fan Subscribers', 'Fans on the free trial or a paid package: names and numbers', 'fa-users'],
        ['devices.php',     'Devices',    'GPS trackers',                     'fa-satellite-dish'],
        ['logo_upload.php', 'Car Logos',  'Upload manufacturer / car logos',  'fa-image'],
        ['kml_upload.php',  'KML Upload', 'Update stage routes from KML',     'fa-file-arrow-up'],
    ],
    'Timing & Results' => [
        ['results_entry.php', 'Results Entry',   'Enter stage times',                  'fa-stopwatch'],
        ['entry_list.php',    'Edit Entry List', 'Change numbers, crews, cars & classes', 'fa-pen-to-square'],
        ['time_entry.php',    'Stage Times',     'Type start & finish times (live)',   'fa-clock'],
        ['results.php',       'Results',         'Stage and overall results',          'fa-list-ol'],
        ['admin_results.php', 'Results Admin',   'Penalties and results export',       'fa-scale-balanced'],
        ['admin_results.php?' . ($activeEv ? 'event_id=' . $activeEv . '&' : '') . 'view=print&psheet=sprint', 'Sprint Results Sheet', 'Loop 1 / Loop 2 classification (sprints), print or PDF', 'fa-flag-checkered'],
        ['log_export.php',    'Tracking Log Export', 'CSV logs for Stewards (FIA format)', 'fa-file-csv'],
        ['driver_report.php', 'Driver Tracking Report', 'PDF for Stewards: best speeds, times, coordinates', 'fa-file-pdf'],
        ['coverage_report.php', 'Coverage Report', 'Network coverage of the stages (FIA 2.2.4)', 'fa-signal'],
        ['time_controls.php', 'Time Controls',   'TC list for the event',              'fa-clock'],
        ['tc_setup.php',      'TC Setup',        'Configure time controls',            'fa-sliders'],
        ['timing_board.php',  'Timing Board',    'Big-screen timing board',            'fa-display'],
    ],
    'Marshals' => [
        ['start_marshal.php',  'Start Marshal',       'Stage start',                 'fa-play'],
        ['marshal_finish.php', 'Flying Finish',       'Flying finish marshal',       'fa-flag-checkered'],
        ['tc_checkin.php',     'TC Check-in',         'Time control check-in',       'fa-user-check'],
        ['tc_live.php',        'TC Marshal (live)',   'Live TC marshal screen',      'fa-stopwatch-20'],
        ['marshal_manage.php', 'Marshal Management',  'Marshal accounts and access', 'fa-users-gear'],
    ],
    'Roadbook' => [
        ['roadbook.php',          'Roadbook',          'Roadbook per stage',         'fa-book'],
        ['roadbook_builder.php',  'Roadbook Builder',  'Build a roadbook on the map','fa-pen-ruler'],
        ['roadbook_recorder.php', 'Record Route',      'Record a route by driving',  'fa-location-crosshairs'],
    ],
    'Public & Fan Pages' => [
        ['rally_hub_live.php', 'Rally Hub Live',     'Live stage status',     'fa-satellite'],
        ['results_public.php', 'Public Results',     'Results for spectators','fa-trophy'],
        ['fan_results.php',    'Fan View',           'Fan results view',      'fa-people-group'],
        ['track.php',          'Fan Tracking',       'Public live tracking',  'fa-location-dot'],
        ['driver.php',         'Driver Tracking',    'Single-car tracking',   'fa-car-on'],
        ['results_widget.php', 'Results Widget',     'Embeddable results',    'fa-table'],
    ],
];
$name = $_SESSION['name'] ?? $_SESSION['username'] ?? '';
$role = strtoupper($_SESSION['role'] ?? '');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Control Centre — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;600;700;800&family=Barlow:wght@400;500&display=swap" rel="stylesheet">
<style>
:root{--bg:#f1ede6;--card:#fff;--fg:#111318;--fg2:#6b6f78;--line:#e4ded3;--accent:#D9831E;}
*{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--fg);font-family:Barlow,system-ui,sans-serif;min-height:100vh}
.topbar{display:flex;align-items:center;gap:14px;background:#fff;border-bottom:1px solid var(--line);padding:10px 20px;position:sticky;top:0;z-index:5}
.topbar a{color:var(--fg2);text-decoration:none;font-family:'Barlow Condensed',sans-serif;font-weight:600;letter-spacing:.04em;text-transform:uppercase;font-size:.9rem}
.topbar .who{margin-left:auto;font-size:.85rem;color:var(--fg2)}
.topbar .who b{color:var(--fg)}
.wrap{max-width:1200px;margin:0 auto;padding:24px 16px 60px}
h1{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:2rem;text-transform:uppercase;letter-spacing:.03em}
.sub{color:var(--fg2);margin:4px 0 24px}
h2{font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:1.05rem;text-transform:uppercase;letter-spacing:.08em;color:var(--accent);margin:26px 0 10px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px}
.tile{display:flex;gap:12px;align-items:flex-start;background:var(--card);border:1px solid var(--line);border-radius:10px;padding:14px;text-decoration:none;color:inherit;transition:border-color .15s,transform .15s}
.tile:hover{border-color:var(--accent);transform:translateY(-1px)}
.tile i{color:var(--accent);font-size:1.1rem;width:22px;text-align:center;margin-top:2px}
.tile b{display:block;font-family:'Barlow Condensed',sans-serif;font-size:1.05rem;font-weight:700}
.tile span{display:block;color:var(--fg2);font-size:.85rem;margin-top:2px}
.tile.missing{opacity:.45;pointer-events:none}
</style>
</head>
<body>
<nav class="topbar">
    <a href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <a href="index.php"><i class="fas fa-gauge-high"></i> Dashboard</a>
    <div class="who">Signed in as <b><?= htmlspecialchars($name) ?></b> (<?= htmlspecialchars($role) ?>) · <a href="login.php?logout=1">Log out</a></div>
</nav>
<div class="wrap">
    <h1>Control Centre</h1>
    <p class="sub">Every page in Rally Hub. Pages that need a specific stage or event (edit stage, roadbook entry, section details) open from their lists.</p>
    <?php foreach ($groups as $title => $pages): ?>
    <h2><?= htmlspecialchars($title) ?></h2>
    <div class="grid">
        <?php foreach ($pages as [$file, $label, $desc, $icon]): $exists = is_file(__DIR__ . '/' . strtok($file, '?')); ?>
        <a class="tile<?= $exists ? '' : ' missing' ?>" href="<?= htmlspecialchars($file) ?>">
            <i class="fas <?= $icon ?>"></i>
            <div><b><?= htmlspecialchars($label) ?></b><span><?= htmlspecialchars($exists ? $desc : 'Page file is missing on this server') ?></span></div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
</div>
</body>
</html>
