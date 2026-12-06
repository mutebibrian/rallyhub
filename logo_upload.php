<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) {
    header('Location: login.php?redirect=logo_upload.php'); exit;
}
require_once 'config/database.php';
$msg='';$uploadDir=__DIR__.'/uploads/logos/';
if(!is_dir($uploadDir))mkdir($uploadDir,0755,true);
if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_FILES['logo'])){
    $slug=preg_replace('/[^a-z0-9-]/','',strtolower(trim($_POST['slug']??'')));
    if(!$slug){$msg='<div class=msg-err>Enter a brand slug.</div>';}
    else{
        $ext=strtolower(pathinfo($_FILES['logo']['name'],PATHINFO_EXTENSION));
        if(!in_array($ext,['png','jpg','jpeg','webp','svg'])){$msg='<div class=msg-err>PNG/JPG/SVG only.</div>';}
        elseif($_FILES['logo']['size']>500000){$msg='<div class=msg-err>Max 500KB.</div>';}
        else{$dest=$uploadDir.$slug.'.png';move_uploaded_file($_FILES['logo']['tmp_name'],$dest);$msg='<div class=msg-ok>Saved as '.$slug.'.png ✅</div>';}
    }
}
$logos=glob($uploadDir.'*.{png,jpg,jpeg,webp,svg}',GLOB_BRACE);
?><!DOCTYPE html><html><head><meta charset=UTF-8><title>Car Logos — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;900&family=Barlow:wght@400;600&display=swap" rel=stylesheet>
<style>*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Barlow,sans-serif;background:#F0EDE6;color:#1A1D23;font-size:14px}
.wrap{max-width:800px;margin:24px auto;padding:0 16px}
.page-title{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;letter-spacing:.04em;color:#111318;margin-bottom:18px}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
h2{font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:1rem;letter-spacing:.06em;text-transform:uppercase;color:#D9831E;margin-bottom:12px}
label{display:block;font-family:"Barlow Condensed",sans-serif;font-weight:700;letter-spacing:.05em;text-transform:uppercase;font-size:.78rem;color:#6B7280;margin-bottom:4px}
input{width:100%;padding:9px 12px;border:1px solid rgba(0,0,0,.15);border-radius:8px;font-family:Barlow,sans-serif;font-size:.9rem;margin-bottom:12px;background:#fff}
input:focus{outline:none;border-color:#D9831E;box-shadow:0 0 0 3px #FEF3E2}
button{background:#D9831E;color:#fff;border:none;padding:10px 22px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:800;letter-spacing:.05em;text-transform:uppercase;cursor:pointer}
button:hover{background:#b8691a}
.logos{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:10px}
.logo-item{border:1px solid rgba(0,0,0,.08);border-radius:8px;padding:10px;text-align:center;background:#F7F4EF}
.logo-item img{max-height:36px;max-width:86px;object-fit:contain;margin-bottom:4px}
.logo-item .n{font-size:.75rem;color:#4B5563}
.msg-ok{background:#E8F5EE;color:#14683D;border:1px solid #b7e2c8;padding:10px 14px;border-radius:8px;margin-bottom:16px}
.msg-err{background:#FDECEA;color:#A61B2E;border:1px solid #f5c2c0;padding:10px 14px;border-radius:8px;margin-bottom:16px}
</style></head>
<body><?php $rh_title = 'Car Logos'; include __DIR__ . '/rh_topbar.php'; ?>
<div class=wrap><div class=page-title>Car Logo Manager</div><?=$msg?>
<div class=card><h2>Upload Logo</h2>
<form method=post enctype=multipart/form-data>
<label>Brand slug (e.g. subaru, toyota, vw, mitsubishi)</label><input type=text name=slug placeholder="subaru" required>
<label>Image (PNG preferred, transparent background, max 500 KB)</label><input type=file name=logo accept=".png,.jpg,.jpeg,.webp,.svg" required>
<button type=submit>Upload</button></form></div>
<?php if($logos):?><div class=card><h2>Uploaded (<?=count($logos)?>)</h2><div class=logos>
<?php foreach($logos as $lp):$bn=basename($lp);?><div class=logo-item><img src="uploads/logos/<?=htmlspecialchars($bn)?>"><div class=n><?=htmlspecialchars(pathinfo($bn,PATHINFO_FILENAME))?></div></div><?php endforeach;?>
</div></div><?php endif;?>
<div class=card><h2>Built-in Brands (no upload needed)</h2>
<p style="font-size:.88rem;color:#4B5563;line-height:1.8">Subaru · Toyota · Mitsubishi · VW/Volkswagen · Ford · Hyundai · Skoda · Peugeot · Suzuki · Honda · Nissan</p></div>
</div></body></html>
