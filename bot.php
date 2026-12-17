<?php
/**
 * ============================================================================
 * 🤖 ربات تلگرام یادآور هوشمند فارسی (متن + ویس 🎙 + منوی دکمه‌ای)
 * نسخه فوق‌سریع PHP تک‌فایلی برای هاست سی‌پنل (VIPHost / هر هاست PHP)
 * بدون نیاز به دیتابیس MySQL یا اکستنشن خاص — فقط آپلود در public_html!
 * ============================================================================
 */

// 👇 فقط این ۲ خط را با کلیدهای خودت پر کن:
define('TELEGRAM_BOT_TOKEN','');
define('GEMINI_API_KEY',  '');

// اختیاری: اگر می‌خواهی فقط خودت به ربات دسترسی داشته باشی آیدی عددی تلگرامت را اینجا بگذار (مثلاً '123456789')
define('ALLOWED_CHAT_IDS',   '');
define('TIMEZONE',           'Asia/Tehran');
define('GEMINI_MODEL',       'gemini-3.5-flash-lite');

date_default_timezone_set(TIMEZONE);

// مسیر فایل ذخیره‌سازی امن (شروع با <?php exit; برای جلوگیری از خوانده شدن در مرورگر)
define('STORE_FILE', __DIR__ . '/reminders_store.php');

// ============================================================================
// ۱. روتر اصلی (اجرای کرون‌جاب از CLI/URL، صفحه setup، و وبهوک تلگرام)
// ============================================================================

if (PHP_SAPI === 'cli') {
    $arg = $argv[1] ?? 'cron';
    if ($arg === 'cron') {
        $res = processDueReminders();
        echo "OK sent={$res['sent']} failed={$res['failed']}\n";
    }
    exit;
}

$action = $_GET['action'] ?? '';

if ($action === 'cron') {
    header('Content-Type: text/plain; charset=utf-8');
    $res = processDueReminders();
    echo "OK sent={$res['sent']} failed={$res['failed']}";
    exit;
}

