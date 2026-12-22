<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

$db = get_db();
$cols = array_column($db->query('PRAGMA table_info(review_flags)')->fetchAll(), 'name');
if (!in_array('resolved_at', $cols, true)) {
    $db->exec('ALTER TABLE review_flags ADD COLUMN resolved_at TEXT');
}
echo "Flags can now be marked as handled.\n";
