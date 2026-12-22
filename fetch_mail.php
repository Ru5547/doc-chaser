<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/db.php';
require __DIR__ . '/src/MailFetcher.php';

$config = require __DIR__ . '/config.php';
if (empty($config['imap']['username']) || empty($config['imap']['password'])) {
    exit("Add the 'imap' settings to config.php first.\n");
}

$dry = in_array('--dry', $argv, true);
echo $dry ? "DRY RUN: nothing will be saved.\n\n" : "Fetching mail...\n\n";

try {
    $r = (new MailFetcher(get_db(), $config['imap']))->fetch($dry);
} catch (Throwable $e) {
    exit('ERROR: ' . $e->getMessage() . "\n");
}

foreach ($r['rows'] as [$status, $from, $subject, $files]) {
    printf("[%s]\n  From: %s\n  Subject: %s\n  Attachments: %s\n", $status, $from, $subject, $files !== '' ? $files : '(none)');
}
echo "\nSeen {$r['seen']}, " . ($dry ? 'would import' : 'imported') . " {$r['imported']}, already saved {$r['duplicate']}, unknown sender {$r['unmatched']}.\n";
if (!$dry && $r['imported'] > 0) {
    echo "Next: php process_inbox.php (or click the button on the Inbox page).\n";
}