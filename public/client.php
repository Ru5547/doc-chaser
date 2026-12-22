<?php
declare(strict_types=1);

set_time_limit(0);
require __DIR__ . '/layout.php';

$db = get_db();
$eid = (int)($_GET['id'] ?? $_POST['eid'] ?? 0);
$self = 'client.php?id=' . $eid;
handle_common_posts($db);

$st = $db->prepare('SELECT e.id AS eid, e.tax_year, e.due_date, c.* FROM engagements e JOIN clients c ON c.id = e.client_id WHERE e.id = ?');
$st->execute([$eid]);
$cl = $st->fetch();

if (!$cl) {
    page_start('Client not found', 'clients.php', $db);
    echo '<div class="card"><h1>Client not found</h1><p><a href="clients.php">Back to clients</a></p></div>';
    page_end();
    exit;
}
$clientId = (int)$cl['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'toggle_item') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $to = ($_POST['to'] ?? '') === 'received' ? 'received' : 'missing';
        $own = $db->prepare('SELECT item FROM checklist_items WHERE id = ? AND engagement_id = ?');
        $own->execute([$itemId, $eid]);
        $item = $own->fetchColumn();
        if ($item !== false) {
            if ($to === 'received') {
                $db->prepare("UPDATE checklist_items SET status = 'received', received_at = ?, note = 'Marked by you', confirmed = 1, confirmed_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([date('Y-m-d'), $itemId]);
            } else {
                $db->prepare("UPDATE checklist_items SET status = 'missing', received_at = NULL, note = NULL, confirmed = 1, evidence_inbox_id = NULL WHERE id = ?")->execute([$itemId]);
            }
            flash('"' . $item . '" is now marked ' . $to . '.');
        }
        go($self);
    }

    if ($action === 'update_email') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('Enter a valid email address.', 'bad');
        } elseif (q1($db, 'SELECT COUNT(*) FROM clients WHERE lower(email) = ? AND id != ?', [$email, $clientId]) > 0) {
            flash('Another client already uses that email.', 'bad');
        } else {
            $db->prepare('UPDATE clients SET email = ? WHERE id = ?')->execute([$email, $clientId]);
            flash('Email updated. Mail from ' . $email . ' will now be matched to this client.');
        }
        go($self);
    }

    if ($action === 'delete_client') {
        if (trim((string)($_POST['confirm_word'] ?? '')) !== 'DELETE') {
            flash('Nothing was deleted. Type the word DELETE in capital letters to confirm.', 'bad');
            go($self);
        }
        try {
            ClientSetup::delete($db, $clientId);
            flash('Deleted ' . client_name($cl) . ' and everything saved for this client.');
            go('clients.php');
        } catch (Throwable $e) {
            flash('Could not delete: ' . $e->getMessage(), 'bad');
            go($self);
        }
    }

    if ($action === 'write_draft') {
        [$type, $msg] = Pipeline::draftFor($db, app_config(), $eid);
        flash($msg, $type);
        go($self);
    }
}

$items = $db->prepare('SELECT * FROM checklist_items WHERE engagement_id = ? ORDER BY id');
$items->execute([$eid]);
$items = $items->fetchAll();
$got = count(array_filter($items, fn($i) => $i['status'] === 'received' && (int)$i['confirmed'] === 1));
$toCheck = count(array_filter($items, fn($i) => $i['status'] === 'received' && (int)$i['confirmed'] === 0));
$total = count($items);

// Saved files, grouped by email
$filesByInbox = [];
try {
    $fs = $db->prepare("SELECT a.id, a.inbox_id, a.filename, a.size, a.status FROM attachments a JOIN inbox i ON i.id = a.inbox_id WHERE i.engagement_id = ? ORDER BY a.id");
    $fs->execute([$eid]);
    foreach ($fs->fetchAll() as $f) {
        $filesByInbox[(int)$f['inbox_id']][] = $f;
    }
} catch (Throwable $e) {
}

$notes = [];
try {
    $ns = $db->prepare('SELECT n.item_id, n.kind, n.detail, n.promised_date, n.created_at FROM item_notes n JOIN checklist_items k ON k.id = n.item_id WHERE k.engagement_id = ? ORDER BY n.id DESC');
    $ns->execute([$eid]);
    foreach ($ns->fetchAll() as $n) {
        $notes[(int)$n['item_id']][] = $n;
    }
} catch (Throwable $e) {
}

