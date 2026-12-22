<?php
declare(strict_types=1);

set_time_limit(0);
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/db.php';
require __DIR__ . '/src/IntakeAgent.php';

use Anthropic\Client;

$config = require __DIR__ . '/config.php';
$client = new Client(apiKey: $config['anthropic_api_key']);
$db = get_db();
$agent = new IntakeAgent($client, $db);

$emails = $db->query('SELECT * FROM inbox WHERE processed = 0 ORDER BY id')->fetchAll();
if (!$emails) {
    echo "Nothing to process.\n";
    exit;
}

foreach ($emails as $m) {
    echo str_repeat('-', 72), "\n";
    echo "Email #{$m['id']} from {$m['from_email']}: {$m['subject']}\n";
    echo 'Attachments: ' . ($m['attachments'] !== '' ? $m['attachments'] : '(none)') . "\n";

    try {
        $r = $agent->process($m);
    } catch (Throwable $e) {
        echo 'ERROR: ' . $e->getMessage() . "\n";
        continue;
    }

    foreach ($r['steps'] as $s) {
        printf("  [%s] %s %s -> %s\n", $s['ok'] ? 'ok' : 'REJECTED', $s['tool'], mb_substr($s['input'], 0, 70), mb_substr($s['result'], 0, 90));
    }
    echo "Summary: {$r['summary']}\n";
    echo "({$r['status']}, tokens in {$r['input_tokens']}, out {$r['output_tokens']})\n";

    $db->prepare('UPDATE inbox SET processed = 1 WHERE id = ?')->execute([(int)$m['id']]);
}
echo "\nDone. Refresh the dashboard to see the changes.\n";