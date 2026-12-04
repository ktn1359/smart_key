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

    if (!is_dir(DB_DIRECTORY)) {
        throw new RuntimeException('DB_DIRECTORY_MISSING');
    }

    if (!is_writable(DB_DIRECTORY)) {
        throw new RuntimeException('DB_DIRECTORY_NOT_WRITABLE');
    }

    $pdo = new PDO(
        'sqlite:' . DB_FILE,
        null,
        null,
        array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        )
    );

    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');

    $version = (int)$pdo
        ->query('PRAGMA user_version')
        ->fetchColumn();

    if ($version > DB_SCHEMA_VERSION) {
        throw new RuntimeException('DB_SCHEMA_TOO_NEW');
    }

    if ($version < 1) {

        $pdo->beginTransaction();

        try {

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS devices (

                    mac TEXT PRIMARY KEY COLLATE NOCASE,

                    project_name TEXT NOT NULL DEFAULT '',

                    ip TEXT NOT NULL DEFAULT '',

                    device_info INTEGER,
                    device_info_2 INTEGER,
                    device_type INTEGER,

                    relay_cap INTEGER,
                    touch_cap INTEGER,

                    relay_count INTEGER,
                    touch_count INTEGER,

                    relays_json TEXT NOT NULL DEFAULT '[]',
                    touches_json TEXT NOT NULL DEFAULT '[]',

                    relay_raw_hex TEXT,
                    touch_raw_hex TEXT,

                    timer_count INTEGER,
                    has_ackver INTEGER,

                    timers_json TEXT NOT NULL DEFAULT '[]',
                    ack_versions_json TEXT NOT NULL DEFAULT '[]',

                    reported TEXT NOT NULL DEFAULT '',
                    desired TEXT,

                    last_counter TEXT NOT NULL DEFAULT '0',
                    last_seen INTEGER NOT NULL DEFAULT 0,

                    relay_next_version_json
                        TEXT NOT NULL DEFAULT '[]',

                    relay_commands_json
                        TEXT NOT NULL DEFAULT '{}',

                    last_packet_json TEXT NOT NULL DEFAULT '{}',
packet_length INTEGER,
                    raw_hex TEXT,
                    remote_addr TEXT,

                    extra_data_json TEXT NOT NULL DEFAULT '{}',

                    created_at INTEGER NOT NULL,
                    updated_at INTEGER NOT NULL
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS device_history (

                    id INTEGER PRIMARY KEY AUTOINCREMENT,

                    mac TEXT NOT NULL,

                    event_time INTEGER NOT NULL,

                    event_type TEXT NOT NULL,

                    source TEXT NOT NULL,

                    changed_fields_json
                        TEXT NOT NULL DEFAULT '[]',

                    old_values_json TEXT,
                    new_values_json TEXT,

                    old_ip TEXT,
                    new_ip TEXT,

                    packet_json TEXT,

                    remote_addr TEXT,

                    FOREIGN KEY (mac)
                        REFERENCES devices(mac)
                        ON DELETE RESTRICT
                )
            ");

            $pdo->exec("
                CREATE INDEX IF NOT EXISTS
                idx_devices_last_seen
                ON devices(last_seen)
            ");

            $pdo->exec("
                CREATE INDEX IF NOT EXISTS
                idx_history_mac_id
                ON device_history(mac, id DESC)
            ");

            $pdo->exec("
                CREATE INDEX IF NOT EXISTS
                idx_history_event_time
                ON device_history(event_time DESC)
            ");

            $pdo->exec("
                CREATE INDEX IF NOT EXISTS
                idx_history_event_type
                ON device_history(event_type)
            ");

            $pdo->exec('PRAGMA user_version = 1');

            $pdo->commit();

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    return $pdo;
}


/**
 * Read command state for one device from SQLite.
 */
function sqlite_get_device_commands($mac)
{
    $mac = trim((string)$mac);

    if ($mac === '') {
        throw new InvalidArgumentException('INVALID_MAC');
    }

    $db = app_db();

    $stmt = $db->prepare("
        SELECT
            desired,
            relay_next_version_json,
            relay_commands_json
        FROM devices
        WHERE mac = :mac
        LIMIT 1
    ");

    $stmt->execute(array(':mac' => $mac));
    $row = $stmt->fetch();

		if (!$row) {
			return false;
		}

    $next = json_decode(
        $row['relay_next_version_json'],
        true
    );

    $commands = json_decode(
        $row['relay_commands_json'],
        true
    );

    if (!is_array($next)) {
        $next = array();
    }

    if (!is_array($commands)) {
        $commands = array();
    }

    return array(
        'desired' => $row['desired'],
        'relay_next_version' => $next,
        'relay_commands' => $commands
    );
}


/**
 * Save command state for one device in SQLite.
 */
function sqlite_save_device_commands(
    $mac,
    $desired,
    $relayNextVersion,
    $relayCommands
) {
    $mac = trim((string)$mac);

    if ($mac === '') {
        throw new InvalidArgumentException('INVALID_MAC');
    }

    if (!is_array($relayNextVersion) ||
        !is_array($relayCommands)) {
        throw new InvalidArgumentException(
            'INVALID_COMMAND_DATA'
        );
    }

    $nextJson = json_encode($relayNextVersion);
    $commandsJson = json_encode($relayCommands);

    if ($nextJson === false || $commandsJson === false) {
        throw new RuntimeException('COMMAND_JSON_ENCODE_FAILED');
    }

    $db = app_db();

    $stmt = $db->prepare("
        UPDATE devices
        SET
            desired = :desired,
            relay_next_version_json = :next_json,
            relay_commands_json = :commands_json,
            updated_at = :updated_at
        WHERE mac = :mac
    ");

    $stmt->execute(array(
        ':desired' => $desired,
        ':next_json' => $nextJson,
        ':commands_json' => $commandsJson,
        ':updated_at' => time(),
        ':mac' => $mac
    ));

    $check = $db->prepare("
        SELECT 1
        FROM devices
        WHERE mac = :mac
        LIMIT 1
    ");

    $check->execute(array(':mac' => $mac));

    if (!$check->fetchColumn()) {
        throw new RuntimeException('DEVICE_NOT_FOUND');
    }

    return true;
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
