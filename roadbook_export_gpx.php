<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
require_once 'config/database.php';
$sectionId = intval($_GET['section_id'] ?? 0);
if (!$sectionId) { http_response_code(400); die('Missing section_id'); }
$s = $pdo->prepare("SELECT rs.*,re.event_name,re.event_date,re.location FROM rally_sections rs JOIN rally_events re ON re.id=rs.event_id WHERE rs.id=?");
$s->execute([$sectionId]); $section = $s->fetch(PDO::FETCH_ASSOC);
if (!$section) { http_response_code(404); die('Section not found'); }
$stmt = $pdo->prepare("SELECT * FROM roadbook_entries WHERE section_id=? ORDER BY entry_number ASC");
$stmt->execute([$sectionId]); $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (empty($entries)) { http_response_code(404); die('No entries for this section'); }
function toOpenRallyType($t){$m=['start'=>'start','finish'=>'finish','straight'=>'straight','slight_left'=>'easy_left','slight_right'=>'easy_right','easy_left'=>'easy_left','easy_right'=>'easy_right','medium_left'=>'medium_left','medium_right'=>'medium_right','tight_left'=>'hard_left','tight_right'=>'hard_right','hairpin_left'=>'hairpin_left','hairpin_right'=>'hairpin_right','t_left'=>'t_left','t_right'=>'t_right','t_straight'=>'straight','crossroads_left'=>'crossroads_left','crossroads_right'=>'crossroads_right','crossroads_straight'=>'straight','roundabout_left'=>'roundabout_left','roundabout_right'=>'roundabout_right','keep_left'=>'easy_left','keep_right'=>'easy_right','tc'=>'control','service'=>'service'];return $m[$t]??'straight';}
function toOpenRallyHazard($h){$m=['none'=>'0','caution'=>'1','danger'=>'2','dnm'=>'3','extreme'=>'3'];return $m[strtolower($h??'none')]??'0';}
function interpolateLatLng($sec,$km){$tot=floatval($sec['distance_km']);if($tot<=0)return[floatval($sec['start_lat']),floatval($sec['start_lng'])];$f=min(1,$km/$tot);return[round(floatval($sec['start_lat'])+$f*(floatval($sec['end_lat'])-floatval($sec['start_lat'])),7),round(floatval($sec['start_lng'])+$f*(floatval($sec['end_lng'])-floatval($sec['start_lng'])),7)];}
$stageName=preg_replace('/[^a-zA-Z0-9_-]/','_',$section['section_code']?:$section['section_name']);
$filename='roadbook_'.$stageName.'_'.date('Ymd').'.gpx';
header('Content-Type: application/gpx+xml');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('Cache-Control: no-cache');
$eventDate=$section['event_date']?date('Y-m-d',strtotime($section['event_date'])):date('Y-m-d');
$now=date('Y-m-d\TH:i:s\Z');
echo '<?xml version="1.0" encoding="UTF-8"?>'."\n";
?><gpx version="1.1" creator="Rally Hub" xmlns="http://www.topografix.com/GPX/1/1" xmlns:or="http://openrally.org/ns/1.0" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://www.topografix.com/GPX/1/1 http://www.topografix.com/GPX/1/1/gpx.xsd">
  <metadata>
    <name><?=htmlspecialchars($section['event_name'].' - '.$section['section_name'])?></name>
    <desc><?=htmlspecialchars($section['section_code'].' '.$section['distance_km'].'km')?></desc>
    <author><name>Rally Hub</name><link href="https://tracking.waltsrally.team"><text>Rally Hub</text></link></author>
    <time><?=$now?></time>
    <or:event><or:name><?=htmlspecialchars($section['event_name'])?></or:name><or:date><?=$eventDate?></or:date><or:location><?=htmlspecialchars($section['location'])?></or:location></or:event>
    <or:stage><or:name><?=htmlspecialchars($section['section_name'])?></or:name><or:code><?=htmlspecialchars($section['section_code'])?></or:code><or:distance unit="km"><?=$section['distance_km']?></or:distance><or:surface><?=htmlspecialchars($section['surface']??'gravel')?></or:surface></or:stage>
  </metadata>
<?php foreach($entries as $e):
if(!empty($e['gps_lat'])&&!empty($e['gps_lng'])){$lat=floatval($e['gps_lat']);$lng=floatval($e['gps_lng']);}
else{[$lat,$lng]=interpolateLatLng($section,floatval($e['cumulative_distance']));}
$orType=toOpenRallyType($e['tulip_type']??'straight');
$hazard=toOpenRallyHazard($e['hazard_level']??'none');
$notes=trim(str_replace(['[manual]','[auto]'],'',(($e['instruction']??'').' '.($e['note']??''))));
$distKm=floatval($e['cumulative_distance']);$partKm=floatval($e['partial_distance']);
?>  <wpt lat="<?=$lat?>" lon="<?=$lng?>">
    <name><?=htmlspecialchars($section['section_code'].'-'.$e['entry_number'])?></name>
    <desc><?=htmlspecialchars($notes?:$e['tulip_type'])?></desc>
    <sym>Flag</sym><type>OpenRally</type>
    <or:roadbook>
      <or:control><?=$e['entry_number']?></or:control>
      <or:tulip type="<?=$orType?>"><?=htmlspecialchars($notes)?></or:tulip>
      <or:distance><or:total unit="km"><?=number_format($distKm,3)?></or:total><or:partial unit="km"><?=number_format($partKm,3)?></or:partial></or:distance>
      <?php if($hazard!=='0'):?><or:hazard level="<?=$hazard?>"><?=htmlspecialchars($notes)?></or:hazard><?php endif;?>
      <or:gps_accurate><?=!empty($e['gps_lat'])?'true':'false'?></or:gps_accurate>
    </or:roadbook>
  </wpt>
<?php endforeach;?>
  <trk><name><?=htmlspecialchars($section['section_name'])?></name><trkseg>
    <trkpt lat="<?=floatval($section['start_lat'])?>" lon="<?=floatval($section['start_lng'])?>"><desc>Stage Start</desc></trkpt>
    <?php foreach($entries as $e):
    if(!empty($e['gps_lat'])&&!empty($e['gps_lng'])){$lat=floatval($e['gps_lat']);$lng=floatval($e['gps_lng']);}
    else{[$lat,$lng]=interpolateLatLng($section,floatval($e['cumulative_distance']));}
    ?><trkpt lat="<?=$lat?>" lon="<?=$lng?>"><desc><?=htmlspecialchars($e['tulip_type'].' '.floatval($e['cumulative_distance']).'km')?></desc></trkpt>
    <?php endforeach;?>
    <trkpt lat="<?=floatval($section['end_lat'])?>" lon="<?=floatval($section['end_lng'])?>"><desc>Flying Finish</desc></trkpt>
  </trkseg></trk>
</gpx>