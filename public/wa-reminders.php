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
        $forceDripPhone = preg_replace('/\D/', '', (string)($options['force_drip_phone'] ?? ''));
        $source = trim((string)($options['source'] ?? 'cron')) ?: 'cron';

        // Always evaluate ₹0 Free-Window Drop-Off Follow-Up Drip Queue alongside appointment reminders
        $dripRes = ($forceBookingId !== '' && $forceDripPhone === '')
            ? ['checked' => 0, 'sent' => 0, 'failed' => 0, 'cold_tagged' => 0, 'queue' => [], 'details' => []]
            : processDueLeadFollowUps([
                'dry_run' => $dryRun,
                'force_drip_phone' => $forceDripPhone,
                'source' => $source,
            ]);

        $bookingsFile = SESSIONS_DIR . '/bookings.json';
        if (!file_exists($bookingsFile) || ($forceDripPhone !== '' && $forceBookingId === '')) {
            $existingBookings = [];
            if (file_exists($bookingsFile)) {
                $dec = json_decode(@file_get_contents($bookingsFile), true);
                if (is_array($dec)) $existingBookings = $dec;
            }
            if (empty($existingBookings)) {
                if (!$dryRun && $forceBookingId === '' && $forceDripPhone === '') {
                    saveReminderCronStatus([
                        'last_run_at' => time(),
                        'last_source' => $source,
                        'checked' => 0,
                        'sent' => 0,
                        'failed' => 0,
                        'drip_checked' => $dripRes['checked'],
                        'drip_sent' => $dripRes['sent'],
                    ]);
                }
                return [
                    'ok' => true,
                    'checked' => 0,
                    'sent' => $dripRes['sent'],
                    'failed' => $dripRes['failed'],
                    'details' => $dripRes['details'],
                    'queue' => [],
                    'drip' => $dripRes,
                    'drip_queue' => $dripRes['queue'],
                    'cron_status' => getReminderCronStatus(),
                    'message' => 'No bookings yet',
                ];
            }
        }

        $bookings = json_decode(@file_get_contents($bookingsFile), true);
        if (!is_array($bookings)) {
            return [
                'ok' => true,
                'checked' => 0,
                'sent' => $dripRes['sent'],
                'failed' => $dripRes['failed'],
                'details' => $dripRes['details'],
                'queue' => [],
                'drip' => $dripRes,
                'drip_queue' => $dripRes['queue'],
                'cron_status' => getReminderCronStatus(),
            ];
        }

        $workflows = loadWorkflows();
        $planLimits = getActiveSaasPlanState()['limits'];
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

            $remTplName = ($liveWf !== null && !empty($liveWf['reminder_template_name']))
                ? trim((string)$liveWf['reminder_template_name'])
                : WA_REMINDER_TEMPLATE_NAME;
            $remTplLang = ($liveWf !== null && !empty($liveWf['reminder_template_lang']))
                ? trim((string)$liveWf['reminder_template_lang'])
                : WA_REMINDER_TEMPLATE_LANG;

            $secsSinceLastMsg = $now - $lastUserAt;
            $windowLimit = $isAdLead ? 255600 : 84600; // 71h for Ad leads, 23.5h for standard chats
            $withinFreeWindow = ($lastUserAt > 0 && $secsSinceLastMsg < $windowLimit);
            $expectedMode = $withinFreeWindow
                ? ($isAdLead ? '72h Ad Free Window' : '24h Free Chat Window')
                : ('Utility Template (' . $remTplName . ')');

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
                if (empty($planLimits['meeting_reminders'])) {
                    $qItem['status'] = 'skipped_off';
                    $qItem['reason'] = 'Locked on current SaaS plan (Requires Medium or Pro)';
                    $queue[] = $qItem;
                    continue;
                }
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

            if ($isForced || ($forceDripPhone === '')) {
                // normal booking reminder evaluation continues
            } else {
                // When only force_drip_phone was clicked, run bookings in dry-run view so queue still renders cleanly
                $dryRunBookingItem = true;
            }
            $effectiveDryRunBooking = $dryRun || !empty($dryRunBookingItem);

            // Due now (or manually forced)
            if ($effectiveDryRunBooking) {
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
                $brand = getBrandSettings();
                $brandTitle = trim((string)($brand['business_name'] ?: $brand['app_name'])) ?: 'Our Team';
                $fullName = trim((string)($b['name'] ?? 'there')) ?: 'there';
                $industryVal = trim((string)($b['industry'] ?? ''));
                if ($industryVal === 'WhatsApp Funnel Lead') $industryVal = '';
                $rawRemTemplate = ($liveWf !== null && trim((string)($liveWf['reminder_message'] ?? '')) !== '')
                    ? (string)$liveWf['reminder_message']
                    : getDefaultMeetingReminderMessage();

                $logMsgText = strtr($rawRemTemplate, [
                    '{first_name}'  => $firstName,
                    '{name}'        => $fullName,
                    '{brand}'       => $brandTitle,
                    '{slot_date}'   => $slotDate,
                    '{slot_time}'   => $slotTime,
                    '{booked_slot}' => (string)($b['slot_label'] ?? ($slotDate . ' • ' . $slotTime)),
                    '{meet_link}'   => $meetLink,
                    '{industry}'    => $industryVal ?: 'your business',
                ]);
                if ($meetLink === '') {
                    // Clean up empty Meet Link line if calendar event had no Meet URL
                    $logMsgText = preg_replace('/\n?[^\n]*\{?meet_link\}?[^\n]*:\s*(?=\n|$)/i', '', $logMsgText);
                }
                $logMsgText = trim(preg_replace("/\n{3,}/", "\n\n", $logMsgText));

                $apiRes = sendReminderMetaApi($phoneNumberId, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $phone,
                    'type' => 'text',
                    'text' => ['preview_url' => ($meetLink !== ''), 'body' => $logMsgText],
                ]);
            } else {
                $sendMode = 'utility_template';
                $logMsgText = "⏰ [Template: " . $remTplName . "] Reminder for {$firstName}: {$slotDate} at {$slotTime}";
                $apiRes = sendReminderMetaApi($phoneNumberId, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $phone,
                    'type' => 'template',
                    'template' => [
                        'name' => $remTplName,
                        'language' => ['code' => $remTplLang],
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

        if (!$dryRun && $forceBookingId === '' && $forceDripPhone === '') {
            saveReminderCronStatus([
                'last_run_at' => $now,
                'last_source' => $source,
                'checked' => count($bookings),
                'sent' => $sentCount,
                'failed' => $failedCount,
                'drip_checked' => $dripRes['checked'],
                'drip_sent' => $dripRes['sent'],
            ]);
        }

        // Most recent bookings first for UI display
        $queueReversed = array_reverse($queue);

        return [
            'ok' => true,
            'checked' => count($bookings),
            'sent' => $sentCount + $dripRes['sent'],
            'booking_sent' => $sentCount,
            'drip_sent' => $dripRes['sent'],
            'failed' => $failedCount + $dripRes['failed'],
            'details' => array_merge($details, $dripRes['details']),
            'queue' => $queueReversed,
            'drip' => $dripRes,
            'drip_queue' => $dripRes['queue'],
            'cron_status' => getReminderCronStatus(),
        ];
    }
}

if (!function_exists('renderDripMessageText')) {
    function renderDripMessageText($template, $session) {
        $brand = getBrandSettings();
        $fullName = trim((string)($session['profile']['name'] ?? 'there')) ?: 'there';
        $firstName = explode(' ', $fullName)[0] ?: 'there';
        $rawIndustry = trim((string)($session['profile']['businessType'] ?? ''));
        if ($rawIndustry === 'WhatsApp Funnel Lead') $rawIndustry = '';
        $company = trim((string)($session['profile']['businessName'] ?? '')) ?: 'your business';

        return strtr((string)$template, [
            '{first_name}' => $firstName,
            '{name}'       => $fullName,
            '{brand}'      => $brand['business_name'] ?: $brand['app_name'],
            '{industry}'   => $rawIndustry ?: 'your industry',
            '{company}'    => $company,
        ]);
    }
}

if (!function_exists('processDueLeadFollowUps')) {
    function processDueLeadFollowUps($options = []) {
        $dryRun = !empty($options['dry_run']);
        $forcePhone = preg_replace('/\D/', '', (string)($options['force_drip_phone'] ?? ''));
        $now = time();
        $tzIst = new DateTimeZone('Asia/Kolkata');
        $istHour = (int)(new DateTime('@' . $now))->setTimezone($tzIst)->format('G');

        $workflows = loadWorkflows();
        $planLimits = getActiveSaasPlanState()['limits'];
        $files = glob(SESSIONS_DIR . '/*.json') ?: [];

        $checked = 0;
        $sent = 0;
        $failed = 0;
        $coldTagged = 0;
        $queue = [];
        $details = [];

        foreach ($files as $sf) {
            $base = basename($sf);
            if (!preg_match('/^\d{7,18}\.json$/', $base)) {
                continue;
            }
            $s = json_decode(@file_get_contents($sf), true);
            if (!is_array($s) || empty($s['step']) || $s['step'] === 'start') {
                continue;
            }

            $phone = preg_replace('/\D/', '', (string)($s['profile']['phone'] ?? pathinfo($base, PATHINFO_FILENAME)));
            if ($phone === '') continue;

            $isForced = ($forcePhone !== '' && $phone === $forcePhone);
            $step = (string)$s['step'];
            $rawTag = strtolower(trim((string)($s['lead_tag'] ?? '')));

            // Never follow up on booked, completed, opted-out, or human-handover leads
            if (
                !empty($s['qualification']['appointment_slot']) ||
                in_array($step, ['completed', 'closed_optout'], true) ||
                in_array($rawTag, ['booked', 'completed', 'not_interested', 'call_requested'], true)
            ) {
                continue;
            }

            if ((!empty($s['bot_paused']) || !empty($s['drip_stopped']) || $rawTag === 'cold') && !$isForced) {
                continue;
            }

            $checked++;
            $wf = findWorkflowById($workflows, $s['workflow_id'] ?? '') ?: ($workflows[0] ?? getDefaultQualificationWorkflow());
            $wf = normalizeWorkflowDripConfig($wf);

            $lastUserAt = (int)($s['last_user_msg_at'] ?? ($s['updated_at'] ?? 0));
            $adRefAt = (int)($s['ad_referral_at'] ?? $lastUserAt);
            $isAdLead = !empty($s['ad_source_id']);

            // Strict ₹0 Free-Window checks (23.5h buffer for 24h CSW, 71h buffer for 72h CTWA Ad window)
            $withinAd72h = ($isAdLead && $adRefAt > 0 && (($now - $adRefAt) < 255600));
            $within24h = ($lastUserAt > 0 && (($now - $lastUserAt) < 84600));
            $withinFreeWindow = ($withinAd72h || $within24h);

            $dripSteps = $wf['drip_steps'] ?? getDefaultDripSteps();
            $planMaxTouches = (int)($planLimits['max_drip_touches'] ?? 10);
            $allowAd72hDrip = !empty($planLimits['ad_72h_drip']);
            $eligibleSteps = [];
            foreach ($dripSteps as $dsItem) {
                $dm = isset($dsItem['delay_minutes']) ? (int)$dsItem['delay_minutes'] : (int)round(((float)($dsItem['delay_hours'] ?? 4)) * 60);
                if (($withinAd72h && $allowAd72hDrip) || ($dm <= 1410 && empty($dsItem['ad_72h_only']))) {
                    $eligibleSteps[] = $dsItem;
                }
                if (count($eligibleSteps) >= $planMaxTouches) {
                    break;
                }
            }
            $maxTouches = count($eligibleSteps);
            $dripStage = max(0, (int)($s['drip_stage'] ?? 0));
            $phoneNumberId = !empty($s['phone_number_id']) ? $s['phone_number_id'] : WA_PHONE_NUMBER_ID;
            $windowLabel = $withinAd72h ? '72h Ad Free Window (₹0)' : ($within24h ? '24h Free Chat Window (₹0)' : 'Window Closed');

            $qItem = [
                'phone' => $phone,
                'name' => trim((string)($s['profile']['name'] ?? 'WhatsApp Lead')) ?: 'WhatsApp Lead',
                'workflow_name' => (string)($s['workflow_name'] ?: ($wf['name'] ?? '')),
                'current_step' => $step,
                'drip_stage' => $dripStage,
                'max_touches' => $maxTouches,
                'is_ad_lead' => $isAdLead,
                'window_mode' => $windowLabel,
                'last_user_msg_at' => $lastUserAt,
                'trigger_at' => '',
                'status' => 'scheduled',
                'reason' => '',
            ];

            // Free window expired -> Auto-tag Cold and NEVER send a paid template message
            if (!$withinFreeWindow) {
                if (!$dryRun && $rawTag !== 'cold') {
                    $s['lead_tag'] = 'cold';
                    $s['drip_stopped'] = true;
                    $s['updated_at'] = $now;
                    @file_put_contents($sf, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                    syncSessionLeadStageToSheet($s, 'COLD_NO_REPLY', "WhatsApp [{$wf['name']}]: Free window closed without reply (Auto-tagged Cold)", $wf);
                    $coldTagged++;
                }
                $qItem['status'] = 'cold_expired';
                $qItem['reason'] = 'Free window closed — auto-tagged Cold (₹0 spent)';
                $queue[] = $qItem;
                continue;
            }

            if ((empty($wf['drip_enabled']) || empty($planLimits['drip_enabled'])) && !$isForced) {
                $qItem['status'] = 'skipped_off';
                $qItem['reason'] = empty($planLimits['drip_enabled'])
                    ? 'Locked on Free Plan (Upgrade to Starter+ for Drip Follow-Ups)'
                    : 'Auto Follow-Up Drip is OFF in Flow Builder';
                $queue[] = $qItem;
                continue;
            }

            $nextTouch = $eligibleSteps[$dripStage] ?? null;
            if (!$nextTouch || $dripStage >= $maxTouches) {
                $qItem['status'] = 'completed_touches';
                $qItem['reason'] = "All {$dripStage}/{$maxTouches} free-window follow-ups sent";
                $queue[] = $qItem;
                continue;
            }

            if (!$withinAd72h && isServiceBotBlockedByLimit($s)) {
                $qItem['status'] = 'limit_paused';
                $qItem['reason'] = 'Paused by 1,000 monthly free service limit guard';
                $queue[] = $qItem;
                continue;
            }

            $delayMins = isset($nextTouch['delay_minutes'])
                ? max(1, (int)$nextTouch['delay_minutes'])
                : max(1, (int)round(((float)($nextTouch['delay_hours'] ?? 4)) * 60));
            $delaySecs = $delayMins * 60;
            $minGapSecs = ($delaySecs <= 1800) ? 45 : min(3600, max(300, (int)round($delaySecs * 0.25)));
            $lastDripAt = (int)($s['last_drip_sent_at'] ?? 0);
            $effectiveDueTs = max($lastUserAt + $delaySecs, $lastDripAt > 0 ? ($lastDripAt + $minGapSecs) : 0);
            $qItem['trigger_at'] = (new DateTime('@' . $effectiveDueTs))->setTimezone($tzIst)->format('D, d M • h:i A') . ' IST';

            $qStart = (int)($wf['drip_quiet_start'] ?? 9);
            $qEnd = (int)($wf['drip_quiet_end'] ?? 20);
            $inDaytime = ($istHour >= $qStart && $istHour < $qEnd);

            if (!$isForced) {
                if ($now < $effectiveDueTs) {
                    $qItem['status'] = 'scheduled';
                    $qItem['reason'] = 'Touch #' . ($dripStage + 1) . ' scheduled for ' . $qItem['trigger_at'];
                    $queue[] = $qItem;
                    continue;
                }
                if (!$inDaytime) {
                    $qItem['status'] = 'quiet_hours';
                    $qItem['reason'] = "Paused during quiet hours (sends {$qStart}:00–{$qEnd}:00 IST)";
                    $queue[] = $qItem;
                    continue;
                }
            }

            if ($dryRun || ($forcePhone !== '' && !$isForced)) {
                $qItem['status'] = 'due_now';
                $qItem['reason'] = 'Ready to send Touch #' . ($dripStage + 1) . ' now (₹0 Free Window)';
                $queue[] = $qItem;
                continue;
            }

            // Build & send interactive Quick Reply Buttons follow-up
            $bodyText = renderDripMessageText($nextTouch['message'] ?? '', $s);
            $rawBtns = array_slice($nextTouch['buttons'] ?? [], 0, 3);
            $metaBtns = [];
            $btnLabels = [];
            foreach ($rawBtns as $bIdx => $btn) {
                $bTitle = trim((string)($btn['title'] ?? 'Select'));
                $bTitle = function_exists('mb_substr') ? mb_substr($bTitle, 0, 20, 'UTF-8') : substr($bTitle, 0, 20);
                $metaBtns[] = [
                    'type' => 'reply',
                    'reply' => [
                        'id' => trim((string)($btn['id'] ?? ('drip_btn_' . $bIdx))) ?: ('drip_btn_' . $bIdx),
                        'title' => $bTitle ?: 'Select',
                    ],
                ];
                $btnLabels[] = $bTitle ?: 'Select';
            }

            $payload = !empty($metaBtns)
                ? [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $phone,
                    'type' => 'interactive',
                    'interactive' => [
                        'type' => 'button',
                        'body' => ['text' => $bodyText],
                        'action' => ['buttons' => $metaBtns],
                    ],
                ]
                : [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $phone,
                    'type' => 'text',
                    'text' => ['preview_url' => false, 'body' => $bodyText],
                ];

            $apiRes = sendReminderMetaApi($phoneNumberId, $payload);
            $ok = ($apiRes['code'] >= 200 && $apiRes['code'] < 300);

            if ($ok) {
                recordOutgoingUsage($withinAd72h ? 'ad_free' : 'service', $phoneNumberId);
                $s['drip_stage'] = $dripStage + 1;
                $s['last_drip_sent_at'] = $now;
                $s['lead_tag'] = 'open';
                $s['drip_stopped'] = false;
                $s['messages'][] = [
                    'dir' => 'out',
                    'sender' => 'bot',
                    'text' => $bodyText,
                    'options' => $btnLabels,
                    'ts' => $now,
                ];
                if (count($s['messages']) > 250) {
                    $s['messages'] = array_slice($s['messages'], -250);
                }
                $s['updated_at'] = $now;
                @file_put_contents($sf, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

                $touchNum = $dripStage + 1;
                syncSessionLeadStageToSheet($s, 'FOLLOWUP_' . $touchNum . '_SENT', "WhatsApp [{$wf['name']}]: Sent Follow-Up #{$touchNum}", $wf);

                $sent++;
                $qItem['drip_stage'] = $touchNum;
                $qItem['status'] = 'sent';
                $qItem['reason'] = "Sent Follow-Up #{$touchNum} via {$windowLabel}";
            } else {
                $parsedErr = json_decode((string)$apiRes['body'], true);
                $errText = $parsedErr['error']['message'] ?? trim((string)$apiRes['body']) ?: ('HTTP ' . $apiRes['code']);
                $failed++;
                $qItem['status'] = 'failed';
                $qItem['reason'] = $errText;
            }

            $queue[] = $qItem;
            $details[] = [
                'type' => 'drip_followup',
                'phone' => $phone,
                'touch' => $dripStage + 1,
                'window' => $windowLabel,
                'ok' => $ok,
                'http_code' => $apiRes['code'],
                'error' => $ok ? '' : ($qItem['reason'] ?? ''),
            ];
        }

        usort($queue, function ($a, $b) {
            return ((int)($b['last_user_msg_at'] ?? 0)) <=> ((int)($a['last_user_msg_at'] ?? 0));
        });

        return [
            'checked' => $checked,
            'sent' => $sent,
            'failed' => $failed,
            'cold_tagged' => $coldTagged,
            'queue' => $queue,
            'details' => $details,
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

// Standalone HTTP or CLI execution (Cron Job entry point, including /reminders clean URL)
if (!defined('WA_REMINDERS_LIB_ONLY')) {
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
        'drip_checked' => $result['drip']['checked'] ?? 0,
        'drip_sent' => $result['drip']['sent'] ?? 0,
        'cold_tagged' => $result['drip']['cold_tagged'] ?? 0,
        'failed' => $result['failed'],
        'details' => $result['details'],
        'queue' => $dryRun ? $result['queue'] : [],
        'drip_queue' => $dryRun ? ($result['drip_queue'] ?? []) : [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
?>
