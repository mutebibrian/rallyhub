<?php
/**
 * Marshal accounts for the marshal app (Rally Hub Live: start and finish marshals).
 *  - create one marshal, or many at once from a list of names
 *  - username and an easy-to-type password are made for you (or type your own)
 *  - the login is shown ONCE after it is made or reset (passwords are stored encrypted),
 *    with Copy, WhatsApp and Print buttons
 *  - reset a password, change start/finish, switch an account off or on, delete
 * Who can open it: admin / Clerk of the Course signed in, or the admin password.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/rh_secrets.php';
require_once __DIR__ . '/rh_passwords.php';
if (session_status() === PHP_SESSION_NONE) session_start();
$token = (string)rh_secret('admin_password');   // from config/secrets.php
$auth = ($_SESSION['rhl_admin'] ?? false)
     || (!empty($_SESSION['logged_in']) && in_array($_SESSION['role'] ?? '', ['admin', 'coc'], true));
$action = (string)($_POST['action'] ?? '');

if (!$auth && $action === 'login' && $token !== '' && hash_equals($token, (string)($_POST['token'] ?? ''))) {
    session_regenerate_id(true);
    $_SESSION['rhl_admin'] = true;
    header('Location: marshal_manage.php'); exit;
}
if (!$auth) {
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Marshal Logins — Rally Hub</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
body{font-family:'Barlow',system-ui,sans-serif;background:#F0EDE6;color:#1A1D23;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;box-sizing:border-box}
form{background:#fff;padding:32px;border-radius:14px;width:100%;max-width:340px;border:1px solid rgba(0,0,0,.08);box-shadow:0 10px 30px rgba(0,0,0,.08);text-align:center}
form img{height:56px;width:auto;margin-bottom:8px}
h2{margin:0 0 6px;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.06em;text-transform:uppercase}
p{margin:0 0 18px;color:#6B7280;font-size:.9rem}
input{width:100%;padding:11px;margin-bottom:15px;border:1px solid rgba(0,0,0,.15);border-radius:8px;box-sizing:border-box;font-size:1rem}
button{width:100%;padding:11px;background:#D9831E;color:#fff;border:none;border-radius:8px;cursor:pointer;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.06em;text-transform:uppercase;font-size:1rem}
</style></head><body>
<form method="post"><img src="uploads/rallyhublogo.png" alt="Rally Hub"><h2>Marshal Logins</h2>
<p>Sign in as admin or Clerk of the Course, or enter the admin password.</p>
<input type="hidden" name="action" value="login">
<input type="password" name="token" placeholder="Admin password" autofocus>
<button type="submit">Sign in</button>
<?php if ($action === 'login'): ?><p style="color:#D7263D;margin:12px 0 0">Wrong password.</p><?php endif; ?>
</form></body></html><?php exit; }

// ── Setup ────────────────────────────────────────────────────────────────────
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE IF NOT EXISTS rhl_marshal_users (
    id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, username VARCHAR(50) NOT NULL UNIQUE,
    password_md5 VARCHAR(255) NOT NULL, role ENUM('marshal','admin') DEFAULT 'marshal',
    checkpoint_type ENUM('start','flying_finish','admin') DEFAULT 'flying_finish',
    is_active TINYINT(1) DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
rh_pw_widen($pdo, 'rhl_marshal_users', 'password_md5');
$_SESSION['mm_csrf'] ??= bin2hex(random_bytes(16));
$csrf = $_SESSION['mm_csrf'];
$CP = ['start' => 'Start marshal', 'flying_finish' => 'Finish marshal'];

/** Easy to read out and type on a phone: word-word-1234 (no look-alike letters). */
function mm_password(): string {
    static $w = ['lion','zebra','eagle','rhino','kudu','hippo','crane','cobra','gecko','heron','impala','buffalo','falcon','jackal','mamba','otter',
                 'nile','lake','hill','road','dust','gravel','river','forest','stone','sun','rain','storm','cloud','wind','fire','delta',
                 'red','blue','green','gold','silver','orange','purple','black','fast','quick','brave','sharp','bold','calm','swift','proud',
                 'turbo','rally','gear','wheel','brake','clutch','piston','engine','tyre','pace','jump','drift','corner','apex','sprint','power'];
    return $w[random_int(0, count($w) - 1)] . '-' . $w[random_int(0, count($w) - 1)] . '-' . random_int(1000, 9999);
}
/** Username from the name: first name + first letter of the surname, lower case, unique. */
function mm_username(PDO $pdo, string $name, string $want = ''): string {
    $base = strtolower(preg_replace('/[^a-z0-9._]/i', '', $want));
    if ($base === '') {
        $parts = preg_split('/\s+/', trim($name)); $first = $parts[0] ?? 'marshal'; $last = count($parts) > 1 ? end($parts) : '';
        $base = strtolower(preg_replace('/[^a-z0-9]/i', '', $first) . preg_replace('/[^a-z0-9]/i', '', substr($last, 0, 1)));
    }
    $base = substr($base !== '' ? $base : 'marshal', 0, 40);
    $q = $pdo->prepare("SELECT COUNT(*) FROM rhl_marshal_users WHERE username = ?");
    for ($u = $base, $i = 2; ; $u = $base . $i++) { $q->execute([$u]); if (!$q->fetchColumn()) return $u; }
}
function mm_has_times(PDO $pdo, int $id): bool {
    foreach (['rhl_start_times', 'rhl_ff_times'] as $t) {
        try { $q = $pdo->prepare("SELECT 1 FROM `$t` WHERE marshal_id = ? LIMIT 1"); $q->execute([$id]); if ($q->fetchColumn()) return true; } catch (Throwable $e) {}
    }
    return false;
}

