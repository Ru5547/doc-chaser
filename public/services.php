<?php
declare(strict_types=1);

require __DIR__ . '/layout.php';

$db = get_db();
$nameCol = Schema::pick($db, 'services', ['name', 'title', 'label']);
$itemCol = Schema::pick($db, 'service_items', ['item', 'name', 'title', 'label']);
$svcCol = Schema::pick($db, 'service_items', ['service_id']);
if (!$nameCol || !$itemCol || !$svcCol) {
    page_start('Services', 'services.php', $db);
    echo '<div class="card"><h1>Services</h1><p>The service tables look different from what this page expects. Run <code>php show_schema.php</code> and send me the output.</p></div>';
    page_end();
    exit;
}

/** Splits the text box into clean, unique lines. */
function lines_of(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/', $text) ?: [] as $l) {
        $l = trim(preg_replace('/\s+/', ' ', $l) ?? '');
        if ($l !== '' && mb_strlen($l) <= 150 && !in_array(mb_strtolower($l), array_map('mb_strtolower', $out), true)) {
            $out[] = $l;
        }
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_service') {
        $name = trim((string)($_POST['name'] ?? ''));
        $docs = lines_of((string)($_POST['items'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            flash('Enter a service name (up to 80 letters).', 'bad');
        } elseif (!$docs) {
            flash('List at least one document.', 'bad');
        } elseif (q1($db, "SELECT COUNT(*) FROM services WHERE lower({$nameCol}) = ?", [mb_strtolower($name)]) > 0) {
            flash('A service with that name already exists.', 'bad');
        } else {
            try {
                $db->beginTransaction();
                $db->prepare("INSERT INTO services ({$nameCol}) VALUES (?)")->execute([$name]);
                $sid = (int)$db->lastInsertId();
                $ins = $db->prepare("INSERT INTO service_items ({$svcCol}, {$itemCol}) VALUES (?, ?)");
                foreach ($docs as $d) {
                    $ins->execute([$sid, $d]);
                }
                $db->commit();
                flash('Added the service "' . $name . '".');
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                flash('Could not add the service: ' . $e->getMessage(), 'bad');
            }
        }
        go('services.php');
    }

    if ($action === 'save_service') {
        $sid = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $docs = lines_of((string)($_POST['items'] ?? ''));
        if (q1($db, 'SELECT COUNT(*) FROM services WHERE id = ?', [$sid]) !== 1) {
            flash('That service does not exist.', 'bad');
        } elseif ($name === '' || mb_strlen($name) > 80) {
            flash('Enter a service name (up to 80 letters).', 'bad');
        } elseif (!$docs) {
            flash('A service needs at least one document.', 'bad');
        } elseif (q1($db, "SELECT COUNT(*) FROM services WHERE lower({$nameCol}) = ? AND id != ?", [mb_strtolower($name), $sid]) > 0) {
            flash('Another service already has that name.', 'bad');
        } else {
            try {
                $db->beginTransaction();
                $db->prepare("UPDATE services SET {$nameCol} = ? WHERE id = ?")->execute([$name, $sid]);
                $have = $db->prepare("SELECT id, {$itemCol} FROM service_items WHERE {$svcCol} = ?");
                $have->execute([$sid]);
                $keep = [];
                foreach ($have->fetchAll(PDO::FETCH_NUM) as [$iid, $txt]) {
                    if (in_array($txt, $docs, true) && !isset($keep[$txt])) {
                        $keep[$txt] = true;
                    } else {
                        $db->prepare('DELETE FROM service_items WHERE id = ?')->execute([(int)$iid]);
                    }
                }
                $ins = $db->prepare("INSERT INTO service_items ({$svcCol}, {$itemCol}) VALUES (?, ?)");
                foreach ($docs as $d) {
                    if (!isset($keep[$d])) {
                        $ins->execute([$sid, $d]);
                    }
                }
                $db->commit();
                flash('Saved "' . $name . '". Clients you add from now on get this list. Existing clients keep theirs.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                flash('Could not save: ' . $e->getMessage(), 'bad');
            }
        }
        go('services.php');
    }

    if ($action === 'delete_service') {
        $sid = (int)($_POST['id'] ?? 0);
        if (q1($db, 'SELECT COUNT(*) FROM engagement_services WHERE service_id = ?', [$sid]) > 0) {
            flash('A client uses this service, so it cannot be deleted. You can rename it or change its documents.', 'bad');
        } else {
            $db->prepare("DELETE FROM service_items WHERE {$svcCol} = ?")->execute([$sid]);
            $db->prepare('DELETE FROM services WHERE id = ?')->execute([$sid]);
            flash('Service deleted.');
        }
        go('services.php');
    }
}

$services = $db->query("SELECT id, {$nameCol} AS label FROM services ORDER BY id")->fetchAll();
$items = [];
foreach ($db->query("SELECT {$svcCol} AS sid, {$itemCol} AS item FROM service_items ORDER BY id")->fetchAll() as $r) {
    $items[(int)$r['sid']][] = (string)$r['item'];
}

page_start('Services', 'services.php', $db);
?>
<div class="head">
  <div>
    <h1>Services</h1>
    <p class="sub">Each service has a list of documents. When you add a client, the lists of their services become their checklist. Change a list here and it applies to clients added afterwards. Write <code>{year}</code> in a name and it becomes the client's tax year, for example <code>Charity receipts (file name: Charity_{year}.pdf)</code>.</p>
  </div>
</div>

<?php foreach ($services as $s): $sid = (int)$s['id']; $used = q1($db, 'SELECT COUNT(*) FROM engagement_services WHERE service_id = ?', [$sid]); ?>
<div class="card svc-edit">
  <form method="post">
    <input type="hidden" name="id" value="<?= $sid ?>">
    <div class="field"><label>Service name</label><input type="text" name="name" value="<?= h((string)$s['label']) ?>" required></div>
    <div class="field">
      <label>Documents (one per line)</label>
      <textarea name="items" rows="<?= max(4, count($items[$sid] ?? []) + 1) ?>"><?= h(implode("\n", $items[$sid] ?? [])) ?></textarea>
    </div>
    <div class="actions">
      <button name="action" value="save_service" type="submit" class="primary">Save</button>
      <?php if ($used === 0): ?>
        <button name="action" value="delete_service" type="submit" class="danger" onclick="return confirm('Delete this service?');">Delete</button>
      <?php else: ?>
        <span class="small muted">Used by <?= $used ?> client<?= $used === 1 ? '' : 's' ?></span>
      <?php endif; ?>
    </div>
  </form>
</div>
<?php endforeach; ?>

<div class="card svc-edit" id="add">
  <h2>Add a service</h2>
  <form method="post">
    <input type="hidden" name="action" value="add_service">
    <div class="field"><label>Service name</label><input type="text" name="name" required></div>
    <div class="field"><label>Documents (one per line)</label><textarea name="items" rows="6"></textarea></div>
    <button type="submit" class="primary">Add service</button>
  </form>
</div>
<?php page_end(); ?>
