<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
/**
 * roadbook.php — Rally Hub
 * Displays roadbook in official MPU/FMU rally format:
 * Distance Total | Partial | Tulip | Information | Distance to Go
 */
require_once 'config/database.php';

$events    = $pdo->query("SELECT id, event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId   = intval($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
$sectionId = intval($_GET['section_id'] ?? 0);

// Sections for this event
$sections = [];
if ($eventId) {
    $s = $pdo->prepare("SELECT id, section_name, section_code, distance_km FROM rally_sections WHERE event_id=? ORDER BY section_name");
    $s->execute([$eventId]);
    $sections = $s->fetchAll();
}
if (!$sectionId && !empty($sections)) $sectionId = $sections[0]['id'];

// Current section info
$section = null;
foreach ($sections as $s) { if ($s['id']==$sectionId) { $section=$s; break; } }

// Roadbook entries
$entries = [];
if ($sectionId) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM roadbook_entries WHERE section_id=? ORDER BY cumulative_distance ASC, entry_number ASC");
        $stmt->execute([$sectionId]);
        $entries = $stmt->fetchAll();
    } catch (PDOException $e) { $entries = []; }
}

// Section type detection
$isCompetitive = $section && isset($section['section_code']) && preg_match('/^SS|^SSS/i', $section['section_code']);

