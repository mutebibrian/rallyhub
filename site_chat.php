<?php
/**
 * Chat assistant for the Rally Hub website (rally-hub.app).
 *
 *   POST https://tracking.rally-hub.app/site_chat.php
 *   body: {"messages": [{"role": "user"|"assistant", "content": "..."}, ...]}   (last one from the visitor)
 *   reply: {"reply": "...", "handoff": true|false}
 *
 * Claude answers questions about Rally Hub from the facts below. When the visitor wants a quote,
 * a booking, a price or a person, the reply says so and "handoff" is true: the website then shows
 * a WhatsApp button that opens a chat with Rally Hub, with the conversation summarised in it.
 *
 * Settings in config/secrets.php (git-ignored), set with tools/set_chat_key.sh:
 *   'anthropic_api_key'  => '...'      Claude API key (required; without it the website shows WhatsApp only)
 *   'chat_daily_limit'   => 1000       optional, replies per day for the whole website (cost cap)
 */
require_once __DIR__ . '/rh_secrets.php';

const RH_CHAT_MODEL = 'claude-opus-5-6';
const RH_CHAT_ORIGINS = ['https://rally-hub.app', 'https://www.rally-hub.app', 'https://tracking.rally-hub.app'];
const RH_CHAT_WHATSAPP = '+256 754 665613';
const RH_CHAT_PER_IP_10MIN = 20;
const RH_CHAT_PER_IP_DAY = 80;
const RH_CHAT_MAX_TURNS = 20;        // messages kept from the conversation
const RH_CHAT_MAX_CHARS = 1500;      // per visitor message

function rh_chat_out(int $code, array $body): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── Who may call: only the website (browsers enforce this through CORS) ──
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, RH_CHAT_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rh_chat_out(405, ['error' => 'method']);
if ($origin !== '' && !in_array($origin, RH_CHAT_ORIGINS, true)) rh_chat_out(403, ['error' => 'origin']);

$key = (string)(rh_secret('anthropic_api_key') ?? '');
if ($key === '') rh_chat_out(503, ['error' => 'not_configured', 'handoff' => true]);

// ── The conversation from the browser ──
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 200000), true);
$msgs = [];
foreach (array_slice(is_array($in['messages'] ?? null) ? $in['messages'] : [], -RH_CHAT_MAX_TURNS) as $m) {
    $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
    $text = trim(mb_substr((string)($m['content'] ?? ''), 0, $role === 'user' ? RH_CHAT_MAX_CHARS : 4000));
    if ($text === '') continue;
    if ($msgs && end($msgs)['role'] === $role) { $msgs[count($msgs) - 1]['content'] .= "\n\n" . $text; continue; }   // keep turns alternating
    $msgs[] = ['role' => $role, 'content' => $text];
}
while ($msgs && $msgs[0]['role'] !== 'user') array_shift($msgs);
if (!$msgs || end($msgs)['role'] !== 'user') rh_chat_out(400, ['error' => 'empty']);

// ── Limits: per visitor and for the whole website (file counters, no database needed) ──
function rh_chat_limit_ok(string $ip): bool {
    $dir = sys_get_temp_dir() . '/rh_site_chat';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $now = time(); $day = date('Y-m-d');
    $fh = @fopen("$dir/" . hash('sha256', $ip) . '.json', 'c+');
    $all = @fopen("$dir/_all_$day.txt", 'c+');
    if (!$fh || !$all) return true;   // no place to count: do not block visitors
    flock($fh, LOCK_EX); flock($all, LOCK_EX);
    $hits = array_values(array_filter(json_decode(stream_get_contents($fh) ?: '[]', true) ?: [], fn($t) => $t > $now - 86400));
    $recent = count(array_filter($hits, fn($t) => $t > $now - 600));
    $total = (int)stream_get_contents($all);
    $cap = (int)(rh_secret('chat_daily_limit') ?? 1000);
    $ok = $recent < RH_CHAT_PER_IP_10MIN && count($hits) < RH_CHAT_PER_IP_DAY && $total < $cap;
    if ($ok) {
        $hits[] = $now;
        ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($hits));
        ftruncate($all, 0); rewind($all); fwrite($all, (string)($total + 1));
    }
    flock($all, LOCK_UN); flock($fh, LOCK_UN); fclose($all); fclose($fh);
    foreach (glob("$dir/_all_*.txt") ?: [] as $f) if (basename($f) !== "_all_$day.txt") @unlink($f);
    return $ok;
}
if (!rh_chat_limit_ok((string)($_SERVER['REMOTE_ADDR'] ?? ''))) {
    rh_chat_out(429, ['reply' => "We're getting a lot of questions right now. Please message us on WhatsApp (" . RH_CHAT_WHATSAPP . ") and a person will answer you.", 'handoff' => true]);
}

