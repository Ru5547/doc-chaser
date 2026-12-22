<?php
declare(strict_types=1);

set_time_limit(0);
require __DIR__ . '/layout.php';

$db = get_db();
$tab = (string)($_GET['s'] ?? $_POST['s'] ?? 'draft');
if (!in_array($tab, ['draft', 'approved', 'sent', 'rejected', 'all'], true)) {
    $tab = 'draft';
}
$self = 'drafts.php?s=' . $tab;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (in_array($action, ['approve', 'reject', 'save'], true)) {
        $id = (int)($_POST['id'] ?? 0);
        $subject = trim((string)($_POST['subject'] ?? ''));
        $body = trim((string)($_POST['body'] ?? ''));

        // Save your edits (also when you click Approve).
        if ($action !== 'reject' && $subject !== '' && mb_strlen($subject) <= 200 && $body !== '' && mb_strlen($body) <= 5000) {
            $db->prepare("UPDATE drafts SET subject = ?, body = ? WHERE id = ? AND status = 'draft'")->execute([$subject, $body, $id]);
        }
        if ($action === 'save') {
            flash('Changes saved.');
        } else {
            $new = $action === 'approve' ? 'approved' : 'rejected';
            $db->prepare("UPDATE drafts SET status = ?, decided_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'draft'")->execute([$new, $id]);
            flash($action === 'approve' ? 'Approved. It is marked ready to send. Nothing has been emailed.' : 'Rejected.');
        }
        go($self);
    }

    if ($action === 'send' || $action === 'send_all') {
        set_time_limit(0);
        $ids = $action === 'send'
            ? [(int)($_POST['id'] ?? 0)]
            : array_map('intval', $db->query("SELECT id FROM drafts WHERE status = 'approved' AND sent_at IS NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        $okCount = 0;
        foreach ($ids as $did) {
            [$ok, $msg] = Outbox::send($db, app_config(), $did);
            if ($ok) {
                $okCount++;
            }
            if ($action === 'send' || !$ok) {
                flash($msg, $ok ? 'ok' : 'bad');
            }
            if (!$ok && str_contains($msg, 'limit')) {
                break;
            }
        }
        if ($action === 'send_all') {
            flash($okCount . ' email(s) sent.', $okCount > 0 ? 'ok' : 'info');
        }
        go($self);
    }

    if ($action === 'generate') {
        foreach (Pipeline::draftAll($db, app_config()) as [$type, $msg]) {
            flash($msg, $type);
        }
        go('drafts.php?s=draft');
    }
}

$where = $tab === 'all' ? '' : 'WHERE d.status = ' . $db->quote($tab);
$drafts = $db->query(
    "SELECT d.id AS draft_id, d.subject, d.body, d.status, d.created_at AS written, d.decided_at, d.sent_at, d.send_error, e.id AS eid, c.*
     FROM drafts d
     JOIN engagements e ON e.id = d.engagement_id
     JOIN clients c ON c.id = e.client_id
     {$where}
     ORDER BY d.id DESC"
)->fetchAll();

$counts = [
    'draft' => q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'draft'"),
    'approved' => q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'approved'"),
    'sent' => q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'sent'"),
    'rejected' => q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'rejected'"),
    'all' => q1($db, 'SELECT COUNT(*) FROM drafts'),
];
$tabs = ['draft' => 'Waiting', 'approved' => 'Approved', 'sent' => 'Sent', 'rejected' => 'Rejected', 'all' => 'All'];
[$mode, $modeText] = Outbox::mode(app_config());
$readyCount = $counts['approved'];

page_start('Drafts', 'drafts.php', $db);
?>
<div class="head">
  <div>
    <h1>Reminder drafts</h1>
    <p class="sub">The assistant writes each reminder. You edit it and approve it. Only approved reminders can be sent.</p>
  </div>
  <form method="post" data-busy="Writing drafts... this can take a minute">
    <input type="hidden" name="action" value="generate">
    <button type="submit" class="primary">Write drafts for clients with missing documents</button>
  </form>
</div>

<div class="modebar <?= h($mode) ?>"><b><?= h($modeText) ?></b></div>

<?php if ($tab === 'approved' && $readyCount > 0): ?>
<form method="post" data-busy="Sending..." style="margin-bottom:12px">
  <input type="hidden" name="action" value="send_all">
  <input type="hidden" name="s" value="approved">
  <button type="submit" class="primary" <?= $mode === 'off' ? 'disabled' : '' ?>>Send all <?= $readyCount ?> approved</button>
</form>
<?php endif; ?>

<div class="tabs">
  <?php foreach ($tabs as $key => $label): ?>
    <a href="drafts.php?s=<?= $key ?>" class="<?= $tab === $key ? 'on' : '' ?>"><?= $label ?> (<?= $counts[$key] ?>)</a>
  <?php endforeach; ?>
</div>

<?php if (!$drafts): ?>
  <div class="card"><div class="empty">Nothing here.</div></div>
<?php endif; ?>

<?php foreach ($drafts as $d): ?>
  <div class="card">
    <div class="actions" style="justify-content:space-between; margin-bottom:10px">
      <div>
        <b>To: <a href="client.php?id=<?= (int)$d['eid'] ?>"><?= h(client_name($d)) ?></a></b>
        <span class="muted small">&lt;<?= h($d['email']) ?>&gt; &middot; written <?= h((string)$d['written']) ?></span>
      </div>
      <span class="pill <?= pill_for_status($d['status']) ?>"><?= h($d['status'] === 'draft' ? 'waiting for approval' : ($d['status'] === 'sending' ? 'sending...' : $d['status'])) ?></span>
    </div>

    <?php if ($d['status'] === 'draft'): ?>
      <form method="post">
        <input type="hidden" name="id" value="<?= (int)$d['draft_id'] ?>">
        <input type="hidden" name="s" value="<?= h($tab) ?>">
        <div class="field"><label>Subject</label><input type="text" name="subject" value="<?= h($d['subject']) ?>"></div>
        <div class="field"><label>Message</label><textarea name="body" rows="13"><?= h($d['body']) ?></textarea></div>
        <div class="actions">
          <button name="action" value="approve" type="submit" class="good">Approve</button>
          <button name="action" value="save" type="submit">Save changes</button>
          <button name="action" value="reject" type="submit" class="danger">Reject</button>
        </div>
      </form>
    <?php else: ?>
      <b>Subject: <?= h($d['subject']) ?></b>
      <pre class="draft"><?= h($d['body']) ?></pre>
      <?php if ($d['status'] === 'approved'): ?>
        <p class="small muted">Approved <?= h((string)$d['decided_at']) ?> UTC. Not sent yet.</p>
        <?php if (!empty($d['send_error'])): ?><p class="small" style="color:var(--bad)">Last try failed: <?= h((string)$d['send_error']) ?></p><?php endif; ?>
        <form method="post" data-busy="Sending..." class="inline">
          <input type="hidden" name="action" value="send">
          <input type="hidden" name="id" value="<?= (int)$d['draft_id'] ?>">
          <input type="hidden" name="s" value="<?= h($tab) ?>">
          <button type="submit" class="primary" <?= $mode === 'off' ? 'disabled' : '' ?>><?= $mode === 'test' ? 'Send test email' : 'Send now' ?></button>
        </form>
      <?php elseif ($d['status'] === 'sent'): ?>
        <p class="small muted">Sent <?= h((string)$d['sent_at']) ?> UTC.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
<?php page_end(); ?>
