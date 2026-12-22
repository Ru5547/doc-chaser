<?php
declare(strict_types=1);

// Removes the sample clients ("Demo Client ...") so you can add real ones.
//   php remove_demo.php          shows what would be removed (changes nothing)
//   php remove_demo.php --yes    makes a backup, then removes them
require __DIR__ . '/db.php';
require __DIR__ . '/src/Schema.php';
require __DIR__ . '/src/ClientSetup.php';

$db = get_db();
$nameCol = Schema::pick($db, 'clients', ['name', 'client_name']);
if (!$nameCol) {
    exit("Could not find the client name column. Run: php show_schema.php\n");
}

$rows = $db->query("SELECT id, {$nameCol} AS n, email FROM clients WHERE {$nameCol} LIKE 'Demo Client%' ORDER BY id")->fetchAll();
if (!$rows) {
    exit("No demo clients found. Nothing to do.\n");
}

echo "Demo clients found:\n";
foreach ($rows as $r) {
    echo "  #{$r['id']}  {$r['n']}  <{$r['email']}>\n";
}

if (!in_array('--yes', $argv, true)) {
    exit("\nNothing was changed. To remove them, run:  php remove_demo.php --yes\n");
}

$dbFile = __DIR__ . '/data/chaser.db';
$backup = __DIR__ . '/data/chaser.backup-' . date('Ymd-His') . '.db';
if (!copy($dbFile, $backup)) {
    exit("Could not make a backup, so nothing was removed.\n");
}
echo "\nBackup saved: {$backup}\n";

foreach ($rows as $r) {
    ClientSetup::delete($db, (int)$r['id']);
    echo "Removed #{$r['id']} {$r['n']}\n";
}
// Mail from unknown senders was only a list for the Inbox page.
try {
    $db->exec('DELETE FROM unmatched_mail');
} catch (Throwable $e) {
}
echo "Done. Add your real clients on the Clients page.\n";
