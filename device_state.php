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
    &$serverLastCounter
) {
    $entry = (isset($all[$mac]) && is_array($all[$mac]))
        ? $all[$mac]
        : array();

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
    $useCounter,
    $counter,
    $deviceInfo2,
    &$response,
    &$counterAccepted,
    &$serverLastCounter,
    &$commandVersions,
    $ackVersions,
    $hasAckVer,
    $relayCount
) {
    $entry = (isset($all[$mac]) && is_array($all[$mac]))
        ? $all[$mac]
        : array();

    // جلوگیری از Counter تکراری یا قدیمی
    if ($useCounter && isset($entry['last_counter'])) {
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

    $desired = isset($entry['desired'])
        ? $entry['desired']
        : null;

    // رخدادهای مرتبط با قطع ارتباط یا راه‌اندازی مجدد
    // Bit 4: RESET_OCCURRED
    // Bit 5: POLL_FAILURE
    // Bit 6: WIFI_DISCONNECTED
    $recoveryEvents = ($deviceInfo2 & 0x70) !== 0;

    // در زمان بازیابی ارتباط، وضعیت واقعی دستگاه مرجع است.
    // فرمان‌های معوق قبلی سرور دیگر معتبر نیستند.
    if ($deviceStale || $recoveryEvents) {
        $desired = null;
    }

    if (!$hasAckVer) {

        // Legacy firmware: retain the old desired mechanism.
        if (
            is_string($desired) &&
            strlen($desired) === strlen($reported) &&
            preg_match('/^[01]+$/', $desired)
        ) {
            if ($desired === $reported) {
                $desired = null;
            } else {
                $response = $desired;
            }
        } else {
            $desired = null;
        }

    } else {
        // New firmware uses relay_commands + CMDVER.
        $desired = null;
    }

    // ACK: clear a pending command only when the device
    // reports exactly the version that PHP issued.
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

    if ($useCounter) {
        $entry['last_counter'] = $counter;
    }

    $all[$mac] = $entry;

    return $all;
}