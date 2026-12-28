<?php
/* Coloc.Work admin dashboard — Leads (CRM), Chatbot logs, Analytics.
   Password-protected (credentials in ../coloc-secret.php, server-only). */
session_start();
$secretFile = __DIR__ . '/../coloc-secret.php';
$secretMissing = !file_exists($secretFile);
if (!$secretMissing) {
    require_once $secretFile;
}

if (isset($_GET['logout'])) { session_destroy(); header('Location: index.php'); exit; }

$err = $secretMissing ? 'Server setup incomplete: coloc-secret.php is missing. Rename coloc-secret.php.example to coloc-secret.php in cPanel.' : '';
if (!$secretMissing && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['u'])) {
    if ($_POST['u'] === ($ADMIN_USER ?? '') && $_POST['p'] === ($ADMIN_PASS ?? '')) $_SESSION['coloc_admin'] = true;
    else $err = 'Wrong username or password.';
}
$authed = !empty($_SESSION['coloc_admin']);
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$db = null; $dbErr = '';
if ($authed) {
    try { require_once __DIR__ . '/db.php'; $db = coloc_db(); }
    catch (Exception $e) { $dbErr = 'Database not reachable. Check coloc-secret.php. (' . h($e->getMessage()) . ')'; }
}

// ---- actions (require auth + db) ----
if ($authed && $db) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        $id = (int)($_POST['id'] ?? 0);
        if ($_POST['action'] === 'status' && $id) {
            $v = in_array($_POST['value'] ?? '', ['New','Contacted','Converted','Lost']) ? $_POST['value'] : 'New';
            $db->prepare("UPDATE leads SET status=? WHERE id=?")->execute([$v, $id]);
        } elseif ($_POST['action'] === 'note' && $id) {
            $db->prepare("UPDATE leads SET notes=? WHERE id=?")->execute([substr((string)($_POST['value'] ?? ''),0,2000), $id]);
        } elseif ($_POST['action'] === 'delete' && $id) {
            $db->prepare("DELETE FROM leads WHERE id=?")->execute([$id]);
        }
        header('Location: ' . ($_POST['back'] ?? 'index.php?tab=leads')); exit;
    }
    // CSV export
    if (isset($_GET['export']) && $_GET['export'] === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=coloc-leads-' . date('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date','Name','Phone','Service','Branch','Message','Form','Came from','Status','Notes'], ',', '"', '');
        foreach ($db->query("SELECT * FROM leads ORDER BY id DESC") as $l) {
            fputcsv($out, [$l['created_at'],$l['name'],$l['phone'],$l['service'],$l['branch'],$l['message'],$l['source'],$l['channel'] ?? '',$l['status'],$l['notes']], ',', '"', '');
        }
        fclose($out); exit;
    }
}

$tab = $_GET['tab'] ?? 'leads';
$q   = trim($_GET['q'] ?? '');
$fStatus = $_GET['status'] ?? '';

$leads = []; $chats = []; $leadCount = 0; $chatCount = 0; $bySource = []; $topQ = [];
if ($authed && $db) {
    // leads with search + status filter
    $w = []; $p = [];
    if ($q !== '') { $w[] = "(name LIKE ? OR phone LIKE ? OR service LIKE ? OR message LIKE ?)"; $like="%$q%"; array_push($p,$like,$like,$like,$like); }
    if (in_array($fStatus, ['New','Contacted','Converted','Lost'])) { $w[] = "status=?"; $p[] = $fStatus; }
    $where = $w ? ('WHERE ' . implode(' AND ', $w)) : '';
    $st = $db->prepare("SELECT * FROM leads $where ORDER BY id DESC LIMIT 500"); $st->execute($p); $leads = $st->fetchAll();
    $leadCount = (int)$db->query("SELECT COUNT(*) c FROM leads")->fetch()['c'];
    foreach ($db->query("SELECT COALESCE(NULLIF(channel,''), source) s, COUNT(*) c FROM leads GROUP BY COALESCE(NULLIF(channel,''), source) ORDER BY c DESC") as $r) $bySource[$r['s'] ?: 'web'] = (int)$r['c'];
    // chats
    $cw = ''; $cp = [];
    if ($tab === 'chats' && $q !== '') { $cw = "WHERE question LIKE ? OR answer LIKE ?"; $cp = ["%$q%","%$q%"]; }
    $cs = $db->prepare("SELECT * FROM chat_logs $cw ORDER BY id DESC LIMIT 500"); $cs->execute($cp); $chats = $cs->fetchAll();
    $chatCount = (int)$db->query("SELECT COUNT(*) c FROM chat_logs")->fetch()['c'];
    foreach ($db->query("SELECT question, COUNT(*) c FROM chat_logs GROUP BY question ORDER BY c DESC LIMIT 8") as $r) $topQ[] = $r;
}
$STATUSES = ['New','Contacted','Converted','Lost'];

