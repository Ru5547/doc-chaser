<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

$db = get_db();
$want = ['clients', 'services', 'service_items', 'engagements', 'engagement_services', 'checklist_items'];
foreach ($db->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll() as $t) {
    if (in_array($t['name'], $want, true)) {
        echo $t['sql'], ";\n\n";
    }
}
