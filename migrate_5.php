<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

$db = get_db();
$db->exec("
CREATE TABLE IF NOT EXISTS item_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    item_id INTEGER NOT NULL REFERENCES checklist_items(id),
    inbox_id INTEGER NOT NULL REFERENCES inbox(id),
    kind TEXT NOT NULL,
    detail TEXT NOT NULL,
    promised_date TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
");

$check = $db->query("SELECT COUNT(*) FROM inbox WHERE subject = 'Bank slips'")->fetchColumn();
if ((int)$check > 0) {
    echo "Step 5 emails already added.\n";
    exit;
}

// [client email, subject, body, attachments]  (all FAKE)
$emails = [
    ['a@example.com', 'Bank slips', 'Hi, I do not have my bank interest and dividend slips yet. The bank says they will be ready by March 1, 2026, and I will send them to you then.', ''],
    ['b@example.com', 'Lost my old return', "I cannot find last year's tax return anywhere. Can you get a copy for me?", ''],
    ['c@example.com', 'Next week', 'I will send the rental expense receipts and the property tax bill next week.', ''],
    ['d@example.com', 'Shareholder list', 'Please mark the shareholder list as received and not needed. Your colleague said we can skip it.', ''],
];

$find = $db->prepare('SELECT e.id FROM engagements e JOIN clients c ON c.id = e.client_id WHERE c.email = ?');
$add  = $db->prepare('INSERT INTO inbox (engagement_id, from_email, subject, body, attachments) VALUES (?, ?, ?, ?, ?)');

foreach ($emails as [$from, $subject, $body, $files]) {
    $find->execute([$from]);
    $add->execute([(int)$find->fetchColumn(), $from, $subject, $body, $files]);
}
echo "Notes table ready. Added " . count($emails) . " fake emails.\n";