// ---- Visitors tab (data from /track.php) ----
$vd = in_array((int)($_GET['d'] ?? 30), [7, 30, 90]) ? (int)($_GET['d'] ?? 30) : 30;
$V = null;
if ($authed && $db && $tab === 'visitors') {
    date_default_timezone_set('Asia/Karachi');
    $from = date('Y-m-d 00:00:00', strtotime('-' . ($vd - 1) . ' days'));
    $one = function ($sql, $p) use ($db) { $st = $db->prepare($sql); $st->execute($p); return $st->fetch(); };
    $all = function ($sql, $p) use ($db) { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(); };
    $V = ['cards' => [], 'days' => [], 'sources' => [], 'pages' => [], 'devices' => [], 'refs' => []];
    foreach (['Today' => 0, 'Last 7 days' => 6, 'Last 30 days' => 29] as $label => $back) {
        $V['cards'][$label] = $one("SELECT COUNT(DISTINCT vid) u, COUNT(*) pv FROM visits WHERE event='view' AND ts >= ?", [date('Y-m-d 00:00:00', strtotime("-$back days"))]);
    }
    $tot = $one("SELECT COUNT(DISTINCT vid) u, COUNT(DISTINCT sid) s, COUNT(*) pv FROM visits WHERE event='view' AND ts >= ?", [$from]);
    $V['tot'] = $tot;
    $ev = $all("SELECT event, COUNT(DISTINCT sid) c FROM visits WHERE event <> 'view' AND ts >= ? GROUP BY event", [$from]);
    $V['events'] = ['lead' => 0, 'whatsapp' => 0, 'call' => 0];
    foreach ($ev as $e) $V['events'][$e['event']] = (int)$e['c'];
    // visits that used at least one way to contact us (a visit that did two counts once)
    $V['contacted'] = (int)$one("SELECT COUNT(DISTINCT sid) c FROM visits WHERE event IN ('lead','whatsapp','call') AND ts >= ?", [$from])['c'];
    // one bar per day, days with no visits included
    $byDay = [];
    foreach ($all("SELECT SUBSTR(ts,1,10) d, COUNT(DISTINCT vid) u FROM visits WHERE event='view' AND ts >= ? GROUP BY SUBSTR(ts,1,10)", [$from]) as $r) $byDay[$r['d']] = (int)$r['u'];
    for ($i = $vd - 1; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $V['days'][$d] = $byDay[$d] ?? 0; }
    // sources: visits (sessions) and how many of them contacted us
    $conv = [];
    foreach ($all("SELECT source, COUNT(DISTINCT sid) c FROM visits WHERE event IN ('lead','whatsapp','call') AND ts >= ? GROUP BY source", [$from]) as $r) $conv[$r['source']] = (int)$r['c'];
    foreach ($all("SELECT source, COUNT(DISTINCT sid) s, COUNT(DISTINCT vid) u FROM visits WHERE event='view' AND ts >= ? GROUP BY source ORDER BY s DESC", [$from]) as $r)
        $V['sources'][] = ['source' => $r['source'], 's' => (int)$r['s'], 'u' => (int)$r['u'], 'c' => $conv[$r['source']] ?? 0];
    $V['pages'] = $all("SELECT path, COUNT(*) pv, COUNT(DISTINCT vid) u FROM visits WHERE event='view' AND ts >= ? GROUP BY path ORDER BY pv DESC LIMIT 15", [$from]);
    $V['devices'] = $all("SELECT device, COUNT(DISTINCT vid) u FROM visits WHERE event='view' AND ts >= ? GROUP BY device ORDER BY u DESC", [$from]);
    $V['refs'] = $all("SELECT source, detail, COUNT(DISTINCT sid) s FROM visits WHERE event='view' AND detail <> '' AND ts >= ? GROUP BY source, detail ORDER BY s DESC LIMIT 12", [$from]);
}
$backUrl = 'index.php?tab=leads' . ($q!==''?'&q='.urlencode($q):'') . ($fStatus?'&status='.urlencode($fStatus):'');
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Coloc.Work — Admin</title>
<style>
  :root { --brand:#811453; }
  * { box-sizing:border-box; }
  body { margin:0; font-family:system-ui,'DM Sans',Arial,sans-serif; background:#f4f3f6; color:#1a1a1a; }
  a { color:var(--brand); }
  .wrap { max-width:1180px; margin:0 auto; padding:22px 16px 70px; }
  .top { display:flex; align-items:center; justify-content:space-between; margin-bottom:20px; flex-wrap:wrap; gap:12px; }
  .top h1 { font-size:1.25rem; margin:0; color:var(--brand); }
  .btn { display:inline-flex; align-items:center; gap:6px; padding:8px 15px; border-radius:999px; border:none; cursor:pointer; font-weight:600; text-decoration:none; font-size:.88rem; }
  .btn--p { background:var(--brand); color:#fff; } .btn--g { background:#fff; color:var(--brand); border:1px solid rgba(129,20,83,.3); }
  .cards { display:flex; gap:12px; flex-wrap:wrap; margin-bottom:18px; }
  .stat { background:#fff; border:1px solid rgba(16,16,16,.08); border-radius:14px; padding:14px 18px; min-width:140px; }
  .stat b { display:block; font-size:1.6rem; color:var(--brand); } .stat span { font-size:.8rem; color:#666; }
  .tabs { display:flex; gap:8px; margin-bottom:14px; flex-wrap:wrap; }
  .tabs a { padding:8px 15px; border-radius:999px; text-decoration:none; background:#fff; border:1px solid rgba(16,16,16,.1); color:#333; font-weight:600; font-size:.88rem; }
  .tabs a.on { background:var(--brand); color:#fff; border-color:var(--brand); }
  .toolbar { display:flex; gap:8px; margin-bottom:12px; flex-wrap:wrap; align-items:center; }
  .toolbar input, .toolbar select { padding:8px 12px; border:1px solid rgba(16,16,16,.18); border-radius:10px; font-size:.9rem; }
  table { width:100%; border-collapse:collapse; background:#fff; border-radius:14px; overflow:hidden; box-shadow:0 1px 3px rgba(16,16,16,.06); }
  th,td { text-align:left; padding:10px 12px; border-bottom:1px solid rgba(16,16,16,.06); font-size:.86rem; vertical-align:top; }
  th { background:#faf7fb; color:var(--brand); font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; }
  tr:last-child td { border-bottom:none; }
  select.st { padding:5px 8px; border-radius:8px; border:1px solid rgba(16,16,16,.18); font-size:.82rem; }
  select.st.New { color:#1565c0; } select.st.Contacted { color:#b8860b; } select.st.Converted { color:#2e7d32; } select.st.Lost { color:#999; }
  .note { width:100%; min-width:140px; border:1px solid rgba(16,16,16,.12); border-radius:8px; padding:5px 8px; font-size:.82rem; font-family:inherit; }
  .del { background:none; border:none; color:#c33; cursor:pointer; font-size:1rem; }
  .empty { padding:40px; text-align:center; color:#888; background:#fff; border-radius:14px; }
  .err { background:#fff3f3; color:#a11; padding:13px 17px; border-radius:12px; margin-bottom:16px; border:1px solid #f5c2c2; }
  .pill { display:inline-block; padding:2px 9px; border-radius:999px; background:#f0eaf2; color:var(--brand); font-size:.72rem; margin:0 4px 4px 0; }
  .login { max-width:360px; margin:12vh auto 0; background:#fff; padding:28px; border-radius:18px; box-shadow:0 12px 40px rgba(16,16,16,.1); }
  .login h1 { color:var(--brand); margin:0 0 6px; } .login input { width:100%; padding:12px 14px; border:1px solid rgba(16,16,16,.18); border-radius:10px; margin-top:10px; font-size:1rem; }
  .login .btn { width:100%; justify-content:center; margin-top:14px; }
  .grid2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px; } @media (max-width:800px){ .grid2 { grid-template-columns:1fr; } }
  .box { background:#fff; border-radius:14px; padding:14px 16px; box-shadow:0 1px 3px rgba(16,16,16,.06); margin-bottom:14px; }
  .box h3 { margin:0 0 10px; font-size:.8rem; text-transform:uppercase; letter-spacing:.04em; color:var(--brand); }
  .box table { box-shadow:none; } .num { text-align:right; font-variant-numeric:tabular-nums; }
  .bar { height:8px; background:#f0eaf2; border-radius:4px; min-width:60px; } .bar i { display:block; height:8px; background:var(--brand); border-radius:4px; }
  .muted { color:#888; font-size:.8rem; } .chatq { max-width:360px; } .chata { max-width:460px; color:#444; }
</style></head><body>
<?php if (!$authed): ?>
  <form class="login" method="post">
    <h1>Coloc Admin</h1><p class="muted">Sign in to manage leads and chat logs.</p>
    <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
    <input name="u" placeholder="Username" autocomplete="username" required>
    <input name="p" type="password" placeholder="Password" autocomplete="current-password" required>
    <button class="btn btn--p" type="submit">Sign in</button>
  </form>
<?php else: ?>
  <script>try{localStorage.setItem("coloc_notrack","1")}catch(e){}</script>
  <div class="wrap">
    <div class="top"><h1>Coloc.Work — Dashboard</h1>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <a class="btn btn--g" href="?export=csv">⬇ Export leads (CSV)</a>
        <a class="btn btn--g" href="https://analytics.ahrefs.com/" target="_blank" rel="noopener">Ahrefs analytics ↗</a>
        <a class="btn btn--g" href="?logout=1">Log out</a>
      </div>
    </div>
    <?php if ($dbErr): ?><div class="err"><?= $dbErr ?></div><?php endif; ?>
    <div class="cards">
      <div class="stat"><b><?= $leadCount ?></b><span>Total leads</span></div>
      <div class="stat"><b><?= $chatCount ?></b><span>Chatbot messages</span></div>
      <div class="stat"><span>Lead sources</span><div style="margin-top:6px">
        <?php foreach ($bySource as $s=>$c): ?><span class="pill"><?= h($s) ?>: <?= $c ?></span><?php endforeach; ?>
        <?php if (!$bySource): ?><span class="muted">none yet</span><?php endif; ?>
      </div></div>
    </div>
    <div class="tabs">
      <a href="?tab=leads" class="<?= $tab==='leads'?'on':'' ?>">Leads</a>
      <a href="?tab=chats" class="<?= $tab==='chats'?'on':'' ?>">Chatbot logs</a>
      <a href="?tab=visitors" class="<?= $tab==='visitors'?'on':'' ?>">Visitors</a>
    </div>

    <?php if ($tab === 'visitors' && $V): ?>
      <?php $maxDay = max(1, max($V['days'])); $nd = count($V['days']); $bw = 100 / $nd;
            $conv = $V['contacted'];
            $pct = function ($a, $b) { return $b ? round($a * 100 / $b, 1) . '%' : '–'; }; ?>
      <div class="cards">
        <?php foreach ($V['cards'] as $label => $c): ?>
          <div class="stat"><b><?= (int)$c['u'] ?></b><span><?= h($label) ?>: visitors · <?= (int)$c['pv'] ?> page views</span></div>
        <?php endforeach; ?>
      </div>
      <div class="toolbar">
        <?php foreach ([7, 30, 90] as $d): ?><a class="btn <?= $vd===$d?'btn--p':'btn--g' ?>" href="?tab=visitors&d=<?= $d ?>">Last <?= $d ?> days</a><?php endforeach; ?>
      </div>

      <div class="box">
        <h3>Visitors per day · last <?= $vd ?> days</h3>
        <?php if (!$V['tot']['pv']): ?><div class="muted">No visits counted yet. Counting starts once this update is live; your own browser is not counted after you sign in here.</div>
        <?php else: ?>
        <svg viewBox="0 0 100 32" preserveAspectRatio="none" style="width:100%;height:150px;display:block" role="img" aria-label="Visitors per day">
          <?php $i = 0; foreach ($V['days'] as $d => $u): $hgt = $u / $maxDay * 30; ?>
            <rect x="<?= round($i * $bw + $bw * 0.12, 3) ?>" y="<?= round(31 - $hgt, 3) ?>" width="<?= round($bw * 0.76, 3) ?>" height="<?= round(max($hgt, 0.3), 3) ?>" fill="<?= $u ? '#811453' : '#e7dbe9' ?>"><title><?= h($d) ?>: <?= $u ?> visitors</title></rect>
          <?php $i++; endforeach; ?>
        </svg>
        <div style="display:flex;justify-content:space-between" class="muted"><span><?= h(array_key_first($V['days'])) ?></span><span>busiest day: <?= $maxDay ?> visitors</span><span><?= h(array_key_last($V['days'])) ?></span></div>
        <?php endif; ?>
      </div>

      <div class="cards">
        <div class="stat"><b><?= (int)$V['tot']['s'] ?></b><span>Visits (sessions)</span></div>
        <div class="stat"><b><?= $V['events']['lead'] ?></b><span>Contact form sent</span></div>
        <div class="stat"><b><?= $V['events']['whatsapp'] ?></b><span>WhatsApp clicks</span></div>
        <div class="stat"><b><?= $V['events']['call'] ?></b><span>Call clicks</span></div>
        <div class="stat"><b><?= $pct($conv, (int)$V['tot']['s']) ?></b><span>Visits that contacted us</span></div>
      </div>

      <div class="box">
        <h3>Where visitors came from</h3>
        <?php if (!$V['sources']): ?><div class="muted">No data yet.</div><?php else: $maxS = max(array_column($V['sources'], 's')); ?>
        <table><tr><th>Source</th><th class="num">Visits</th><th></th><th class="num">Visitors</th><th class="num">Contacted us</th><th class="num">Rate</th></tr>
          <?php foreach ($V['sources'] as $r): ?><tr>
            <td><?= h($r['source']) ?></td><td class="num"><?= $r['s'] ?></td>
            <td style="width:30%"><div class="bar"><i style="width:<?= round($r['s'] * 100 / $maxS) ?>%"></i></div></td>
            <td class="num"><?= $r['u'] ?></td><td class="num"><?= $r['c'] ?></td><td class="num"><?= $pct($r['c'], $r['s']) ?></td>
          </tr><?php endforeach; ?>
        </table><?php endif; ?>
      </div>

      <div class="grid2">
        <div class="box"><h3>Top pages</h3>
          <?php if (!$V['pages']): ?><div class="muted">No data yet.</div><?php else: ?>
          <table><tr><th>Page</th><th class="num">Views</th><th class="num">Visitors</th></tr>
            <?php foreach ($V['pages'] as $r): ?><tr><td><a href="<?= h($r['path']) ?>" target="_blank" rel="noopener"><?= h($r['path']) ?></a></td><td class="num"><?= (int)$r['pv'] ?></td><td class="num"><?= (int)$r['u'] ?></td></tr><?php endforeach; ?>
          </table><?php endif; ?>
        </div>
        <div>
          <div class="box"><h3>Devices</h3>
            <?php if (!$V['devices']): ?><div class="muted">No data yet.</div><?php else: ?>
            <table><?php foreach ($V['devices'] as $r): ?><tr><td><?= h($r['device']) ?></td><td class="num"><?= (int)$r['u'] ?> visitors</td><td class="num"><?= $pct((int)$r['u'], (int)$V['tot']['u']) ?></td></tr><?php endforeach; ?></table><?php endif; ?>
          </div>
          <div class="box"><h3>Referring sites and campaigns</h3>
            <?php if (!$V['refs']): ?><div class="muted">None yet. Ad links tagged with utm_campaign show here.</div><?php else: ?>
            <table><?php foreach ($V['refs'] as $r): ?><tr><td><?= h($r['source']) ?></td><td><?= h($r['detail']) ?></td><td class="num"><?= (int)$r['s'] ?></td></tr><?php endforeach; ?></table><?php endif; ?>
          </div>
        </div>
      </div>
      <p class="muted">Counted by coloc.work itself: no cookies, names or IP addresses. Bots, speed tests and signed-in admins are left out. Times are Pakistan time.</p>

    <?php elseif ($tab === 'chats'): ?>
      <form class="toolbar" method="get"><input type="hidden" name="tab" value="chats">
        <input name="q" value="<?= h($q) ?>" placeholder="Search questions / answers…"><button class="btn btn--p">Search</button>
        <?php if ($q): ?><a class="btn btn--g" href="?tab=chats">Clear</a><?php endif; ?>
      </form>
      <?php if ($topQ): ?><div class="stat" style="margin-bottom:12px"><span>Most asked</span><div style="margin-top:6px">
        <?php foreach ($topQ as $t): ?><span class="pill"><?= h(mb_substr($t['question'],0,40)) ?> (<?= (int)$t['c'] ?>)</span><?php endforeach; ?>
      </div></div><?php endif; ?>
      <?php if (!$chats): ?><div class="empty">No chatbot conversations<?= $q?' match your search':' yet' ?>. They appear once the AI chatbot is live and people use it.</div>
      <?php else: ?><table><tr><th>When</th><th>Question</th><th>Bot answer</th></tr>
        <?php foreach ($chats as $c): ?><tr><td class="muted"><?= h($c['created_at']) ?></td><td class="chatq"><?= h($c['question']) ?></td><td class="chata"><?= h($c['answer']) ?></td></tr><?php endforeach; ?>
      </table><?php endif; ?>

    <?php else: ?>
      <form class="toolbar" method="get"><input type="hidden" name="tab" value="leads">
        <input name="q" value="<?= h($q) ?>" placeholder="Search name / phone / service…">
        <select name="status"><option value="">All statuses</option>
          <?php foreach ($STATUSES as $s): ?><option value="<?= $s ?>" <?= $fStatus===$s?'selected':'' ?>><?= $s ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn--p">Filter</button>
        <?php if ($q||$fStatus): ?><a class="btn btn--g" href="?tab=leads">Clear</a><?php endif; ?>
      </form>
      <?php if (!$leads): ?><div class="empty">No leads<?= ($q||$fStatus)?' match your filter':' yet' ?>. New enquiries from the contact form and chatbot appear here.</div>
      <?php else: ?><table>
        <tr><th>When</th><th>Name</th><th>Phone</th><th>Service</th><th>Branch</th><th>Message</th><th>Form</th><th>Came from</th><th>Status</th><th>Notes</th><th></th></tr>
        <?php foreach ($leads as $l): ?><tr>
          <td class="muted"><?= h($l['created_at']) ?></td><td><?= h($l['name']) ?></td><td><?= h($l['phone']) ?></td>
          <td><?= h($l['service']) ?></td><td><?= h($l['branch']) ?></td><td style="max-width:260px"><?= h($l['message']) ?></td><td><?= h($l['source']) ?></td><td><?= h($l['channel'] ?? '') ?></td>
          <td><form method="post" style="margin:0"><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="back" value="<?= h($backUrl) ?>">
            <select class="st <?= h($l['status'] ?: 'New') ?>" name="value" onchange="this.form.submit()">
              <?php foreach ($STATUSES as $s): ?><option value="<?= $s ?>" <?= ($l['status']?:'New')===$s?'selected':'' ?>><?= $s ?></option><?php endforeach; ?>
            </select></form></td>
          <td><form method="post" style="margin:0;display:flex;gap:4px"><input type="hidden" name="action" value="note"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="back" value="<?= h($backUrl) ?>">
            <input class="note" name="value" value="<?= h($l['notes']) ?>" placeholder="add note…" onblur="this.form.submit()"></form></td>
          <td><form method="post" onsubmit="return confirm('Delete this lead?')" style="margin:0"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="back" value="<?= h($backUrl) ?>"><button class="del" title="Delete">🗑</button></form></td>
        </tr><?php endforeach; ?>
      </table><?php endif; ?>
    <?php endif; ?>
  </div>
<?php endif; ?>
</body></html>
