<?php

// -----------------------------------------------------
// Device State
// مدیریت وضعیت جاری دستگاه‌ها
// -----------------------------------------------------

function apply_relay_push_state(
    array $all,
    $mac,
    $channel,
    $state,
    $counter,
    &$response,
    &$counterAccepted,
    &$serverLastCounter,
	    $sqliteCommandState = null
) {
    $entry = (isset($all[$mac]) && is_array($all[$mac]))
        ? $all[$mac]
        : array();

    if (is_array($sqliteCommandState)) {
        $entry['desired'] = $sqliteCommandState['desired'];
        $entry['relay_next_version'] =
            $sqliteCommandState['relay_next_version'];
        $entry['relay_commands'] =
            $sqliteCommandState['relay_commands'];
    }

    // بررسی Counter تکراری یا قدیمی
    if (isset($entry['last_counter'])) {
        $lastCounter = $entry['last_counter'];
        $serverLastCounter = $lastCounter;

        if (
            !is_valid_counter($lastCounter) ||
            decimal_compare($counter, $lastCounter) <= 0
        ) {
            $counterAccepted = false;
            return $all;
        }
    }

    if (
        !isset($entry['reported']) ||
        !is_string($entry['reported']) ||
        !preg_match('/^[01]+$/', $entry['reported'])
    ) {
        $counterAccepted = false;
        return $all;
    }

    $reported = $entry['reported'];

    if ($channel >= strlen($reported)) {
        $counterAccepted = false;
        return $all;
    }

    // وضعیت واقعی گزارش‌شده از دستگاه
    $reported[$channel] = (string)$state;
	
	// تغییر محلی دستگاه، فرمان معوق همان کانال را لغو می‌کند.
		if (
			isset($entry['relay_commands'][$channel]) &&
			is_array($entry['relay_commands'][$channel]) &&
			!empty($entry['relay_commands'][$channel]['pending'])
		) {
			$entry['relay_commands'][$channel]['pending'] = false;
			$entry['relay_commands'][$channel]['cleared_at'] = time();
		}

    // تغییر محلی دستگاه باید فرمان معوق همان کانال را خنثی کند.
    $desired = isset($entry['desired'])
        ? $entry['desired']
        : null;

    if (
        is_string($desired) &&
        strlen($desired) === strlen($reported) &&
        preg_match('/^[01]+$/', $desired)
    ) {
        $desired[$channel] = (string)$state;

        if ($desired === $reported) {
            $desired = null;
        }
    } else {
        $desired = null;
    }

    $entry['reported'] = $reported;
    $entry['desired'] = $desired;
    $entry['last_seen'] = time();
    $entry['last_counter'] = $counter;

    $response = $reported;
    $all[$mac] = $entry;

    return $all;
}
function apply_device_post_state(
    array $all,
    $mac,
    $reported,
    $ip,
    $counter,
    $deviceInfo2,
    &$response,
    &$counterAccepted,
    &$serverLastCounter,
    &$commandVersions,
    $ackVersions,
    $relayCount,
	    $sqliteCommandState = null
) {
    $entry = (isset($all[$mac]) && is_array($all[$mac]))
        ? $all[$mac]
        : array();

    if (is_array($sqliteCommandState)) {
        $entry['desired'] = $sqliteCommandState['desired'];
        $entry['relay_next_version'] =
            $sqliteCommandState['relay_next_version'];
        $entry['relay_commands'] =
            $sqliteCommandState['relay_commands'];
    }

    // جلوگیری از Counter تکراری یا قدیمی
    if (isset($entry['last_counter'])) {
        $lastCounter = $entry['last_counter'];

        $serverLastCounter = $lastCounter;

        if (
            !is_valid_counter($lastCounter) ||
            decimal_compare($counter, $lastCounter) <= 0
        ) {
            $counterAccepted = false;
            return $all;
        }
    }

    $lastSeen = isset($entry['last_seen'])
        ? (int)$entry['last_seen']
        : 0;

    $deviceStale = (
        $lastSeen <= 0 ||
        (time() - $lastSeen) > 20
    );

    // رخدادهای مرتبط با قطع ارتباط یا راه‌اندازی مجدد
    // Bit 4: RESET_OCCURRED
    // Bit 5: POLL_FAILURE
    // Bit 6: WIFI_DISCONNECTED
    $recoveryEvents = ($deviceInfo2 & 0x70) !== 0;

    // در زمان بازیابی ارتباط، وضعیت واقعی دستگاه مرجع است.
    // فرمان‌های معوق قبلی سرور دیگر معتبر نیستند.
    if ($deviceStale || $recoveryEvents) {
        if (
            isset($entry['relay_commands']) &&
            is_array($entry['relay_commands'])
        ) {
			foreach ($entry['relay_commands'] as $ch => $command) {
				if (
					is_array($command) &&
					!empty($command['pending'])
				) {
					$entry['relay_commands'][$ch]['pending'] = false;
					$entry['relay_commands'][$ch]['cleared_at'] = time();
				}
			}
        }
    }

    // ACK: پاک‌کردن فرمان فقط در صورت تطابق نسخه
    // گزارش‌شده دستگاه با نسخه صادرشده توسط سرور.
    if (!empty($ackVersions)) {

        if (
            !isset($entry['relay_commands']) ||
            !is_array($entry['relay_commands'])
        ) {
            $entry['relay_commands'] = array();
        }

        for ($ch = 0; $ch < $relayCount; $ch++) {

            $ackVersion = isset($ackVersions[$ch])
                ? (string)$ackVersions[$ch]
                : '0';

            if ($ackVersion === '0') {
                continue;
            }

            if (
                !isset($entry['relay_commands'][$ch]) ||
                !is_array($entry['relay_commands'][$ch])
            ) {
                continue;
            }

            $command = $entry['relay_commands'][$ch];
if (
                !empty($command['pending']) &&
                isset($command['version']) &&
                (string)$command['version'] === $ackVersion
            ) {
                $entry['relay_commands'][$ch]['pending'] = false;
                $entry['relay_commands'][$ch]['acked_at'] = time();
            }
        }
    }

    // ساخت پاسخ مستقل برای هر رله
    // فرمان معوق سرور بر وضعیت گزارش‌شده اولویت دارد.
    $desiredFromCommands = $reported;

    for ($ch = 0; $ch < $relayCount; $ch++) {

        if (
            !isset($entry['relay_commands'][$ch]) ||
            !is_array($entry['relay_commands'][$ch])
        ) {
            continue;
        }

        $command = $entry['relay_commands'][$ch];

        if (empty($command['pending'])) {
            continue;
        }

        if (
            !isset($command['version']) ||
            !isset($command['state'])
        ) {
            continue;
        }

        $version = (string)$command['version'];
        $state = (string)$command['state'];

        if (
            !preg_match('/^[1-9][0-9]{0,9}$/', $version) ||
            !preg_match('/^[01]$/', $state)
        ) {
            continue;
        }

        $response[$ch] = $state;
        $commandVersions[$ch] = $version;
        $desiredFromCommands[$ch] = $state;
    }

    $desired = ($desiredFromCommands !== $reported)
        ? $desiredFromCommands
        : null;

    $entry['reported'] = $reported;
    $entry['ip'] = $ip;
    $entry['last_seen'] = time();
    $entry['desired'] = $desired;
    $entry['last_counter'] = $counter;

    $all[$mac] = $entry;

    return $all;
}