// ── Actions (POST, with a form key) — results shown once, then the page reloads clean ──
$msg = ''; $err = ''; $made = [];   // $made: logins to show now [name, username, password, cp, note]
if ($action !== '' && $action !== 'login') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { $err = 'The page had expired. Please try again.'; }
    else try {
        $id = (int)($_POST['id'] ?? 0);
        $cp = isset($CP[$_POST['cp'] ?? '']) ? $_POST['cp'] : 'flying_finish';
        if ($action === 'add' || $action === 'bulk') {
            $rows = [];
            if ($action === 'add') $rows[] = [trim((string)($_POST['name'] ?? '')), trim((string)($_POST['username'] ?? '')), trim((string)($_POST['password'] ?? ''))];
            else foreach (preg_split('/\r?\n/', (string)($_POST['names'] ?? '')) as $l) if (trim($l) !== '') $rows[] = [trim($l), '', ''];
            $ins = $pdo->prepare("INSERT INTO rhl_marshal_users (name, username, password_md5, role, checkpoint_type, is_active) VALUES (?, ?, ?, 'marshal', ?, 1)");
            foreach ($rows as [$name, $user, $pw]) {
                if ($name === '') { $err = 'Type the marshal\'s name.'; continue; }
                if ($pw !== '' && strlen($pw) < 8) { $err = "Password for $name: at least 8 characters (or leave it empty to make one)."; continue; }
                $pw = $pw !== '' ? $pw : mm_password();
                $user = mm_username($pdo, $name, $user);
                $ins->execute([mb_substr($name, 0, 100), $user, rh_pw_hash($pw), $cp]);
                $made[] = [$name, $user, $pw, $cp, 'New'];
            }
        } elseif ($action === 'reset' && $id) {
            $r = $pdo->prepare("SELECT * FROM rhl_marshal_users WHERE id = ?"); $r->execute([$id]); $r = $r->fetch(PDO::FETCH_ASSOC);
            if ($r) {
                $pw = mm_password();
                $pdo->prepare("UPDATE rhl_marshal_users SET password_md5 = ?, is_active = 1 WHERE id = ?")->execute([rh_pw_hash($pw), $id]);
                $made[] = [$r['name'], $r['username'], $pw, $r['checkpoint_type'], 'New password'];
            }
        } elseif ($action === 'toggle' && $id) {
            $pdo->prepare("UPDATE rhl_marshal_users SET is_active = 1 - is_active WHERE id = ? AND role <> 'admin'")->execute([$id]);
            $msg = 'Updated.';
        } elseif ($action === 'cp' && $id) {
            $pdo->prepare("UPDATE rhl_marshal_users SET checkpoint_type = ? WHERE id = ? AND role <> 'admin'")->execute([$cp, $id]);
            $msg = 'Updated. The marshal sees the change the next time they sign in.';
        } elseif ($action === 'delete' && $id) {
            if (mm_has_times($pdo, $id)) $err = 'This marshal has recorded times, so the account is kept for the record. Switch it off instead.';
            else { $pdo->prepare("DELETE FROM rhl_marshal_users WHERE id = ? AND role <> 'admin'")->execute([$id]); $msg = 'Deleted.'; }
        }
    } catch (Throwable $e) { $err = 'Could not save: ' . $e->getMessage(); }
    if (!$made && !$err) { $_SESSION['mm_flash'] = $msg; header('Location: marshal_manage.php'); exit; }
}
$msg = $msg ?: (string)($_SESSION['mm_flash'] ?? ''); unset($_SESSION['mm_flash']);

