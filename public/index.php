<?php
declare(strict_types=1);

set_time_limit(0);
require __DIR__ . '/layout.php';

$db = get_db();
handle_common_posts($db);

$cfg = app_config();
$mailbox = (string)($cfg['imap']['username'] ?? '');

$clients = $db->query(
    "SELECT e.id AS eid, e.tax_year, e.due_date, c.*,
        (SELECT COUNT(*) FROM checklist_items k WHERE k.engagement_id = e.id) AS total,
        (SELECT COUNT(*) FROM checklist_items k WHERE k.engagement_id = e.id AND k.status = 'received' AND k.confirmed = 1) AS got
     FROM engagements e JOIN clients c ON c.id = e.client_id"
)->fetchAll();
usort($clients, fn($a, $b) => (($b['total'] - $b['got']) <=> ($a['total'] - $a['got'])) ?: strcmp(client_name($a), client_name($b)));

$missing = 0;
$complete = 0;
foreach ($clients as $c) {
    $missing += $c['total'] - $c['got'];
    if ($c['total'] > 0 && $c['got'] === $c['total']) {
        $complete++;
    }
}
$draftsWaiting = q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'draft'");
$unread = q1($db, 'SELECT COUNT(*) FROM inbox WHERE processed = 0');
$toConfirm = q1($db, "SELECT COUNT(*) FROM checklist_items WHERE status = 'received' AND confirmed = 0");
$readyToSend = q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'approved' AND sent_at IS NULL");
$checkRows = $db->query(
    "SELECT k.id AS kid, k.item, k.note, i.id AS inbox_id, e.id AS eid, c.*
     FROM checklist_items k
     JOIN engagements e ON e.id = k.engagement_id
     JOIN clients c ON c.id = e.client_id
     LEFT JOIN inbox i ON i.id = k.evidence_inbox_id
     WHERE k.status = 'received' AND k.confirmed = 0 ORDER BY k.id LIMIT 8"
)->fetchAll();

$updates = [];
try {
    foreach ($db->query("SELECT k.engagement_id AS eid, COUNT(DISTINCT k.id) AS n FROM item_notes n JOIN checklist_items k ON k.id = n.item_id WHERE k.status = 'missing' GROUP BY k.engagement_id")->fetchAll() as $u) {
        $updates[(int)$u['eid']] = (int)$u['n'];
    }
} catch (Throwable $e) {
}

$flags = [];
try {
    $flags = $db->query(
        "SELECT f.id AS fid, f.reason, f.created_at AS flagged_at, i.id AS inbox_id, i.subject, i.from_email, e.id AS eid, c.*
         FROM review_flags f
         JOIN inbox i ON i.id = f.inbox_id
         JOIN engagements e ON e.id = i.engagement_id
         JOIN clients c ON c.id = e.client_id
         WHERE f.resolved_at IS NULL
         ORDER BY f.id DESC LIMIT 6"
    )->fetchAll();
} catch (Throwable $e) {
}
$flagTotal = q1($db, 'SELECT COUNT(*) FROM review_flags WHERE resolved_at IS NULL');

page_start('Dashboard', 'index.php', $db);
?>
<div class="head">
  <div>
    <h1>Dashboard</h1>
    <p class="sub">Who still owes you documents, and what needs your attention today.</p>
  </div>
  <form method="post" data-busy="Checking mail... this can take a minute" class="actions">
    <input type="hidden" name="action" value="check_mail">
    <input type="hidden" name="back" value="index.php">
    <?php if ($mailbox !== ''): ?><span class="muted small">Mailbox: <?= h($mailbox) ?></span><?php endif; ?>
    <button type="submit" class="primary">Check mail now</button>
  </form>
</div>

<div class="stats">
  <div class="stat brand"><div class="n"><?= count($clients) ?></div><div class="l">Clients</div></div>
  <div class="stat warn"><div class="n"><?= $missing ?></div><div class="l">Documents still missing</div></div>
  <div class="stat <?= $toConfirm ? 'warn' : '' ?>"><div class="n"><?= $toConfirm ?></div><div class="l">Documents to check</div></div>
  <div class="stat ok"><div class="n"><?= $complete ?></div><div class="l">Clients complete</div></div>
  <div class="stat"><div class="n"><?= $unread ?></div><div class="l">Emails not read yet</div></div>
</div>

