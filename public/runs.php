<?php
declare(strict_types=1);

require __DIR__ . '/layout.php';

$db = get_db();
$id = (int)($_GET['id'] ?? 0);
$run = null;
$steps = [];
if ($id > 0) {
    $st = $db->prepare('SELECT * FROM agent_runs WHERE id = ?');
    $st->execute([$id]);
    $run = $st->fetch();
    if ($run) {
        $ss = $db->prepare('SELECT * FROM agent_steps WHERE run_id = ? ORDER BY step_no');
        $ss->execute([$id]);
        $steps = $ss->fetchAll();
    }
}
$runs = $db->query('SELECT * FROM agent_runs ORDER BY id DESC LIMIT 50')->fetchAll();
$label = ['intake' => 'Read an email', 'draft' => 'Wrote a reminder'];

page_start('Activity', 'runs.php', $db);
?>
<div class="head">
  <div>
    <h1>Activity</h1>
    <p class="sub">A record of everything the assistant did. Runs today: <?= RunLog::runsToday($db) ?> of <?= RunLog::DAILY_LIMIT ?> allowed.</p>
  </div>
</div>

<?php if ($id > 0): ?>
  <p class="small"><a href="runs.php">&larr; All activity</a></p>
  <?php if (!$run): ?>
    <div class="card"><div class="empty">Run not found.</div></div>
  <?php else: ?>
    <div class="card">
      <h2>Run #<?= (int)$run['id'] ?>: <?= h($label[$run['agent']] ?? $run['agent']) ?></h2>
      <p class="muted small">
        <?= h($run['ref_type']) ?> #<?= (int)$run['ref_id'] ?> &middot; <?= (int)$run['duration_ms'] ?> ms &middot;
        tokens in <?= (int)$run['input_tokens'] ?>, out <?= (int)$run['output_tokens'] ?> &middot; <?= h($run['created_at']) ?> UTC
      </p>
      <p><?= h($run['summary']) ?></p>
    </div>
    <div class="card flush">
      <div class="card-head"><h2>Steps</h2></div>
      <table class="t">
        <tr><th>#</th><th>Tool</th><th>Input</th><th>Result</th></tr>
        <?php foreach ($steps as $s): ?>
        <tr>
          <td><?= (int)$s['step_no'] ?></td>
          <td><b><?= h($s['tool']) ?></b><br><span class="pill <?= $s['ok'] ? 'ok' : 'bad' ?>"><?= $s['ok'] ? 'ok' : 'rejected' ?></span></td>
          <td><pre class="mono"><?= h((string)($s['input'] ?? '')) ?></pre></td>
          <td><pre class="mono"><?= h($s['result']) ?></pre></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>
  <?php endif; ?>
<?php else: ?>
  <div class="card flush">
    <?php if (!$runs): ?>
      <div class="empty">Nothing yet. Runs appear after the assistant reads an email or writes a reminder.</div>
    <?php else: ?>
    <table class="t">
      <tr><th>Run</th><th>What it did</th><th>On</th><th>Result</th><th>Tokens in / out</th><th>Time</th><th>When (UTC)</th></tr>
      <?php foreach ($runs as $r): ?>
      <tr>
        <td><a href="runs.php?id=<?= (int)$r['id'] ?>">#<?= (int)$r['id'] ?></a></td>
        <td><?= h($label[$r['agent']] ?? $r['agent']) ?></td>
        <td class="small"><?= h($r['ref_type']) ?> #<?= (int)$r['ref_id'] ?></td>
        <td><span class="pill <?= pill_for_status((string)$r['status']) ?>"><?= h($r['status']) ?></span></td>
        <td class="small"><?= (int)$r['input_tokens'] ?> / <?= (int)$r['output_tokens'] ?></td>
        <td class="small"><?= (int)$r['duration_ms'] ?> ms</td>
        <td class="small"><?= h($r['created_at']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php page_end(); ?>
