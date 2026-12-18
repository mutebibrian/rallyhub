<?php
// Public privacy policy (no login). Meta asks for this address before a
// WhatsApp app can go live. Contact details come from config/secrets.php:
//   'privacy_email' => '...', 'privacy_phone' => '...'
require_once __DIR__ . '/rh_secrets.php';
$email = trim((string)(rh_secret('privacy_email') ?? ''));
$phone = trim((string)(rh_secret('privacy_phone') ?? ''));
$h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$updated = '18 December 2026';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Privacy policy – Rally Hub</title>
<meta name="description" content="How Rally Hub collects, uses and protects personal information, including WhatsApp stage-time messages.">
<meta property="og:type" content="website">
<meta property="og:title" content="Privacy policy – Rally Hub">
<meta property="og:description" content="How Rally Hub collects, uses and protects personal information.">
<meta property="og:url" content="https://tracking.rally-hub.app/privacy.php">
<meta property="og:image" content="https://tracking.rally-hub.app/android-chrome-512x512.png">
<link rel="canonical" href="https://tracking.rally-hub.app/privacy.php">
<link rel="icon" href="favicon.png">
<style>
:root{--bg:#f6f7f9;--card:#fff;--ink:#1b1f24;--muted:#5b6470;--line:#e3e6ea;--accent:#d32f2f}
@media (prefers-color-scheme:dark){:root{--bg:#12151a;--card:#1b1f26;--ink:#e8eaed;--muted:#a0a8b3;--line:#2c323b;--accent:#ff5a4f}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
header{display:flex;align-items:center;gap:12px;padding:16px;border-bottom:1px solid var(--line);background:var(--card)}
header img{height:40px;width:auto}
header strong{font-size:18px}
main{max-width:760px;margin:0 auto;padding:24px 16px 48px}
h1{font-size:28px;margin:0 0 4px}
.upd{color:var(--muted);margin:0 0 24px}
h2{font-size:19px;margin:28px 0 8px;padding-top:8px;border-top:1px solid var(--line)}
ul{padding-left:20px}
li{margin:4px 0}
a{color:var(--accent)}
.box{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:14px 16px}
footer{color:var(--muted);font-size:14px;text-align:center;padding:16px}
</style>
</head>
<body>
<header><img src="uploads/rallyhublogo.png" alt="Rally Hub"><strong>Rally Hub</strong></header>
<main>
<h1>Privacy policy</h1>
<p class="upd">Last updated: <?= $h($updated) ?></p>

<p>Rally Hub is the tracking, timing and results system used at motor rally events in Uganda
(tracking.rally-hub.app, fan.rally-hub.app and the Rally Hub mobile apps). This page explains
what information we hold, why, who we share it with and how you can ask us to change or delete it.</p>

<h2>Who this covers</h2>
<ul>
<li>Competitors (drivers and co-drivers) entered in an event.</li>
<li>Marshals, officials and organisers who use the timing and admin tools.</li>
<li>Fans who visit the public results, tracking and fan sites.</li>
</ul>

<h2>What we collect</h2>
<ul>
<li><b>Entry details:</b> crew names, nationality, car number, class, car make and model, team and entrant, as given by the event organiser.</li>
<li><b>WhatsApp number:</b> a phone number for the driver, if the driver or organiser provides one, used only to send stage times.</li>
<li><b>Vehicle tracking:</b> GPS position, speed, heading and alert signals (such as SOS, OK or crash) from the tracker fitted to a competing car, during the event.</li>
<li><b>Timing and results:</b> start, finish and time-control times, penalties and classifications.</li>
<li><b>Official accounts:</b> username and an encrypted (hashed) password for marshals and organisers, and a log of the times they record.</li>
<li><b>Fans:</b> we do not ask fans for personal information. If you turn on notifications, your browser gives us an anonymous push address so we can send rally updates; you can switch it off at any time in your browser.</li>
</ul>

<h2>How we use it</h2>
<ul>
<li>To run the event safely: following cars on the stages and responding to SOS and crash alerts.</li>
<li>To time the event and publish provisional and final results, as the competition rules require.</li>
<li>To send each driver their own stage time on WhatsApp as soon as it is recorded.</li>
<li>To let stewards and the clerk of the course review timing and tracking records.</li>
</ul>
<p>We do not sell personal information and we do not use it for advertising.</p>

<h2>WhatsApp messages</h2>
<p>Stage-time messages are sent through the WhatsApp Business Platform operated by Meta Platforms.
To deliver a message, the driver's phone number, name, stage, event name and stage time are passed
to Meta. Meta handles that information under its own terms and privacy policy
(<a href="https://www.whatsapp.com/legal/privacy-policy" rel="noopener">whatsapp.com/legal/privacy-policy</a>).
We only send messages about the driver's own results, not marketing.
To stop receiving them, reply STOP or contact us below and we will remove your number.</p>

<h2>Who can see it</h2>
<ul>
<li><b>Public:</b> crew names, nationality, car and team details, stage times, penalties and results are published, as is normal for motorsport results. Live car positions may be shown on the tracking and fan maps during the event.</li>
<li><b>Officials only:</b> WhatsApp numbers, alerts, detailed tracker logs and account details are visible only to logged-in organisers and officials.</li>
<li><b>Service providers:</b> our hosting provider (servers), Meta (WhatsApp delivery) and Google (maps). We may also share records with the sporting authority (FMU) or the event stewards when the rules require it, or when the law requires it.</li>
</ul>

<h2>How long we keep it</h2>
<ul>
<li>Results and classifications are kept as the permanent record of the event.</li>
<li>Detailed GPS tracking data is kept for up to 12 months after the event, for appeals and safety reviews, then deleted.</li>
<li>WhatsApp numbers and the message log are kept until the end of the season, or until you ask us to delete them.</li>
</ul>

<h2>Security</h2>
<p>The sites use encrypted connections (HTTPS). Admin and marshal tools need a login, and passwords are stored hashed, never in plain text.</p>

<h2>Your rights</h2>
<p>You can ask to see the information we hold about you, to correct it, or to delete it (for example your WhatsApp number or tracker history).
Official results of an event you competed in form part of the sporting record and may not be removed, but we will correct any mistakes.
We follow the Uganda Data Protection and Privacy Act, 2019.</p>

<h2>Contact</h2>
<div class="box">
<?php if ($email || $phone): ?>
<?php if ($email): ?><p style="margin:0">Email: <a href="mailto:<?= $h($email) ?>"><?= $h($email) ?></a></p><?php endif; ?>
<?php if ($phone): ?><p style="margin:0">Phone / WhatsApp: <?= $h($phone) ?></p><?php endif; ?>
<?php else: ?>
<p style="margin:0">Contact the Rally Hub team through the event organiser, or ask at race control on the event day.</p>
<?php endif; ?>
</div>

<h2>Changes</h2>
<p>If we change this policy we will update this page and the date at the top.</p>
</main>
<footer>© <?= date('Y') ?> Rally Hub</footer>
</body>
</html>
