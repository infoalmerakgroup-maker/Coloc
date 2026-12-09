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

  // migrate older installs (ignore errors if the column already exists)
  foreach (["ALTER TABLE leads ADD COLUMN status VARCHAR(20) DEFAULT 'New'",
            "ALTER TABLE leads ADD COLUMN notes TEXT"] as $sql) {
    try { $pdo->exec($sql); } catch (Exception $e) { /* already there */ }
  }
  return $pdo;
}
