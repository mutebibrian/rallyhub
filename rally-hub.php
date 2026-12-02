<?php
// rally-hub.php - Professional Rally Hub with Modern UI
// Legacy page: it needs tables (viewing_points, rally_stages, start_list and
// rally_events.rally_key) that this database doesn't have. Until they exist,
// send visitors to the current public live page instead of a server error.
require_once 'config/database.php';
try {
    $pdo->query("SELECT rally_key FROM rally_events LIMIT 1");
    $pdo->query("SELECT 1 FROM rally_stages LIMIT 1");
} catch (Throwable $e) {
    header('Location: rally_hub_live.php', true, 302);
    exit;
}
require_once 'config/database.php';
// This page uses mysqli ($conn); config/database.php only creates $pdo.
if (!isset($conn) && defined('DB_HOST')) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn) mysqli_set_charset($conn, defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
}

$vapid_config = @include 'config/vapid.php';
$vapid_public_key = is_array($vapid_config) ? $vapid_config['public'] : '';

ini_set('display_errors', 0);
error_reporting(0);

$theme = isset($_COOKIE['rally_theme']) ? $_COOKIE['rally_theme'] : 'light';
// Determine the default rally: the most recently created event (fallback if no ?rally= is set)
$default_rally_key = 'pearl_of_africa_2026';
$default_result = mysqli_query($conn, "SELECT rally_key FROM rally_events ORDER BY id DESC LIMIT 1");
if ($default_result && mysqli_num_rows($default_result) > 0) {
    $default_row = mysqli_fetch_assoc($default_result);
    $default_rally_key = $default_row['rally_key'];
}
$selected_rally_key = isset($_GET['rally']) ? $_GET['rally'] : $default_rally_key;

// Get rally data
$result = mysqli_query($conn, "SELECT * FROM rally_events WHERE rally_key = '$selected_rally_key'");
$rally = mysqli_fetch_assoc($result);

if (!$rally) {
    die("<div style='text-align:center;padding:50px;'><h2>🚗 Rally event not found</h2><p>Please check database configuration.</p></div>");
}

// Get viewing points
$points_result = mysqli_query($conn, "SELECT * FROM viewing_points WHERE rally_key = '$selected_rally_key'");
$viewing_points = [];
while ($row = mysqli_fetch_assoc($points_result)) {
    $viewing_points[] = $row;
}

// Get stages from database
$stages_result = mysqli_query($conn, "SELECT * FROM rally_stages WHERE rally_key = '$selected_rally_key' ORDER BY stage_date, scheduled_time");
$stages = [];
while ($row = mysqli_fetch_assoc($stages_result)) {
    $stages[] = $row;
}

// Get start list order
$start_list_result = mysqli_query($conn, "SELECT *, start_time FROM start_list WHERE rally_key = '$selected_rally_key' ORDER BY start_order ASC");
$start_list = [];
while ($row = mysqli_fetch_assoc($start_list_result)) {
    $start_list[] = $row;
}

