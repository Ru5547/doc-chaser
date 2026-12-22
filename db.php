<?php
declare(strict_types=1);

function get_db(): PDO
{
    $db = new PDO('sqlite:' . __DIR__ . '/data/chaser.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    return $db;
}