<?php
// Busy race day: every open results page reloads itself every 4 s. Fans asking for the same page within
// 3 s get one shared copy, so 1,000 fans cost about the same as one (the page has nothing per-person).
$_rc=null;
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'&&!isset($_GET['admin'])){
    $_rd=sys_get_temp_dir().'/rh_results_cache';
    $_rq=$_GET;ksort($_rq);
    $_rc=$_rd.'/'.md5(strtolower($_SERVER['HTTP_HOST']??'').'|'.http_build_query($_rq)).'.html';
    $_rt=@filemtime($_rc);
    if($_rt&&time()-$_rt<3&&($_rh=@file_get_contents($_rc))!==false&&$_rh!==''){header('X-RH-Cache: HIT');echo $_rh;exit;}
    if(!is_dir($_rd))@mkdir($_rd,0700,true);
    ob_start(function($html)use($_rc){
        if(http_response_code()===200&&strpos($html,'</html>')!==false){$t=$_rc.'.'.getmypid();if(@file_put_contents($t,$html)!==false)@rename($t,$_rc);}
        return $html;
    });
}
require_once 'config/database.php';
$eventId=intval($_GET['event_id']??0);
if(!$eventId){$ev=$pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();$eventId=$ev['id']??0;}
$event=$pdo->prepare("SELECT * FROM rally_events WHERE id=?");$event->execute([$eventId]);$event=$event->fetch();
if(!$event)die('Event not found');
$branding=$pdo->prepare("SELECT * FROM rally_branding WHERE event_id=?");$branding->execute([$eventId]);$branding=$branding->fetch()?:[];
$primary=$branding['primary_color']??'#1565C0';
$secondary=$branding['secondary_color']??'#003087';
$champName=$branding['championship_name']??'Uganda National Rally Championship';
$venue=$branding['venue']??$event['location'];
$dateRange=$branding['date_range']??date('d M Y',strtotime($event['event_date']));
require_once __DIR__.'/results_lib.php';
require_once __DIR__.'/auto_penalties_lib.php';
rh_auto_run($pdo,$eventId);   // when automatic penalties are ON (at most once a minute)
[$sections,$devices,$results]=rh_results_load($pdo,$eventId);
// Live stage: the latest stage (itinerary order) with at least one result. The Stage tab follows it:
// opening the page shows it, and a page showing the live stage moves on by itself when the next stage's results come in.
$liveSection=0;foreach($sections as $_s)if(!empty($results[$_s['id']]))$liveSection=(int)$_s['id'];
// Category filter: All, NRC, Prem, Div.1, Div.2, 2WD, CRC (from each car's division and class in the entry list)
$cats=rh_result_categories();
$selCat=(string)($_GET['cat']??'All');
if(!in_array($selCat,$cats,true)){$selCat='All';$_old=strtolower(preg_replace('/[^a-z0-9]/i','',(string)($_GET['div']??$_GET['class']??'')));foreach($cats as $_c)if($_old!==''&&strtolower(preg_replace('/[^a-z0-9]/i','',$_c))===$_old)$selCat=$_c;}
if($selCat!=='All'){
    $devices=array_values(array_filter($devices,fn($d)=>rh_in_category($d,$selCat)));
    foreach($results as $_sid=>$_rows)$results[$_sid]=array_filter($_rows,fn($r)=>rh_in_category($r,$selCat));
}
$selDiv='';
$days=[];foreach($sections as $s)$days[$s['day_number']??1][]=$s;
// Sprint in loops (every stage a "Lane …" stage): stage buttons grouped Loop 1 / Loop 2, lane under the SS number
$sprintNav=null;
if($sections&&!array_filter($sections,fn($s)=>!preg_match('/\blane\s*[A-Z]\b/i',(string)($s['section_name']??'')))){
  require_once __DIR__.'/sprint_lib.php';[$_plan,,$_nl]=sprint_plan($sections);
  if($_nl>1){$sprintNav=[];foreach($sections as $s){$p=$_plan[(int)$s['id']];$s['_lane']='Lane '.$p['lane'];$sprintNav[$p['loop']][]=$s;}}
}
$selSection=intval($_GET['section_id']??($liveSection?:($sections[0]['id']??0)));
// cars are already filtered to the chosen category, so each tab ranks everyone left in one classification
$selClass='*';
function qs($over=[]){global $eventId,$view,$selSection,$selCat,$selLeg;$q=['event_id'=>$eventId,'view'=>$view,'section_id'=>$selSection,'leg'=>$selLeg,'cat'=>$selCat];foreach($over as $k=>$v)$q[$k]=$v;if(($q['cat']??'All')==='All')unset($q['cat']);if($q['view']!=='leg')unset($q['leg']);return '?'.http_build_query($q);}
$view=$_GET['view']??'stage';
if(!in_array($view,['stage','overall','leg','winners','penalties','entry'],true))$view='stage';
$selLeg=intval($_GET['leg']??0);if(!isset($days[$selLeg]))$selLeg=(int)array_key_first($days);
$multiLeg=count($days)>1;
$selSec=null;foreach($sections as $s){if($s['id']==$selSection){$selSec=$s;break;}}
function fmtT($s){if(!$s)return "--:--:--";$s=round($s,2);$h=floor($s/3600);$m=floor(fmod($s,3600)/60);$sc=floor(fmod($s,60));$cs=round(fmod($s,1)*100);if($cs>=100){$cs-=100;$sc++;}if($sc>=60){$sc-=60;$m++;}if($m>=60){$m-=60;$h++;}return $h.":".str_pad($m,2,"0",STR_PAD_LEFT).":".str_pad($sc,2,"0",STR_PAD_LEFT).".".str_pad($cs,2,"0",STR_PAD_LEFT);}
function fmtD($s){if(!$s||$s<=0)return "";return "+".number_format($s,1);}
function srcBadge($src){   // time source is for officials only; a notional time is marked N, as on official results
    return $src === 'notional' ? '<span title="Notional time: the stage was stopped and the Clerk of the Course set this time" style="margin-left:5px;font-size:10px;font-weight:800;background:#DBEAFE;color:#1D4ED8;border-radius:4px;padding:1px 4px;vertical-align:middle">N</span>' : '';
}
/** Stage name for fans without "Lane A/B": "Lane A (Loop 1)" -> "Loop 1" */
function pubStageName($n){$o=trim(preg_replace(['/\blane\s*[A-Z]\b/i','/[()]/','/\s+/'],['','',' '],(string)$n));return $o;}
function carLogoHtml($model,$size=28){
    $m=strtolower(trim($model??""));
    if(!$m)return "";
    $first=preg_replace("/\s.*/","",trim($m));
    $slug=preg_replace("/[^a-z0-9-]/","",$first);
    // 1. Local uploaded logo takes priority
    $up=__DIR__."/uploads/logos/".$slug.".png";
    if($slug&&file_exists($up))return "<img src=\"uploads/logos/".htmlspecialchars($slug).".png\" width=\"52\" height=\"22\" style=\"height:22px;width:52px;vertical-align:middle;margin-right:4px;object-fit:contain\" alt=\"".htmlspecialchars($slug)."\">";
    // 2. Wikimedia Commons logos for known brands
    $wikiLogos=[
        "subaru"    =>"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACgAAAAQCAYAAABk1z2tAAAAGXRFWHRTb2Z0d2FyZQBBZG9iZSBJbWFnZVJlYWR5ccllPAAAAyFpVFh0WE1MOmNvbS5hZG9iZS54bXAAAAAAADw/eHBhY2tldCBiZWdpbj0i77u/IiBpZD0iVzVNME1wQ2VoaUh6cmVTek5UY3prYzlkIj8+IDx4OnhtcG1ldGEgeG1sbnM6eD0iYWRvYmU6bnM6bWV0YS8iIHg6eG1wdGs9IkFkb2JlIFhNUCBDb3JlIDUuNS1jMDE0IDc5LjE1MTQ4MSwgMjAxMy8wMy8xMy0xMjowOToxNSAgICAgICAgIj4gPHJkZjpSREYgeG1sbnM6cmRmPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5LzAyLzIyLXJkZi1zeW50YXgtbnMjIj4gPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIgeG1sbnM6eG1wPSJodHRwOi8vbnMuYWRvYmUuY29tL3hhcC8xLjAvIiB4bWxuczp4bXBNTT0iaHR0cDovL25zLmFkb2JlLmNvbS94YXAvMS4wL21tLyIgeG1sbnM6c3RSZWY9Imh0dHA6Ly9ucy5hZG9iZS5jb20veGFwLzEuMC9zVHlwZS9SZXNvdXJjZVJlZiMiIHhtcDpDcmVhdG9yVG9vbD0iQWRvYmUgUGhvdG9zaG9wIENDIChXaW5kb3dzKSIgeG1wTU06SW5zdGFuY2VJRD0ieG1wLmlpZDoxMTBCOUUyMzQxRkUxMUUzOEU2MUUxMDBERkIyRUVENiIgeG1wTU06RG9jdW1lbnRJRD0ieG1wLmRpZDoxMTBCOUUyNDQxRkUxMUUzOEU2MUUxMDBERkIyRUVENiI+IDx4bXBNTTpEZXJpdmVkRnJvbSBzdFJlZjppbnN0YW5jZUlEPSJ4bXAuaWlkOjExMEI5RTIxNDFGRTExRTM4RTYxRTEwMERGQjJFRUQ2IiBzdFJlZjpkb2N1bWVudElEPSJ4bXAuZGlkOjExMEI5RTIyNDFGRTExRTM4RTYxRTEwMERGQjJFRUQ2Ii8+IDwvcmRmOkRlc2NyaXB0aW9uPiA8L3JkZjpSREY+IDwveDp4bXBtZXRhPiA8P3hwYWNrZXQgZW5kPSJyIj8+LeU+sQAABmtJREFUeNqUVmtvY1cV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",
        "toyota"    =>"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACgAAAAUCAYAAAD/Rn+7AAAAGXRFWHRTb2Z0d2FyZQBBZG9iZSBJbWFnZVJlYWR5ccllPAAAAyFpVFh0WE1MOmNvbS5hZG9iZS54bXAAAAAAADw/eHBhY2tldCBiZWdpbj0i77u/IiBpZD0iVzVNME1wQ2VoaUh6cmVTek5UY3prYzlkIj8+IDx4OnhtcG1ldGEgeG1sbnM6eD0iYWRvYmU6bnM6bWV0YS8iIHg6eG1wdGs9IkFkb2JlIFhNUCBDb3JlIDUuNS1jMDE0IDc5LjE1MTQ4MSwgMjAxMy8wMy8xMy0xMjowOToxNSAgICAgICAgIj4gPHJkZjpSREYgeG1sbnM6cmRmPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5LzAyLzIyLXJkZi1zeW50YXgtbnMjIj4gPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIgeG1sbnM6eG1wPSJodHRwOi8vbnMuYWRvYmUuY29tL3hhcC8xLjAvIiB4bWxuczp4bXBNTT0iaHR0cDovL25zLmFkb2JlLmNvbS94YXAvMS4wL21tLyIgeG1sbnM6c3RSZWY9Imh0dHA6Ly9ucy5hZG9iZS5jb20veGFwLzEuMC9zVHlwZS9SZXNvdXJjZVJlZiMiIHhtcDpDcmVhdG9yVG9vbD0iQWRvYmUgUGhvdG9zaG9wIENDIChXaW5kb3dzKSIgeG1wTU06SW5zdGFuY2VJRD0ieG1wLmlpZDpBQkY3QzEwOTQxRjUxMUUzODMxQ0M4NTlENEI3NDA1QSIgeG1wTU06RG9jdW1lbnRJRD0ieG1wLmRpZDpBQkY3QzEwQTQxRjUxMUUzODMxQ0M4NTlENEI3NDA1QSI+IDx4bXBNTTpEZXJpdmVkRnJvbSBzdFJlZjppbnN0YW5jZUlEPSJ4bXAuaWlkOkFCRjdDMTA3NDFGNTExRTM4MzFDQzg1OUQ0Qjc0MDVBIiBzdFJlZjpkb2N1bWVudElEPSJ4bXAuZGlkOkFCRjdDMTA4NDFGNTExRTM4MzFDQzg1OUQ0Qjc0MDVBIi8+IDwvcmRmOkRlc2NyaXB0aW9uPiA8L3JkZjpSREY+IDwveDp4bXBtZXRhPiA8P3hwYWNrZXQgZW5kPSJyIj8+lfD07AAACKVJREFUeNqclllsHPUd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",
        "mitsubishi"=>"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACgAAAAUCAYAAAD/Rn+7AAAAGXRFWHRTb2Z0d2FyZQBBZG9iZSBJbWFnZVJlYWR5ccllPAAABH9JREFUeNqslmtoHFUUx//3zmN3u3ltNo3m5aON1tYo9fHFVm2wWEuwhJJCoUlbPwi1RVT6pQEbqBVFEWJrMVArFWOsTZpUgoTUGLURsUmhxCRVhDa2kibrJjTZJLuzu/O41zu7IWxsk93ADhyGGe7jd885/3Mu4Zwj2ePnkaRjQGTA58/NHJ9wqfcVjXJdTzpFuaco+bKpAI5bRpJVAJkqCO2r3a/8dbMw68LJOmYygLElp2Vke5PuLSOFx+RLA0qSAnRdWGN+1rbVQoTifHe5VF11UcxcGjCFvVPy4L9YClACZRaMF2re1XsurSfiWyku8Tl+P3fQ8OYEYS4OWSC7k+5NU/GgpEUWNTsEvP37Z/SePgHnFF8q9FvDBeFTrRWAA9DZ4pYuD/qDgUWyXAHx+bMiG/Z+yHyjxeJH7DcXoZVpzqz78ulD5pOPjUC/ewTyHY70eDA7MH1Xy4mEwU80Vpq+6/Nwcc0oMJkvM3q4vkbRTUgCUIrqd1gqT4oiSTwSictW5B0xTJCyNcMErpjfYv/nfMgFpHNj2TXP9Bi4SAVCaVzVicrOWpcmkVjBudEELKKDSyLXHDYUEyekYK/X7o982lRB4J7DC8O9acOVlWffP8INS6SlDGtWg+nJhu71gLO4cHJodnpCTE0jboSDDt+E+d5x4FIvYJgxyMzXdrYRZ8E0YmpnYlEnJ+8caJ28txC3vV7cvvo3plq7YIQMRIRwdOFNnUophTglwIWSpuD/jMJq+Ao40wJqadDLnhhfcfSVcwxR4T0NGXu3dZJNz1/VrvsQbmyH9vV3MIMh0WwkkQR83tKWg3Zo599EnMnpFJuJ0P7aj+iYH/JLz8K5e1uH0tz9HEYm8vgHb52xfugGvu0CsRWsyCBC8fH85cvyR2qAc2WCCDhiMRVaOA+yzG1g/ucN6IPXwFaVROTyx7uZ2+0NN3eA9w0UElUVOSEOJPoyD8xSHoqKekVDaQd0TE2Ig4u9ctwINXdUsqbOPRwuPbEZWwiq8paN/axo5SQ7eqJJSEBP9JYJTSWByI+OLz46Zi0js1K7LOgRUJlA/mMoP/D0vo+hT2UtPBsTiISrvzS+rRbkjwcfqjrOMeO+cwyQ23XycPTFzQNM9Pd8oqRHJFx1glMHtE9aqrjuz4oXZTJvXGjTteflTtdT64as0tV+qf7AWS4EkzjG7tkMOqbrGqq5GSUWQfpUbA+yunvW65+3VcSLcgK8CK6E3JDn4K72bFH/VMzA/Wpll1T6yC2RfP+7lblg9l1ey+pPbc9IctNZHmB0khh1x3bxWJ2jCUq03wLqze0d2urisUAkCpWH4Mp0aM7a6hYWg0gca3cYFdFDp3es+G0wP22A+jed5UZv71o7TDakfRmw30zUPOXhR0ekI2+cn8kogOYphCnyKspFG9xddVHauvkKRzBhThzYwFjmVMOXO9Imktmffi61bvg8lNIFceGmJSmrSnzO0gdGeVQUaVGIJ+8vFq2QxgqENDjklfv6H6Syai2Yxzg1HNTMq9k5kGzv/wQYADyRG2jobcINAAAAAElFTkSuQmCC",
        "volkswagen"=>"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACgAAAAUCAYAAAD/Rn+7AAAAGXRFWHRTb2Z0d2FyZQBBZG9iZSBJbWFnZVJlYWR5ccllPAAAAyFpVFh0WE1MOmNvbS5hZG9iZS54bXAAAAAAADw/eHBhY2tldCBiZWdpbj0i77u/IiBpZD0iVzVNME1wQ2VoaUh6cmVTek5UY3prYzlkIj8+IDx4OnhtcG1ldGEgeG1sbnM6eD0iYWRvYmU6bnM6bWV0YS8iIHg6eG1wdGs9IkFkb2JlIFhNUCBDb3JlIDUuNS1jMDE0IDc5LjE1MTQ4MSwgMjAxMy8wMy8xMy0xMjowOToxNSAgICAgICAgIj4gPHJkZjpSREYgeG1sbnM6cmRmPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5LzAyLzIyLXJkZi1zeW50YXgtbnMjIj4gPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIgeG1sbnM6eG1wPSJodHRwOi8vbnMuYWRvYmUuY29tL3hhcC8xLjAvIiB4bWxuczp4bXBNTT0iaHR0cDovL25zLmFkb2JlLmNvbS94YXAvMS4wL21tLyIgeG1sbnM6c3RSZWY9Imh0dHA6Ly9ucy5hZG9iZS5jb20veGFwLzEuMC9zVHlwZS9SZXNvdXJjZVJlZiMiIHhtcDpDcmVhdG9yVG9vbD0iQWRvYmUgUGhvdG9zaG9wIENDIChXaW5kb3dzKSIgeG1wTU06SW5zdGFuY2VJRD0ieG1wLmlpZDozRUZCQTYzMzQxRjYxMUUzOUIyQUNDRjQ2MjgyMTVFMyIgeG1wTU06RG9jdW1lbnRJRD0ieG1wLmRpZDozRUZCQTYzNDQxRjYxMUUzOUIyQUNDRjQ2MjgyMTVFMyI+IDx4bXBNTTpEZXJpdmVkRnJvbSBzdFJlZjppbnN0YW5jZUlEPSJ4bXAuaWlkOjNFRkJBNjMxNDFGNjExRTM5QjJBQ0NGNDYyODIxNUUzIiBzdFJlZjpkb2N1bWVudElEPSJ4bXAuZGlkOjNFRkJBNjMyNDFGNjExRTM5QjJBQ0NGNDYyODIxNUUzIi8+IDwvcmRmOkRlc2NyaXB0aW9uPiA8L3JkZjpSREY+IDwveDp4bXBtZXRhPiA8P3hwYWNrZXQgZW5kPSJyIj8+MfVlRAAABb1JREFUeNq0lulPVGcUxp/Z92Fg2AeYYQYYLYgLgiBGQVxSBbXGnRq6+cUuNm1t0w+2/WQTmwZtmiamMWmDKMY2bkVcq1hQQFpQREERZpEZGBiYgQHuNnP7Dv0HIJneb2/ue9/zu+c857yPgOd5zOUZfGWHQCAAyzAYG/MiMEWF12ouKMgeHKaWu0ZmLD4/G82wLGSS0ERSrMxuSlW3S8XCRyKR0B8XHw2VSgOFQjl7TmJi8pziijHPh5wNoQBijuPzntmpPb2DfAbNiKHT6CFT8gjSHNzjgdi2bo8ZjLN0iVXpXL0ypY5AtQiFAmbe8eaTQaFQiBDHSjufOnY1PqZ28xId8nPisNQajRi1kBzGkT0ChHgRXB4at5r7cOFSO0K0BwfeXHaprHTZabFEToVjRjyD4bKQ2ILnDt/uhnZqV3q6Efs2poGUMvwWx06cwaCXB0/gFi9IwruVa5GzIAHbNlhx+Ovz+K761la5TMqXlRX8EgzxwbnGFc51YyjIYcjjy6+/79lpInDv77Cgs60F9Tf+QbgIIrES46EEeLk4ROkNoGamcbbuBmamp3HqRBUsphQcr76yraenv5CiKEQckIhf1dI1vD8o0grerrDgYctDnL3+Ao5JJWhOiMo3iqEUBJCVHoMt67LgcAzh+M9/4vOjt+Edp/D9sSoCG8S5utuVE36/JuKAI95ATvcAYyrMTYBeK8VLpw+GdAt0cfGwuyeQmJwIo55HjlEJiSiIu81dmEEUxiaBJ71uWDJSUFFegKZ7z1Ld7tFFEQe0Of0rKFqMvIUxs+tsqxFS0PB4J9BlnwDDBbF3WxHW5Bng8Yzj5r0eqLQJsJp1yLEmzn6zefMK0BSLR4/6CiMO6ByaMmvVCsRoJBiwObHQmoZoBQ+324Ne5xQGXAGYTAbExmrR9KALg6M8mXtyFC4xID1Vh74XNpgtBiQk6PC812GKOOCYj45Sy4XgOBpXrreDCYmxKCsBvqFheEamcO0vG+40d6PhRhsuXOuEXJOIGK0Eq4vM6Hk2gHPnGyGRymZ/wOMZ00YckAsGBSzHEn0JYRucQEf3MFYWZEEtmoLb7gIfDEGrUUMXrYNSqcMMHUR2ph4LLLG4dacDfXYfZAoFEGTBh0KR72KlDP7RsRlISRbkUinu3n8JhYroKyMa/mE3Soj28nKNKMrPwobVFrCBEawtzgTL0rh5uwtx8frZQT7q9SFWr52MOGBKvKLfYXdjxMeiYHEamluf4oUjgJLiRShZHo00g4rozA6Xa4RkNhtbStJQtDwVjXf+RtdTJ9avXQpbn43cSMPIyEodiDhgllnfxk6N4PL1bmwozYVGxuLM762kMdJw8K31iNGp8NPJy6i72Ink5Fh88kE5ggyFmtrbyHnNhLLSbJytbYBQBCxZam2NOGBcnLYrP0frqKm5SWZbEN8crkB7SyfJZD+iiO6cpLPbOlxoandjMkBDrdWiob4JDvsQjn17APa+AdT8+gdWrVk8aDQaHkccUK1WBbaWL6uV8WP48NBJMmaMOPLZZnhHPGAoBj/8+Bts7hl0dPTiVM0dhK+zqcA0qo9/jNRkFd6rOgK5Sor9VRWnNRp15DUYHhFmc2rLRwfXXXjxpAv79h5FNCnrlvJCSOVS4k4SUbZmIUoKU6GSiyGXy1FZVQG1Qojt5YfQ+9yOL79659LC7MwHUpks8nbL5XLOekGOY+X3Gjv2Hq++uJ1lhNixswSvbypCRmYKiFuZ3UNTNHp7+lF/pRFnT1+FgHimT7+ovLhhY3GtRPqf3UpOMkQeMLyXIY6aYWgp6diCq/Wte5qbnhpZjnS5IR56vYbMODJKyFX3yumGgNSnaFW2Y1PFyrosa3qrUq5i5ErFrHX73wDD2mJZBm7XMCia0VIzTG53d39+f5/L5PX6o8IzmIBOmC3JtkW5locSqfixSCTyG1KSoJApoFSr5gX4rwADABzahlfC844sAAAAAElFTkSuQmCC",
        "vw"        =>"https://upload.wikimedia.org/wikipedia/commons/thumb/6/6d/Volkswagen_logo_2019.svg/80px-Volkswagen_logo_2019.svg.png",
        "ford"      =>"data:image/png;base64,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",
        "hyundai"   =>"https://upload.wikimedia.org/wikipedia/commons/thumb/1/1b/Hyundai_Motor_Company_logo.svg/120px-Hyundai_Motor_Company_logo.svg.png",
        "skoda"     =>"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACgAAAAUCAYAAAD/Rn+7AAAAGXRFWHRTb2Z0d2FyZQBBZG9iZSBJbWFnZVJlYWR5ccllPAAAAyFpVFh0WE1MOmNvbS5hZG9iZS54bXAAAAAAADw/eHBhY2tldCBiZWdpbj0i77u/IiBpZD0iVzVNME1wQ2VoaUh6cmVTek5UY3prYzlkIj8+IDx4OnhtcG1ldGEgeG1sbnM6eD0iYWRvYmU6bnM6bWV0YS8iIHg6eG1wdGs9IkFkb2JlIFhNUCBDb3JlIDUuNS1jMDE0IDc5LjE1MTQ4MSwgMjAxMy8wMy8xMy0xMjowOToxNSAgICAgICAgIj4gPHJkZjpSREYgeG1sbnM6cmRmPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5LzAyLzIyLXJkZi1zeW50YXgtbnMjIj4gPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIgeG1sbnM6eG1wPSJodHRwOi8vbnMuYWRvYmUuY29tL3hhcC8xLjAvIiB4bWxuczp4bXBNTT0iaHR0cDovL25zLmFkb2JlLmNvbS94YXAvMS4wL21tLyIgeG1sbnM6c3RSZWY9Imh0dHA6Ly9ucy5hZG9iZS5jb20veGFwLzEuMC9zVHlwZS9SZXNvdXJjZVJlZiMiIHhtcDpDcmVhdG9yVG9vbD0iQWRvYmUgUGhvdG9zaG9wIENDIChXaW5kb3dzKSIgeG1wTU06SW5zdGFuY2VJRD0ieG1wLmlpZDozQ0ZDNzhFOTQxRjUxMUUzOTc1MzlENjYzQUZBQzQ3RSIgeG1wTU06RG9jdW1lbnRJRD0ieG1wLmRpZDozQ0ZDNzhFQTQxRjUxMUUzOTc1MzlENjYzQUZBQzQ3RSI+IDx4bXBNTTpEZXJpdmVkRnJvbSBzdFJlZjppbnN0YW5jZUlEPSJ4bXAuaWlkOjNDRkM3OEU3NDFGNTExRTM5NzUzOUQ2NjNBRkFDNDdFIiBzdFJlZjpkb2N1bWVudElEPSJ4bXAuZGlkOjNDRkM3OEU4NDFGNTExRTM5NzUzOUQ2NjNBRkFDNDdFIi8+IDwvcmRmOkRlc2NyaXB0aW9uPiA8L3JkZjpSREY+IDwveDp4bXBtZXRhPiA8P3hwYWNrZXQgZW5kPSJyIj8+x60g2wAABWRJREFUeNq0VmtMU2cYfk57Wg4tcOgFeoEKclNAKGOAY4kZQ90iGLO4oMxhXIwu27I/umRbsh+LcUv2az+2OTY1WWbihmBUcJmRKYgCAgUEgVjurFxKbbm0pffTdl+Jly3ZEljKd36cnOS87/t87/s9z/dQ0WAQa1mt7fchFAghEAhgtVlhmjfhhTwtMzE5lURyaO12e6plwaIym820cXbO5PP5/hRHiQcWLQvD8vj4lenpaeRptcjMzobX48Ghtw6uqS6N/7F8Pg5KpSLd7fYcpGl+UVeXjlo0L5LCHLiAFxazWWM0zhdwfu7NmJgYPSuRXKFpuoOEBtdba90AOY6DXC4rXbFZ37nZ+IdEwKdJZ3LBqkWIlvDgswihVCRjZs6AO83NaGj4bevdOy2fJGoSa/g0fYXH43n9fv/GAORIYpVSWTI1NfF+Q8N1puz1cmRuSUc0K8Ht/kv4bugn+BdEqEw+hv37DmB7USH27NmDU6dO89vb296empnJ35yyuUYqla4ZIW89AFk2OuXxvPF4/bUG5nBVFegsIz5r+gDnLn6DCFsCUgL5GBeP41f9D6ivv7oak5ubgx/PVmPHjh24Xt+wn5zdYplchrADdDocjFgkrrrb2h5TVlaG1NRUNDU2YdzXh9/pWuimG7HFXYR8bMN0/ASaRq/DOGdcjZXLZPjiy9PkLRc23bp9yO1ysxvQQSqJMLFASFictW0r2rvaUZxQgX3Co2CEAbSIGjFoa8U2bxFktBpzokEMDg88i85IT8fhI1WYmZnR6Lq7c8IOUCKRaIeGHlHabC30zlacG/wcjUN1iPLGY6e7EtIgiwF5ByIVBIxQhSWhGSPTQ/i7jJWUvgqRSITRkZEXww6Qz+dvtlltUGvk6JzowZjAgE7pTbTxLoOWcCgWv0xExIEbjhqYvKMI8iOw5HwMp9P1LEdqSgrUCQnweDxJYWcxRSHRx3kRI5Gi1FGOeK8UnYttGA4MYdn3M1QCJRiKB4ffATv5z0NFQhDJQzDwvINMRATi4uSIYBh2I2SGH9KvKHEUivNLUJxTgt1zI7jYUY1mWwMMASNYAYskkwYJUg16+TpoNGoy0sh/JAndROoEdfhZTMYyS/F4WFpaelIJSE7KwLFXPkZ+dCEc4MDY5ajKO4mT+77CG8nl0CgSweM/L7HicMIfCBAtVdnCDtBuXzGERjQ2Nr76HSCFXC43FAoVKgqOQ0hSrfhcmDCMweFxQkhTSIhNg81qf0aUsfExMAwDmUxmCPuIbTZbfyzLHhh+NIq0HAVu6eswZ1rCFkku4hSxEPlpLIpMuOk6i3s3LsAXsQKFOAO/9J6HPJCOd4+8h57uHmRkZEAoFHaHHSATyYyT3T/q73uY+diQDRNlR425Ca9xM0h2J2GnqhwUefwUh0AwAH6QRsfUbegcD7E7Ng4tLW2YN5qwc1fpLLmPB8IOkIzUQdh3yeVxfXrxwlXmwxNHUbGpEvEsuYujo/81xrXiwci4npgLBc58fwbZWVlcbCxbY1lYXA77GXS73URqqAeaxMS6vv5efPv1eTBQ/ye40IqMioBMKkd1dTXUajVS0lKvTE0Z7i0/JVo4O0i8X0i/AsTRXIuOiaF7H/RUnvzoBLV3715sf2k7NmkSVwmwynivFyGD2nG/E106HZRqJTl3gsudHZ21ISezVpO8TqGmno7ay6OoGm1e3uywXl9BupNUe6kWCqUixE5QPArWJSvMFvMqe4nFMqalptUNDgw2hxxbqJNesoENM6xPQAaIQ24pKCzsI5e/1rq8nE86tmlycpIlQkyRTtojRaIZlUrVSxx1v9PptJD/VwGvp3uh9ZcAAwDSSz4+420ZoAAAAABJRU5ErkJggg==",
        "peugeot"   =>"https://upload.wikimedia.org/wikipedia/commons/thumb/5/5e/Peugeot_2021_logo.svg/80px-Peugeot_2021_logo.svg.png",
        "suzuki"    =>"https://upload.wikimedia.org/wikipedia/commons/thumb/1/12/Suzuki_logo_2.svg/120px-Suzuki_logo_2.svg.png",
        "honda"     =>"https://upload.wikimedia.org/wikipedia/commons/thumb/7/76/Honda_logo.svg/120px-Honda_logo.svg.png",
        "nissan"    =>"https://upload.wikimedia.org/wikipedia/commons/thumb/9/95/Nissan_Motor_logo.svg/120px-Nissan_Motor_logo.svg.png",
        "mazda"     =>"https://upload.wikimedia.org/wikipedia/commons/thumb/5/5b/Mazda_logo.svg/120px-Mazda_logo.svg.png",
        "renault"   =>"https://upload.wikimedia.org/wikipedia/commons/thumb/9/90/Renault_2021_Text.svg/120px-Renault_2021_Text.svg.png",
        "citroen"   =>"https://upload.wikimedia.org/wikipedia/commons/thumb/5/5d/Citro%C3%ABn_logo.svg/120px-Citroen_logo.svg.png",
    ];
    foreach($wikiLogos as $b=>$url){
        if(strpos($m,$b)!==false)
            return "<img src=\"".htmlspecialchars($url)."\" width=\"52\" height=\"22\" style=\"height:22px;width:52px;vertical-align:middle;margin-right:4px;object-fit:contain\" alt=\"".htmlspecialchars($b)."\" onerror=\"this.style.display='none';this.nextSibling&&(this.nextSibling.style.display='inline')\">"
                  ."<span class=\"make-badge make-{$b}\" style=\"display:none\">".strtoupper(substr($b,0,3))."</span>";
    }
    // 3. Fallback text badge
    $brands=["subaru"=>"SUB","toyota"=>"TOY","mitsubishi"=>"MIT","volkswagen"=>"VW","vw"=>"VW","ford"=>"FOR","hyundai"=>"HYU","skoda"=>"SKO","peugeot"=>"PEU","suzuki"=>"SUZ","honda"=>"HON","nissan"=>"NIS"];
    foreach($brands as $b=>$label){if(strpos($m,$b)!==false)return "<span class=\"make-badge make-{$b}\">{$label}</span>";}
    return "";
}
function flagE($code){
    // 3-letter codes people type (KEN, GBR…) -> 2-letter; UK -> GB
    static $three=["UGA"=>"UG","KEN"=>"KE","TZA"=>"TZ","TAN"=>"TZ","RWA"=>"RW","BDI"=>"BI","SSD"=>"SS","COD"=>"CD","ETH"=>"ET","ZAF"=>"ZA","RSA"=>"ZA","NGA"=>"NG","GHA"=>"GH","GBR"=>"GB","USA"=>"US","FRA"=>"FR","DEU"=>"DE","GER"=>"DE","NLD"=>"NL","NED"=>"NL","BEL"=>"BE","ITA"=>"IT","IND"=>"IN","ZWE"=>"ZW","ZMB"=>"ZM","MWI"=>"MW","SWE"=>"SE","FIN"=>"FI","NOR"=>"NO","IRL"=>"IE","AUS"=>"AU","NZL"=>"NZ"];
    $c=strtoupper(trim($code??""));
    if(isset($three[$c]))$c=$three[$c];
    if($c==="UK")$c="GB";
    if($c==="UG") return '<img src="data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEAYABgAAD/4QAiRXhpZgAATU0AKgAAAAgAAQESAAMAAAABAAEAAAAAAAD/2wBDAAIBAQIBAQICAgICAgICAwUDAwMDAwYEBAMFBwYHBwcGBwcICQsJCAgKCAcHCg0KCgsMDAwMBwkODw0MDgsMDAz/2wBDAQICAgMDAwYDAwYMCAcIDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAz/wAARCAARABoDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD5x/4dzf8ABPP/AKKF+0B/31b/APyur074Y/8ABBr9kP4zeA7rxN4X1H9pLWNFtbW+vjNFLZK88Fl5H2uSKNrEPKIvtMAbYpyZAq7mDAea/wDDr39i/wD6Oq+KH/gsuP8A5Cr6g/Z98Vfs9fs4fs7WHw50f9pHUtQh8OXF/c+F/EGo+GL5tc8JtfBPtS2k8UMaNG7IknlTxyxmRQWVwFUfxzh8+wqk/bZtmrVulCqtf/BD0+R/TGacBqVOKy7hzExlzK7m5TXL9pJRpQfM+jcrLqmfLf8Aw7m/4J5/9FC/aA/76t//AJXUf8O5v+Cef/RQv2gP++rf/wCV1SD/AIJe/sXgf8nVfFD/AMFdx/8AIVH/AA69/Yv/AOjqvih/4LLj/wCQq5/7ep/9DfNP/Cer/wDKT0v9R8u/6JnGf+DP/vc8Nooor7o/0GCiiigD/9k=" style="height:16px;width:auto;vertical-align:middle;margin-right:4px;border-radius:1px;" alt="????">';
    if(!preg_match('/^[A-Z]{2}$/',$c)) return "";
    // flag emoji from the two letters (regional indicator symbols)
    $f=mb_chr(0x1F1E6+ord($c[0])-65,'UTF-8').mb_chr(0x1F1E6+ord($c[1])-65,'UTF-8');
    return '<span class="flg" style="font-size:1.2em;line-height:1;margin-right:4px;vertical-align:middle">'.$f.'</span>';
}
function fmtPen($s){$s=(float)$s;if($s<=0)return "";$s=round($s);if($s<60)return "+".$s."s";$m=floor($s/60);$r=$s%60;return "+".$m.":".str_pad((string)$r,2,"0",STR_PAD_LEFT);}
function penTitle($items){$o=[];foreach($items??[] as $i)$o[]=($i['section_code']??'').' '.$i['label'].($i['seconds']>0?' +'.ltrim(fmtPen($i['seconds']),'+'):'').($i['art']?' ('.$i['art'].')':'');return htmlspecialchars(implode("\n",$o));}
// Entry List tab: the entry list (crews, class, car with its logo), in start order
function entryListHtml(){global $pdo,$selCat;$e=array_values(array_filter(rh_entry_list($pdo),fn($r)=>$GLOBALS['selCat']==='All'||rh_in_category($r,$GLOBALS['selCat'])));if(!$e)return '<div class="nr">No crews in this category</div>';
usort($e,fn($a,$b)=>[($a['seeding']?:9999),(int)$a['car_number']]<=>[($b['seeding']?:9999),(int)$b['car_number']]);
$h='<div class="tw"><table class="rt elist"><thead><tr><th scope="col">No</th><th scope="col">Drivers</th><th scope="col">Class</th><th scope="col">Car&nbsp;/&nbsp;Team</th></tr></thead><tbody>';
foreach($e as $r){$h.='<tr><td><span class="cn2">'.htmlspecialchars($r['car_number']).'</span></td><td><div class="dn">'.flagForDriver($r).htmlspecialchars($r['driver_name']).'</div>'.coLine($r).($r['team_name']!==''?'<div class="tsm">'.htmlspecialchars($r['team_name']).'</div>':'').'<div class="em">'.clsBadge($r).'<span class="emc">'.carLogoHtml($r['car_model']).htmlspecialchars($r['car_model']).'</span></div></td><td>'.clsBadge($r).'</td><td style="font-size:12px;font-weight:600">'.carLogoHtml($r['car_model']).htmlspecialchars($r['car_model']).'</td></tr>';}
$h.='</tbody></table></div>';
// Phones: two lines per crew — No | Drivers | Class | Car/Team
$c='<div class="ct ce"><table><colgroup><col class="e1"><col class="e2"><col class="e3"><col class="e4"></colgroup><thead><tr><th>No</th><th>Drivers</th><th>Class</th><th>Car/Team</th></tr></thead>';$i=0;
foreach($e as $r){$i++;$cls=trim((string)$r['class']);$div=trim((string)$r['division']);$crc=stripos($cls,'CRC')===0||rh_is_xcar($cls);
  $c1=rh_is_xcar($cls)?'X Cars':($div!==''&&$div!=='—'?$div:($crc?'CRC':'NRC'));$c2=$crc?'':trim(preg_replace('/^NRC\s*/i','',$cls));
  $c.='<tbody'.($i%2?'':' class="z"').'><tr><td class="r">'.htmlspecialchars($r['car_number']).'</td><td class="nm">'.flagForDriver($r).htmlspecialchars($r['driver_name']).'</td><td>'.htmlspecialchars($c1).'</td><td class="car">'.carLogoHtml($r['car_model']).htmlspecialchars(strtoupper($r['car_model'])).'</td></tr>'
    .'<tr><td></td><td class="nm">'.($r['co_driver']!==''?flagForDriver(['nationality'=>($r['co_nationality']??'')?:$r['nationality'],'driver_name'=>$r['co_driver']]).htmlspecialchars($r['co_driver']):'').'</td><td>'.htmlspecialchars($c2).'</td><td>'.htmlspecialchars(strtoupper($r['team_name'])).'</td></tr></tbody>';}
return $h.$c.'</table></div>';}
// Results status shown on every results title bar (provisional until the Clerk of the Course publishes them)
function provTag(){static $t=null;if($t===null){$d=new DateTime('now',new DateTimeZone('Africa/Kampala'));$t='<span class="prov">Provisional &middot; '.$d->format('H:i').'</span>';}return $t;}
// Co-driver on its own line under the driver, with their own flag (co-driver nationality, else the driver's)
function coLine($r){$co=trim((string)($r['co_driver']??''));if($co==='')return '';return '<div class="co2">'.flagForDriver(['nationality'=>($r['co_nationality']??'')?:($r['nationality']??''),'driver_name'=>$co]).htmlspecialchars($co).'</div>';}
// Phones: two lines per crew — Pos/N | Drivers | Class | Car/Team | Time/Speed | Diff/Diff
function ctT($s){if($s===null||$s<=0)return "";$t=round($s,1);$h=intdiv((int)$t,3600);$m=intdiv((int)$t%3600,60);$sec=fmod($t,60);$ss=str_pad(number_format($sec,1,'.',''),4,"0",STR_PAD_LEFT);return ($h?$h.":".str_pad($m,2,"0",STR_PAD_LEFT):str_pad($m,2,"0",STR_PAD_LEFT)).":".$ss;}
function ctTable($rows,$timeHead="Time/Speed"){
  if(!$rows)return "";
  $h='<div class="ct"><table><colgroup><col class="c1"><col class="c2"><col class="c3"><col class="c4"><col class="c5"><col class="c6"></colgroup><thead><tr><th>Pos/N</th><th>Drivers</th><th>Class</th><th>Car/Team</th><th class="r">'.$timeHead.'</th><th class="r">Diff/Diff</th></tr></thead>';
  $prev=null;$lead=null;$i=0;
  foreach($rows as $x){$i++;$r=$x['r'];
    $t=$x['time'];$ok=$t!==null&&empty($x['missing']);
    if($ok&&$lead===null)$lead=$t;
    $d1=($ok&&$lead!==null&&$t>$lead)?ctT($t-$lead):"";$d2=($ok&&$prev!==null&&$t>$prev)?ctT($t-$prev):"";
    $cls=trim((string)($r['class']??''));$div=trim((string)($r['division']??''));
    $c1=rh_is_xcar($cls)?'X Cars':($div!==''&&$div!=='—'?$div:(stripos($cls,'CRC')===0?'CRC':'NRC'));$c2=(stripos($cls,'CRC')===0||rh_is_xcar($cls))?'':trim(preg_replace('/^NRC\s*/i','',$cls));
    $m=$r['car_model']??$r['vehicle_name']??'';
    $sub=[];if(!empty($x['speed']))$sub[]=htmlspecialchars($x['speed']).'km/h';if(!empty($x['pen'])&&empty($x['speed']))$sub[]='<span class="cp">'.fmtPen($x['pen']).'</span>';if(!empty($x['missing']))$sub[]='<span class="cp">No time '.htmlspecialchars(implode(',',$x['missing'])).'</span>';if(!empty($x['note']))$sub[]=$x['note'];
    $z=$i%2?'':' class="z"';
    $h.='<tbody'.$z.'><tr><td>'.htmlspecialchars((string)$x['pos']).chgHtml($x['chg']??null).'</td><td class="nm">'.flagForDriver($r).htmlspecialchars($r['driver_name']??'').'</td><td>'.htmlspecialchars($c1).'</td><td class="car">'.carLogoHtml($m).htmlspecialchars(strtoupper($m)).'</td><td class="r t'.($x['pos']===1?' w':'').'">'.($t!==null?ctT($t):'').'</td><td class="r">'.$d1.'</td></tr>'
      .'<tr><td class="r">'.htmlspecialchars($r['car_number']).'</td><td class="nm">'.(($r['co_driver']??'')!==''?flagForDriver(['nationality'=>($r['co_nationality']??'')?:($r['nationality']??''),'driver_name'=>$r['co_driver']]).htmlspecialchars($r['co_driver']):'').'</td><td>'.htmlspecialchars($c2).'</td><td>'.htmlspecialchars(strtoupper($r['team_name']??'')).'</td><td class="r">'.implode(' ',$sub).'</td><td class="r">'.$d2.'</td></tr></tbody>';
    if($ok)$prev=$t;}
  return $h.'</table></div>';}