if ($action === 'setup') {
    header('Content-Type: text/plain; charset=utf-8');
    if (TELEGRAM_BOT_TOKEN === '' || TELEGRAM_BOT_TOKEN === 'PASTE_TELEGRAM_TOKEN_HERE') {
        exit("❌ لطفاً اول در خط ۱۲ فایل bot.php توکن ربات تلگرام (TELEGRAM_BOT_TOKEN) را قرار بده!");
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'https';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $scriptPath = strtok($_SERVER['REQUEST_URI'] ?? '/bot.php', '?');
    $webhookUrl = "{$scheme}://{$host}{$scriptPath}";

    $hookRes = telegramApi('setWebhook', [
        'url' => $webhookUrl,
        'drop_pending_updates' => true,
        'allowed_updates' => ['message', 'callback_query']
    ]);

    telegramApi('setMyCommands', [
        'commands' => [
            ['command' => 'start', 'description' => 'شروع و راهنمای ربات'],
            ['command' => 'new',   'description' => 'ثبت یادآوری جدید با دکمه'],
            ['command' => 'list',  'description' => 'لیست همه یادآوری‌های پیش‌رو'],
            ['command' => 'today', 'description' => 'برنامه و کارهای امروز'],
            ['command' => 'myid',  'description' => 'نمایش آیدی عددی تلگرام شما']
        ]
    ]);

    $aiStatus = 'ℹ️ کلید Gemini وارد نشده (حالت دکمه‌ای + متن فارسی فعال است).';
    if (trim(GEMINI_API_KEY) !== '' && GEMINI_API_KEY !== 'PASTE_GEMINI_API_KEY_HERE') {
        try {
            $t = callGeminiApi(GEMINI_API_KEY, 'فقط کلمه OK را برگردان', null, null, false);
            $aiStatus = "✅ هوش مصنوعی Gemini تست شد و ویس فارسی فعال است! ({$t['modelUsed']})";
        } catch (Throwable $e) {
            $aiStatus = "⚠️ خطا در تست Gemini: " . $e->getMessage();
        }
    }

    if (!empty($hookRes['ok'])) {
        echo "✅ ۱. وبهوک تلگرام با موفقیت وصل شد به:\n{$webhookUrl}\n\n";
        echo "{$aiStatus}\n\n";
        echo "⏰ ۲. حالا در cPanel بخش Cron Jobs یک کرون ۱ دقیقه‌ای (* * * * *) با دستور زیر بساز:\n";
        echo "php " . __FILE__ . " cron\n\n";
        echo "🎉 بعدش برو توی تلگرام داخل رباتت و /start بزن!";
    } else {
        echo "❌ خطا در ثبت وبهوک تلگرام:\n" . json_encode($hookRes, JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawBody = file_get_contents('php://input');
    $update = json_decode($rawBody, true);
    if (is_array($update)) {
        try {
            handleTelegramUpdate($update);
        } catch (Throwable $e) {
            error_log('Bot error: ' . $e->getMessage());
        }
    }
    echo 'OK';
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
echo "🤖 ربات تلگرام یادآور هوشمند روی هاست شما فعال است!\nبرای اتصال اولیه وبهوک، آخر آدرس ?action=setup اضافه کن.";
exit;

// ============================================================================
// ۲. لایه ذخیره‌سازی امن با قفل فایل (flock) — بدون نیاز به MySQL
// ============================================================================

function withStore(callable $fn) {
    $fp = fopen(STORE_FILE, 'c+');
    if (!$fp) {
        throw new RuntimeException('Cannot open store file');
    }
    flock($fp, LOCK_EX);
    $content = stream_get_contents($fp);
    $json = preg_replace('/^<\?php\s+exit;\s*\?>\s*/', '', (string)$content);
    $store = json_decode($json, true);
    if (!is_array($store)) {
        $store = ['nextId' => 1, 'reminders' => [], 'states' => []];
    }
    $store['nextId'] = $store['nextId'] ?? 1;
    $store['reminders'] = is_array($store['reminders'] ?? null) ? $store['reminders'] : [];
    $store['states'] = is_array($store['states'] ?? null) ? $store['states'] : [];

    $changed = false;
    $result = $fn($store, $changed);

    if ($changed) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, "<?php exit; ?>\n" . json_encode($store, JSON_UNESCAPED_UNICODE));
        fflush($fp);
    }

    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

function insertReminder($chatId, $title, $notes, $remindAtSec, $nowSec) {
    return withStore(function (&$store, &$changed) use ($chatId, $title, $notes, $remindAtSec, $nowSec) {
        $id = $store['nextId']++;
        $store['reminders'][] = [
            'id' => $id,
            'chat_id' => (string)$chatId,
            'title' => trim($title),
            'notes' => trim((string)$notes),
            'remind_at' => (int)$remindAtSec,
            'status' => 'pending',
            'snooze_count' => 0,
            'created_at' => (int)$nowSec,
            'notified_at' => null
        ];
        unset($store['states'][(string)$chatId]);
        $changed = true;
        return $id;
    });
}

function getPendingReminders($chatId) {
    return withStore(function (&$store) use ($chatId) {
        $list = array_values(array_filter($store['reminders'], function ($r) use ($chatId) {
            return $r['chat_id'] === (string)$chatId && $r['status'] === 'pending';
        }));
        usort($list, fn($a, $b) => $a['remind_at'] <=> $b['remind_at']);
        return array_slice($list, 0, 25);
    });
}

function setUserState($chatId, $state) {
    withStore(function (&$store, &$changed) use ($chatId, $state) {
        $store['states'][(string)$chatId] = $state;
        $changed = true;
    });
}

function getUserState($chatId) {
    return withStore(fn(&$store) => $store['states'][(string)$chatId] ?? null);
}

function clearUserState($chatId) {
    withStore(function (&$store, &$changed) use ($chatId) {
        if (isset($store['states'][(string)$chatId])) {
            unset($store['states'][(string)$chatId]);
            $changed = true;
        }
    });
}

// ============================================================================
// ۳. تقویم دقیق شمسی (خالص PHP، بدون وابستگی به اکستنشن intl) و ابزار فارسی
// ============================================================================

function toEnglishDigits($str) {
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $en = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
    return str_replace($fa, $en, (string)$str);
}

function toPersianDigits($str) {
    $en = ['0','1','2','3','4','5','6','7','8','9'];
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    return str_replace($en, $fa, (string)$str);
}

function escapeHtml($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function gregorianToJalali($gy, $gm, $gd) {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + (int)(($gy2 + 3) / 4) - (int)(($gy2 + 99) / 100) + (int)(($gy2 + 399) / 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * (int)($days / 12053));
    $days %= 12053;
    $jy += 4 * (int)($days / 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += (int)(($days - 1) / 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + (int)($days / 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + (int)(($days - 186) / 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return [$jy, $jm, $jd];
}

function formatPersianDateTime($ts, $includeTime = true) {
    $weekdays = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنج‌شنبه', 'جمعه', 'شنبه'];
    $months = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    [$jy, $jm, $jd] = gregorianToJalali((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
    $wd = $weekdays[(int)date('w', $ts)];
    $dateStr = "{$wd} " . toPersianDigits($jd) . " {$months[$jm]} " . toPersianDigits($jy);
    if (!$includeTime) {
        return "{$wd} " . toPersianDigits($jd) . " {$months[$jm]}";
    }
    return $dateStr . '، ساعت ' . toPersianDigits(date('H:i', $ts));
}

function buildReferenceCalendar($nowSec, $days = 31) {
    $rels = ['امروز', 'فردا', 'پس‌فردا'];
    $lines = [];
    for ($i = 0; $i < $days; $i++) {
        $t = $nowSec + $i * 86400;
        $greg = date('Y-m-d', $t);
        $shamsi = formatPersianDateTime($t, false);
        $rel = $i < 3 ? " ({$rels[$i]})" : '';
        $lines[] = "- {$greg} => {$shamsi}{$rel}";
    }
    return implode("\n", $lines);
}

function normalizePersianText($str) {
    $out = toEnglishDigits($str);
    $out = str_replace(['ي', 'ك', "\u{200c}"], ['ی', 'ک', ' '], $out);
    $out = trim(preg_replace('/\s+/u', ' ', $out));

    $words = [
        'چهل\s*و\s*پنج' => '45', 'سی\s*و\s*پنج' => '35', 'بیست\s*و\s*پنج' => '25',
        'پانزده|پونزده' => '15', 'شانزده|شونزده' => '16', 'هفده|هیفده' => '17',
        'هجده|هیجده' => '18', 'نوزده' => '19', 'چهارده|چارده' => '14',
        'سیزده' => '13', 'دوازده' => '12', 'یازده' => '11',
        'پنجاه' => '50', 'چهل' => '40', 'بیست' => '20', 'ده' => '10',
        'هشت' => '8', 'هفت' => '7', 'شش|شیش' => '6', 'پنج' => '5',
        'چهار' => '4', 'سه' => '3', 'دو' => '2'
    ];
    foreach ($words as $pat => $num) {
        $out = preg_replace('/(?<=^|[\s،,.:؛!؟\-()])(?:' . $pat . ')(?=$|[\s،,.:؛!؟\-()])/u', $num, $out);
    }
    $out = preg_replace('/(?<=^|\s)(?:یک|یه)(?=\s*(?:ساعت|دقیقه|ربع|روز|هفته|ظهر|شب|بامداد|بعد))/u', '1', $out);
    return trim(preg_replace('/\s+/u', ' ', $out));
}

function cleanReminderTitle($raw) {
    $t = preg_replace('/(?<=^|[\s،,])(?:لطفاً|لطفا|بی\s*زحمت|بیزحمت)(?=$|[\s،,])/u', ' ', $raw);
    $t = preg_replace('/(?<=^|[\s،,])(?:(?:بهم|به\s*من)\s+)?(?:یادم\s*بنداز|یادآوری\s*کن|یاداوری\s*کن|خبر\s*بده|اطلاع\s*بده|بگو)(?=$|[\s،,])/u', ' ', $t);
    $t = str_replace(['،', ','], ' ', $t);
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    $t = preg_replace('/^(?:که|برای|واسه|در\s*مورد|بابت)\s+/u', '', $t);
    $t = preg_replace('/\s+(?:دارم|هست)$/u', '', $t);
    return trim($t) ?: 'یادآوری';
}

function parsePersianReminderLocally($rawInput, $nowSec) {
    $working = normalizePersianText($rawInput);
    if ($working === '') return ['matched' => false];

    $B1 = '(?<=^|[\s،,.:؛!؟\-()])';
    $B2 = '(?=$|[\s،,.:؛!؟\-()])';

    // ۱. عبارات نسبی (مثلاً ۲۰ دقیقه دیگه، نیم ساعت دیگه، ۲ ساعت دیگه)
    if (preg_match("/{$B1}نیم\s*ساعت\s*(?:دیگه|دیگر|بعد){$B2}/u", $working, $m)) {
        return ['matched' => true, 'title' => cleanReminderTitle(str_replace($m[0], ' ', $working)), 'notes' => '', 'remindAt' => $nowSec + 1800];
    }
    if (preg_match("/{$B1}ربع\s*ساعت\s*(?:دیگه|دیگر|بعد){$B2}/u", $working, $m)) {
        return ['matched' => true, 'title' => cleanReminderTitle(str_replace($m[0], ' ', $working)), 'notes' => '', 'remindAt' => $nowSec + 900];
    }
    if (preg_match("/{$B1}(\d+)\s*ساعت\s*و\s*نیم\s*(?:دیگه|دیگر|بعد){$B2}/u", $working, $m)) {
        return ['matched' => true, 'title' => cleanReminderTitle(str_replace($m[0], ' ', $working)), 'notes' => '', 'remindAt' => $nowSec + ((int)$m[1] * 60 + 30) * 60];
    }
    if (preg_match("/{$B1}(\d+)\s*ساعت(?:\s*و\s*(\d+)\s*دقیقه)?\s*(?:دیگه|دیگر|بعد){$B2}/u", $working, $m)) {
        $mins = (int)$m[1] * 60 + (int)($m[2] ?? 0);
        return ['matched' => true, 'title' => cleanReminderTitle(str_replace($m[0], ' ', $working)), 'notes' => '', 'remindAt' => $nowSec + $mins * 60];
    }
    if (preg_match("/{$B1}(\d+)\s*دقیقه\s*(?:دیگه|دیگر|بعد){$B2}/u", $working, $m)) {
        return ['matched' => true, 'title' => cleanReminderTitle(str_replace($m[0], ' ', $working)), 'notes' => '', 'remindAt' => $nowSec + (int)$m[1] * 60];
    }

    // ۲. عبارت «X دقیقه قبلش»
    $advanceMins = 0;
    if (preg_match("/{$B1}نیم\s*ساعت\s*قبل(?:ش)?{$B2}/u", $working, $m)) { $advanceMins = 30; $working = str_replace($m[0], ' ', $working); }
    elseif (preg_match("/{$B1}(\d+)\s*دقیقه\s*قبل(?:ش)?{$B2}/u", $working, $m)) { $advanceMins = (int)$m[1]; $working = str_replace($m[0], ' ', $working); }
    elseif (preg_match("/{$B1}(\d+)\s*ساعت\s*قبل(?:ش)?{$B2}/u", $working, $m)) { $advanceMins = (int)$m[1] * 60; $working = str_replace($m[0], ' ', $working); }

    // ۳. تشخیص روز
    $targetDaySec = $nowSec;
    $explicitDay = false;
    $impliedNight = false;

    if (preg_match("/{$B1}(\d+)\s*روز\s*(?:دیگه|دیگر|بعد){$B2}/u", $working, $m)) {
        $targetDaySec = $nowSec + (int)$m[1] * 86400; $explicitDay = true; $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}پس\s*فردا{$B2}/u", $working, $m)) {
        $targetDaySec = $nowSec + 2 * 86400; $explicitDay = true; $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}فردا\s*شب{$B2}/u", $working, $m)) {
        $targetDaySec = $nowSec + 86400; $explicitDay = true; $impliedNight = true; $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}فردا{$B2}/u", $working, $m)) {
        $targetDaySec = $nowSec + 86400; $explicitDay = true; $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}امشب{$B2}/u", $working, $m)) {
        $targetDaySec = $nowSec; $explicitDay = true; $impliedNight = true; $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}امروز{$B2}/u", $working, $m)) {
        $targetDaySec = $nowSec; $explicitDay = true; $working = str_replace($m[0], ' ', $working);
    } else {
        $wds = ['یک\s*شنبه' => 0, 'دوشنبه' => 1, 'سه\s*شنبه' => 2, 'چهارشنبه' => 3, 'پنج\s*شنبه' => 4, 'جمعه' => 5, 'شنبه' => 6];
        foreach ($wds as $pat => $wdNum) {
            if (preg_match("/{$B1}{$pat}{$B2}/u", $working, $m)) {
                $todayWd = (int)date('w', $nowSec);
                $diff = ($wdNum - $todayWd + 7) % 7;
                if ($diff === 0) $diff = 7;
                $targetDaySec = $nowSec + $diff * 86400;
                $explicitDay = true;
                $working = str_replace($m[0], ' ', $working);
                break;
            }
        }
    }

    // ۴. تشخیص ساعت
    $pPat = '(صبح|بامداد|ظهر|بعد\s*از\s*ظهر|عصر|غروب|شب)';
    $hour = null; $minute = 0; $period = null;

    if (preg_match("/{$B1}(?:ساعت\s*)?(\d{1,2}):(\d{2})(?:\s*{$pPat})?{$B2}/u", $working, $m)) {
        $hour = (int)$m[1]; $minute = (int)$m[2]; $period = $m[3] ?? null;
        $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}ساعت\s*(\d{1,2})(?:\s*و\s*(نیم|ربع|\d{1,2}\s*دقیقه|\d{1,2}))?(?:\s*{$pPat})?{$B2}/u", $working, $m)) {
        $hour = (int)$m[1]; $tok = $m[2] ?? ''; $period = $m[3] ?? null;
        if ($tok === 'نیم') $minute = 30; elseif ($tok === 'ربع') $minute = 15; elseif ($tok !== '') $minute = (int)preg_replace('/\D/', '', $tok);
        $working = str_replace($m[0], ' ', $working);
    } elseif (preg_match("/{$B1}(\d{1,2})(?:\s*و\s*(نیم|ربع|\d{1,2}))?\s*{$pPat}{$B2}/u", $working, $m)) {
        $hour = (int)$m[1]; $tok = $m[2] ?? ''; $period = $m[3] ?? null;
        if ($tok === 'نیم') $minute = 30; elseif ($tok === 'ربع') $minute = 15; elseif ($tok !== '') $minute = (int)$tok;
        $working = str_replace($m[0], ' ', $working);
    } else {
        return ['matched' => false];
    }

    if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) return ['matched' => false];

    if ($period) {
        $pClean = preg_replace('/\s+/u', '', $period);
        if (in_array($pClean, ['عصر', 'غروب', 'شب', 'بعدازظهر'], true) && $hour >= 1 && $hour <= 11) $hour += 12;
        elseif (in_array($pClean, ['صبح', 'بامداد'], true) && $hour === 12) $hour = 0;
    } elseif ($impliedNight && $hour >= 5 && $hour <= 11) {
        $hour += 12;
    }

    $dateYmd = date('Y-m-d', $targetDaySec);
    $ts = strtotime(sprintf('%s %02d:%02d:00', $dateYmd, $hour, $minute));
    if (!$ts) return ['matched' => false];

    if (!$explicitDay && $ts <= $nowSec) {
        if (!$period && $hour >= 1 && $hour <= 11) {
            $ts = ($ts + 43200 > $nowSec) ? ($ts + 43200) : ($ts + 86400);
        } else {
            $ts += 86400;
        }
    }

    $notes = '';
    if ($advanceMins > 0) {
        $notes = 'زمان اصلی کار: ساعت ' . toPersianDigits(sprintf('%02d:%02d', $hour, $minute));
        $ts -= $advanceMins * 60;
    }

    return ['matched' => true, 'title' => cleanReminderTitle($working), 'notes' => $notes, 'remindAt' => $ts];
}

// ============================================================================
// ۴. ارتباط با Google Gemini (پشتیبانی کامل از کلید AQ. و AIza + ویس فارسی)
// ============================================================================

function callGeminiApi($apiKey, $text, $audioBase64 = null, $audioMime = 'audio/ogg', $structuredJson = true) {
    $cleanKey = trim((string)$apiKey);
    $models = array_values(array_unique([GEMINI_MODEL, 'gemini-3.5-flash-lite', 'gemini-3.8-flash']));
    $isAq = (bool)preg_match('/^aq\./i', $cleanKey);
    $endpoints = $isAq
        ? ['https://aiplatform.googleapis.com/v1/publishers/google/models/', 'https://generativelanguage.googleapis.com/v1beta/models/']
        : ['https://generativelanguage.googleapis.com/v1beta/models/', 'https://aiplatform.googleapis.com/v1/publishers/google/models/'];

    $parts = [];
    if ($audioBase64) {
        $mime = strtolower(trim(explode(';', (string)$audioMime)[0]));
        if (!$mime || $mime === 'audio/oga' || $mime === 'audio/opus') $mime = 'audio/ogg';
        $parts[] = ['inlineData' => ['mimeType' => $mime, 'data' => $audioBase64]];
        $parts[] = ['text' => $text ?: 'به این ویس فارسی گوش بده، متن آن را در transcribed_text بنویس و تمام یادآوری‌ها و زمان‌ها را استخراج کن.'];
    } else {
        $parts[] = ['text' => (string)$text];
    }

    $nowSec = time();
    $sysPrompt = "تو دستیار هوشمند ثبت یادآوری فارسی هستی.\n"
        . "زمان فعلی: " . date('c', $nowSec) . " (" . formatPersianDateTime($nowSec) . ")\n"
        . "تقویم ۳۱ روز آینده:\n" . buildReferenceCalendar($nowSec, 31) . "\n\n"
        . "قوانین:\n"
        . "1. اگر کاربر کار و زمان گفت intent='create_reminders' و همه کارها را در reminders بگذار.\n"
        . "2. اگر گفت X دقیقه قبلش یادم بنداز، remind_at_iso را همان X دقیقه قبل بگذار.\n"
        . "3. اگر لیست خواست 'list_reminders' و اگر امروز را خواست 'today_reminders'.\n"
        . "4. اگر ویس بود متن فارسی گفته‌شده را در transcribed_text بنویس.\n"
        . "5. فرمت remind_at_iso حتماً با ارقام انگلیسی مثل " . date('c', $nowSec) . " باشد.";

    $schema = [
        'type' => 'OBJECT',
        'properties' => [
            'intent' => ['type' => 'STRING', 'enum' => ['create_reminders', 'list_reminders', 'today_reminders', 'chat']],
            'transcribed_text' => ['type' => 'STRING'],
            'reply' => ['type' => 'STRING'],
            'reminders' => [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'title' => ['type' => 'STRING'],
                        'notes' => ['type' => 'STRING'],
                        'remind_at_iso' => ['type' => 'STRING']
                    ],
                    'required' => ['title', 'remind_at_iso']
                ]
            ]
        ],
        'required' => ['intent', 'reply', 'reminders']
    ];

    $lastErr = 'خطای ناشناخته';
    foreach ($endpoints as $base) {
        foreach ($models as $m) {
            $url = $base . rawurlencode($m) . ':generateContent';
            $payload = [
                'contents' => [['role' => 'user', 'parts' => $parts]],
                'generationConfig' => $structuredJson
                    ? ['temperature' => 0.1, 'responseMimeType' => 'application/json', 'responseSchema' => $schema]
                    : ['temperature' => 0.1]
            ];
            if ($structuredJson) {
                $payload['systemInstruction'] = ['parts' => [['text' => $sysPrompt]]];
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $cleanKey],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_TIMEOUT => 25
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code >= 200 && $code < 300) {
                $data = json_decode((string)$body, true);
                $rawText = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
                if ($rawText === '') throw new RuntimeException('پاسخ خالی از هوش مصنوعی');
                if (!$structuredJson) return ['text' => $rawText, 'modelUsed' => $m];
                $cleaned = preg_replace('/^```json\s*|^```\s*|\s*```$/i', '', trim($rawText));
                return json_decode($cleaned, true);
            }

            $lastErr = "HTTP {$code} ({$m}): " . substr((string)$body, 0, 200);
            if (!in_array($code, [404, 429, 503], true)) break;
        }
    }
    throw new RuntimeException($lastErr);
}