// Define itineraries based on selected rally
if ($selected_rally_key == 'greater_masaka_2026') {
    // ----- DAY 1 – Friday, 19 June 2026 -----
    $schedule_friday = [
        ["TC0", "🏁 Golf Lane Hotel (Start)", "0.00", "0.00", "0.00", "09:00", "09:00"],
        ["TC1A", "🌲 Segamu Consult 1 Start", "0.00", "12.50", "12.50", "09:30", "09:30"],
        ["CS1", "⚡ SS1 – Segamu Consult 1", "19.30", "0.00", "19.30", "", "09:33"],
        ["TC1B", "🏁 SS1 Finish", "0.00", "5.00", "5.00", "10:03", "10:03"],
        ["Regroup", "🔄 Regroup 1", "0.00", "10.00", "10.00", "10:30", "10:30"],
        ["TC2A", "🌲 Segamu Consult 2 Start", "0.00", "12.50", "12.50", "11:11", "11:11"],
        ["CS2", "⚡ SS2 – Segamu Consult 2", "19.30", "0.00", "19.30", "", "11:14"],
        ["TC2B", "🏁 SS2 Finish", "0.00", "5.00", "5.00", "11:44", "11:44"],
        ["Service A", "🔧 Service A (G Grounds)", "0.00", "18.50", "18.50", "12:19", "12:19"],
        ["Refuel", "⛽ Refuel Zone", "0.00", "0.00", "0.00", "", ""],
        ["Regroup", "🔄 Regroup 2", "0.00", "5.00", "5.00", "12:50", "12:50"],
        ["TC3A", "🏟️ Sand Beach Start (A)", "0.00", "3.00", "3.00", "13:30", "13:30"],
        ["SSS3A", "⚡ SS3A – Sand Beach (A)", "1.61", "0.00", "1.61", "", "13:33"],
        ["TC3B", "🏁 Sand Beach Finish (A)", "0.00", "1.00", "1.00", "13:38", "13:38"],
        ["TC3C", "🏟️ Sand Beach Start (B)", "0.00", "0.50", "0.50", "13:40", "13:40"],
        ["SSS3B", "⚡ SS3B – Sand Beach (B)", "1.56", "0.00", "1.56", "", "13:42"],
        ["TC3D", "🏁 Sand Beach Finish (B)", "0.00", "0.50", "0.50", "13:47", "13:47"],
        ["Service B", "🔧 Service B (G Grounds)", "0.00", "6.00", "6.00", "14:05", "14:05"],
        ["Regroup", "🔄 Regroup 3", "0.00", "5.00", "5.00", "14:40", "14:40"],
        ["TC3E", "🏟️ Sand Beach Start (C)", "0.00", "3.00", "3.00", "15:23", "15:23"],
        ["SSS3C", "⚡ SS3C – Sand Beach (C)", "1.61", "0.00", "1.61", "", "15:26"],
        ["TC3F", "🏁 Sand Beach Finish (C)", "0.00", "1.00", "1.00", "15:31", "15:31"],
        ["TC3G", "🏟️ Sand Beach Start (D)", "0.00", "0.50", "0.50", "15:33", "15:33"],
        ["SSS3D", "⚡ SS3D – Sand Beach (D)", "1.56", "0.00", "1.56", "", "15:35"],
        ["TC3H", "🏁 Sand Beach Finish (D)", "0.00", "0.50", "0.50", "15:40", "15:40"],
        ["Service C", "🔧 Service C (G Grounds)", "0.00", "6.00", "6.00", "15:57", "15:57"],
        ["Refuel", "⛽ Refuel Zone", "0.00", "0.00", "0.00", "", ""],
        ["TC5", "🏨 Golf Lane Hotel (Parc Fermé IN)", "0.00", "16.82", "16.82", "16:45", "16:45"],
    ];

    // ----- DAY 2 – Saturday, 20 June 2026 -----
    $schedule_saturday = [
        ["TC5A", "🏨 Golf Lane Hotel (Parc Fermé OUT)", "0.00", "0.00", "0.00", "07:00", "07:00"],
        ["Service D", "🔧 Service D (Finca Grounds)", "0.00", "18.20", "18.20", "07:45", "07:45"],
        ["Refuel", "⛽ Refuel Zone", "0.00", "0.00", "0.00", "", ""],
        ["TC6A", "🌄 Roma Motors Start", "0.00", "22.50", "22.50", "08:40", "08:40"],
        ["CS4", "⚡ SS4 – Roma Motors", "33.31", "0.00", "33.31", "", "09:43"],
        ["TC6B", "🏁 Roma Motors Finish", "0.00", "12.00", "12.00", "09:26", "09:26"],
        ["Service E", "🔧 Service E (Finca)", "0.00", "18.00", "18.00", "09:56", "09:56"],
        ["Refuel", "⛽ Refuel Zone", "0.00", "0.00", "0.00", "", ""],
        ["TC7A", "🚗 Chairman Toyota Start", "0.00", "8.00", "8.00", "10:38", "10:38"],
        ["CS5", "⚡ SS5 – Chairman Toyota", "32.54", "0.00", "32.54", "", "11:41"],
        ["TC7B", "🏁 Chairman Toyota Finish", "0.00", "3.00", "3.00", "11:02", "11:02"],
        ["TC8A", "🌿 SMK Tyres Start", "0.00", "5.00", "5.00", "11:11", "11:11"],
        ["CS6", "⚡ SS6 – SMK Tyres", "20.40", "0.00", "20.40", "", "12:14"],
        ["TC8B", "🏁 SMK Tyres Finish", "0.00", "8.00", "8.00", "11:44", "11:44"],
        ["Service F", "🔧 Service F (Finca)", "0.00", "18.00", "18.00", "12:14", "12:14"],
        ["Refuel", "⛽ Refuel Zone", "0.00", "0.00", "0.00", "", ""],
        ["Regroup", "🔄 Regroup (Finca)", "0.00", "10.00", "10.00", "12:45", "12:45"],
        ["TC9A", "🏆 Hon Sodo Kaguta Start (Power Stage)", "0.00", "8.00", "8.00", "13:24", "13:24"],
        ["CS7", "⭐ SS7 – Hon Sodo Kaguta (Power Stage)", "12.14", "0.00", "12.14", "", "14:27"],
        ["TC9B", "🏁 Power Stage Finish", "0.00", "3.00", "3.00", "13:45", "13:45"],
        ["Service G", "🏆 Service G OUT / Parc Fermé IN", "0.00", "18.00", "18.00", "14:15", "14:15"],
    ];

    // Force stages for countdown
    if (empty($stages)) {
        $stages = [
            ['stage_name' => 'SS1 – Segamu Consult 1', 'stage_date' => '2026-06-19', 'scheduled_time' => '09:33'],
            ['stage_name' => 'SS2 – Segamu Consult 2', 'stage_date' => '2026-06-19', 'scheduled_time' => '11:14'],
            ['stage_name' => 'SS3A – Sand Beach (A)', 'stage_date' => '2026-06-19', 'scheduled_time' => '13:33'],
            ['stage_name' => 'SS3B – Sand Beach (B)', 'stage_date' => '2026-06-19', 'scheduled_time' => '13:42'],
            ['stage_name' => 'SS3C – Sand Beach (C)', 'stage_date' => '2026-06-19', 'scheduled_time' => '15:26'],
            ['stage_name' => 'SS3D – Sand Beach (D)', 'stage_date' => '2026-06-19', 'scheduled_time' => '15:35'],
            ['stage_name' => 'SS4 – Roma Motors', 'stage_date' => '2026-06-20', 'scheduled_time' => '09:43'],
            ['stage_name' => 'SS5 – Chairman Toyota', 'stage_date' => '2026-06-20', 'scheduled_time' => '11:41'],
            ['stage_name' => 'SS6 – SMK Tyres', 'stage_date' => '2026-06-20', 'scheduled_time' => '12:14'],
            ['stage_name' => 'SS7 – Hon Sodo Kaguta (Power Stage)', 'stage_date' => '2026-06-20', 'scheduled_time' => '14:27'],
        ];
    }

} elseif ($selected_rally_key == 'kcb_soroti_2026') {
    // ----- DAY 1 – Friday (Soroti Rally 2026) -----
    $schedule_friday = [
        ["TC0", "🏁 Start (Pre-Start Parc Fermé)", "0.00", "0.00", "0.00", "", "08:00"],
        ["", "📋 CSR Activity", "0.00", "0.00", "0.00", "0:45", "08:45"],
        ["1", "🌲 Segamu 14", "0.00", "8.98", "8.98", "0:12", "08:57"],
        ["SS1", "⚡ SS1 – Segamu 14 (1)", "10.65", "0.00", "10.65", "", "09:00"],
        ["2", "🎓 IUEA", "0.00", "8.22", "18.87", "0:25", "09:25"],
        ["SS2", "⚡ SS2 – IUEA (1)", "17.16", "0.00", "17.16", "", "09:28"],
        ["2A", "🔄 Regroup IN & Technical Zone", "0.00", "10.08", "27.24", "0:30", "09:58"],
        ["2B", "🔧 Regroup OUT & Service A IN", "0.00", "0.00", "0.00", "0:09", "10:07"],
        ["Service A", "🔧 Service A", "27.81", "27.28", "55.09", "0:30", ""],
        ["2C", "🔧 Service A Out", "0.00", "0.00", "0.00", "", "10:37"],
        ["RZ1", "⛽ Refuel Zone 1", "27.81", "0.00", "54.52", "", ""],
        ["3", "🌲 Segamu 14", "0.00", "8.41", "8.41", "0:15", "10:52"],
        ["SS3", "⚡ SS3 – Segamu 14 (2)", "10.65", "0.00", "10.65", "", "10:55"],
        ["4", "🎓 IUEA", "0.00", "8.22", "18.87", "0:25", "11:20"],
        ["SS4", "⚡ SS4 – IUEA (2)", "17.16", "0.00", "17.16", "", "11:23"],
        ["4A", "🔄 Regroup IN & Technical Zone", "0.00", "10.08", "27.24", "0:30", "11:53"],
        ["4B", "🔧 Regroup Out & Service B IN", "0.00", "0.00", "0.00", "0:09", "12:02"],
        ["Service B", "🔧 Service B", "27.81", "26.71", "54.52", "0:30", ""],
        ["4C", "🔧 Service Out", "0.00", "0.00", "0.00", "", "12:32"],
        ["RZ2", "⛽ Refuel Zone 2", "4.92", "1.49", "6.41", "", ""],
        ["4D", "🔄 Parc Fermé/Regroup IN", "0.00", "0.42", "0.42", "0:04", "12:36"],
        ["4E", "🔄 Parc Fermé/Regroup OUT", "0.00", "0.00", "0.00", "0:45", "13:21"],
        ["SS5A", "🏆 Capt. Mukula (1) – Start Lane A/B", "1.26", "0.00", "1.26", "", "13:22"],
        ["", "🔄 Parc Fermé IN", "0.00", "0.22", "2.68", "0:06", "13:28"],
        ["", "🔄 Parc Fermé 2 OUT", "0.00", "0.00", "0.00", "", "15:54"],
        ["", "🏆 Capt. Mukula", "0.00", "0.22", "0.22", "0:01", "15:55"],
        ["SS5B", "🏆 Capt. Mukula (2) – Start Lane A/B", "1.26", "0.00", "1.26", "", "15:56"],
        ["5C", "🔧 Service C IN", "0.00", "0.63", "3.09", "0:10", "16:06"],
        ["Service C", "🔧 Service C", "4.92", "1.49", "6.41", "0:45", ""],
        ["5D", "🔧 Service B OUT", "0.00", "0.00", "0.00", "", "16:51"],
        ["RZ3", "⛽ Refuel Zone 3", "0.00", "0.00", "52.69", "", ""],
        ["5E", "🌙 Over-Night Parc Fermé", "0.00", "0.70", "0.70", "0:05", "16:56"],
    ];

    // ----- DAY 2 – Saturday (Soroti Rally 2026) -----
    $schedule_saturday = [
        ["5F", "🌙 Over-Night Parc Fermé OUT", "0.00", "0.00", "0.00", "", "07:27"],
        ["5G", "🔧 Remote Service IN", "0.00", "52.69", "52.69", "1:00", "08:27"],
        ["Service D", "🔧 Service D", "0.00", "52.69", "52.69", "0:15", ""],
        ["5H", "🔧 Service D OUT", "0.00", "0.00", "0.00", "", "08:42"],
        ["RZ4", "⛽ Refuel Zone 4", "31.69", "13.20", "44.89", "", ""],
        ["6", "🏭 MMC", "0.00", "11.60", "11.60", "0:15", "08:57"],
        ["SS6", "⚡ SS6 – MMC (1)", "13.60", "0.00", "13.60", "", "09:00"],
        ["7", "🚚 Steadfast Forwarders", "0.00", "1.38", "14.98", "0:18", "09:18"],
        ["SS7", "⚡ SS7 – Steadfast Forwarders (1)", "18.09", "0.00", "18.09", "", "09:21"],
        ["7A", "🔄 Regroup IN & Technical Zone", "0.00", "0.22", "18.31", "0:22", "09:43"],
        ["7B", "🔧 Regroup OUT & Service E IN", "0.00", "0.00", "0.00", "0:06", "09:49"],
        ["Service E", "🔧 Service E", "31.69", "13.20", "44.89", "0:30", ""],
        ["7C", "🔧 Service E Out", "0.00", "0.00", "0.00", "", "10:19"],
        ["RZ5", "⛽ Refuel Zone 5", "31.69", "0.00", "29.97", "", ""],
        ["8", "🏭 MMC", "0.00", "11.60", "11.60", "0:15", "10:34"],
        ["SS8", "⚡ SS8 – MMC (2)", "13.60", "0.00", "13.60", "", "10:37"],
        ["9", "🚚 Steadfast Forwarders", "0.00", "1.38", "14.98", "0:18", "10:55"],
        ["SS9", "⚡ SS9 – Steadfast Forwarders (2)", "18.09", "0.00", "18.09", "", "10:58"],
        ["9A", "🔄 Regroup IN & Technical Zone", "0.00", "0.22", "18.31", "0:22", "11:20"],
        ["9B", "🔧 Regroup OUT & Service F IN", "0.00", "0.00", "0.00", "0:06", "11:26"],
        ["Service F", "🔧 Service F", "31.69", "13.20", "44.89", "0:30", ""],
        ["9C", "🔧 Service F Out", "0.00", "0.00", "0.00", "", "11:56"],
        ["RZ6", "⛽ Refuel Zone 6", "12.10", "0.00", "29.97", "", ""],
        ["9D", "🔄 Regroup IN", "0.00", "0.10", "0.10", "0:03", "11:59"],
        ["9E", "🔄 Regroup OUT", "0.00", "0.00", "0.00", "", "12:29"],
        ["10", "🏆 Hon. Peter Ogwang", "0.00", "17.55", "17.55", "0:22", "12:51"],
        ["SS10", "⭐ SS10 – Hon. Peter Ogwang (Power Stage)", "12.10", "0.00", "12.10", "", "12:54"],
        ["10A", "🔧 Service G IN", "0.00", "0.22", "12.32", "0:15", "13:09"],
        ["Service G", "🔧 Flex Service G", "12.10", "17.87", "29.97", "0:10", ""],
        ["10B", "🔧 Service G OUT", "0.00", "0.00", "0.00", "", "13:19"],
        ["10C", "🏁 End Rally Parc Fermé (early check-in permitted)", "0.00", "0.50", "0.50", "0:05", "13:24"],
    ];

    // Force stages for countdown
    if (empty($stages)) {
        $stages = [
            ['stage_name' => 'SS1 – Segamu 14 (1)', 'stage_date' => '2026-07-24', 'scheduled_time' => '09:00'],
            ['stage_name' => 'SS2 – IUEA (1)', 'stage_date' => '2026-07-24', 'scheduled_time' => '09:28'],
            ['stage_name' => 'SS3 – Segamu 14 (2)', 'stage_date' => '2026-07-24', 'scheduled_time' => '10:55'],
            ['stage_name' => 'SS4 – IUEA (2)', 'stage_date' => '2026-07-24', 'scheduled_time' => '11:23'],
            ['stage_name' => 'SS5A – Capt. Mukula (1)', 'stage_date' => '2026-07-24', 'scheduled_time' => '13:22'],
            ['stage_name' => 'SS5B – Capt. Mukula (2)', 'stage_date' => '2026-07-24', 'scheduled_time' => '15:56'],
            ['stage_name' => 'SS6 – MMC (1)', 'stage_date' => '2026-07-25', 'scheduled_time' => '09:00'],
            ['stage_name' => 'SS7 – Steadfast Forwarders (1)', 'stage_date' => '2026-07-25', 'scheduled_time' => '09:21'],
            ['stage_name' => 'SS8 – MMC (2)', 'stage_date' => '2026-07-25', 'scheduled_time' => '10:37'],
            ['stage_name' => 'SS9 – Steadfast Forwarders (2)', 'stage_date' => '2026-07-25', 'scheduled_time' => '10:58'],
            ['stage_name' => 'SS10 – Hon. Peter Ogwang (Power Stage)', 'stage_date' => '2026-07-25', 'scheduled_time' => '12:54'],
        ];
    }

} elseif ($selected_rally_key == 'rwenzori_region_2026') {
    // ----- DAY 1 – Friday 4th September 2026 (Rwenzori Region) -----
    $schedule_friday = [
        ["TC0", "🏁 Start - Panorama Hotel, KYENJOJO", "0.00", "0.00", "0.00", "", "09:30"],
        ["TC0A", "🚗 Dr Maseruka", "0.00", "3.03", "3.03", "00:10", "09:40"],
        ["CS1", "⚡ CS1 – DR MASERUKA 1", "18.12", "0.00", "18.12", "", "09:43"],
        ["TC2", "🏁 Roma Motors", "0.00", "1.80", "19.92", "00:25", "10:08"],
        ["CS2", "⚡ CS2 – ROMA MOTORS", "15.12", "0.00", "15.12", "", "10:11"],
        ["TC2B", "🔄 Regroup In, Service A - IN", "0.00", "12.86", "30.98", "00:38", "10:21"],
        ["Service A", "🔧 Service A (DISTRICT HQ Grounds)", "0.00", "0.00", "33.24", "01:15", "11:36"],
        ["Service A-OUT", "🔧 Service A - OUT", "0.00", "17.69", "17.69", "00:30", "12:06"],
        ["RZ1", "⛽ Refuel - All Competitors", "0.00", "4.83", "22.95", "", ""],
        ["CS3", "⚡ CS3 – DR MASERUKA 2", "18.12", "0.00", "18.12", "", "12:44"],
        ["Regroup B In", "🔄 Regroup B In", "0.00", "1.80", "19.92", "00:25", "13:04"],
        ["Service B", "🔧 Service B (DISTRICT HQ Grounds)", "0.00", "4.83", "22.95", "00:30", "13:34"],
        ["RZ2", "⛽ Refuel - All Competitors", "4.55", "10.15", "14.70", "", ""],
        ["CS4A", "⚡ CS4A – Park Ferme 1, In (K.S.P)", "0.00", "0.00", "0.00", "", ""],
        ["CS4B", "⚡ CS4B – WALTS AUTO (SSS A)", "0.00", "0.00", "0.00", "", ""],
        ["Parc Ferme 1 Out", "🏁 Parc Ferme 1 - Out", "0.00", "0.00", "0.00", "", ""],
        ["CS4C", "⚡ WALTS AUTO (SSS B)", "0.00", "0.00", "0.00", "", ""],
        ["Service C IN", "🔧 Service C - IN", "0.00", "0.00", "0.00", "00:45", ""],
        ["Service C OUT", "🔧 Service C - OUT", "0.00", "0.00", "0.00", "", ""],
        ["RZ3", "⛽ Refuel - All Competitors", "4.55", "10.15", "14.70", "", ""],
        ["CS4D", "⚡ WALTS AUTO (SSS B) - 2", "0.00", "0.00", "0.00", "", ""],
        ["Parc Ferme 2 In", "🏁 Parc Ferme 2 - In", "0.00", "0.00", "0.00", "", ""],
        ["Overnight", "🌙 Overnight Parc Ferme - IN (Panorama Hotel)", "0.00", "0.00", "0.00", "", ""],
    ];

    // ----- DAY 2 – Saturday 5th September 2026 (Rwenzori Region) -----
    $schedule_saturday = [
        ["TC0", "🏁 Day 2 Start", "0.00", "0.00", "0.00", "", "06:00"],
        ["TC4H", "🏁 Parc Ferme - Out (Panorama Hotel)", "0.00", "75.25", "75.25", "02:00", "08:00"],
        ["TC4I", "🔧 Service D - IN", "0.00", "0.00", "0.00", "00:15", "08:15"],
        ["Service D", "🔧 Service D (Late Kabango Service Park)", "0.00", "0.00", "0.00", "", ""],
        ["TC4J", "🔧 Service D - OUT", "0.00", "0.00", "0.00", "", "08:30"],
        ["RZ4", "⛽ Refuel - All Competitors", "0.00", "0.00", "0.00", "", ""],
        ["TC4", "🚗 Distance to next Refuel: 28.63", "28.63", "20.33", "48.96", "", ""],
        ["TC5", "🌐 TradeMate Cloud", "0.00", "1.97", "1.97", "00:08", "08:38"],
        ["CS5", "⚡ CS5 – TRADEMATE CLOUD 1", "12.32", "0.00", "12.32", "", "08:41"],
        ["TC6", "🏁 Omunyeeto", "0.00", "9.85", "22.17", "00:28", "09:09"],
        ["CS6", "⚡ CS6 – OMUNYEETO 1", "16.31", "0.00", "16.31", "", "09:12"],
        ["TC6A", "🔄 Regroup In", "0.00", "8.51", "24.82", "00:30", "09:42"],
        ["TC6B", "🔧 Regroup Out, Service E - IN", "0.00", "0.00", "0.00", "00:38", "10:20"],
        ["Service E", "🔧 Service E (Late Kabango Service Park)", "28.63", "20.33", "48.96", "", ""],
        ["TC6C", "🔧 Service E - OUT", "0.00", "0.00", "0.00", "", "10:50"],
        ["RZ5", "⛽ Refuel - All Competitors", "0.00", "0.00", "0.00", "", ""],
        ["TC7", "🌐 TradeMate Cloud", "0.00", "1.97", "1.97", "00:08", "10:58"],
        ["CS7", "⚡ CS7 – TRADEMATE CLOUD 2", "12.32", "0.00", "12.32", "", "11:01"],
        ["TC8", "🏁 Omunyeeto", "0.00", "9.85", "22.17", "00:28", "11:29"],
        ["CS8", "⚡ CS8 – OMUNYEETO 2", "16.31", "0.00", "16.31", "", "11:32"],
        ["TC8A", "🔄 Regroup In", "0.00", "8.51", "24.82", "00:30", "12:02"],
        ["TC8B", "🔧 Regroup Out, Service F - IN", "0.00", "0.00", "0.00", "00:38", "12:40"],
        ["Service F", "🔧 Service F (Late Kabango Service Park)", "28.63", "20.33", "48.96", "", ""],
        ["TC8C", "🔧 Service F - OUT", "0.00", "0.00", "0.00", "", "13:10"],
        ["RZ6", "⛽ Refuel - All Competitors", "0.00", "0.00", "0.00", "", ""],
        ["TC9", "🌐 TradeMate Cloud", "0.00", "1.97", "1.97", "00:08", "13:18"],
        ["CS9", "⭐ CS9 – YAOBAI CEMENT POWER STAGE", "12.32", "0.00", "12.32", "", "13:21"],
        ["TC9A", "🔧 Service G - IN", "0.00", "3.38", "15.70", "00:20", "13:41"],
        ["Service G", "🔧 Service G (Late Kabango Service Park)", "12.32", "5.35", "17.67", "00:15", ""],
        ["TC9B", "🏁 Service G - OUT / End Parc Ferme - IN", "0.00", "0.00", "0.00", "", "13:56"],
    ];

    // FORCE stages for countdown
    $stages = [
        ['stage_name' => 'CS1 – DR MASERUKA 1', 'stage_date' => '2026-09-04', 'scheduled_time' => '09:43'],
        ['stage_name' => 'CS2 – ROMA MOTORS', 'stage_date' => '2026-09-04', 'scheduled_time' => '10:11'],
        ['stage_name' => 'CS3 – DR MASERUKA 2', 'stage_date' => '2026-09-04', 'scheduled_time' => '12:44'],
        ['stage_name' => 'CS4 – WALTS AUTO (SSS)', 'stage_date' => '2026-09-04', 'scheduled_time' => '14:00'],
        ['stage_name' => 'CS5 – TRADEMATE CLOUD 1', 'stage_date' => '2026-09-05', 'scheduled_time' => '08:41'],
        ['stage_name' => 'CS6 – OMUNYEETO 1', 'stage_date' => '2026-09-05', 'scheduled_time' => '09:12'],
        ['stage_name' => 'CS7 – TRADEMATE CLOUD 2', 'stage_date' => '2026-09-05', 'scheduled_time' => '11:01'],
        ['stage_name' => 'CS8 – OMUNYEETO 2', 'stage_date' => '2026-09-05', 'scheduled_time' => '11:32'],
        ['stage_name' => 'CS9 – YAOBAI CEMENT POWER STAGE', 'stage_date' => '2026-09-05', 'scheduled_time' => '13:21'],
    ];

} elseif ($selected_rally_key == 'kcb_gulu_2026') {
    // ----- DAY 1 – Friday, 9th October 2026 (Gulu Rally) -----
    $schedule_friday = [
        ["0",      "🏁 KCB Gulu Office – START",                           "0.00",  "0.00",  "0.00",  "",      "14:30"],
        ["0A",     "🏟️ Parc Ferme 1 – IN (Kaunda Grounds)",               "0.00",  "1.10",  "1.10",  "00:10", "14:40"],
        ["1",      "🚗 RR Super Special Stage 1",                                     "0.00",  "0.21",  "0.21",  "00:02", "14:42"],
        ["SSS1A",  "⚡ SSS1A – RR Super Special Stage 1 – Start","1.68","0.00",  "1.68",  "00:03", "14:45"],
        ["",       "🏁 Parc Ferme 2 – In",                                "0.00",  "0.15",  "1.83",  "00:05", "14:50"],
        ["",       "🔄 Parc Ferme 2 – Out",                               "0.00",  "0.00",  "0.00",  "01:21", "16:11"],
        ["",       "🚗 RR Super Special Stage 2 (Kaunda Grounds)",                    "0.00",  "0.21",  "0.21",  "00:02", "16:13"],
        ["SSS1B",  "⚡ SSS1B – RR Super Special Stage 2 – Start","1.68","0.00",  "1.68",  "00:03", "16:16"],
        ["1C",     "🔧 Service B – IN",                                   "0.00",  "0.12",  "1.80",  "00:05", "16:21"],
        ["Service A","🔧 Service A (Kaunda Grounds)",                                 "3.36",  "3.25",  "8.29",  "00:45", "17:06"],
        ["1D",     "🔧 Service A – OUT",                                  "0.00",  "0.00",  "0.00",  "",      "17:06"],
        ["RZ1",    "⛽ Refuel – All Competitors",                          "0.00",  "2.43",  "2.43",  "",      ""],
        ["1E",     "🌙 Overnight Parc Fermé – IN (Acholi Inn)*",           "0.00",  "2.43",  "2.43",  "00:10", "17:16"],
    ];
    // ----- DAY 2 – Saturday, 10th October 2026 -----
    $schedule_saturday = [
        ["1F",     "🌙 Perc Fermé – Out (Acholi Inn)",                    "0.00",  "0.00",  "0.00",  "",      "07:00"],
        ["1G",     "🔧 Remote Service – IN",                              "0.00",  "1.75",  "1.75",  "00:08", "07:08"],
        ["1H",     "🔧 Service B (Kaunda Grounds)",                                  "0.00",  "1.75",  "1.75",  "00:15", "07:23"],
        ["RZ2",    "⛽ Refuel – All Competitors",                         "0.00",  "0.00",  "0.00",  "",      ""],
        ["2",      "🌿 Lato Milk 1",                                                 "0.00",  "5.08",  "5.08",  "00:16", "07:39"],
        ["CS2",    "⚡ CS2 – Lato Milk 1",                               "11.21", "0.00",  "11.21", "00:03", "07:42"],
        ["3",      "🏗️ Yaobai Cement",                                              "0.00",  "12.28", "23.49", "00:20", "08:02"],
        ["CS3",    "⚡ CS3 – Yaobai Cement 1",                           "12.94", "0.00",  "12.94", "00:03", "08:05"],
        ["3A",     "🔄 Regroup & Technical Zone 1 – IN",                 "0.00",  "23.35", "36.29", "00:25", "08:30"],
        ["3B",     "🔧 Technical Zone 1 OUT / Service C – IN",            "0.00",  "0.00",  "0.00",  "00:06", "08:36"],
        ["Service C","🔧 Service C (Kaunda Grounds)",                                "24.15", "40.71", "64.86", "00:30", "09:06"],
        ["3C",     "🔧 Service C – OUT",                                 "0.00",  "0.00",  "0.00",  "",      "09:06"],
        ["RZ3",    "⛽ Refuel – All Competitors",                         "33.06", "58.73", "91.79", "",      ""],
        ["4",      "🏔️ No Blakes 1",                                                "0.00",  "9.19",  "9.19",  "00:20", "09:26"],
        ["CS4",    "⚡ CS4 – No Blakes 1",                               "15.01", "0.00",  "15.01", "00:03", "09:29"],
        ["5",      "🌊 Wobbly 1",                                                    "0.00",  "22.49", "37.50", "00:30", "09:59"],
        ["CS5",    "⚡ CS5 – Wobbly 1",                                  "18.05", "0.00",  "18.05", "00:03", "10:02"],
        ["5A",     "🔄 Regroup & Technical Zone 2 – IN",                 "0.00",  "27.05", "45.10", "00:30", "10:32"],
        ["5B",     "🔧 Technical Zone 2 OUT / Service D – IN",            "0.00",  "0.00",  "0.00",  "00:06", "10:38"],
        ["Service D","🔧 Service D (Kaunda Grounds)",                                "33.06", "58.73", "91.79", "00:30", "11:08"],
        ["5C",     "🔧 Service D – OUT",                                 "0.00",  "0.00",  "0.00",  "",      "11:08"],
        ["RZ4",    "⛽ Refuel – All Competitors",                         "24.15", "40.71", "64.86", "",      ""],
        ["6",      "🌿 Lato Milk 2",                                                 "0.00",  "5.08",  "5.08",  "00:16", "11:24"],
        ["CS6",    "⚡ CS6 – Lato Milk 2",                               "11.21", "0.00",  "11.21", "00:03", "11:27"],
        ["7",      "🏗️ Yaobai Cement 2",                                            "0.00",  "12.28", "23.49", "00:20", "11:47"],
        ["CS7",    "⚡ CS7 – Yaobai Cement 2",                           "12.94", "0.00",  "12.94", "00:03", "11:50"],
        ["7A",     "🔄 Regroup & Technical Zone 3 – IN",                 "0.00",  "23.35", "36.29", "00:25", "12:15"],
        ["7B",     "🔧 Technical Zone 3 OUT / Service E – IN",            "0.00",  "0.00",  "0.00",  "00:06", "12:21"],
        ["Service E","🔧 Service E (Kaunda Grounds)",                                "24.15", "40.71", "64.86", "00:30", "12:51"],
        ["7C",     "🔧 Service E – OUT",                                 "0.00",  "0.00",  "0.00",  "",      "12:51"],
        ["RZ5",    "⛽ Refuel – All Competitors",                         "33.06", "58.73", "91.79", "",      ""],
        ["8",      "🏔️ No Blakes 2",                                                "0.00",  "9.19",  "9.19",  "00:20", "13:11"],
        ["CS8",    "⚡ CS8 – No Blakes 2",                               "15.01", "0.00",  "15.01", "00:03", "13:14"],
        ["9",      "🌊 Wobbly 2",                                                    "0.00",  "22.49", "37.50", "00:18", "13:32"],
        ["CS9",    "⚡ CS9 – Wobbly 2",                                  "18.05", "0.00",  "18.05", "00:03", "13:35"],
        ["9A",     "🔄 Regroup & Technical Zone 4 – IN",                 "0.00",  "27.05", "45.10", "00:30", "14:05"],
        ["9B",     "🔧 Technical Zone 4 OUT / Service F – IN",            "0.00",  "0.00",  "0.00",  "00:06", "14:11"],
        ["Service F","🔧 Service F (Kaunda Grounds)",                                "33.06", "58.73", "91.79", "00:30", "14:41"],
        ["9C",     "🔧 Service F – OUT",                                 "0.00",  "0.00",  "0.00",  "",      "14:41"],
        ["RZ6",    "⛽ Refuel – All Competitors",                         "12.94", "37.77", "50.63", "",      ""],
        ["9D",     "🔄 Regroup – IN",                                    "0.00",  "0.00",  "0.00",  "00:20", "15:01"],
        ["9E",     "🔄 Regroup – OUT",                                   "0.00",  "0.08",  "0.08",  "00:02", "15:03"],
        ["10",     "🏗️ Yaobai Cement Power Stage",                                  "0.00",  "14.34", "14.34", "00:20", "15:23"],
        ["CS10",   "⭐ CS10 – Yaobai Cement Power Stage",                "12.94", "0.00",  "12.94", "00:03", "15:26"],
        ["10A",    "🔧 Service G – IN",                                  "0.00",  "23.35", "36.29", "00:25", "15:51"],
        ["Service G","🔧 Service G (Kaunda Grounds)",                                "12.94", "37.77", "50.63", "00:10", "16:01"],
        ["10B",    "🔧 Service G OUT / Holding Point IN",                            "0.00",  "0.15",  "0.15",  "00:04", "15:55"],
        ["10C",    "🏁 Holding Parc Fermé (Kaunda Grounds)",                         "0.00",  "0.00",  "0.00",  "02:00", "17:55"],
        ["",       "🏆 Podium & Awards (Acholi Inn)",                                "0.00",  "0.00",  "0.00",  "",      "17:55"],
    ];
    if (empty($stages)) {
        $stages = [
            ['stage_name' => 'SSS1A – RR Super Special Stage 1', 'stage_date' => '2026-10-09', 'scheduled_time' => '14:45'],
            ['stage_name' => 'SSS1B – RR Super Special Stage 2', 'stage_date' => '2026-10-09', 'scheduled_time' => '16:16'],
            ['stage_name' => 'CS2 – Lato Milk 1',                'stage_date' => '2026-10-10', 'scheduled_time' => '07:42'],
            ['stage_name' => 'CS3 – Yaobai Cement 1',            'stage_date' => '2026-10-10', 'scheduled_time' => '08:05'],
            ['stage_name' => 'CS4 – No Blakes 1',                'stage_date' => '2026-10-10', 'scheduled_time' => '09:29'],
            ['stage_name' => 'CS5 – Wobbly 1',                   'stage_date' => '2026-10-10', 'scheduled_time' => '10:02'],
            ['stage_name' => 'CS6 – Lato Milk 2',                'stage_date' => '2026-10-10', 'scheduled_time' => '11:27'],
            ['stage_name' => 'CS7 – Yaobai Cement 2',            'stage_date' => '2026-10-10', 'scheduled_time' => '11:50'],
            ['stage_name' => 'CS8 – No Blakes 2',                'stage_date' => '2026-10-10', 'scheduled_time' => '13:14'],
            ['stage_name' => 'CS9 – Wobbly 2',                   'stage_date' => '2026-10-10', 'scheduled_time' => '13:35'],
            ['stage_name' => 'CS10 – Yaobai Cement Power Stage', 'stage_date' => '2026-10-10', 'scheduled_time' => '15:26'],
        ];
    }
} else {
    // ----- Default Pearl of Africa Rally 2026 (Original) -----
    $schedule_friday = [
        ["TC0", "🏁 Hotel Africana (Start)", "0.00", "0.00", "0.00", "08:00", "08:00"],
        ["TC1A", "🏎️ SS1 - Robert Rukaari Start", "0.00", "15.50", "15.50", "09:45", "09:45"],
        ["CS1", "⚡ SS1 - Robert Rukaari", "18.72", "0.00", "18.72", "", "09:48"],
        ["TC1B", "🏁 SS1 Finish", "0.00", "4.20", "4.20", "10:22", "10:22"],
        ["TC2A", "🏎️ SS2 - Kaguta Start", "0.00", "12.30", "12.30", "11:05", "11:05"],
        ["CS2", "⚡ SS2 - Kaguta", "23.45", "0.00", "23.45", "", "11:08"],
        ["TC2B", "🏁 SS2 Finish", "0.00", "8.40", "8.40", "11:49", "11:49"],
        ["Service A", "🔧 Service A (Shell Lubricants)", "0.00", "9.50", "9.50", "12:15", "12:15"],
        ["TC3A", "🏎️ SS3 - Ankole Cow Start", "0.00", "18.20", "18.20", "13:40", "13:40"],
        ["CS3", "⚡ SS3 - Ankole Cow", "21.18", "0.00", "21.18", "", "13:43"],
        ["TC3B", "🏁 SS3 Finish", "0.00", "6.30", "6.30", "14:22", "14:22"],
        ["Regroup", "🔄 Regroup (Golf Course)", "0.00", "11.50", "11.50", "15:00", "15:00"],
        ["TC4A", "🏎️ SS4 - Charles Muhangi Start", "0.00", "8.20", "8.20", "15:48", "15:48"],
        ["CS4", "⚡ SS4 - Charles Muhangi", "15.33", "0.00", "15.33", "", "15:51"],
        ["TC4B", "🏁 SS4 Finish", "0.00", "5.80", "5.80", "16:20", "16:20"],
        ["Service B", "🔧 Service B (Shell Lubricants)", "0.00", "12.40", "12.40", "16:55", "16:55"],
    ];

    $schedule_saturday = [
        ["TC5", "🏁 Hotel Africana (Restart)", "0.00", "0.00", "0.00", "07:00", "07:00"],
        ["TC6A", "🏎️ SS5 - Mama Start", "0.00", "19.30", "19.30", "08:20", "08:20"],
        ["CS5", "⚡ SS5 - Mama", "17.85", "0.00", "17.85", "", "08:23"],
        ["TC6B", "🏁 SS5 Finish", "0.00", "7.20", "7.20", "08:55", "08:55"],
        ["TC7A", "🏎️ SS6 - Nalubale Start", "0.00", "14.50", "14.50", "09:45", "09:45"],
        ["CS6", "⚡ SS6 - Nalubale", "25.67", "0.00", "25.67", "", "09:48"],
        ["TC7B", "🏁 SS6 Finish", "0.00", "9.80", "9.80", "10:30", "10:30"],
        ["Service C", "🔧 Service C (Shell Lubricants)", "0.00", "11.30", "11.30", "11:00", "11:00"],
        ["TC8A", "🏎️ SS7 - Kalungi Start", "0.00", "16.40", "16.40", "12:15", "12:15"],
        ["CS7", "⚡ SS7 - Kalungi", "19.23", "0.00", "19.23", "", "12:18"],
        ["TC8B", "🏁 SS7 Finish", "0.00", "5.60", "5.60", "12:52", "12:52"],
        ["TC9A", "🏆 SS8 - Power Stage Start", "0.00", "13.20", "13.20", "13:45", "13:45"],
        ["CS8", "⭐ SS8 - Power Stage", "12.84", "0.00", "12.84", "", "13:48"],
        ["TC9B", "🏁 SS8 Finish", "0.00", "8.90", "8.90", "14:18", "14:18"],
        ["Service D", "🔧 Service D (Shell Lubricants)", "0.00", "10.50", "10.50", "14:50", "14:50"],
        ["TC10", "🏆 Hotel Africana (Finish)", "0.00", "15.30", "15.30", "15:30", "15:30"],
    ];

    if (empty($stages)) {
        $stages = [
            ['stage_name' => 'SS1 - Robert Rukaari', 'stage_date' => '2026-05-09', 'scheduled_time' => '09:48'],
            ['stage_name' => 'SS2 - Kaguta', 'stage_date' => '2026-05-09', 'scheduled_time' => '11:08'],
            ['stage_name' => 'SS3 - Ankole Cow', 'stage_date' => '2026-05-09', 'scheduled_time' => '13:43'],
            ['stage_name' => 'SS4 - Charles Muhangi', 'stage_date' => '2026-05-09', 'scheduled_time' => '15:51'],
            ['stage_name' => 'SS5 - Mama', 'stage_date' => '2026-05-10', 'scheduled_time' => '08:23'],
            ['stage_name' => 'SS6 - Nalubale', 'stage_date' => '2026-05-10', 'scheduled_time' => '09:48'],
            ['stage_name' => 'SS7 - Kalungi', 'stage_date' => '2026-05-10', 'scheduled_time' => '12:18'],
            ['stage_name' => 'SS8 - Power Stage', 'stage_date' => '2026-05-10', 'scheduled_time' => '13:48'],
        ];
    }
}

