<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/admin_auth.php';
require_once __DIR__ . '/json_storage.php';

admin_require_login();

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/html; charset=UTF-8');

function migration_h($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function migration_canonicalize($value)
{
    if (!is_array($value)) {
        return $value;
    }

    foreach ($value as $key => $item) {
        $value[$key] = migration_canonicalize($item);
    }

    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

function migration_signature($value)
{
    return json_encode(
        migration_canonicalize($value),
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_PRESERVE_ZERO_FRACTION |
        JSON_THROW_ON_ERROR
    );
}

function migration_decode_snapshot_json($raw, $name)
{
    if (!is_string($raw) || trim($raw) === '') {
        throw new RuntimeException(
            'SNAPSHOT_FILE_EMPTY: ' . $name
        );
    }

    $data = json_decode(
        $raw,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($data)) {
        throw new RuntimeException(
            'INVALID_JSON_ROOT: ' . $name
        );
    }

    return array(
        'data' => $data,
        'size' => strlen($raw),
        'sha256' => hash('sha256', $raw)
    );
}

function migration_capture_snapshot(
    $statePath,
    $historyPath
) {
    $gate = storage_gate_acquire();

    try {

        foreach (
            array($statePath, $historyPath) as $path
        ) {
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException(
                    'FILE_MISSING_OR_UNREADABLE: ' .
                    basename($path)
                );
            }
        }

        $stateRaw = file_get_contents($statePath);

        if ($stateRaw === false) {
            throw new RuntimeException(
                'SNAPSHOT_READ_FAILED: devices_state.json'
            );
        }

        $historyRaw = file_get_contents($historyPath);

        if ($historyRaw === false) {
            throw new RuntimeException(
                'SNAPSHOT_READ_FAILED: packets_history.json'
            );
        }

        return array(
            'state_raw' => $stateRaw,
            'history_raw' => $historyRaw,
            'captured_at' => time()
        );

    } finally {
        storage_gate_release($gate);
    }
}

function migration_valid_mac($mac)
{
    return is_string($mac) &&
        preg_match(
            '/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/i',
            $mac
        );
}

function migration_packet_time($packet)
{
    if (isset($packet['timestamp']) &&
        is_numeric($packet['timestamp'])) {
        return (int)$packet['timestamp'];
    }

    if (isset($packet['received_at']) &&
        is_numeric($packet['received_at'])) {
        return (int)$packet['received_at'];
    }

    return 0;
}

function migration_run_preflight()
{
		$statePath = DIR . '/devices_state.json';
		$historyPath = DIR . '/packets_history.json';

		$snapshot = migration_capture_snapshot(
			$statePath,
			$historyPath
		);

		$stateFile = migration_decode_snapshot_json(
			$snapshot['state_raw'],
			'devices_state.json'
		);

		$historyFile = migration_decode_snapshot_json(
			$snapshot['history_raw'],
			'packets_history.json'
		);

    $devices = $stateFile['data'];
    $history = $historyFile['data'];

    $report = array();

    $report[] = 'PREFLIGHT_STATUS=STARTED';
	$report[] = 'SNAPSHOT_STATUS=OK';
	$report[] = 'SNAPSHOT_LOCK=storage_gate';
	$report[] = 'SNAPSHOT_CAPTURED_AT=' .
    $snapshot['captured_at'];
    $report[] = 'STATE_FILE=OK';
    $report[] = 'STATE_FILE_SIZE=' . $stateFile['size'];
    $report[] = 'STATE_SHA256=' . $stateFile['sha256'];
    $report[] = 'HISTORY_FILE=OK';
    $report[] = 'HISTORY_FILE_SIZE=' . $historyFile['size'];
    $report[] = 'HISTORY_SHA256=' . $historyFile['sha256'];

    $deviceCount = 0;
    $invalidDevices = 0;
    $normalizedDevices = array();

    foreach ($devices as $mac => $entry) {

        if (!migration_valid_mac($mac) ||
            !is_array($entry)) {
            $invalidDevices++;
            continue;
        }

        $normalizedMac = strtoupper($mac);

        $normalizedDevices[$normalizedMac] = $entry;
        $deviceCount++;
    }
$report[] = 'DEVICE_COUNT=' . $deviceCount;
    $report[] = 'INVALID_DEVICE_ENTRIES=' . $invalidDevices;

    $packetCount = 0;
    $invalidPackets = 0;
    $packetsByMac = array();

    foreach ($history as $packet) {

        if (!is_array($packet)) {
            $invalidPackets++;
            continue;
        }

        $mac = isset($packet['mac'])
            ? strtoupper((string)$packet['mac'])
            : '';

        $packetTime = migration_packet_time($packet);

        if (!migration_valid_mac($mac) ||
            $packetTime <= 0) {
            $invalidPackets++;
            continue;
        }

        $packetsByMac[$mac][] = $packet;
        $packetCount++;
    }

    $report[] = 'HISTORY_PACKET_COUNT=' . count($history);
    $report[] = 'VALID_PACKET_COUNT=' . $packetCount;
    $report[] = 'INVALID_PACKET_ENTRIES=' . $invalidPackets;

    $semanticFields = array(
        'ip',
        'relay_string',
        'relays',
        'touches',
        'timers',
        'device_info',
        'device_info_2',
        'device_type',
        'relay_cap',
        'touch_cap',
        'relay_count',
        'touch_count',
        'timer_count',
        'has_ackver',
        'ack_versions'
    );

			$totalTransitions = 0;
			$latestPackets = array();
			$fieldChangeCounts = array_fill_keys($semanticFields, 0);

			foreach ($packetsByMac as $mac => $packets) {

				usort($packets, function ($a, $b) {
					return migration_packet_time($a) <=>
						migration_packet_time($b);
				});

				$previous = null;
				$transitions = 0;

				foreach ($packets as $packet) {

					if ($previous !== null) {

						$changes = array();

						foreach ($semanticFields as $field) {

							$oldValue = array_key_exists($field, $previous)
								? $previous[$field]
								: null;

							$newValue = array_key_exists($field, $packet)
								? $packet[$field]
								: null;

							if (
								migration_signature($oldValue) !==
								migration_signature($newValue)
							) {
								$changes[] = array(
									'field' => $field,
									'old' => $oldValue,
									'new' => $newValue
								);

								$fieldChangeCounts[$field]++;
							}
						}

						if (count($changes) > 0) {

							$transitions++;

							$report[] = '';
							$report[] = 'TRANSITION_NUMBER=' . $transitions;
							$report[] = 'TRANSITION_MAC=' . $mac;

							$report[] = 'TRANSITION_TIME=' .
								date(
									'Y-m-d H:i:s',
									migration_packet_time($packet)
								);

							$report[] = 'OLD_COUNTER=' .
								($previous['counter'] ?? 'UNKNOWN');

							$report[] = 'NEW_COUNTER=' .
								($packet['counter'] ?? 'UNKNOWN');

							$report[] = 'CHANGED_FIELDS=' .
								implode(',', array_column($changes, 'field'));

							foreach ($changes as $change) {

								$oldText = migration_signature(
									$change['old']
								);

								$newText = migration_signature(
									$change['new']
								);
			if (strlen($oldText) > 500) {
									$oldText = substr($oldText, 0, 500) . '...';
								}

								if (strlen($newText) > 500) {
									$newText = substr($newText, 0, 500) . '...';
								}

								$report[] = 'FIELD=' . $change['field'];
								$report[] = 'OLD_VALUE=' . $oldText;
								$report[] = 'NEW_VALUE=' . $newText;
							}
						}
					}

					$previous = $packet;
				}

				$totalTransitions += $transitions;
				$latestPackets[$mac] = end($packets);
			}

			$report[] = '';
			$report[] = 'HISTORY_DEVICE_COUNT=' . count($packetsByMac);
			$report[] = 'SEMANTIC_TRANSITIONS=' . $totalTransitions;

			foreach ($fieldChangeCounts as $field => $count) {
				$report[] = 'FIELD_CHANGE_COUNT_' . strtoupper($field) .
					'=' . $count;
			}
    $report[] = 'HISTORY_DEVICE_COUNT=' . count($packetsByMac);
    $report[] = 'SEMANTIC_TRANSITIONS=' . $totalTransitions;

    foreach ($latestPackets as $mac => $packet) {

        $report[] = '';
        $report[] = 'DEVICE_COMPARISON=' . $mac;

        $state = isset($normalizedDevices[$mac])
            ? $normalizedDevices[$mac]
            : null;

        if ($state === null) {
            $report[] = 'STATE_ENTRY=NOT_FOUND';
            continue;
        }

        $historyCounter = isset($packet['counter'])
            ? (string)$packet['counter']
            : 'UNKNOWN';

        $stateCounter = isset($state['last_counter'])
            ? (string)$state['last_counter']
            : 'UNKNOWN';

        $report[] = 'HISTORY_LAST_COUNTER=' . $historyCounter;
        $report[] = 'STATE_LAST_COUNTER=' . $stateCounter;

        if (
            ctype_digit($historyCounter) &&
            ctype_digit($stateCounter)
        ) {
            $report[] = 'COUNTER_DELTA=' .
                ((int)$stateCounter - (int)$historyCounter);
        } else {
            $report[] = 'COUNTER_DELTA=UNKNOWN';
        }

        $historyTime = migration_packet_time($packet);

        $stateTime = isset($state['last_seen'])
            ? (int)$state['last_seen']
            : 0;

        $report[] = 'HISTORY_LAST_TIMESTAMP=' . $historyTime;
        $report[] = 'STATE_LAST_SEEN=' . $stateTime;

        if ($stateTime > 0) {
            $report[] = 'STATE_TIME_DELTA=' .
                ($stateTime - $historyTime);
        } else {
            $report[] = 'STATE_TIME_DELTA=UNKNOWN';
        }
    }

    $dbExists = is_file(DB_FILE);
$report[] = '';
    $report[] = 'DATABASE_FILE=' .
        ($dbExists ? 'EXISTS' : 'MISSING');

    $report[] = 'DATABASE_DIRECTORY_WRITABLE=' .
        (is_writable(DB_DIRECTORY) ? 'YES' : 'NO');

		$preflightOk = (
			$invalidDevices === 0 &&
			$invalidPackets === 0 &&
			$dbExists &&
			is_writable(DB_DIRECTORY)
		);

		$report[] = 'PREFLIGHT_STATUS=' .
			($preflightOk ? 'OK' : 'WARNING');

		$report[] = 'DATA_MODIFIED=NO';
		$report[] = 'MIGRATION_EXECUTED=NO';

    return $report;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    exit('ERROR;CODE=METHOD_NOT_ALLOWED');
}

$result = null;
$error = null;

if ($method === 'POST') {

    admin_verify_csrf();

    try {
        $result = migration_run_preflight();

    } catch (Throwable $e) {

        error_log(
            '[MIGRATION PREFLIGHT] ' . $e->getMessage()
        );

        $error = $e->getMessage();
        http_response_code(500);
    }
}

?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>بررسی اولیه مهاجرت SQLite</title>
<style>
body {
    font-family: Tahoma, sans-serif;
    background: #f1f5f9;
    margin: 0;
    padding: 20px;
    color: #1e293b;
}
.container {
    max-width: 850px;
    margin: 30px auto;
    background: white;
    padding: 24px;
    border-radius: 12px;
    box-shadow: 0 3px 15px rgba(0,0,0,.07);
}
h2 {
    margin-top: 0;
}
button {
    background: #2563eb;
    color: white;
    border: 0;
    padding: 12px 22px;
    border-radius: 7px;
    font-size: 15px;
    cursor: pointer;
}
pre {
    direction: ltr;
    text-align: left;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    background: #0f172a;
    color: #d1fae5;
    padding: 18px;
    border-radius: 8px;
    line-height: 1.7;
}
.warning {
    background: #fff7ed;
    padding: 12px;
    border-radius: 7px;
    margin: 16px 0;
}
.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 12px;
    border-radius: 7px;
}
</style>
</head>
<body>
<div class="container">

<h2>بررسی اولیه مهاجرت JSON به SQLite</h2>

<p>
این ابزار فقط داده‌ها را می‌خواند و گزارش تهیه می‌کند.
هیچ اطلاعاتی تغییر یا حذف نمی‌شود.
</p>

<div class="warning">
اجرای این بررسی به معنی شروع مهاجرت واقعی نیست.
</div>

<?php if ($result === null && $error === null): ?>

<form method="POST">
    <input
        type="hidden"
        name="csrf_token"
        value="<?= migration_h(admin_csrf_token()) ?>"
    >
    <button type="submit">
        اجرای بررسی اولیه
    </button>
</form>

<?php endif; ?>

<?php if ($result !== null): ?>

<h3>گزارش بررسی</h3>
<pre><?= migration_h(implode("\n", $result)) ?></pre>

<?php endif; ?>

<?php if ($error !== null): ?>

<div class="error">
    بررسی با خطا متوقف شد:
    <?= migration_h($error) ?>
</div>

<?php endif; ?>

</div>
</body>
</html>