// ============================================================================
// ۵. توابع API تلگرام، دکمه‌ها، کرون‌جاب و پردازش آپدیت‌ها
// ============================================================================

function telegramApi($method, $payload = []) {
    $url = 'https://api.telegram.org/bot' . trim(TELEGRAM_BOT_TOKEN) . '/' . $method;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 15
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode((string)$res, true) ?: [];
}

function downloadTelegramVoiceBase64($fileId) {
    $info = telegramApi('getFile', ['file_id' => $fileId]);
    $path = $info['result']['file_path'] ?? '';
    if (!$path) throw new RuntimeException('دریافت فایل ویس ناموفق بود');
    $url = 'https://api.telegram.org/file/bot' . trim(TELEGRAM_BOT_TOKEN) . '/' . $path;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $bin = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || $bin === false) throw new RuntimeException("خطای دانلود ویس ({$code})");
    return base64_encode($bin);
}

function mainReplyKeyboard() {
    return [
        'keyboard' => [
            [['text' => '➕ ثبت یادآوری جدید']],
            [['text' => '📋 لیست یادآوری‌ها'], ['text' => '📅 کارهای امروز']],
            [['text' => '❓ راهنما']]
        ],
        'resize_keyboard' => true,
        'is_persistent' => true
    ];
}

