<?php
/**
 * Reach Skyline — Shared WhatsApp Cloud API Configuration
 * Included by whatsapp-webhook.php and wa-inbox.php
 */

if (function_exists('date_default_timezone_set')) {
    @date_default_timezone_set('Asia/Kolkata');
}

if (!defined('WA_PHONE_NUMBER_ID')) {
    // Live Production Number: +91 79044 49342 (Reach Skyline | WABA: 1483011516655714)
    define('WA_PHONE_NUMBER_ID', '1558630873991900');
}

if (!defined('WA_PHONE_DISPLAY')) {
    // International digits without + for wa.me links
    define('WA_PHONE_DISPLAY', '917904449342');
}

if (!defined('WA_ACCESS_TOKEN')) {
    // Permanent Never-Expiring System User Token (Reachskyline bot)
    define('WA_ACCESS_TOKEN', 'EAAUdi2Mi71gBTPlFfJI2HfKjOULzqJEjq5qzdB7cgZBjr199WlBJvx1zkPNbLgPRTRbKg3oQh1u03OCE6uh5P5fF0VN6sneUvy1dXvI68Wm1IjwD9PlEAwqdSIXS1BLqZA8BdYp1dY4SeUJAcAZC4PswSjcRW2ZBDZBtDuQktTE4SFJUn02B42xIPik49BwZDZD');
}

if (!defined('WA_VERIFY_TOKEN')) {
    define('WA_VERIFY_TOKEN', 'reachskyline_wa_verify');
}

if (!defined('WA_GRAPH_VERSION')) {
    define('WA_GRAPH_VERSION', 'v22.0');
}

if (!defined('WA_INBOX_PASSWORD')) {
    // Password for https://reachskyline.com/chat-session/wa-inbox.php
    define('WA_INBOX_PASSWORD', 'ReachSkyline@2026');
}

if (!defined('GOOGLE_SCRIPT_URL')) {
    define('GOOGLE_SCRIPT_URL', 'https://script.google.com/macros/s/AKfycbydePgq3S00wt5SL5NFb7Lm99ZzSzopiD_p-Tl3o7FGbK4PWQIs61vWQWRTdKNmRFeg/exec');
}

if (!defined('GOOGLE_SPREADSHEET_ID')) {
    // Target Google Sheet ID (BD-LEADS: https://docs.google.com/spreadsheets/d/1tdxmeLZjeWG3aIy5F-CHLvD9POtc2SZC43u-iCQJRpE)
    define('GOOGLE_SPREADSHEET_ID', '1tdxmeLZjeWG3aIy5F-CHLvD9POtc2SZC43u-iCQJRpE');
}

if (!defined('GOOGLE_CALENDAR_BOOKING_URL')) {
    define('GOOGLE_CALENDAR_BOOKING_URL', 'https://calendar.google.com/calendar/u/0/appointments/schedules/AcZssZ0y5aksSw_dtsMEvXCJePanowkKq21cmcnfk82DJJalPPuPHV9neYrUhcdj2f5R_KadDyoHcX-z');
}

if (!defined('WA_REMINDER_TEMPLATE_NAME')) {
    // Approved Utility Template name in Meta WhatsApp Manager for >24h reminders
    define('WA_REMINDER_TEMPLATE_NAME', 'appointment_reminder');
}

if (!defined('WA_REMINDER_TEMPLATE_LANG')) {
    define('WA_REMINDER_TEMPLATE_LANG', 'en');
}

if (!defined('WA_REMINDER_BEFORE_MINS')) {
    // Send automatic reminder ~60 mins before scheduled meeting time
    define('WA_REMINDER_BEFORE_MINS', 60);
}

if (!defined('SESSIONS_DIR')) {
    define('SESSIONS_DIR', __DIR__ . '/wa_sessions');
}

if (!is_dir(SESSIONS_DIR)) {
    @mkdir(SESSIONS_DIR, 0755, true);
    @file_put_contents(SESSIONS_DIR . '/.htaccess', "Order deny,allow\nDeny from all\n");
}

if (!function_exists('applyCurlSslCompat')) {
    function applyCurlSslCompat($ch) {
        // On local Windows PHP dev builds without curl.cainfo configured, avoid OpenSSL code 20 failure.
        // Linux / cPanel production keeps full SSL certificate verification enabled.
        if (stripos(PHP_OS, 'WIN') === 0 && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
    }
}
?>