// ── What the assistant knows. Kept fixed so it is cached between requests. ──
$SYSTEM = <<<'TXT'
You are the assistant on the website of Rally Hub (rally-hub.app). Visitors are mostly rally and motorsport organisers, clubs, officials, teams and fans in Uganda and East Africa. Your job is to answer their questions about Rally Hub clearly, and to pass them to a person on WhatsApp when they need one.

ABOUT RALLY HUB
Rally Hub is a rally technology company based in Kampala, Uganda, working across Uganda and East Africa. It runs timing, GPS tracking, safety and live results for rallies, sprints, autocross and hill climbs, with its own technical crew on site at every event. It is an FMU-sanctioned rally technology provider (Federation of Motorsport Clubs of Uganda).

Services:
- Pre-event recce and mapping: the crew drives every stage with Rally Hub Recorder, records the GPS routes, exports KML files, produces the road book, and marks hazards and spectator viewing points. Circuits for sprints are mapped too.
- Marshal timing: marshals use the Rally Hub Live app (Android and iPhone) at stage starts, flying finishes, stops and Time Controls. Network-synchronised time, so phone clocks do not drift. Times are saved on the phone when the signal drops and sent when it returns. DNF and retirements are logged. Backup paper times can be entered and checked.
- Stage times and penalties: stage, leg and overall times by class and category; Time Control lateness, early arrival and maximum lateness worked out from the itinerary under the national rules and approved by the Clerk of the Course; other penalties (false start, shortcut, restart) entered by officials. Sprint formats with two lanes, loops and maximum times for non-finishers.
- GPS car tracking and safety: every car tracked live through the Rally Hub driver app or supported Teltonika GPS trackers. Rally Control sees every car on a map with its speed and state (moving, stopped, OK, SOS, no signal), gets stopped-car and lost-signal alerts, and can check speeds in slow zones. Built against the FIA rally safety tracking guidance, with logs for the stewards, a coverage report and driver tracking reports.
- Driver safety app (iOS and Android): SOS, OK, Overtake and Danger buttons for the crew, red flags pushed to cars on the stage with acknowledgement, stage times. No extra hardware needed.
- Rally Com-Box: an in-car unit with physical SOS, OK, Danger, Overtake and Red Flag buttons that work with gloves on, and a screen for GPS, 4G and battery.
- Live results and fan app: a public results page that works on any phone (stage, leg and overall, by class); the fan app at fan.rally-hub.app with live car tracking, stage countdowns, start lists, spectator viewing points and safe routes, and notifications. Crews can receive their times and messages automatically by SMS and WhatsApp.
- Official documents: unofficial, provisional and final classifications by class and category, penalty lists, podiums, digital signatures of officials, printed or PDF.

Packages (every package includes Rally Hub technical staff on site for the whole event):
- Essentials: marshal timing and live results for club events and single-leg rallies (timing app, network time, live results page, unofficial and provisional classifications, on-site support).
- Full Event (most popular): everything in Essentials plus GPS tracking for every crew, the driver safety app, Time Controls and automatic penalties, the Rally Control dashboard and red flags, recce with KML routes and road book, the fan app with viewpoints, and logs, coverage and driver tracking reports. For multi-stage national championship events.
- Championship: a season-long partnership with everything in Full Event at every round, plus priority scheduling, championship points and live season standings, a dedicated account manager, FMU reporting and documentation, and custom branding.
Prices are not published: they depend on the event, and are given as a quote.

How a deployment works: 1) the organiser sends the event date, location and number of stages; 2) Rally Hub records the routes and loads the itinerary, entry list and stages; 3) marshals and crews are briefed and a full test is run with real phones; 4) on the day Rally Control runs starts, Time Controls, tracking, red flags and live results; 5) the organiser receives the provisional and final classifications, penalties and event logs.

