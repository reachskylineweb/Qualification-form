<?php
/**
 * Reach Skyline — Automatic WhatsApp Appointment Reminder Cron
 *
 * Run every 15 minutes via cPanel Cron Job:
 *   curl -s "https://reachskyline.com/chat-session/wa-reminders.php?key=reachskyline_wa_verify" >/dev/null 2>&1
 * OR via PHP CLI:
 *   php -q /home/<cpanel_user>/public_html/chat-session/wa-reminders.php >/dev/null 2>&1
 *
 * Behavior:
 * - If meeting is within customer's open 24h window (or 72h Click-to-WhatsApp Ad window):
 *   sends free-form reminder text directly!
 * - If booking was made days earlier (e.g. Monday -> Wednesday, outside 24h window):
 *   automatically sends approved Meta Utility Template (WA_REMINDER_TEMPLATE_NAME).
 */

require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-workflows.php';
require_once __DIR__ . '/wa-usage.php';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals(WA_VERIFY_TOKEN, (string)$providedKey)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Invalid cron key']);
        exit;
    }
    header('Content-Type: application/json');
}

$bookingsFile = SESSIONS_DIR . '/bookings.json';
if (!file_exists($bookingsFile)) {
    echo json_encode(['ok' => true, 'checked' => 0, 'sent' => 0, 'message' => 'No bookings yet']);
    exit;
}

$bookings = json_decode(@file_get_contents($bookingsFile), true);
if (!is_array($bookings)) {
    echo json_encode(['ok' => true, 'checked' => 0, 'sent' => 0]);
    exit;
}

$workflows = loadWorkflows();
$now = time();
$sentCount = 0;
$details = [];
$modified = false;

