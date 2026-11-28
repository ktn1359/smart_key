<?php
/*
 * test.php
 *
 * HTTP API دریافت وضعیت دستگاه‌های هوشمند KP-4000
 *
 * ============================================================
 * 1) روش ارتباط
 * ============================================================
 *
 * دستگاه اطلاعات را با HTTP POST و Content-Type زیر ارسال می‌کند:
 *
 * application/x-www-form-urlencoded
*
 * اطلاعات به صورت فیلدهای Key=Value ارسال می‌شوند.
 * مقادیر داده‌های باینری به شکل رشته HEX هستند.
 *
 * PHP این فیلدها را دریافت می‌کند، اعتبارسنجی می‌کند
 * و بسته باینری اصلی را مجدداً بازسازی می‌کند.
 *
 * سپس parse_packet() بسته بازسازی‌شده را تفسیر می‌کند.
 *
 * بنابراین HTTP POST متنی است، اما ساختار داخلی payload
 * مطابق ترتیب بایت‌های پروتکل دستگاه باقی می‌ماند.
 *
 *
 * ============================================================
 * 2) فیلدهای اصلی POST وضعیت دستگاه
 * ============================================================
 *
 * MAC:
 *   اندازه: 6 بایت = 12 کاراکتر HEX
 *   آدرس MAC دستگاه.
 *
 * IP:
 *   اندازه: 4 بایت = 8 کاراکتر HEX
 *   آدرس IPv4 دستگاه.
 *
 * DEVICE:
 *   اندازه: 1 بایت = 2 کاراکتر HEX
 *   شامل نوع دستگاه و ظرفیت رله‌ها و تاچ‌ها.
 *
 * DEVICE_INFO_2:
 *   اندازه: 1 بایت = 2 کاراکتر HEX
 *   اطلاعات وضعیت و رخدادهای تکمیلی دستگاه.
 *
 * RELAY:
 *   اندازه: متناسب با تعداد رله‌ها
 *   1 بایت برای حداکثر 8 کانال
 *   2 بایت برای 9 تا 16 کانال.
 *
 * TOUCH:
 *   اندازه: متناسب با تعداد تاچ‌ها
 *   1 بایت برای حداکثر 8 کانال
 *   2 بایت برای 9 تا 16 کانال.
 *
 * TIMER_COUNT:
 *   اندازه: عدد متنی
 *   تعداد رکوردهای تایمر ارسالی.
 *
 * TIMER0 ... TIMERn:
 *   هر رکورد: 12 بایت = 24 کاراکتر HEX
 *
 * ACKVER:
 *   اختیاری در نسخه‌های قدیمی‌تر پروتکل.
 *   در نسخه جدید به ازای هر رله یک عدد uint32
 *   با ترتیب بایت Little-Endian ارسال می‌شود.
 *
 * COUNTER:
 *   عدد متنی افزایشی برای جلوگیری از Replay.
 *
 * SIGNATURE:
 *   اندازه: 32 بایت = 64 کاراکتر HEX
 *   امضای HMAC-SHA256 بسته.
 *
 *
 * ============================================================
 * 3) ساختار داخلی payload بازسازی‌شده
 * ============================================================
 *
 * ترتیب بایت‌ها:
 *
 *   MAC             : 6 bytes
 *   IP              : 4 bytes
 *   DEVICE          : 1 byte
 *   DEVICE_INFO_2   : 1 byte
 *   RELAY           : 1 یا 2 bytes
 *   TOUCH           : 1 یا 2 bytes
 *   TIMER_COUNT     : 1 byte
 *   TIMER records   : هر رکورد 12 bytes
 *   ACKVER          : در نسخه جدید، 4 bytes به ازای هر رله
 *
 * امضای SIGNATURE به انتهای rawSigned اضافه می‌شود
 * اما جزو payload امضاشده نیست.
 *
 *
 * ============================================================
 * 4) ساختار هر رکورد تایمر: 12 بایت
 * ============================================================
 *
 * [0] timerId:
 *     بیت‌های بالا: شماره رله
 *     بیت‌های پایین: شناسه تایمر
 *
 * [1] typeStatus:
 *     نیم‌بایت پایین: نوع تایمر
 *     نیم‌بایت بالا: وضعیت تایمر
 *
 * [2] weekMask:
 *     ماسک روزهای هفته و بیت مربوط به حالت روزانه.
 *
 * [3] startHour
 * [4] startMinute
 *
 * [5..7] timeOn:
 *     عدد 24 بیتی Little-Endian، بر حسب ثانیه.
 *
 * [8..10] timeOff:
 *     عدد 24 بیتی Little-Endian، بر حسب ثانیه.
 *
 * [11] count:
 *     تعداد تکرار؛ مقدار 255 به معنی نامحدود.
 *
 *
 * ============================================================
 * 5) اعتبارسنجی امنیتی درخواست
 * ============================================================
 *
 * در نسخه جدید:
 *
 * HMAC-SHA256 با Secret اختصاصی هر دستگاه محاسبه می‌شود.
 *
 * داده امضاشده:
 *
 *   "DEVICE_TO_SERVER" + NUL
 *   + COUNTER + NUL
 *   + payload
 *
 * سپس SIGNATURE دریافتی با hash_equals مقایسه می‌شود.
 *
 * COUNTER نیز باید از آخرین Counter ثبت‌شده برای دستگاه
 * بزرگ‌تر باشد تا درخواست تکراری یا قدیمی پذیرفته نشود.
 *
 *
 * ============================================================
 * 6) پاسخ سرور به دستگاه
 * ============================================================
 *
 * در نسخه جدید دارای ACKVER:
 *
 * COUNTER=<counter>
 * &RELAY=<relay_states>
 * &CMDVER=<version_per_relay>
 * &SIGNATURE=<HMAC_SHA256>
 *
 * CMDVER شامل یک نسخه برای هر رله است.
 *
 * داده امضاشده پاسخ:
 *
 *   "SERVER_TO_DEVICE" + NUL
 *   + COUNTER + NUL
 *   + RELAY + NUL
 *   + CMDVER
 *
 * در نسخه قدیمی‌تر فاقد ACKVER، فیلد CMDVER وجود ندارد
* و قرارداد امضا نیز مطابق مسیر Legacy است.
 *
 *
 * ============================================================
 * 7) مسیرهای دیگر
 * ============================================================
 *
 * فرمان گزارش تغییر وضعیت یک رله:
 *
 *   COMMAND=RELAY
 *
 * این مسیر از handle_relay_push() پردازش می‌شود.
 *
 * تنظیم فرمان آزمایشی:
 *
 *   test.php?mac=AA:BB:CC:DD:EE:FF&set=0101
 *
 * پاک‌کردن فرمان آزمایشی:
 *
 *   test.php?mac=AA:BB:CC:DD:EE:FF&set=clear
 *
 * مشاهده آخرین بسته ذخیره‌شده:
 *
 *   test.php?last=1
 *
 * دسترسی مدیریتی:ADMIN_KEY
 * اگر ADMIN_KEY خالی باشد، کنترل کلید مدیریتی غیرفعال است.
 * بررسی و ایمن‌سازی این مسیر در بسته امنیتی بعدی انجام می‌شود.
 * ============================================================
 * نکته
 * ============================================================
 *
 * فایل باید با UTF-8 بدون BOM ذخیره شود.
 * قبل از تگ ابتدایی PHP نباید هیچ کاراکتر یا فاصله‌ای باشد.
 * تگ پایانی PHP عمداً استفاده نشده تا خروجی ناخواسته
 * وارد پاسخ HTTP نشود.
 */

