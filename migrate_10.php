<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

$db = get_db();

function add_col(PDO $db, string $table, string $col, string $def): void
{
    $cols = array_column($db->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
    if (!in_array($col, $cols, true)) {
        $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
    }
}

// 1. A ticked document stays "to check" until you confirm it. Old rows count as confirmed.
add_col($db, 'checklist_items', 'confirmed', 'INTEGER NOT NULL DEFAULT 1');
add_col($db, 'checklist_items', 'confirmed_at', 'TEXT');
add_col($db, 'checklist_items', 'evidence_inbox_id', 'INTEGER');

// 2. Sending
add_col($db, 'drafts', 'sent_at', 'TEXT');
add_col($db, 'drafts', 'send_error', 'TEXT');

// 3. Saved attachments (the files themselves live in data/attachments, outside the web folder)
$db->exec("
CREATE TABLE IF NOT EXISTS attachments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    inbox_id INTEGER NOT NULL REFERENCES inbox(id),
    filename TEXT NOT NULL,
    stored_name TEXT,
    size INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_attachments_inbox ON attachments(inbox_id);
");

echo "Ready: confirm step, saved attachments and sending.\n";