function sqlite_sync_device_state(
    $mac,
    array $entry,
    $packet = null,
    $source = 'device',
    $manageTransaction = true
) {
    require_once __DIR__ . '/database.php';

    $pdo = app_db();
    $now = time();

    $encode = function ($value) {
        return json_encode(
            $value,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_PRESERVE_ZERO_FRACTION |
            JSON_THROW_ON_ERROR
        );
    };

    try {
        if ($manageTransaction) {
			$pdo->beginTransaction();
			}

        $stmt = $pdo->prepare(
            'SELECT * FROM devices WHERE mac = ?'
        );
        $stmt->execute(array($mac));
        $old = $stmt->fetch();
/*
        $isNew = !$old;

        if ($isNew) {
            $stmt = $pdo->prepare("
                INSERT INTO devices (
                    mac, created_at, updated_at
                ) VALUES (?, ?, ?)
            ");
            $stmt->execute(array($mac, $now, $now));

            $stmt = $pdo->prepare(
                'SELECT * FROM devices WHERE mac = ?'
            );
            $stmt->execute(array($mac));
            $old = $stmt->fetch();
        }
*/
		if (!$old) {
			if ($manageTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}

			return false;
		}

		$isNew = false;
		
        $reported = isset($entry['reported'])
            ? (string)$entry['reported']
            : '';

        $desired = isset($entry['desired'])
            ? $entry['desired']
            : null;

        $lastCounter = isset($entry['last_counter'])
            ? (string)$entry['last_counter']
            : '0';

        $lastSeen = isset($entry['last_seen'])
            ? (int)$entry['last_seen']
            : $now;

        $commands = isset($entry['relay_commands']) &&
                    is_array($entry['relay_commands'])
            ? $entry['relay_commands']
            : array();

        $nextVersions = isset($entry['relay_next_version']) &&
                        is_array($entry['relay_next_version'])
            ? $entry['relay_next_version']
            : array();

        $values = array(
            'ip' => $old['ip'],
            'device_info' => $old['device_info'],
            'device_info_2' => $old['device_info_2'],
            'device_type' => $old['device_type'],
            'relay_cap' => $old['relay_cap'],
            'touch_cap' => $old['touch_cap'],
            'relay_count' => $old['relay_count'],
            'touch_count' => $old['touch_count'],
            'relays_json' => $old['relays_json'],
            'touches_json' => $old['touches_json'],
            'relay_raw_hex' => $old['relay_raw_hex'],
            'touch_raw_hex' => $old['touch_raw_hex'],
            'timer_count' => $old['timer_count'],
            'has_ackver' => $old['has_ackver'],
            'timers_json' => $old['timers_json'],
			'timer_revision' => (int)$old['timer_revision'],
			'timers_received_at' => $old['timers_received_at'],
			'timers_updated_at' => $old['timers_updated_at'],
            'ack_versions_json' => $old['ack_versions_json'],
            'last_packet_json' => $old['last_packet_json'],
            'packet_length' => $old['packet_length'],
            'raw_hex' => $old['raw_hex'],
            'remote_addr' => $old['remote_addr']
        );

        if (is_array($packet)) {
            $values['ip'] = $packet['ip'] ?? $values['ip'];
            $values['device_info'] = $packet['device_info'] ?? null;
			$values['device_info_2'] = $packet['device_info_2'] ?? null;
            $values['device_type'] = $packet['device_type'] ?? null;
            $values['relay_cap'] = $packet['relay_cap'] ?? null;
            $values['touch_cap'] = $packet['touch_cap'] ?? null;
            $values['relay_count'] = $packet['relay_count'] ?? null;
            $values['touch_count'] = $packet['touch_count'] ?? null;

            $values['relays_json'] = $encode(
                $packet['relays'] ?? array()
            );
            $values['touches_json'] = $encode(
                $packet['touches'] ?? array()
            );

            $values['relay_raw_hex'] =
                $packet['relay_raw_hex'] ?? null;
            $values['touch_raw_hex'] =
                $packet['touch_raw_hex'] ?? null;

			$values['timer_count'] =
				$packet['timer_count'] ?? null;
			$values['has_ackver'] =
				isset($packet['has_ackver'])
					? (int)(bool)$packet['has_ackver']
					: null;

			// اعتبارسنجی مجدد Timerها در مرز ذخیره‌سازی
			// حتی اگر Parser قبلاً این کنترل را انجام داده باشد.
			$incomingTimers = $packet['timers'] ?? array();

			if (!is_array($incomingTimers) || count($incomingTimers) > 32) {
				throw new RuntimeException('INVALID_TIMER_ARRAY');
			}

			if (
				!isset($packet['timer_count']) ||
				!is_int($packet['timer_count']) ||
				$packet['timer_count'] !== count($incomingTimers)
			) {
				throw new RuntimeException('TIMER_COUNT_MISMATCH');
			}

			$timerIdentities = array();

			foreach ($incomingTimers as $timer) {
				if (
					!is_array($timer) ||
					!isset($timer['relay_id'], $timer['timer_id']) ||
					!is_int($timer['relay_id']) ||
					!is_int($timer['timer_id']) ||
					$timer['relay_id'] < 0 ||
					$timer['relay_id'] > 15 ||
					$timer['timer_id'] < 0 ||
					$timer['timer_id'] > 15
				) {
					throw new RuntimeException('INVALID_TIMER_IDENTITY');
				}

				$identity = $timer['relay_id'] . ':' . $timer['timer_id'];

				if (isset($timerIdentities[$identity])) {
					throw new RuntimeException(
						'DUPLICATE_TIMER_ID:RELAY_ID=' .
						$timer['relay_id'] .
						';TIMER_ID=' .
						$timer['timer_id']
					);
				}

				$timerIdentities[$identity] = true;
			}

			$oldTimers = json_decode(
				$old['timers_json'],
				true,
				512,
				JSON_THROW_ON_ERROR
			);

			if (!is_array($oldTimers)) {
				throw new RuntimeException('INVALID_STORED_TIMER_JSON');
			}

			$timerChanged = (
				$encode($oldTimers) !== $encode($incomingTimers)
			);

			$timerRevision = (int)$old['timer_revision'];

			$timersUpdatedAt = $old['timers_updated_at'] !== null
				? (int)$old['timers_updated_at']
				: null;

			// اولین Snapshot معتبر یا تغییر واقعی Timerها
			if ($timerRevision < 1) {
				$timerRevision = 1;
			} elseif ($timerChanged) {
				if ($timerRevision >= 2147483647) {
					throw new RuntimeException('TIMER_REVISION_EXHAUSTED');
				}

				$timerRevision++;
			}

			// زمان اولین تأیید معتبر پس از مهاجرت نیز باید ثبت شود.
			if ($timersUpdatedAt === null || $timerChanged) {
				$timersUpdatedAt = $now;
			}
			// هر Poll معتبر، زمان دریافت را تازه می‌کند.
			$values['timer_revision'] = $timerRevision;
			$values['timers_received_at'] = $now;
			$values['timers_updated_at'] = $timersUpdatedAt;
			$values['timers_json'] = $encode($incomingTimers);
			
            $values['ack_versions_json'] = $encode(
                $packet['ack_versions'] ?? array()
            );

            $values['last_packet_json'] = $encode($packet);
            $values['packet_length'] =
                $packet['packet_length'] ?? null;
            $values['raw_hex'] = $packet['raw_hex'] ?? null;
            $values['remote_addr'] =
                $packet['remote_addr'] ?? null;
        } else {
            // در Relay Push فقط وضعیت رله تغییر می‌کند.
            $values['relays_json'] = $encode(
                array_map('intval', str_split($reported))
            );
        }

        $stmt = $pdo->prepare("
            UPDATE devices SET
                ip = ?,
                device_info = ?,
                device_info_2 = ?,
                device_type = ?,
                relay_cap = ?,
                touch_cap = ?,
                relay_count = ?,
                touch_count = ?,
                relays_json = ?,
                touches_json = ?,
                relay_raw_hex = ?,
                touch_raw_hex = ?,
                timer_count = ?,
                has_ackver = ?,
                timers_json = ?,
				timer_revision = ?,
				timers_received_at = ?,
				timers_updated_at = ?,
                ack_versions_json = ?,
                reported = ?,
                desired = ?,
                last_counter = ?,
                last_seen = ?,
                relay_next_version_json = ?,
                relay_commands_json = ?,
                last_packet_json = ?,
                packet_length = ?,
                raw_hex = ?,
                remote_addr = ?,
                updated_at = ?
            WHERE mac = ?
        ");

        $stmt->execute(array(
            $values['ip'],
            $values['device_info'],
            $values['device_info_2'],
            $values['device_type'],
            $values['relay_cap'],
            $values['touch_cap'],
            $values['relay_count'],
            $values['touch_count'],
            $values['relays_json'],
            $values['touches_json'],
            $values['relay_raw_hex'],
            $values['touch_raw_hex'],
            $values['timer_count'],
            $values['has_ackver'],
            $values['timers_json'],
			$values['timer_revision'],
			$values['timers_received_at'],
			$values['timers_updated_at'],
            $values['ack_versions_json'],
            $reported,
            $desired,
            $lastCounter,
            $lastSeen,
            $encode((object)$nextVersions),
            $encode((object)$commands),
            $values['last_packet_json'],
            $values['packet_length'],
            $values['raw_hex'],
            $values['remote_addr'],
            $now,
            $mac
        ));

        // اولین ثبت دستگاه فقط baseline است.
// برای دستگاه موجود، تغییرات معنادار ثبت می‌شوند.
        if (!$isNew) {
            $newSemantic = array(
                'ip' => $values['ip'],
                'relays' => json_decode(
                    $values['relays_json'], true
                ),
                'touches' => json_decode(
                    $values['touches_json'], true
                ),
                'timers' => json_decode(
                    $values['timers_json'], true
                ),
                'device_info' => $values['device_info'], 
                'device_type' => $values['device_type'],
                'relay_cap' => $values['relay_cap'],
                'touch_cap' => $values['touch_cap'],
                'relay_count' => $values['relay_count'],
                'touch_count' => $values['touch_count'],
                'timer_count' => $values['timer_count'],
                'has_ackver' => $values['has_ackver'],
                'ack_versions' => json_decode(
                    $values['ack_versions_json'], true
                )
            );

            $oldSemantic = array(
                'ip' => $old['ip'],
                'relays' => json_decode($old['relays_json'], true),
                'touches' => json_decode($old['touches_json'], true),
                'timers' => json_decode($old['timers_json'], true),
                'device_info' => $old['device_info'], 
                'device_type' => $old['device_type'],
                'relay_cap' => $old['relay_cap'],
                'touch_cap' => $old['touch_cap'],
                'relay_count' => $old['relay_count'],
                'touch_count' => $old['touch_count'],
                'timer_count' => $old['timer_count'],
                'has_ackver' => $old['has_ackver'],
                'ack_versions' => json_decode(
                    $old['ack_versions_json'], true
                )
            );

            $changed = array();
            $oldChanged = array();
            $newChanged = array();

            foreach ($newSemantic as $field => $newValue) {
                if ($encode($oldSemantic[$field]) !==
                    $encode($newValue)) {
                    $changed[] = $field;
                    $oldChanged[$field] = $oldSemantic[$field];
                    $newChanged[$field] = $newValue;
                }
            }

            if ($changed) {
                $stmt = $pdo->prepare("
                    INSERT INTO device_history (
                        mac,
                        event_time,
                        event_type,
                        source,
                        changed_fields_json,
                        old_values_json,
                        new_values_json,
                        old_ip,
                        new_ip,
                        packet_json,
                        remote_addr
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute(array(
                    $mac,
                    $lastSeen,
                    'device_state_changed',
                    $source,
                    $encode($changed),
                    $encode($oldChanged),
                    $encode($newChanged),
                    isset($oldChanged['ip'])
                        ? $oldChanged['ip'] : null,
                    isset($newChanged['ip'])
                        ? $newChanged['ip'] : null,
                    null,
                    $values['remote_addr']
                ));
            }
        }

			if ($manageTransaction) {
				$pdo->commit();
			}

			return true;

    } catch (Throwable $e) {
		if ($manageTransaction && $pdo->inTransaction()) {
			$pdo->rollBack();
		}

        error_log(
            '[SQLITE DEVICE SYNC] MAC=' . $mac .
            ' ERROR=' . $e->getMessage()
        );

        return false;
    }
}


function sqlite_process_device_post(
    $mac,
    $reported,
    $ip,
    $counter,
    $deviceInfo2,
    $ackVersions,
    $relayCount,
    array $record
) {
    require_once __DIR__ . '/database.php';

    $db = app_db();

    try {
        $db->exec('BEGIN IMMEDIATE');

        $stmt = $db->prepare("
            SELECT *
            FROM devices
            WHERE mac = ?
            LIMIT 1
        ");
        $stmt->execute(array($mac));
        $row = $stmt->fetch();
		
		if (!$row) {
			$db->exec('ROLLBACK');

			return array(
				'status' => 'DEVICE_NOT_FOUND'
			);
		}
		
        $all = array();

        if ($row) {
            $next = json_decode(
                $row['relay_next_version_json'],
                true
            );

            $commands = json_decode(
                $row['relay_commands_json'],
                true
            );

            if (!is_array($next) || !is_array($commands)) {
                throw new RuntimeException(
                    'INVALID_SQLITE_COMMAND_STATE'
                );
            }

            $all[$mac] = array(
                'reported' => $row['reported'],
                'desired' => $row['desired'],
                'last_counter' => $row['last_counter'],
                'last_seen' => $row['last_seen'],
                'relay_next_version' => $next,
                'relay_commands' => $commands
            );

            $commandState = array(
                'desired' => $row['desired'],
                'relay_next_version' => $next,
                'relay_commands' => $commands
            );
        } else {
            $commandState = false;
        }

        $response = $reported;
        $counterAccepted = true;
        $serverLastCounter = null;
        $commandVersions = array_fill(
            0,
            $relayCount,
            '0'
        );

        $updated = apply_device_post_state(
            $all,
            $mac,
            $reported,
            $ip,
            $counter,
            $deviceInfo2,
            $response,
            $counterAccepted,
            $serverLastCounter,
            $commandVersions,
            $ackVersions,
            $relayCount,
            $commandState
        );

        if (!$counterAccepted) {
            $db->exec('ROLLBACK');

            return array(
                'status' => 'REPLAY_OR_STALE_COUNTER',
                'last_counter' => $serverLastCounter
            );
        }

        $entry = $updated[$mac] ?? null;

        if (
            !is_array($entry) ||
            !sqlite_sync_device_state(
                $mac,
                $entry,
                $record,
                'device',
                false
            )
        ) {
            throw new RuntimeException(
                'SQLITE_DEVICE_STATE_SYNC_FAILED'
            );
        }

        $db->exec('COMMIT');

        return array(
            'status' => 'OK',
            'response' => $response,
            'command_versions' => $commandVersions
        );

    } catch (Throwable $e) {

        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }

        error_log(
            '[SQLITE DEVICE POST] MAC=' . $mac .
            ' ERROR=' . $e->getMessage()
        );

        return array(
            'status' => 'STORAGE_ERROR'
        );
    }
}


function sqlite_process_relay_push(
    $mac,
    $channel,
    $state,
    $counter
) {
    require_once __DIR__ . '/database.php';

    $db = app_db();

    try {
        $db->exec('BEGIN IMMEDIATE');

        $stmt = $db->prepare("
            SELECT *
            FROM devices
            WHERE mac = ?
            LIMIT 1
        ");
        $stmt->execute(array($mac));
        $row = $stmt->fetch();

        if (!$row) {
            $db->exec('ROLLBACK');

            return array(
                'status' => 'DEVICE_NOT_FOUND'
            );
        }

        $commands = json_decode(
            $row['relay_commands_json'],
            true
        );

        $next = json_decode(
            $row['relay_next_version_json'],
            true
        );

        if (!is_array($commands) || !is_array($next)) {
            throw new RuntimeException(
                'INVALID_SQLITE_COMMAND_STATE'
            );
        }

        $reported = $row['reported'];

        if (
            !is_string($reported) ||
            !preg_match('/^[01]+$/', $reported) ||
            $channel < 0 ||
            $channel >= strlen($reported)
        ) {
            $db->exec('ROLLBACK');

            return array(
                'status' => 'INVALID_RELAY_STATE'
            );
        }

        $all = array(
            $mac => array(
                'reported' => $reported,
                'desired' => $row['desired'],
                'last_counter' => $row['last_counter'],
                'last_seen' => $row['last_seen'],
                'relay_next_version' => $next,
                'relay_commands' => $commands
            )
        );

        $response = '';
        $counterAccepted = true;
        $serverLastCounter = null;

        $updated = apply_relay_push_state(
            $all,
            $mac,
            $channel,
            $state,
            $counter,
            $response,
            $counterAccepted,
            $serverLastCounter
        );

        if (!$counterAccepted) {
            $db->exec('ROLLBACK');

            return array(
                'status' => 'REPLAY_OR_STALE_COUNTER',
                'last_counter' => $serverLastCounter
            );
        }

        $entry = $updated[$mac] ?? null;

        if (
            !is_array($entry) ||
            !sqlite_sync_device_state(
                $mac,
                $entry,
                null,
                'relay_push',
                false
            )
        ) {
            throw new RuntimeException(
                'SQLITE_RELAY_PUSH_SYNC_FAILED'
            );
        }

        $db->exec('COMMIT');

        return array(
            'status' => 'OK',
            'response' => $response
        );

    } catch (Throwable $e) {

        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }

        error_log(
            '[SQLITE RELAY PUSH] MAC=' . $mac .
            ' ERROR=' . $e->getMessage()
        );

        return array(
            'status' => 'STORAGE_ERROR'
        );
    }
}