// -----------------------------------------------------
// بارگذاری زیرساخت سرور 14050904
// -----------------------------------------------------

require_once __DIR__ . '/server_bootstrap.php';

require_once __DIR__ . '/http_response.php';

require_once __DIR__ . '/protocol_helpers.php';

require_once __DIR__ . '/packet_parser.php';

require_once __DIR__ . '/json_storage.php';

require_once __DIR__ . '/security_hmac.php';

require_once __DIR__ . '/response_builder.php';

require_once __DIR__ . '/device_state.php';

require_once __DIR__ . '/device_handlers.php';

// ---------------------------------------------------------------------
// کمکی‌های رمزگشایی
// ---------------------------------------------------------------------

/*
 * Shadow command journal for per-relay server commands.
 * This is storage-only in this phase; the current POLL response is unchanged.
 */
function queue_relay_command_shadow(&$entry, $desired)
{
    if (!is_string($desired) || !preg_match('/^[01]{1,16}$/', $desired)) {
        return false;
    }

    $next = (isset($entry['relay_next_version']) && is_array($entry['relay_next_version']))
        ? $entry['relay_next_version']
        : array();

    $commands = (isset($entry['relay_commands']) && is_array($entry['relay_commands']))
        ? $entry['relay_commands']
        : array();

    //$now = time();

    //for ($ch = 0; $ch < strlen($desired); $ch++) {
        //$last = isset($next[$ch]) ? (int)$next[$ch] : 0;
		$now = time();

		$reported = isset($entry['reported'])
			? $entry['reported']
			: '';

		if (!is_string($reported) ||
			strlen($reported) !== strlen($desired) ||
			!preg_match('/^[01]+$/', $reported)) {
			return false;
		}

		for ($ch = 0; $ch < strlen($desired); $ch++) {

			// فقط برای رله‌ای که وضعیتش تغییر می‌کند فرمان بساز.
			if ($desired[$ch] === $reported[$ch]) {
				continue;
			}

			$last = isset($next[$ch]) ? (int)$next[$ch] : 0;	
			
        // CMDVER is planned as uint32_t on the device. Never wrap around.
        if ($last < 0 || $last >= 4294967295) {
            return false;
        }

        $version = $last + 1;
        $next[$ch] = $version;
        $commands[$ch] = array(
            'version'    => $version,
            'state'      => (int)$desired[$ch],
            'pending'    => true,
            'created_at' => $now
        );
    }

    $entry['relay_next_version'] = $next;
    $entry['relay_commands'] = $commands;

    return true;
}