// ── TULIP SVG LIBRARY ─────────────────────────────────────────────────────
// Matches official MPU/FMU rally roadbook tulip style
function tulipSVG($type, $size = 80) {
    $s = $size;
    $cx = $s/2; $cy = $s/2; $r = $s*0.38;

    // Common elements
    $circle = "<circle cx='$cx' cy='$cy' r='$r' fill='none' stroke='black' stroke-width='1.5'/>";
    $dot    = "<circle cx='$cx' cy='" . ($cy + $r*0.72) . "' r='" . ($s*0.04) . "' fill='black'/>";

    switch ($type) {
        // ── START (red diamond) ──────────────────────────────────────────
        case 'start':
            $pts = "$cx,".($cy-$r*1.1)." ".($cx+$r*0.78).",$cy $cx,".($cy+$r*1.1)." ".($cx-$r*0.78).",$cy";
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                <polygon points='$pts' fill='#CC0000' stroke='black' stroke-width='1.5'/>
            </svg>";

        // ── FINISH (checkered flag in circle) ────────────────────────────
        case 'finish':
            $sq = $s*0.09;
            $checks = '';
            for ($row=0;$row<3;$row++) for ($col=0;$col<3;$col++) {
                if (($row+$col)%2===0) $checks .= "<rect x='".($cx-$sq*1.5+$col*$sq)."' y='".($cy-$sq*1.5+$row*$sq)."' width='$sq' height='$sq' fill='black'/>";
            }
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle
                <rect x='".($cx-$sq*1.5)."' y='".($cy-$sq*1.5)."' width='".($sq*3)."' height='".($sq*3)."' fill='#FFD700'/>
                $checks
            </svg>";

        // ── TC / STOP ────────────────────────────────────────────────────
        case 'tc':
        case 'stop':
            $r2 = $r * 0.82;
            $pts = '';
            for ($i=0;$i<8;$i++) {
                $ang = $i * 45 * M_PI / 180;
                $pts .= ($cx + $r2*cos($ang)) . ',' . ($cy + $r2*sin($ang)) . ' ';
            }
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                <circle cx='$cx' cy='$cy' r='$r2' fill='#CC0000'/>
                <text x='$cx' y='".($cy+$s*0.06)."' text-anchor='middle' fill='white' font-size='".($s*0.18)."' font-family='Arial' font-weight='bold'>STOP</text>
            </svg>";

        // ── STRAIGHT ─────────────────────────────────────────────────────
        case 'straight':
            $y1=$cy+$r*0.9; $y2=$cy-$r*0.9; $ah=$s*0.08;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='$y1' x2='$cx' y2='" .($y2+$ah)."' stroke='black' stroke-width='2'/>
                <polygon points='$cx,".($y2)." ".($cx-$ah).",".($y2+$ah*1.8)." ".($cx+$ah).",".($y2+$ah*1.8)."' fill='black'/>
            </svg>";

        // ── SLIGHT DIAGONAL (like entries 1-2 in the PDF) ────────────────
        case 'slight_right':
            $x1=$cx; $y1=$cy+$r*0.85; $x2=$cx+$r*0.6; $y2=$cy-$r*0.7;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$x1' y1='$y1' x2='$x2' y2='$y2' stroke='black' stroke-width='2'/>
                <polygon points='$x2,$y2 ".($x2-$s*0.07).",".($y2+$s*0.1)." ".($x2+$s*0.04).",".($y2+$s*0.1)."' fill='black'/>
            </svg>";

        case 'slight_left':
            $x1=$cx; $y1=$cy+$r*0.85; $x2=$cx-$r*0.6; $y2=$cy-$r*0.7;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$x1' y1='$y1' x2='$x2' y2='$y2' stroke='black' stroke-width='2'/>
                <polygon points='$x2,$y2 ".($x2+$s*0.07).",".($y2+$s*0.1)." ".($x2-$s*0.04).",".($y2+$s*0.1)."' fill='black'/>
            </svg>";

        // ── T-JUNCTION (priority road + arrow) ───────────────────────────
        case 't_right':
            $y1=$cy+$r*0.85; $yt=$cy; $ah=$s*0.08;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='$y1' x2='$cx' y2='$yt' stroke='black' stroke-width='2'/>
                <line x1='".($cx-$r*0.85)."' y1='$yt' x2='".($cx+$r*0.85)."' y2='$yt' stroke='black' stroke-width='2.5'/>
                <polygon points='".($cx+$r*0.85).",$yt ".($cx+$r*0.45).",".($yt-$ah)." ".($cx+$r*0.45).",".($yt+$ah)."' fill='black'/>
            </svg>";

        case 't_left':
            $y1=$cy+$r*0.85; $yt=$cy; $ah=$s*0.08;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='$y1' x2='$cx' y2='$yt' stroke='black' stroke-width='2'/>
                <line x1='".($cx-$r*0.85)."' y1='$yt' x2='".($cx+$r*0.85)."' y2='$yt' stroke='black' stroke-width='2.5'/>
                <polygon points='".($cx-$r*0.85).",$yt ".($cx-$r*0.45).",".($yt-$ah)." ".($cx-$r*0.45).",".($yt+$ah)."' fill='black'/>
            </svg>";

        case 't_straight':
            $y1=$cy+$r*0.85; $yt=$cy; $ah=$s*0.08; $y2=$cy-$r*0.85;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='$y1' x2='$cx' y2='" .($y2+$ah*1.8)."' stroke='black' stroke-width='2'/>
                <line x1='".($cx-$r*0.85)."' y1='$yt' x2='".($cx+$r*0.85)."' y2='$yt' stroke='black' stroke-width='2.5'/>
                <polygon points='$cx,".($y2)." ".($cx-$ah).",".($y2+$ah*1.8)." ".($cx+$ah).",".($y2+$ah*1.8)."' fill='black'/>
            </svg>";

        // ── CROSSROADS ───────────────────────────────────────────────────
        case 'crossroads_right':
            $ah=$s*0.08;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='".($cy+$r*0.85)."' x2='$cx' y2='".($cy-$r*0.85)."' stroke='black' stroke-width='2'/>
                <line x1='".($cx-$r*0.85)."' y1='$cy' x2='".($cx+$r*0.85)."' y2='$cy' stroke='black' stroke-width='1.5'/>
                <polygon points='".($cx+$r*0.85).",$cy ".($cx+$r*0.45).",".($cy-$ah)." ".($cx+$r*0.45).",".($cy+$ah)."' fill='black'/>
            </svg>";

        case 'crossroads_left':
            $ah=$s*0.08;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='".($cy+$r*0.85)."' x2='$cx' y2='".($cy-$r*0.85)."' stroke='black' stroke-width='2'/>
                <line x1='".($cx-$r*0.85)."' y1='$cy' x2='".($cx+$r*0.85)."' y2='$cy' stroke='black' stroke-width='1.5'/>
                <polygon points='".($cx-$r*0.85).",$cy ".($cx-$r*0.45).",".($cy-$ah)." ".($cx-$r*0.45).",".($cy+$ah)."' fill='black'/>
            </svg>";

        case 'crossroads_straight':
            $ah=$s*0.08; $y2=$cy-$r*0.85;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='".($cy+$r*0.85)."' x2='$cx' y2='" .($y2+$ah*1.8)."' stroke='black' stroke-width='2'/>
                <line x1='".($cx-$r*0.85)."' y1='$cy' x2='".($cx+$r*0.85)."' y2='$cy' stroke='black' stroke-width='1.5'/>
                <polygon points='$cx,".($y2)." ".($cx-$ah).",".($y2+$ah*1.8)." ".($cx+$ah).",".($y2+$ah*1.8)."' fill='black'/>
            </svg>";

        // ── EASY TURNS ───────────────────────────────────────────────────
        case 'easy_right':
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." Q ".($cx+$r*0.5)." $cy ".($cx+$r*0.6)." ".($cy-$r*0.7)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='".($cx+$r*0.6).",".($cy-$r*0.7)." ".($cx+$r*0.35).",".($cy-$r*0.5)." ".($cx+$r*0.75).",".($cy-$r*0.5)."' fill='black'/>
            </svg>";

        case 'easy_left':
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." Q ".($cx-$r*0.5)." $cy ".($cx-$r*0.6)." ".($cy-$r*0.7)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='".($cx-$r*0.6).",".($cy-$r*0.7)." ".($cx-$r*0.75).",".($cy-$r*0.5)." ".($cx-$r*0.35).",".($cy-$r*0.5)."' fill='black'/>
            </svg>";

        // ── MEDIUM TURNS ─────────────────────────────────────────────────
        case 'medium_right':
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." Q ".($cx+$r*0.8)." $cy ".($cx+$r*0.5)." ".($cy-$r*0.85)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='".($cx+$r*0.5).",".($cy-$r*0.85)." ".($cx+$r*0.25).",".($cy-$r*0.65)." ".($cx+$r*0.65).",".($cy-$r*0.65)."' fill='black'/>
            </svg>";

        case 'medium_left':
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." Q ".($cx-$r*0.8)." $cy ".($cx-$r*0.5)." ".($cy-$r*0.85)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='".($cx-$r*0.5).",".($cy-$r*0.85)." ".($cx-$r*0.65).",".($cy-$r*0.65)." ".($cx-$r*0.25).",".($cy-$r*0.65)."' fill='black'/>
            </svg>";

        // ── TIGHT TURNS ──────────────────────────────────────────────────
        case 'tight_right':
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." Q ".($cx+$r)." ".($cy+$r*0.3)." $cx ".($cy-$r*0.85)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='$cx,".($cy-$r*0.85)." ".($cx-$s*0.07).",".($cy-$r*0.6)." ".($cx+$s*0.07).",".($cy-$r*0.6)."' fill='black'/>
            </svg>";

        case 'tight_left':
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." Q ".($cx-$r)." ".($cy+$r*0.3)." $cx ".($cy-$r*0.85)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='$cx,".($cy-$r*0.85)." ".($cx-$s*0.07).",".($cy-$r*0.6)." ".($cx+$s*0.07).",".($cy-$r*0.6)."' fill='black'/>
            </svg>";

        // ── HAIRPIN ──────────────────────────────────────────────────────
        case 'hairpin_right':
            $hr=$r*0.4;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." L $cx ".($cy+$r*0.05)." A $hr $hr 0 0 1 ".($cx+$hr*2)." ".($cy+$r*0.05)." L ".($cx+$hr*2)." ".($cy-$r*0.85)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='".($cx+$hr*2).",".($cy-$r*0.85)." ".($cx+$hr*2-$s*0.07).",".($cy-$r*0.6)." ".($cx+$hr*2+$s*0.07).",".($cy-$r*0.6)."' fill='black'/>
            </svg>";

        case 'hairpin_left':
            $hr=$r*0.4;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <path d='M $cx ".($cy+$r*0.85)." L $cx ".($cy+$r*0.05)." A $hr $hr 0 0 0 ".($cx-$hr*2)." ".($cy+$r*0.05)." L ".($cx-$hr*2)." ".($cy-$r*0.85)."' fill='none' stroke='black' stroke-width='2'/>
                <polygon points='".($cx-$hr*2).",".($cy-$r*0.85)." ".($cx-$hr*2-$s*0.07).",".($cy-$r*0.6)." ".($cx-$hr*2+$s*0.07).",".($cy-$r*0.6)."' fill='black'/>
            </svg>";

        // ── ROUNDABOUT ───────────────────────────────────────────────────
        case 'roundabout_right':
            $ir=$r*0.38;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <circle cx='$cx' cy='$cy' r='$ir' fill='#dddddd' stroke='black' stroke-width='1'/>
                <path d='M $cx ".($cy+$r*0.85)." L $cx ".($cy+$ir+2)."' stroke='black' stroke-width='2'/>
                <path d='M ".($cx+$ir+2)." $cy L ".($cx+$r*0.85)." $cy' stroke='black' stroke-width='2'/>
                <polygon points='".($cx+$r*0.85).",$cy ".($cx+$r*0.55).",".($cy-$s*0.07)." ".($cx+$r*0.55).",".($cy+$s*0.07)."' fill='black'/>
                <path d='M ".($cx+$ir)." $cy A $ir $ir 0 0 0 $cx ".($cy+$ir)."' fill='none' stroke='#555' stroke-width='1' stroke-dasharray='3,2'/>
            </svg>";

        case 'roundabout_left':
            $ir=$r*0.38;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <circle cx='$cx' cy='$cy' r='$ir' fill='#dddddd' stroke='black' stroke-width='1'/>
                <path d='M $cx ".($cy+$r*0.85)." L $cx ".($cy+$ir+2)."' stroke='black' stroke-width='2'/>
                <path d='M ".($cx-$ir-2)." $cy L ".($cx-$r*0.85)." $cy' stroke='black' stroke-width='2'/>
                <polygon points='".($cx-$r*0.85).",$cy ".($cx-$r*0.55).",".($cy-$s*0.07)." ".($cx-$r*0.55).",".($cy+$s*0.07)."' fill='black'/>
            </svg>";

        // ── KEEP RIGHT / KEEP LEFT (chicane style) ───────────────────────
        case 'keep_right':
            $sq=$s*0.12;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='".($cy+$r*0.85)."' x2='$cx' y2='" .($cy-$r*0.85)."' stroke='black' stroke-width='2'/>
                <rect x='$cx' y='".($cy-$sq/2)."' width='$sq' height='$sq' fill='black'/>
            </svg>";

        case 'keep_left':
            $sq=$s*0.12;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <line x1='$cx' y1='".($cy+$r*0.85)."' x2='$cx' y2='" .($cy-$r*0.85)."' stroke='black' stroke-width='2'/>
                <rect x='".($cx-$sq)."' y='".($cy-$sq/2)."' width='$sq' height='$sq' fill='black'/>
            </svg>";

        // ── SERVICE PARK ─────────────────────────────────────────────────
        case 'service':
            $bw=$s*0.14; $bh=$s*0.10;
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle
                <rect x='".($cx-$bw*1.5)."' y='".($cy-$bh*1.2)."' width='$bw' height='$bh' fill='black'/>
                <rect x='".($cx-$bw*0.3)."' y='".($cy-$bh*1.2)."' width='$bw' height='$bh' fill='black'/>
                <rect x='".($cx+$bw*0.9)."' y='".($cy-$bh*1.2)."' width='$bw' height='$bh' fill='black'/>
                <rect x='".($cx-$bw*1.5)."' y='".($cy+$bh*0.2)."' width='$bw' height='$bh' fill='black'/>
                <rect x='".($cx+$bw*0.9)."' y='".($cy+$bh*0.2)."' width='$bw' height='$bh' fill='black'/>
                $dot
            </svg>";

        // ── DEFAULT / UNKNOWN ─────────────────────────────────────────────
        default:
            return "<svg viewBox='0 0 $s $s' width='$s' height='$s' xmlns='http://www.w3.org/2000/svg'>
                $circle $dot
                <text x='$cx' y='".($cy+$s*0.07)."' text-anchor='middle' font-size='".($s*0.22)."' fill='#888' font-family='Arial'>?</text>
            </svg>";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Roadbook — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <style>
        :root{--bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.1);--amber:#D9831E;--amber-lt:#FEF3E2;--green:#1E9E5A;--red:#D7263D;--mist:#6B7280;--text:#1A1D23;--heading:#111318;}
        *{box-sizing:border-box;margin:0;padding:0;}
        body{background:var(--bg);color:var(--text);font-family:'Barlow',sans-serif;font-size:14px;}

        /* TOPBAR */
        .topbar{background:var(--surface);border-bottom:1px solid var(--border);display:flex;align-items:center;padding:0 20px;height:56px;gap:24px;position:sticky;top:0;z-index:100;box-shadow:0 1px 8px rgba(0,0,0,0.05);}
        .topbar-brand{font-family:'Barlow Condensed',sans-serif;font-size:1.2rem;font-weight:800;text-transform:uppercase;color:var(--heading);display:flex;align-items:center;gap:8px;text-decoration:none;}
        .topbar-brand i{color:var(--amber);}
        .topbar-nav{display:flex;align-items:center;gap:2px;overflow-x:auto;flex:1;}
        .topbar-nav a{color:var(--mist);text-decoration:none;padding:0 13px;height:56px;display:flex;align-items:center;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:0.78rem;text-transform:uppercase;letter-spacing:0.06em;border-bottom:3px solid transparent;transition:all 0.15s;white-space:nowrap;}
        .topbar-nav a:hover{color:var(--amber);background:var(--amber-lt);}
        .topbar-nav a.active{color:var(--amber);border-bottom-color:var(--amber);}
        .topbar-nav a.cta{background:var(--amber);color:#fff;border-radius:6px;height:34px;border-bottom:none;margin-left:6px;padding:0 14px;}

        /* SELECTORS */
        .sel-bar{background:var(--surface);border-bottom:1px solid var(--border);padding:10px 20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;}
        .sel-bar select{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:7px 12px;border-radius:7px;font-family:'Barlow',sans-serif;font-size:0.85rem;outline:none;}
        .sel-bar select:focus{border-color:var(--amber);}
        .sel-bar label{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.72rem;color:var(--mist);}
        .action-btns{display:flex;gap:8px;margin-left:auto;flex-wrap:wrap;}
        .btn-hub{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:7px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.78rem;cursor:pointer;border:1px solid var(--border);background:var(--surface);color:var(--text);text-decoration:none;transition:all 0.15s;}
        .btn-hub:hover{background:var(--amber);color:#fff;border-color:var(--amber);}
        .btn-hub.primary{background:var(--amber);color:#fff;border-color:var(--amber);}

        /* PAGE */
        .page{padding:20px;max-width:900px;margin:0 auto;}

        /* ── ROADBOOK OFFICIAL FORMAT ─────────────────────────────────── */
        .rb-event-header{border:2px solid black;margin-bottom:0;font-family:Arial,sans-serif;}
        .rb-event-row{display:grid;grid-template-columns:auto 1fr auto 1fr;border-bottom:1px solid black;}
        .rb-event-row:last-child{border-bottom:none;}
        .rb-event-cell{padding:4px 8px;font-size:0.8rem;border-right:1px solid black;}
        .rb-event-cell:last-child{border-right:none;}
        .rb-event-cell.bold{font-weight:bold;}
        .rb-event-title{padding:5px;text-align:center;font-weight:bold;font-size:0.85rem;border-bottom:1px solid black;font-style:italic;}
        .rb-section-banner{background:#4a4a4a;color:white;padding:5px 10px;display:flex;align-items:center;justify-content:space-between;font-family:Arial,sans-serif;font-weight:bold;font-size:0.85rem;border:2px solid black;border-top:none;border-bottom:none;}
        .rb-section-name{font-size:1rem;text-transform:uppercase;}

        /* Column header row */
        .rb-col-header{display:grid;grid-template-columns:70px 70px 120px 1fr 70px;border:2px solid black;border-top:none;background:white;font-family:Arial,sans-serif;}
        .rb-col-header>div{padding:4px 6px;font-size:0.72rem;font-weight:bold;text-align:center;border-right:1px solid black;}
        .rb-col-header>div:last-child{border-right:none;}
        .rb-col-header>div.info-col{text-align:left;}

        /* Entries */
        .rb-entries{border:2px solid black;border-top:none;font-family:Arial,sans-serif;}
        .rb-entry{display:grid;grid-template-columns:70px 70px 120px 1fr 70px;border-bottom:1px solid #ccc;min-height:100px;background:white;}
        .rb-entry.competitive{background:#e8e8e8;}
        .rb-entry:last-child{border-bottom:none;}
        .rb-cell{border-right:1px solid #ccc;display:flex;align-items:center;justify-content:center;flex-direction:column;padding:6px;}
        .rb-cell:last-child{border-right:none;}
        .rb-dist-total{font-size:1.1rem;font-weight:bold;font-family:'JetBrains Mono',monospace;}
        .rb-dist-partial{font-size:1rem;font-family:'JetBrains Mono',monospace;}
        .rb-dist-go{font-size:1.1rem;font-weight:bold;font-family:'JetBrains Mono',monospace;}
        .rb-entry-num{font-size:0.65rem;color:#666;margin-top:2px;align-self:flex-end;}
        .rb-tulip-cell{padding:4px;justify-content:flex-start;}
        .rb-tulip-wrap{width:80px;height:80px;display:flex;align-items:center;justify-content:center;}
        .rb-info-cell{padding:8px 10px;align-items:flex-start;justify-content:center;}
        .rb-info-text{font-size:0.82rem;line-height:1.4;}

        /* Empty state */
        .empty{text-align:center;padding:60px 20px;color:var(--mist);}
        .empty i{font-size:3rem;color:var(--amber);opacity:0.4;display:block;margin-bottom:14px;}

        /* PRINT */
        @media print{
            .topbar,.sel-bar,.action-btns{display:none!important;}
            .page{padding:4px;max-width:100%;}
            body{background:#fff;}
            .rb-entry{break-inside:avoid;}
        }
    </style>
</head>
<body>

<nav class="topbar">
    <a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="topbar-nav">
        <a href="index.php">Dashboard</a>
        <a href="sections.php">Sections</a>
        <a href="roadbook_recorder.php">Record Logbook</a>
        <a href="roadbook.php" class="active">View Logbook</a>
        <a href="add_roadbook_entry.php?section_id=<?= $sectionId ?>" class="cta"><i class="fas fa-plus"></i> Add Entry</a>
    </div>
</nav>

<!-- SELECTORS -->
<div class="sel-bar">
    <label>Event</label>
    <select onchange="location='roadbook.php?event_id='+this.value">
        <?php foreach ($events as $ev): ?>
        <option value="<?= $ev['id'] ?>" <?= $ev['id']==$eventId?'selected':'' ?>><?= htmlspecialchars($ev['event_name']) ?></option>
        <?php endforeach; ?>
    </select>
    <label>Stage</label>
    <select onchange="location='roadbook.php?event_id=<?= $eventId ?>&section_id='+this.value">
        <option value="">— Select Stage —</option>
        <?php foreach ($sections as $s): ?>
        <option value="<?= $s['id'] ?>" <?= $s['id']==$sectionId?'selected':'' ?>>
            <?= htmlspecialchars(($s['section_code']?$s['section_code'].' — ':'').$s['section_name']) ?>
        </option>
        <?php endforeach; ?>
    </select>
    <div class="action-btns">
        <a href="roadbook_recorder.php?event_id=<?= $eventId ?>&section_id=<?= $sectionId ?>" class="btn-hub"><i class="fas fa-circle-dot"></i> Record</a>
        <a href="add_roadbook_entry.php?section_id=<?= $sectionId ?>" class="btn-hub"><i class="fas fa-plus"></i> Add Entry</a>
        <button class="btn-hub primary" onclick="window.print()"><i class="fas fa-print"></i> Print PDF</button>
    </div>
</div>

<div class="page">
<?php if (!$section): ?>
<div class="empty"><i class="fas fa-book-open"></i><p>Select an event and stage to view the roadbook.</p></div>
<?php elseif (empty($entries)): ?>
<!-- Show header even if empty -->
<div class="rb-event-header">
    <div class="rb-event-title">MPU RALLY 2026</div>
</div>
<div class="empty" style="border:2px solid black;border-top:none;background:white;">
    <i class="fas fa-route"></i>
    <p>No roadbook entries yet for this stage.</p>
    <a href="roadbook_recorder.php?event_id=<?= $eventId ?>&section_id=<?= $sectionId ?>" class="btn-hub primary" style="margin-top:12px;"><i class="fas fa-circle-dot"></i> Record Drive-Through</a>
    <span style="margin:0 8px;color:var(--mist);">or</span>
    <a href="add_roadbook_entry.php?section_id=<?= $sectionId ?>" class="btn-hub" style="margin-top:12px;"><i class="fas fa-plus"></i> Add Manually</a>
</div>
<?php else: ?>

<?php
// Work out "distance to go" for each entry
$totalDist = floatval($section['distance_km']);
$fromTC    = isset($entries[0]) ? 0 : 0;
?>

<!-- EVENT HEADER (official MPU Rally format) -->
<div class="rb-event-header">
    <div class="rb-event-title">MPU RALLY 2026</div>
    <div class="rb-event-row">
        <div class="rb-event-cell bold">From TC:</div>
        <div class="rb-event-cell"><?= htmlspecialchars($section['section_name']) ?></div>
        <div class="rb-event-cell bold">Distance (km):</div>
        <div class="rb-event-cell bold"><?= number_format($totalDist, 2) ?></div>
    </div>
    <div class="rb-event-row">
        <div class="rb-event-cell bold">To TC:</div>
        <div class="rb-event-cell"><?= htmlspecialchars($section['section_code'] ?? '') ?></div>
        <div class="rb-event-cell bold">Time allowed (hr:min):</div>
        <div class="rb-event-cell bold">—</div>
    </div>
</div>

<!-- SECTION TYPE BANNER -->
<?php if ($isCompetitive): ?>
<div class="rb-section-banner">
    <span>COMPETITIVE SECTION:</span>
    <span class="rb-section-name"><?= htmlspecialchars($section['section_name']) ?></span>
    <span><?= htmlspecialchars($section['section_code']) ?></span>
</div>
<?php else: ?>
<div class="rb-section-banner" style="background:#2a2a2a;">
    <span>ROAD SECTION</span>
    <span class="rb-section-name"><?= htmlspecialchars($section['section_name']) ?></span>
</div>
<?php endif; ?>

<!-- COLUMN HEADERS -->
<div class="rb-col-header">
    <div>Distance<br>Total</div>
    <div>Partial</div>
    <div>Direction</div>
    <div class="info-col">Information</div>
    <div>Distance<br>to go</div>
</div>

<!-- ENTRIES -->
<div class="rb-entries">
<?php
$entryNum = 1;
$prevDist = 0;
foreach ($entries as $i => $e):
    $distTotal   = floatval($e['cumulative_distance']);
    $distPartial = floatval($e['partial_distance'] ?? ($distTotal - $prevDist));
    $distToGo    = max(0, $totalDist - $distTotal);
    $tulipType   = $e['tulip_type'] ?? 'straight';
    $notes       = $e['note'] ?? '';
    // Strip [auto] tag from recorder
    $notes       = str_replace(' [auto]', '', $notes);
    $prevDist    = $distTotal;
?>
<div class="rb-entry <?= $isCompetitive ? 'competitive' : '' ?>">
    <!-- Distance Total -->
    <div class="rb-cell">
        <span class="rb-dist-total"><?= number_format($distTotal, 2) ?></span>
        <span class="rb-entry-num"><?= $entryNum ?></span>
    </div>
    <!-- Partial -->
    <div class="rb-cell">
        <span class="rb-dist-partial"><?= number_format($distPartial, 2) ?></span>
    </div>
    <!-- Tulip -->
    <div class="rb-cell rb-tulip-cell">
        <div class="rb-tulip-wrap">
            <?= tulipSVG($tulipType, 80) ?>
        </div>
    </div>
    <!-- Information -->
    <div class="rb-cell rb-info-cell">
        <?php if ($e['instruction'] || $notes): ?>
        <div class="rb-info-text"><?= htmlspecialchars($e['instruction'] ?: $notes) ?></div>
        <?php endif; ?>
    </div>
    <!-- Distance to go -->
    <div class="rb-cell">
        <span class="rb-dist-go"><?= number_format($distToGo, 2) ?></span>
    </div>
</div>
<?php $entryNum++; endforeach; ?>
</div>

<?php endif; ?>
</div>

</body>
</html>
