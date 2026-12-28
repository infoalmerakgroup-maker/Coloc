<?php
$secretFile = __DIR__ . '/../coloc-secret.php';
if (file_exists($secretFile)) {
  require_once $secretFile;
}

/* Returns a PDO connection. Uses MySQL when DB settings are filled in
   (production / cPanel), else falls back to a local SQLite file (local testing). */
function coloc_db() {
  static $pdo = null;
  if ($pdo) return $pdo;
  global $DB_HOST, $DB_NAME, $DB_USER, $DB_PASS;

  $useSqlite = empty($DB_NAME) || empty($DB_HOST) || $DB_HOST === 'sqlite'
             || $DB_NAME === 'cpaneluser_coloc';

  if ($useSqlite) {
    $pdo = new PDO('sqlite:' . __DIR__ . '/coloc-local.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pk = 'INTEGER PRIMARY KEY AUTOINCREMENT'; $engine = '';
  } else {
    $pdo = new PDO(
      "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
      $DB_USER, $DB_PASS,
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pk = 'INT AUTO_INCREMENT PRIMARY KEY'; $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  }

  $pdo->exec("CREATE TABLE IF NOT EXISTS leads (
    id $pk,
    name VARCHAR(120), phone VARCHAR(60), service VARCHAR(120),
    branch VARCHAR(60), message TEXT, source VARCHAR(40),
    status VARCHAR(20) DEFAULT 'New', notes TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
  )$engine");
  $pdo->exec("CREATE TABLE IF NOT EXISTS chat_logs (
    id $pk,
    question TEXT, answer TEXT, lang VARCHAR(8),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
  )$engine");

  // one row per page view or tracked click (see /track.php); no names, IPs or cookies
  $pdo->exec("CREATE TABLE IF NOT EXISTS visits (
    id $pk,
    ts DATETIME,
    vid VARCHAR(24), sid VARCHAR(24),
    event VARCHAR(16), path VARCHAR(200),
    source VARCHAR(30), detail VARCHAR(120),
    device VARCHAR(10)
  )$engine");

  // migrate older installs (ignore errors if the column or index already exists)
  foreach (["ALTER TABLE leads ADD COLUMN status VARCHAR(20) DEFAULT 'New'",
            "ALTER TABLE leads ADD COLUMN notes TEXT",
            "ALTER TABLE leads ADD COLUMN channel VARCHAR(40)",
            "CREATE INDEX visits_ts ON visits (ts)"] as $sql) {
    try { $pdo->exec($sql); } catch (Exception $e) { /* already there */ }
  }
  return $pdo;
}

/* Where a visit came from, as [source, detail], from the landing page's
   referrer and utm_* / gclid / fbclid. Used by track.php and save-lead.php. */
function coloc_classify($ref, $utmSource, $utmMedium, $utmCampaign, $gclid, $fbclid) {
  $u = strtolower(trim((string)$utmSource));
  $m = strtolower(trim((string)$utmMedium));
  $c = substr(trim((string)$utmCampaign), 0, 80);
  $paid = (bool)preg_match('/cpc|ppc|paid|ads?$/', $m);
  if ($u !== '') {
    if (preg_match('/^(fb|facebook|meta)/', $u)) return [$paid ? 'Facebook ads' : 'Facebook', $c ?: $u];
    if (preg_match('/^(ig|instagram)/', $u))     return [$paid ? 'Instagram ads' : 'Instagram', $c ?: $u];
    if (preg_match('/^(google|adwords)/', $u))   return [$paid ? 'Google Ads' : 'Google search', $c ?: $u];
    if (preg_match('/whatsapp|^wa$/', $u))       return ['WhatsApp', $c ?: $u];
    if (preg_match('/tiktok/', $u))              return ['TikTok', $c ?: $u];
    return [ucfirst(substr($u, 0, 30)), $c ?: $m];
  }
  if ($gclid) return ['Google Ads', ''];
  $host = preg_replace('/^(www|m|l|lm)\./', '', strtolower((string)parse_url((string)$ref, PHP_URL_HOST)));
  if ($host === '' || preg_match('/(^|\.)coloc\.work$/', $host)) return [$fbclid ? 'Facebook' : 'Direct', ''];
  if (preg_match('/(chatgpt\.com|openai\.com|perplexity\.ai|gemini\.google\.com|copilot\.microsoft\.com|claude\.ai)$/', $host)) return ['AI assistants', $host];
  if (preg_match('/(^|\.)google\./', $host))   return ['Google search', $host];
  if (preg_match('/(^|\.)(bing|yahoo|duckduckgo|yandex|ecosia|baidu)\./', $host)) return ['Other search', $host];
  if (preg_match('/(^|\.)(facebook\.com|fb\.com|fb\.me)$/', $host)) return ['Facebook', $host];
  if (preg_match('/instagram\.com$/', $host))  return ['Instagram', $host];
  if (preg_match('/(whatsapp\.com|wa\.me)$/', $host)) return ['WhatsApp', $host];
  if (preg_match('/tiktok\.com$/', $host))     return ['TikTok', $host];
  return ['Other websites', substr($host, 0, 120)];
}
