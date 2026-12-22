<?php
declare(strict_types=1);

final class Schema
{
    /** Returns the first column name from $candidates that exists in $table, or null. */
    public static function pick(PDO $db, string $table, array $candidates): ?string
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            return null;
        }
        try {
            $cols = array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
        } catch (Throwable $e) {
            return null;
        }
        foreach ($candidates as $c) {
            if (in_array($c, $cols, true)) {
                return $c;
            }
        }
        return null;
    }
}