foreach ($bookings as $idx => &$b) {
    if (!empty($b['reminded'])) continue;

    // Respect live per-workflow reminder ON/OFF & minutes setting (or booking snapshot fallback)
    $wfId = trim((string)($b['workflow_id'] ?? ''));
    $liveWf = $wfId !== '' ? findWorkflowById($workflows, $wfId) : null;
    $remEnabled = $liveWf !== null
        ? !empty($liveWf['reminder_enabled'])
        : (!isset($b['reminder_enabled']) || !empty($b['reminder_enabled']));

    if (!$remEnabled) {
        continue;
    }

    $remMins = $liveWf !== null
        ? max(5, (int)($liveWf['reminder_minutes'] ?? WA_REMINDER_BEFORE_MINS))
        : max(5, (int)($b['reminder_minutes'] ?? WA_REMINDER_BEFORE_MINS));

    $slotTs = (int)($b['slot_ts'] ?? 0);
    if ($slotTs <= 0) continue;

    // Skip very old missed slots (>2h in past)
    if ($slotTs < ($now - 7200)) {
        continue;
    }

    // Trigger when within (configured minutes + 20m cron buffer) before meeting
    $leadWindowSecs = ($remMins + 20) * 60;
    if ($slotTs > ($now + $leadWindowSecs)) {
        continue;
    }

    $phone = preg_replace('/\D/', '', (string)($b['phone'] ?? ''));
    if ($phone === '') continue;

    // Refresh latest user message timestamp from live session file if customer replied later
    $sessionFile = SESSIONS_DIR . '/' . $phone . '.json';
    $sessionData = null;
    $lastUserAt = (int)($b['last_user_msg_at'] ?? 0);
    $isAdLead = !empty($b['is_ad_lead']);

    if (file_exists($sessionFile)) {
        $sessionData = json_decode(@file_get_contents($sessionFile), true);
        if (is_array($sessionData)) {
            if (!empty($sessionData['last_user_msg_at'])) {
                $lastUserAt = max($lastUserAt, (int)$sessionData['last_user_msg_at']);
            }
            if (!empty($sessionData['ad_source_id'])) {
                $isAdLead = true;
            }
        }
    }

    $secsSinceLastMsg = $now - $lastUserAt;
    $windowLimit = $isAdLead ? 255600 : 84600; // 71h for Ad leads, 23.5h for standard chats
    $withinFreeWindow = ($lastUserAt > 0 && $secsSinceLastMsg < $windowLimit);

    $firstName = explode(' ', trim((string)($b['name'] ?? 'there')))[0] ?: 'there';
    $slotDate = (string)($b['slot_date'] ?? date('D, d M Y', $slotTs));
    $slotTime = (string)($b['slot_time'] ?? date('h:i A', $slotTs) . ' IST');
    $meetLink = trim((string)($b['meet_link'] ?? ''));
    $phoneNumberId = $b['phone_number_id'] ?: WA_PHONE_NUMBER_ID;

    $sendMode = '';
    $apiRes = ['code' => 0, 'body' => ''];
    $logMsgText = '';

    if ($withinFreeWindow) {
        $sendMode = $isAdLead ? 'service_ad_72h_window' : 'service_24h_window';
        $logMsgText = "⏰ *Meeting Reminder!*\n\nHi {$firstName}, looking forward to our *Reach Skyline 1-on-1 Discovery Meet*!\n\n📅 *Date:* {$slotDate}\n🕐 *Time:* {$slotTime}"
            . ($meetLink !== '' ? "\n🎥 *Google Meet:* {$meetLink}" : '')
            . "\n\nSee you soon on the meet! 🚀";
        $apiRes = sendReminderMetaApi($phoneNumberId, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $phone,
            'type' => 'text',
            'text' => ['preview_url' => ($meetLink !== ''), 'body' => $logMsgText],
        ]);
    } else {
        $sendMode = 'utility_template';
        $logMsgText = "⏰ [Template: " . WA_REMINDER_TEMPLATE_NAME . "] Reminder for {$firstName}: {$slotDate} at {$slotTime}";
        $apiRes = sendReminderMetaApi($phoneNumberId, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $phone,
            'type' => 'template',
            'template' => [
                'name' => WA_REMINDER_TEMPLATE_NAME,
                'language' => ['code' => WA_REMINDER_TEMPLATE_LANG],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $firstName],
                            ['type' => 'text', 'text' => $slotDate],
                            ['type' => 'text', 'text' => $slotTime],
                        ],
                    ],
                ],
            ],
        ]);
    }

    $ok = ($apiRes['code'] >= 200 && $apiRes['code'] < 300);
    if ($ok) {
        $usageCat = ($sendMode === 'service_ad_72h_window')
            ? 'ad_free'
            : (($sendMode === 'utility_template') ? 'template' : 'service');
        recordOutgoingUsage($usageCat, $phoneNumberId);

        $b['reminded'] = true;
        $b['reminded_at'] = $now;
        $b['reminder_mode'] = $sendMode;
        $modified = true;
        $sentCount++;

        if (is_array($sessionData)) {
            $sessionData['messages'][] = [
                'dir' => 'out',
                'sender' => 'bot',
                'text' => $logMsgText,
                'options' => [],
                'ts' => $now,
            ];
            $sessionData['updated_at'] = $now;
            @file_put_contents($sessionFile, json_encode($sessionData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
    }

    $details[] = [
        'phone' => $phone,
        'slot' => $b['slot_label'] ?? '',
        'mode' => $sendMode,
        'ok' => $ok,
        'http_code' => $apiRes['code'],
        'error' => $ok ? '' : $apiRes['body'],
    ];
}
unset($b);

if ($modified) {
    @file_put_contents($bookingsFile, json_encode(array_values($bookings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

echo json_encode([
    'ok' => true,
    'checked' => count($bookings),
    'sent' => $sentCount,
    'details' => $details,
]);

function sendReminderMetaApi($phoneNumberId, $payload) {
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . WA_ACCESS_TOKEN,
        'Content-Type: application/json',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}
?>
