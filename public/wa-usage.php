<?php
/**
 * Reach Skyline — Monthly 1,000 Service Message Counter & Alert Engine
 * Tracks monthly outgoing replies per Meta Cloud API billing rules:
 *  - service_used: Normal 24h replies (counts toward 1,000 free/month)
 *  - ad_free_used: 72h Click-to-WhatsApp Ad replies (FREE, exempt from 1,000 limit)
 *  - template_used: Utility / Marketing template messages
 * Fires instant WhatsApp & Email alerts at 800 (80%), 950 (95%), and 1,000 (100%).
 */

require_once __DIR__ . '/wa-config.php';

define('WA_ALERT_SETTINGS_FILE', SESSIONS_DIR . '/alert_settings.json');
define('WA_MONTHLY_FREE_LIMIT', 1000);

function getAlertSettings() {
    $defaults = [
        'admin_phone' => '',
        'admin_email' => '',
        'pause_at_limit' => false,
        'notify_on_booking' => true,
    ];
    if (!file_exists(WA_ALERT_SETTINGS_FILE)) {
        return $defaults;
    }
    $data = json_decode(@file_get_contents(WA_ALERT_SETTINGS_FILE), true);
    if (!is_array($data)) return $defaults;
    return [
        'admin_phone' => preg_replace('/\D/', '', (string)($data['admin_phone'] ?? '')),
        'admin_email' => trim((string)($data['admin_email'] ?? '')),
        'pause_at_limit' => !empty($data['pause_at_limit']),
        'notify_on_booking' => !isset($data['notify_on_booking']) || !empty($data['notify_on_booking']),
    ];
}

function saveAlertSettings($input) {
    $phone = preg_replace('/\D/', '', (string)($input['admin_phone'] ?? ''));
    if (strlen($phone) === 10) {
        $phone = '91' . $phone;
    }
    $clean = [
        'admin_phone' => $phone,
        'admin_email' => trim((string)($input['admin_email'] ?? '')),
        'pause_at_limit' => !empty($input['pause_at_limit']),
        'notify_on_booking' => !isset($input['notify_on_booking']) || !empty($input['notify_on_booking']),
        'updated_at' => time(),
    ];
    @file_put_contents(WA_ALERT_SETTINGS_FILE, json_encode($clean, JSON_PRETTY_PRINT), LOCK_EX);
    return $clean;
}

function getMonthlyUsageFile($monthKey = null) {
    $mk = $monthKey ?: gmdate('Y-m');
    return SESSIONS_DIR . '/usage_' . $mk . '.json';
}

function getMonthlyUsage($monthKey = null) {
    $mk = $monthKey ?: gmdate('Y-m');
    $file = getMonthlyUsageFile($mk);
    $defaults = [
        'month' => $mk,
        'limit' => WA_MONTHLY_FREE_LIMIT,
        'service_used' => 0,
        'ad_free_used' => 0,
        'template_used' => 0,
        'alerts_sent' => [],
        'last_alert_at' => 0,
        'last_alert_status' => '',
        'updated_at' => time(),
    ];
    if (!file_exists($file)) {
        return $defaults;
    }
    $data = json_decode(@file_get_contents($file), true);
    if (!is_array($data)) return $defaults;
    return array_merge($defaults, $data);
}

function isSessionWithinAd72hWindow($session) {
    if (!is_array($session) || empty($session['ad_source_id'])) {
        return false;
    }
    $refTs = (int)($session['ad_referral_at'] ?? $session['last_user_msg_at'] ?? 0);
    if ($refTs <= 0) return false;
    return (time() - $refTs) < 259200; // 72 hours
}

function isServiceBotBlockedByLimit($session) {
    $settings = getAlertSettings();
    if (empty($settings['pause_at_limit'])) return false;
    if (isSessionWithinAd72hWindow($session)) return false;
    $usage = getMonthlyUsage();
    return ((int)($usage['service_used'] ?? 0)) >= WA_MONTHLY_FREE_LIMIT;
}

function recordOutgoingUsage($category = 'service', $phoneNumberId = WA_PHONE_NUMBER_ID) {
    $usage = getMonthlyUsage();
    if ($category === 'ad_free') {
        $usage['ad_free_used'] = ((int)$usage['ad_free_used']) + 1;
    } elseif ($category === 'template') {
        $usage['template_used'] = ((int)$usage['template_used']) + 1;
    } else {
        $usage['service_used'] = ((int)$usage['service_used']) + 1;
    }
    $usage['updated_at'] = time();

    $triggeredMilestone = null;
    if ($category === 'service') {
        $count = (int)$usage['service_used'];
        $sent = is_array($usage['alerts_sent'] ?? null) ? $usage['alerts_sent'] : [];
        foreach ([1000, 950, 800] as $m) {
            if ($count >= $m && !in_array($m, $sent, true)) {
                $triggeredMilestone = $m;
                $sent[] = $m;
                $usage['alerts_sent'] = $sent;
                break;
            }
        }
    }

    @file_put_contents(getMonthlyUsageFile($usage['month']), json_encode($usage, JSON_PRETTY_PRINT), LOCK_EX);

    if ($triggeredMilestone !== null) {
        $status = dispatchUsageLimitAlert($triggeredMilestone, $usage, $phoneNumberId);
        $usage['last_alert_at'] = time();
        $usage['last_alert_status'] = $status;
        @file_put_contents(getMonthlyUsageFile($usage['month']), json_encode($usage, JSON_PRETTY_PRINT), LOCK_EX);
    }

    return $usage;
}