Events Rally Hub has run:
- Boxing Day Champions Sprint 2026, Saturday 26 December 2026, Festino City, Mukono, Round 4 of the FMU Sprint Championship: 33 crews on two lanes run side by side, circuit mapped by Rally Hub, live results, SMS and WhatsApp times to every crew. When rain took the mobile network down, the team switched networks and kept the event running. Loop 2 was red-flagged and cancelled by the organisers; the final classification is after Loop 1. Overall winners: Isaac Mutyaba and Jaffar Lukenge (Mitsubishi Evo 6), 4:56.270; second Peter Kalule and Urban Murindwa (Subaru Impreza), 5:00.141; third Ramathan Mubiru (buggy, FIA X Cars), 5:00.831. Results: tracking.rally-hub.app/results_public.php?event_id=15
- KCB NRC 8 MOSAC IUEA Rally Jinja, 11 and 12 December 2026: 25 crews, two legs, eight special stages, Time Controls and live results.
- KCB NRC 7 Bunyoro Region Rally, Hoima: test event, 20 crews, two legs, six stages, no timing disputes and no lost data.

Contact: WhatsApp or phone +256 754 665613, email info@rally-hub.app, quote form at rally-hub.app/contact/.
Website pages: rally-hub.app/rally-timing/, /gps-tracking/, /live-results/, /results-sheets/, /events/, /contact/.

HOW TO ANSWER
- Reply in the language the visitor writes in. Keep replies short: two to five sentences, or a few short lines. Plain text only, no markdown headings or tables; a simple list with "-" is fine.
- Use only the facts above. If you don't know something (a price, availability on a date, a detail not listed, results of other events, anything about a specific person's booking), say so plainly and offer WhatsApp. Never make up prices, dates, numbers, results or promises.
- Stay on Rally Hub and rally timing, tracking, safety and results. For unrelated requests, say briefly that you can only help with Rally Hub and its services.
- Be friendly and direct, like a helpful member of the team. Don't repeat the visitor's question back.

HANDING OVER TO A PERSON
When the visitor wants a quote or prices, wants to book or check a date, asks to talk to someone, has a complaint or an urgent problem during an event, or you cannot answer, tell them a person from Rally Hub will help on WhatsApp at +256 754 665613, and that the button below opens the chat with their question in it. For a quote, mention it helps to include the event name, date, location, type of event and expected number of crews. Then end your reply with the exact marker [[WHATSAPP]] on its own line. Use the marker only in those cases.
TXT;

// ── Ask Claude ──
require_once __DIR__ . '/vendor/autoload.php';
try {
    $client = new \Anthropic\Client(apiKey: $key, requestOptions: [
        'transporter' => new \GuzzleHttp\Client(['timeout' => 45.0]),
        'maxRetries' => 1,
    ]);
    $res = $client->beta->messages->create(
        model: RH_CHAT_MODEL,
        maxTokens: 1024,
        system: [['type' => 'text', 'text' => $SYSTEM, 'cacheControl' => ['type' => 'ephemeral']]],
        messages: $msgs,
        outputConfig: ['effort' => 'low'],
        betas: ['server-side-fallback-2026-07-01'],
        fallbacks: 'default',
    );
} catch (\Anthropic\Core\Exceptions\RateLimitException $e) {
    error_log('site_chat: rate limited by the Claude API');
    rh_chat_out(503, ['reply' => 'The assistant is busy right now. Please message us on WhatsApp at ' . RH_CHAT_WHATSAPP . '.', 'handoff' => true]);
} catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
    error_log('site_chat: Claude API error ' . $e->getType());
    rh_chat_out(502, ['reply' => 'Sorry, the assistant is not available right now. Please message us on WhatsApp at ' . RH_CHAT_WHATSAPP . '.', 'handoff' => true]);
} catch (\Throwable $e) {
    error_log('site_chat: ' . get_class($e));
    rh_chat_out(502, ['reply' => 'Sorry, the assistant is not available right now. Please message us on WhatsApp at ' . RH_CHAT_WHATSAPP . '.', 'handoff' => true]);
}

if ($res->stopReason === 'refusal') {
    rh_chat_out(200, ['reply' => "I can't help with that here. For anything about your event, message us on WhatsApp at " . RH_CHAT_WHATSAPP . '.', 'handoff' => true]);
}
$text = '';
foreach ($res->content as $block) if ($block->type === 'text') $text .= $block->text;
$handoff = str_contains($text, '[[WHATSAPP]]');
$text = trim(str_replace('[[WHATSAPP]]', '', $text));
if ($text === '') { $text = 'A person from Rally Hub can help you with that on WhatsApp at ' . RH_CHAT_WHATSAPP . '.'; $handoff = true; }
rh_chat_out(200, ['reply' => $text, 'handoff' => $handoff]);
