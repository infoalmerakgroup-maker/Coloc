<?php
/* Visitor counter for the admin dashboard (Visitors tab).
   /scripts/track.js posts one small JSON message per page view, and for WhatsApp,
   call and contact-form clicks. Stored: time, page, where the visit came from,
   device type and a random visitor id. No names, IP addresses or cookies. */
http_response_code(204);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') exit;

// skip crawlers, link previews, speed tests and scripts
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|lighthouse|headless|pagespeed|preview|facebookexternalhit|whatsapp|python|curl|wget|httpclient|java\/|go-http|monitor|pingdom|uptime/i', $ua)) exit;

$raw = file_get_contents('php://input', false, null, 0, 4096);
$in = json_decode((string)$raw, true);
if (!is_array($in)) exit;

$event = (string)($in['e'] ?? '');
if (!in_array($event, ['view', 'lead', 'whatsapp', 'call'], true)) exit;
$path = (string)($in['p'] ?? '/');
if ($path === '' || $path[0] !== '/') $path = '/';
$path = substr($path, 0, 200);
$id = function ($v) { $v = preg_replace('/[^a-z0-9]/i', '', (string)$v); return substr($v, 0, 24); };
$vid = $id($in['v'] ?? '');
$sid = $id($in['s'] ?? '');
if ($vid === '' || $sid === '') exit;

$device = preg_match('/iPad|Tablet/i', $ua) ? 'Tablet' : (preg_match('/Mobi|Android|iPhone|iPod/i', $ua) ? 'Mobile' : 'Desktop');

try {
  require_once __DIR__ . '/admin/db.php';
  $db = coloc_db();
  list($source, $detail) = coloc_classify($in['r'] ?? '', $in['u'] ?? '', $in['m'] ?? '', $in['c'] ?? '', !empty($in['g']), !empty($in['f']));
  date_default_timezone_set('Asia/Karachi');
  $db->prepare("INSERT INTO visits (ts, vid, sid, event, path, source, detail, device) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
     ->execute([date('Y-m-d H:i:s'), $vid, $sid, $event, $path, $source, $detail, $device]);
  // keep about 13 months of history
  if (mt_rand(1, 500) === 1) {
    $db->prepare("DELETE FROM visits WHERE ts < ?")->execute([date('Y-m-d H:i:s', strtotime('-400 days'))]);
  }
} catch (Exception $e) { /* counting must never break the site */ }
