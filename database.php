<?php

require_once __DIR__ . '/config.php';

function app_db()
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('PDO_SQLITE_MISSING');
    }

    // اتصال فقط به پایگاه داده اصلیِ از پیش ایجادشده مجاز است.
    // PDO در صورت نبود فایل SQLite آن را می‌سازد؛ بنابراین پیش از اتصال
    // وجود فایل و دسترسی‌های آن را صریحاً بررسی می‌کنیم.
    if (!is_dir(DB_DIRECTORY)) {
        throw new RuntimeException('DB_DIRECTORY_MISSING');
    }

    if (!is_file(DB_FILE)) {
        throw new RuntimeException('DB_FILE_MISSING');
    }

    if (!is_readable(DB_FILE)) {
        throw new RuntimeException('DB_FILE_NOT_READABLE');
    }

    if (!is_writable(DB_FILE) || !is_writable(DB_DIRECTORY)) {
        throw new RuntimeException('DB_FILE_NOT_WRITABLE');
    }

    $connection = new PDO(
        'sqlite:' . DB_FILE,
        null,
        null,
        array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        )
    );

    $connection->exec('PRAGMA busy_timeout = 5000');
    $connection->exec('PRAGMA foreign_keys = ON');
    $connection->exec('PRAGMA journal_mode = WAL');
    $connection->exec('PRAGMA synchronous = NORMAL');

    $version = (int)$connection
        ->query('PRAGMA user_version')
        ->fetchColumn();

    if ($version !== DB_SCHEMA_VERSION) {
        if ($version > DB_SCHEMA_VERSION) {
            throw new RuntimeException('DB_SCHEMA_TOO_NEW');
        }

        throw new RuntimeException('DB_SCHEMA_MIGRATION_REQUIRED');
    }

    $pdo = $connection;

    return $pdo;
}

/**
 * Atomically update admin relay commands in SQLite.
 * Actions: set, clear
 */
function sqlite_admin_update_device_commands($mac, $action, $desired = null)
{
    $mac = strtoupper(trim((string)$mac));

    if (!preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/', $mac)) {
        return array('status' => 'BAD_MAC');
    }

    if (!in_array($action, array('set', 'clear'), true)) {
        return array('status' => 'BAD_ACTION');
    }

    if ($action === 'set') {
        if (
            !is_string($desired) ||
            !preg_match('/^[01]{1,16}$/', $desired)
        ) {
            return array('status' => 'BAD_STATE');
        }
    }

    $db = app_db();

    try {
        $db->exec('BEGIN IMMEDIATE');

        $stmt = $db->prepare("
            SELECT
                reported,
                last_seen,
                relay_next_version_json,
                relay_commands_json
            FROM devices
            WHERE mac = :mac
            LIMIT 1
        ");

        $stmt->execute(array(':mac' => $mac));
        $device = $stmt->fetch();

        if (!$device) {
            $db->exec('ROLLBACK');
            return array('status' => 'DEVICE_NOT_FOUND');
        }

        $lastSeen = (int)$device['last_seen'];

        $age = $lastSeen > 0
            ? max(0, time() - $lastSeen)
            : -1;

        if ($age < 0 || $age > 20) {
            $db->exec('ROLLBACK');

            return array(
                'status' => 'DEVICE_STALE',
                'age' => $age
            );
        }

        $next = json_decode(
            $device['relay_next_version_json'],
            true
        );

        $commands = json_decode(
            $device['relay_commands_json'],
            true
        );

        if (!is_array($next) || !is_array($commands)) {
            throw new RuntimeException('INVALID_COMMAND_JSON');
        }

        $now = time();

        if ($action === 'set') {

            $reported = $device['reported'];

            if (
                !is_string($reported) ||
                !preg_match('/^[01]{1,16}$/', $reported) ||
                strlen($reported) !== strlen($desired)
            ) {
                $db->exec('ROLLBACK');
                return array('status' => 'BAD_STATE_LENGTH');
            }

            for ($ch = 0; $ch < strlen($desired); $ch++) {

                if ($desired[$ch] === $reported[$ch]) {
                    continue;
                }

                $last = isset($next[$ch])
                    ? (int)$next[$ch]
                    : 0;

                if ($last < 0 || $last >= 4294967295) {
                    $db->exec('ROLLBACK');
                    return array(
                        'status' => 'RELAY_VERSION_EXHAUSTED'
                    );
                }

                $version = $last + 1;
                $next[$ch] = $version;

                $commands[$ch] = array(
                    'version' => $version,
                    'state' => (int)$desired[$ch],
                    'pending' => true,
                    'created_at' => $now
                );
            }

            $newDesired = $desired;


            } else {

                foreach ($commands as $ch => $command) {

                    if (
                        is_array($command) &&
                        !empty($command['pending'])
                    ) {
                        $commands[$ch]['pending'] = false;
                        $commands[$ch]['cleared_at'] = $now;
                    }
                }

                $newDesired = null;
            }


        $nextJson = json_encode($next);
        $commandsJson = json_encode($commands);

        if ($nextJson === false || $commandsJson === false) {
            throw new RuntimeException('COMMAND_JSON_ENCODE_FAILED');
        }

        $update = $db->prepare("
            UPDATE devices
            SET
                desired = :desired,
                relay_next_version_json = :next_json,
                relay_commands_json = :commands_json,
                updated_at = :updated_at
            WHERE mac = :mac
        ");

        $update->execute(array(
            ':desired' => $newDesired,
            ':next_json' => $nextJson,
            ':commands_json' => $commandsJson,
            ':updated_at' => $now,
            ':mac' => $mac
        ));

        $db->exec('COMMIT');

        return array('status' => 'OK');

    } catch (Throwable $e) {

        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }

        error_log(
            '[SQLITE ADMIN COMMAND] MAC=' .
            $mac . ' ACTION=' . $action .
            ' ERROR=' . $e->getMessage()
        );

        return array('status' => 'STORAGE_ERROR');
    }
}

function sqlite_clear_device_history()
{
    $db = app_db();

    try {
        $db->exec('BEGIN IMMEDIATE');
        $db->exec('DELETE FROM device_history');
        $db->exec('COMMIT');

        return true;

    } catch (Throwable $e) {

        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }

        error_log(
            '[SQLITE CLEAR HISTORY] ERROR=' .
            $e->getMessage()
        );

        return false;
    }
}
