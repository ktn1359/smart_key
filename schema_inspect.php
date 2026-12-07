
<?php
declare(strict_types=1);

// فقط گزارش‌گیری؛ هیچ عملیات نوشتن روی دیتابیس انجام نمی‌شود.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/admin_auth.php';

admin_require_login();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rows(SQLite3 $db, string $sql): array
{
    $result = $db->query($sql);
    if ($result === false) {
        throw new RuntimeException('Query failed: ' . $sql);
    }

    $items = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $items[] = $row;
    }
    $result->finalize();

    return $items;
}

function section(string $title, $data): void
{
    echo "\n<h2>" . h($title) . "</h2>\n";
    echo '<pre>' . h(json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    )) . "</pre>\n";
}

echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">';
echo '<title>SQLite Schema Inspection</title>';
echo '<style>
body{font-family:Tahoma,Arial;max-width:1100px;margin:25px auto;padding:0 15px;line-height:1.7}
h1,h2{color:#17466b} pre{direction:ltr;text-align:left;white-space:pre-wrap;
background:#f3f5f7;padding:12px;border:1px solid #ddd;border-radius:6px;overflow-wrap:anywhere}
</style><body>';

echo '<h1>گزارش ساختار دیتابیس KP4000</h1>';
echo '<p>حالت اتصال: فقط‌خواندنی (READ ONLY)</p>';

$db = null;

try {
    if (!defined('DB_FILE')) {
        throw new RuntimeException('DB_FILE is not defined.');
    }

    if (!is_file(DB_FILE)) {
        throw new RuntimeException('Database file does not exist at configured path.');
    }

    $realPath = realpath(DB_FILE);
    if ($realPath === false || !is_readable($realPath)) {
        throw new RuntimeException('Database path is invalid or unreadable.');
    }

    // اتصال SQLite با پرچم READ ONLY؛ دیتابیس جدید ساخته نمی‌شود.
    $db = new SQLite3($realPath, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(5000);

    section('Database file', [
        'configured_path' => DB_FILE,
        'real_path' => $realPath,
        'file_size_bytes' => filesize($realPath),
        'open_mode' => 'READ ONLY'
    ]);

    section('SQLite status', [
        'sqlite_version' => $db->querySingle('SELECT sqlite_version()'),
        'user_version' => $db->querySingle('PRAGMA user_version'),
        'journal_mode' => $db->querySingle('PRAGMA journal_mode'),
        'foreign_keys_setting' => $db->querySingle('PRAGMA foreign_keys'),
        'integrity_check' => rows($db, 'PRAGMA integrity_check'),
        'foreign_key_check' => rows($db, 'PRAGMA foreign_key_check')
    ]);

    $objects = rows($db, "
        SELECT type, name, tbl_name, sql
        FROM sqlite_master
        WHERE type IN ('table','index','trigger','view')
        ORDER BY type, name
    ");
    section('SQLite objects and CREATE definitions', $objects);

    $tables = rows($db, "
        SELECT name
        FROM sqlite_master
        WHERE type = 'table'
          AND name NOT LIKE 'sqlite_%'
        ORDER BY name
    ");

    $tableNames = array_column($tables, 'name');
    section('Table names', $tableNames);

    $details = [];

    foreach ($tableNames as $table) {
        $quoted = '"' . str_replace('"', '""', $table) . '"';

        $details[$table] = [
            'row_count' => (int)$db->querySingle(
                'SELECT COUNT(*) FROM ' . $quoted
            ),
            'columns' => rows($db, 'PRAGMA table_info(' . $quoted . ')'),
            'foreign_keys' => rows($db, 'PRAGMA foreign_key_list(' . $quoted . ')'),
            'indexes' => rows($db, 'PRAGMA index_list(' . $quoted . ')')
        ];

        foreach ($details[$table]['indexes'] as &$index) {
            $indexName = (string)$index['name'];
            $quotedIndex = '"' . str_replace('"', '""', $indexName) . '"';
            $index['columns'] = rows(
                $db,
                'PRAGMA index_info(' . $quotedIndex . ')'
            );
        }
        unset($index);
    }

    section('Table details, counts, columns, foreign keys and indexes', $details);

    echo '<h2>پایان گزارش</h2>';
    echo '<p>هیچ دستور تغییردهنده‌ای اجرا نشده است.</p>';

} catch (Throwable $e) {
    http_response_code(500);
    echo '<h2>خطا در تهیه گزارش</h2>';
    echo '<pre>' . h($e->getMessage()) . '</pre>';
} finally {
    if ($db instanceof SQLite3) {
        $db->close();
    }
}

echo '</body></html>';
