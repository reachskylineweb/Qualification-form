<?php
/**
 * Reach Skyline — Automatic WhatsApp Appointment Reminder Engine & Cron
 *
 * Run every 5–15 minutes via cPanel Cron Job (PHP CLI recommended — avoids curl loopback blocks):
 *   php -q /home/<cpanel_user>/public_html/chat-session/wa-reminders.php >/dev/null 2>&1
 * OR via HTTP URL:
 *   curl -s "https://reachskyline.com/chat-session/wa-reminders.php?key=reachskyline_wa_verify" >/dev/null 2>&1
 *
 * Behavior:
 * - If meeting is within customer's open 24h window (or 72h Click-to-WhatsApp Ad window):
 *   sends free-form reminder text with Google Meet link directly!
 * - If booking was made days earlier (outside 24h window):
 *   automatically sends approved Meta Utility Template (WA_REMINDER_TEMPLATE_NAME).
 */

require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-workflows.php';
require_once __DIR__ . '/wa-usage.php';

if (!defined('WA_REMINDER_STATUS_FILE')) {
    define('WA_REMINDER_STATUS_FILE', SESSIONS_DIR . '/reminder_cron_status.json');
}

if (!function_exists('getReminderCronStatus')) {
    function getReminderCronStatus() {
        $defaults = [
            'last_run_at' => 0,
            'last_source' => '',
            'checked' => 0,
            'sent' => 0,
            'failed' => 0,
        ];
        if (!file_exists(WA_REMINDER_STATUS_FILE)) {
            return $defaults;
        }
        $data = json_decode(@file_get_contents(WA_REMINDER_STATUS_FILE), true);
        return is_array($data) ? array_merge($defaults, $data) : $defaults;
    }
}

if (!function_exists('saveReminderCronStatus')) {
    function saveReminderCronStatus($status) {
        @file_put_contents(WA_REMINDER_STATUS_FILE, json_encode($status, JSON_PRETTY_PRINT), LOCK_EX);
    }
}

