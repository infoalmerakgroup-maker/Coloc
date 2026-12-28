<?php
/* Saves a lead (enquiry) from the contact form or the chatbot into the database,
   and emails an alert if $NOTIFY_EMAIL is set. Fails quietly so the visitor flow
   (WhatsApp, etc.) is never blocked. */
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['error' => 'post_only']);
  exit;
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];

$name    = substr(trim((string)($in['name']    ?? '')), 0, 120);
$phone   = substr(trim((string)($in['phone']   ?? '')), 0, 60);
$service = substr(trim((string)($in['service'] ?? '')), 0, 120);
$branch  = substr(trim((string)($in['branch']  ?? '')), 0, 60);
$message = substr(trim((string)($in['message'] ?? '')), 0, 2000);
$source  = substr(trim((string)($in['source']  ?? 'web')), 0, 40);
$src     = (isset($in['src']) && is_array($in['src'])) ? $in['src'] : [];

try {
  require_once __DIR__ . '/admin/db.php';
  $db = coloc_db();
  // where this visitor came from (Google search, Facebook ads, ...), sent by /scripts/track.js
  $channel = $src ? coloc_classify($src['r'] ?? '', $src['u'] ?? '', $src['m'] ?? '', $src['c'] ?? '', !empty($src['g']), !empty($src['f']))[0] : '';
  $st = $db->prepare("INSERT INTO leads (name, phone, service, branch, message, source, channel, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'New')");
  $st->execute([$name, $phone, $service, $branch, $message, $source, $channel]);

  // optional email alert
  global $NOTIFY_EMAIL;
  if (!empty($NOTIFY_EMAIL)) {
    $body = "New enquiry on Coloc.Work\n\n"
          . "Name: $name\nPhone: $phone\nService: $service\nBranch: $branch\n"
          . "Message: $message\nSource: $source" . ($channel ? " (came from $channel)" : '') . "\n";
    @mail($NOTIFY_EMAIL, 'New Coloc.Work lead' . ($name ? " — $name" : ''), $body,
          "From: no-reply@coloc.work\r\nContent-Type: text/plain; charset=utf-8");
  }

  echo json_encode(['ok' => true]);
} catch (Exception $e) {
  echo json_encode(['ok' => false]);
}