// ----- Day header labels per rally -----
if ($selected_rally_key == 'greater_masaka_2026') {
    $day1_label = 'FRIDAY 19 JUNE 2026';
    $day2_label = 'SATURDAY 20 JUNE 2026';
} elseif ($selected_rally_key == 'kcb_soroti_2026') {
    $day1_label = 'FRIDAY 24 JULY 2026';
    $day2_label = 'SATURDAY 25 JULY 2026';
} elseif ($selected_rally_key == 'rwenzori_region_2026') {
    $day1_label = 'FRIDAY 4 SEPTEMBER 2026';
    $day2_label = 'SATURDAY 5 SEPTEMBER 2026';
} elseif ($selected_rally_key == 'kcb_gulu_2026') {
    $day1_label = 'FRIDAY 9 OCTOBER 2026';
    $day2_label = 'SATURDAY 10 OCTOBER 2026';
} else {
    $day1_label = 'FRIDAY 8 MAY 2026';
    $day2_label = 'SATURDAY 9 MAY 2026';
}

$is_rwenzori = ($selected_rally_key == 'rwenzori_region_2026');

// ----- Calculate totals for the summary -----
if ($selected_rally_key == 'greater_masaka_2026') {
    $day1_cs = '44.94';
    $day1_liaison = '73.82*';
    $day1_total = '118.76*';
    $day2_cs = '98.39';
    $day2_liaison = '103.35*';
    $day2_total = '201.74*';
    $total_cs = '143.33';
    $total_liaison = '177.17*';
    $total_total = '320.50*';
    $total_percentage = '';
    $rally_title = 'Greater Masaka Rally 2026';
    $total_stages = '10 SS';
} elseif ($selected_rally_key == 'kcb_soroti_2026') {
    $day1_cs = '60.54';
    $day1_liaison = '56.18';
    $day1_total = '116.72';
    $day2_cs = '75.48';
    $day2_liaison = '97.46';
    $day2_total = '172.94';
    $total_cs = '136.02';
    $total_liaison = '153.64';
    $total_total = '289.66';
    $total_percentage = '100%';
    $rally_title = 'KCB National Rally Championship – Soroti Rally 2026';
    $total_stages = '10 SS';
} elseif ($is_rwenzori) {
    $day1_cs = '55.91';
    $day1_liaison = '35.70';
    $day1_total = '91.61';
    $day2_cs = '69.58';
    $day2_liaison = '121.26';
    $day2_total = '190.84';
    $total_cs = '125.49';
    $total_liaison = '156.96';
    $total_total = '282.45';
    $total_percentage = '44.43';
    $rally_title = 'KCB NRC 5 - Rwenzori Region Rally 2026';
    $total_stages = '7 CS';
} elseif ($selected_rally_key == 'kcb_gulu_2026') {
    $day1_cs = '3.36';
    $day1_liaison = '3.25';
    $day1_total = '8.29';
    $day2_cs = '127.36';
    $day2_liaison = '238.55';
    $day2_total = '365.68';
    $total_cs = '130.72';
    $total_liaison = '241.80';
    $total_total = '372.52';
    $total_percentage = '35.09';
    $rally_title = 'KCB NRC6 – Gulu Rally 2026';
    $total_stages = '11 CS';
} else {
    $day1_cs = '22.44';
    $day1_liaison = '153.78';
    $day1_total = '176.22';
    $day2_cs = '89.89';
    $day2_liaison = '180.41';
    $day2_total = '270.30';
    $total_cs = '112.33';
    $total_liaison = '334.19';
    $total_total = '446.52';
    $total_percentage = '';
    $rally_title = 'Pearl of Africa Rally 2026';
    $total_stages = '12 SS';
}

