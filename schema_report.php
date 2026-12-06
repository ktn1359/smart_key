
<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/admin_auth.php';

admin_require_login();

header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');

try {
    $db = new PDO('sqlite:' . DB_FILE);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA query_only = ON');

    echo "DATABASE_SCHEMA_REPORT\n";
    echo "USER_VERSION=" .
        $db->query('PRAGMA user_version')->fetchColumn() . "\n";

    $tables = $db->query("
        SELECT name
        FROM sqlite_master
        WHERE type='table'
          AND name NOT LIKE 'sqlite_%'
        ORDER BY name
    ")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        echo "\n===== TABLE: {$table} =====\n";

        $safe = str_replace("'", "''", $table);

        $columns = $db->query(
            "PRAGMA table_info('$safe')"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($columns as $c) {
            echo "COLUMN={$c['name']}"
                . " TYPE={$c['type']}"
                . " NOT_NULL={$c['notnull']}"
                . " DEFAULT={$c['dflt_value']}"
                . " PK={$c['pk']}\n";
        }

        $foreign = $db->query(
            "PRAGMA foreign_key_list('$safe')"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($foreign as $f) {
            echo "FOREIGN_KEY="
                . "{$f['from']} -> {$f['table']}.{$f['to']}\n";
        }

        $indexes = $db->query(
            "PRAGMA index_list('$safe')"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($indexes as $idx) {
            echo "INDEX={$idx['name']} UNIQUE={$idx['unique']}\n";
        }
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo "ERROR: " . $e->getMessage();
}
