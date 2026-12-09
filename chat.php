<?php
/**
 * Coloc.Work AI assistant — server-side proxy for OpenAI.
 * The API key lives ONLY on the server in coloc-secret.php (never committed, never sent to the browser).
 * The front-end chat widget POSTs { messages: [ {role, content}, ... ] } here.
 */

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'post_only']);
    exit;
}

// Load the secret key (server-only file; create it from coloc-secret.php.example)
$OPENAI_KEY = '';
$keyFile = __DIR__ . '/coloc-secret.php';
if (file_exists($keyFile)) {
    include $keyFile; // defines $OPENAI_KEY
}
if (!$OPENAI_KEY) {
    // No key set yet — tell the widget to use its built-in fallback replies.
    echo json_encode(['error' => 'no_key']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$incoming = (isset($input['messages']) && is_array($input['messages'])) ? $input['messages'] : [];

// Keep only the last few turns, sanitise
$incoming = array_slice($incoming, -8);
$clean = [];
foreach ($incoming as $m) {
    $role = (isset($m['role']) && $m['role'] === 'assistant') ? 'assistant' : 'user';
    $content = isset($m['content']) ? substr((string)$m['content'], 0, 1000) : '';
    if ($content !== '') {
        $clean[] = ['role' => $role, 'content' => $content];
    }
}
if (!$clean) {
    echo json_encode(['error' => 'empty']);
    exit;
}

$system = "You are the Coloc.Work assistant for a coworking space in Gulberg, Lahore. Be warm, concise (1-3 sentences). Detect the user's language and reply in the SAME language: English, Roman Urdu, or Urdu (Urdu script). "
    . "Facts: Two branches in Gulberg, Lahore — Coloc Main Boulevard and Coloc MM Alam Road. "
    . "Desks (Day Pass, Shift Desk, Dedicated Desk, Shift Office) are at Boulevard only; MM Alam Road has Private Offices, Meeting Rooms and Event Space only. "
    . "Prices: Day Pass PKR 2,000/day (up to 12 hours, Mon-Sat, Boulevard). Shift Desk: Day Mode PKR 18,000/mo (7am-6pm) or Nightfall PKR 16,000/mo (7pm-6am), Boulevard. "
    . "Dedicated Desk PKR 22,000/mo with 24-hour access, Boulevard. Shift Office from PKR 75,000/mo (Nightfall, 6pm-5am) or 85,000 (Day Mode, 7am-5:30pm), teams of 1-10, Boulevard. "
    . "Private offices are priced per team (both branches). Meeting rooms seat 8 to 12, bookable by the hour (both branches). Event space capacity is confirmed per event (both branches). "
    . "Reliable high-speed internet with backup power and valet on-site parking at both branches. Dedicated desks and private offices have 24-hour access; shift and day plans have set hours. "
    . "For bookings, quotes, or anything you are not sure about, invite them to WhatsApp +92 339 4226562 or +92 311 1126562, or the Contact page. Never invent prices or claims.";

$messages = array_merge([['role' => 'system', 'content' => $system]], $clean);

$payload = json_encode([
    'model'       => 'gpt-4o-mini',
    'messages'    => $messages,
    'max_tokens'  => 300,
    'temperature' => 0.4,
]);

$ch = curl_init('https://api.openai.com/v1/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $OPENAI_KEY,
    ],
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_TIMEOUT        => 30,
]);
$res  = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($res === false || $code >= 400) {
    echo json_encode(['error' => 'upstream']);
    exit;
}

$data  = json_decode($res, true);
$reply = isset($data['choices'][0]['message']['content']) ? trim($data['choices'][0]['message']['content']) : '';

// log this turn (best-effort; never blocks the reply)
try {
    require_once __DIR__ . '/admin/db.php';
    $db = coloc_db();
    $lastUser = '';
    for ($i = count($clean) - 1; $i >= 0; $i--) {
        if ($clean[$i]['role'] === 'user') { $lastUser = $clean[$i]['content']; break; }
    }
    $st = $db->prepare("INSERT INTO chat_logs (question, answer, lang) VALUES (?, ?, ?)");
    $st->execute([substr($lastUser, 0, 1000), substr($reply, 0, 2000), '']);
} catch (Exception $e) { /* ignore logging errors */ }

echo json_encode(['reply' => $reply]);