function buildNotificationKeyboard($id) {
    return [
        'inline_keyboard' => [
            [['text' => '✅ انجام شد', 'callback_data' => "done:{$id}"]],
            [
                ['text' => '💤 ۱۰ دقیقه دیگه', 'callback_data' => "snooze:{$id}:10"],
                ['text' => '💤 ۳۰ دقیقه دیگه', 'callback_data' => "snooze:{$id}:30"]
            ],
            [['text' => '💤 ۱ ساعت دیگه', 'callback_data' => "snooze:{$id}:60"]]
        ]
    ];
}

function buildDayPickerKeyboard($nowSec) {
    $row1 = []; $row2 = [];
    for ($i = 3; $i <= 6; $i++) {
        $t = $nowSec + $i * 86400;
        $btn = ['text' => '📆 ' . formatPersianDateTime($t, false), 'callback_data' => 'wday:' . date('Y-m-d', $t)];
        if ($i <= 4) $row1[] = $btn; else $row2[] = $btn;
    }
    return [
        'inline_keyboard' => [
            [['text' => '⏱ ۱۵ دقیقه دیگه', 'callback_data' => 'wrel:15'], ['text' => '⏱ ۳۰ دقیقه دیگه', 'callback_data' => 'wrel:30']],
            [['text' => '⏱ ۱ ساعت دیگه', 'callback_data' => 'wrel:60'], ['text' => '⏱ ۲ ساعت دیگه', 'callback_data' => 'wrel:120']],
            [
                ['text' => '📅 امروز', 'callback_data' => 'wday:' . date('Y-m-d', $nowSec)],
                ['text' => '📅 فردا', 'callback_data' => 'wday:' . date('Y-m-d', $nowSec + 86400)],
                ['text' => '📅 پس‌فردا', 'callback_data' => 'wday:' . date('Y-m-d', $nowSec + 172800)]
            ],
            $row1, $row2,
            [['text' => '❌ انصراف', 'callback_data' => 'wcancel:0']]
        ]
    ];
}

