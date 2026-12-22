<?php
declare(strict_types=1);

@mkdir(__DIR__ . '/data');
$db = new PDO('sqlite:' . __DIR__ . '/data/chaser.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');

$db->exec("
CREATE TABLE IF NOT EXISTS services (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE
);
CREATE TABLE IF NOT EXISTS service_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    service_id INTEGER NOT NULL REFERENCES services(id),
    item TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    email TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS engagements (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id INTEGER NOT NULL REFERENCES clients(id),
    tax_year INTEGER NOT NULL,
    due_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'open'
);
CREATE TABLE IF NOT EXISTS engagement_services (
    engagement_id INTEGER NOT NULL REFERENCES engagements(id),
    service_id INTEGER NOT NULL REFERENCES services(id),
    PRIMARY KEY (engagement_id, service_id)
);
CREATE TABLE IF NOT EXISTS checklist_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    engagement_id INTEGER NOT NULL REFERENCES engagements(id),
    item TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'missing',
    received_at TEXT,
    note TEXT
);
CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    engagement_id INTEGER NOT NULL REFERENCES engagements(id),
    direction TEXT NOT NULL,
    subject TEXT,
    body TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'draft',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
");

if ((int)$db->query('SELECT COUNT(*) FROM clients')->fetchColumn() > 0) {
    echo "Already set up. Delete data/chaser.db to start again.\n";
    exit;
}

// SAMPLE service catalog. Edit these to match your practice.
$services = [
    'US individual return (1040)' => [
        'Prior-year return', 'W-2 or 1099 forms', 'Bank interest and dividend slips',
        'Mortgage interest statement', 'Charity receipts',
    ],
    'Foreign bank account reporting (FBAR)' => [
        'List of foreign accounts', 'Highest balance for each account', 'Year-end statements for each account',
    ],
    'Rental property reporting' => [
        'Rental income summary', 'Rental expense receipts', 'Property tax bill',
        'Mortgage interest statement', 'Closing statement (first year only)',
    ],
    'US corporate return (1120)' => [
        'Trial balance', 'Bank statements', 'Prior-year return', 'Payroll summary',
        'Loan statements', 'Shareholder list',
    ],
    'Foreign subsidiary reporting (Form 5471)' => [
        'Ownership chart', 'Foreign year-end trial balance', 'Foreign financial statements', 'Prior-year Form 5471',
    ],
];

$svcId = [];
$addSvc  = $db->prepare('INSERT INTO services (name) VALUES (?)');
$addItem = $db->prepare('INSERT INTO service_items (service_id, item) VALUES (?, ?)');
foreach ($services as $name => $items) {
    $addSvc->execute([$name]);
    $id = (int)$db->lastInsertId();
    $svcId[$name] = $id;
    foreach ($items as $it) {
        $addItem->execute([$id, $it]);
    }
}

// FAKE clients. The last number is how many documents they have already sent.
$clients = [
    ['Demo Client A', 'a@example.com', ['US individual return (1040)'], '2026-04-15', 2],
    ['Demo Client B', 'b@example.com', ['US individual return (1040)', 'Foreign bank account reporting (FBAR)'], '2026-04-15', 0],
    ['Demo Client C', 'c@example.com', ['US individual return (1040)', 'Rental property reporting'], '2026-04-15', 4],
    ['Demo Client D', 'd@example.com', ['US corporate return (1120)', 'Foreign subsidiary reporting (Form 5471)'], '2026-04-15', 3],
    ['Demo Client E', 'e@example.com', ['US corporate return (1120)'], '2026-03-15', 6],
];

$addClient = $db->prepare('INSERT INTO clients (name, email) VALUES (?, ?)');
$addEng    = $db->prepare('INSERT INTO engagements (client_id, tax_year, due_date) VALUES (?, 2025, ?)');
$addEngSvc = $db->prepare('INSERT INTO engagement_services (engagement_id, service_id) VALUES (?, ?)');
$getItems  = $db->prepare('SELECT item FROM service_items WHERE service_id = ? ORDER BY id');
$addCheck  = $db->prepare('INSERT INTO checklist_items (engagement_id, item, status, received_at) VALUES (?, ?, ?, ?)');

foreach ($clients as [$name, $email, $svcNames, $due, $receivedCount]) {
    $addClient->execute([$name, $email]);
    $clientId = (int)$db->lastInsertId();
    $addEng->execute([$clientId, $due]);
    $engId = (int)$db->lastInsertId();

    $seen = [];   // a document needed by two services is asked for once
    $n = 0;
    foreach ($svcNames as $svcName) {
        $addEngSvc->execute([$engId, $svcId[$svcName]]);
        $getItems->execute([$svcId[$svcName]]);
        foreach ($getItems->fetchAll(PDO::FETCH_COLUMN) as $item) {
            if (isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $got = $n++ < $receivedCount;
            $addCheck->execute([$engId, $item, $got ? 'received' : 'missing', $got ? '2026-01-20' : null]);
        }
    }
}

echo "Done. Fake clients added.\n\n";
$rows = $db->query("
    SELECT c.name, e.due_date,
      (SELECT group_concat(s.name, ' + ') FROM engagement_services es
         JOIN services s ON s.id = es.service_id WHERE es.engagement_id = e.id) AS services,
      (SELECT COUNT(*) FROM checklist_items i WHERE i.engagement_id = e.id AND i.status = 'received') AS received,
      (SELECT COUNT(*) FROM checklist_items i WHERE i.engagement_id = e.id AND i.status = 'missing') AS missing
    FROM engagements e JOIN clients c ON c.id = e.client_id
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    printf("%s | due %s | received %d, missing %d\n    %s\n", $r['name'], $r['due_date'], $r['received'], $r['missing'], $r['services']);
}