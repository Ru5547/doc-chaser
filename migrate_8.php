<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

$db = get_db();
$cols = array_column($db->query('PRAGMA table_info(inbox)')->fetchAll(), 'name');
if (!in_array('message_id', $cols, true)) {
    $db->exec('ALTER TABLE inbox ADD COLUMN message_id TEXT');
}
$db->exec("
CREATE UNIQUE INDEX IF NOT EXISTS idx_inbox_message_id ON inbox(message_id);
CREATE TABLE IF NOT EXISTS unmatched_mail (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    message_id TEXT NOT NULL UNIQUE,
    from_email TEXT NOT NULL,
    subject TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
");
echo "Mail tables ready.\n";