function buildHourPickerKeyboard($ymd, $nowSec) {
    $isToday = ($ymd === date('Y-m-d', $nowSec));
    $curH = (int)date('G', $nowSec);
    $curM = (int)date('i', $nowSec);
    $hours = array_values(array_filter(range(7, 23), fn($h) => !$isToday || $h > $curH || ($h === $curH && $curM < 45)));
    $rows = [];
    foreach (array_chunk($hours, 4) as $chunk) {
        $rows[] = array_map(fn($h) => ['text' => '🕒 ' . toPersianDigits(sprintf('%02d:00', $h)), 'callback_data' => "whr:{$h}"], $chunk);
    }
    if (!$rows) $rows[] = [['text' => '⏱ ۳۰ دقیقه دیگه', 'callback_data' => 'wrel:30']];
    $rows[] = [['text' => '🔙 تغییر روز', 'callback_data' => 'wback:days'], ['text' => '❌ انصراف', 'callback_data' => 'wcancel:0']];
    return ['inline_keyboard' => $rows];
}

function buildMinutePickerKeyboard($hour, $ymd, $nowSec) {
    $isToday = ($ymd === date('Y-m-d', $nowSec));
    $curH = (int)date('G', $nowSec);
    $curM = (int)date('i', $nowSec);
    $mins = array_values(array_filter([0, 15, 30, 45], fn($m) => !$isToday || $hour > $curH || $m > $curM));
    $hh = toPersianDigits(sprintf('%02d', $hour));
    $btns = array_map(fn($m) => [
        'text' => ($m === 0 ? "✅ {$hh}:۰۰" : "🕒 {$hh}:" . toPersianDigits(sprintf('%02d', $m))),
        'callback_data' => "wset:{$hour}:{$m}"
    ], $mins);
    return ['inline_keyboard' => [$btns, [['text' => '🔙 تغییر ساعت', 'callback_data' => "wday:{$ymd}"], ['text' => '❌ انصراف', 'callback_data' => 'wcancel:0']]]];
}

function isChatAuthorized($chatId) {
    $raw = trim(ALLOWED_CHAT_IDS);
    if ($raw === '') return true;
    $allowed = array_filter(array_map('trim', explode(',', $raw)));
    return empty($allowed) || in_array((string)$chatId, $allowed, true);
}

function buildPendingListView($items, $onlyToday, $nowSec) {
    $todayYmd = date('Y-m-d', $nowSec);
    $filtered = $onlyToday ? array_values(array_filter($items, fn($i) => date('Y-m-d', $i['remind_at']) === $todayYmd)) : $items;
    if (empty($filtered)) {
        return [
            'text' => $onlyToday ? "🎉 برای <b>امروز</b> هیچ یادآوری در انتظاری نداری!" : "📭 هیچ یادآوری فعالی ثبت نشده. متن یا ویس 🎙 بفرست یا «➕ ثبت یادآوری جدید» رو بزن!",
            'reply_markup' => mainReplyKeyboard()
        ];
    }
    $lines = [$onlyToday ? '📅 <b>برنامه امروز (' . toPersianDigits(count($filtered)) . " مورد):</b>\n" : '📋 <b>یادآوری‌های پیش‌رو (' . toPersianDigits(count($filtered)) . " مورد):</b>\n"];
    $rows = [];
    $tag = $onlyToday ? 'today' : 'all';
    foreach ($filtered as $idx => $item) {
        $num = toPersianDigits($idx + 1);
        $notes = $item['notes'] !== '' ? "\n   📝 <i>" . escapeHtml($item['notes']) . '</i>' : '';
        $lines[] = "{$num}. 📌 <b>" . escapeHtml($item['title']) . "</b>\n   🕒 " . formatPersianDateTime($item['remind_at']) . $notes;
        if ($idx < 10) {
            $short = mb_strlen($item['title']) > 16 ? mb_substr($item['title'], 0, 15) . '…' : $item['title'];
            $rows[] = [
                ['text' => "✅ {$num}. {$short}", 'callback_data' => "ldone:{$item['id']}:{$tag}"],
                ['text' => "🗑 حذف {$num}", 'callback_data' => "ldel:{$item['id']}:{$tag}"]
            ];
        }
    }
    return ['text' => implode("\n\n", $lines), 'reply_markup' => ['inline_keyboard' => $rows]];
}

