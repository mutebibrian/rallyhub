<?php
require_once 'config/database.php';
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=$_POST['action']??'';
    if($action==='update_driver'){
        $did=intval($_POST['device_id']);
        $pdo->prepare("UPDATE devices SET co_driver=?,class=?,car_model=?,nationality=? WHERE id=?")
            ->execute([$_POST['co_driver'],$_POST['class'],$_POST['car_model'],$_POST['nationality'],$did]);
        $msg='Driver updated!';
    }
    if($action==='save_time'){
        $eid=intval($_POST['event_id']);$sid=intval($_POST['section_id']);$did=intval($_POST['device_id']);
        $total=intval($_POST['minutes']??0)*60+floatval($_POST['seconds']??0);
        $pen=intval($_POST['penalty']??0);$status=$_POST['status']??'classified';
        $pdo->prepare("INSERT INTO results_manual (event_id,section_id,device_id,time_seconds,penalty_seconds,status,entered_by) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE time_seconds=VALUES(time_seconds),penalty_seconds=VALUES(penalty_seconds),status=VALUES(status),entered_by=VALUES(entered_by)")
            ->execute([$eid,$sid,$did,$total,$pen,$status,$_SESSION['name']??'admin']);
        $msg='Time saved!';
    }
    if($action==='save_branding'){
        $eid=intval($_POST['event_id']);
        $pdo->prepare("INSERT INTO rally_branding (event_id,championship_name,venue,date_range,primary_color,secondary_color) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE championship_name=VALUES(championship_name),venue=VALUES(venue),date_range=VALUES(date_range),primary_color=VALUES(primary_color),secondary_color=VALUES(secondary_color)")
            ->execute([$eid,$_POST['championship_name'],$_POST['venue'],$_POST['date_range'],$_POST['primary_color'],$_POST['secondary_color']]);
        $msg='Branding saved!';
    }
    if($action==='upload_champ_logo'&&!empty($_FILES['champ_logo']['tmp_name'])){
        $eid2=intval($_POST['event_id']);
        $ext2=pathinfo($_FILES['champ_logo']['name'],PATHINFO_EXTENSION);
        $fname2='champ_logo_'.$eid2.'.'.$ext2;
        if(!is_dir(__DIR__.'/uploads'))mkdir(__DIR__.'/uploads',0755,true);
        if(!is_dir(__DIR__.'/uploads/logos'))mkdir(__DIR__.'/uploads/logos',0755,true);
        move_uploaded_file($_FILES['champ_logo']['tmp_name'],'/var/www/html/uploads/'.$fname2);
        $pdo->prepare("INSERT INTO rally_branding (event_id,championship_logo_path) VALUES (?,?) ON DUPLICATE KEY UPDATE championship_logo_path=VALUES(championship_logo_path)")->execute([$eid2,$fname2]);
        $msg='Championship logo uploaded!';
    }
    if($action==='upload_logo'&&!empty($_FILES['logo']['tmp_name'])){
        $eid=intval($_POST['event_id']);
        $ext=pathinfo($_FILES['logo']['name'],PATHINFO_EXTENSION);
        $fname='rally_logo_'.$eid.'.'.$ext;
        if(!is_dir(__DIR__.'/uploads'))mkdir(__DIR__.'/uploads',0755,true);
        if(!is_dir(__DIR__.'/uploads/logos'))mkdir(__DIR__.'/uploads/logos',0755,true);
        move_uploaded_file($_FILES['logo']['tmp_name'],'/var/www/html/uploads/'.$fname);
        $pdo->prepare("INSERT INTO rally_branding (event_id,logo_path) VALUES (?,?) ON DUPLICATE KEY UPDATE logo_path=VALUES(logo_path)")->execute([$eid,$fname]);
        $msg='Logo uploaded!';
    }
}
$events=$pdo->query("SELECT id,event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eid=intval($_GET['event_id']??($events[0]['id']??0));
$sections=$pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? ORDER BY day_number,section_code");
$sections->execute([$eid]);$sections=$sections->fetchAll();
$devices=$pdo->query("SELECT * FROM devices WHERE status='active' ORDER BY car_number")->fetchAll();
$brand=$pdo->prepare("SELECT * FROM rally_branding WHERE event_id=?");
$brand->execute([$eid]);$brand=$brand->fetch();
$existing=[];
if($sections){$sids=array_column($sections,'id');$in=implode(',',array_fill(0,count($sids),'?'));
$res=$pdo->prepare("SELECT * FROM results_manual WHERE event_id=? AND section_id IN ($in)");
$res->execute(array_merge([$eid],$sids));
foreach($res->fetchAll() as $r)$existing[$r['section_id']][$r['device_id']]=$r;}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Results Entry — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
:root{--amber:#D9831E;--green:#1E9E5A;--red:#D7263D;--blue:#1565C0;--bg:#F0EDE6;--surface:#fff;--dark:#111318;--mist:#6B7280;--border:rgba(0,0,0,0.08);}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);font-family:Barlow,sans-serif;color:var(--dark);}
.topbar{background:var(--dark);display:flex;align-items:center;padding:0 20px;height:52px;gap:16px;}
.brand{font-family:"Barlow Condensed",sans-serif;font-size:1.1rem;font-weight:900;color:#fff;text-decoration:none;text-transform:uppercase;}
.brand i{color:var(--amber);}
.tnav a{color:rgba(255,255,255,0.5);text-decoration:none;padding:0 10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.78rem;text-transform:uppercase;}
.tnav a:hover{color:#fff;}
.main{max-width:1200px;margin:0 auto;padding:20px;}
.card{background:var(--surface);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 2px 8px rgba(0,0,0,0.06);}
.card-title{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.95rem;color:var(--dark);margin-bottom:14px;}
.card-title i{color:var(--amber);margin-right:6px;}
.form-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:12px;}
.fg label{display:block;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;color:var(--mist);margin-bottom:4px;}
.fg input,.fg select{width:100%;border:1px solid var(--border);border-radius:6px;padding:7px 10px;font-family:Barlow,sans-serif;font-size:0.88rem;background:#fafaf8;}
.btn{padding:8px 16px;border-radius:6px;border:none;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;cursor:pointer;font-size:0.82rem;}
.btn-amber{background:var(--amber);color:#fff;}
.btn-green{background:var(--green);color:#fff;}
.btn-blue{background:var(--blue);color:#fff;}
.msg{background:#e8f5ee;border:1px solid #1E9E5A;color:#1E9E5A;padding:10px 16px;border-radius:8px;margin-bottom:16px;font-weight:600;font-size:0.9rem;}
.ev-sel{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap;}
.ev-sel select{border:1px solid var(--border);border-radius:6px;padding:7px 12px;font-family:Barlow,sans-serif;font-size:0.88rem;}
.dtable{width:100%;border-collapse:collapse;}
.dtable th{background:#f7f4ef;padding:8px 10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;color:var(--mist);text-align:left;border-bottom:2px solid var(--border);}
.dtable td{padding:7px 10px;border-bottom:1px solid var(--border);font-size:0.83rem;vertical-align:middle;}
.sec-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;margin-bottom:16px;box-shadow:0 1px 4px rgba(0,0,0,0.05);}
.sec-hdr{background:var(--dark);color:#fff;padding:9px 16px;display:flex;align-items:center;justify-content:space-between;}
.sec-code{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;color:var(--amber);margin-right:8px;}
.sec-name{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.88rem;}
.ti{display:flex;align-items:center;gap:4px;}
.ti input{width:55px;text-align:center;border:1px solid var(--border);border-radius:5px;padding:5px;font-size:0.85rem;}
.saved{font-family:"Barlow Condensed",sans-serif;font-weight:800;color:var(--green);font-size:0.95rem;margin-left:6px;}
.cls-sel{width:85px;font-size:0.8rem;}
.nat-sel{width:55px;font-size:0.8rem;}
</style>
</head>
<body>
<nav class="topbar">
<a class="brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
<div class="tnav">
<a href="index.php">Dashboard</a>
<a href="results_entry.php">Results Entry</a>
<a href="results_public.php?event_id=<?=$eid?>" target="_blank">Public View</a>
</div>
</nav>
<div class="main">
<?php if(!empty($msg)):?><div class="msg"><i class="fas fa-check-circle"></i> <?=$msg?></div><?php endif;?>
<div class="ev-sel">
<form method="GET" style="display:flex;align-items:center;gap:8px">
<span style="font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:0.78rem;text-transform:uppercase;color:var(--mist)">Event:</span>
<select name="event_id" onchange="this.form.submit()">
<?php foreach($events as $ev):?>
<option value="<?=$ev['id']?>" <?=$ev['id']==$eid?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option>
<?php endforeach;?>
</select>
</form>
<a href="results_public.php?event_id=<?=$eid?>" class="btn btn-blue" target="_blank"><i class="fas fa-eye"></i> View Public Results</a>
</div>

<div class="card">
<div class="card-title"><i class="fas fa-palette"></i>Rally Branding</div>
<form method="POST" enctype="multipart/form-data">
<input type="hidden" name="action" value="save_branding">
<input type="hidden" name="event_id" value="<?=$eid?>">
<div class="form-row">
<div class="fg"><label>Championship Name</label><input type="text" name="championship_name" value="<?=htmlspecialchars($brand['championship_name']??'Uganda National Rally Championship')?>"></div>
<div class="fg"><label>Venue</label><input type="text" name="venue" value="<?=htmlspecialchars($brand['venue']??'')?>"></div>
<div class="fg"><label>Date Range</label><input type="text" name="date_range" value="<?=htmlspecialchars($brand['date_range']??'')?>"></div>
<div class="fg"><label>Primary Colour</label><input type="color" name="primary_color" value="<?=$brand['primary_color']??'#D9831E'?>"></div>
<div class="fg"><label>Secondary Colour</label><input type="color" name="secondary_color" value="<?=$brand['secondary_color']??'#1565C0'?>"></div>
</div>
<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
<button type="submit" class="btn btn-amber">Save Branding</button>
</div>
</form>
<hr style="margin:14px 0;border:none;border-top:1px solid var(--border)">
<form method="POST" enctype="multipart/form-data" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
<input type="hidden" name="action" value="upload_logo">
<input type="hidden" name="event_id" value="<?=$eid?>">
<div class="fg" style="margin:0"><label>Upload Rally Logo</label><input type="file" name="logo" accept="image/*"></div>
<?php if(!empty($brand['logo_path'])&&file_exists(__DIR__.'/uploads/'.$brand['logo_path'])):?>
<img src="uploads/<?=htmlspecialchars($brand['logo_path'])?>" style="height:44px;border-radius:6px;margin-top:14px">
<?php endif;?>
cat > /var/www/html/results_entry.php << 'ENDOFFILE'
<?php
require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=$_POST['action']??'';
    if($action==='update_driver'){
        $did=intval($_POST['device_id']);
        $pdo->prepare("UPDATE devices SET co_driver=?,class=?,car_model=?,nationality=? WHERE id=?")
            ->execute([$_POST['co_driver'],$_POST['class'],$_POST['car_model'],$_POST['nationality'],$did]);
        $msg='Driver updated!';
    }
    if($action==='save_time'){
        $eid=intval($_POST['event_id']);$sid=intval($_POST['section_id']);$did=intval($_POST['device_id']);
        $total=intval($_POST['minutes']??0)*60+floatval($_POST['seconds']??0);
        $pen=intval($_POST['penalty']??0);$status=$_POST['status']??'classified';
        $pdo->prepare("INSERT INTO results_manual (event_id,section_id,device_id,time_seconds,penalty_seconds,status,entered_by) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE time_seconds=VALUES(time_seconds),penalty_seconds=VALUES(penalty_seconds),status=VALUES(status),entered_by=VALUES(entered_by)")
            ->execute([$eid,$sid,$did,$total,$pen,$status,$_SESSION['name']??'admin']);
        $msg='Time saved!';
    }
    if($action==='save_branding'){
        $eid=intval($_POST['event_id']);
        $pdo->prepare("INSERT INTO rally_branding (event_id,championship_name,venue,date_range,primary_color,secondary_color) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE championship_name=VALUES(championship_name),venue=VALUES(venue),date_range=VALUES(date_range),primary_color=VALUES(primary_color),secondary_color=VALUES(secondary_color)")
            ->execute([$eid,$_POST['championship_name'],$_POST['venue'],$_POST['date_range'],$_POST['primary_color'],$_POST['secondary_color']]);
        $msg='Branding saved!';
    }
    if($action==='upload_logo'&&!empty($_FILES['logo']['tmp_name'])){
        $eid=intval($_POST['event_id']);
        $ext=pathinfo($_FILES['logo']['name'],PATHINFO_EXTENSION);
        $fname='rally_logo_'.$eid.'.'.$ext;
        if(!is_dir(__DIR__.'/uploads'))mkdir(__DIR__.'/uploads',0755,true);
        if(!is_dir(__DIR__.'/uploads/logos'))mkdir(__DIR__.'/uploads/logos',0755,true);
        move_uploaded_file($_FILES['logo']['tmp_name'],'/var/www/html/uploads/'.$fname);
        $pdo->prepare("INSERT INTO rally_branding (event_id,logo_path) VALUES (?,?) ON DUPLICATE KEY UPDATE logo_path=VALUES(logo_path)")->execute([$eid,$fname]);
        $msg='Logo uploaded!';
    }
}
$events=$pdo->query("SELECT id,event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eid=intval($_GET['event_id']??($events[0]['id']??0));
$sections=$pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? ORDER BY day_number,section_code");
$sections->execute([$eid]);$sections=$sections->fetchAll();
$devices=$pdo->query("SELECT * FROM devices WHERE status='active' ORDER BY car_number")->fetchAll();
$brand=$pdo->prepare("SELECT * FROM rally_branding WHERE event_id=?");
$brand->execute([$eid]);$brand=$brand->fetch();
$existing=[];
if($sections){$sids=array_column($sections,'id');$in=implode(',',array_fill(0,count($sids),'?'));
$res=$pdo->prepare("SELECT * FROM results_manual WHERE event_id=? AND section_id IN ($in)");
$res->execute(array_merge([$eid],$sids));
foreach($res->fetchAll() as $r)$existing[$r['section_id']][$r['device_id']]=$r;}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Results Entry — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
:root{--amber:#D9831E;--green:#1E9E5A;--red:#D7263D;--blue:#1565C0;--bg:#F0EDE6;--surface:#fff;--dark:#111318;--mist:#6B7280;--border:rgba(0,0,0,0.08);}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);font-family:Barlow,sans-serif;color:var(--dark);}
.topbar{background:var(--dark);display:flex;align-items:center;padding:0 20px;height:52px;gap:16px;}
.brand{font-family:"Barlow Condensed",sans-serif;font-size:1.1rem;font-weight:900;color:#fff;text-decoration:none;text-transform:uppercase;}
.brand i{color:var(--amber);}
.tnav a{color:rgba(255,255,255,0.5);text-decoration:none;padding:0 10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.78rem;text-transform:uppercase;}
.tnav a:hover{color:#fff;}
.main{max-width:1200px;margin:0 auto;padding:20px;}
.card{background:var(--surface);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 2px 8px rgba(0,0,0,0.06);}
.card-title{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.95rem;color:var(--dark);margin-bottom:14px;}
.card-title i{color:var(--amber);margin-right:6px;}
.form-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:12px;}
.fg label{display:block;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;color:var(--mist);margin-bottom:4px;}
.fg input,.fg select{width:100%;border:1px solid var(--border);border-radius:6px;padding:7px 10px;font-family:Barlow,sans-serif;font-size:0.88rem;background:#fafaf8;}
.btn{padding:8px 16px;border-radius:6px;border:none;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;cursor:pointer;font-size:0.82rem;}
.btn-amber{background:var(--amber);color:#fff;}
.btn-green{background:var(--green);color:#fff;}
.btn-blue{background:var(--blue);color:#fff;}
.msg{background:#e8f5ee;border:1px solid #1E9E5A;color:#1E9E5A;padding:10px 16px;border-radius:8px;margin-bottom:16px;font-weight:600;font-size:0.9rem;}
.ev-sel{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap;}
.ev-sel select{border:1px solid var(--border);border-radius:6px;padding:7px 12px;font-family:Barlow,sans-serif;font-size:0.88rem;}
.dtable{width:100%;border-collapse:collapse;}
.dtable th{background:#f7f4ef;padding:8px 10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;color:var(--mist);text-align:left;border-bottom:2px solid var(--border);}
.dtable td{padding:7px 10px;border-bottom:1px solid var(--border);font-size:0.83rem;vertical-align:middle;}
.sec-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;margin-bottom:16px;box-shadow:0 1px 4px rgba(0,0,0,0.05);}
.sec-hdr{background:var(--dark);color:#fff;padding:9px 16px;display:flex;align-items:center;justify-content:space-between;}
.sec-code{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;color:var(--amber);margin-right:8px;}
.sec-name{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.88rem;}
.ti{display:flex;align-items:center;gap:4px;}
.ti input{width:55px;text-align:center;border:1px solid var(--border);border-radius:5px;padding:5px;font-size:0.85rem;}
.saved{font-family:"Barlow Condensed",sans-serif;font-weight:800;color:var(--green);font-size:0.95rem;margin-left:6px;}
.cls-sel{width:85px;font-size:0.8rem;}
.nat-sel{width:55px;font-size:0.8rem;}
</style>
</head>
<body>
<nav class="topbar">
<a class="brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
<div class="tnav">
<a href="index.php">Dashboard</a>
<a href="results_entry.php">Results Entry</a>
<a href="results_public.php?event_id=<?=$eid?>" target="_blank">Public View</a>
</div>
</nav>
<div class="main">
<?php if(!empty($msg)):?><div class="msg"><i class="fas fa-check-circle"></i> <?=$msg?></div><?php endif;?>
<div class="ev-sel">
<form method="GET" style="display:flex;align-items:center;gap:8px">
<span style="font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:0.78rem;text-transform:uppercase;color:var(--mist)">Event:</span>
<select name="event_id" onchange="this.form.submit()">
<?php foreach($events as $ev):?>
<option value="<?=$ev['id']?>" <?=$ev['id']==$eid?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option>
<?php endforeach;?>
</select>
</form>
<a href="results_public.php?event_id=<?=$eid?>" class="btn btn-blue" target="_blank"><i class="fas fa-eye"></i> View Public Results</a>
</div>

<div class="card">
<div class="card-title"><i class="fas fa-palette"></i>Rally Branding</div>
<form method="POST" enctype="multipart/form-data">
<input type="hidden" name="action" value="save_branding">
<input type="hidden" name="event_id" value="<?=$eid?>">
<div class="form-row">
<div class="fg"><label>Championship Name</label><input type="text" name="championship_name" value="<?=htmlspecialchars($brand['championship_name']??'Uganda National Rally Championship')?>"></div>
<div class="fg"><label>Venue</label><input type="text" name="venue" value="<?=htmlspecialchars($brand['venue']??'')?>"></div>
<div class="fg"><label>Date Range</label><input type="text" name="date_range" value="<?=htmlspecialchars($brand['date_range']??'')?>"></div>
<div class="fg"><label>Primary Colour</label><input type="color" name="primary_color" value="<?=$brand['primary_color']??'#D9831E'?>"></div>
<div class="fg"><label>Secondary Colour</label><input type="color" name="secondary_color" value="<?=$brand['secondary_color']??'#1565C0'?>"></div>
</div>
<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
<button type="submit" class="btn btn-amber">Save Branding</button>
</div>
</form>
<hr style="margin:14px 0;border:none;border-top:1px solid var(--border)">
<form method="POST" enctype="multipart/form-data" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
<input type="hidden" name="action" value="upload_logo">
<input type="hidden" name="event_id" value="<?=$eid?>">
<div class="fg" style="margin:0"><label>Upload Rally Logo</label><input type="file" name="logo" accept="image/*"></div>
<?php if(!empty($brand['logo_path'])&&file_exists(__DIR__.'/uploads/'.$brand['logo_path'])):?>
<img src="uploads/<?=htmlspecialchars($brand['logo_path'])?>" style="height:44px;border-radius:6px;margin-top:14px">
<?php endif;?>
<button type="submit" class="btn btn-green" style="margin-top:14px">Upload</button>
</form>
<hr style="margin:14px 0;border:none;border-top:1px solid var(--border)">
<form method="POST" enctype="multipart/form-data" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
<input type="hidden" name="action" value="upload_champ_logo">
<input type="hidden" name="event_id" value="<?=$eid?>">
<div class="fg" style="margin:0"><label>Championship Badge (right logo)</label><input type="file" name="champ_logo" accept="image/*"></div>
<?php if(!empty($brand['championship_logo_path'])&&file_exists(__DIR__.'/uploads/'.$brand['championship_logo_path'])):?>
<img src="uploads/<?=htmlspecialchars($brand['championship_logo_path'])?>" style="height:44px;border-radius:6px;margin-top:14px">
<?php endif;?>
<button type="submit" class="btn btn-blue" style="margin-top:14px">Upload Badge</button>
</form>
</div>

<div class="card">
<div class="card-title"><i class="fas fa-users"></i>Driver Classes &amp; Info</div>
<div style="overflow-x:auto">
<table class="dtable">
<thead><tr><th>#</th><th>Driver</th><th>Co-Driver</th><th>Class</th><th>Car Model</th><th>Nationality</th><th></th></tr></thead>
<tbody>
<?php foreach($devices as $d):?>
<tr>
<form method="POST">
<input type="hidden" name="action" value="update_driver">
<input type="hidden" name="device_id" value="<?=$d['id']?>">
<td><strong><?=htmlspecialchars($d['car_number'])?></strong></td>
<td><?=htmlspecialchars($d['driver_name'])?></td>
<td><input type="text" name="co_driver" value="<?=htmlspecialchars($d['co_driver']??'')?>" style="width:140px"></td>
<td><select name="class" class="cls-sel">
<?php foreach(['RC2','RC3','RC4','NRC','NRC2','NRC3','National','Rally2'] as $c):?>
<option value="<?=$c?>" <?=($d['class']??'NRC')===$c?'selected':''?>><?=$c?></option>
<?php endforeach;?>
</select></td>
<td><input type="text" name="car_model" value="<?=htmlspecialchars($d['car_model']??$d['vehicle_name']??'')?>" style="width:160px"></td>
<td><input type="text" name="nationality" value="<?=htmlspecialchars($d['nationality']??'UG')?>" class="nat-sel" maxlength="3"></td>
<td><button type="submit" class="btn btn-amber" style="padding:4px 10px;font-size:0.72rem">Save</button></td>
</form>
</tr>
<?php endforeach;?>
</tbody>
</table>
</div>
</div>

<div class="card-title" style="font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.05rem;text-transform:uppercase;margin-bottom:12px">
<i class="fas fa-stopwatch" style="color:var(--amber)"></i> Stage Time Entry
</div>
<?php foreach($sections as $sec):?>
<div class="sec-card">
<div class="sec-hdr">
<div><span class="sec-code"><?=htmlspecialchars($sec['section_code']??'SS')?></span><span class="sec-name"><?=htmlspecialchars($sec['section_name'])?></span></div>
<div style="font-size:0.78rem;opacity:0.6">Day <?=$sec['day_number']??1?> &middot; <?=number_format($sec['distance_km'],2)?>km</div>
</div>
<div style="overflow-x:auto">
<table class="dtable">
<thead><tr><th>#</th><th>Driver</th><th>Class</th><th>Time (MM : SS.s)</th><th>Penalty (s)</th><th>Status</th><th>Save</th></tr></thead>
<tbody>
<?php foreach($devices as $d):
$r=$existing[$sec['id']][$d['id']]??null;
$sm=$r?floor($r['time_seconds']/60):0;
$ss=$r?fmod($r['time_seconds'],60):0;
?>
<tr>
<form method="POST">
<input type="hidden" name="action" value="save_time">
<input type="hidden" name="event_id" value="<?=$eid?>">
<input type="hidden" name="section_id" value="<?=$sec['id']?>">
<input type="hidden" name="device_id" value="<?=$d['id']?>">
<td><strong>#<?=htmlspecialchars($d['car_number'])?></strong></td>
<td style="font-size:0.82rem"><?=htmlspecialchars($d['driver_name'])?></td>
<td><span style="background:#e8f5ee;color:#1E9E5A;border-radius:3px;padding:2px 6px;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.7rem"><?=htmlspecialchars($d['class']??'NRC')?></span></td>
<td>
<div class="ti">
<input type="number" name="minutes" value="<?=$sm?>" min="0" max="99" placeholder="MM">
<span style="font-weight:700;color:var(--mist)">:</span>
<input type="number" name="seconds" value="<?=number_format($ss,1)?>" min="0" max="59.9" step="0.1" placeholder="SS.s">
<?php if($r):?><span class="saved"><?=floor($r['time_seconds']/60).':'.str_pad(number_format(fmod($r['time_seconds'],60),1),4,'0',STR_PAD_LEFT)?></span><?php endif;?>
</div>
</td>
<td><input type="number" name="penalty" value="<?=$r['penalty_seconds']??0?>" min="0" style="width:55px;text-align:center;border:1px solid var(--border);border-radius:5px;padding:5px"></td>
<td><select name="status" style="font-size:0.8rem;border:1px solid var(--border);border-radius:5px;padding:5px">
<option value="classified" <?=($r['status']??'classified')==='classified'?'selected':''?>>Classified</option>
<option value="dnf" <?=($r['status']??'')==='dnf'?'selected':''?>>DNF</option>
<option value="dns" <?=($r['status']??'')==='dns'?'selected':''?>>DNS</option>
<option value="dsq" <?=($r['status']??'')==='dsq'?'selected':''?>>DSQ</option>
<option value="notional" <?=($r['status']??'')==='notional'?'selected':''?>>Notional</option>
</select></td>
<td><button type="submit" class="btn btn-green" style="padding:5px 12px"><i class="fas fa-save"></i></button></td>
</form>
</tr>
<?php endforeach;?>
</tbody>
</table>
</div>
</div>
<?php endforeach;?>
</div>
</body>
</html>
