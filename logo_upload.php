<?php
require_once 'config/database.php';
$msg='';$uploadDir=__DIR__.'/uploads/logos/';
if(!is_dir($uploadDir))mkdir($uploadDir,0755,true);
if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_FILES['logo'])){
    $slug=preg_replace('/[^a-z0-9-]/','',strtolower(trim($_POST['slug']??'')));
    if(!$slug){$msg='<p style="color:red">Enter a brand slug.</p>';}
    else{
        $ext=strtolower(pathinfo($_FILES['logo']['name'],PATHINFO_EXTENSION));
        if(!in_array($ext,['png','jpg','jpeg','webp','svg'])){$msg='<p style="color:red">PNG/JPG/SVG only.</p>';}
        elseif($_FILES['logo']['size']>500000){$msg='<p style="color:red">Max 500KB.</p>';}
        else{$dest=$uploadDir.$slug.'.png';move_uploaded_file($_FILES['logo']['tmp_name'],$dest);$msg='<p style="color:green">Saved as '.$slug.'.png ✅</p>';}
    }
}
$logos=glob($uploadDir.'*.{png,jpg,jpeg,webp,svg}',GLOB_BRACE);
?><!DOCTYPE html><html><head><meta charset=UTF-8><title>Car Logos — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;900&family=Barlow:wght@400;600&display=swap" rel=stylesheet>
<style>*{box-sizing:border-box;margin:0;padding:0}body{font-family:Barlow,sans-serif;background:#f4f4f4;font-size:14px}.top{background:#003087;color:#fff;padding:14px 20px}.top h1{font-family:"Barlow Condensed",sans-serif;font-size:1.3rem;font-weight:900}.wrap{max-width:800px;margin:24px auto;padding:0 16px}.card{background:#fff;border:1px solid #ddd;border-radius:6px;padding:20px;margin-bottom:20px}h2{font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:1rem;text-transform:uppercase;color:#003087;margin-bottom:12px}label{display:block;font-weight:600;font-size:.82rem;margin-bottom:4px}input{width:100%;padding:7px 10px;border:1px solid #ccc;border-radius:4px;font-family:Barlow,sans-serif;font-size:.85rem;margin-bottom:10px}button{background:#003087;color:#fff;border:none;padding:8px 20px;border-radius:4px;font-family:"Barlow Condensed",sans-serif;font-weight:800;cursor:pointer}.logos{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:10px}.logo-item{border:1px solid #e5e7eb;border-radius:4px;padding:10px;text-align:center;background:#fafafa}.logo-item img{max-height:36px;max-width:86px;object-fit:contain;margin-bottom:4px}.logo-item .n{font-size:.7rem;color:#555}</style></head>
<body><div class=top><h1>🏷️ Car Logo Manager &nbsp;<a href="results_public.php" style="color:#cce;font-size:.8rem">← Results</a></h1></div>
<div class=wrap><?=$msg?>
<div class=card><h2>Upload Logo</h2>
<form method=post enctype=multipart/form-data>
<label>Brand slug (e.g. subaru, toyota, vw, mitsubishi)</label><input type=text name=slug placeholder="subaru" required>
<label>Image (PNG preferred, transparent background, max 500 KB)</label><input type=file name=logo accept=".png,.jpg,.jpeg,.webp,.svg" required>
<button type=submit>Upload</button></form></div>
<?php if($logos):?><div class=card><h2>Uploaded (<?=count($logos)?>)</h2><div class=logos>
<?php foreach($logos as $lp):$bn=basename($lp);?><div class=logo-item><img src="uploads/logos/<?=htmlspecialchars($bn)?>"><div class=n><?=htmlspecialchars(pathinfo($bn,PATHINFO_FILENAME))?></div></div><?php endforeach;?>
</div></div><?php endif;?>
<div class=card><h2>Built-in Brands (no upload needed)</h2>
<p style="font-size:.82rem;color:#555;line-height:1.8">Subaru · Toyota · Mitsubishi · VW/Volkswagen · Ford · Hyundai · Skoda · Peugeot · Suzuki · Honda · Nissan</p></div>
</div></body></html>