function sendSavedConfirmation($chatId, $savedItems, $prefixHtml = '') {
    $count = count($savedItems);
    $lines = [$prefixHtml . '✅ <b>' . ($count === 1 ? 'یادآوری ثبت شد!' : toPersianDigits($count) . ' یادآوری ثبت شد!') . "</b>\n"];
    $btns = [];
    foreach ($savedItems as $idx => $s) {
        $pre = $count > 1 ? toPersianDigits($idx + 1) . '. ' : '';
        $notes = $s['notes'] !== '' ? "\n   📝 <i>" . escapeHtml($s['notes']) . '</i>' : '';
        $lines[] = "{$pre}📌 <b>" . escapeHtml($s['title']) . "</b>\n   🕒 " . formatPersianDateTime($s['remindAt']) . $notes;
        $label = $count === 1 ? '🗑 لغو این یادآوری' : '🗑 لغو مورد ' . toPersianDigits($idx + 1);
        $btns[] = [['text' => $label, 'callback_data' => "cancel:{$s['id']}"]];
    }
    telegramApi('sendMessage', [
        'chat_id' => $chatId,
        'parse_mode' => 'HTML',
        'text' => implode("\n\n", $lines),
        'reply_markup' => ['inline_keyboard' => $btns]
    ]);
}

function processDueReminders() {
    $nowSec = time();
    $sent = 0; $failed = 0;

    withStore(function (&$store, &$changed) use ($nowSec, &$sent, &$failed) {
        foreach ($store['reminders'] as &$item) {
            if ($item['status'] !== 'pending' || $item['remind_at'] > $nowSec) continue;

            $snooze = ($item['snooze_count'] ?? 0) > 0 ? "\n🔄 <i>یادآوری مجدد (مرتبه " . toPersianDigits($item['snooze_count']) . ')</i>' : '';
            $notes = $item['notes'] !== '' ? "\n📝 توضیحات: <i>" . escapeHtml($item['notes']) . '</i>' : '';
            $text = "⏰ <b>وقت انجام کار رسیده!</b>\n\n📌 <b>" . escapeHtml($item['title']) . "</b>{$notes}\n🕒 زمان: " . formatPersianDateTime($item['remind_at']) . $snooze;

            $res = telegramApi('sendMessage', [
                'chat_id' => $item['chat_id'],
                'parse_mode' => 'HTML',
                'text' => $text,
                'reply_markup' => buildNotificationKeyboard($item['id'])
            ]);

            if (!empty($res['ok'])) {
                $item['status'] = 'notified';
                $item['notified_at'] = $nowSec;
                $changed = true;
                $sent++;
            } elseif (in_array((int)($res['error_code'] ?? 0), [400, 403], true)) {
                $item['status'] = 'failed';
                $changed = true;
                $failed++;
            } else {
                $failed++;
            }
        }
        unset($item);
    });

    return ['sent' => $sent, 'failed' => $failed];
}

