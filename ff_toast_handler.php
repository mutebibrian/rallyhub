<?php
// ff_toast_handler.php — Flying-finish notification API endpoint
// Include this at the top of any page that needs FF toast polling.
// If ?action=new_ff is requested it outputs JSON and exits.
if(isset($_GET['action']) && $_GET['action']==='new_ff'){
    header('Content-Type: application/json');
    $eid  = intval($_GET['event_id']??0);
    $since= intval($_GET['since']??0);
    if(!$eid){
        // fall back to active event
        try{
            $r=$pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
            $eid=$r?intval($r['id']):0;
        }catch(Exception $e){}
    }
    if(!$eid){echo '[]';exit;}
    try{
        // Try joining via rally_section_id first, fall back to direct section id match
        $st=$pdo->prepare("
            SELECT f.id, f.car_number, f.elapsed_seconds, f.is_dnf,
                   COALESCE(rs.section_code,'SS') AS section_code,
                   COALESCE(rs.section_name,'')   AS section_name,
                   d.driver_name
            FROM rhl_ff_times f
            LEFT JOIN rally_sections rs
                   ON rs.id = f.section_id AND rs.event_id = :eid
            LEFT JOIN devices d ON d.car_number = f.car_number
            WHERE f.id > :since
              AND (rs.event_id = :eid2 OR rs.id IS NOT NULL)
            ORDER BY f.id ASC
            LIMIT 20
        ");
        $st->execute([':eid'=>$eid,':eid2'=>$eid,':since'=>$since]);
        echo json_encode(array_values($st->fetchAll(PDO::FETCH_ASSOC)));
    }catch(Exception $e){echo '[]';}
    exit;
}
