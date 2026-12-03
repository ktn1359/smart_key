<?php
require_once __DIR__ . '/admin_auth.php';
require_once __DIR__ . '/database.php';

admin_require_login();

// view.php - Dashboard to view received packets
date_default_timezone_set('Asia/Tehran');

$history = [];
$historyDbError = false;

$deviceStates = [];
$deviceDbError = false;

try {
    $stmt = app_db()->query("
        SELECT
            mac,
            ip,
            reported,
            desired,
            last_seen
        FROM devices
        ORDER BY mac ASC
    ");

    while ($device = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $deviceStates[$device['mac']] = $device;
    }

} catch (Throwable $e) {
    $deviceDbError = true;

    error_log(
        '[DASHBOARD SQLITE READ] ' . $e->getMessage()
    );
}

$selectedMac = trim($_GET['mac'] ?? '');
$selectedField = $_GET['field'] ?? '';
$allowedFields = ['relays', 'touches', 'timers', 'ip', 'device_info'];

if (!in_array($selectedField, $allowedFields, true)) {
    $selectedField = '';
}

$historyLimit = (int)($_GET['limit'] ?? 20);
if (!in_array($historyLimit, [20, 50, 100], true)) {
    $historyLimit = 20;
}

try {
    $sql = "
        SELECT
            h.id,
            h.mac,
            h.event_time,
            h.event_type,
            h.source,
            h.changed_fields_json,
            h.old_values_json,
            h.new_values_json,
            d.ip AS current_ip
        FROM device_history h
        LEFT JOIN devices d ON d.mac = h.mac
        WHERE 1=1
    ";

    $params = [];

    if ($selectedMac !== '') {
        $sql .= " AND h.mac = :mac";
        $params[':mac'] = $selectedMac;
    }

    if ($selectedField !== '') {
        $sql .= " AND h.changed_fields_json LIKE :field";
        $params[':field'] = '%"' . $selectedField . '"%';
    }

    $sql .= " ORDER BY h.id DESC LIMIT " . $historyLimit;

    $stmt = app_db()->prepare($sql);
    $stmt->execute($params);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    $historyDbError = true;
    error_log('[DASHBOARD HISTORY READ] ' . $e->getMessage());
}


// تبدیل آرایه وضعیت کانال‌ها به بایت‌های HEX
// ترتیب بیت‌ها مطابق بسته دستگاه است: کانال اول = بیت صفر
function bits_to_hex($bits)
{
    if (!is_array($bits) || empty($bits)) {
        return '-';
    }

    $hex = '';
    $count = count($bits);

    for ($offset = 0; $offset < $count; $offset += 8) {
        $byte = 0;

        for ($bit = 0; $bit < 8 && ($offset + $bit) < $count; $bit++) {
            $byte |= (((int)$bits[$offset + $bit] & 1) << $bit);
        }

        $hex .= sprintf('%02X', $byte);
    }

    return $hex;
}
/*// اکشن پاکسازی تاریخچه
if (isset($_POST['clear_history'])) {
    @file_put_contents($storageFile, json_encode([]));
    header("Location: view.php");
    exit;
}*/
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
     <meta http-equiv="refresh" content="15;" >

    <title>لاگ بسته‌های دریافتی KP-4000</title>
    <style>
        * { box-sizing: border-box; font-family: Tahoma, Segoe UI, sans-serif; }
        body { background: #f0f2f5; margin: 0; padding: 20px; color: #333; }
        .container { max-width: 1200px; margin: auto; }
        .header { display: flex; justify-content: space-between; align-items: center; background: #fff; padding: 15px 25px; border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); margin-bottom: 20px; }
        .header h2 { margin: 0; font-size: 18px; color: #1e293b; }
        .btn { padding: 8px 16px; border: none; border-radius: 6px; cursor: pointer; text-decoration: none; font-size: 13px; font-weight: bold; }
        .btn-reload { background: #0284c7; color: white; margin-left: 8px; }
        .btn-clear { background: #ef4444; color: white; }
        .card { background: #fff; border-radius: 12px; padding: 20px; margin-bottom: 15px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
        .card-top { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; margin-bottom: 12px; }
        .badge { background: #e0f2fe; color: #0369a1; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: bold; direction: ltr; }
        .badge-ip { background: #fef3c7; color: #92400e; margin-left: 8px; }
        .badge-time { background: #f1f5f9; color: #475569; }
        .io-container { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
        .io-box { flex: 1; min-width: 280px; background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px; border-radius: 8px; }
        .io-box h4 { margin: 0 0 10px 0; font-size: 13px; color: #475569; }
        .bits-grid { display: flex; gap: 6px; direction: ltr; }
        .bit { flex: 1; text-align: center; padding: 6px 2px; border-radius: 6px; font-size: 11px; font-weight: bold; }
        .bit-on { background: #22c55e; color: white; }
        .bit-off { background: #cbd5e1; color: #475569; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; text-align: center; }
        th, td { border: 1px solid #e2e8f0; padding: 6px 8px; }
        th { background: #f1f5f9; color: #475569; }
        .hex-code { direction: ltr; font-family: monospace; font-size: 11px; background: #1e293b; color: #38bdf8; padding: 8px; border-radius: 6px; word-break: break-all; margin-top: 10px; }
        .empty { text-align: center; padding: 40px; color: #94a3b8; }
.device-history-link {
    display: inline-block;
    margin-top: 12px;
    padding: 7px 12px;
    background: #e0f2fe;
    color: #0369a1;
    border-radius: 6px;
    text-decoration: none;
    font-size: 12px;
    font-weight: bold;
}

.history-filters {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    align-items: center;
}

.history-filters select {
    padding: 8px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    min-width: 150px;
}

    </style>
</head>
<body>

<div class="container">
    <div class="header">
        <h2>سیستم مانیتورینگ تغییرات دستگاه‌ها(آخرین <?= count($history) ?> رخداد)</h2>
        <div>
            <a href="view.php" class="btn btn-reload">بروزرسانی 🔄</a>
				 <form method="POST"
					  action="admin_action.php"
					  style="display:inline;"
					  onsubmit="return confirm('تاریخچه پاک شود؟');">

					<input type="hidden" name="action" value="clear_history">

					<input type="hidden"
						   name="csrf_token"
						   value="<?= htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

 
				</form>
				<form method="POST" action="logout.php" style="display:inline;">

					<input type="hidden"
						   name="csrf_token"
						   value="<?= htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

					<button type="submit" class="btn btn-reload">
						خروج مدیر
					</button>
				</form>
        </div>
    </div>
	<?php foreach ($deviceStates as $mac => $device): ?>
	<?php
			$lastSeen = isset($device['last_seen'])
				? (int)$device['last_seen']
				: 0;

			$age = $lastSeen > 0
				? max(0, time() - $lastSeen)
				: -1;

			if ($age < 0 || $age > 30) {
				$statusText = 'OFFLINE';
				$statusColor = '#ef4444';
			} elseif ($age > 20) {
				$statusText = 'UNSTABLE';
				$statusColor = '#f59e0b';
			} else {
				$statusText = 'ONLINE';
				$statusColor = '#22c55e';
			}
		?>

		<div class="card">
			<div class="card-top">
				<strong><?= htmlspecialchars($mac) ?></strong>

				<span style="
					background: <?= $statusColor ?>;
					color:white;
					padding:5px 12px;
					border-radius:20px;
					font-size:12px;">
					<?= $statusText ?>
				</span>
			</div>

			<div>
				IP:
				<?= htmlspecialchars($device['ip'] ?? '-') ?>
			</div>

			<div>
				آخرین ارتباط موفق:
				<?= $lastSeen > 0
					? date('Y-m-d H:i:s', $lastSeen)
					: '-' ?>
			</div>

			<div>
				زمان سپری‌شده:
				<?= $age >= 0 ? $age . ' ثانیه' : '-' ?>
			</div>
			<form method="POST" action="admin_action.php"
				  style="margin-top:15px;">

				<input type="hidden" name="action" value="set">

				<input type="hidden"
					   name="mac"
					   value="<?= htmlspecialchars($mac, ENT_QUOTES, 'UTF-8') ?>">

				<input type="hidden"
					   name="csrf_token"
					   value="<?= htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">


				<a class="device-history-link"
				   href="view.php?mac=<?= urlencode($mac) ?>#history">
					مشاهده تاریخچه این دستگاه
				</a>


				<label>وضعیت درخواستی رله‌ها (از چپ به راست):</label>

				<input
					type="text"
					name="state"
					value="<?= htmlspecialchars(
						isset($device['reported']) ? $device['reported'] : '',
						ENT_QUOTES,
						'UTF-8'
					) ?>"
					pattern="[01]{1,16}"
					maxlength="16"
					required
					style="direction:ltr; width:150px; padding:7px;"
				>

				<button type="submit" class="btn btn-reload">
					ارسال فرمان
				</button>
			</form>
			<form method="POST" action="admin_action.php"
				  style="display:inline;">

				<input type="hidden" name="action" value="clear">

				<input type="hidden"
					   name="mac"
					   value="<?= htmlspecialchars($mac, ENT_QUOTES, 'UTF-8') ?>">
			<input type="hidden"
					   name="csrf_token"
					   value="<?= htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

				<button type="submit" class="btn btn-clear">
					لغو فرمان معوق
				</button>
			</form>
		</div>

	<?php endforeach; ?>


<div class="card" id="history">
    <h3>تاریخچه تغییرات دستگاه‌ها</h3>

    <form method="GET" action="view.php" class="history-filters">

        <select name="mac">
            <option value="">همه دستگاه‌ها</option>

            <?php foreach ($deviceStates as $mac => $device): ?>
                <option value="<?= htmlspecialchars($mac, ENT_QUOTES, 'UTF-8') ?>"
                    <?= $selectedMac === $mac ? 'selected' : '' ?>>
                    <?= htmlspecialchars($mac) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="field">
            <option value="">همه تغییرات</option>
            <option value="relays" <?= $selectedField === 'relays' ? 'selected' : '' ?>>رله‌ها</option>
            <option value="touches" <?= $selectedField === 'touches' ? 'selected' : '' ?>>تاچ‌ها</option>
            <option value="timers" <?= $selectedField === 'timers' ? 'selected' : '' ?>>تایمرها</option>
            <option value="ip" <?= $selectedField === 'ip' ? 'selected' : '' ?>>آدرس IP</option>
            <option value="device_info" <?= $selectedField === 'device_info' ? 'selected' : '' ?>>اطلاعات دستگاه</option>
        </select>

        <select name="limit">
            <option value="20" <?= $historyLimit === 20 ? 'selected' : '' ?>>۲۰ رخداد</option>
            <option value="50" <?= $historyLimit === 50 ? 'selected' : '' ?>>۵۰ رخداد</option>
            <option value="100" <?= $historyLimit === 100 ? 'selected' : '' ?>>۱۰۰ رخداد</option>
        </select>

        <button type="submit" class="btn btn-reload">اعمال فیلتر</button>
        <a href="view.php#history" class="btn btn-reload">نمایش همه</a>

    </form>

    <p style="font-size:12px;color:#64748b;">
        <?= count($history) ?> رخداد نمایش داده شده است.
    </p>
</div>


<?php if ($historyDbError): ?>

    <div class="card empty">
        خطا در خواندن تاریخچه SQLite
    </div>

<?php elseif (empty($history)): ?>

    <div class="card empty">
        هنوز تغییر معناداری ثبت نشده است.
    </div>

<?php else: ?>

    <?php foreach ($history as $row): ?>

        <?php
        $changedFields = json_decode(
            $row['changed_fields_json'] ?? '[]',
            true
        );

        $oldValues = json_decode(
            $row['old_values_json'] ?? '{}',
            true
        );

        $newValues = json_decode(
            $row['new_values_json'] ?? '{}',
            true
        );

        if (!is_array($changedFields)) {
            $changedFields = [];
        }

        if (!is_array($oldValues)) {
            $oldValues = [];
        }

        if (!is_array($newValues)) {
            $newValues = [];
        }

        $fieldLabels = [
            'ip' => 'آدرس IP',
            'relays' => 'وضعیت رله‌ها',
            'touches' => 'وضعیت تاچ‌ها',
            'timers' => 'تایمرها',
            'device_info' => 'اطلاعات دستگاه',
            'device_type' => 'نوع دستگاه',
            'relay_cap' => 'ظرفیت رله',
            'touch_cap' => 'ظرفیت تاچ',
            'relay_count' => 'تعداد رله',
            'touch_count' => 'تعداد تاچ',
            'timer_count' => 'تعداد تایمر',
            'has_ackver' => 'وضعیت ACK',
            'ack_versions' => 'نسخه فرمان‌ها'
        ];
        ?>

        <div class="card">

            <div class="card-top">

                <div>
                    <span class="badge">
                        <?= htmlspecialchars($row['mac']) ?>
                    </span>

                    <span class="badge badge-ip">
                        <?= htmlspecialchars($row['current_ip'] ?? '-') ?>
                    </span>
                </div>

                <span class="badge badge-time">
                    زمان رخداد:
                    <?= date('Y-m-d H:i:s', (int)$row['event_time']) ?>
                </span>

            </div>

            <div style="margin-bottom:12px; font-size:12px;">
                نوع رخداد:
                <?= htmlspecialchars($row['event_type']) ?>

                &nbsp; | &nbsp;

                منبع:
                <?= htmlspecialchars($row['source']) ?>
            </div>

            <table>

                <thead>
                    <tr>
                        <th>فیلد تغییرکرده</th>
                        <th>مقدار قبلی</th>
                        <th>مقدار جدید</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($changedFields as $field): ?>

                    <?php
                    $oldValue = $oldValues[$field] ?? null;
                    $newValue = $newValues[$field] ?? null;

                    $fieldLabel = $fieldLabels[$field] ?? $field;
                    ?>

                    <?php if (
                        in_array($field, ['relays', 'touches'], true) &&
                        is_array($newValue)
                    ): ?>

                        <?php
                        $oldBits = is_array($oldValue)
                            ? $oldValue
                            : [];

                        $newBits = $newValue;

                        $count = max(
                            count($oldBits),
                            count($newBits)
                        );

                        $prefix = $field === 'relays' ? 'R' : 'T';
                        ?>

                        <tr>
                            <td colspan="3">
                                **<?= htmlspecialchars($fieldLabel) ?>**
                                <div class="bits-grid" style="margin-top:8px; flex-wrap:wrap;">

                                    <?php for ($i = 0; $i < $count; $i++): ?>

                                        <?php
                                        $oldBit = array_key_exists($i, $oldBits)
                                            ? (int)$oldBits[$i]
                                            : null;

                                        $newBit = array_key_exists($i, $newBits)
                                            ? (int)$newBits[$i]
                                            : null;

                                        $oldText = $oldBit === null
                                            ? '-'
                                            : ($oldBit ? 'روشن' : 'خاموش');

                                        $newText = $newBit === null
                                            ? '-'
                                            : ($newBit ? 'روشن' : 'خاموش');
                                        ?>

                                        <span class="bit <?= $newBit ? 'bit-on' : 'bit-off' ?>"
                                              style="min-width:85px; margin:3px;">

                                            <?= $prefix . ($i + 1) ?>

                                            <br>

                                            <?= $oldText ?>
                                            ←
                                            <?= $newText ?>

                                        </span>

                                    <?php endfor; ?>

                                </div>
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php
                        $oldText = json_encode(
                            $oldValue,
                            JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES
                        );

                        $newText = json_encode(
                            $newValue,
                            JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES
                        );
                        ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars($fieldLabel) ?>
                            </td>

                            <td dir="ltr">
                                <?= htmlspecialchars($oldText ?: '-') ?>
                            </td>

                            <td dir="ltr">
                                <?= htmlspecialchars($newText ?: '-') ?>
                            </td>

                        </tr>

                    <?php endif; ?>

                <?php endforeach; ?>

                </tbody>

            </table>

        </div>

    <?php endforeach; ?>

<?php endif; ?>