function handleTelegramUpdate($update) {
    $nowSec = time();
    $hasAi = trim(GEMINI_API_KEY) !== '' && GEMINI_API_KEY !== 'PASTE_GEMINI_API_KEY_HERE';

    if (!empty($update['callback_query'])) {
        handleCallbackQuery($update['callback_query'], $nowSec);
        return;
    }

    $msg = $update['message'] ?? null;
    if (!$msg || empty($msg['chat']['id'])) return;
    $chatId = $msg['chat']['id'];

    $rawText = trim((string)($msg['text'] ?? $msg['caption'] ?? ''));

    if (str_starts_with($rawText, '/myid')) {
        telegramApi('sendMessage', ['chat_id' => $chatId, 'parse_mode' => 'HTML', 'text' => "🆔 آیدی عددی تلگرام شما:\n<code>{$chatId}</code>"]);
        return;
    }

    if (!isChatAuthorized($chatId)) {
        telegramApi('sendMessage', ['chat_id' => $chatId, 'text' => '⛔️ این ربات شخصی است.']);
        return;
    }

    if (in_array($rawText, ['/start', '/help', '❓ راهنما'], true)) {
        clearUserState($chatId);
        $name = escapeHtml($msg['from']['first_name'] ?? 'دوست من');
        telegramApi('sendMessage', [
            'chat_id' => $chatId,
            'parse_mode' => 'HTML',
            'text' => "سلام <b>{$name}</b> عزیز! 👋\nمن ربات یادآور شخصی تو روی هاست پرسرعت هستم.\n\n🎙 <b>متن یا ویس فارسی بفرست:</b>\n💬 <i>«۲۰ دقیقه دیگه یادم بنداز چای بریزم»</i>\n💬 <i>«فردا ساعت ۵ عصر جلسه شرکت»</i>\n💬 <i>«شنبه ساعت ۹ صبح دکتر، نیم ساعت قبلش یادم بنداز»</i>\n\nیا دکمه <b>«➕ ثبت یادآوری جدید»</b> رو بزن و با دکمه‌ها روز و ساعت رو انتخاب کن!",
            'reply_markup' => mainReplyKeyboard()
        ]);
        return;
    }

    if (in_array($rawText, ['/new', '➕ ثبت یادآوری جدید'], true)) {
        setUserState($chatId, ['step' => 'awaiting_title', 'draftTitle' => '', 'draftDate' => '']);
        telegramApi('sendMessage', [
            'chat_id' => $chatId,
            'parse_mode' => 'HTML',
            'text' => '✍️ <b>عنوان کار یا یادآوری رو بنویس (یا ویس بفرست!):</b>',
            'reply_markup' => ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'wcancel:0']]]]
        ]);
        return;
    }

    if (in_array($rawText, ['/list', '📋 لیست یادآوری‌ها'], true)) {
        clearUserState($chatId);
        $v = buildPendingListView(getPendingReminders($chatId), false, $nowSec);
        telegramApi('sendMessage', ['chat_id' => $chatId, 'parse_mode' => 'HTML', 'text' => $v['text'], 'reply_markup' => $v['reply_markup']]);
        return;
    }

    if (in_array($rawText, ['/today', '📅 کارهای امروز'], true)) {
        clearUserState($chatId);
        $v = buildPendingListView(getPendingReminders($chatId), true, $nowSec);
        telegramApi('sendMessage', ['chat_id' => $chatId, 'parse_mode' => 'HTML', 'text' => $v['text'], 'reply_markup' => $v['reply_markup']]);
        return;
    }

    $audioObj = $msg['voice'] ?? $msg['audio'] ?? null;
    if ($rawText === '' && !$audioObj) {
        telegramApi('sendMessage', ['chat_id' => $chatId, 'text' => 'لطفاً متن یا ویس 🎙 بفرست!', 'reply_markup' => mainReplyKeyboard()]);
        return;
    }

    // ۱. موتور سریع فارسی (۰ میلی‌ثانیه!)
    if ($rawText !== '' && !$audioObj) {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $rawText))));
        $parsed = array_map(fn($l) => parsePersianReminderLocally($l, $nowSec), $lines);
        if (!empty($parsed) && count(array_filter($parsed, fn($p) => $p['matched'])) === count($parsed)) {
            $saved = [];
            foreach ($parsed as $p) {
                if ($p['remindAt'] >= $nowSec - 120) {
                    $finalTs = max($p['remindAt'], $nowSec + 15);
                    $id = insertReminder($chatId, $p['title'], $p['notes'], $finalTs, $nowSec);
                    $saved[] = ['id' => $id, 'title' => $p['title'], 'notes' => $p['notes'], 'remindAt' => $finalTs];
                }
            }
            if (!empty($saved)) {
                sendSavedConfirmation($chatId, $saved);
                return;
            }
        }

        $st = getUserState($chatId);
        if (!$hasAi || ($st['step'] ?? '') === 'awaiting_title') {
            $title = mb_substr($rawText, 0, 200);
            setUserState($chatId, ['step' => 'picking_time', 'draftTitle' => $title, 'draftDate' => '']);
            telegramApi('sendMessage', [
                'chat_id' => $chatId,
                'parse_mode' => 'HTML',
                'text' => '📌 کار: <b>' . escapeHtml($title) . "</b>\n\n⏰ <b>چه زمانی بهت یادآوری کنم؟</b>",
                'reply_markup' => buildDayPickerKeyboard($nowSec)
            ]);
            return;
        }
    }

    if ($audioObj && !$hasAi) {
        telegramApi('sendMessage', ['chat_id' => $chatId, 'text' => '⚠️ برای فعال شدن ویس، کلید GEMINI_API_KEY را در خط ۱۳ bot.php قرار بده.']);
        return;
    }

    telegramApi('sendChatAction', ['chat_id' => $chatId, 'action' => 'typing']);

    try {
        $audioB64 = $audioObj ? downloadTelegramVoiceBase64($audioObj['file_id']) : null;
        $ai = callGeminiApi(GEMINI_API_KEY, $rawText, $audioB64, $audioObj['mime_type'] ?? 'audio/ogg', true);
        $voiceHeader = ($audioObj && !empty($ai['transcribed_text'])) ? '🎙 <i>«' . escapeHtml($ai['transcribed_text']) . "»</i>\n\n" : '';

        if (($ai['intent'] ?? '') === 'list_reminders' || ($ai['intent'] ?? '') === 'today_reminders') {
            $v = buildPendingListView(getPendingReminders($chatId), $ai['intent'] === 'today_reminders', $nowSec);
            telegramApi('sendMessage', ['chat_id' => $chatId, 'parse_mode' => 'HTML', 'text' => $voiceHeader . $v['text'], 'reply_markup' => $v['reply_markup']]);
            return;
        }

        if (($ai['intent'] ?? '') === 'create_reminders' && !empty($ai['reminders'])) {
            $saved = [];
            foreach ($ai['reminders'] as $item) {
                $ts = strtotime(toEnglishDigits($item['remind_at_iso'] ?? ''));
                if ($ts && $ts >= $nowSec - 120) {
                    $finalTs = max($ts, $nowSec + 15);
                    $id = insertReminder($chatId, $item['title'], $item['notes'] ?? '', $finalTs, $nowSec);
                    $saved[] = ['id' => $id, 'title' => $item['title'], 'notes' => $item['notes'] ?? '', 'remindAt' => $finalTs];
                }
            }
            if (!empty($saved)) {
                sendSavedConfirmation($chatId, $saved, $voiceHeader);
                return;
            }
        }

        $fallbackTitle = trim(mb_substr($rawText ?: ($ai['transcribed_text'] ?? ''), 0, 200));
        if ($fallbackTitle !== '') {
            setUserState($chatId, ['step' => 'picking_time', 'draftTitle' => $fallbackTitle, 'draftDate' => '']);
            telegramApi('sendMessage', [
                'chat_id' => $chatId,
                'parse_mode' => 'HTML',
                'text' => $voiceHeader . '📌 کار: <b>' . escapeHtml($fallbackTitle) . "</b>\n\n⏰ <b>ساعتش رو از دکمه‌های زیر انتخاب کن:</b>",
                'reply_markup' => buildDayPickerKeyboard($nowSec)
            ]);
            return;
        }

        telegramApi('sendMessage', ['chat_id' => $chatId, 'parse_mode' => 'HTML', 'text' => $voiceHeader . escapeHtml($ai['reply'] ?? 'متوجه زمان نشدم؛ چه ساعتی یادت بندازم؟'), 'reply_markup' => mainReplyKeyboard()]);
    } catch (Throwable $e) {
        telegramApi('sendMessage', ['chat_id' => $chatId, 'text' => '⚠️ خطا در پردازش هوشمند: ' . mb_substr($e->getMessage(), 0, 180)]);
    }
}

