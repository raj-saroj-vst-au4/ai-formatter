<?php
/**
 * SQLite-backed session history.
 * Keeps the extracted data of past runs; capped at MAX_SESSIONS (a full wipe is
 * required before exceeding it).
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (!is_dir(STORAGE_DIR)) {
        @mkdir(STORAGE_DIR, 0775, true);
        @mkdir(STORAGE_DIR . '/sessions', 0775, true);
    }
    $pdo = new PDO('sqlite:' . DB_PATH);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS sessions (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at    TEXT NOT NULL,
            template_name TEXT,
            columns_json  TEXT NOT NULL,
            rows_json     TEXT NOT NULL,
            file_count    INTEGER NOT NULL DEFAULT 0
        )'
    );
    return $pdo;
}

function sessions_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
}

/** @return array<int,array<string,mixed>> newest first */
function sessions_list(): array
{
    $stmt = db()->query(
        'SELECT id, created_at, template_name, columns_json, file_count
         FROM sessions ORDER BY id DESC'
    );
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cols = json_decode((string) $r['columns_json'], true) ?: [];
        $out[] = [
            'id'            => (int) $r['id'],
            'created_at'    => $r['created_at'],
            'template_name' => $r['template_name'],
            'file_count'    => (int) $r['file_count'],
            'column_count'  => count($cols),
            'columns'       => $cols,
        ];
    }
    return $out;
}

/** @return array<string,mixed>|null */
function session_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ?');
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    return [
        'id'            => (int) $r['id'],
        'created_at'    => $r['created_at'],
        'template_name' => $r['template_name'],
        'columns'       => json_decode((string) $r['columns_json'], true) ?: [],
        'rows'          => json_decode((string) $r['rows_json'], true) ?: [],
        'file_count'    => (int) $r['file_count'],
    ];
}

/**
 * Persist a finished run. Also writes a result.xlsx file under storage/sessions/<id>/.
 *
 * @param string[] $columns
 * @param array<int,array<string,string>> $rows
 * @return array{id:int,count:int}
 */
function session_save(string $templateName, array $columns, array $rows): array
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO sessions (created_at, template_name, columns_json, rows_json, file_count)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        date('Y-m-d H:i:s'),
        $templateName,
        json_encode(array_values($columns), JSON_UNESCAPED_UNICODE),
        json_encode($rows, JSON_UNESCAPED_UNICODE),
        count($rows),
    ]);
    $id = (int) $pdo->lastInsertId();

    // Store a result spreadsheet file (the "file" alongside the data).
    try {
        $dir = STORAGE_DIR . '/sessions/' . $id;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        save_spreadsheet_file($columns, $rows, $dir . '/result.xlsx', true);
    } catch (\Throwable $e) {
        // non-fatal: the data is in the DB and can be regenerated on download
    }

    return ['id' => $id, 'count' => sessions_count()];
}

/** Delete every session row and every stored session file. */
function sessions_wipe(): int
{
    $n = sessions_count();
    db()->exec('DELETE FROM sessions');
    db()->exec('DELETE FROM sqlite_sequence WHERE name = "sessions"');

    $dir = STORAGE_DIR . '/sessions';
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $sub) {
            rrmdir($sub);
        }
    }
    return $n;
}

/** Recursively remove a file or directory. */
function rrmdir(string $path): void
{
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            rrmdir($path . '/' . $f);
        }
        @rmdir($path);
    }
}
