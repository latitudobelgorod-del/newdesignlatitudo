<?php
declare(strict_types=1);

/** Run only during maintenance, with sending disabled. Never modifies CRM databases. */
function migrateSmsJournal(string $database, string $backup): bool
{
    if (!is_file($database)) { throw new RuntimeException('Existing journal not found'); }
    $db = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $columns = $db->query('PRAGMA table_info(messages)')->fetchAll(PDO::FETCH_ASSOC);
    if (!$columns) { throw new RuntimeException('Unknown journal schema'); }
    if (in_array('entity_type', array_column($columns, 'name'), true)) { return false; }
    if (file_exists($backup)) { throw new RuntimeException('Backup destination already exists'); }
    umask(0077);
    // SQLite on shared hosting may predate VACUUM INTO (3.27).
    // The online backup API produces a consistent snapshot on older versions too.
    $sourceDb = new SQLite3($database, SQLITE3_OPEN_READONLY);
    $backupDb = new SQLite3($backup, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
    try {
        if (!$sourceDb->backup($backupDb)) { throw new RuntimeException('SQLite backup failed'); }
    } finally { $backupDb->close(); $sourceDb->close(); }
    chmod($backup, 0600);
    $copy = new PDO('sqlite:' . $backup, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') { throw new RuntimeException('Backup failed integrity check'); }
    $original = $copy->query('SELECT * FROM messages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($db->query('SELECT * FROM messages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) !== $original
            || $db->query('PRAGMA table_info(messages)')->fetchAll(PDO::FETCH_ASSOC) !== $columns) {
            throw new RuntimeException('Journal changed after backup; stop and retry with new backup');
        }
        $db->exec("ALTER TABLE messages ADD COLUMN entity_type TEXT NOT NULL DEFAULT 'deal'");
        $db->exec('CREATE INDEX IF NOT EXISTS messages_entity ON messages(entity_type, deal, created)');
        $migrated = $db->query('SELECT * FROM messages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($migrated as &$row) {
            if ($row['entity_type'] !== 'deal') { throw new RuntimeException('Wrong historical entity type'); }
            unset($row['entity_type']);
        }
        unset($row);
        if ($migrated !== $original) { throw new RuntimeException('Historical data changed'); }
        $db->exec('COMMIT');
    } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
    return true;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (count($argv) !== 3) { throw new RuntimeException('Usage: php migrate-journal.php PRIVATE_CONFIG PRIVATE_BACKUP'); }
    $config = require $argv[1];
    if ($config['enabled']) { throw new RuntimeException('Disable SMS and drain active requests before migration'); }
    if (!is_file($config['database'])) { echo "No existing journal; new schema will be created on first use.\n"; exit; }
    echo migrateSmsJournal($config['database'], $argv[2]) ? "Migrated; backup verified; old messages preserved.\n" : "Already migrated.\n";
}
