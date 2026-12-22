<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

$old = strtolower($argv[1] ?? '');
$new = strtolower($argv[2] ?? '');
if ($old === '' || $new === '') {
    exit("Usage: php set_email.php old@example.com new@gmail.com\n");
}
$st = get_db()->prepare('UPDATE clients SET email = ? WHERE lower(email) = ?');
$st->execute([$new, $old]);
echo $st->rowCount() . " client updated.\n";