// Phones: same two-line style for cars on stage / not finished and for retirements (last column given per row)
function ctList($rows,$lastHead,callable $last){
  if(!$rows)return '';$h='<div class="ct cl"><table><colgroup><col class="l1"><col class="l2"><col class="l3"><col class="l4"><col class="l5"></colgroup><thead><tr><th>N</th><th>Drivers</th><th>Class</th><th>Car/Team</th><th class="r">'.$lastHead.'</th></tr></thead>';$i=0;
  foreach($rows as $r){$i++;[$a,$b]=$last($r);$cls=trim((string)($r['class']??''));$div=trim((string)($r['division']??''));$crc=stripos($cls,'CRC')===0||rh_is_xcar($cls);
    $c1=rh_is_xcar($cls)?'X Cars':($div!==''&&$div!=='—'?$div:($crc?'CRC':'NRC'));$c2=$crc?'':trim(preg_replace('/^NRC\s*/i','',$cls));$m=$r['car_model']??$r['vehicle_name']??'';
    $h.='<tbody'.($i%2?'':' class="z"').'><tr><td class="r">'.htmlspecialchars((string)$r['car_number']).'</td><td class="nm">'.flagForDriver($r).htmlspecialchars($r['driver_name']??'').'</td><td>'.htmlspecialchars($c1).'</td><td class="car">'.carLogoHtml($m).htmlspecialchars(strtoupper($m)).'</td><td class="r t">'.$a.'</td></tr>'
      .'<tr><td></td><td class="nm">'.(($r['co_driver']??'')!==''?flagForDriver(['nationality'=>($r['co_nationality']??'')?:($r['nationality']??''),'driver_name'=>$r['co_driver']]).htmlspecialchars($r['co_driver']):'').'</td><td>'.htmlspecialchars($c2).'</td><td>'.htmlspecialchars(strtoupper($r['team_name']??'')).'</td><td class="r">'.$b.'</td></tr></tbody>';}
  return $h.'</table></div>';}
