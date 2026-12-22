<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../src/AttachmentStore.php';

$db = get_db();
$st = $db->prepare("SELECT inbox_id, filename, stored_name FROM attachments WHERE id = ? AND status = 'saved'");
$st->execute([(int)($_GET['id'] ?? 0)]);
$a = $st->fetch();
$path = $a ? AttachmentStore::path((int)$a['inbox_id'], (string)$a['stored_name']) : null;

if (!$path) {
    http_response_code(404);
    echo 'File not found.';
    exit;
}

$name = str_replace(['"', "\r", "\n", '\\'], '_', AttachmentStore::safeName((string)$a['filename']));
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
