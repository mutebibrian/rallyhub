<?php
header('Content-Type: application/json');

$host = 'localhost'; $db = 'waltvdzj_timing';
$user = 'walts_user'; $pass = 'WaltsRally2026!';
$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8", $user, $pass);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'POST required']); exit;
}

$sectionId = intval($_POST['section_id'] ?? 0);
if (!$sectionId) { echo json_encode(['error' => 'section_id required']); exit; }

if (empty($_FILES['kml']['tmp_name'])) { echo json_encode(['error' => 'KML file required']); exit; }

$kmlContent = file_get_contents($_FILES['kml']['tmp_name']);

// Parse gx:Track coords — format is "lon lat alt" per coord
preg_match_all('/<gx:coord>\s*([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)\s*<\/gx:coord>/', $kmlContent, $matches);

if (empty($matches[1])) {
    // Fallback: try standard KML LineString coordinates "lon,lat,alt"
    preg_match_all('/([-\d.]+),([-\d.]+),([-\d.]+)/', $kmlContent, $matches);
    if (empty($matches[1])) { echo json_encode(['error' => 'No coordinates found in KML']); exit; }
    $lons = $matches[1]; $lats = $matches[2];
} else {
    $lons = $matches[1]; $lats = $matches[2];
}

// First coord = start, last coord = finish
$startLng = floatval($lons[0]);
$startLat = floatval($lats[0]);
$endLng   = floatval($lons[count($lons)-1]);
$endLat   = floatval($lats[count($lats)-1]);

// Store full route as JSON for map drawing
$waypoints = [];
for ($i = 0; $i < count($lons); $i++) {
    $waypoints[] = ['lat' => floatval($lats[$i]), 'lng' => floatval($lons[$i])];
}

// Calculate distance (haversine along waypoints)
function haversineKm($lat1,$lon1,$lat2,$lon2){
    $R=6371; $dLat=deg2rad($lat2-$lat1); $dLon=deg2rad($lon2-$lon1);
    $a=sin($dLat/2)*sin($dLat/2)+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)*sin($dLon/2);
    return $R*2*atan2(sqrt($a),sqrt(1-$a));
}
$distKm = 0;
for ($i = 1; $i < count($lats); $i++) {
    $distKm += haversineKm(floatval($lats[$i-1]),floatval($lons[$i-1]),floatval($lats[$i]),floatval($lons[$i]));
}

$stmt = $pdo->prepare("
    UPDATE rally_sections SET
        start_lat = :start_lat, start_lng = :start_lng,
        end_lat   = :end_lat,   end_lng   = :end_lng,
        distance_km = :dist,
        route_waypoints = :waypoints
    WHERE id = :id
");
$stmt->execute([
    'start_lat' => $startLat, 'start_lng' => $startLng,
    'end_lat'   => $endLat,   'end_lng'   => $endLng,
    'dist'      => round($distKm, 3),
    'waypoints' => json_encode($waypoints),
    'id'        => $sectionId
]);

echo json_encode([
    'success'     => true,
    'section_id'  => $sectionId,
    'start'       => ['lat' => $startLat, 'lng' => $startLng],
    'finish'      => ['lat' => $endLat,   'lng' => $endLng],
    'distance_km' => round($distKm, 3),
    'coords_count'=> count($lons)
]);