if (!function_exists('processDueAppointmentReminders')) {
    function processDueAppointmentReminders($options = []) {
        $dryRun = !empty($options['dry_run']);
        $forceBookingId = trim((string)($options['force_booking_id'] ?? ''));
        $source = trim((string)($options['source'] ?? 'cron')) ?: 'cron';

        $bookingsFile = SESSIONS_DIR . '/bookings.json';
        if (!file_exists($bookingsFile)) {
            $res = [
                'ok' => true,
                'checked' => 0,
                'sent' => 0,
                'failed' => 0,
                'details' => [],
                'queue' => [],
                'cron_status' => getReminderCronStatus(),
                'message' => 'No bookings yet',
            ];
            if (!$dryRun && $forceBookingId === '') {
                saveReminderCronStatus([
                    'last_run_at' => time(),
                    'last_source' => $source,
                    'checked' => 0,
                    'sent' => 0,
                    'failed' => 0,
                ]);
                $res['cron_status'] = getReminderCronStatus();
            }
            return $res;
        }

        $bookings = json_decode(@file_get_contents($bookingsFile), true);
        if (!is_array($bookings)) {
            return [
                'ok' => true,
                'checked' => 0,
                'sent' => 0,
                'failed' => 0,
                'details' => [],
                'queue' => [],
                'cron_status' => getReminderCronStatus(),
            ];
        }

        $workflows = loadWorkflows();
        $now = time();
        $sentCount = 0;
        $failedCount = 0;
        $details = [];
        $queue = [];
        $modified = false;

        foreach ($bookings as $idx => &$b) {
            $bid = (string)($b['booking_id'] ?? ('idx_' . $idx));
            $isForced = ($forceBookingId !== '' && $bid === $forceBookingId);

            $wfId = trim((string)($b['workflow_id'] ?? ''));
            $liveWf = $wfId !== '' ? findWorkflowById($workflows, $wfId) : null;
            $remEnabled = $liveWf !== null
                ? !empty($liveWf['reminder_enabled'])
                : (!isset($b['reminder_enabled']) || !empty($b['reminder_enabled']));

            $remMins = $liveWf !== null
                ? max(5, (int)($liveWf['reminder_minutes'] ?? WA_REMINDER_BEFORE_MINS))
                : max(5, (int)($b['reminder_minutes'] ?? WA_REMINDER_BEFORE_MINS));

            $slotTs = (int)($b['slot_ts'] ?? 0);
            $phone = preg_replace('/\D/', '', (string)($b['phone'] ?? ''));
            $firstName = explode(' ', trim((string)($b['name'] ?? 'there')))[0] ?: 'there';
            $slotDate = (string)($b['slot_date'] ?? ($slotTs > 0 ? date('D, d M Y', $slotTs) : ''));
            $slotTime = (string)($b['slot_time'] ?? ($slotTs > 0 ? date('h:i A', $slotTs) . ' IST' : ''));
            $meetLink = trim((string)($b['meet_link'] ?? ''));
            $phoneNumberId = !empty($b['phone_number_id']) ? $b['phone_number_id'] : WA_PHONE_NUMBER_ID;

            // Refresh latest user message timestamp from live session file
            $sessionFile = $phone !== '' ? (SESSIONS_DIR . '/' . $phone . '.json') : '';
            $sessionData = null;
            $lastUserAt = (int)($b['last_user_msg_at'] ?? 0);
            $isAdLead = !empty($b['is_ad_lead']);

            if ($sessionFile !== '' && file_exists($sessionFile)) {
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
            $expectedMode = $withinFreeWindow
                ? ($isAdLead ? '72h Ad Free Window' : '24h Free Chat Window')
                : ('Utility Template (' . WA_REMINDER_TEMPLATE_NAME . ')');

            $leadWindowSecs = ($remMins + 20) * 60;
            $triggerTs = $slotTs > 0 ? ($slotTs - ($remMins * 60)) : 0;

            $qItem = [
                'booking_id' => $bid,
                'name' => (string)($b['name'] ?? 'Lead'),
                'phone' => $phone,
                'workflow_name' => (string)($b['workflow_name'] ?? ''),
                'slot_label' => (string)($b['slot_label'] ?? ($slotDate . ' • ' . $slotTime)),
                'slot_ts' => $slotTs,
                'booked_at' => (int)($b['booked_at'] ?? 0),
                'reminder_enabled' => $remEnabled,
                'reminder_minutes' => $remMins,
                'trigger_at' => $triggerTs > 0 ? date('D, d M • h:i A', $triggerTs) . ' IST' : '',
                'window_mode' => $expectedMode,
                'reminded' => !empty($b['reminded']),
                'reminded_at' => (int)($b['reminded_at'] ?? 0),
                'last_error' => (string)($b['last_error'] ?? ''),
                'status' => 'scheduled',
                'reason' => '',
            ];

            if (!empty($b['reminded']) && !$isForced) {
                $qItem['status'] = 'sent';
                $qItem['reason'] = 'Sent via ' . ($b['reminder_mode'] ?: $expectedMode);
                $queue[] = $qItem;
                continue;
            }

            if (!$isForced) {
                if (!$remEnabled) {
                    $qItem['status'] = 'skipped_off';
                    $qItem['reason'] = 'Reminder is turned OFF in Workflow settings';
                    $queue[] = $qItem;
                    continue;
                }
                if ($slotTs <= 0 || $phone === '') {
                    $qItem['status'] = 'skipped_invalid';
                    $qItem['reason'] = 'Missing slot timestamp or phone number';
                    $queue[] = $qItem;
                    continue;
                }
                if ($slotTs < ($now - 7200)) {
                    $qItem['status'] = 'skipped_missed';
                    $qItem['reason'] = 'Slot passed >2h ago (Cron did not run before slot)';
                    $queue[] = $qItem;
                    continue;
                }
                if ($slotTs > ($now + $leadWindowSecs)) {
                    $qItem['status'] = !empty($b['last_error']) ? 'failed' : 'scheduled';
                    $qItem['reason'] = 'Scheduled for ' . $qItem['trigger_at'] . " ({$remMins}m before slot)";
                    $queue[] = $qItem;
                    continue;
                }
            }

            // Due now (or manually forced)
            if ($dryRun) {
                $qItem['status'] = !empty($b['last_error']) ? 'failed' : 'due_now';
                $qItem['reason'] = !empty($b['last_error'])
                    ? ('Last send failed: ' . $b['last_error'])
                    : 'Ready to send right now';
                $queue[] = $qItem;
                continue;
            }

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
            $b['last_attempt_at'] = $now;
            $b['last_http_code'] = $apiRes['code'];

            if ($ok) {
                $usageCat = ($sendMode === 'service_ad_72h_window')
                    ? 'ad_free'
                    : (($sendMode === 'utility_template') ? 'template' : 'service');
                recordOutgoingUsage($usageCat, $phoneNumberId);

                $b['reminded'] = true;
                $b['reminded_at'] = $now;
                $b['reminder_mode'] = $sendMode;
                $b['last_error'] = '';
                $modified = true;
                $sentCount++;

                $qItem['reminded'] = true;
                $qItem['reminded_at'] = $now;
                $qItem['last_error'] = '';
                $qItem['status'] = 'sent';
                $qItem['reason'] = 'Sent via ' . $sendMode;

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
            } else {
                $parsedErr = json_decode((string)$apiRes['body'], true);
                $errText = $parsedErr['error']['message'] ?? trim((string)$apiRes['body']) ?: ('HTTP ' . $apiRes['code']);
                $b['last_error'] = $errText;
                $modified = true;
                $failedCount++;

                $qItem['last_error'] = $errText;
                $qItem['status'] = 'failed';
                $qItem['reason'] = $errText;
            }

            $queue[] = $qItem;
            $details[] = [
                'booking_id' => $bid,
                'phone' => $phone,
                'slot' => $b['slot_label'] ?? '',
                'mode' => $sendMode,
                'ok' => $ok,
                'http_code' => $apiRes['code'],
                'error' => $ok ? '' : ($b['last_error'] ?? $apiRes['body']),
            ];
        }
        unset($b);

        if ($modified) {
            @file_put_contents($bookingsFile, json_encode(array_values($bookings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        }

        if (!$dryRun && $forceBookingId === '') {
            saveReminderCronStatus([
                'last_run_at' => $now,
                'last_source' => $source,
                'checked' => count($bookings),
                'sent' => $sentCount,
                'failed' => $failedCount,
            ]);
        }

        // Most recent bookings first for UI display
        $queueReversed = array_reverse($queue);

        return [
            'ok' => true,
            'checked' => count($bookings),
            'sent' => $sentCount,
            'failed' => $failedCount,
            'details' => $details,
            'queue' => $queueReversed,
            'cron_status' => getReminderCronStatus(),
        ];
    }
}

if (!function_exists('triggerRemindersThrottled')) {
    function triggerRemindersThrottled($source = 'auto', $minIntervalSecs = 120) {
        $status = getReminderCronStatus();
        $lastRun = (int)($status['last_run_at'] ?? 0);
        if ((time() - $lastRun) < $minIntervalSecs) {
            return null;
        }
        $bookingsFile = SESSIONS_DIR . '/bookings.json';
        if (!file_exists($bookingsFile)) {
            return null;
        }
        return processDueAppointmentReminders(['dry_run' => false, 'source' => $source]);
    }
}

if (!function_exists('sendReminderMetaApi')) {
    function sendReminderMetaApi($phoneNumberId, $payload) {
        $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages';
        $ch = curl_init($url);
        applyCurlSslCompat($ch);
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
        $curlErr = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) {
            return ['code' => $code ?: 0, 'body' => $curlErr ?: 'cURL request failed'];
        }
        return ['code' => $code, 'body' => $body];
    }
}

// Standalone HTTP or CLI execution (Cron Job entry point)
if (!defined('WA_REMINDERS_LIB_ONLY') && (php_sapi_name() === 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__))) {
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

    $dryRun = !$isCli && !empty($_GET['dry_run']);
    $result = processDueAppointmentReminders([
        'dry_run' => $dryRun,
        'source' => $isCli ? 'cpanel_cli_cron' : 'http_cron',
    ]);
    echo json_encode([
        'ok' => $result['ok'],
        'checked' => $result['checked'],
        'sent' => $result['sent'],
        'failed' => $result['failed'],
        'details' => $result['details'],
        'queue' => $dryRun ? $result['queue'] : [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
?>
