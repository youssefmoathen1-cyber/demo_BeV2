<?php
/**
 * إعدادات بوت تلغرام
 * 
 * الخطوات:
 * 1. افتح @BotFather في تلغرام
 * 2. أرسل /newbot واختر اسماً للبوت (مثلاً WRR_Clinic_Bot)
 * 3. انسخ التوكن والصقه في TELEGRAM_BOT_TOKEN
 * 4. افتح الرابط المولد وابدأ المحادثة مع البوت
 * 5. أرسل /start للبوت
 * 6. احصل على Chat ID للأدمن عبر:
 *    https://api.telegram.org/bot<TOKEN>/getUpdates
 */

if (!defined('TELEGRAM_BOT_TOKEN')) {
    $mmc_telegram_token = getenv('TELEGRAM_BOT_TOKEN');
    if ($mmc_telegram_token === false || $mmc_telegram_token === '') {
        error_log('TELEGRAM_BOT_TOKEN is not set. Define it in .env (TELEGRAM_BOT_TOKEN=...).');
        $mmc_telegram_token = '';
    }
    define('TELEGRAM_BOT_TOKEN', (string)$mmc_telegram_token);
}
define('TELEGRAM_API_URL', 'https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/');
define('TELEGRAM_REMINDER_ENABLED', true);
define('TELEGRAM_REMINDER_DEFAULT_HOURS', 24);
