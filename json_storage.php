<?php

// -----------------------------------------------------
// ذخیره‌سازی امن JSON
// دارای Lock، فایل موقت و جایگزینی Atomic
// -----------------------------------------------------
/**
 * قفل مشترک برای هماهنگی تمام عملیات تغییردهنده JSON
 * فایل قفل در پوشه محافظت‌شده private_data قرار دارد.
 */
function storage_gate_acquire()
{
    $lockPath = __DIR__ . '/private_data/storage_gate.lock';

    $lock = @fopen($lockPath, 'c');

    if (!$lock) {
        throw new RuntimeException(
            'STORAGE_GATE_OPEN_FAILED'
        );
    }

    if (!flock($lock, LOCK_EX)) {
        fclose($lock);

        throw new RuntimeException(
            'STORAGE_GATE_LOCK_FAILED'
        );
    }

    return $lock;
}

function storage_gate_release($lock)
{
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