function clear_relay_command_shadow(&$entry)
{
    if (!isset($entry['relay_commands']) || !is_array($entry['relay_commands'])) {
        return;
    }

    foreach ($entry['relay_commands'] as $ch => $command) {
        if (is_array($command)) {
            $entry['relay_commands'][$ch]['pending'] = false;
            $entry['relay_commands'][$ch]['cleared_at'] = time();
        }
    }
}

// ---------------------------------------------------------------------
// GET: تنظیم فرمان تستی و نمایش آخرین بسته
// ---------------------------------------------------------------------
function handle_admin_get()
{
    // مسیرهای قدیمی مدیریت دیگر مجاز نیستند.
    if (isset($_GET['set']) || isset($_GET['last'])) {
        fail(403, 'ADMIN_ROUTE_DISABLED');
    }

    respond(
        200,
        'OK;test.php;POST a signed device packet here'
    );
}
// ---------------------------------------------------------------------
// نقطه‌ی ورود
// ---------------------------------------------------------------------
	try {
    $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

    if ($method === 'POST') {
        handle_device_post();
    } else {
        handle_admin_get();
    }
} catch (Throwable $e) {

    error_log(
        '[UNCAUGHT EXCEPTION] Class=' . get_class($e) .
        ' Message=' . $e->getMessage() .
        ' File=' . $e->getFile() .
        ' Line=' . $e->getLine()
    );

    fail(500, 'EXCEPTION');
}