<?php if ($checkRows): ?>
<div class="card flush">
  <div class="card-head"><h2>Documents to check</h2><span class="pill warn"><?= $toConfirm ?></span></div>
  <div class="small muted" style="padding:0 16px 8px">The assistant ticked these from file names. Open the file, check it is the right document, then confirm.</div>
  <?php foreach ($checkRows as $r):
      $files = [];
      if ($r['inbox_id']) {
          $fs = $db->prepare("SELECT id, filename FROM attachments WHERE inbox_id = ? AND status = 'saved'");
          $fs->execute([(int)$r['inbox_id']]);
          $files = $fs->fetchAll();
      } ?>
    <div class="row flagrow">
      <div class="main">
        <div class="title"><a href="client.php?id=<?= (int)$r['eid'] ?>"><?= h(client_name($r)) ?></a>: <?= h($r['item']) ?></div>
        <div class="small muted">File: <?= h((string)$r['note']) ?>
          <?php foreach ($files as $f): ?> &middot; <a href="download.php?id=<?= (int)$f['id'] ?>">download <?= h($f['filename']) ?></a><?php endforeach; ?>
        </div>
      </div>
      <form method="post" class="inline actions">
        <input type="hidden" name="item_id" value="<?= (int)$r['kid'] ?>">
        <input type="hidden" name="back" value="index.php">
        <button name="action" value="confirm_item" type="submit" class="good small">Confirm</button>
        <button name="action" value="reject_item" type="submit" class="danger small">Not right</button>
      </form>
    </div>
  <?php endforeach; ?>
  <?php if ($toConfirm > count($checkRows)): ?><div class="row"><span class="small muted"><?= $toConfirm - count($checkRows) ?> more on the client pages.</span></div><?php endif; ?>
</div>
<?php endif; ?>

<div class="grid2">
  <div class="card flush">
    <div class="card-head">
      <h2>Needs your review</h2>
      <a href="inbox.php" class="small">Open inbox</a>
    </div>
    <?php if (!$flags): ?>
      <div class="empty">Nothing waiting. The assistant has not flagged any email.</div>
    <?php endif; ?>
    <?php foreach ($flags as $f): ?>
      <div class="row flagrow">
        <div class="main">
          <div class="title"><a href="client.php?id=<?= (int)$f['eid'] ?>"><?= h(client_name($f)) ?></a>: <?= h($f['subject']) ?></div>
          <div class="small muted"><?= h($f['reason']) ?></div>
        </div>
        <form method="post" class="inline">
          <input type="hidden" name="action" value="resolve_flag">
          <input type="hidden" name="id" value="<?= (int)$f['fid'] ?>">
          <input type="hidden" name="back" value="index.php">
          <button type="submit" class="small">Handled</button>
        </form>
      </div>
    <?php endforeach; ?>
    <?php if ($flagTotal > count($flags)): ?>
      <div class="row"><a href="inbox.php">See all <?= $flagTotal ?> flagged emails</a></div>
    <?php endif; ?>
  </div>

  <div class="card flush">
    <div class="card-head">
      <h2>Reminders to approve</h2>
      <a href="drafts.php" class="small">Open drafts</a>
    </div>
    <?php if ($draftsWaiting === 0): ?>
      <div class="empty">No reminders are waiting. Write them on the Drafts page.</div>
    <?php else: ?>
      <div class="row">
        <div class="main">
          <div class="title"><?= $draftsWaiting ?> reminder<?= $draftsWaiting === 1 ? '' : 's' ?> waiting for your approval</div>
          <div class="small muted">Nothing is sent until you approve it.</div>
        </div>
        <a class="btn small primary" href="drafts.php">Review</a>
      </div>
    <?php endif; ?>
    <?php if ($readyToSend > 0): ?>
      <div class="row">
        <div class="main">
          <div class="title"><?= $readyToSend ?> approved reminder<?= $readyToSend === 1 ? '' : 's' ?> ready to send</div>
        </div>
        <a class="btn small" href="drafts.php?s=approved">Send</a>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="card flush">
  <div class="card-head">
    <h2>Clients</h2>
    <a class="btn small" href="clients.php#add">Add client</a>
  </div>
  <?php if (!$clients): ?>
    <div class="empty">No clients yet. Add your first client.</div>
  <?php else: ?>
  <table class="t">
    <tr><th>Client</th><th>Services</th><th>Tax year</th><th>Progress</th><th>Status</th></tr>
    <?php foreach ($clients as $c):
        $left = $c['total'] - $c['got'];
        $svc = services_for($db, (int)$c['eid']);
        $up = $updates[(int)$c['eid']] ?? 0;
    ?>
    <tr>
      <td>
        <a class="name" href="client.php?id=<?= (int)$c['eid'] ?>"><?= h(client_name($c)) ?></a><br>
        <span class="small muted"><?= h($c['email']) ?></span>
      </td>
      <td class="small"><?= $svc ? h(implode(', ', $svc)) : '<span class="muted">-</span>' ?></td>
      <td><?= h((string)$c['tax_year']) ?><br><span class="small muted">due <?= h((string)$c['due_date']) ?></span></td>
      <td class="progress-cell"><?= progress((int)$c['got'], (int)$c['total']) ?><span class="small muted"><?= (int)$c['got'] ?> of <?= (int)$c['total'] ?> received</span></td>
      <td>
        <?php if ($c['total'] > 0 && $left === 0): ?>
          <span class="pill ok">Complete</span>
        <?php else: ?>
          <span class="pill warn"><?= $left ?> missing</span>
          <?php if ($up > 0): ?><br><span class="pill brand" style="margin-top:4px"><?= $up ?> client update<?= $up === 1 ? '' : 's' ?></span><?php endif; ?>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php page_end(); ?>