$mails = $db->prepare(
    "SELECT i.id AS inbox_id, i.subject, i.attachments, i.processed, i.created_at AS received,
        (SELECT summary FROM agent_runs r WHERE r.ref_type = 'inbox' AND r.ref_id = i.id ORDER BY r.id DESC LIMIT 1) AS summary
     FROM inbox i WHERE i.engagement_id = ? ORDER BY i.id DESC LIMIT 10"
);
try {
    $mails->execute([$eid]);
    $mails = $mails->fetchAll();
} catch (Throwable $e) {
    $mails = [];
}

$drafts = $db->prepare('SELECT id, subject, status, created_at FROM drafts WHERE engagement_id = ? ORDER BY id DESC LIMIT 5');
$drafts->execute([$eid]);
$drafts = $drafts->fetchAll();

$flags = [];
try {
    $fs = $db->prepare('SELECT f.id AS fid, f.reason, i.subject FROM review_flags f JOIN inbox i ON i.id = f.inbox_id WHERE i.engagement_id = ? AND f.resolved_at IS NULL ORDER BY f.id DESC');
    $fs->execute([$eid]);
    $flags = $fs->fetchAll();
} catch (Throwable $e) {
}

$svc = services_for($db, $eid);
$missing = $total - $got;

page_start(client_name($cl), 'clients.php', $db);
?>
<p class="small"><a href="clients.php">&larr; All clients</a></p>
<div class="head">
  <div>
    <h1><?= h(client_name($cl)) ?></h1>
    <p class="sub">
      <?= h($cl['email']) ?> &middot; Tax year <?= h((string)$cl['tax_year']) ?> &middot; due <?= h((string)$cl['due_date']) ?>
      <?php foreach ($svc as $s): ?> <span class="pill brand"><?= h($s) ?></span><?php endforeach; ?>
    </p>
  </div>
  <form method="post" data-busy="Writing..." class="actions">
    <input type="hidden" name="action" value="write_draft">
    <input type="hidden" name="eid" value="<?= $eid ?>">
    <button type="submit" class="primary" <?= $missing === 0 ? 'disabled' : '' ?>>Write reminder draft</button>
  </form>
</div>

<?php foreach ($flags as $f): ?>
  <div class="flash info">
    <div class="actions" style="justify-content:space-between">
      <span><b>Flagged by the assistant:</b> <?= h($f['reason']) ?> <span class="muted">(email: <?= h($f['subject']) ?>)</span></span>
      <form method="post" class="inline">
        <input type="hidden" name="action" value="resolve_flag">
        <input type="hidden" name="id" value="<?= (int)$f['fid'] ?>">
        <input type="hidden" name="back" value="<?= h($self) ?>">
        <button type="submit" class="small">Handled</button>
      </form>
    </div>
  </div>
<?php endforeach; ?>

<div class="card">
  <div class="actions" style="justify-content:space-between">
    <div><b><?= $got ?> of <?= $total ?></b> documents received and confirmed<?= $toCheck ? ' &middot; <span class="pill warn">' . $toCheck . ' to check</span>' : '' ?></div>
    <?= $missing === 0 && $total > 0 ? '<span class="pill ok">Complete</span>' : '<span class="pill warn">' . $missing . ' not confirmed yet</span>' ?>
  </div>
  <div style="margin-top:8px"><?= progress($got, $total) ?></div>
</div>