function dispatchUsageLimitAlert($milestone, $usage, $phoneNumberId = WA_PHONE_NUMBER_ID) {
    $settings = getAlertSettings();
    $monthLabel = date('F Y');
    $used = (int)($usage['service_used'] ?? $milestone);

    if ($milestone >= 1000) {
        $msg = "🚨 *Reach Skyline WhatsApp Alert (100%)*\n\nMonthly *1,000 FREE Service Messages* limit for *{$monthLabel}* has been reached ({$used} / 1,000).\n\nSubsequent non-Ad replies will be billed at Meta's standard India rate (~₹0.115 + GST/msg). Click-to-WhatsApp Ad chats (72h) remain ₹0 FREE!";
        $subj = "[ALERT] WhatsApp 1,000 Free Monthly Limit Reached ({$monthLabel})";
    } else {
        $pct = round(($milestone / 1000) * 100);
        $left = max(0, 1000 - $used);
        $msg = "⚠️ *Reach Skyline WhatsApp Alert ({$pct}%)*\n\nYou have used *{$used} / 1,000* free monthly Service Messages for *{$monthLabel}* ({$left} free replies left).";
        $subj = "[Warning {$pct}%] WhatsApp {$used}/1000 Free Messages Used ({$monthLabel})";
    }

    $results = [];

    if (!empty($settings['admin_phone'])) {
        $waRes = sendUsageAlertWhatsApp($phoneNumberId, $settings['admin_phone'], $msg);
        $results[] = ($waRes['code'] >= 200 && $waRes['code'] < 300)
            ? 'WA alert sent'
            : ('WA err ' . $waRes['code']);
    }

    if (!empty($settings['admin_email']) && filter_var($settings['admin_email'], FILTER_VALIDATE_EMAIL)) {
        $headers = "From: noreply@reachskyline.com\r\nContent-Type: text/plain; charset=UTF-8\r\n";
        $mailOk = @mail($settings['admin_email'], $subj, strip_tags(str_replace('*', '', $msg)), $headers);
        $results[] = $mailOk ? 'Email sent' : 'Email failed';
    }

    return !empty($results) ? implode(' | ', $results) : 'Dashboard banner active (no admin phone/email set)';
}

function sendUsageAlertWhatsApp($phoneNumberId, $toPhone, $text) {
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $toPhone,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $text],
    ]));
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . WA_ACCESS_TOKEN,
        'Content-Type: application/json',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

function sendAppointmentBookingEmail($booking) {
    $settings = getAlertSettings();
    if (empty($settings['notify_on_booking'])) return false;
    $toEmail = trim((string)($settings['admin_email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $name = trim((string)($booking['name'] ?? 'WhatsApp Lead')) ?: 'WhatsApp Lead';
    $phone = trim((string)($booking['phone'] ?? ''));
    $industry = trim((string)($booking['industry'] ?? '')) ?: 'Not specified';
    $wfName = trim((string)($booking['workflow_name'] ?? 'Reach Skyline Qualification Funnel'));
    $slotLabel = trim((string)($booking['slot_label'] ?? ''));
    $meetLink = trim((string)($booking['meet_link'] ?? ''));

    $subj = "[New WhatsApp Appointment] {$name} - {$slotLabel}";
    $lines = [
        "New 1-on-1 Discovery Appointment Booked via WhatsApp!",
        "------------------------------------------------------",
        "Customer Name : {$name}",
        "WhatsApp/Phone: +{$phone}",
        "Industry      : {$industry}",
        "Workflow      : {$wfName}",
        "Booked Slot   : {$slotLabel}",
        $meetLink !== '' ? "Google Meet   : {$meetLink}" : "Google Meet   : Check Google Calendar event",
        "------------------------------------------------------",
        "View Chat Inbox: https://reachskyline.com/chat-session/wa-inbox.php",
    ];
    $headers = "From: Reach Skyline Bot <noreply@reachskyline.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    return @mail($toEmail, $subj, implode("\n", $lines), $headers);
}
?>