// Phones: class and car shown under the crew name (their own columns are hidden there)
function mobInfo($r){$m=$r["car_model"]??$r["vehicle_name"]??"";return '<div class="em">'.clsBadge($r).'<span class="emc">'.carLogoHtml($m).htmlspecialchars($m).'</span></div>';}
function penShort($items){$o=[];foreach($items??[] as $i)$o[]=!empty($i['tc'])?'TC '.$i['tc'].' '.($i['rule']==='tc_late'?'late':'early'):trim(($i['section_code']??'').' '.$i['label']);return $o?'<div class="spd">'.htmlspecialchars(implode(', ',$o)).'</div>':'';}
function clsBadge($r){$c=$r["class"]??"";$d=trim((string)($r["division"]??""));return '<span class="cls cls-'.htmlspecialchars($c?:"NRC").'">'.htmlspecialchars(classLabel($c)).'</span>'.($d!==''&&$d!=='—'?'<span class="divb">'.htmlspecialchars($d).'</span>':'');}
function classLabel($c){if(rh_is_xcar($c))return 'FIA X Cars';$map=["NRC"=>"NRC","NRC S Div2"=>"Div.2","NRC N Div2"=>"Div.2","NRC N Div1"=>"Div.1","NRC SPV Div2"=>"Div.2","NRC SPV Div1"=>"Div.1","NRC 2WD"=>"2WD","NRC 2WD Premium"=>"Prem","NRC RC2 Premium"=>"Prem","NRC N Premium"=>"Prem","NRC SPV Premium"=>"Prem","CRC 2WD"=>"CRC","CRC S"=>"CRC"];return $map[trim($c??"")] ?? ($c??"");}
function driverCountry($name){$map=["walter kibande"=>"UG","kibande"=>"UG","walter"=>"UG","mubiru"=>"UG","alwi"=>"UG","kansiime"=>"UG","mutebi"=>"UG","ruparelia"=>"UG","mugisha"=>"UG","ssemanda"=>"UG","tumwine"=>"UG","kato"=>"UG","okello"=>"UG","opolot"=>"UG"];$k=strtolower(trim($name??""));foreach($map as $n=>$c){if(strpos($k,$n)!==false)return $c;}return "UG";}
function flagForDriver($r){return flagE($r["nationality"]?:driverCountry($r["driver_name"]??''));}
function stageRows($results,$sid,$cls){
    $rows=$results[$sid]??[];
    if($cls&&$cls!=="All"&&$cls!=="*")$rows=array_filter($rows,fn($r)=>$r["class"]===$cls);
    usort($rows,function($a,$b){if($a["status"]!=="classified")return 1;if($b["status"]!=="classified")return -1;return($a["time_seconds"]+$a["penalty_seconds"])<=>($b["time_seconds"]+$b["penalty_seconds"]);});
    return array_values($rows);
}
$sRows=stageRows($results,$selSection,$selClass);
$oRows=overallRows($results,$sections,$devices,$selClass,$selSection);
// "Result All SS": every stage run so far (up to the last stage with a classified time)
$lastRunSid=0;foreach($sections as $_s){foreach($results[$_s["id"]]??[] as $_r){if(($_r["status"]??"")==="classified"){$lastRunSid=$_s["id"];break;}}}
$oRowsAll=$lastRunSid?overallRows($results,$sections,$devices,$selClass,$lastRunSid,false):[];
$lastRunSec=null;foreach($sections as $_s)if($_s["id"]==$lastRunSid)$lastRunSec=$_s;
$_drv=[];foreach($devices as $_d)$_drv[(string)$_d['car_number']]??=$_d;
// Leg classification: that leg's stages run so far
$legRows=[];$legLastSec=null;
if($view==='leg'&&!empty($days[$selLeg])){
    $_ls=$days[$selLeg];$_last=0;foreach($_ls as $_s)foreach($results[$_s["id"]]??[] as $_r)if(($_r["status"]??"")==="classified"){$_last=$_s["id"];$legLastSec=$_s;break;}
    if($_last)$legRows=overallRows($results,$_ls,$devices,$selClass,$_last,false);
}
// Position changes (▲▼): standings now vs after the previous stage
function posMap($rows){$m=[];$p=0;foreach($rows as $r){if(!empty($r['out'])||!empty($r['missing']))continue;$p++;$m[(string)$r['car_number']]=$p;}return $m;}
function prevSid($list,$sid){$prev=0;foreach($list as $s){if($s['id']==$sid)return $prev;$prev=$s['id'];}return 0;}
function chgHtml($c){if($c===null||$c===0)return '';return $c>0?'<span class="chg chg-up" title="Gained '.$c.'">&#9650;'.$c.'</span>':'<span class="chg chg-dn" title="Lost '.(-$c).'">&#9660;'.(-$c).'</span>';}
$_prevPos=[];
if($view==='stage'&&$selSection&&($_ps=prevSid($sections,$selSection)))$_prevPos=posMap(overallRows($results,$sections,$devices,$selClass,$_ps,false));
elseif($view==='overall'&&$lastRunSid&&($_ps=prevSid($sections,$lastRunSid)))$_prevPos=posMap(overallRows($results,$sections,$devices,$selClass,$_ps,false));
elseif($view==='leg'&&$legLastSec&&($_ps=prevSid($days[$selLeg],$legLastSec['id'])))$_prevPos=posMap(overallRows($results,$days[$selLeg],$devices,$selClass,$_ps,false));
// Penalties list: decisions entered in Results admin + time-control penalties
$penPub=[];
if($view==='penalties'){
    $_rules=rh_penalty_rules();$_codes=[];foreach($sections as $_s)$_codes[$_s['id']]=$_s['section_code'];
    try{$q=$pdo->prepare("SELECT * FROM rally_penalties WHERE event_id=? AND voided_at IS NULL ORDER BY id");$q->execute([$eventId]);
        foreach($q->fetchAll() as $_p)$penPub[]=['where'=>$_codes[$_p['section_id']]??'','car'=>$_p['car_number'],'rule'=>$_p['rule'],'qty'=>$_p['quantity'],'sec'=>(float)$_p['seconds'],'note'=>trim($_p['reason'].($_p['decision_ref']?' — Decision '.$_p['decision_ref']:''))];
    }catch(Throwable $e){}
    try{require_once __DIR__.'/tc_lib.php';foreach(rh_tc_compute($pdo,$eventId)['penalties'] as $_t)$penPub[]=['where'=>'TC '.$_t['code'],'car'=>$_t['car_number'],'rule'=>$_t['rule'],'qty'=>$_t['minutes'],'sec'=>(float)$_t['seconds'],'note'=>$_t['flag']?'Maximum lateness (Art. 45.1)':''];}catch(Throwable $e){}
    // automatic restarts after retirement (Art. 54.2), worked out in results_lib.php
    foreach($results as $_sid=>$_rows)foreach($_rows as $_r)foreach($_r['penalty_items']??[] as $_i)if(!empty($_i['auto'])&&($_i['rule']!=='retired'||($_r['status']??'')==='dnf'))$penPub[]=['where'=>$_codes[$_sid]??'','car'=>$_r['car_number'],'rule'=>$_i['rule'],'qty'=>null,'sec'=>(float)$_i['seconds'],'note'=>$_i['reason'].' — Decision AUTO'];
    $_inDiv=array_flip(array_map(fn($d)=>(string)$d['car_number'],$devices));
    if($selCat!=='All')$penPub=array_values(array_filter($penPub,fn($x)=>isset($_inDiv[(string)$x['car']])));
    foreach($penPub as &$_x){$_x['rl']=$_rules[$_x['rule']]??['label'=>$_x['rule'],'art'=>''];}unset($_x);
}
// Stage winners and leaders: for each stage run so far, who was fastest on it and who led the rally after it
$winRows=[];$winTally=[];
if($view==='winners'){
    $_prevLeader=null;
    foreach($sections as $_s){
        $_sid=$_s['id'];
        $_cl=array_values(array_filter(stageRows($results,$_sid,$selClass),fn($r)=>$r['status']==='classified'&&$r['time_seconds']!==null));
        if(!$_cl)continue;
        // fastest time (stage time + stage penalties); equal times = joint winners
        $_best=(float)$_cl[0]['time_seconds']+(float)$_cl[0]['penalty_seconds'];
        $_w=[];$_seen=[];foreach($_cl as $r){if(abs((float)$r['time_seconds']+(float)$r['penalty_seconds']-$_best)>0.0001)break;if(isset($_seen[(string)$r['car_number']]))continue;$_seen[(string)$r['car_number']]=1;$_w[]=$r;}
        // leader after this stage: first car with every stage so far classified
        $_ov=array_values(array_filter(overallRows($results,$sections,$devices,$selClass,$_sid,false),fn($r)=>empty($r['out'])&&empty($r['missing'])));
        $_ld=$_ov[0]??null;$_gap=($_ld&&isset($_ov[1]))?$_ov[1]['grand_total']-$_ld['grand_total']:null;
        $_spd=($_s['distance_km']&&$_w[0]['time_seconds'])?round($_s['distance_km']/($_w[0]['time_seconds']/3600),1):null;
        $_new=$_ld&&$_prevLeader!==null&&$_prevLeader!==(string)$_ld['car_number'];
        $winRows[]=['sec'=>$_s,'win'=>$_w,'time'=>$_best,'speed'=>$_spd,'leader'=>$_ld,'gap'=>$_gap,'newLeader'=>$_new];
        foreach($_w as $r){$k=(string)$r['car_number'];$winTally[$k]??=['r'=>$_drv[$k]??$r,'wins'=>0,'led'=>0,'ws'=>[]];$winTally[$k]['wins']++;$winTally[$k]['ws'][]=$_s['section_code'];}
        if($_ld){$k=(string)$_ld['car_number'];$winTally[$k]??=['r'=>$_drv[$k]??$_ld,'wins'=>0,'led'=>0,'ws'=>[]];$winTally[$k]['led']++;$_prevLeader=$k;}
    }
    uasort($winTally,fn($a,$b)=>[$b['wins'],$b['led']]<=>[$a['wins'],$a['led']]);
}
// one crew in a cell: number, driver (flag), co-driver, class
function crewCell($r,$num=true){return '<div class="dn">'.($num?'<span class="cn2">'.htmlspecialchars($r['car_number']).'</span> ':'').flagForDriver($r).htmlspecialchars($r['driver_name']??'').'</div>'.coLine($r).'<div class="em">'.clsBadge($r).'<span class="emc">'.carLogoHtml($r['car_model']??$r['vehicle_name']??'').htmlspecialchars($r['car_model']??$r['vehicle_name']??'').'</span></div>';}
// Cars that started the current stage but have no finish time yet (live on stage).
// Marshal-app stages are matched by their link to this event's stage; an unlinked
// marshal stage with the same code counts only for starts on the event's dates.
$startedNotFinished=[];$_stLookup=[];
if($selSection && $selSec){
    $snfCode=$selSec['section_code'];
    $snfWhere="(rhs.rally_section_id = ? OR (rhs.rally_section_id IS NULL AND rhs.section_code = ?
                 AND DATE(st.start_time) BETWEEN DATE(?) - INTERVAL 1 DAY AND DATE(?) + INTERVAL 3 DAY))";
    $snfArgs=[$selSection,$snfCode,$event['event_date'],$event['event_date']];
    try{
        $q=$pdo->prepare("SELECT st.car_number, MAX(st.start_time) AS start_time FROM rhl_start_times st
                          JOIN rhl_sections rhs ON rhs.id = st.section_id WHERE $snfWhere GROUP BY st.car_number");
        $q->execute($snfArgs);
        foreach($q->fetchAll() as $r) $_stLookup[$r['car_number']]=$r['start_time'];
        $snfQ=$pdo->prepare("
            SELECT st.car_number, MAX(st.start_time) AS start_time,
                   COALESCE(MAX(d.driver_name), CONCAT('Car ',st.car_number)) AS driver_name,
                   MAX(d.co_driver) AS co_driver, MAX(d.class) AS class, MAX(d.car_model) AS car_model,
                   MAX(d.vehicle_name) AS vehicle_name, MAX(d.nationality) AS nationality,
                   MAX(d.team_name) AS team_name, MAX(d.id) AS device_id
            FROM rhl_start_times st
            JOIN rhl_sections rhs ON rhs.id = st.section_id
            LEFT JOIN devices d ON d.car_number = st.car_number AND d.status = 'active'
            WHERE $snfWhere
              AND NOT EXISTS (
                  SELECT 1 FROM rhl_ff_times f JOIN rhl_sections rhs2 ON rhs2.id = f.section_id
                  WHERE f.car_number = st.car_number AND f.status != 'cancelled'
                    AND (rhs2.rally_section_id = ? OR rhs2.id = st.section_id))
              AND (d.id IS NULL OR NOT EXISTS (
                  SELECT 1 FROM section_times sc
                  WHERE sc.event_id = ? AND sc.section_id = ? AND sc.device_id = d.id
                    AND sc.status IN ('completed','notional')))
            GROUP BY st.car_number
            ORDER BY start_time ASC
        ");
        $snfQ->execute(array_merge($snfArgs,[$selSection,$eventId,$selSection]));
        $startedNotFinished=$snfQ->fetchAll();
    }catch(Throwable $e){error_log('[results_public] started list: '.$e->getMessage());}
    foreach($startedNotFinished as &$_r)$_r['snf_state']='on_stage';unset($_r);
    // Crew from the entry list for cars without a tracker
    $_ent=rh_entry_list($pdo);
    foreach($startedNotFinished as &$_r){$_e=$_ent[(string)$_r['car_number']]??null;if($_e)foreach($_e as $_k=>$_v)if($_v!==''&&$_v!==null)$_r[$_k]=$_v;}unset($_r);
    if($selCat!=='All')$startedNotFinished=array_values(array_filter($startedNotFinished,fn($r)=>rh_in_category($r,$selCat)));
}
// Header logos: the uploaded branding file, else the event's file in uploads/, else the built-in logo
function rh_pub_logo(array $names){foreach($names as $f){if(!$f||!preg_match('/^[A-Za-z0-9._-]+$/',$f))continue;if(is_file(__DIR__.'/uploads/'.$f))return 'uploads/'.rawurlencode($f).'?v='.filemtime(__DIR__.'/uploads/'.$f);}return null;}   // ?v= shows a new upload at once
$_ext=['png','jpg','jpeg','webp'];
$_logoL=rh_pub_logo(array_merge([$branding['logo_path']??''],array_map(fn($e)=>"rally_logo_{$eventId}.$e",$_ext)));
$_logoR=rh_pub_logo(array_merge([$branding['championship_logo_path']??''],array_map(fn($e)=>"champ_logo_{$eventId}.$e",$_ext)));
// Organising club logo: club_logo_<event id>.png in uploads/, else the MOSAC logo for MOSAC events
$_logoClub=rh_pub_logo(array_merge([$branding['club_logo_path']??''],array_map(fn($e)=>"club_logo_{$eventId}.$e",$_ext),stripos((string)$event['event_name'],'MOSAC')!==false?['club_logo_mosac.png']:[]));
if(!$_logoL||!$_logoR){require_once __DIR__.'/rh_logos.php';$_logoL=$_logoL?:LOGO_NRC;$_logoR=$_logoR?:LOGO_FMU;}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<?php $_evName=ucwords(strtolower(trim((string)$event["event_name"]))); ?>
<title><?=htmlspecialchars($_evName)?> Results – Live Stage Times &amp; Standings | Rally Hub</title>
<?php // Link preview (WhatsApp, Facebook, X): rally name, "live results" and the rally badge
$_host=preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/',$_SERVER['HTTP_HOST']??'')?$_SERVER['HTTP_HOST']:'tracking.rally-hub.app';
$_base=((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'||preg_match('/(^|\.)rally-hub\.app$/',$_host)?'https':'http').'://'.$_host.rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/')),'/').'/';
// Public address for search engines and shared links: results.rally-hub.app
$_pub='https://results.rally-hub.app/';
$_cq=['event_id'=>(int)$eventId];if($view!=='stage')$_cq['view']=$view;if($view==='leg')$_cq['leg']=$selLeg;
$_canon=$_pub.'?'.http_build_query($_cq);
// Share image (1200x630): assets/share/event_<id>.jpg, else uploads/share_<id>.*, else the Rally Hub results card
$_ogImg=$_pub.'assets/share/results-default.jpg';$_ogBig=true;
foreach(array_merge(['assets/share/event_'.(int)$eventId.'.jpg'],array_map(fn($e)=>'uploads/share_'.(int)$eventId.'.'.$e,['jpg','png','webp'])) as $_si)
  if(is_file(__DIR__.'/'.$_si)){$_ogImg=$_pub.$_si.'?v='.filemtime(__DIR__.'/'.$_si);break;}
$_ogDesc=$_evName.' live results'.($venue?' at '.$venue:'').($dateRange?', '.$dateRange:'').': stage times, overall standings, class results, penalties and entry list. Updated live.';
$_ld=['@context'=>'https://schema.org','@type'=>'SportsEvent','name'=>$_evName,'sport'=>'Rally','url'=>$_canon,'image'=>[$_ogImg],
  'description'=>$_ogDesc,'eventAttendanceMode'=>'https://schema.org/OfflineEventAttendanceMode','eventStatus'=>'https://schema.org/EventScheduled'];
if(!empty($event['event_date']))$_ld['startDate']=date('Y-m-d',strtotime($event['event_date']));
if($venue)$_ld['location']=['@type'=>'Place','name'=>$venue,'address'=>['@type'=>'PostalAddress','addressLocality'=>$venue,'addressCountry'=>'UG']];
$_ld['organizer']=['@type'=>'Organization','name'=>'Rally Hub','url'=>'https://rally-hub.app/'];
?>
<link rel="canonical" href="<?=htmlspecialchars($_canon)?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="description" content="<?=htmlspecialchars($_ogDesc)?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Rally Hub">
<meta property="og:title" content="<?=htmlspecialchars($_evName)?> – Live Results">
<meta property="og:description" content="<?=htmlspecialchars($_ogDesc)?>">
<meta property="og:url" content="<?=htmlspecialchars($_canon)?>">
<meta property="og:image" content="<?=htmlspecialchars($_ogImg)?>">
<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">
<meta property="og:image:alt" content="<?=htmlspecialchars($_evName)?> – live results">
<meta property="og:locale" content="en_UG">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?=htmlspecialchars($_evName)?> – Live Results">
<meta name="twitter:description" content="<?=htmlspecialchars($_ogDesc)?>">
<meta name="twitter:image" content="<?=htmlspecialchars($_ogImg)?>">
<script type="application/ld+json"><?=json_encode($_ld,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG)?></script>
<link rel="manifest" href="results_manifest.php?event_id=<?=(int)$eventId?>"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="theme-color" content="#1f2329"><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;500;600;700;800&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap">
<style>
.rp-bell{display:inline-flex;align-items:center;gap:5px;cursor:pointer;border:0;font:inherit;background:transparent;color:inherit}
.rp-bell.on{color:#ffd54a}
.rp-modal{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:9999;padding:16px}
.rp-modal.show{display:flex}
.rp-box{background:#fff;color:#1f2329;border-radius:12px;padding:18px;width:min(460px,100%);max-height:90vh;overflow:auto;font-family:Barlow,Arial,sans-serif}
.rp-box h3{margin:0 0 4px;font-family:'Barlow Condensed',sans-serif;font-size:1.35rem;text-transform:uppercase}
.rp-sub{margin:0 0 12px;font-size:.9rem;color:#555}
.rp-ios{display:none;background:#fff6dc;border:1px solid #f0d88a;border-radius:8px;padding:8px 10px;font-size:.85rem;margin-bottom:10px}
.rp-opt{display:flex;gap:8px;align-items:center;padding:6px 0;font-weight:600;cursor:pointer}
.rp-cars{display:none;grid-template-columns:1fr 1fr;gap:4px 10px;max-height:220px;overflow:auto;border:1px solid #ddd;border-radius:8px;padding:8px;margin:4px 0 8px}
.rp-cars.show{display:grid}
.rp-cars label{display:flex;gap:6px;align-items:center;font-size:.85rem;cursor:pointer;min-width:0}
.rp-cars span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#555}
.rp-sec{margin:12px 0 4px;font:800 .72rem Barlow,Arial,sans-serif;letter-spacing:1.5px;text-transform:uppercase;color:#777}
.rp-chk{display:flex;gap:10px;align-items:flex-start;padding:8px 10px;border:1px solid #e3e3e3;border-radius:10px;cursor:pointer;background:#fafafa}
.rp-chk input{margin-top:3px;width:18px;height:18px;flex:0 0 18px}.rp-chk b{display:block;font-size:.92rem}.rp-chk small{display:block;color:#666;font-size:.8rem;margin-top:2px}
.rp-opt input{width:18px;height:18px}
.rp-msg{min-height:1.2em;font-size:.88rem;color:#1b7a3a;margin:6px 0}.rp-msg.bad{color:#c62828}
.rp-btns{display:flex;gap:8px;flex-wrap:wrap}
.rp-btns button{border:0;border-radius:8px;padding:10px 14px;font-weight:700;cursor:pointer;font-family:inherit}
.rp-on{background:#1565c0;color:#fff;flex:1}.rp-off{background:#eee;color:#c62828}.rp-x{background:#eee;color:#333}
@media(max-width:420px){.rp-cars{grid-template-columns:1fr}}
:root{
  /* brand — unchanged */
  --green:#78BE20;
  --green-ink:#4a7a00;      /* accessible green for text-on-white */
  --green-soft:#eef7df;     /* row hover tint */
  --black:#1a1a1a; --white:#fff;
  --grey:#f4f4f4; --grey2:#e8e8e8; --grey3:#ccc;
  --text:#1a1a1a; --text2:#555; --text3:#888;
  --red:#c0392b; --gold:#c8960c; --blue:#1565C0;
  --amber:#c47d00; --fg3:#888;
  --radius:3px;
  --shadow:0 1px 2px rgba(0,0,0,.06),0 2px 10px rgba(0,0,0,.05);
}
*{box-sizing:border-box;margin:0;padding:0;}
html{-webkit-text-size-adjust:100%;}
body{background:#F0EDE6;color:#1a1a1a;font-family:'Barlow',sans-serif;font-size:14px;
     line-height:1.35;min-height:100vh;-webkit-font-smoothing:antialiased;}
a{color:inherit;}
:where(a,button):focus-visible{outline:2px solid var(--green-ink);outline-offset:2px;border-radius:2px;}

/* -- Header -- */
.rh{background:#fff;border-bottom:3px solid var(--green);box-shadow:0 1px 0 var(--grey2);}
.hm{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:13px 16px;max-width:1400px;margin:0 auto;flex-wrap:wrap;}
.ll img,.rl img{height:52px;object-fit:contain;display:block;}
.ll{display:flex;align-items:center;gap:10px;}
/* Rally Hub watermark: over the tables (faint), centred, sized to the screen; never blocks taps */
.wm{position:fixed;left:50%;top:58%;transform:translate(-50%,-50%) rotate(-12deg);width:min(80vw,520px);height:auto;opacity:.10;pointer-events:none;user-select:none;-webkit-user-select:none;z-index:30;}
@media(max-width:600px){.wm{width:88vw;opacity:.12;top:60%;}}
@media print{.wm{position:fixed;opacity:.08;}}
.ll img.club{height:44px;padding-left:10px;border-left:1px solid var(--grey3);}
.ll-ph{width:52px;height:52px;background:var(--grey);border:1px solid var(--grey3);border-radius:var(--radius);display:flex;align-items:center;justify-content:center;font-size:1.4rem;}
.rl-ph{background:var(--grey);border:1px solid var(--grey3);border-radius:var(--radius);padding:6px 10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:13px;color:var(--text);letter-spacing:1px;text-align:center;}
.hc{text-align:center;flex:1;padding:0 12px;min-width:200px;}
.cn{font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:11px;text-transform:uppercase;letter-spacing:2px;color:var(--green-ink);margin-bottom:3px;}
.en{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:clamp(20px,4vw,30px);text-transform:uppercase;letter-spacing:.5px;color:var(--text);line-height:1.1;}
.es{font-size:12px;color:var(--text3);margin-top:3px;}

/* -- Tabs -- */
.ntabs{display:flex;overflow-x:auto;scrollbar-width:none;background:#fff;border-bottom:2px solid var(--grey2);}
.ntabs::-webkit-scrollbar{display:none;}
.ntab{padding:11px 18px;font-family:'Barlow Condensed',sans-serif;font-size:13px;font-weight:700;letter-spacing:.8px;text-transform:uppercase;color:var(--text2);text-decoration:none;border-bottom:3px solid transparent;white-space:nowrap;margin-bottom:-2px;transition:color .15s,border-color .15s,background .15s;}
.ntab:hover{color:var(--black);background:var(--grey);}
.ntab.act{color:var(--black);border-bottom-color:var(--green);}
.ntab.live{display:inline-flex;align-items:center;gap:6px;color:var(--green-ink);}
.ntab.live::before{content:'';width:7px;height:7px;background:var(--green);border-radius:50%;animation:pulse 1.4s ease-in-out infinite;flex-shrink:0;}
@keyframes pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.4;transform:scale(.8)}}

/* -- Stage / class nav -- */
.snav{background:#fff;border-bottom:1px solid var(--grey2);padding:9px 16px;}
.srow{display:flex;align-items:center;gap:5px;flex-wrap:wrap;margin-bottom:4px;}
.srow:last-child{margin-bottom:0;}
.ll2{font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:11px;text-transform:uppercase;letter-spacing:1px;color:var(--text3);margin-right:4px;white-space:nowrap;}
.sb{padding:4px 12px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:12px;border-radius:2px;border:1px solid var(--grey3);background:#fff;color:var(--text2);text-decoration:none;white-space:nowrap;transition:all .15s;text-transform:uppercase;}
.sb:hover{border-color:var(--black);color:var(--black);}
.sb .sbl{display:inline-block;margin-left:5px;font-weight:600;font-size:10px;opacity:.75;letter-spacing:.3px;}
.sb.act{background:var(--green);border-color:var(--green);color:#fff;font-weight:800;}
.sb.done{border-color:var(--green);color:var(--green-ink);}
.cf{background:#fff;border-bottom:1px solid var(--grey2);padding:8px 16px;display:flex;gap:5px;flex-wrap:wrap;}
.cb{padding:3px 10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:12px;border-radius:2px;background:#fff;border:1px solid var(--grey3);color:var(--text2);text-decoration:none;transition:all .15s;white-space:nowrap;text-transform:uppercase;}
.cb:hover{border-color:var(--black);color:var(--black);}
.cb.act{background:var(--green);border-color:var(--green);color:#fff;}

/* -- Legend -- */
.src-legend{display:flex;gap:16px;flex-wrap:wrap;align-items:center;padding:8px 16px;background:#fff;border-bottom:1px solid var(--grey2);font-family:'Barlow Condensed',sans-serif;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:var(--text2);}
.src-legend span{display:flex;align-items:center;gap:6px;}
.leg-dot{display:inline-block;width:9px;height:9px;border-radius:2px;vertical-align:middle;}

/* -- Admin bar -- */
.ab{background:var(--grey);border-bottom:1px solid var(--grey2);padding:5px 16px;text-align:right;font-size:11px;}
.ab a{color:var(--text2);text-decoration:none;}
.ab a:hover{color:var(--black);text-decoration:underline;}

/* -- Layout -- */
.ro{max-width:1400px;margin:0 auto;padding:16px;}
.rg{display:grid;grid-template-columns:1fr 1fr;gap:14px;align-items:start;}
@media(max-width:860px){.rg{grid-template-columns:1fr;}}
.rp{background:#fff;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;}
.ph{background:var(--green);padding:10px 14px;}
.pt{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:14px;text-transform:uppercase;letter-spacing:1.2px;color:#fff;}

/* -- Table + horizontal-scroll wrapper -- */
.tw{overflow-x:auto;-webkit-overflow-scrolling:touch;}
.tw table.rt{min-width:540px;}
.tw.wide table.rt{min-width:620px;}
/* Entry list: fits a phone screen with no sideways scrolling; class and car move under the names */
.tw table.rt.elist{min-width:0;}
.co2{font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:13px;text-transform:uppercase;letter-spacing:.3px;color:var(--text2);margin-top:2px;}
.co2 img{height:12px !important;width:auto !important;}
.em{display:none;align-items:center;gap:6px;flex-wrap:wrap;margin-top:5px;}
.mo{display:none;}
.ct{display:none;width:100%;}
.ct table{width:100%;border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:9px;line-height:1.25;color:#111;table-layout:fixed;}
.ct col.c1{width:11%}.ct col.c2{width:27%}.ct col.c3{width:8%}.ct col.c4{width:27%}.ct col.c5{width:15%}.ct col.c6{width:12%}
.ct td,.ct th{overflow:hidden;text-overflow:ellipsis;}
.ct th{background:#1f2329;color:#fff;font-weight:700;text-align:left;padding:3px 2px;font-size:9px;white-space:nowrap;border-right:1px solid #fff;}
.ct th:last-child{border-right:none;}
.ct td{padding:2px 2px;white-space:nowrap;vertical-align:middle;border-right:1px solid #fff;}
.ct td:last-child{border-right:none;}
.ct tbody.z td{background:#e9e9e9;}
.ct tbody td{background:#fff;}
.ct tbody tr:last-child td{border-bottom:1px solid #fff;}
.ct .r{text-align:right;}
.ct .t{font-weight:700;}
.ct .nm{text-transform:uppercase;}
.ct td.nm,.ct td:nth-child(4){white-space:normal;overflow-wrap:anywhere;text-overflow:clip;}
.ct .flg{font-size:1.15em !important;margin-right:2px !important;vertical-align:-1px !important;}
.ct .nm img{height:8px !important;width:auto !important;margin-right:3px !important;vertical-align:-1px;}
.ct .car img{width:16px !important;height:8px !important;margin-right:2px !important;vertical-align:-1px;}

.ct .cp{color:#c62828;font-weight:700;}
.ct .t.w{color:var(--green-ink);}
.ssum{font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:12px;letter-spacing:.3px;color:var(--text2);background:var(--grey);padding:5px 12px;border-bottom:1px solid var(--grey2);}
@media(max-width:600px){.ssum{font-size:10px;padding:3px 8px;}}
.chg{display:inline-block;font-size:8px;font-weight:700;margin-left:2px;vertical-align:1px;font-family:Arial,sans-serif;}
.chg-up{color:#1a8f3c;}.chg-dn{color:#c62828;}
.rt .chg{font-size:10px;margin:3px 0 0;display:block;}
.ct col.l1{width:8%}.ct col.l2{width:30%}.ct col.l3{width:9%}.ct col.l4{width:30%}.ct col.l5{width:23%}
.ct col.w1{width:9%}.ct col.w2{width:31%}.ct col.w3{width:15%}.ct col.w4{width:31%}.ct col.w5{width:14%}
.wint .sc{font-family:'JetBrains Mono',monospace;font-weight:800;font-size:15px}
.wint .jt{font-size:10px;text-transform:uppercase;color:#888;margin:4px 0 2px}
.wint .nl{display:inline-block;margin-top:4px;padding:1px 6px;border-radius:3px;background:#FFF3CD;color:#7a5600;font-size:10px;font-weight:700;text-transform:uppercase}
.wint td.gap{font-family:'JetBrains Mono',monospace;font-weight:700;white-space:nowrap}
.tw table.rt.wsum{min-width:0}
.ct col.e1{width:8%}.ct col.e2{width:42%}.ct col.e3{width:10%}.ct col.e4{width:40%}
.emc{font-size:12px;font-weight:600;color:var(--text);display:inline-flex;align-items:center;}
@media(max-width:600px){
  .elist th:nth-child(3),.elist td:nth-child(3),.elist th:nth-child(4),.elist td:nth-child(4){display:none;}
  .elist .em{display:flex;}
  /* Results on phones: the two-line table (Pos/N | Drivers | Class | Car/Team | Time/Speed | Diff/Diff) replaces the wide one */
  .tw:has(> table.res),.tw:has(> table.elist),.tw:has(> table.snf-t),.tw:has(> table.wint:not(.wsum)){display:none;}
  .ct{display:block;}
  .rp:has(.ct){overflow:visible;}
  .tw table.rt.res{min-width:0;}
  .res .mh{display:none;}
  .res .em{display:flex;}
  .res .mo{display:block;margin-top:3px;}
  .res th,.res td{padding:7px 5px;}
  .res td:first-child,.res th:first-child{width:1%;}
  .res .dn{font-size:13px;line-height:1.25;}
  .res .co{display:block;margin-left:0;font-size:11px;}
  .res .dc{gap:6px;}
  .res .tv{font-size:13px;white-space:nowrap;}
  .res .dv{font-size:11px;white-space:nowrap;}
  .res .emc{font-size:11px;line-height:1.2;}
  .res .dc{flex-direction:column;align-items:flex-start;gap:3px;}
  .res .cn2{font-size:11px;min-width:22px;padding:1px 4px;}
  .res .tv{font-size:12px;letter-spacing:-.2px;}
  .res .tv .pen{display:block;width:fit-content;margin:2px 0 0;}
  .res .tv .restart-badge{display:block;width:fit-content;margin:2px 0 0;}
  .res .spd{font-size:10px;}
  .res .em img{width:30px !important;height:15px !important;margin-right:3px !important;}
  .res .em .cls,.res .em .divb{font-size:9px;padding:1px 4px;}
  .res th{font-size:9px;letter-spacing:.6px;}
}
@media(max-width:360px){
  .ct table{font-size:8px;}
  .ct th{font-size:7.5px;padding:3px 1px;}
  .ct td{padding:2px 1px;}
  .ct col.c1{width:12%}.ct col.c2{width:27%}.ct col.c4{width:24%}.ct col.c6{width:13%}
  .res th,.res td{padding:6px 3px;}
  .res .tv{font-size:11px;}
  .res .dn{font-size:12px;}
  .elist td{padding:8px 6px;}
  .elist td:first-child{width:1%;}
  .elist .dn{font-size:13px;line-height:1.25;}
  .elist .co{display:block;margin-left:0;font-size:11px;}
}
table.rt{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums;}
.rt thead{background:var(--grey2);}
.rt th{padding:9px 12px;font-family:'Barlow Condensed',sans-serif;font-size:11px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;color:var(--text2);text-align:left;white-space:nowrap;border-right:1px solid var(--grey3);}
.rt th:last-child{border-right:none;}
.rt tbody td{padding:11px 12px;border-bottom:1px solid var(--grey2);vertical-align:middle;transition:background-color .12s ease;}
.rt tbody tr:last-child td{border-bottom:none;}
.rt tbody tr:nth-child(odd) td{background:#fff;}
.rt tbody tr:nth-child(even) td{background:var(--grey);}
.rt tbody tr:hover td{background:var(--green-soft)!important;}

/* -- Cells -- */
.dc{display:flex;align-items:center;gap:8px;}
.di{flex:1;min-width:0;}
.co{font-size:12px;color:var(--text2);font-weight:500;margin-left:2px;}
.tsm{font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:.4px;margin-top:2px;}
.pn{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:16px;color:var(--text);display:inline-block;min-width:22px;}
.pn.p1{color:var(--green-ink);}
.cn2{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:13px;color:#fff;background:var(--black);display:inline-flex;align-items:center;justify-content:center;min-width:26px;padding:2px 5px;border-radius:3px;}
.dn{font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:14px;text-transform:uppercase;color:var(--text);letter-spacing:.3px;}

/* -- Class badges -- */
.cls{display:inline-block;padding:1px 5px;border-radius:2px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:10px;text-transform:uppercase;background:var(--grey2);color:var(--text2);border:1px solid var(--grey3);}
.cls-RC2,.cls-RC1,.cls-NRC,.cls-NRC2{background:rgba(21,101,192,.1);border-color:rgba(21,101,192,.3);color:var(--blue);}
.cls-RC3,.cls-NRC3,.cls-National{background:rgba(120,190,32,.12);border-color:rgba(120,190,32,.4);color:var(--green-ink);}
.cls-RC4{background:rgba(192,57,43,.1);border-color:rgba(192,57,43,.3);color:var(--red);}

/* -- Make badges -- */
.make-badge{display:inline-block;padding:1px 5px;border-radius:2px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:10px;background:var(--grey2);border:1px solid var(--grey3);color:var(--text2);vertical-align:middle;margin-right:4px;text-transform:uppercase;}
.make-ford{border-color:rgba(0,90,180,.4);color:#1565C0;background:rgba(0,90,180,.07);}
.make-subaru{border-color:rgba(180,70,0,.3);color:#9a3a00;background:rgba(180,70,0,.07);}
.make-skoda{border-color:rgba(20,120,50,.3);color:#145a28;background:rgba(20,120,50,.07);}
.make-vw,.make-volkswagen{border-color:rgba(60,50,160,.3);color:#2d2080;background:rgba(60,50,160,.07);}
.make-mitsubishi{border-color:rgba(170,20,20,.3);color:#8b1010;background:rgba(170,20,20,.07);}
.make-toyota{border-color:rgba(140,100,0,.3);color:#7a5800;background:rgba(140,100,0,.07);}
.make-hyundai{border-color:rgba(0,40,140,.3);color:#002880;background:rgba(0,40,140,.07);}

/* -- Times -- */
.tv{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:13px;color:var(--text);white-space:nowrap;}
.tv.b{color:var(--green-ink);}
.dv{font-family:'JetBrains Mono',monospace;font-size:12px;color:var(--text2);white-space:nowrap;}
.spd{font-size:10px;color:var(--text3);margin-top:1px;}
.pen{font-size:10px;padding:1px 4px;border-radius:2px;background:rgba(192,57,43,.1);border:1px solid rgba(192,57,43,.3);color:var(--red);margin-left:3px;}
.divb{display:inline-block;margin-left:3px;padding:1px 5px;border-radius:2px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:10px;text-transform:uppercase;background:#fff;border:1px solid var(--grey3);color:var(--text2);}
.cf-sep{width:1px;background:var(--grey3);margin:0 4px;}
.pen[title]{cursor:help;}
.nr{text-align:center;padding:36px 20px;color:var(--text3);font-family:'Barlow Condensed',sans-serif;font-size:14px;text-transform:uppercase;letter-spacing:.5px;}

/* -- Time-source dot -- */
.src-badge{display:inline-block;width:7px;height:7px;border-radius:50%;vertical-align:middle;margin-left:4px;}
.src-auto{background:var(--blue);}
.src-ntl{background:var(--amber);}
.src-man{background:var(--fg3);}
.src-rhl{background:var(--green);}

/* -- Restart badge -- */
.restart-badge{display:inline-block;padding:1px 5px;border-radius:2px;font-size:9px;font-weight:700;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;background:rgba(200,150,12,.12);border:1px solid rgba(200,150,12,.4);color:var(--gold);margin-left:3px;}

/* -- DNF / SNF block -- */
.dnf-wrap{margin-top:8px;border-radius:var(--radius);overflow:hidden;box-shadow:var(--shadow);}
.dnf-head,.snf-head{background:#1a3a6b;padding:9px 14px;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:13px;letter-spacing:1.2px;text-transform:uppercase;color:#fff;}

/* -- Refresh badge -- */
@media(max-width:700px){.ov-panel{display:none}}   /* phones: overall is on the "Result All SS" tab */
.refresh-badge{position:fixed;bottom:14px;right:14px;background:#fff;border:1px solid var(--grey3);border-radius:999px;padding:7px 14px;font-family:'Barlow Condensed',sans-serif;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text2);display:flex;align-items:center;gap:7px;z-index:9999;pointer-events:none;box-shadow:0 2px 10px rgba(0,0,0,.12);}
.refresh-dot{width:7px;height:7px;border-radius:50%;background:var(--green);animation:pulse 1.4s ease-in-out infinite;}

/* -- Responsive -- */
@media(max-width:600px){
  .hm{padding:11px;gap:10px;}
  .ll img,.rl img{height:40px;}
  .ll img.club{height:32px;padding-left:8px;}
  .hc{order:3;flex-basis:100%;padding:0;}   /* phones: logos on one row, rally name below */
  .ll-ph{width:40px;height:40px;font-size:1.1rem;}
  .en{font-size:18px;}
  .es{font-size:11px;}
  .ro{padding:10px;}
  .rg{gap:10px;}
  .rt th{padding:7px 9px;font-size:10px;}
  .rt tbody td{padding:9px 9px;}
  .tv{font-size:12px;}
  .refresh-badge{bottom:8px;right:8px;padding:5px 10px;font-size:11px;}
}
@media(max-width:420px){
  .en{font-size:16px;}
  .ntab{padding:9px 12px;font-size:12px;}
  .sb{padding:3px 10px;}
}
@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important;}
}
</style>
<style>
.ph{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;}
.prov{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:11px;letter-spacing:1px;text-transform:uppercase;color:#7a4b00;background:#ffd54a;border-radius:2px;padding:2px 7px;white-space:nowrap;}
@media(max-width:600px){.prov{font-size:9px;padding:1px 5px;}}
/* Legend: one small line under the results */
.sl-foot{max-width:1400px;margin:0 auto 70px;background:transparent;border:none;padding:4px 16px;font-size:11px;gap:10px;color:var(--text3);}
/* Phones: compact top so the first crews show without scrolling */
@media(max-width:600px){
  .ntab{padding:8px 10px;font-size:11px;letter-spacing:.4px;}
  .snav{padding:6px 10px;}
  .srow{gap:4px;margin-bottom:3px;}
  .ll2{font-size:9px;margin-right:2px;}
  .sb{padding:2px 7px;font-size:11px;}
  .cf{padding:6px 10px;gap:3px;flex-wrap:nowrap;}
  .cb{padding:2px 0;font-size:10px;flex:1 1 0;text-align:center;letter-spacing:0;}
  .ro{padding:8px;}
  .ph{padding:6px 10px;}
  .pt{font-size:12px;letter-spacing:.6px;}
  .sl-foot{font-size:9px;gap:6px;padding:4px 10px;margin-bottom:50px;}
  /* small live dot instead of the big badge */
  .refresh-badge{bottom:8px;right:8px;padding:3px 8px;font-size:9px;opacity:.9;}
}
</style>
<meta name="rh-live-section" content="<?=(int)$liveSection?>">
</head>
<body>
<div class="rh" style="position:relative;">
<div class="hm">
<div class="ll"><?php if($_logoL):?><img src="<?=htmlspecialchars($_logoL)?>" alt="Rally logo" fetchpriority="high"><?php else:?><div class="ll-ph">&#x1F3C1;</div><?php endif;?><?php if($_logoClub):?><img class="club" src="<?=htmlspecialchars($_logoClub)?>" alt="Organising club" fetchpriority="high"><?php endif;?></div>
<div class="hc">
<div class="cn"><?=htmlspecialchars($champName)?></div>
<div class="en"><?=htmlspecialchars($event["event_name"])?></div>
<div class="es"><?=htmlspecialchars($venue)?> &nbsp;&middot;&nbsp; <?=htmlspecialchars($dateRange)?></div>
</div>
<div class="rl"><?php if($_logoR):?><img src="<?=htmlspecialchars($_logoR)?>" alt="Championship logo" fetchpriority="high"><?php else:?><div class="rl-ph">FMU</div><?php endif;?></div>
</div>
<div class="ntabs">
<a class="ntab live">LIVE</a>
<a class="ntab <?=$view==="stage"?"act":""?>" href="<?=htmlspecialchars(qs(['view'=>'stage']))?>">Stage Results</a>
<?php if($multiLeg):foreach($days as $_dn=>$_ds):?><a class="ntab <?=$view==="leg"&&$selLeg==$_dn?"act":""?>" href="<?=htmlspecialchars(qs(['view'=>'leg','leg'=>$_dn]))?>">Leg <?=$_dn?></a><?php endforeach;endif;?>
<a class="ntab <?=$view==="overall"?"act":""?>" href="<?=htmlspecialchars(qs(['view'=>'overall']))?>">Result All SS</a>
<a class="ntab <?=$view==="winners"?"act":""?>" href="<?=htmlspecialchars(qs(['view'=>'winners']))?>">Stage Winners</a>
<a class="ntab <?=$view==="penalties"?"act":""?>" href="<?=htmlspecialchars(qs(['view'=>'penalties']))?>">Penalties</a>
<a class="ntab <?=$view==="entry"?"act":""?>" href="<?=htmlspecialchars(qs(['view'=>'entry']))?>">Entry List</a>
<button type="button" class="ntab rp-bell" id="rpBell" onclick="rpOpen()" aria-label="Phone alerts"><svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22Zm7-6V11a7 7 0 0 0-5.5-6.84V3.5a1.5 1.5 0 0 0-3 0v.66A7 7 0 0 0 5 11v5l-2 2v1h18v-1Z"/></svg> <span id="rpBellTxt">Get alerts</span></button>
</div>
<div class="snav">
<?php foreach($sprintNav??$days as $dn=>$ds):?>
<div class="srow">
<span class="ll2"><?=$sprintNav?'Loop '.$dn:'Leg'.$dn?></span>
<?php foreach($ds as $s):$done=!empty($results[$s["id"]]);?>
<a href="<?=htmlspecialchars(qs(['view'=>'stage','section_id'=>$s["id"]]))?>" class="sb <?=$s["id"]==$selSection?"act":($done?"done":"")?>">
<?=htmlspecialchars($s["section_code"]??"SS")?>
</a>
<?php endforeach;?>
</div>
<?php endforeach;?>
</div>
<div class="cf">
<?php foreach($cats as $_c):?><a href="<?=htmlspecialchars(qs(['cat'=>$_c]))?>" class="cb <?=$selCat===$_c?"act":""?>"><?=htmlspecialchars($_c)?></a><?php endforeach;?>
</div>
</div>
<?php if(isset($_GET["admin"])&&$_GET["admin"]==="1"):?><div class="ab"><a href="results_entry.php?event_id=<?=$eventId?>">&#x270F; Admin Entry</a> &nbsp;|&nbsp; <a href="logo_upload.php">&#x1F3F7; Car Logos</a></div><?php endif;?>
<div class="ro">
<?php if($view==="stage"):?>
<div class="rg">
<div class="rp">
<div class="ph"><div class="pt">Results &mdash; <?=htmlspecialchars($selSec["section_code"]??"SS")?> <?=htmlspecialchars(pubStageName($selSec["section_name"]??""))?> &nbsp;(<?=number_format($selSec["distance_km"]??0,2)?>&thinsp;km)</div><?=provTag()?></div>
<?php // Stage summary: distance, started, finished, first car's start
$_fin=count(array_filter($sRows,fn($r)=>$r["status"]==="classified"));
$_stN=array_unique(array_merge(array_map(fn($r)=>(string)$r["car_number"],$sRows),array_map(fn($r)=>(string)$r["car_number"],$startedNotFinished)));
$_first=$_stLookup?min($_stLookup):null;
if($_stN||$_first):?><div class="ssum"><?=htmlspecialchars($selSec["section_code"]??"SS")?> &middot; <?=number_format($selSec["distance_km"]??0,2)?> km &middot; <?=count($_stN)?> started &middot; <?=$_fin?> finished<?php if($_first):?> &middot; first car <?=date("H:i",strtotime($_first))?><?php endif;?></div><?php endif;?>
<?php if(empty($sRows)):?><div class="nr"><?=empty($startedNotFinished)?"No results yet for this stage":"No finish times yet &mdash; cars on stage below"?></div>
<?php else:?>
<div class="tw">
<table class="rt res">
<thead><tr><th scope="col">Pos</th><th scope="col">Drivers</th><th scope="col" class="mh">Class</th><th scope="col" class="mh">Car&nbsp;/&nbsp;Team</th><th scope="col">Time</th><th scope="col">Diff</th></tr></thead>
<tbody>
<?php
$_classRows=array_values(array_filter($sRows,fn($r)=>$r["status"]==="classified"));
$_dnfRows=array_values(array_filter($sRows,fn($r)=>$r["status"]!=="classified"));
// Build start-time lookup for DNF cars
$_prevSids=[];foreach($sections as $_s){if($_s["id"]==$selSection)break;$_prevSids[]=$_s["id"];}
$ld=null;$p=0;$_ct=[];foreach($_classRows as $r):
$_isRestart=!empty($_prevSids)&&(function()use($results,$_prevSids,$r){foreach($_prevSids as $ps){$rx=$results[$ps][$r["device_id"]]??null;if($rx&&in_array($rx["status"],["dnf","dns","dsq"]))return true;}return false;})();
$p++;$tot=$r["time_seconds"]+$r["penalty_seconds"];
if($p===1)$ld=$tot;
$df=$p>1?$tot-$ld:null;
$spd=($selSec["distance_km"]&&$r["time_seconds"])?round($selSec["distance_km"]/($r["time_seconds"]/3600),1):null;
$_ct[]=['r'=>$r,'pos'=>$p,'time'=>$tot,'speed'=>$spd,'pen'=>$r["penalty_seconds"]];
?>
<tr>
<td><div class="pn <?=$p===1?"p1":""?>"><?=$p?></div></td>
<td><div class="dc"><span class="cn2"><?=htmlspecialchars($r["car_number"])?></span><div class="di"><div class="dn"><?=flagForDriver($r)?><?=htmlspecialchars($r["driver_name"])?></div><?=coLine($r)?><?php if(!empty($r["team_name"])):?><div class="tsm"><?=htmlspecialchars($r["team_name"]??"")?></div><?php endif;?><?=mobInfo($r)?></div></div></td>
<td class="mh"><?=clsBadge($r)?></td>
<td class="mh" style="font-size:12px;font-weight:600"><?=carLogoHtml($r["car_model"]??$r["vehicle_name"]??"")?><?=htmlspecialchars($r["car_model"]??$r["vehicle_name"]??"")?></td>
<td><div class="tv <?=$p===1?"b":""?>"><?=fmtT($tot)?><?php if($r["penalty_seconds"]>0):?><span class="pen" title="<?=penTitle(array_filter($r["penalty_items"]??[],fn($i)=>empty($i['road'])))?>"><?=fmtPen($r["penalty_seconds"])?></span><?php endif;?><?=srcBadge($r["time_source"]??"")?><?php if(($_isRestart??false)||!empty($r["restart"])):?><span class="restart-badge">&#8629;&nbsp;RESTART</span><?php endif;?></div><?php if($spd):?><div class="spd"><?=$spd?>&thinsp;km/h</div><?php endif;?></td>
<td class="dv"><?=$df?fmtD($df):""?></td>
</tr>
<?php endforeach;?>
</tbody></table>
</div>
<?=ctTable($_ct)?>
<?php endif;?>
<?php $_dnfRows=$_dnfRows??[]; ?>
<?php $_snfMerged=$startedNotFinished;$_snfNums=array_column($startedNotFinished,"car_number");foreach($_dnfRows as $_dx){if(!in_array($_dx["car_number"],$_snfNums)){$_dx["snf_state"]="dnf";$_snfMerged[]=$_dx;}}if(!empty($_snfMerged)):?>
<div class="dnf-wrap" style="margin-top:6px">
<div class="dnf-head">Started &mdash; not finished <?=htmlspecialchars($selSec["section_code"]??"SS")?></div>
<style>.tw table.rt.snf-t{min-width:0}@media(max-width:700px){.snf-t th:nth-child(3),.snf-t td:nth-child(3),.snf-t th:nth-child(4),.snf-t td:nth-child(4){display:none}}</style>
<div class="tw">
<table class="rt snf-t">
<thead><tr><th scope="col">N</th><th scope="col">Driver</th><th scope="col">Class</th><th scope="col">Car</th><th scope="col">Start Time</th></tr></thead>
<tbody>
<?php foreach($_snfMerged as $_dr): $_stT=$_stLookup[$_dr["car_number"]]??($_dr["start_time"]??null); $_on=($_dr["snf_state"]??"")==="on_stage";?>
<tr>
<td><span class="cn2"><?=htmlspecialchars($_dr["car_number"])?></span></td>
<td class="dn"><?=flagForDriver($_dr)?><?=htmlspecialchars($_dr["driver_name"]??"")?><?php if(!empty($_dr["team_name"])):?><div class="tsm"><?=htmlspecialchars($_dr["team_name"])?></div><?php endif;?></td>
<td><?php if(!empty($_dr["class"])):?><?=clsBadge($_dr)?><?php endif;?></td>
<td style="font-size:12px"><?=carLogoHtml($_dr["car_model"]??$_dr["vehicle_name"]??"")?><?=htmlspecialchars($_dr["car_model"]??$_dr["vehicle_name"]??"")?></td>
<td style="white-space:nowrap"><div style="font-size:13px;font-weight:700;font-family:monospace"><?=$_stT?date("H:i:s",strtotime($_stT)):"&mdash;"?></div><div style="font-size:11px;font-weight:700;margin-top:2px"><?php if($_on):?><span class="snf-on" <?=$_stT?'data-start="'.(strtotime($_stT)*1000).'"':''?> style="color:#D9831E">&#9679; On stage<?php if($_stT):?> <span class="snf-el"><?php $e=max(0,time()-strtotime($_stT));echo intdiv($e,60).":".str_pad($e%60,2,"0",STR_PAD_LEFT);?></span><?php endif;?></span><?php else:?><span style="color:#D7263D">DNF</span><?php endif;?></div></td>
</tr>
<?php endforeach;?>
</tbody></table>
</div>
<?=ctList($_snfMerged,'Start',function($d)use($_stLookup){$t=$_stLookup[$d["car_number"]]??($d["start_time"]??null);$on=($d["snf_state"]??"")==="on_stage";
  $b=$on?'<span class="snf-on" '.($t?'data-start="'.(strtotime($t)*1000).'"':'').' style="color:#D9831E">&#9679; On stage'.($t?' <span class="snf-el">'.(function($e){return intdiv($e,60).":".str_pad($e%60,2,"0",STR_PAD_LEFT);})(max(0,time()-strtotime($t))).'</span>':'').'</span>':'<span class="cp">DNF</span>';
  return [$t?date("H:i:s",strtotime($t)):'&mdash;',$b];})?>
</div>
<?php endif;?>
</div>
<div class="rp ov-panel">
<div class="ph"><div class="pt">Overall after <?=htmlspecialchars($selSec["section_code"]??"SS")?></div><?=provTag()?></div>
<?php if(empty($oRows)):?><div class="nr">No standings yet</div>
<?php else:?>
<div class="tw wide">
<table class="rt res">
<thead><tr><th scope="col">Pos</th><th scope="col">Drivers</th><th scope="col" class="mh">Class</th><th scope="col" class="mh">Car&nbsp;/&nbsp;Team</th><th scope="col" class="mh">Pen</th><th scope="col">Total</th><th scope="col">Diff</th></tr></thead>
<tbody>
<?php $ol=null;$op=0;$_ct=[];foreach($oRows as $r):if(!empty($r["out"]))continue;$_inc=!empty($r["missing"]);if(!$_inc){$op++;if($op===1)$ol=$r["grand_total"];$df2=$op>1?$r["grand_total"]-$ol:null;}else{$df2=null;}$_chg=(!$_inc&&isset($_prevPos[(string)$r["car_number"]]))?$_prevPos[(string)$r["car_number"]]-$op:null;$_ct[]=['r'=>$r,'pos'=>$_inc?'-':$op,'chg'=>$_chg,'time'=>$r["grand_total"],'pen'=>$r["penalty"],'missing'=>$r["missing"]??[]];?>
<tr>
<td><div class="pn <?=!$_inc&&$op===1?"p1":""?>"><?=$_inc?"&ndash;":$op?></div><?=chgHtml($_chg)?></td>
<td><div class="dc"><span class="cn2"><?=htmlspecialchars($r["car_number"])?></span><div class="di"><div class="dn"><?=flagForDriver($r)?><?=htmlspecialchars($r["driver_name"])?></div><?=coLine($r)?><?php if(!empty($r["team_name"])):?><div class="tsm"><?=htmlspecialchars($r["team_name"]??"")?></div><?php endif;?><?=mobInfo($r)?></div></div></td>
<td class="mh"><?=clsBadge($r)?></td>
<td class="mh" style="font-size:12px;font-weight:600"><?=carLogoHtml($r["car_model"]??$r["vehicle_name"]??"")?><?=htmlspecialchars($r["car_model"]??"")?></td>
<td class="mh"><?=$r["penalty"]>0?"<span class='pen' title='".penTitle($r["penalty_items"])."'>".fmtPen($r["penalty"])."</span>".penShort($r["penalty_items"]):"<span style='color:var(--text3)'>&mdash;</span>"?></td>
<td><div class="tv <?=!$_inc&&$op===1?"b":""?>"><?=fmtT($r["grand_total"])?></div><?php if($r["penalty"]>0):?><div class="mo"><span class="pen"><?=fmtPen($r["penalty"])?></span></div><?php endif;?><?php if($_inc):?><div class="spd" style="color:#D7263D">No time: <?=htmlspecialchars(implode(", ",$r["missing"]))?></div><?php endif;?></td>
<td class="dv"><?=$df2?fmtD($df2):""?></td>
</tr>
<?php endforeach;?>
</tbody></table>
</div>
<?=ctTable($_ct,"Total")?>
<?php endif;?>
</div>
</div>
<?php elseif($view==="entry"):?>
<div class="rp">
<div class="ph"><div class="pt">Entry List &mdash; <?=htmlspecialchars($event["event_name"])?></div></div>
<?=entryListHtml()?>
</div>
<?php elseif($view==="penalties"):?>
<div class="rp">
<div class="ph"><div class="pt">Penalties &mdash; <?=htmlspecialchars($event["event_name"])?></div></div>
<?php if(!$penPub):?><div class="nr">No penalties</div>
<?php else:?>
<div class="tw wide"><table class="rt">
<thead><tr><th scope="col">Car</th><th scope="col">Driver</th><th scope="col">Where</th><th scope="col">Offence</th><th scope="col">Penalty</th></tr></thead>
<tbody>
<?php foreach($penPub as $x):$d=$_drv[(string)$x['car']]??[];?>
<tr>
<td><span class="cn2"><?=htmlspecialchars($x['car'])?></span></td>
<td class="dn"><?=htmlspecialchars($d['driver_name']??'')?></td>
<td style="font-family:monospace;font-weight:700"><?=htmlspecialchars($x['where'])?></td>
<td><?=htmlspecialchars($x['rl']['label'])?><?php if($x['qty']!==null&&!empty($x['rl']['unit'])):?> (<?=htmlspecialchars((strpos((string)$x['qty'],'.')!==false?rtrim(rtrim((string)$x['qty'],'0'),'.'):(string)$x['qty']).' '.$x['rl']['unit'])?>)<?php endif;?><div class="spd"><?=htmlspecialchars(trim($x['rl']['art'].($x['note']?' · '.$x['note']:''),' ·'))?></div></td>
<td><?php if(!empty($x['rl']['status'])):?><span class="pen"><?=$x['rl']['status']==='dnf'?'Retired':'DSQ'?></span><?php elseif(!empty($x['rl']['restart'])):?><span class="pen">Fastest <?=fmtPen($x['sec'])?></span><?php else:?><span class="pen"><?=fmtPen($x['sec'])?></span><?php endif;?></td>
</tr>
<?php endforeach;?>
</tbody></table></div>
<?php endif;?>
</div>
<?php elseif($view==="winners"):?>
<div class="rp">
<div class="ph"><div class="pt">Stage winners &amp; leaders &mdash; <?=htmlspecialchars($event["event_name"])?><?=$selCat!=='All'?' &middot; '.htmlspecialchars($selCat):''?></div><?=provTag()?></div>
<?php if(!$winRows):?><div class="nr">No stage results yet</div>
<?php else:?>
<div class="tw wide"><table class="rt wint">
<thead><tr><th scope="col">Stage</th><th scope="col">Stage winner</th><th scope="col">Time</th><th scope="col">Rally leader after stage</th><th scope="col">Lead</th></tr></thead>
<tbody>
<?php foreach($winRows as $w):$s=$w['sec'];$l=$w['leader'];?>
<tr>
<td><div class="sc"><?=htmlspecialchars($s['section_code'])?></div><div class="spd"><?=htmlspecialchars(pubStageName($s['section_name']))?> &middot; <?=number_format((float)$s['distance_km'],2)?>&thinsp;km</div></td>
<td><?php foreach($w['win'] as $i=>$r):?><?=$i?'<div class="jt">joint</div>':''?><?=crewCell($r)?><?php endforeach;?></td>
<td><div class="tv b"><?=fmtT($w['time'])?></div><?php if($w['speed']):?><div class="spd"><?=$w['speed']?>&thinsp;km/h</div><?php endif;?></td>
<td><?php if($l):?><?=crewCell($l)?><?php if($w['newLeader']):?><span class="nl">New leader</span><?php endif;?><?php else:?>&ndash;<?php endif;?></td>
<td class="gap"><?=$w['gap']!==null?'+'.ctT($w['gap']):'&ndash;'?></td>
</tr>
<?php endforeach;?>
</tbody></table></div>
<?php // Phones: two lines per stage — SS | Winner | Time | Leader | Lead
$c='<div class="ct cw"><table><colgroup><col class="w1"><col class="w2"><col class="w3"><col class="w4"><col class="w5"></colgroup><thead><tr><th>SS</th><th>Stage winner</th><th class="r">Time</th><th>Leader after</th><th class="r">Lead</th></tr></thead>';$i=0;
foreach($winRows as $w){$i++;$s=$w['sec'];$l=$w['leader'];$r=$w['win'][0];$j=count($w['win'])>1?' (=)':'';
  $c.='<tbody'.($i%2?'':' class="z"').'><tr><td class="t">'.htmlspecialchars($s['section_code']).'</td><td class="nm">'.htmlspecialchars($r['car_number']).' '.flagForDriver($r).htmlspecialchars($r['driver_name']??'').$j.'</td><td class="r t w">'.ctT($w['time']).'</td><td class="nm">'.($l?htmlspecialchars($l['car_number']).' '.flagForDriver($l).htmlspecialchars($l['driver_name']??''):'').'</td><td class="r t">'.($w['gap']!==null?'+'.ctT($w['gap']):'').'</td></tr>'
    .'<tr><td>'.number_format((float)$s['distance_km'],2).'</td><td class="nm">'.htmlspecialchars($r['co_driver']??'').'</td><td class="r">'.($w['speed']?$w['speed'].'km/h':'').'</td><td class="nm">'.($l?htmlspecialchars($l['co_driver']??''):'').'</td><td class="r">'.($w['newLeader']?'<span class="cp">NEW</span>':'').'</td></tr></tbody>';}
echo $c.'</table></div>';?>
<div class="ph" style="margin-top:14px"><div class="pt">Stage wins</div></div>
<div class="tw"><table class="rt wint wsum">
<thead><tr><th scope="col">Crew</th><th scope="col">Stage wins</th><th scope="col">Stages led</th></tr></thead>
<tbody>
<?php foreach($winTally as $t):?>
<tr><td><?=crewCell($t['r'])?></td><td><div class="tv"><?=$t['wins']?></div><?php if($t['ws']):?><div class="spd"><?=htmlspecialchars(implode(', ',$t['ws']))?></div><?php endif;?></td><td><div class="tv"><?=$t['led']?></div></td></tr>
<?php endforeach;?>
</tbody></table></div>
<?php endif;?>
</div>
<?php else:
  $_isLeg=$view==="leg";
  $_rows=$_isLeg?$legRows:$oRowsAll;
  $_after=$_isLeg?$legLastSec:$lastRunSec;
  $_legCols=(!$_isLeg&&$multiLeg)?array_keys($days):[];
?>
<div class="rp">
<div class="ph"><div class="pt"><?=$_isLeg?"Leg ".$selLeg." classification":"Result All SS"?> &mdash; <?=htmlspecialchars($event["event_name"])?><?php if($_after):?> &nbsp;(after <?=htmlspecialchars($_after["section_code"])?>)<?php endif;?><?=$selCat!=='All'?' &middot; '.htmlspecialchars($selCat):''?></div><?=provTag()?></div>
<?php if(empty($_rows)):?><div class="nr">No standings yet</div>
<?php else:?>
<div class="tw wide">
<table class="rt res">
<thead><tr><th scope="col">Pos</th><th scope="col">Drivers</th><th scope="col" class="mh">Class</th><th scope="col" class="mh">Car&nbsp;/&nbsp;Team</th><?php foreach($_legCols as $_ln):?><th scope="col" class="mh">Leg <?=$_ln?></th><?php endforeach;?><th scope="col" class="mh">Penalties</th><th scope="col">Total</th><th scope="col">Diff</th></tr></thead>
<tbody>
<?php $ol2=null;$op2=0;$_outRows=[];$_ct=[];foreach($_rows as $r):if(!empty($r["out"])){if(!empty($r["out_status"]))$_outRows[]=$r;continue;}$_inc=!empty($r["missing"]);if(!$_inc){$op2++;if($op2===1)$ol2=$r["grand_total"];$df3=$op2>1?$r["grand_total"]-$ol2:null;}else{$df3=null;}$_chg=(!$_inc&&isset($_prevPos[(string)$r["car_number"]]))?$_prevPos[(string)$r["car_number"]]-$op2:null;$_ct[]=['r'=>$r,'pos'=>$_inc?'-':$op2,'chg'=>$_chg,'time'=>$r["grand_total"],'pen'=>$r["penalty"],'missing'=>$r["missing"]??[]];?>
<tr>
<td><div class="pn <?=!$_inc&&$op2===1?"p1":""?>"><?=$_inc?"&ndash;":$op2?></div><?=chgHtml($_chg)?></td>
<td><div class="dc"><span class="cn2"><?=htmlspecialchars($r["car_number"])?></span><div class="di"><div class="dn"><?=flagForDriver($r)?><?=htmlspecialchars($r["driver_name"]??"")?></div><?=coLine($r)?><?php if(!empty($r["team_name"])):?><div class="tsm"><?=htmlspecialchars($r["team_name"])?></div><?php endif;?><?=mobInfo($r)?></div></div></td>
<td class="mh"><?=clsBadge($r)?></td>
<td class="mh" style="font-size:12px;font-weight:600"><?=carLogoHtml($r["car_model"]??$r["vehicle_name"]??"")?><?=htmlspecialchars($r["car_model"]??"")?></td>
<?php foreach($_legCols as $_ln):$_lt=null;foreach($days[$_ln] as $_s)if(isset($r["stage_times"][$_s["id"]]))$_lt=($_lt??0)+$r["stage_times"][$_s["id"]]["time"]+$r["stage_times"][$_s["id"]]["penalty"];?><td class="mh" style="font-family:'JetBrains Mono',monospace;font-size:12px"><?=$_lt!==null?fmtT($_lt):"&ndash;"?></td><?php endforeach;?>
<td class="mh"><?=$r["penalty"]>0?"<span class='pen' title='".penTitle($r["penalty_items"])."'>".fmtPen($r["penalty"])."</span>".penShort($r["penalty_items"]):"<span style='color:var(--text3)'>&mdash;</span>"?></td>
<td><div class="tv <?=!$_inc&&$op2===1?"b":""?>"><?=fmtT($r["grand_total"])?></div><?php if($r["penalty"]>0):?><div class="mo"><span class="pen"><?=fmtPen($r["penalty"])?></span></div><?php endif;?><?php if($_legCols):?><div class="mo spd"><?php foreach($_legCols as $_ln):$_lt=null;foreach($days[$_ln] as $_s)if(isset($r["stage_times"][$_s["id"]]))$_lt=($_lt??0)+$r["stage_times"][$_s["id"]]["time"]+$r["stage_times"][$_s["id"]]["penalty"];?>L<?=$_ln?> <?=$_lt!==null?fmtT($_lt):"&ndash;"?><br><?php endforeach;?></div><?php endif;?><?php if($_inc):?><div class="spd" style="color:#D7263D">No time: <?=htmlspecialchars(implode(", ",$r["missing"]))?></div><?php endif;?></td>
<td class="dv"><?=$df3?fmtD($df3):""?></td>
</tr>
<?php endforeach;?>
</tbody></table>
</div>
<?=ctTable($_ct,"Total")?>
<?php if($_outRows):?>
<div class="dnf-wrap" style="margin-top:6px"><div class="dnf-head">Retired / out</div>
<div class="tw"><table class="rt snf-t"><tbody>
<?php foreach($_outRows as $r):?><tr><td><span class="cn2"><?=htmlspecialchars($r["car_number"])?></span></td><td class="dn"><?=htmlspecialchars($r["driver_name"]??"")?></td><td><?=clsBadge($r)?></td><td style="font-weight:700;color:var(--red)"><?=$r["out_status"]==="dnf"?"Retired":strtoupper($r["out_status"])?> <?=htmlspecialchars($r["out_at"])?></td></tr><?php endforeach;?>
</tbody></table></div><?=ctList($_outRows,'Status',fn($r)=>['<span class="cp">'.($r["out_status"]==="dnf"?"Retired":strtoupper($r["out_status"])).'</span>',htmlspecialchars($r["out_at"]??'')])?></div>
<?php endif;?>
<?php endif;?>
<?php if($_legCols):?><div class="spd" style="padding:8px 12px">Total = <?=implode(" + ",array_map(fn($l)=>"Leg ".$l,$_legCols))?>; times include all penalties.</div><?php endif;?>
</div>
<?php endif;?>
</div>


<div class="refresh-badge" id="rbadge">
  <div class="refresh-dot"></div>
  <span id="rcnt">Live &middot; updates every 4s</span>
</div>
<script>
(function(){
  var timer=null;
  setInterval(function(){document.querySelectorAll('.snf-on[data-start]').forEach(function(el){var e=Math.max(0,Math.floor((Date.now()-(+el.dataset.start))/1000)),x=el.querySelector('.snf-el');if(x)x.textContent=Math.floor(e/60)+':'+String(e%60).padStart(2,'0');});},1000);
  // Every 4 s: fetch the page in the background and swap in the result panels,
  // so the page does not flash or jump back to the top.
  var busy=false;
  // Replace only what changed, so logos and unchanged rows are never re-created (no flicker)
 function patch(o,n){
   var oc=o.childNodes, nc=n.childNodes;
   if(oc.length!==nc.length){ o.innerHTML=n.innerHTML; return; }
   for(var i=0;i<nc.length;i++){
     var a=oc[i], b=nc[i];
     if(a.nodeType!==b.nodeType||a.nodeName!==b.nodeName){ o.replaceChild(document.importNode(b,true),a); continue; }
     if(a.nodeType===3){ if(a.nodeValue!==b.nodeValue) a.nodeValue=b.nodeValue; continue; }
     if(a.nodeType!==1||a.outerHTML===b.outerHTML) continue;
     if(a.nodeName==='IMG'){ if(a.getAttribute('src')!==b.getAttribute('src')) o.replaceChild(document.importNode(b,true),a); continue; }
     if(!a.querySelector('img')){ o.replaceChild(document.importNode(b,true),a); continue; }
     for(var k=a.attributes.length-1;k>=0;k--){ if(!b.hasAttribute(a.attributes[k].name)) a.removeAttribute(a.attributes[k].name); }
     for(var k=0;k<b.attributes.length;k++){ if(a.getAttribute(b.attributes[k].name)!==b.attributes[k].value) a.setAttribute(b.attributes[k].name,b.attributes[k].value); }
     patch(a,b);
   }
 }
 function refresh(){
    if(busy) return; busy=true;
    fetch(location.href,{cache:'no-store'}).then(function(r){ if(!r.ok) throw r; return r.text(); }).then(function(h){
      var d=new DOMParser().parseFromString(h,'text/html');
      // follow the live stage: results of the next stage have started, so show that stage
      var lm=d.querySelector('meta[name="rh-live-section"]'), nl=lm?lm.content:'0';
      if(followLive && nl!=='0' && nl!==String(SEL)){ var u=new URL(location.href); u.searchParams.set('section_id',nl); u.searchParams.set('view','stage'); location.href=u.toString(); return; }
      var nw=d.querySelectorAll('.ro .rp'), old=document.querySelectorAll('.ro .rp');
      if(nw.length!==old.length){ location.reload(); return; }
      old.forEach(function(o,i){ if(o.innerHTML!==nw[i].innerHTML) patch(o,nw[i]); });
      var c=document.getElementById('rcnt'); if(c) c.textContent='Live \u00b7 updated '+new Date().toLocaleTimeString([], {hour:'2-digit',minute:'2-digit',second:'2-digit'});
    }).catch(function(){
      var c=document.getElementById('rcnt'); if(c) c.textContent='Connection lost \u00b7 retrying';
    }).then(function(){ busy=false; });
  }
  // Stage tab only, and only while showing the live stage (or the page's own choice): a visitor who picked an older stage stays on it
  var SEL=<?=(int)$selSection?>, LIVE=<?=(int)$liveSection?>;
  var followLive=<?=json_encode($view==='stage')?> && (!new URL(location.href).searchParams.has('section_id') || LIVE===0 || SEL===LIVE);
  function tick(){ refresh(); }
  // our own stop (without it the browser's window.stop() ran, which cancels images still loading)
  function stop(){ if(timer){ clearInterval(timer); timer=null; } }
  function start(){
    stop();
    timer=setInterval(tick,4000);
  }
  document.addEventListener('visibilitychange',function(){
    if(document.hidden) stop(); else { refresh(); start(); }
  });
  start();
})();
</script>
<img class="wm" src="uploads/rallyhublogo.png?v=<?=@filemtime(__DIR__.'/uploads/rallyhublogo.png')?>" alt="" aria-hidden="true">
<?php $_rpEntry=rh_entry_list($pdo); uksort($_rpEntry,"strnatcmp"); ?>
<div class="rp-modal" id="rpModal" onclick="if(event.target===this)rpClose()">
 <div class="rp-box" role="dialog" aria-labelledby="rpTitle">
  <h3 id="rpTitle">Phone alerts</h3>
  <p class="rp-sub">Notifications on this phone while the event runs. Choose what you want.</p>
  <div class="rp-ios" id="rpIos">On iPhone: tap <b>Share</b> then <b>Add to Home Screen</b>, open <b>Rally Results</b> from your home screen, and turn alerts on there.</div>
  <div class="rp-sec">Race updates</div>
  <label class="rp-chk"><input type="checkbox" id="rpEvent" checked><span><b>Stage started, stage complete, Loop complete, provisional results</b><small>With the leaders and their times. About 2 alerts per stage.</small></span></label>
  <div class="rp-sec">Car times</div>
  <label class="rp-opt"><input type="radio" name="rpMode" value="all" checked> Every car, when it finishes a stage</label>
  <label class="rp-opt"><input type="radio" name="rpMode" value="some"> Only the cars I choose</label>
  <label class="rp-opt"><input type="radio" name="rpMode" value="none"> No car times</label>
  <div class="rp-cars" id="rpCars"><?php foreach($_rpEntry as $_n=>$_c):?><label><input type="checkbox" value="<?=htmlspecialchars($_n)?>"><b>#<?=htmlspecialchars($_n)?></b> <span><?=htmlspecialchars($_c['driver_name'])?></span></label><?php endforeach;?></div>
  <div class="rp-msg" id="rpMsg"></div>
  <div class="rp-btns"><button type="button" class="rp-on" onclick="rpSave()">Turn on alerts</button><button type="button" class="rp-off" id="rpOffBtn" onclick="rpOff()">Turn off</button><button type="button" class="rp-x" onclick="rpClose()">Close</button></div>
 </div>
</div>
<script>
(function(){
var EID=<?=(int)$eventId?>,K='rh_res_alerts_'+EID,M=document.getElementById('rpModal');
var NAT=window.RHNative&&typeof window.RHNative.getPushToken==='function'?window.RHNative:null; // inside the Rally Hub app
function ok(){return !!NAT||('serviceWorker' in navigator&&'PushManager' in window&&'Notification' in window);}
function ios(){if(NAT)return false;return /iphone|ipad|ipod/i.test(navigator.userAgent)&&!(window.navigator.standalone||matchMedia('(display-mode: standalone)').matches);}
function st(){try{return JSON.parse(localStorage.getItem(K)||'null');}catch(e){return null;}}
function save(v){try{v?localStorage.setItem(K,JSON.stringify(v)):localStorage.removeItem(K);}catch(e){}}
function msg(t,bad){var m=document.getElementById('rpMsg');m.textContent=t;m.className='rp-msg'+(bad?' bad':'');}
function b64(s){var b=atob(s.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-s.length%4)%4));return Uint8Array.from(b,function(c){return c.charCodeAt(0);});}
function mode(){return document.querySelector('input[name=rpMode]:checked').value;}
function sync(){document.getElementById('rpCars').classList.toggle('show',mode()==='some');}
function bell(){var v=st();document.getElementById('rpBellTxt').textContent=v?'Alerts on':'Get alerts';document.getElementById('rpBell').classList.toggle('on',!!v);}
document.querySelectorAll('input[name=rpMode]').forEach(function(r){r.onchange=sync;});
var reg=ok()&&!NAT?navigator.serviceWorker.register('sw-results.js',{scope:'results_public.php'}):null;
function post(api,b){return fetch('results_push.php?api='+api,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(b)}).then(function(r){return r.json();});}
async function subscription(create){var r=await navigator.serviceWorker.ready;var s=await r.pushManager.getSubscription();if(!s&&create){var k=await (await fetch('results_push.php?api=key')).json();if(!k.key)throw new Error('nokey');s=await r.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:b64(k.key)});}return s;}
function topics(v){return (v&&v.topics)||['cars','event'];}
function summary(v){var t=topics(v),p=[];if(t.indexOf('event')>=0)p.push('race updates');if(t.indexOf('cars')>=0)p.push(v.cars==='*'?'every car\u2019s time':'times of #'+v.cars.join(', #'));
 return 'On: '+p.join(' and ')+'.';}
window.rpOpen=function(){var v=st();document.getElementById('rpIos').style.display=ios()?'block':'none';
 if(v){var t=topics(v);document.getElementById('rpEvent').checked=t.indexOf('event')>=0;
  document.querySelector('input[name=rpMode][value='+(t.indexOf('cars')<0?'none':v.cars==='*'?'all':'some')+']').checked=true;
  document.querySelectorAll('#rpCars input').forEach(function(c){c.checked=v.cars!=='*'&&v.cars.indexOf(c.value)>=0;});}
 document.getElementById('rpOffBtn').style.display=v?'':'none';sync();msg(v?summary(v):'');M.classList.add('show');};
window.rpClose=function(){M.classList.remove('show');};
window.rpSave=async function(){
 if(!ok()){msg(ios()?'Add this page to your Home Screen first (see above).':'This browser cannot show alerts. Try Chrome.',true);return;}
 var cars='*';if(mode()==='some'){cars=[].map.call(document.querySelectorAll('#rpCars input:checked'),function(c){return c.value;});if(!cars.length){msg('Choose at least one car.',true);return;}}
 var tp=[];if(mode()!=='none')tp.push('cars');if(document.getElementById('rpEvent').checked)tp.push('event');
 if(!tp.length){msg('Choose race updates, car times, or both.',true);return;}
 var V={cars:cars,topics:tp};
 msg('Turning on…');
 if(NAT){try{var tk=await NAT.getPushToken();var ra=await post('app_sub',{token:tk,platform:NAT.platform,event_id:EID,cars:cars,topics:tp});if(!ra.ok)throw new Error('server');
   save(V);bell();msg('Done. '+summary(V));document.getElementById('rpOffBtn').style.display='';}
  catch(e){msg(e&&e.message==='denied'?'Notifications are off for Rally Hub. Turn them on in your phone Settings › Rally Hub.':'Could not turn on alerts. Check your connection and try again.',true);}
  return;}
 try{if(await Notification.requestPermission()!=='granted'){msg('Notifications are blocked for this site. Allow them in your browser settings.',true);return;}
  var s=await subscription(true);var r=await post('sub',{sub:s.toJSON(),event_id:EID,cars:cars,topics:tp});
  if(!r.ok)throw new Error('server');save(V);bell();msg('Done. '+summary(V));
  document.getElementById('rpOffBtn').style.display='';
 }catch(e){msg(e.message==='nokey'?'Alerts are not set up on the server yet.':'Could not turn on alerts. Check your connection and try again.',true);}
};
window.rpOff=async function(){if(NAT){try{await post('app_unsub',{token:await NAT.getPushToken(),event_id:EID});}catch(e){}save(null);bell();msg('Alerts are off.');document.getElementById('rpOffBtn').style.display='none';return;}try{var s=ok()?await subscription(false):null;if(s)await post('unsub',{sub:s.toJSON(),event_id:EID});}catch(e){}save(null);bell();msg('Alerts are off.');document.getElementById('rpOffBtn').style.display='none';};
bell();
// keep the server's copy fresh (browsers can renew the subscription)
if(NAT&&st())NAT.getPushToken().then(function(t){post('app_sub',{token:t,platform:NAT.platform,event_id:EID,cars:st().cars,topics:topics(st())});}).catch(function(){});
else if(ok()&&st()&&Notification.permission==='granted')subscription(false).then(function(s){if(s)post('sub',{sub:s.toJSON(),event_id:EID,cars:st().cars,topics:topics(st())});}).catch(function(){});
})();
</script>
<script>
// Shown inside the fan site (iframe): tell it how tall the page is, so it shows it whole.
(function(){
  if(window.parent===window)return;
  var last=0;
  function h(){var b=0;for(var c=document.body.children,i=0;i<c.length;i++){var el=c[i],cs=getComputedStyle(el);if(cs.position==='fixed'||cs.display==='none')continue;var r=el.getBoundingClientRect();if(r.bottom>b)b=r.bottom;}
    b=Math.ceil(b+window.scrollY+64);if(Math.abs(b-last)>4){last=b;try{parent.postMessage({rhResultsHeight:b},'*');}catch(e){}}}
  window.addEventListener('load',h);setInterval(h,1500);if(window.ResizeObserver)new ResizeObserver(h).observe(document.body);h();
})();
// ?alerts=1 (the fan site's Alerts tab): open the alerts panel straight away
if(/[?&]alerts=1/.test(location.search)&&window.rpOpen)setTimeout(window.rpOpen,300);
</script>
</body></html>
