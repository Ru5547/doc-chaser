<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../src/Schema.php';
require_once __DIR__ . '/../src/RunLog.php';
require_once __DIR__ . '/../src/Pipeline.php';
require_once __DIR__ . '/../src/AttachmentStore.php';
require_once __DIR__ . '/../src/Outbox.php';
require_once __DIR__ . '/../src/ClientSetup.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

const APP_NAME = 'DocChaser';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function app_config(): array
{
    static $c = null;
    if ($c === null) {
        $c = require __DIR__ . '/../config.php';
    }
    return $c;
}

/** One number from one query. Returns 0 if the query fails (for example a table is missing). */
function q1(PDO $db, string $sql, array $params = []): int
{
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function go(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function client_name(array $r): string
{
    return (string)($r['name'] ?? $r['client_name'] ?? $r['email'] ?? 'Client');
}

function services_for(PDO $db, int $engId): array
{
    $nameCol = Schema::pick($db, 'services', ['name', 'title', 'label']);
    if (!$nameCol) {
        return [];
    }
    try {
        $st = $db->prepare("SELECT s.{$nameCol} FROM engagement_services es JOIN services s ON s.id = es.service_id WHERE es.engagement_id = ? ORDER BY s.id");
        $st->execute([$engId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [];
    }
}

/** Buttons that appear on several pages: "Check mail now" and "Mark as handled". */
function handle_common_posts(PDO $db): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    $back = (string)($_POST['back'] ?? 'index.php');
    if (!preg_match('/^(index|inbox|drafts|clients|client|notes|runs|services)\.php(\?id=\d+)?$/', $back)) {
        $back = 'index.php';
    }

    if ($action === 'check_mail') {
        set_time_limit(0);
        foreach (Pipeline::messages(Pipeline::checkMail($db, app_config())) as [$type, $msg]) {
            flash($msg, $type);
        }
        go($back);
    }
    if ($action === 'confirm_item' || $action === 'reject_item') {
        $id = (int)($_POST['item_id'] ?? 0);
        if ($action === 'confirm_item') {
            $n = $db->prepare("UPDATE checklist_items SET confirmed = 1, confirmed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'received' AND confirmed = 0");
            $n->execute([$id]);
            flash($n->rowCount() ? 'Confirmed. The document now counts as received.' : 'That item was already checked.', $n->rowCount() ? 'ok' : 'info');
        } else {
            $n = $db->prepare("UPDATE checklist_items SET status = 'missing', received_at = NULL, note = NULL, confirmed = 1, evidence_inbox_id = NULL WHERE id = ? AND status = 'received' AND confirmed = 0");
            $n->execute([$id]);
            flash($n->rowCount() ? 'Put back as missing.' : 'That item was already checked.', $n->rowCount() ? 'ok' : 'info');
        }
        go($back);
    }
    if ($action === 'resolve_flag') {
        $db->prepare('UPDATE review_flags SET resolved_at = CURRENT_TIMESTAMP WHERE id = ? AND resolved_at IS NULL')
            ->execute([(int)($_POST['id'] ?? 0)]);
        flash('Marked as handled.');
        go($back);
    }
}

function page_start(string $title, string $active, PDO $db): void
{
    $drafts = q1($db, "SELECT COUNT(*) FROM drafts WHERE status = 'draft'");
    $flags = q1($db, 'SELECT COUNT(*) FROM review_flags WHERE resolved_at IS NULL');
    $nav = [
        'index.php' => ['Dashboard', 0],
        'clients.php' => ['Clients', 0],
        'inbox.php' => ['Inbox', $flags],
        'drafts.php' => ['Drafts', $drafts],
        'notes.php' => ['Client updates', 0],
        'services.php' => ['Services', 0],
        'runs.php' => ['Activity', 0],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> - <?= APP_NAME ?></title>
<link rel="stylesheet" href="app.css">
</head>
<body>
<header class="top">
  <div class="wrap">
    <a class="logo" href="index.php">
      <svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#2f6fa5"/><path d="M9 7h9l5 5v13H9z" fill="#fff"/><path d="M12.5 19l2.5 2.5 5-5.5" fill="none" stroke="#2f6fa5" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
      <?= APP_NAME ?> <small>missing-document assistant</small>
    </a>
    <nav>
      <?php foreach ($nav as $file => [$label, $count]): ?>
        <a href="<?= $file ?>" class="<?= $file === $active ? 'active' : '' ?>">
          <?= h($label) ?><?php if ($count > 0): ?> <span class="badge"><?= $count ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
  </div>
</header>
<main class="wrap">
<?php
    foreach ($_SESSION['flash'] ?? [] as [$type, $msg]) {
        echo '<div class="flash ' . h($type) . '">' . h($msg) . '</div>';
    }
    $_SESSION['flash'] = [];
}

function page_end(): void
{
    ?>
</main>
<footer class="wrap">
  The assistant sorts mail and drafts reminders. A person approves every message and confirms every ticked document.
</footer>
<script>
document.querySelectorAll('form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.textContent = f.dataset.busy; }
  });
});
</script>
</body>
</html>
<?php
}

function pill_for_status(string $status): string
{
    return match ($status) {
        'received', 'approved', 'saved', 'done', 'sent' => 'ok',
        'draft', 'new' => 'warn',
        'rejected', 'error' => 'bad',
        default => '',
    };
}

function progress(int $got, int $total): string
{
    $pct = $total > 0 ? (int)round($got / $total * 100) : 0;
    $cls = ($total > 0 && $got === $total) ? 'bar done' : 'bar';
    return '<div class="' . $cls . '"><i style="width:' . $pct . '%"></i></div>';
}
