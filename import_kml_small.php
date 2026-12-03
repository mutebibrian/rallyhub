<?php
$kml_path = '/var/www/html/KCB_UMOSPOC_KABALEGA_RALLY_2026.kml';
if (!file_exists($kml_path)) { die("KML file not found at $kml_path\n"); }
require_once __DIR__ . '/rh_guard.php';
if (!rh_is_cli()) rh_require_staff(['admin','organiser','coc'], false);
require_once __DIR__ . '/rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE IF NOT EXISTS section_waypoints (id INT AUTO_INCREMENT PRIMARY KEY, section_id INT NOT NULL, lat DECIMAL(10,8) NOT NULL, lng DECIMAL(11,8) NOT NULL, point_order INT NOT NULL, INDEX idx_section (section_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
echo "Table ready\n";
$pdo->exec("DELETE FROM section_waypoints WHERE section_id IN (131,132,133,134,135,136,137)");
$route_map = ['SS4 CONFIRMED'=>[133,135],'LEG 2 - SS5&7'=>[134,136],'HB MAGALA-New'=>[132,137],'New Essy Kavuma'=>[131]];
$xml = new SimpleXMLElement(file_get_contents($kml_path));
$xml->registerXPathNamespace('k','http://www.opengis.net/kml/2.2');
$stmt = $pdo->prepare("INSERT INTO section_waypoints (section_id,lat,lng,point_order) VALUES (?,?,?,?)");
foreach ($xml->xpath('//k:Placemark') as $pm) {
    $name = (string)$pm->xpath('k:name')[0];
    $ls = $pm->xpath('.//k:LineString/k:coordinates');
    if (!$ls || !isset($route_map[$name])) continue;
    $coords = preg_split('/\s+/', trim((string)$ls[0]));
    foreach ($route_map[$name] as $sec_id) {
        foreach ($coords as $i => $c) { $p = explode(',',$c); if(count($p)<2)continue; $stmt->execute([$sec_id,$p[1],$p[0],$i+1]); }
        echo "Inserted ".count($coords)." pts for section $sec_id\n";
    }
}
$upd = $pdo->prepare("UPDATE rally_sections SET start_lat=?,start_lng=?,end_lat=?,end_lng=? WHERE id=?");
foreach ([[131,1.3303078,31.3181225,1.3994352,31.3741162],[132,1.5153450,31.3534738,1.4671351,31.4297084],[133,1.5655464,31.3138530,1.5313402,31.3364589],[134,1.5334880,31.3534550,1.6287502,31.3189618],[135,1.5655464,31.3138530,1.5313402,31.3364589],[136,1.5334880,31.3534550,1.6287502,31.3189618],[137,1.5153450,31.3534738,1.4671351,31.4297084]] as $u) $upd->execute([$u[1],$u[2],$u[3],$u[4],$u[0]]);
echo "Updated rally_sections\n";
echo "DONE! Total: ".$pdo->query("SELECT COUNT(*) FROM section_waypoints")->fetchColumn()." waypoints\n";
