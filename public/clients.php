<?php
declare(strict_types=1);

require __DIR__ . '/layout.php';
require_once __DIR__ . '/../src/ClientSetup.php';

$db = get_db();

$old = [
    'name' => trim((string)($_POST['name'] ?? '')),
    'email' => strtolower(trim((string)($_POST['email'] ?? ($_GET['email'] ?? '')))),
    'tax_year' => (string)($_POST['tax_year'] ?? (date('Y') - 1)),
    'due_date' => (string)($_POST['due_date'] ?? ((int)date('Y') . '-04-15')),
    'services' => array_map('intval', (array)($_POST['services'] ?? [])),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_client') {
    $year = (int)$old['tax_year'];
    $d = DateTime::createFromFormat('!Y-m-d', $old['due_date']);
    $errors = [];

    if ($old['name'] === '' || mb_strlen($old['name']) > 120) {
        $errors[] = 'Enter the client name (up to 120 letters).';
    }
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    } elseif (q1($db, 'SELECT COUNT(*) FROM clients WHERE lower(email) = ?', [$old['email']]) > 0) {
        $errors[] = 'A client with this email already exists.';
    }
    if ($year < 2000 || $year > 2100) {
        $errors[] = 'Enter a tax year like 2025.';
    }
    if (!$d || $d->format('Y-m-d') !== $old['due_date']) {
        $errors[] = 'Enter a real due date.';
    }
    $svc = array_values(array_unique($old['services']));
    if (!$svc) {
        $errors[] = 'Pick at least one service.';
    } else {
        $in = implode(',', $svc);
        if (q1($db, "SELECT COUNT(*) FROM services WHERE id IN ({$in})") !== count($svc)) {
            $errors[] = 'One of the services you picked does not exist.';
        }
    }

    if (!$errors) {
        try {
            $engId = ClientSetup::create($db, $old['name'], $old['email'], $year, $old['due_date'], $svc);
            flash('Added ' . $old['name'] . '. Emails from ' . $old['email'] . ' will now be matched to this client.');
            go('client.php?id=' . $engId);
        } catch (Throwable $e) {
            flash('Could not add the client: ' . $e->getMessage(), 'bad');
        }
    } else {
        foreach ($errors as $e) {
            flash($e, 'bad');
        }
    }
}

$clients = $db->query(
    "SELECT e.id AS eid, e.tax_year, c.*,
        (SELECT COUNT(*) FROM checklist_items k WHERE k.engagement_id = e.id) AS total,
        (SELECT COUNT(*) FROM checklist_items k WHERE k.engagement_id = e.id AND k.status = 'received' AND k.confirmed = 1) AS got
     FROM engagements e JOIN clients c ON c.id = e.client_id ORDER BY c.id"
)->fetchAll();

$nameCol = Schema::pick($db, 'services', ['name', 'title', 'label']);
$itemSvc = Schema::pick($db, 'service_items', ['service_id']);
$services = [];
if ($nameCol) {
    $count = $itemSvc ? "(SELECT COUNT(*) FROM service_items si WHERE si.{$itemSvc} = s.id)" : '0';
    $services = $db->query("SELECT s.id, s.{$nameCol} AS label, {$count} AS n FROM services s ORDER BY s.id")->fetchAll();
}

page_start('Clients', 'clients.php', $db);
?>
<div class="head">
  <div>
    <h1>Clients</h1>
    <p class="sub">Each client has one or more services. The services decide which documents we ask for.</p>
  </div>
</div>

<div class="grid-form">
  <div class="card flush">
    <div class="card-head"><h2>All clients</h2></div>
    <?php if (!$clients): ?>
      <div class="empty">No clients yet. Use the form to add one.</div>
    <?php else: ?>
    <table class="t">
      <tr><th>Client</th><th>Tax year</th><th>Progress</th></tr>
      <?php foreach ($clients as $c): ?>
      <tr>
        <td>
          <a class="name" href="client.php?id=<?= (int)$c['eid'] ?>"><?= h(client_name($c)) ?></a><br>
          <span class="small muted"><?= h($c['email']) ?></span>
        </td>
        <td><?= h((string)$c['tax_year']) ?></td>
        <td class="progress-cell"><?= progress((int)$c['got'], (int)$c['total']) ?><span class="small muted"><?= (int)$c['got'] ?> of <?= (int)$c['total'] ?></span></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>

  <div class="card" id="add">
    <h2>Add a client</h2>
    <form method="post" action="clients.php#add">
      <input type="hidden" name="action" value="add_client">
      <div class="field">
        <label for="name">Client name</label>
        <input type="text" id="name" name="name" value="<?= h($old['name']) ?>" required>
      </div>
      <div class="field">
        <label for="email">Client email</label>
        <input type="email" id="email" name="email" value="<?= h($old['email']) ?>" required>
        <div class="hint">Use the address the client really writes from. Mail from this address is matched to this client. Mail from any other address is ignored.</div>
      </div>
      <div class="field">
        <label for="tax_year">Tax year</label>
        <input type="number" id="tax_year" name="tax_year" value="<?= h($old['tax_year']) ?>" min="2000" max="2100" required>
      </div>
      <div class="field">
        <label for="due_date">Due date</label>
        <input type="date" id="due_date" name="due_date" value="<?= h($old['due_date']) ?>" required>
      </div>
      <div class="field">
        <label>Services</label>
        <?php if (!$services): ?>
          <div class="hint">No services found in the database.</div>
        <?php endif; ?>
        <?php foreach ($services as $s): ?>
          <label class="check">
            <input type="checkbox" name="services[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $old['services'], true) ? 'checked' : '' ?>>
            <span><b><?= h((string)$s['label']) ?></b><br><span class="small muted"><?= (int)$s['n'] ?> documents</span></span>
          </label>
        <?php endforeach; ?>
        <div class="hint">A document asked for by two services is listed once.</div>
      </div>
      <button type="submit" class="primary">Add client</button>
    </form>
  </div>
</div>
<?php page_end(); ?>