// Make sure stages is always an array
if (!is_array($stages) || empty($stages)) {
    $stages = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover, user-scalable=yes">
    <meta name="theme-color" content="#e10600">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Rally Hub">
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png">
    <link rel="icon" type="image/png" sizes="192x192" href="icon-192.png">
    <link rel="apple-touch-icon" href="apple-touch-icon.png">
    <meta name="description" content="Official Rally Hub - Live tracking, itinerary, and spectator information">
    <title>Rally Hub | <?php echo htmlspecialchars($rally['name']); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,300;14..32,400;14..32,500;14..32,600;14..32,700;14..32,800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css" />
    <script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
    <style>
        * { margin:0; padding:0; box-sizing:border-box; -webkit-tap-highlight-color:transparent; }
        body { font-family:'Inter',sans-serif; transition:background .3s,color .2s; line-height:1.5; overflow-x:hidden; }
        ::-webkit-scrollbar { width:8px; height:8px; }
        ::-webkit-scrollbar-track { background:rgba(0,0,0,.1); border-radius:10px; }
        ::-webkit-scrollbar-thumb { background:#e10600; border-radius:10px; }
        ::-webkit-scrollbar-thumb:hover { background:#b80500; }
        body.light { background:#f8fafc; color:#0f172a; }
        body.light .card,body.light .glass-card,body.light .schedule-table>div,body.light .info-card,
        body.light .countdown-card,body.light .viewing-point-card,body.light .tip-box,body.light .start-list-card {
            background:rgba(255,255,255,.95); backdrop-filter:blur(0); border:1px solid #e2e8f0;
            box-shadow:0 4px 6px -1px rgba(0,0,0,.05),0 2px 4px -1px rgba(0,0,0,.03);
        }
        body.light .navbar,body.light .hero { background:#fff; border-bottom:1px solid #e2e8f0; }
        body.light .countdown-timer { color:#e10600; }
        body.dark { background:#0b1120; color:#f1f5f9; }
        body.dark .card,body.dark .glass-card,body.dark .schedule-table>div,body.dark .info-card,
        body.dark .countdown-card,body.dark .viewing-point-card,body.dark .tip-box,body.dark .start-list-card {
            background:rgba(15,23,42,.85); backdrop-filter:blur(10px); border:1px solid #1e293b;
        }
        body.dark .navbar,body.dark .hero { background:#0f172a; border-bottom:1px solid #1e293b; }
        .container { max-width:1400px; margin:0 auto; padding:1.5rem; }
        .hero { text-align:center; padding:2rem 1rem; position:relative; overflow:hidden; }
        .hero::before { content:''; position:absolute; top:-50%; left:-50%; width:200%; height:200%;
            background:radial-gradient(circle,rgba(225,6,0,.1) 0%,transparent 70%); animation:rotate 20s linear infinite; }
        @keyframes rotate { from{transform:rotate(0)} to{transform:rotate(360deg)} }
        .hero h1 { font-size:2.5rem; font-weight:800; background:linear-gradient(135deg,#e10600,#ff6b6b,#e10600);
            background-size:200% 200%; -webkit-background-clip:text; background-clip:text; color:transparent;
            letter-spacing:-.02em; animation:gradientShift 3s ease infinite; position:relative; }
        @keyframes gradientShift { 0%{background-position:0% 50%} 50%{background-position:100% 50%} 100%{background-position:0% 50%} }
        .hero-logo { max-width:min(420px, 90%); width:100%; height:auto; position:relative; }
        .hero-logo-text {
            font-size: 4rem;
            font-weight: 900;
            background: linear-gradient(135deg, #e10600, #ff6b6b, #e10600);
            background-size: 200% 200%;
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            padding: 10px 0;
            animation: gradientShift 3s ease infinite;
            letter-spacing: -0.02em;
        }
        .hero .tagline { font-size:.85rem; opacity:.7; font-weight:500; margin-top:.5rem; }
        .rally-badge { display:inline-block; background:linear-gradient(135deg,#e10600,#ff4444); color:#fff;
            padding:.3rem 1.5rem; border-radius:40px; font-size:.75rem; font-weight:600; margin-top:1rem;
            box-shadow:0 4px 15px rgba(225,6,0,.3); animation:pulse 2s infinite; }
        .selector-section { padding:0 1rem; margin-bottom:1rem; }
        .selector-container { display:flex; gap:1rem; flex-wrap:wrap; align-items:flex-end;
            background:rgba(225,6,0,.08); padding:1.5rem; border-radius:28px; backdrop-filter:blur(10px); }
        .selector-group { flex:1; min-width:200px; }
        label { font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:1.5px; color:#e10600;
            display:block; margin-bottom:.5rem; }
        select,button { font-family:'Inter',sans-serif; }
        select { width:100%; padding:.85rem 1rem; border-radius:16px; border:2px solid transparent;
            background:#fff; font-weight:600; cursor:pointer; transition:all .3s; }
        select:focus { outline:none; border-color:#e10600; transform:translateY(-2px); }
        body.dark select { background:#1e293b; border-color:#334155; color:#fff; }
        .btn-primary { background:linear-gradient(135deg,#e10600,#ff4444); border:none; padding:.85rem 2rem;
            border-radius:16px; color:#fff; font-weight:700; cursor:pointer; transition:all .3s;
            text-transform:uppercase; letter-spacing:1px; font-size:.85rem; }
        .btn-primary:hover { transform:translateY(-2px); box-shadow:0 10px 25px -5px rgba(225,6,0,.4); }
        .btn-primary:active { transform:translateY(0); }
        .stats-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:1rem; margin:2rem 0; }
        .info-card { padding:1.2rem; border-radius:20px; transition:all .3s cubic-bezier(.4,0,.2,1); position:relative; overflow:hidden; }
        .info-card::before { content:''; position:absolute; top:0; left:-100%; width:100%; height:100%;
            background:linear-gradient(90deg,transparent,rgba(255,255,255,.1),transparent); transition:left .5s; }
        .info-card:hover::before { left:100%; }
        .info-card:hover { transform:translateY(-5px); box-shadow:0 20px 30px -12px rgba(0,0,0,.2); }
        .info-card h3 { font-size:.7rem; font-weight:700; color:#e10600; margin-bottom:.5rem; text-transform:uppercase; letter-spacing:1px; }
        .info-card p { font-size:1.3rem; font-weight:800; }
        .section-header { font-size:1.6rem; font-weight:800; margin:2.5rem 0 1.5rem; display:flex; align-items:center; gap:.75rem; position:relative; }
        .section-header i { color:#e10600; font-size:1.8rem; }
        .section-header::after { content:''; flex:1; height:2px; background:linear-gradient(90deg,#e10600,transparent); margin-left:1rem; }
        .countdown-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:1.5rem; }
        .countdown-card { border-radius:24px; padding:1.5rem; text-align:center; transition:all .3s; cursor:pointer; position:relative; overflow:hidden; }
        .countdown-card:hover { transform:translateY(-5px) scale(1.02); box-shadow:0 20px 35px -10px rgba(0,0,0,.3); }
        .countdown-card.live { border:2px solid #e10600; box-shadow:0 0 30px rgba(225,6,0,.5); animation:glow 1.5s infinite; }
        @keyframes glow { 0%,100%{box-shadow:0 0 5px rgba(225,6,0,.5)} 50%{box-shadow:0 0 25px rgba(225,6,0,.8)} }
        .countdown-card h3 { font-size:1.1rem; font-weight:700; margin-bottom:1rem; }
        .countdown-timer { font-size:2.2rem; font-weight:800; font-family:Monaco,Monospace; letter-spacing:3px;
            color:#e10600; margin:.8rem 0; text-shadow:0 0 10px rgba(225,6,0,.3); }
        .stage-status { display:inline-block; padding:.3rem 1.2rem; border-radius:40px; font-size:.7rem; font-weight:700; text-transform:uppercase; }
        .status-upcoming { background:#10b981; color:#fff; }
        .status-live { background:#e10600; color:#fff; animation:pulse 1s infinite; }
        .status-passed { background:#475569; color:#fff; }
        .map-container { position:relative; border-radius:28px; overflow:hidden; margin:1.5rem 0; box-shadow:0 20px 40px -12px rgba(0,0,0,.4); }
        #rallyMap { height:500px; width:100%; z-index:1; }
        .map-controls { position:absolute; bottom:20px; right:15px; z-index:1000; display:flex; flex-direction:column; gap:8px; }
        .map-control-btn { width:44px; height:44px; background:rgba(0,0,0,.8); backdrop-filter:blur(8px); border:none;
            border-radius:12px; color:#fff; font-size:1.2rem; cursor:pointer; transition:all .2s; }
        .map-control-btn:hover { background:#e10600; transform:scale(1.1); }
        .map-type-selector { position:absolute; top:15px; right:15px; z-index:1000; display:flex; gap:8px;
            background:rgba(0,0,0,.7); backdrop-filter:blur(8px); padding:8px 12px; border-radius:50px; }
        .map-type-btn { background:#1e293b; border:none; padding:6px 14px; border-radius:40px; font-size:.7rem;
            font-weight:600; cursor:pointer; color:#fff; transition:all .2s; }
        .map-type-btn.active { background:#e10600; transform:scale(1.05); }
        .filter-buttons { display:flex; gap:1rem; margin:1.5rem 0 1rem; flex-wrap:wrap; }
        .filter-btn { background:transparent; border:2px solid #e10600; padding:.6rem 1.5rem; border-radius:40px;
            font-size:.85rem; font-weight:700; cursor:pointer; transition:all .3s; }
        body.light .filter-btn, body.dark .filter-btn { color:#e10600; }
        .filter-btn:hover { transform:translateY(-2px); background:rgba(225,6,0,.1); }
        .filter-btn.active { background:#e10600; color:#fff; border-color:#e10600; box-shadow:0 5px 15px rgba(225,6,0,.3); }
        .viewing-point-card { border-radius:20px; padding:1.2rem; margin-bottom:1rem; transition:all .3s; cursor:pointer; }
        .viewing-point-card:hover { transform:translateX(8px); box-shadow:0 5px 20px rgba(0,0,0,.15); }
        .viewing-point-card h3 { font-size:1.1rem; margin-bottom:.5rem; color:#e10600; }
        .direction-btn { display:inline-flex; align-items:center; gap:8px; background:linear-gradient(135deg,#e10600,#ff4444);
            color:#fff; padding:8px 20px; border-radius:40px; text-decoration:none; font-size:.75rem; font-weight:600;
            margin-top:10px; transition:all .3s; }
        .direction-btn:hover { transform:translateX(5px); box-shadow:0 5px 15px rgba(225,6,0,.4); }
        .start-list-container { margin:1.5rem 0; }
        .start-list-card { border-radius:20px; padding:1rem; margin-bottom:.8rem; display:flex; align-items:center;
            gap:1rem; flex-wrap:wrap; transition:all .3s; animation:slideIn .5s ease; }
        @keyframes slideIn { from{opacity:0;transform:translateX(-20px)} to{opacity:1;transform:translateX(0)} }
        .start-list-card:hover { transform:translateX(5px); box-shadow:0 5px 20px rgba(0,0,0,.15); }
        .start-order { background:linear-gradient(135deg,#e10600,#ff4444); color:#fff; width:50px; height:50px;
            display:flex; align-items:center; justify-content:center; border-radius:60px; font-weight:800; font-size:1.3rem;
            box-shadow:0 5px 15px rgba(225,6,0,.3); }
        .start-details { flex:1; }
        .start-details h4 { font-size:1rem; font-weight:700; }
        .start-details p { font-size:.75rem; opacity:.7; }
        .start-car { font-family:monospace; font-weight:700; background:rgba(225,6,0,.15); padding:.3rem 1rem;
            border-radius:30px; font-size:.75rem; }
        .driver-countdown { font-family: 'Monaco', monospace; background: rgba(225,6,0,0.1); padding: 2px 10px; border-radius: 30px; font-size: 0.8rem; }
        .schedule-table { overflow-x:auto; margin:1rem 0; border-radius:20px; }
        table { width:100%; border-collapse:separate; border-spacing:0; font-size:.75rem; }
        th { padding:1rem .8rem; text-align:center; font-weight:800; text-transform:uppercase; letter-spacing:1px;
            background:rgba(225,6,0,.15); border-bottom:2px solid #e10600; }
        td { padding:.8rem .6rem; text-align:center; border-bottom:1px solid rgba(225,6,0,.2); transition:background .2s; }
        tr:hover td { background:rgba(225,6,0,.05); }
        .tc-col { font-weight:800; background:rgba(225,6,0,.08); border-radius:12px 0 0 12px; }
        .total-row { background:linear-gradient(135deg,#e10600,#ff4444); color:#fff; font-weight:800; }
        .total-row td { border-bottom:none; }
        .two-col { display:grid; grid-template-columns:repeat(auto-fit,minmax(300px,1fr)); gap:1.5rem; margin:1.5rem 0; }
        .tip-box { padding:1.5rem; border-radius:20px; transition:all .3s; }
        .tip-box:hover { transform:translateY(-5px); }
        .tip-box h3 { font-size:1.2rem; margin-bottom:1rem; display:flex; align-items:center; gap:10px; }
        .tip-box ul { padding-left:1.5rem; }
        .tip-box li { margin-bottom:.6rem; font-size:.85rem; }
        .live-now-banner { background:linear-gradient(90deg,#e10600,#ff4444,#e10600); background-size:200% 100%;
            color:#fff; text-align:center; padding:14px; border-radius:60px; margin:1rem 0; font-weight:700;
            display:none; animation:pulse 1s infinite, gradientShift 2s ease infinite; cursor:pointer; }
        .theme-toggle { position:fixed; bottom:20px; right:20px; z-index:1000; }
        .notif-toggle { position:fixed; bottom:20px; right:85px; z-index:1000; }
        .notif-btn { width:55px; height:55px; background:linear-gradient(135deg,#1e293b,#334155); border-radius:50%;
            border:none; color:#fff; font-size:1.3rem; cursor:pointer; box-shadow:0 4px 20px rgba(0,0,0,.3);
            transition:all .3s; position:relative; }
        .notif-btn:hover { transform:scale(1.1); }
        .notif-btn.enabled { background:linear-gradient(135deg,#10b981,#059669); }
        .notif-btn .dot { position:absolute; top:6px; right:6px; width:10px; height:10px; border-radius:50%;
            background:#10b981; display:none; border:2px solid #0b1120; }
        .notif-btn.enabled .dot { display:block; }
        .theme-btn { width:55px; height:55px; background:linear-gradient(135deg,#e10600,#ff4444); border-radius:50%;
            border:none; color:#fff; font-size:1.4rem; cursor:pointer; box-shadow:0 4px 20px rgba(0,0,0,.3);
            transition:all .3s; }
        .theme-btn:hover { transform:scale(1.1) rotate(15deg); }
        .admin-link { position:fixed; bottom:20px; left:20px; background:rgba(0,0,0,.7); backdrop-filter:blur(8px);
            padding:8px 20px; border-radius:40px; color:#fff; text-decoration:none; font-size:.7rem; font-weight:600;
            z-index:1000; transition:all .3s; }
        .admin-link:hover { background:#e10600; transform:translateY(-2px); }
        .scroll-top { position:fixed; bottom:85px; right:20px; width:45px; height:45px; background:rgba(0,0,0,.7);
            backdrop-filter:blur(8px); border-radius:50%; display:flex; align-items:center; justify-content:center;
            color:#fff; cursor:pointer; z-index:1000; transition:all .3s; opacity:0; visibility:hidden; }
        .scroll-top.show { opacity:1; visibility:visible; }
        .scroll-top:hover { background:#e10600; transform:translateY(-3px); }
        footer { text-align:center; padding:2rem; font-size:.7rem; opacity:.6; }
        @media (max-width:768px) {
            .container { padding:1rem; }
            #rallyMap { height:350px; }
            .stats-grid { grid-template-columns:repeat(2,1fr); }
            .countdown-timer { font-size:1.5rem; }
            .hero h1 { font-size:1.8rem; }
            .section-header { font-size:1.3rem; }
            .start-order { width:40px; height:40px; font-size:1rem; }
            .hero-logo-text { font-size:2.5rem; }
        }
        @keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.85} }
        .loading { position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,.8); z-index:9999;
            display:flex; align-items:center; justify-content:center; flex-direction:column; gap:20px; display:none; }
        .loading.show { display:flex; }
        .spinner { width:50px; height:50px; border:4px solid rgba(225,6,0,.3); border-top-color:#e10600; border-radius:50%;
            animation:spin 1s linear infinite; }
        @keyframes spin { to{transform:rotate(360deg)} }

        /* ── Stage Status Banner ── */
        .stage-status-bar { position:sticky; top:0; z-index:999; padding:.6rem 1.2rem; display:flex; align-items:center; gap:.75rem;
            font-weight:700; font-size:.9rem; transition:all .3s; border-bottom:2px solid transparent; }
        .stage-status-bar.live  { background:linear-gradient(135deg,#e10600,#c00); color:#fff; border-color:#ff4444;
            animation:pulse-bar 2s infinite; box-shadow:0 4px 20px rgba(225,6,0,.5); }
        .stage-status-bar.upcoming { background:rgba(234,179,8,.15); color:#ca8a04; border-color:#eab308; }
        .stage-status-bar.complete  { background:rgba(16,185,129,.12); color:#059669; border-color:#10b981; }
        .stage-status-bar.idle { display:none; }
        @keyframes pulse-bar { 0%,100%{opacity:1} 50%{opacity:.85} }
        .stage-status-dot { width:10px; height:10px; border-radius:50%; flex-shrink:0; }
        .live  .stage-status-dot { background:#fff; animation:blink 1s infinite; }
        .upcoming .stage-status-dot { background:#eab308; }
        .complete .stage-status-dot { background:#10b981; }
        @keyframes blink { 0%,100%{opacity:1} 50%{opacity:0} }

        /* ── Live Timing Section ── */
        .timing-section { margin:2rem 0; }
        .timing-table { width:100%; border-collapse:collapse; border-radius:16px; overflow:hidden; }
        .timing-table th { background:linear-gradient(135deg,#e10600,#c00); color:#fff; padding:.75rem .6rem;
            font-size:.75rem; text-transform:uppercase; letter-spacing:1px; }
        .timing-table td { padding:.65rem .6rem; font-size:.82rem; border-bottom:1px solid rgba(225,6,0,.12); }
        .timing-table tr:nth-child(even) td { background:rgba(225,6,0,.04); }
        .timing-table tr:hover td { background:rgba(225,6,0,.1); }
        .pos-badge { display:inline-flex; align-items:center; justify-content:center; width:28px; height:28px;
            border-radius:50%; font-weight:800; font-size:.82rem; }
        .pos-1 { background:#FFD700; color:#000; }
        .pos-2 { background:#C0C0C0; color:#000; }
        .pos-3 { background:#CD7F32; color:#fff; }
        .pos-other { background:rgba(225,6,0,.15); color:#e10600; }
        .timing-updated { font-size:.7rem; opacity:.6; text-align:right; margin-top:.5rem; }
        .timing-error { text-align:center; padding:2rem; opacity:.6; font-size:.9rem; }
        .timing-tabs { display:flex; gap:.5rem; margin-bottom:1rem; flex-wrap:wrap; }
        .timing-tab { padding:.5rem 1.2rem; border-radius:30px; border:2px solid rgba(225,6,0,.3); background:transparent;
            cursor:pointer; font-weight:700; font-size:.78rem; transition:all .2s; }
        .timing-tab.active,.timing-tab:hover { background:#e10600; color:#fff; border-color:#e10600; }

        /* ── Push Notification Bell ── */
        .notif-toggle { position:fixed; bottom:80px; right:20px; z-index:1000; }
        .notif-btn { width:52px; height:52px; border-radius:50%; border:none; cursor:pointer;
            display:flex; align-items:center; justify-content:center; font-size:1.3rem;
            box-shadow:0 4px 15px rgba(0,0,0,.3); transition:all .3s; background:#e10600; color:#fff; }
        .notif-btn:hover { transform:scale(1.1); }
        .notif-btn.subscribed { background:#10b981; }
        .notif-toast { position:fixed; bottom:145px; right:16px; z-index:1001; background:rgba(15,23,42,.95);
            color:#fff; padding:.75rem 1.2rem; border-radius:16px; font-size:.82rem; max-width:260px;
            backdrop-filter:blur(10px); border:1px solid rgba(255,255,255,.1); opacity:0; transform:translateY(10px);
            transition:all .3s; pointer-events:none; }
        .notif-toast.show { opacity:1; transform:translateY(0); }
    </style>
</head>
<body class="<?php echo $theme; ?>">

<!-- Stage Status Bar -->
<div class="stage-status-bar idle" id="stageStatusBar">
    <div class="stage-status-dot"></div>
    <span id="stageStatusText">Loading...</span>
    <span style="margin-left:auto;font-size:.75rem;opacity:.7;" id="stageStatusTime"></span>
</div>

<div class="loading" id="loading">
    <div class="spinner"></div>
    <p style="color:white;">Loading rally data...</p>
</div>

<div class="hero">
    <?php 
    // Try multiple logo paths - the image will work on both mobile and web
    $logo_paths = [
        'images/rallyhub.svg',
        'images/rallyhub.png',
        'images/logo.svg',
        'images/logo.png',
        'rallyhub.svg',
        'rallyhub.png',
        'img/rallyhub.png',
        'img/rallyhub.svg'
    ];
    
    $logo_found = false;
    foreach ($logo_paths as $path) {
        if (file_exists($path) && is_readable($path) && filesize($path) > 100) {
            echo '<img src="' . $path . '" alt="Rally Hub" class="hero-logo" onerror="this.style.display=\'none\'">';
            $logo_found = true;
            break;
        }
    }
    
    if (!$logo_found) {
        // Fallback - text logo with styling
        echo '<div class="hero-logo-text">🏁 RALLY HUB</div>';
    }
    ?>
    <div class="tagline">Official Live Tracking & Itinerary</div>
    <div class="rally-badge">🏁 <?php echo htmlspecialchars($rally['name']); ?></div>
</div>

<!-- Rest of the HTML remains the same... -->
<div class="selector-section">
    <div class="selector-container">
        <div class="selector-group">
            <label><i class="fas fa-calendar-alt"></i> SELECT EVENT</label>
            <select name="rally" id="rallySelect">
                <?php
                $events = mysqli_query($conn, "SELECT rally_key, name FROM rally_events ORDER BY event_date DESC");
                if(mysqli_num_rows($events) > 0) {
                    while($event = mysqli_fetch_assoc($events)) {
                        $selected = ($selected_rally_key == $event['rally_key']) ? 'selected' : '';
                        echo '<option value="'.$event['rally_key'].'" '.$selected.'>'.htmlspecialchars($event['name']).'</option>';
                    }
                } else {
                    echo '<option value="pearl_of_africa_2026" '.($selected_rally_key=='pearl_of_africa_2026'?'selected':'').'>Pearl of Africa Rally 2026</option>';
                    echo '<option value="greater_masaka_2026" '.($selected_rally_key=='greater_masaka_2026'?'selected':'').'>Greater Masaka Rally 2026</option>';
                    echo '<option value="kcb_soroti_2026" '.($selected_rally_key=='kcb_soroti_2026'?'selected':'').'>KCB National Rally Championship – Soroti Rally 2026</option>';
                    echo '<option value="rwenzori_region_2026" '.($selected_rally_key=='rwenzori_region_2026'?'selected':'').'>KCB NRC 5 - Rwenzori Region Rally 2026</option>';
                    echo '<option value="kcb_gulu_2026" '.($selected_rally_key=='kcb_gulu_2026'?'selected':'').'>KCB NRC6 – Gulu Rally 2026</option>';
                }
                ?>
            </select>
        </div>
        <div>
            <label>&nbsp;</label>
            <button class="btn-primary" id="loadEventBtn"><i class="fas fa-sync-alt"></i> LOAD EVENT</button>
        </div>
    </div>
</div>

<div class="container">
    <!-- Stats -->
    <div class="stats-grid">
        <div class="info-card"><h3><i class="far fa-calendar-alt"></i> DATES</h3><p><?php echo htmlspecialchars($rally['dates']); ?></p></div>
        <div class="info-card"><h3><i class="fas fa-map-marker-alt"></i> MAIN HUB</h3><p><?php echo htmlspecialchars($rally['hub_location']); ?></p></div>
        <div class="info-card"><h3><i class="fas fa-tools"></i> SERVICE PARK</h3><p><?php echo htmlspecialchars($rally['service_park']); ?></p></div>
        <div class="info-card"><h3><i class="fas fa-flag-checkered"></i> TOTAL SS</h3><p><?php echo $rally['total_ss']; ?> stages</p></div>
        <div class="info-card"><h3><i class="fas fa-road"></i> TOTAL DIST</h3><p><?php echo $rally['total_km']; ?> km</p></div>
        <div class="info-card"><h3><i class="fas fa-clock"></i> MAX LATENESS</h3><p><?php echo htmlspecialchars($rally['max_lateness']); ?></p></div>
    </div>

    <!-- Countdown -->
    <div class="section-header"><i class="fas fa-hourglass-half"></i> <span>LIVE STAGE COUNTDOWN</span></div>
    <div id="liveNowBanner" class="live-now-banner" onclick="document.querySelector('.countdown-card.live')?.scrollIntoView({behavior:'smooth'})">
        <i class="fas fa-broadcast-tower"></i> 🔴 LIVE NOW: <span id="liveStageName"></span> - Click to view
    </div>
    <div class="countdown-grid" id="countdownContainer">
        <?php if(!empty($stages)): ?>
            <?php foreach($stages as $stage): 
                $stage_datetime = $stage['stage_date'].' '.$stage['scheduled_time'];
            ?>
            <div class="countdown-card" data-stage-datetime="<?php echo $stage_datetime; ?>" data-stage-name="<?php echo htmlspecialchars($stage['stage_name']); ?>">
                <h3><?php echo htmlspecialchars($stage['stage_name']); ?></h3>
                <div class="countdown-timer">--:--:--</div>
                <div class="stage-status status-upcoming">⏳ UPCOMING</div>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="countdown-card" style="grid-column:1/-1;">
                <h3>No stages available</h3>
                <div class="countdown-timer" style="font-size:1rem;">Please check back later</div>
            </div>
        <?php endif; ?>
    </div>


    <!-- Live Timing Results -->
    <div class="section-header timing-section"><i class="fas fa-stopwatch"></i> <span>LIVE RESULTS</span></div>
    <div class="timing-tabs">
        <button class="timing-tab active" onclick="showTimingTab('overall',this)">🏆 Overall</button>
        <button class="timing-tab" onclick="showTimingTab('stage',this)">⚡ Stage Times</button>
    </div>
    <div id="timingOverall">
        <div class="timing-error" id="timingOverallLoading"><i class="fas fa-spinner fa-spin"></i> Loading results...</div>
        <table class="timing-table" id="timingTable" style="display:none">
            <thead><tr>
                <th>Pos</th><th>Car</th><th>Driver</th><th>Class</th><th>Total Time</th><th>Status</th>
            </tr></thead>
            <tbody id="timingTableBody"></tbody>
        </table>
    </div>
    <div id="timingStage" style="display:none">
        <div class="timing-error" id="timingStageLoading"><i class="fas fa-spinner fa-spin"></i> Loading stage times...</div>
        <div id="stageSelectorWrap" style="display:none;overflow-x:auto;white-space:nowrap;padding:6px 0 10px;-webkit-overflow-scrolling:touch">
            <div id="stageSelector" style="display:inline-flex;gap:6px;padding:0 4px"></div>
        </div>
        <table class="timing-table" id="stageTimesTable" style="display:none">
            <thead><tr>
                <th>Pos</th><th>Car</th><th>Driver</th><th>Class</th><th>Time</th><th>Gap</th>
            </tr></thead>
            <tbody id="stageTimesTableBody"></tbody>
        </table>
    </div>
    <div class="timing-updated" id="timingUpdatedAt"></div>

    <!-- Map -->
    <div class="section-header"><i class="fas fa-map-marked-alt"></i> <span>SPECTATOR MAP</span></div>
    <div class="map-container">
        <div id="rallyMap"></div>
        <div class="map-type-selector">
            <button class="map-type-btn active" data-map="satellite">🛰️ SATELLITE</button>
            <button class="map-type-btn" data-map="streets">🗺️ STREETS</button>
            <button class="map-type-btn" data-map="dark">🌙 DARK</button>
        </div>
        <div class="map-controls">
            <button class="map-control-btn" id="zoomInBtn" title="Zoom In"><i class="fas fa-plus"></i></button>
            <button class="map-control-btn" id="zoomOutBtn" title="Zoom Out"><i class="fas fa-minus"></i></button>
            <button class="map-control-btn" id="resetMapBtn" title="Reset View"><i class="fas fa-home"></i></button>
            <button class="map-control-btn" id="locateMeBtn" title="My Location"><i class="fas fa-location-dot"></i></button>
        </div>
    </div>

    <!-- Viewing Points -->
    <div class="section-header"><i class="fas fa-binoculars"></i> <span>VIEWING POINTS</span></div>
    <div class="filter-buttons">
        <button class="filter-btn active" data-type="all">ALL POINTS</button>
        <button class="filter-btn" data-type="spectator">📸 SPECTATOR SPOTS</button>
        <button class="filter-btn" data-type="service">🔧 SERVICE / REGROUP</button>
    </div>
    <div id="viewingPointsList">
        <?php if(count($viewing_points) > 0): ?>
            <?php foreach($viewing_points as $point): ?>
            <div class="viewing-point-card" data-point-type="<?php echo $point['point_type']; ?>">
                <h3><i class="fas fa-map-pin"></i> <?php echo htmlspecialchars($point['point_name']); ?></h3>
                <p><strong>Stage:</strong> <?php echo htmlspecialchars($point['stage_name']); ?></p>
                <p><strong>Best for:</strong> <?php echo htmlspecialchars($point['best_for']); ?></p>
                <?php if($point['latitude'] && $point['longitude'] && $point['latitude'] != 0 && $point['longitude'] != 0): ?>
                <a href="https://www.google.com/maps?q=<?php echo $point['latitude']; ?>,<?php echo $point['longitude']; ?>" target="_blank" class="direction-btn">
                    <i class="fas fa-directions"></i> GET DIRECTIONS
                </a>
                <?php else: ?>
                <button class="direction-btn disabled" disabled style="opacity:0.5; background:#666; cursor:not-allowed;">
                    <i class="fas fa-map-marker-alt"></i> COORDINATES PENDING
                </button>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="viewing-point-card"><p><i class="fas fa-info-circle"></i> 📍 No viewing points added yet. Admin will add coordinates soon.</p></div>
        <?php endif; ?>
    </div>

    <!-- START LIST ORDER -->
    <div class="section-header"><i class="fas fa-list-ol"></i> <span>START LIST ORDER</span></div>
    <div class="start-list-container" id="startListContainer">
        <?php if(count($start_list) > 0): ?>
            <?php foreach($start_list as $car): ?>
            <div class="start-list-card" data-start-time="<?php echo $car['start_time']; ?>">
                <div class="start-order">#<?php echo $car['start_order']; ?></div>
                <div class="start-details">
                    <h4><?php echo htmlspecialchars($car['driver_name']); ?> & <?php echo htmlspecialchars($car['codriver_name']); ?></h4>
                    <p><i class="fas fa-users"></i> <?php echo htmlspecialchars($car['team_name']); ?></p>
                    <?php if(!empty($car['start_time'])): ?>
                    <p style="font-size:0.8rem; margin-top:4px;">
                        <i class="fas fa-clock"></i> Starts at: <strong><?php echo date('h:i A', strtotime($car['start_time'])); ?></strong>
                        <span class="driver-countdown"></span>
                    </p>
                    <?php endif; ?>
                </div>
                <div class="start-car"><i class="fas fa-car"></i> <?php echo htmlspecialchars($car['car_model']); ?></div>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="start-list-card"><p><i class="fas fa-info-circle"></i> 🏎️ Start list will be updated by admin before the rally.</p></div>
        <?php endif; ?>
    </div>

    <!-- Itinerary Day 1 -->
    <div class="section-header"><i class="fas fa-sun"></i> <span>DAY 1 – <?php echo htmlspecialchars($day1_label); ?></span></div>
    <div class="schedule-table">
        <table>
            <thead>
                <tr><th>TC/CS</th><th>LOCATION</th><th>CS DIST (km)</th><th>LIAISON (km)</th><th>TOTAL (km)</th><th>TARGET</th><th>1ST CAR</th></tr>
            </thead>
            <tbody><?php foreach($schedule_friday as $item): ?><tr><td class="tc-col"><?php echo $item[0]; ?></td><td><?php echo $item[1]; ?></td><td><?php echo $item[2]; ?></td><td><?php echo $item[3]; ?></td><td><?php echo $item[4]; ?></td><td><?php echo $item[5]; ?></td><td><?php echo $item[6]; ?></td></tr><?php endforeach; ?></tbody>
        </table>
    </div>

    <!-- Itinerary Day 2 -->
    <div class="section-header"><i class="fas fa-moon"></i> <span>DAY 2 – <?php echo htmlspecialchars($day2_label); ?></span></div>
    <div class="schedule-table">
        <table>
            <thead>
                <tr><th>TC/CS</th><th>LOCATION</th><th>CS DIST (km)</th><th>LIAISON (km)</th><th>TOTAL (km)</th><th>TARGET</th><th>1ST CAR</th></tr>
            </thead>
            <tbody><?php foreach($schedule_saturday as $item): ?><tr><td class="tc-col"><?php echo $item[0]; ?></td><td><?php echo $item[1]; ?></td><td><?php echo $item[2]; ?></td><td><?php echo $item[3]; ?></td><td><?php echo $item[4]; ?></td><td><?php echo $item[5]; ?></td><td><?php echo $item[6]; ?></td></tr><?php endforeach; ?></tbody>
        </table>
    </div>

    <!-- Rally Totals Summary -->
    <div class="schedule-table">
        <table>
            <tbody>
                <?php if($selected_rally_key == 'greater_masaka_2026'): ?>
                <tr class="total-row"><td colspan="4"><strong>🏆 RALLY TOTALS</strong></td><td colspan="3"><strong>Greater Masaka Rally 2026</strong></td></tr>
                <tr><td></td><td><strong>SS (Competitive)</strong></td><td><strong>LIAISON</strong></td><td><strong>TOTAL</strong></td><td colspan="3"><strong>%</strong></td></tr>
                <tr><td>Day 1 Totals</td><td>(44.94 km)</td><td>(73.82 km*)</td><td>(118.76 km*)</td><td colspan="3"></td></tr>
                <tr><td>Day 2 Totals</td><td>(98.39 km)</td><td>(103.35 km*)</td><td>(201.74 km*)</td><td colspan="3"></td></tr>
                <tr class="total-row"><td><strong>TOTAL - 10 SS</strong></td><td><strong>(143.33 km)</strong></td><td><strong>(177.17 km*)</strong></td><td><strong>(320.50 km*)</strong></td><td colspan="3"></td></tr>
                <?php elseif($selected_rally_key == 'kcb_soroti_2026'): ?>
                <tr class="total-row"><td colspan="4"><strong>🏆 RALLY TOTALS</strong></td><td colspan="3"><strong>KCB National Rally Championship – Soroti Rally 2026</strong></td></tr>
                <tr><td></td><td><strong>SS (Competitive)</strong></td><td><strong>LIAISON</strong></td><td><strong>TOTAL</strong></td><td colspan="3"><strong>%</strong></td></tr>
                <tr><td>Day 1 Totals</td><td>(60.54 km)</td><td>(56.18 km)</td><td>(116.72 km)</td><td colspan="3">(40.3%)</td></tr>
                <tr><td>Day 2 Totals</td><td>(75.48 km)</td><td>(97.46 km)</td><td>(172.94 km)</td><td colspan="3">(59.7%)</td></tr>
                <tr class="total-row"><td><strong>TOTAL - 10 SS</strong></td><td><strong>(136.02 km)</strong></td><td><strong>(153.64 km)</strong></td><td><strong>(289.66 km)</strong></td><td colspan="3"><strong>100%</strong></td></tr>
                <?php elseif($is_rwenzori): ?>
                <tr class="total-row"><td colspan="4"><strong>🏆 RALLY TOTALS</strong></td><td colspan="3"><strong>KCB NRC 5 - Rwenzori Region Rally 2026</strong></td></tr>
                <tr><td></td><td><strong>CS (Competitive)</strong></td><td><strong>LIAISON</strong></td><td><strong>TOTAL</strong></td><td colspan="3"><strong>%</strong></td></tr>
                <tr><td>Leg 1 Totals</td><td>(55.91 km)</td><td>(35.70 km)</td><td>(91.61 km)</td><td colspan="3"></td></tr>
                <tr><td>Leg 2 Totals</td><td>(69.58 km)</td><td>(121.26 km)</td><td>(190.84 km)</td><td colspan="3"></td></tr>
                <tr class="total-row"><td><strong>TOTAL - 7 CS</strong></td><td><strong>(125.49 km)</strong></td><td><strong>(156.96 km)</strong></td><td><strong>(282.45 km)</strong></td><td colspan="3"><strong>44.43%</strong></td></tr>
                <?php elseif ($selected_rally_key == 'kcb_gulu_2026'): ?>
                <tr class="total-row"><td colspan="4"><strong>ð RALLY TOTALS</strong></td><td colspan="3"><strong>KCB NRC6 – Gulu Rally 2026</strong></td></tr>
                <tr><td></td><td><strong>CS (Competitive)</strong></td><td><strong>LIAISON</strong></td><td><strong>TOTAL</strong></td><td colspan="3"><strong>%</strong></td></tr>
                <tr><td>Day 1 Totals</td><td>(3.36 km)</td><td>(3.25 km)</td><td>(8.29 km)</td><td colspan="3"></td></tr>
                <tr><td>Day 2 Totals</td><td>(127.36 km)</td><td>(238.55 km)</td><td>(365.68 km)</td><td colspan="3">(35.09%)</td></tr>
                <tr class="total-row"><td><strong>TOTAL – 11 CS</strong></td><td><strong>(130.72 km)</strong></td><td><strong>(241.80 km)</strong></td><td><strong>(372.52 km)</strong></td><td colspan="3"><strong>35.09%</strong></td></tr>
                <?php else: ?>
                <tr class="total-row"><td colspan="4"><strong>LEG 2 TOTALS</strong></td><td><strong>(89.89)</strong></td><td colspan="2"><strong>(180.41) (270.30)</strong></td></tr>
                <tr><td colspan="7"><strong>TOTALS OF THE RALLY</strong></td></tr>
                <tr><td></td><td><strong>SS</strong></td><td><strong>LIAISON</strong></td><td><strong>TOTAL</strong></td><td colspan="3"><strong>%</strong></td></tr>
                <tr><td>Leg 1 Totals</td><td>(22.44)</td><td>(153.78)</td><td>(176.22)</td><td colspan="3"></td></tr>
                <tr><td>Leg 2 Totals</td><td>(89.89)</td><td>(180.41)</td><td>(270.30)</td><td colspan="3"></td></tr>
                <tr class="total-row"><td><strong>TOTAL - 12 SS</strong></td><td><strong>(112.33)</strong></td><td><strong>(334.19)</strong></td><td><strong>(446.52)</strong></td><td colspan="3"></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Fan Kit -->
    <div class="section-header"><i class="fas fa-backpack"></i> <span>FAN SURVIVAL KIT</span></div>
    <div class="two-col">
        <div class="tip-box"><h3><i class="fas fa-check-circle"></i> ESSENTIALS</h3><ul><li>💧 Water (2L+)</li><li>🧴 Sunscreen & hat</li><li>👟 Comfortable shoes</li><li>🔋 Power bank</li><li>🍎 Snacks & cash</li><li>😷 Dust mask</li><?php if($selected_rally_key == 'greater_masaka_2026'): ?><li>📍 Offline maps (Masaka area)</li><?php elseif($selected_rally_key == 'kcb_soroti_2026'): ?><li>📍 Offline maps (Soroti area)</li><?php elseif($is_rwenzori): ?><li>📍 Offline maps (Kyenjojo / Rwenzori region)</li><?php elseif($selected_rally_key=='kcb_gulu_2026'): ?><li>📍 Offline maps (Gulu / Northern Uganda)</li><?php endif; ?></ul></div>
        <div class="tip-box"><h3><i class="fas fa-ban"></i> DON'TS</h3><ul><li>Stand on outside of corners</li><li>Cross a live stage</li><li>Unauthorized drones</li><li>Litter</li><?php if($selected_rally_key == 'greater_masaka_2026' || $selected_rally_key == 'kcb_soroti_2026' || $is_rwenzori): ?><li>Ignore marshals' instructions</li><?php endif; ?></ul></div>
    </div>

    <div class="tip-box" style="text-align: center;">
        <p><em>"When that car flies past at 180 km/h, 2 meters from your feet… you'll understand why we love this sport."</em></p>
        <p style="margin-top: 1rem;"><strong>🏁 BE PATIENT. BE PREPARED. BE RESPECTFUL. HAVE FUN! 🏁</strong></p>
        <p style="font-size:0.7rem; margin-top:0.5rem;">
        #RallyHub
        <?php
        if ($selected_rally_key == 'greater_masaka_2026') {
            echo '#GreaterMasakaRally';
        } elseif ($selected_rally_key == 'kcb_soroti_2026') {
            echo '#SorotiRally #KCBNationalRallyChampionship';
        } elseif ($is_rwenzori) {
            echo '#RwenzoriRally #KCB5 #NRC5 #RallyHub';
        } elseif ($selected_rally_key == 'kcb_gulu_2026') {
            echo '#GuluRally #KCBNRC6 #NRC6 #RallyHub';
        } else {
            echo '#PearlOfAfricaRally';
        }
        ?>
        </p>
    </div>
</div>


<div class="notif-toggle">
    <div class="notif-toast" id="notifToast"></div>
    <button class="notif-btn" id="notifBtn" title="Get stage alerts" onclick="toggleNotifications()">
        <i class="fas fa-bell" id="notifIcon"></i>
    </button>
</div>

<footer>
    <p>© <?php echo date('Y'); ?> Rally Hub | All Rights Reserved | Install this app on your home screen for better experience</p>
</footer>

    <button class="notif-btn" id="notifToggle" title="Enable stage reminders">
        <i class="fas fa-bell"></i>
        <span class="dot"></span>
    </button>
</div>
<div class="theme-toggle">
    <button class="theme-btn" id="themeToggle"><i class="fas <?php echo $theme==='light'?'fa-moon':'fa-sun'; ?>"></i></button>
</div>
<div class="scroll-top" id="scrollTop">
    <i class="fas fa-arrow-up"></i>
</div>
<script>
let map, markers = [], allPoints = <?php echo json_encode($viewing_points); ?>;

function showLoading() {
    document.getElementById('loading').classList.add('show');
}
function hideLoading() {
    document.getElementById('loading').classList.remove('show');
}

function initMap() {
    const isMasaka = '<?php echo $selected_rally_key; ?>' === 'greater_masaka_2026';
    const isSoroti = '<?php echo $selected_rally_key; ?>' === 'kcb_soroti_2026';
    const isRwenzori = '<?php echo $selected_rally_key; ?>' === 'rwenzori_region_2026';
    const isGulu = '<?php echo $selected_rally_key; ?>' === 'kcb_gulu_2026';
    const center = isMasaka ? [-0.3339, 31.7351] : (isSoroti ? [1.85, 33.8] : (isRwenzori ? [0.6167, 30.2000] : (isGulu ? [2.782, 32.291] : [0.3136, 32.5811])));
    const defaultZoom = isMasaka ? 10 : (isSoroti ? 9 : (isRwenzori ? 9 : (isGulu ? 10 : 9)));
    map = L.map('rallyMap').setView(center, defaultZoom);
    setTimeout(() => map.invalidateSize(), 200);
    window.addEventListener('resize', () => map.invalidateSize());

    const layers = {
        satellite: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
            attribution: '&copy; <a href="https://www.esri.com/">Esri</a> World Imagery', maxZoom: 20
        }),
        streets: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>', maxZoom: 19
        }),
        dark: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: '&copy; <a href="https://www.esri.com/">Esri</a> Dark Gray', maxZoom: 16
        })
    };
    layers.satellite.addTo(map);

    function addMarkers(points) {
        markers.forEach(m => map.removeLayer(m));
        markers = [];
        points.forEach(p => {
            if(!p.latitude || !p.longitude || p.latitude == 0 || p.longitude == 0) return;
            const customIcon = L.divIcon({
                html: `<div style="background:#e10600; width:42px; height:42px; border-radius:50%; border:3px solid white; display:flex; align-items:center; justify-content:center; font-size:20px; box-shadow:0 4px 10px rgba(0,0,0,0.3);">📍</div>`,
                iconSize: [42,42], className: 'custom-marker', popupAnchor: [0,-20]
            });
            const m = L.marker([parseFloat(p.latitude), parseFloat(p.longitude)], { icon: customIcon }).addTo(map);
            m.bindPopup(`
                <div style="font-family:Inter; min-width:200px;">
                    <b style="color:#e10600; font-size:1rem;">${escapeHtml(p.point_name)}</b><br>
                    <span style="font-size:0.8rem;">📍 Stage: ${escapeHtml(p.stage_name)}</span><br>
                    <span style="font-size:0.8rem;">👁️ Best for: ${escapeHtml(p.best_for)}</span><br>
                    <hr style="margin:8px 0;">
                    <a href="https://www.google.com/maps/dir/?api=1&destination=${p.latitude},${p.longitude}" target="_blank" style="background:#e10600; color:white; padding:5px 12px; border-radius:20px; text-decoration:none; font-size:0.7rem; display:inline-block; margin-top:5px;">
                        🧭 GET DIRECTIONS
                    </a>
                </div>
            `);
            markers.push(m);
        });
        const validPoints = points.filter(p => p.latitude && p.longitude && p.latitude != 0 && p.longitude != 0);
        if(validPoints.length) {
            map.fitBounds(L.latLngBounds(validPoints.map(p => [p.latitude, p.longitude])), { padding: [50,50] });
        }
    }
    addMarkers(allPoints);

    document.querySelectorAll('.map-type-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.map-type-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            Object.values(layers).forEach(l => map.removeLayer(l));
            layers[btn.dataset.map].addTo(map);
        });
    });

    document.getElementById('zoomInBtn').addEventListener('click', () => map.zoomIn());
    document.getElementById('zoomOutBtn').addEventListener('click', () => map.zoomOut());
    document.getElementById('resetMapBtn').addEventListener('click', () => {
        const validPoints = allPoints.filter(p => p.latitude && p.longitude && p.latitude != 0 && p.longitude != 0);
        if(validPoints.length) {
            map.fitBounds(L.latLngBounds(validPoints.map(p => [p.latitude, p.longitude])), { padding: [50,50] });
        } else {
            map.setView(center, defaultZoom);
        }
    });
    document.getElementById('locateMeBtn').addEventListener('click', () => {
        if(navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(
                pos => {
                    map.setView([pos.coords.latitude, pos.coords.longitude], 14);
                    L.marker([pos.coords.latitude, pos.coords.longitude])
                        .addTo(map)
                        .bindPopup('<b>You are here!</b>')
                        .openPopup();
                },
                () => alert('❌ Location access denied. Please enable location services.')
            );
        } else {
            alert('❌ Geolocation is not supported by your browser.');
        }
    });
}

function updateCountdowns() {
    const now = new Date();
    let anyLive = false, liveName = '';
    document.querySelectorAll('.countdown-card').forEach(card => {
        const targetStr = card.dataset.stageDatetime;
        if(!targetStr) return;
        const target = new Date(targetStr);
        const diff = target - now;
        const timerDiv = card.querySelector('.countdown-timer');
        const statusSpan = card.querySelector('.stage-status');
        if(diff < 0 && diff > -3600000) {
            timerDiv.innerHTML = '🔴 LIVE NOW!';
            statusSpan.innerHTML = 'LIVE NOW';
            statusSpan.className = 'stage-status status-live';
            card.classList.add('live');
            anyLive = true;
            liveName = card.dataset.stageName;
        } else if(diff < -3600000) {
            timerDiv.innerHTML = '✓ COMPLETED';
            statusSpan.innerHTML = 'COMPLETED';
            statusSpan.className = 'stage-status status-passed';
            card.classList.remove('live');
        } else {
            const hours = Math.floor(diff / 3600000);
            const mins = Math.floor((diff % 3600000) / 60000);
            const secs = Math.floor((diff % 60000) / 1000);
            timerDiv.innerHTML = hours > 0 ? `${hours}h ${mins}m ${secs}s` : mins > 0 ? `${mins}m ${secs}s` : `${secs}s`;
            statusSpan.innerHTML = 'UPCOMING';
            statusSpan.className = 'stage-status status-upcoming';
            card.classList.remove('live');
        }
    });
    const banner = document.getElementById('liveNowBanner');
    if(anyLive && liveName) {
        document.getElementById('liveStageName').innerText = liveName;
        banner.style.display = 'block';
    } else {
        banner.style.display = 'none';
    }
}

function updateDriverCountdowns() {
    const now = new Date();
    document.querySelectorAll('.start-list-card').forEach(card => {
        const timeStr = card.dataset.startTime;
        if (!timeStr) return;
        const [h, m, s] = timeStr.split(':');
        const target = new Date();
        target.setHours(parseInt(h), parseInt(m), parseInt(s) || 0, 0);
        const diff = target - now;
        const span = card.querySelector('.driver-countdown');
        if (!span) return;
        if (diff < 0) {
            span.textContent = '🏁 STARTED';
            span.style.color = '#10b981';
        } else {
            const hours = Math.floor(diff / 3600000);
            const mins = Math.floor((diff % 3600000) / 60000);
            const secs = Math.floor((diff % 60000) / 1000);
            span.textContent = hours > 0 ? `${hours}h ${mins}m ${secs}s` : `${mins}m ${secs}s`;
        }
    });
}

function filterPoints(type) {
    document.querySelectorAll('.viewing-point-card').forEach(card => {
        if(type === 'all' || card.dataset.pointType === type) {
            card.style.display = 'block';
        } else {
            card.style.display = 'none';
        }
    });
    const filteredPoints = type === 'all' ? allPoints : allPoints.filter(p => p.point_type === type);
    updateMapMarkers(filteredPoints);
}

function updateMapMarkers(points) {
    if(!map) return;
    markers.forEach(m => map.removeLayer(m));
    markers = [];
    points.forEach(p => {
        if(!p.latitude || !p.longitude || p.latitude == 0 || p.longitude == 0) return;
        const icon = L.divIcon({
            html: `<div style="background:#e10600; width:32px; height:32px; border-radius:50%; display:flex; align-items:center; justify-content:center; color:white; font-size:14px; box-shadow:0 2px 5px rgba(0,0,0,0.2);">📍</div>`,
            iconSize: [32,32], className: 'custom-marker'
        });
        const m = L.marker([parseFloat(p.latitude), parseFloat(p.longitude)], { icon }).addTo(map);
        m.bindPopup(`<b>${escapeHtml(p.point_name)}</b><br>${escapeHtml(p.stage_name)}`);
        markers.push(m);
    });
}

function escapeHtml(s) {
    if(!s) return '';
    return s.replace(/[&<>]/g, function(m) {
        if(m === '&') return '&amp;';
        if(m === '<') return '&lt;';
        if(m === '>') return '&gt;';
        return m;
    });
}

window.addEventListener('scroll', () => {
    const scrollTop = document.getElementById('scrollTop');
    if(window.pageYOffset > 300) {
        scrollTop.classList.add('show');
    } else {
        scrollTop.classList.remove('show');
    }
});
document.getElementById('scrollTop').addEventListener('click', () => {
    window.scrollTo({ top: 0, behavior: 'smooth' });
});

document.getElementById('themeToggle').addEventListener('click', () => {
    const isLight = document.body.classList.contains('light');
    document.body.classList.toggle('light');
    document.body.classList.toggle('dark');
    const newTheme = isLight ? 'dark' : 'light';
    document.cookie = `rally_theme=${newTheme};path=/;max-age=2592000`;
    const icon = document.querySelector('#themeToggle i');
    icon.className = newTheme === 'light' ? 'fas fa-moon' : 'fas fa-sun';
});

document.getElementById('loadEventBtn').addEventListener('click', () => {
    const rally = document.getElementById('rallySelect').value;
    showLoading();
    window.location.href = '?rally=' + rally;
});


// ════════════════════════════════════════════════════════════════
//  STAGE STATUS BANNER
// ════════════════════════════════════════════════════════════════
const scheduleData = <?php
    // Build a flat array of all stages with dates for JS
    $js_stages = [];
    $all_schedule = array_merge($schedule_friday ?? [], $schedule_saturday ?? []);
    $day1_date = ($selected_rally_key == 'kcb_gulu_2026') ? '2026-10-09' : (
                 ($selected_rally_key == 'rwenzori_region_2026') ? '2026-09-04' : (
                 ($selected_rally_key == 'kcb_soroti_2026') ? '2026-07-24' : (
                 ($selected_rally_key == 'greater_masaka_2026') ? '2026-06-19' : '2026-05-08')));
    $day2_date = ($selected_rally_key == 'kcb_gulu_2026') ? '2026-10-10' : (
                 ($selected_rally_key == 'rwenzori_region_2026') ? '2026-09-05' : (
                 ($selected_rally_key == 'kcb_soroti_2026') ? '2026-07-25' : (
                 ($selected_rally_key == 'greater_masaka_2026') ? '2026-06-20' : '2026-05-09')));
    foreach($schedule_friday ?? [] as $s) {
        if(!empty($s[0]) && !empty($s[6])) {
            $js_stages[] = ['id'=>$s[0],'name'=>$s[1],'time'=>$day1_date.'T'.$s[6].':00','is_cs'=>(strlen($s[0])>=2 && strtoupper(substr($s[0],0,2))=='CS'||strtoupper(substr($s[0],0,3))=='SSS')];
        }
    }
    foreach($schedule_saturday ?? [] as $s) {
        if(!empty($s[0]) && !empty($s[6])) {
            $js_stages[] = ['id'=>$s[0],'name'=>$s[1],'time'=>$day2_date.'T'.$s[6].':00','is_cs'=>(strlen($s[0])>=2 && strtoupper(substr($s[0],0,2))=='CS'||strtoupper(substr($s[0],0,3))=='SSS')];
        }
    }
    echo json_encode($js_stages);
?>;

function updateStatusBar() {
    const bar   = document.getElementById('stageStatusBar');
    const text  = document.getElementById('stageStatusText');
    const clock = document.getElementById('stageStatusTime');
    if (!bar) return;
    const now = Date.now();
    // Find current or next CS/SSS stage
    const csStages = scheduleData.filter(s => s.is_cs);
    let live = null, next = null, lastDone = null;
    for (const s of csStages) {
        const t = new Date(s.time).getTime();
        const diff = t - now;
        if (diff < 0 && diff > -900000) { live = s; break; }       // within 15 min past = live
        if (diff >= 0 && (!next || t < new Date(next.time).getTime())) next = s;
        if (diff < -900000) lastDone = s;
    }
    if (live) {
        bar.className = 'stage-status-bar live';
        text.textContent = '🔴 LIVE: ' + live.name;
        clock.textContent = '';
    } else if (next) {
        const mins = Math.round((new Date(next.time).getTime() - now) / 60000);
        bar.className = 'stage-status-bar upcoming';
        if (mins < 60) {
            text.textContent = '⏳ Next: ' + next.name + ' — in ' + mins + ' min';
        } else {
            const h = Math.floor(mins/60), m = mins%60;
            text.textContent = '⏳ Next: ' + next.name + ' — in ' + h + 'h ' + m + 'm';
        }
        clock.textContent = next.time.slice(11,16);
    } else if (lastDone) {
        bar.className = 'stage-status-bar complete';
        text.textContent = '✅ Last completed: ' + lastDone.name;
        clock.textContent = '';
    } else {
        bar.className = 'stage-status-bar idle';
    }
}

// ════════════════════════════════════════════════════════════════
//  LIVE TIMING FEED
// ════════════════════════════════════════════════════════════════
let currentTimingTab = 'overall';
let lastTimingData   = null;

function showTimingTab(tab, btn) {
    currentTimingTab = tab;
    document.getElementById('timingOverall').style.display = tab==='overall' ? '' : 'none';
    document.getElementById('timingStage').style.display   = tab==='stage'   ? '' : 'none';
    document.querySelectorAll('.timing-tab').forEach(b => b.classList.remove('active'));
    if(btn) btn.classList.add('active');
    if(lastTimingData) renderTiming(lastTimingData);
}

function posBadge(pos) {
    const cls = pos==1?'pos-1':pos==2?'pos-2':pos==3?'pos-3':'pos-other';
    return `<span class="pos-badge ${cls}">${pos}</span>`;
}

// Rally key injected from PHP for conditional logic
const rallyKey = '<?php echo addslashes($selected_rally_key); ?>';

// results.bg proxy URLs — these are the two pages the proxy scrapes
const LIVE_STAGE_URL   = 'http://results.bg/uganda/Results/Result_Rally_Live_From.html';
const OVERALL_URL      = 'http://results.bg/uganda/Results/Result_All_SS.html';

function classBadge(cls) {
    if (!cls) return '';
    return `<span style="font-size:.68rem;padding:2px 8px;border-radius:20px;background:rgba(225,6,0,.12);color:#e10600;font-weight:700">${cls}</span>`;
}

function renderTiming(data) {
    // data = { live: <parseResultsHtml result>, overall: <parseAllStagesHtml result> }
    const live    = data.live    || {};
    const overall = data.overall || {};

    // ── Overall tab ────────────────────────────────────────────────
    const tbody = document.getElementById('timingTableBody');
    const overallRows = overall.results || [];
    if (overallRows.length > 0) {
        tbody.innerHTML = overallRows.map(r =>
            `<tr>
                <td>${posBadge(r.pos)}</td>
                <td><strong>#${r.no||''}</strong></td>
                <td style="text-align:left">${r.driver||''}${r.codriver ? '<br><small style="opacity:.6">'+r.codriver+'</small>' : ''}</td>
                <td>${classBadge(r.cls)}</td>
                <td style="font-family:monospace;font-size:.85rem"><strong>${r.time||''}</strong></td>
                <td style="font-family:monospace;font-size:.78rem;color:#666">${r.diff ? '+'+r.diff : ''}</td>
            </tr>`
        ).join('');
        document.getElementById('timingOverallLoading').style.display = 'none';
        document.getElementById('timingTable').style.display = '';
    } else {
        document.getElementById('timingOverallLoading').innerHTML =
            '<i class="fas fa-flag-checkered"></i> Overall classification will appear here once stages complete.';
        document.getElementById('timingTable').style.display = 'none';
    }

    // ── Stage Times tab — all stages with selector ────────────────
    const allStages = data.allStages || [];
    const stbody    = document.getElementById('stageTimesTableBody');
    const selWrap   = document.getElementById('stageSelectorWrap');
    const sel       = document.getElementById('stageSelector');

    if (allStages.length > 0) {
        document.getElementById('timingStageLoading').style.display = 'none';
        document.getElementById('stageTimesTable').style.display = '';
        selWrap.style.display = allStages.length > 1 ? '' : 'none';

        // Build stage selector buttons (only rebuild if stage list changed)
        const newTitles = allStages.map(s => s.title).join('|');
        if (sel.dataset.titles !== newTitles) {
            sel.dataset.titles = newTitles;
            sel.innerHTML = allStages.map((s, idx) =>
                `<button onclick="selectStage(${idx})" id="stageBtn${idx}"
                    style="padding:5px 10px;border-radius:20px;border:1px solid #ccc;background:${idx===0?'#c0392b':'#fff'};color:${idx===0?'#fff':'inherit'};cursor:pointer;font-size:.78rem;white-space:nowrap">
                    ${s.title}
                </button>`
            ).join('');
            window._allStagesData = allStages;
            selectStage(0);
        } else {
            // Refresh current stage data without resetting selection
            const cur = parseInt(sel.dataset.selected || '0');
            window._allStagesData = allStages;
            renderStageRows(allStages[cur] || allStages[0]);
        }
    } else {
        document.getElementById('timingStageLoading').innerHTML =
            '<i class="fas fa-flag-checkered"></i> Stage times will appear here once a stage is running.';
        document.getElementById('stageTimesTable').style.display = 'none';
        selWrap.style.display = 'none';
    }

    // uploaded-at timestamp from whichever source is fresher
    const updEl = document.getElementById('timingUpdatedAt');
    if (updEl) {
        const at = overall.uploadedAt || live.uploadedAt || live.fetchedAt || '';
        updEl.textContent = at ? 'Updated: ' + at : '';
    }
}

function selectStage(idx) {
    window._selectedStageIdx = idx;
    const allStages = window._allStagesData || [];
    // Update button styles
    allStages.forEach((_, i) => {
        const btn = document.getElementById('stageBtn' + i);
        if (!btn) return;
        if (i === idx) {
            btn.style.background = '#e63946';
            btn.style.color = '#fff';
            btn.style.borderColor = '#e63946';
        } else {
            btn.style.background = '';
            btn.style.color = '';
            btn.style.borderColor = '';
        }
    });
    if (allStages[idx]) renderStageRows(allStages[idx]);
}

function renderStageRows(stageObj) {
    const tbody = document.getElementById('stageTimesTableBody');
    const table = document.getElementById('stageTimesTable');
    const loading = document.getElementById('timingStageLoading');
    if (!tbody || !stageObj) return;

    const rows = stageObj.results || [];
    if (rows.length === 0) {
        loading.innerHTML = '<i class="fas fa-hourglass-half"></i> No times recorded yet for ' + (stageObj.title || 'this stage') + '.';
        loading.style.display = '';
        table.style.display = 'none';
        return;
    }

    loading.style.display = 'none';
    table.style.display = '';
    tbody.innerHTML = rows.map(r => `
        <tr>
            <td>${r.pos || ''}</td>
            <td>${r.no || r.car || ''}</td>
            <td>${r.driver || ''}</td>
            <td>${r.cls || r.class || ''}</td>
            <td>${r.time || ''}</td>
            <td>${r.diff || r.gap || ''}</td>
        </tr>`).join('');
}

async function fetchTimingResults() {
    // Gulu Rally uses local GPS-powered API instead of results.bg
    if (rallyKey === 'kcb_gulu_2026') {
        try {
            const res = await fetch('api_gulu_results.php?_=' + Date.now());
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            // data = { results:[...], stage:[...], uploadedAt:'...' }
            const combined = {
                overall:   { results: data.results || [], uploadedAt: data.uploadedAt || '' },
                live:      { results: (data.stage && data.stage[0] && data.stage[0].results) || [],
                             title: (data.stage && data.stage[0] && data.stage[0].title) || '' },
                allStages: data.stage || []
            };
            lastTimingData = combined;
            renderTiming(combined);
        } catch(e) {
            document.getElementById('timingOverallLoading').innerHTML =
                '<i class="fas fa-wifi"></i> Could not load Gulu results. Will retry in 30s.';
        }
        return;
    }

    const proxy = 'results-proxy.php';
    try {
        // Fetch both live stage and overall in parallel
        const [liveRes, overallRes] = await Promise.all([
            fetch(`${proxy}?url=${encodeURIComponent(LIVE_STAGE_URL)}`),
            fetch(`${proxy}?url=${encodeURIComponent(OVERALL_URL)}`),
        ]);
        const liveData    = liveRes.ok    ? await liveRes.json()    : {};
        const overallData = overallRes.ok ? await overallRes.json() : {};

        const combined = { live: liveData, overall: overallData };
        lastTimingData = combined;
        renderTiming(combined);
    } catch(e) {
        document.getElementById('timingOverallLoading').innerHTML =
            '<i class="fas fa-wifi"></i> Could not reach results feed. Will retry in 30s.';
    }
}

// ════════════════════════════════════════════════════════════════
//  PUSH NOTIFICATIONS
// ════════════════════════════════════════════════════════════════
const VAPID_PUBLIC = '<?php echo addslashes($vapid_public_key); ?>';
let swReg = null;

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64  = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw     = atob(base64);
    return Uint8Array.from([...raw].map(c => c.charCodeAt(0)));
}

function showNotifToast(msg, duration=3000) {
    const t = document.getElementById('notifToast');
    if(!t) return;
    t.textContent = msg;
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), duration);
}

async function toggleNotifications() {
    if(!('serviceWorker' in navigator) || !('PushManager' in window)) {
        showNotifToast('Push notifications not supported on this browser.');
        return;
    }
    const btn  = document.getElementById('notifBtn');
    const icon = document.getElementById('notifIcon');
    const sub  = await swReg?.pushManager.getSubscription();
    if (sub) {
        // Unsubscribe
        await sub.unsubscribe();
        await fetch('/api_push_subscribe.php', { method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({ action:'unsubscribe', endpoint: sub.endpoint }) });
        btn.classList.remove('subscribed');
        icon.className = 'fas fa-bell';
        showNotifToast('🔕 Stage alerts turned off.');
    } else {
        // Subscribe
        if(!VAPID_PUBLIC) { showNotifToast('Push notifications not configured.'); return; }
        const perm = await Notification.requestPermission();
        if(perm !== 'granted') { showNotifToast('Permission denied. Enable in browser settings.'); return; }
        try {
            const newSub = await swReg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(VAPID_PUBLIC),
            });
            const subData = newSub.toJSON();
            await fetch('/api_push_subscribe.php', { method:'POST', headers:{'Content-Type':'application/json'},
                body: JSON.stringify({ ...subData, rally_key: '<?php echo $selected_rally_key; ?>' }) });
            btn.classList.add('subscribed');
            icon.className = 'fas fa-bell-slash';
            showNotifToast('🔔 You\'ll get alerts when each stage starts!', 4000);
        } catch(e) {
            showNotifToast('Could not subscribe: ' + e.message);
        }
    }
}

async function initServiceWorker() {
    if(!('serviceWorker' in navigator)) return;
    try {
        swReg = await navigator.serviceWorker.register('/sw.js');
        // Update bell icon if already subscribed
        const sub = await swReg.pushManager.getSubscription();
        if(sub) {
            const btn  = document.getElementById('notifBtn');
            const icon = document.getElementById('notifIcon');
            if(btn)  btn.classList.add('subscribed');
            if(icon) icon.className = 'fas fa-bell-slash';
        }
    } catch(e) { /* SW not available */ }
}

document.addEventListener('DOMContentLoaded', () => {
    if(typeof L !== 'undefined') {
        initMap();
    } else {
        const mapDiv = document.getElementById('rallyMap');
        if(mapDiv) mapDiv.innerHTML = '<div style="display:flex;align-items:center;justify-content:center;height:100%;color:#e10600;font-size:1rem;padding:2rem;text-align:center;"><p>🗺️ Map unavailable offline.<br>Connect to internet to load map.</p></div>';
    }
    // Status bar
    updateStatusBar();
    setInterval(updateStatusBar, 30000);
    // Live timing – load immediately then every 30s
    fetchTimingResults();
    setInterval(fetchTimingResults, 30000);
    // Service worker + push
    initServiceWorker();
    updateCountdowns();
    setInterval(updateCountdowns, 1000);

    updateDriverCountdowns();
    setInterval(updateDriverCountdowns, 1000);

    document.querySelectorAll('.filter-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.filter-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            filterPoints(this.dataset.type);
        });
    });

    document.querySelectorAll('.viewing-point-card').forEach(card => {
        if(!card.dataset.pointType) card.dataset.pointType = 'spectator';
    });

    hideLoading();

    const observerOptions = { threshold: 0.1, rootMargin: '0px 0px -50px 0px' };
    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if(entry.isIntersecting) {
                entry.target.style.opacity = '1';
                entry.target.style.transform = 'translateY(0)';
            }
        });
    }, observerOptions);
    document.querySelectorAll('.info-card, .countdown-card, .viewing-point-card, .start-list-card').forEach(el => {
        el.style.opacity = '0';
        el.style.transform = 'translateY(20px)';
        el.style.transition = 'all 0.5s ease';
        observer.observe(el);
    });
});

setInterval(() => {
    updateCountdowns();
}, 30000);

const VAPID_PUBLIC_KEY = '<?php echo $vapid_public_key; ?>';
const CURRENT_RALLY_KEY = '<?php echo $selected_rally_key; ?>';
let swRegistration = null;

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('sw.js').then(reg => {
            swRegistration = reg;
            refreshNotifButtonState();
        }).catch(err => {
            console.log('Service worker registration failed:', err);
        });
    });
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; ++i) {
        outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
}

async function refreshNotifButtonState() {
    const btn = document.getElementById('notifToggle');
    if (!btn || !swRegistration) return;
    try {
        const sub = await swRegistration.pushManager.getSubscription();
        btn.classList.toggle('enabled', !!sub);
    } catch (e) { /* ignore */ }
}

async function enablePushNotifications() {
    if (!('Notification' in window) || !('PushManager' in window)) {
        alert('❌ Push notifications are not supported on this browser.');
        return;
    }
    if (!VAPID_PUBLIC_KEY) {
        alert('❌ Notifications are not configured yet. Please contact the admin.');
        return;
    }

    const permission = await Notification.requestPermission();
    if (permission !== 'granted') {
        alert('🔕 Notifications were not enabled. You can allow them anytime from your browser settings.');
        return;
    }

    if (!swRegistration) {
        swRegistration = await navigator.serviceWorker.ready;
    }

    try {
        let subscription = await swRegistration.pushManager.getSubscription();
        if (!subscription) {
            subscription = await swRegistration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(VAPID_PUBLIC_KEY)
            });
        }

        await fetch('push-subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'subscribe',
                subscription: subscription,
                rally_key: CURRENT_RALLY_KEY
            })
        });

        refreshNotifButtonState();
        alert('🔔 Stage reminders enabled! We\'ll notify you 10 minutes before each stage and when cars start.');
    } catch (err) {
        console.error('Push subscription failed:', err);
        alert('❌ Something went wrong enabling notifications. Please try again.');
    }
}

async function disablePushNotifications() {
    if (!swRegistration) return;
    try {
        const subscription = await swRegistration.pushManager.getSubscription();
        if (subscription) {
            await fetch('push-subscribe.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'unsubscribe', endpoint: subscription.endpoint })
            });
            await subscription.unsubscribe();
        }
        refreshNotifButtonState();
        alert('🔕 Stage reminders turned off.');
    } catch (err) {
        console.error('Unsubscribe failed:', err);
    }
}

document.getElementById('notifToggle').addEventListener('click', async () => {
    const btn = document.getElementById('notifToggle');
    if (btn.classList.contains('enabled')) {
        if (confirm('Turn off stage reminders?')) {
            await disablePushNotifications();
        }
    } else {
        await enablePushNotifications();
    }
});
</script>
</body>
</html>