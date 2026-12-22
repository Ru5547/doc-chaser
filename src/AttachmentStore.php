<?php
declare(strict_types=1);

/**
 * Saves client attachments to disk, outside the web folder.
 * Rules live here in code: file types, size, count, safe names.
 */
final class AttachmentStore
{
    public const MAX_FILE = 25 * 1024 * 1024;   // 25 MB per file
    public const MAX_FILES = 15;                // per email
    private const OK_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'rtf', 'odt', 'ods',
                            'jpg', 'jpeg', 'png', 'gif', 'heic', 'tif', 'tiff', 'zip'];

    public static function baseDir(): string
    {
        return dirname(__DIR__) . '/data/attachments';
    }

    /** $files is a list of [original name, content or null]. Returns how many were saved. */
    public static function saveAll(PDO $db, int $inboxId, array $files): int
    {
        $ins = $db->prepare('INSERT INTO attachments (inbox_id, filename, stored_name, size, status) VALUES (?, ?, ?, ?, ?)');
        $saved = 0;
        $n = 0;

        foreach ($files as [$name, $content]) {
            $n++;
            $name = mb_substr(trim((string)$name), 0, 200);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $size = is_string($content) ? strlen($content) : 0;

            if ($n > self::MAX_FILES) {
                $ins->execute([$inboxId, $name, null, $size, 'skipped: too many files']);
                continue;
            }
            if (!in_array($ext, self::OK_EXT, true)) {
                $ins->execute([$inboxId, $name, null, $size, 'skipped: file type not allowed']);
                continue;
            }
            if (!is_string($content)) {
                $ins->execute([$inboxId, $name, null, 0, 'failed: could not read the file']);
                continue;
            }
            if ($size === 0) {
                $ins->execute([$inboxId, $name, null, 0, 'skipped: empty file']);
                continue;
            }
            if ($size > self::MAX_FILE) {
                $ins->execute([$inboxId, $name, null, $size, 'skipped: file too large']);
                continue;
            }

            $dir = self::baseDir() . '/' . $inboxId;
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                $ins->execute([$inboxId, $name, null, $size, 'failed: could not create the folder']);
                continue;
            }
            $stored = $n . '_' . self::safeName($name);
            if (@file_put_contents($dir . '/' . $stored, $content) === false) {
                $ins->execute([$inboxId, $name, null, $size, 'failed: could not write the file']);
                continue;
            }
            $ins->execute([$inboxId, $name, $stored, $size, 'saved']);
            $saved++;
        }
        return $saved;
    }

    /** A file name that is safe on disk: no folders, no odd characters. */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._ ()-]/', '_', $name) ?? 'file';
        $name = trim($name, '. ');
        return mb_substr($name !== '' ? $name : 'file', 0, 120);
    }

    /** Full path of a saved file, or null if it is not inside the attachments folder. */
    public static function path(int $inboxId, string $stored): ?string
    {
        $base = realpath(self::baseDir());
        $p = realpath(self::baseDir() . '/' . $inboxId . '/' . $stored);
        if ($base && $p && str_starts_with($p, $base . DIRECTORY_SEPARATOR) && is_file($p)) {
            return $p;
        }
        return null;
    }

    /** Deletes the saved files of one email. */
    public static function deleteFor(int $inboxId): void
    {
        $dir = self::baseDir() . '/' . $inboxId;
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }
}
