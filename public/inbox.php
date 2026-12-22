<?php
declare(strict_types=1);

set_time_limit(0);
require __DIR__ . '/layout.php';

$db = get_db();
handle_common_posts($db);

$flags = $db->query(
    "SELECT f.id AS fid, f.reason, i.id AS inbox_id, i.subject, i.from_email, e.id AS eid, c.*
     FROM review_flags f
     JOIN inbox i ON i.id = f.inbox_id
     JOIN engagements e ON e.id = i.engagement_id
     JOIN clients c ON c.id = e.client_id
     WHERE f.resolved_at IS NULL ORDER BY f.id DESC"
)->fetchAll();

$flagCount = [];
foreach ($flags as $f) {
    $flagCount[(int)$f['inbox_id']] = ($flagCount[(int)$f['inbox_id']] ?? 0) + 1;
}

$mails = $db->query(
    "SELECT i.id AS inbox_id, i.from_email, i.subject, i.body, i.attachments, i.processed, i.created_at AS received,
        e.id AS eid, c.*,
        (SELECT r.id FROM agent_runs r WHERE r.ref_type = 'inbox' AND r.ref_id = i.id ORDER BY r.id DESC LIMIT 1) AS run_id,
        (SELECT r.summary FROM agent_runs r WHERE r.ref_type = 'inbox' AND r.ref_id = i.id ORDER BY r.id DESC LIMIT 1) AS summary
     FROM inbox i
     JOIN engagements e ON e.id = i.engagement_id
     JOIN clients c ON c.id = e.client_id
     ORDER BY i.id DESC LIMIT 40"
)->fetchAll();

$filesByInbox = [];
try {
    foreach ($db->query('SELECT id, inbox_id, filename, status FROM attachments ORDER BY id')->fetchAll() as $f) {
        $filesByInbox[(int)$f['inbox_id']][] = $f;
    }
} catch (Throwable $e) {
}

$unknown = [];
try {
    $unknown = $db->query('SELECT from_email, subject, created_at FROM unmatched_mail ORDER BY id DESC LIMIT 15')->fetchAll();
} catch (Throwable $e) {
}

$cfg = app_config();
$mailbox = (string)($cfg['imap']['username'] ?? '');
$unread = q1($db, 'SELECT COUNT(*) FROM inbox WHERE processed = 0');

page_start('Inbox', 'inbox.php', $db);
?>
<div class="head">
  <div>
    <h1>Inbox</h1>
    <p class="sub">Client emails, and what the assistant did with each one.</p>
  </div>
  <form method="post" data-busy="Checking mail... this can take a minute" class="actions">
    <input type="hidden" name="action" value="check_mail">
    <input type="hidden" name="back" value="inbox.php">
    <?php if ($mailbox !== ''): ?><span class="muted small">Mailbox: <?= h($mailbox) ?></span><?php endif; ?>
    <button type="submit" class="primary">Check mail now<?= $unread > 0 ? ' (' . $unread . ' unread)' : '' ?></button>
  </form>
</div>

<?php if ($flags): ?>
<div class="card flush">
  <div class="card-head"><h2>Needs your review</h2><span class="pill warn"><?= count($flags) ?></span></div>
  <?php foreach ($flags as $f): ?>
    <div class="row flagrow">
      <div class="main">
        <div class="title"><a href="client.php?id=<?= (int)$f['eid'] ?>"><?= h(client_name($f)) ?></a>: <?= h($f['subject']) ?></div>
        <div class="small muted"><?= h($f['reason']) ?></div>
      </div>
      <form method="post" class="inline">
        <input type="hidden" name="action" value="resolve_flag">
        <input type="hidden" name="id" value="<?= (int)$f['fid'] ?>">
        <input type="hidden" name="back" value="inbox.php">
        <button type="submit" class="small">Handled</button>
      </form>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card flush">
  <div class="card-head"><h2>Emails from clients</h2></div>
  <?php if (!$mails): ?><div class="empty">No emails yet. Click "Check mail now".</div><?php endif; ?>
  <?php foreach ($mails as $m): ?>
    <div class="mail">
      <div class="meta">
        <div>
          <b><?= h($m['subject']) ?></b><br>
          <span class="small muted"><a href="client.php?id=<?= (int)$m['eid'] ?>"><?= h(client_name($m)) ?></a> &middot; <?= h($m['from_email']) ?> &middot; <?= h((string)$m['received']) ?></span>
        </div>
        <div>
          <?php if (!empty($flagCount[(int)$m['inbox_id']])): ?><span class="pill warn">flagged</span><?php endif; ?>
          <span class="pill <?= $m['processed'] ? 'ok' : 'warn' ?>"><?= $m['processed'] ? 'read' : 'not read yet' ?></span>
        </div>
      </div>
      <div class="body"><?= h(mb_substr((string)$m['body'], 0, 300)) ?><?= mb_strlen((string)$m['body']) > 300 ? '...' : '' ?></div>
      <div class="files">Attachments:
        <?php if (!empty($filesByInbox[(int)$m['inbox_id']])): foreach ($filesByInbox[(int)$m['inbox_id']] as $f): ?>
          <?php if ($f['status'] === 'saved'): ?><a href="download.php?id=<?= (int)$f['id'] ?>"><?= h($f['filename']) ?></a>
          <?php else: ?><span class="muted"><?= h($f['filename']) ?> (<?= h($f['status']) ?>)</span><?php endif; ?>
        <?php endforeach; elseif ($m['attachments'] !== ''): ?><?= h($m['attachments']) ?> <span class="muted">(files not saved)</span>
        <?php else: ?>none<?php endif; ?>
      </div>
      <?php if (!empty($m['summary'])): ?>
        <div class="agent"><b>What the assistant did:</b> <?= h($m['summary']) ?> <a class="small" href="runs.php?id=<?= (int)$m['run_id'] ?>">See the steps</a></div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<div class="card flush">
  <div class="card-head"><h2>Unknown senders (ignored)</h2></div>
  <?php if (!$unknown): ?>
    <div class="empty">None. Mail from addresses that are not a client is ignored and never sent to the AI.</div>
  <?php else: ?>
  <table class="t">
    <tr><th>From</th><th>Subject</th><th></th></tr>
    <?php foreach ($unknown as $u): ?>
    <tr>
      <td><?= h($u['from_email']) ?></td>
      <td><?= h($u['subject']) ?></td>
      <td style="text-align:right"><a class="btn small" href="clients.php?email=<?= h(urlencode((string)$u['from_email'])) ?>#add">Add as client</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php page_end(); ?>