<div class="card flush">
  <div class="card-head"><h2>Checklist</h2></div>
  <table class="t">
    <tr><th>Document</th><th>Status</th><th>Details</th><th></th></tr>
    <?php foreach ($items as $it):
        $isIn = $it['status'] === 'received';
        $check = $isIn && (int)$it['confirmed'] === 0; ?>
    <tr>
      <td class="name"><?= h($it['item']) ?></td>
      <td><?php if ($check): ?><span class="pill brand">To check</span><?php else: ?><span class="pill <?= $isIn ? 'ok' : 'warn' ?>"><?= $isIn ? 'Received' : 'Missing' ?></span><?php endif; ?></td>
      <td class="small">
        <?php if ($isIn): ?>
          <?= h((string)($it['received_at'] ?? '')) ?>
          <?php if (!empty($it['note']) && $it['note'] !== 'start'): ?><span class="muted"> &middot; <?= h((string)$it['note']) ?></span><?php endif; ?>
          <?php foreach ($filesByInbox[(int)($it['evidence_inbox_id'] ?? 0)] ?? [] as $f): if ($f['status'] === 'saved' && stripos((string)$it['note'], $f['filename']) !== false): ?>
            &middot; <a href="download.php?id=<?= (int)$f['id'] ?>">download file</a>
          <?php endif; endforeach; ?>
        <?php endif; ?>
        <?php foreach ($notes[(int)$it['id']] ?? [] as $n): ?>
          <div>
            <?php if ($n['kind'] === 'will_send'): ?>
              <span class="pill brand">Client will send<?= $n['promised_date'] ? ' by ' . h($n['promised_date']) : '' ?></span>
            <?php else: ?>
              <span class="pill bad">Client cannot find it</span>
            <?php endif; ?>
            <span class="muted"><?= h($n['detail']) ?></span>
          </div>
        <?php endforeach; ?>
      </td>
      <td style="text-align:right">
        <?php if ($check): ?>
        <form method="post" class="inline actions" style="justify-content:flex-end">
          <input type="hidden" name="eid" value="<?= $eid ?>">
          <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
          <input type="hidden" name="back" value="<?= h($self) ?>">
          <button name="action" value="confirm_item" type="submit" class="good small">Confirm</button>
          <button name="action" value="reject_item" type="submit" class="danger small">Not right</button>
        </form>
        <?php else: ?>
        <form method="post" class="inline">
          <input type="hidden" name="action" value="toggle_item">
          <input type="hidden" name="eid" value="<?= $eid ?>">
          <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
          <input type="hidden" name="to" value="<?= $isIn ? 'missing' : 'received' ?>">
          <button type="submit" class="small"><?= $isIn ? 'Mark missing' : 'Mark received' ?></button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="grid2">
  <div class="card flush">
    <div class="card-head"><h2>Emails from this client</h2></div>
    <?php if (!$mails): ?><div class="empty">No emails yet.</div><?php endif; ?>
    <?php foreach ($mails as $m): ?>
      <div class="mail">
        <div class="meta">
          <b><?= h($m['subject']) ?></b>
          <span class="pill <?= $m['processed'] ? 'ok' : 'warn' ?>"><?= $m['processed'] ? 'read' : 'not read yet' ?></span>
        </div>
        <div class="files">Attachments:
          <?php if (!empty($filesByInbox[(int)$m['inbox_id']])): foreach ($filesByInbox[(int)$m['inbox_id']] as $f): ?>
            <?php if ($f['status'] === 'saved'): ?><a href="download.php?id=<?= (int)$f['id'] ?>"><?= h($f['filename']) ?></a>
            <?php else: ?><span class="muted"><?= h($f['filename']) ?> (<?= h($f['status']) ?>)</span><?php endif; ?>
          <?php endforeach; elseif ($m['attachments'] !== ''): ?><?= h($m['attachments']) ?> <span class="muted">(files not saved)</span>
          <?php else: ?>none<?php endif; ?>
        </div>
        <?php if (!empty($m['summary'])): ?><div class="agent"><?= h($m['summary']) ?></div><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <div>
    <div class="card flush">
      <div class="card-head"><h2>Reminders</h2><a class="small" href="drafts.php">Open drafts</a></div>
      <?php if (!$drafts): ?><div class="empty">No reminders written yet.</div><?php endif; ?>
      <?php foreach ($drafts as $d): ?>
        <div class="row">
          <div class="main"><div class="title"><?= h($d['subject']) ?></div><div class="small muted"><?= h($d['created_at']) ?></div></div>
          <span class="pill <?= pill_for_status($d['status']) ?>"><?= h($d['status'] === 'draft' ? 'waiting' : $d['status']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <h3>Email used to match this client's mail</h3>
      <form method="post">
        <input type="hidden" name="action" value="update_email">
        <input type="hidden" name="eid" value="<?= $eid ?>">
        <div class="field"><input type="email" name="email" value="<?= h($cl['email']) ?>" required></div>
        <button type="submit" class="small">Save email</button>
      </form>
    </div>
  </div>
</div>

<div class="card danger-zone">
  <h3>Delete this client</h3>
  <p class="small muted">Removes the client, the checklist, emails, saved files, reminders and notes. This cannot be undone. Make a copy of <code>data/chaser.db</code> first if you are not sure.</p>
  <form method="post" class="actions" onsubmit="return confirm('Delete this client and everything saved for them?');">
    <input type="hidden" name="action" value="delete_client">
    <input type="hidden" name="eid" value="<?= $eid ?>">
    <input type="text" name="confirm_word" placeholder="Type DELETE" autocomplete="off" style="max-width:160px">
    <button type="submit" class="danger">Delete client</button>
  </form>
</div>
<?php page_end(); ?>