$marshals = $pdo->query("SELECT id, name, username, role, checkpoint_type, is_active, created_at FROM rhl_marshal_users ORDER BY role = 'admin' DESC, is_active DESC, name")->fetchAll(PDO::FETCH_ASSOC);
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
$appUrl = $scheme . '://' . preg_replace('/[^a-z0-9.:-]/i', '', $_SERVER['HTTP_HOST'] ?? 'tracking.rally-hub.app') . '/rally_hub_live.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$active = count(array_filter($marshals, fn($m) => $m['is_active'] && $m['role'] !== 'admin'));
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Marshal Logins — Rally Hub</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{font-family:'Barlow',system-ui,sans-serif;background:#F0EDE6;color:#1A1D23;margin:0}
.rh-page{max-width:1100px;margin:0 auto;padding:24px 16px 60px}
h1{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;letter-spacing:.04em;text-transform:uppercase;margin:0 0 4px}
.lead{color:#6B7280;margin:0 0 20px;font-size:.95rem}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
h2{font-family:'Barlow Condensed',sans-serif;color:#D9831E;font-size:1.05rem;font-weight:800;margin:0 0 14px;text-transform:uppercase;letter-spacing:.08em}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:20px}
@media(max-width:820px){.grid2{grid-template-columns:1fr}}
label{display:block;font-size:.78rem;font-weight:700;color:#4B5563;margin:0 0 4px;text-transform:uppercase;letter-spacing:.04em}
.f{margin-bottom:12px}
input,select,textarea{width:100%;padding:11px 12px;border:1px solid rgba(0,0,0,.15);border-radius:8px;background:#fff;color:#1A1D23;font-size:1rem;font-family:inherit}
textarea{min-height:132px;resize:vertical}
input:focus,select:focus,textarea:focus{outline:none;border-color:#D9831E;box-shadow:0 0 0 3px #FEF3E2}
.hint{font-size:.8rem;color:#6B7280;margin-top:4px}
.seg{display:flex;gap:8px}.seg label{flex:1;margin:0}
.seg input{display:none}
.seg span{display:block;text-align:center;padding:10px;border:1px solid rgba(0,0,0,.15);border-radius:8px;cursor:pointer;font-weight:700;text-transform:none;letter-spacing:0;font-size:.92rem;color:#374151}
.seg input:checked+span{background:#FEF3E2;border-color:#D9831E;color:#9A5410}
.btn{display:inline-block;padding:11px 18px;border:none;border-radius:8px;cursor:pointer;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.05em;text-transform:uppercase;font-size:.95rem;text-decoration:none}
.btn-add{background:#D9831E;color:#fff;width:100%}.btn-add:hover{background:#b8691a}
.btn-s{padding:7px 11px;font-size:.78rem;background:#F3F4F6;color:#374151;border:1px solid rgba(0,0,0,.08)}
.btn-del{background:#FDECEA;color:#D7263D}
.btn-wa{background:#25D366;color:#fff}.btn-dark{background:#1F2329;color:#fff}
.ok,.bad{padding:11px 14px;border-radius:8px;margin-bottom:16px;font-weight:600}
.ok{background:#E8F5EE;color:#1E7A47}.bad{background:#FDECEA;color:#B3261E}
/* logins just made */
.made{border:2px solid #1E9E5A}
.made h2{color:#1E9E5A}
.warn{background:#FFF8E6;border:1px solid #F5D48A;color:#7a5600;padding:10px 12px;border-radius:8px;font-size:.9rem;margin-bottom:14px}
.cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:12px;margin-bottom:14px}
.cred{border:1px dashed #9CA3AF;border-radius:10px;padding:14px;background:#FCFBF8;break-inside:avoid}
.cred .nm{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:1.25rem;text-transform:uppercase;line-height:1.1}
.cred .tag{display:inline-block;font-size:.72rem;font-weight:700;padding:2px 8px;border-radius:10px;background:#E3F2FD;color:#1565C0;margin:4px 0 10px}
.cred .tag.ff{background:#F3E5F5;color:#7B1FA2}
.cred .k{font-size:.72rem;color:#6B7280;text-transform:uppercase;letter-spacing:.05em}
.cred .v{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.1rem;margin-bottom:6px;word-break:break-all}
.cred .url{font-size:.78rem;color:#4B5563;word-break:break-all;margin-top:6px}
.cred .acts{display:flex;gap:6px;margin-top:10px}
/* list */
table{width:100%;border-collapse:collapse}
th{text-align:left;padding:10px;font-family:'Barlow Condensed',sans-serif;font-size:.8rem;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;background:#F7F4EF;border-bottom:1px solid rgba(0,0,0,.08)}
td{padding:10px;border-bottom:1px solid rgba(0,0,0,.06);font-size:.92rem;vertical-align:middle}
td.u{font-family:'JetBrains Mono',monospace;font-weight:700}
.badge{display:inline-block;padding:3px 9px;border-radius:20px;font-size:.74rem;font-weight:700}
.on{background:#E8F5EE;color:#1E9E5A}.off{background:#FDECEA;color:#D7263D}.adm{background:#FEF3E2;color:#B8691A}
tr.dim td{opacity:.55}
td form{display:inline}
td select{width:auto;padding:6px 8px;font-size:.85rem}
.acts2{display:flex;gap:6px;flex-wrap:wrap}
@media(max-width:700px){
  thead{display:none}table,tbody,tr,td{display:block;width:100%}
  tr{border-bottom:1px solid rgba(0,0,0,.1);padding:10px 0}td{border:none;padding:3px 0}
  td[data-l]::before{content:attr(data-l) ": ";font-size:.75rem;color:#6B7280;text-transform:uppercase;font-weight:700}
}
@media print{
  body{background:#fff}.rh-topbar,.noprint{display:none!important}
  .rh-page{padding:0;max-width:none}.card{border:none;box-shadow:none;padding:0}.made{border:none}
  .cards{grid-template-columns:1fr 1fr}.cred .acts{display:none}
}
</style></head><body>
<?php $rh_title = 'Marshal Logins'; include __DIR__ . '/rh_topbar.php'; ?>
<div class="rh-page">
<h1 class="noprint">Marshal Logins</h1>
<p class="lead noprint">Logins for the marshal app: start marshals record stage starts, finish marshals record finish times. <?= $active ?> active marshal<?= $active === 1 ? '' : 's' ?>.</p>
<?php if ($err): ?><div class="bad noprint"><?= $h($err) ?></div><?php endif; ?>
<?php if ($msg): ?><div class="ok noprint"><?= $h($msg) ?></div><?php endif; ?>

<?php if ($made): ?>
<div class="card made">
<h2 class="noprint">Login<?= count($made) > 1 ? 's' : '' ?> ready — send <?= count($made) > 1 ? 'them' : 'it' ?> now</h2>
<div class="warn noprint"><strong>Shown only this once.</strong> Passwords are stored encrypted, so they cannot be looked up later. Copy, send on WhatsApp or print now. If one is lost, use <em>New password</em>.</div>
<div class="cards">
<?php foreach ($made as $i => [$n, $u, $p, $c, $note]):
  $text = "Rally Hub marshal app\nName: $n\nRole: " . ($CP[$c] ?? $c) . "\nLink: $appUrl\nUsername: $u\nPassword: $p\nOpen the link, choose Marshal, and sign in. Keep this private."; ?>
<div class="cred">
<div class="nm"><?= $h($n) ?></div>
<span class="tag <?= $c === 'flying_finish' ? 'ff' : '' ?>"><?= $h($CP[$c] ?? $c) ?></span><?php if ($note !== 'New'): ?> <span class="tag" style="background:#FFF3CD;color:#7a5600"><?= $h($note) ?></span><?php endif; ?>
<div class="k">Username</div><div class="v"><?= $h($u) ?></div>
<div class="k">Password</div><div class="v"><?= $h($p) ?></div>
<div class="url">Sign in at: <?= $h($appUrl) ?></div>
<div class="acts">
<button type="button" class="btn btn-s" data-copy="<?= $h($text) ?>">Copy</button>
<a class="btn btn-s btn-wa" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($text) ?>">WhatsApp</a>
</div>
</div>
<?php endforeach; ?>
</div>
<div class="noprint" style="display:flex;gap:8px;flex-wrap:wrap">
<button type="button" class="btn btn-dark" onclick="window.print()">Print login cards</button>
<?php if (count($made) > 1): ?><button type="button" class="btn btn-s" data-copy="<?= $h(implode("\n\n", array_map(fn($m) => "{$m[0]} (" . ($CP[$m[3]] ?? $m[3]) . ")\nUsername: {$m[1]}\nPassword: {$m[2]}", $made)) . "\n\nSign in at: $appUrl") ?>">Copy all</button><?php endif; ?>
<a class="btn btn-s" href="marshal_manage.php">Done</a>
</div>
</div>
<?php endif; ?>

<div class="grid2 noprint">
<div class="card">
<h2>Add one marshal</h2>
<form method="post" autocomplete="off">
<input type="hidden" name="action" value="add"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<div class="f"><label for="n1">Full name</label><input id="n1" name="name" required placeholder="e.g. Brian Okello"></div>
<div class="f"><label>Role</label><div class="seg">
<label><input type="radio" name="cp" value="start"><span>Start marshal</span></label>
<label><input type="radio" name="cp" value="flying_finish" checked><span>Finish marshal</span></label></div></div>
<div class="f"><label for="u1">Username <span style="text-transform:none;font-weight:500">(optional)</span></label><input id="u1" name="username" placeholder="made from the name, e.g. briano" autocapitalize="none" spellcheck="false"></div>
<div class="f"><label for="p1">Password <span style="text-transform:none;font-weight:500">(optional)</span></label><input id="p1" name="password" placeholder="leave empty to make one, e.g. eagle-gravel-4821" autocapitalize="none" spellcheck="false" minlength="8"><div class="hint">At least 8 characters if you type your own.</div></div>
<button class="btn btn-add" type="submit">Create login</button>
</form>
</div>
<div class="card">
<h2>Add many at once</h2>
<form method="post" autocomplete="off">
<input type="hidden" name="action" value="bulk"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<div class="f"><label for="nl">Names, one per line</label><textarea id="nl" name="names" required placeholder="Brian Okello&#10;Grace Namutebi&#10;Peter Ssali"></textarea></div>
<div class="f"><label>Role for all of them</label><div class="seg">
<label><input type="radio" name="cp" value="start"><span>Start marshal</span></label>
<label><input type="radio" name="cp" value="flying_finish" checked><span>Finish marshal</span></label></div></div>
<button class="btn btn-add" type="submit">Create logins</button>
<div class="hint">Each gets its own username and password, shown on one printable sheet.</div>
</form>
</div>
</div>

<div class="card noprint">
<h2>Marshal accounts (<?= count($marshals) ?>)</h2>
<?php if (!$marshals): ?><p class="hint">No accounts yet.</p><?php else: ?>
<table><thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach ($marshals as $m): $adm = $m['role'] === 'admin'; ?>
<tr class="<?= $m['is_active'] ? '' : 'dim' ?>">
<td data-l="Name"><strong><?= $h($m['name']) ?></strong></td>
<td data-l="Username" class="u"><?= $h($m['username']) ?></td>
<td data-l="Role"><?php if ($adm): ?><span class="badge adm">Admin</span><?php else: ?>
<form method="post"><input type="hidden" name="action" value="cp"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
<select name="cp" onchange="this.form.submit()" aria-label="Role"><?php foreach ($CP as $k => $l): ?><option value="<?= $k ?>"<?= $m['checkpoint_type'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></form><?php endif; ?></td>
<td data-l="Status"><span class="badge <?= $m['is_active'] ? 'on' : 'off' ?>"><?= $m['is_active'] ? 'Active' : 'Off' ?></span></td>
<td><div class="acts2"><?php if (!$adm): ?>
<form method="post" onsubmit="return confirm('Make a new password for <?= $h($m['name']) ?>? The old one stops working.')"><input type="hidden" name="action" value="reset"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn btn-s">New password</button></form>
<form method="post"><input type="hidden" name="action" value="toggle"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn btn-s"><?= $m['is_active'] ? 'Switch off' : 'Switch on' ?></button></form>
<form method="post" onsubmit="return confirm('Delete <?= $h($m['name']) ?>?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn btn-s btn-del">Delete</button></form>
<?php else: ?><span class="hint">Main admin account</span><?php endif; ?></div></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</div>
</div>
<script>
document.querySelectorAll('[data-copy]').forEach(function(b){b.addEventListener('click',function(){
  var t=b.getAttribute('data-copy'),done=function(){var o=b.textContent;b.textContent='Copied';setTimeout(function(){b.textContent=o},1500)};
  if(navigator.clipboard&&window.isSecureContext)navigator.clipboard.writeText(t).then(done,fallback);else fallback();
  function fallback(){var a=document.createElement('textarea');a.value=t;document.body.appendChild(a);a.select();try{document.execCommand('copy');done()}catch(e){}a.remove()}
});});
</script>
</body></html>
