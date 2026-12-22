<?php
declare(strict_types=1);

require __DIR__ . '/layout.php';

$db = get_db();
$rows = [];
try {
    $rows = $db->query(
        "SELECT n.kind, n.detail, n.promised_date, n.created_at AS noted, k.item, k.status AS item_status, e.id AS eid, c.*
         FROM item_notes n
         JOIN checklist_items k ON k.id = n.item_id
         JOIN engagements e ON e.id = k.engagement_id
         JOIN clients c ON c.id = e.client_id
         ORDER BY n.id DESC"
    )->fetchAll();
} catch (Throwable $e) {
}

page_start('Client updates', 'notes.php', $db);
?>
<div class="head">
  <div>
    <h1>Client updates</h1>
    <p class="sub">What clients told us in their emails, such as "I will send it next week" or "I cannot find it". A note never ticks a document.</p>
  </div>
</div>

<div class="card flush">
  <?php if (!$rows): ?>
    <div class="empty">No updates yet. They appear after the assistant reads a client reply.</div>
  <?php else: ?>
  <table class="t">
    <tr><th>Client</th><th>Document</th><th>Client said</th><th>Detail</th><th>Document now</th></tr>
    <?php foreach ($rows as $r): ?>
    <tr>
      <td><a class="name" href="client.php?id=<?= (int)$r['eid'] ?>"><?= h(client_name($r)) ?></a></td>
      <td><?= h($r['item']) ?></td>
      <td>
        <?php if ($r['kind'] === 'will_send'): ?>
          <span class="pill brand">Will send<?= $r['promised_date'] ? ' by ' . h($r['promised_date']) : '' ?></span>
        <?php else: ?>
          <span class="pill bad">Cannot find it</span>
        <?php endif; ?>
      </td>
      <td class="small"><?= h($r['detail']) ?></td>
      <td><span class="pill <?= $r['item_status'] === 'received' ? 'ok' : 'warn' ?>"><?= $r['item_status'] === 'received' ? 'Received' : 'Missing' ?></span></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php page_end(); ?>