function handleCallbackQuery($cb, $nowSec) {
    $chatId = $cb['message']['chat']['id'] ?? null;
    $msgId = $cb['message']['message_id'] ?? null;
    if (!$chatId || !isChatAuthorized($chatId)) return;

    $parts = explode(':', (string)($cb['data'] ?? ''));
    $action = $parts[0] ?? '';

    if ($action === 'wcancel') {
        clearUserState($chatId);
        telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => 'لغو شد']);
        telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'text' => '❌ ثبت یادآوری لغو شد.']);
        return;
    }

    if (in_array($action, ['wrel', 'wday', 'wback', 'whr', 'wset'], true)) {
        $st = getUserState($chatId);
        if (!$st || empty($st['draftTitle'])) {
            telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => 'لطفاً دوباره عنوان کار را بفرست.']);
            return;
        }
        $title = $st['draftTitle'];

        if ($action === 'wrel') {
            $ts = $nowSec + max(1, (int)($parts[1] ?? 30)) * 60;
            $id = insertReminder($chatId, $title, '', $ts, $nowSec);
            telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => '✅ ثبت شد!']);
            telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => "✅ <b>یادآوری ثبت شد!</b>\n\n📌 <b>" . escapeHtml($title) . "</b>\n🕒 " . formatPersianDateTime($ts), 'reply_markup' => ['inline_keyboard' => [[['text' => '🗑 لغو این یادآوری', 'callback_data' => "cancel:{$id}"]]]]]);
            return;
        }
        if ($action === 'wback') {
            telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
            telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => '📌 کار: <b>' . escapeHtml($title) . "</b>\n\n⏰ <b>روز یادآوری رو انتخاب کن:</b>", 'reply_markup' => buildDayPickerKeyboard($nowSec)]);
            return;
        }
        if ($action === 'wday') {
            $ymd = $parts[1] ?? date('Y-m-d', $nowSec);
            setUserState($chatId, ['step' => 'picking_time', 'draftTitle' => $title, 'draftDate' => $ymd]);
            telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
            telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => '📌 کار: <b>' . escapeHtml($title) . "</b>\n📅 روز: <b>" . formatPersianDateTime(strtotime($ymd . ' 12:00:00'), false) . "</b>\n\n🕒 <b>ساعتش رو انتخاب کن:</b>", 'reply_markup' => buildHourPickerKeyboard($ymd, $nowSec)]);
            return;
        }
        if ($action === 'whr') {
            $hr = (int)($parts[1] ?? 9);
            $ymd = $st['draftDate'] ?: date('Y-m-d', $nowSec);
            telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
            telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => '📌 کار: <b>' . escapeHtml($title) . '</b>\n🕒 <b>دقیقه ساعت ' . toPersianDigits($hr) . ' رو انتخاب کن:</b>', 'reply_markup' => buildMinutePickerKeyboard($hr, $ymd, $nowSec)]);
            return;
        }
        if ($action === 'wset') {
            $ymd = $st['draftDate'] ?: date('Y-m-d', $nowSec);
            $ts = max(strtotime(sprintf('%s %02d:%02d:00', $ymd, (int)$parts[1], (int)$parts[2])), $nowSec + 15);
            $id = insertReminder($chatId, $title, '', $ts, $nowSec);
            telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => '✅ ثبت شد!']);
            telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => "✅ <b>یادآوری ثبت شد!</b>\n\n📌 <b>" . escapeHtml($title) . "</b>\n🕒 " . formatPersianDateTime($ts), 'reply_markup' => ['inline_keyboard' => [[['text' => '🗑 لغو این یادآوری', 'callback_data' => "cancel:{$id}"]]]]]);
            return;
        }
    }

    $remId = (int)($parts[1] ?? 0);
    $nextTs = 0; $pMins = '';
    $target = withStore(function (&$store, &$changed) use ($remId, $chatId, $action, $parts, $nowSec, &$nextTs, &$pMins) {
        foreach ($store['reminders'] as &$r) {
            if ($r['id'] === $remId && $r['chat_id'] === (string)$chatId) {
                if ($action === 'done' || $action === 'ldone') { $r['status'] = 'done'; $changed = true; }
                elseif ($action === 'cancel' || $action === 'ldel') { $r['status'] = 'cancelled'; $changed = true; }
                elseif ($action === 'snooze') {
                    $mins = max(1, min(1440, (int)($parts[2] ?? 10)));
                    $nextTs = $nowSec + $mins * 60;
                    $pMins = toPersianDigits($mins);
                    $r['status'] = 'pending';
                    $r['remind_at'] = $nextTs;
                    $r['snooze_count'] = ($r['snooze_count'] ?? 0) + 1;
                    $changed = true;
                }
                return $r;
            }
        }
        return null;
    });

    if (!$target) {
        telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => 'این یادآوری قبلاً حذف شده.']);
        return;
    }

    if ($action === 'done') {
        telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => 'خسته نباشی! انجام شد ✅']);
        telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => "✅ <b>انجام شد!</b>\n\n📌 <s>" . escapeHtml($target['title']) . "</s>\n🕒 " . formatPersianDateTime($target['remind_at'])]);
    } elseif ($action === 'snooze') {
        telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "⏰ برای {$pMins} دقیقه دیگه تنظیم شد!"]);
        telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => "💤 <b>به تعویق افتاد ({$pMins} دقیقه)</b>\n\n📌 <b>" . escapeHtml($target['title']) . "</b>\n🔔 یادآوری بعدی: " . formatPersianDateTime($nextTs), 'reply_markup' => ['inline_keyboard' => [[['text' => '✅ انجام شد', 'callback_data' => "done:{$remId}"], ['text' => '🗑 لغو یادآوری', 'callback_data' => "cancel:{$remId}"]]]]]);
    } elseif ($action === 'cancel') {
        telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => '🗑 لغو شد.']);
        telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => '🗑 <b>لغو شد:</b> <s>' . escapeHtml($target['title']) . '</s>']);
    } elseif ($action === 'ldone' || $action === 'ldel') {
        $tag = $parts[2] ?? 'all';
        telegramApi('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $action === 'ldone' ? '✅ انجام شد!' : '🗑 حذف شد.']);
        $v = buildPendingListView(getPendingReminders($chatId), $tag === 'today', $nowSec);
        telegramApi('editMessageText', ['chat_id' => $chatId, 'message_id' => $msgId, 'parse_mode' => 'HTML', 'text' => $v['text'], 'reply_markup' => $v['reply_markup']]);
    }
}
