<?php
/**
 * Shared light top bar for pages that don't have their own navigation.
 *
 *   <?php $rh_title = 'KML Upload'; include __DIR__ . '/rh_topbar.php'; ?>
 *
 * Optional: $rh_public = true  → hides the staff links (for fan/marshal screens).
 * Styles are scoped to .rh-topbar so they don't touch the page's own CSS.
 */
if (session_status() === PHP_SESSION_NONE) @session_start();
$rh_title  = $rh_title  ?? '';
$rh_public = $rh_public ?? false;
$rh_role   = $_SESSION['role'] ?? '';
$rh_staff  = !$rh_public && !empty($_SESSION['logged_in']);
?>
<style>
.rh-topbar{all:initial;box-sizing:border-box;display:flex;align-items:center;gap:18px;width:100%;min-height:56px;padding:8px 20px;
  background:#fff;border-bottom:1px solid rgba(0,0,0,.08);box-shadow:0 1px 8px rgba(0,0,0,.05);
  font-family:'Barlow Condensed','Barlow',system-ui,sans-serif;position:sticky;top:0;z-index:1000;flex-wrap:wrap}
.rh-topbar *{box-sizing:border-box}
.rh-topbar .rh-logo{height:34px;width:auto;display:block}
.rh-topbar .rh-title{font-weight:800;font-size:1.05rem;letter-spacing:.06em;text-transform:uppercase;color:#111318;
  padding-left:18px;border-left:1px solid rgba(0,0,0,.1)}
.rh-topbar .rh-links{margin-left:auto;display:flex;align-items:center;gap:4px;flex-wrap:wrap}
.rh-topbar .rh-links a{color:#6B7280;text-decoration:none;font-weight:600;font-size:.82rem;letter-spacing:.06em;text-transform:uppercase;
  padding:8px 12px;border-radius:6px;transition:background .15s,color .15s}
.rh-topbar .rh-links a:hover{background:#FEF3E2;color:#D9831E}
.rh-topbar .rh-links a.rh-out{color:#D7263D}
@media(max-width:600px){.rh-topbar{padding:8px 12px;gap:10px}.rh-topbar .rh-title{padding-left:10px;font-size:.95rem}.rh-topbar .rh-links a{padding:6px 8px}}
</style>
<nav class="rh-topbar">
  <a href="<?= $rh_staff ? 'index.php' : '#' ?>"><img class="rh-logo" src="uploads/rallyhublogo.png" alt="Rally Hub"></a>
  <?php if ($rh_title !== ''): ?><span class="rh-title"><?= htmlspecialchars($rh_title) ?></span><?php endif; ?>
  <?php if ($rh_staff): ?>
  <div class="rh-links">
    <a href="index.php">Dashboard</a>
    <?php if (in_array($rh_role, ['admin', 'coc'], true)): ?><a href="control_centre.php">All Pages</a><?php endif; ?>
    <a class="rh-out" href="login.php?logout=1">Log out</a>
  </div>
  <?php endif; ?>
</nav>
