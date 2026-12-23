<?php
/**
 * Reach Skyline — WhatsApp Studio (Clean AskEva-Style SaaS UI)
 * URL: https://reachskyline.com/chat-session/wa-inbox.php
 */

session_start();
require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-workflows.php';
require_once __DIR__ . '/wa-usage.php';
if (!defined('WA_REMINDERS_LIB_ONLY')) {
    define('WA_REMINDERS_LIB_ONLY', true);
}
require_once __DIR__ . '/wa-reminders.php';

// Public brand logo & public brand metadata endpoint (safe, no secrets exposed)
if (isset($_GET['asset']) && $_GET['asset'] === 'public_brand') {
    $brand = getBrandSettings();
    header('Content-Type: application/json');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode([
        'ok' => true,
        'app_name' => $brand['app_name'],
        'business_name' => $brand['business_name'],
        'logo_url' => getBrandLogoUrlPath(),
        'wa_phone' => WA_PHONE_DISPLAY,
    ]);
    exit;
}

if (isset($_GET['asset']) && $_GET['asset'] === 'logo') {
    $brand = getBrandSettings();
    $customFile = !empty($brand['logo_file']) ? (SESSIONS_DIR . '/' . basename($brand['logo_file'])) : '';
    $targetFile = ($customFile && file_exists($customFile)) ? $customFile : (__DIR__ . '/logo.png');
    if (file_exists($targetFile)) {
        $ext = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));
        $mimeMap = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'];
        header('Content-Type: ' . ($mimeMap[$ext] ?? 'image/png'));
        header('Cache-Control: no-store, max-age=0');
        readfile($targetFile);
    } else {
        http_response_code(404);
    }
    exit;
}

$brandCfg = getBrandSettings();
$brandLogoUrl = getBrandLogoUrlPath();

// ==================== AUTHENTICATION ====================
$loginError = '';
if (isset($_GET['logout'])) {
    $_SESSION['rs_wa_inbox_auth'] = false;
    session_destroy();
    header('Location: ./dashboard');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['inbox_password'])) {
    if (verifyAdminPassword((string)$_POST['inbox_password'])) {
        $_SESSION['rs_wa_inbox_auth'] = true;
        header('Location: ./dashboard');
        exit;
    } else {
        $loginError = 'Incorrect password. Please try again.';
    }
}

$isAuthenticated = !empty($_SESSION['rs_wa_inbox_auth']);

// ==================== JSON API ENDPOINTS ====================
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, max-age=0');
    $apiAction = $_GET['api'];

    if ($apiAction === 'bootstrap') {
        $cronPath = realpath(__DIR__ . '/wa-reminders.php') ?: (__DIR__ . '/wa-reminders.php');
        $pubBrand = [
            'app_name' => $brandCfg['app_name'],
            'business_name' => $brandCfg['business_name'],
            'website_url' => $brandCfg['website_url'],
            'instagram_url' => $brandCfg['instagram_url'],
            'linkedin_url' => $brandCfg['linkedin_url'],
            'facebook_url' => $brandCfg['facebook_url'],
            'youtube_url' => $brandCfg['youtube_url'],
        ];
        if ($isAuthenticated) {
            $pubBrand['sender_name'] = $brandCfg['sender_name'];
            $pubBrand['sender_email'] = $brandCfg['sender_email'];
            $pubBrand['google_script_url'] = $brandCfg['google_script_url'] ?: GOOGLE_SCRIPT_URL;
            $pubBrand['google_sheet_id'] = $brandCfg['google_sheet_id'] ?: GOOGLE_SPREADSHEET_ID;
            $pubBrand['calendar_email'] = $brandCfg['calendar_email'];
        }
        echo json_encode([
            'ok' => true,
            'authenticated' => $isAuthenticated,
            'logo_url' => $brandLogoUrl,
            'brand' => $pubBrand,
            'plan_state' => $isAuthenticated ? array_merge(getActiveSaasPlanState(), [
                'monthly_leads_used' => countCurrentMonthLeads(),
                'languages' => getSupportedBotLanguages(),
            ]) : null,
            'channel' => $isAuthenticated ? [
                'phone_number_id' => WA_PHONE_NUMBER_ID,
                'cron_path' => $cronPath,
                'verify_token' => WA_VERIFY_TOKEN,
                'reminder_template_name' => WA_REMINDER_TEMPLATE_NAME,
                'reminder_template_lang' => WA_REMINDER_TEMPLATE_LANG,
                'default_google_script_url' => GOOGLE_SCRIPT_URL,
                'default_google_sheet_id' => GOOGLE_SPREADSHEET_ID,
            ] : null,
        ]);
        exit;
    }

    if ($apiAction === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $pwd = (string)($input['password'] ?? ($_POST['inbox_password'] ?? ''));
        if (verifyAdminPassword($pwd)) {
            $_SESSION['rs_wa_inbox_auth'] = true;
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Incorrect password. Please try again.']);
        }
        exit;
    }

    if ($apiAction === 'logout') {
        $_SESSION['rs_wa_inbox_auth'] = false;
        session_destroy();
        echo json_encode(['ok' => true]);
        exit;
    }

    if (!$isAuthenticated) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }

    // --- 1. LIST CHATS (Lightweight Summary + Stats) ---
    if ($apiAction === 'chats') {
        $searchQ = strtolower(trim($_GET['q'] ?? ''));
        $wfFilter = trim($_GET['wf'] ?? '');
        $limit = 250;
        $files = glob(SESSIONS_DIR . '/[0-9]*.json') ?: [];

        usort($files, function ($a, $b) {
            return (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0);
        });

        $chats = [];
        $totalLeads = 0;
        $completedLeads = 0;

        foreach ($files as $file) {
            $data = json_decode(@file_get_contents($file), true);
            if (!is_array($data) || empty($data['profile']['phone'])) continue;

            $totalLeads++;
            if (($data['step'] ?? '') === 'completed') {
                $completedLeads++;
            }

            if ($searchQ === '' && $wfFilter === '' && count($chats) >= $limit) {
                continue;
            }

            $wfId = $data['workflow_id'] ?: 'wf_qualification';
            $wfName = $data['workflow_name'] ?: 'Reach Skyline Qualification Funnel';
            if ($wfFilter !== '' && $wfId !== $wfFilter) {
                continue;
            }

            $phone = (string)$data['profile']['phone'];
            $name = (string)($data['profile']['name'] ?: $phone);
            $rawBizType = (string)($data['profile']['businessType'] ?? '');
            if ($rawBizType === 'WhatsApp Funnel Lead') { $rawBizType = ''; }
            $bizName = (string)($data['profile']['businessName'] ?: ($rawBizType ?: ($data['qualification']['industry'] ?? '')));
            $designation = (string)($data['profile']['designation'] ?? '');

            if ($searchQ !== '') {
                $haystack = strtolower($name . ' ' . $bizName . ' ' . $designation . ' ' . $phone . ' ' . $wfName);
                if (strpos($haystack, $searchQ) === false) {
                    continue;
                }
            }

            if (count($chats) >= $limit) continue;

            $phoneKey = preg_replace('/\D/', '', $phone);
            $messages = is_array($data['messages'] ?? null) ? $data['messages'] : [];
            $lastMsg = !empty($messages) ? $messages[count($messages) - 1] : null;
            $lastUserAt = (int)($data['last_user_msg_at'] ?? ($data['updated_at'] ?? 0));
            $isAdLead = !empty($data['ad_source_id']);
            $adRefAt = (int)($data['ad_referral_at'] ?? $lastUserAt);
            $cswLeft = max(0, ($lastUserAt + 86400) - time());
            $adLeft = $isAdLead ? max(0, ($adRefAt + 259200) - time()) : 0;
            $windowSecondsLeft = max($cswLeft, $adLeft);
            $leadTag = deriveSessionLeadTag($data);
            if ($leadTag === 'booked' && ($data['step'] ?? '') !== 'completed') {
                $completedLeads++;
            }

            $qualPreview = [];
            if (!empty($data['qualification']) && is_array($data['qualification'])) {
                foreach ($data['qualification'] as $qk => $qv) {
                    if ($qk === 'appointment_booked_link_clicked') continue;
                    $qStr = is_array($qv) ? implode(', ', $qv) : trim((string)$qv);
                    if ($qStr !== '') {
                        $qualPreview[] = mb_strimwidth_safe($qStr, 36);
                    }
                    if (count($qualPreview) >= 3) break;
                }
            }

            $chats[] = [
                'phone_key' => $phoneKey,
                'phone' => $phone,
                'name' => $name,
                'businessName' => $bizName,
                'designation' => $designation,
                'workflow_id' => $wfId,
                'workflow_name' => $wfName,
                'step' => $data['step'] ?? 'start',
                'lead_tag' => $leadTag,
                'drip_stage' => max(0, (int)($data['drip_stage'] ?? 0)),
                'is_ad_lead' => $isAdLead,
                'revenue' => $data['qualification']['revenue_today'] ?? '',
                'ad_spend' => $data['qualification']['marketing_spend'] ?? '',
                'answers_preview' => implode(' • ', $qualPreview),
                'bot_paused' => !empty($data['bot_paused']),
                'updated_at' => (int)($data['updated_at'] ?? (@filemtime($file) ?: 0)),
                'window_seconds_left' => $windowSecondsLeft,
                'last_message' => $lastMsg ? mb_strimwidth_safe($lastMsg['text'], 90) : ('Step: ' . ($data['step'] ?? 'start')),
                'last_dir' => $lastMsg ? $lastMsg['dir'] : 'in',
                'message_count' => count($messages),
            ];
        }

        usort($chats, function ($a, $b) {
            return $b['updated_at'] <=> $a['updated_at'];
        });

        triggerRemindersThrottled('dashboard', 120);

        echo json_encode([
            'ok' => true,
            'total_leads' => $totalLeads,
            'completed_leads' => $completedLeads,
            'chats' => $chats,
            'usage' => getMonthlyUsage(),
            'server_time' => time(),
        ]);
        exit;
    }

    // --- 2. SINGLE CHAT DETAIL (On-Demand) ---
    if ($apiAction === 'chat') {
        $phoneKey = preg_replace('/\D/', '', $_GET['phone'] ?? '');
        $file = SESSIONS_DIR . '/' . $phoneKey . '.json';
        if (!$phoneKey || !file_exists($file)) {
            echo json_encode(['ok' => false, 'error' => 'Chat not found']);
            exit;
        }
        $data = json_decode(@file_get_contents($file), true);
        if (!is_array($data)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid session']);
            exit;
        }
        $lastUserAt = (int)($data['last_user_msg_at'] ?? ($data['updated_at'] ?? 0));
        $isAdLead = !empty($data['ad_source_id']);
        $adRefAt = (int)($data['ad_referral_at'] ?? $lastUserAt);
        $windowSecondsLeft = max(
            max(0, ($lastUserAt + 86400) - time()),
            $isAdLead ? max(0, ($adRefAt + 259200) - time()) : 0
        );

        echo json_encode([
            'ok' => true,
            'chat' => [
                'phone_key' => $phoneKey,
                'phone' => $data['profile']['phone'] ?? $phoneKey,
                'name' => ($data['profile']['name'] ?? '') ?: ($data['profile']['phone'] ?? $phoneKey),
                'businessName' => $data['profile']['businessName'] ?? '',
                'designation' => $data['profile']['designation'] ?? '',
                'workflow_id' => $data['workflow_id'] ?: 'wf_qualification',
                'workflow_name' => $data['workflow_name'] ?: 'Reach Skyline Qualification Funnel',
                'step' => $data['step'] ?? 'start',
                'lead_tag' => deriveSessionLeadTag($data),
                'drip_stage' => max(0, (int)($data['drip_stage'] ?? 0)),
                'is_ad_lead' => $isAdLead,
                'bot_paused' => !empty($data['bot_paused']),
                'updated_at' => (int)($data['updated_at'] ?? (@filemtime($file) ?: 0)),
                'window_seconds_left' => $windowSecondsLeft,
                'profile' => $data['profile'] ?? [],
                'qualification' => $data['qualification'] ?? [],
                'messages' => is_array($data['messages'] ?? null) ? $data['messages'] : [],
            ],
        ]);
        exit;
    }

    // --- 3. SEND MANUAL TEAM REPLY ---
    if ($apiAction === 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true);
        $phoneKey = preg_replace('/\D/', '', $body['phone_key'] ?? '');
        $text = trim($body['text'] ?? '');

        if (!$phoneKey || $text === '') {
            echo json_encode(['ok' => false, 'error' => 'Missing phone or message']);
            exit;
        }

        $file = SESSIONS_DIR . '/' . $phoneKey . '.json';
        if (!file_exists($file)) {
            echo json_encode(['ok' => false, 'error' => 'Session not found']);
            exit;
        }

        $session = json_decode(@file_get_contents($file), true);
        $toPhone = $session['profile']['phone'] ?? $phoneKey;
        $phoneNumberId = $session['phone_number_id'] ?? WA_PHONE_NUMBER_ID;

        $res = sendManualWhatsAppMessage($phoneNumberId, $toPhone, $text);
        if ($res['code'] >= 200 && $res['code'] < 300) {
            recordOutgoingUsage(isSessionWithinAd72hWindow($session) ? 'ad_free' : 'service', $phoneNumberId);
            if (!isset($session['messages']) || !is_array($session['messages'])) {
                $session['messages'] = [];
            }
            $session['messages'][] = [
                'dir' => 'out',
                'sender' => 'team',
                'text' => $text,
                'options' => [],
                'ts' => time(),
            ];
            $session['updated_at'] = time();
            @file_put_contents($file, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
            echo json_encode(['ok' => true]);
        } else {
            $errJson = json_decode($res['body'], true);
            $errMsg = $errJson['error']['message'] ?? ('Meta API Error ' . $res['code']);
            echo json_encode(['ok' => false, 'error' => $errMsg]);
        }
        exit;
    }

    // --- 4. TOGGLE BOT PAUSE ---
    if ($apiAction === 'toggle_bot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true);
        $phoneKey = preg_replace('/\D/', '', $body['phone_key'] ?? '');
        $paused = !empty($body['paused']);

        $file = SESSIONS_DIR . '/' . $phoneKey . '.json';
        if (!file_exists($file)) {
            echo json_encode(['ok' => false, 'error' => 'Session not found']);
            exit;
        }
        $session = json_decode(@file_get_contents($file), true);
        $session['bot_paused'] = $paused;
        @file_put_contents($file, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        echo json_encode(['ok' => true, 'bot_paused' => $paused]);
        exit;
    }

    // --- 5. LIST ALL WORKFLOWS + PER-WORKFLOW STATS ---
    if ($apiAction === 'workflows') {
        $workflows = loadWorkflows();
        $stats = [];
        $files = glob(SESSIONS_DIR . '/[0-9]*.json') ?: [];
        foreach ($files as $file) {
            $data = json_decode(@file_get_contents($file), true);
            if (!is_array($data) || empty($data['profile']['phone'])) continue;
            $wfId = $data['workflow_id'] ?: 'wf_qualification';
            if (!isset($stats[$wfId])) {
                $stats[$wfId] = ['leads' => 0, 'completed' => 0];
            }
            $stats[$wfId]['leads']++;
            if (($data['step'] ?? '') === 'completed') {
                $stats[$wfId]['completed']++;
            }
        }

        echo json_encode([
            'ok' => true,
            'wa_phone_display' => WA_PHONE_DISPLAY,
            'workflows' => $workflows,
            'stats' => $stats,
            'plan_state' => array_merge(getActiveSaasPlanState(), [
                'monthly_leads_used' => countCurrentMonthLeads(),
                'languages' => getSupportedBotLanguages(),
            ]),
        ]);
        exit;
    }

    // --- 5b. SUPER-ADMIN SAAS PLAN SWITCHER ---
    if ($apiAction === 'set_plan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $planId = strtolower(trim((string)($input['plan_id'] ?? 'pro')));
        $primLang = strtolower(trim((string)($input['primary_language'] ?? 'en')));
        $savedPlan = saveActiveSaasPlanState($planId, $primLang);
        $savedPlan['monthly_leads_used'] = countCurrentMonthLeads();
        $savedPlan['languages'] = getSupportedBotLanguages();
        echo json_encode(['ok' => true, 'plan_state' => $savedPlan]);
        exit;
    }

    // --- 6. SAVE WORKFLOW (Create or Update Live) ---
    if ($apiAction === 'save_workflow' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $wf = $input['workflow'] ?? null;
        if (!is_array($wf) || empty(trim((string)($wf['name'] ?? '')))) {
            echo json_encode(['ok' => false, 'error' => 'Workflow name is required']);
            exit;
        }

        $workflows = loadWorkflows();
        $wfId = trim((string)($wf['id'] ?? ''));
        if ($wfId === '') {
            $wfId = 'wf_' . time() . '_' . substr(md5($wf['name']), 0, 5);
        }

        $questionSteps = [];
        $closingStep = null;
        $usedCustomSaveKeys = [];
        $hasCalendarStep = false;
        $rawSteps = is_array($wf['steps'] ?? null) ? $wf['steps'] : [];

        foreach ($rawSteps as $idx => $s) {
            $sId = preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string)($s['id'] ?? '')));
            if ($sId === '') $sId = 'step_' . ($idx + 1) . '_' . substr(md5(uniqid('', true)), 0, 4);
            $sType = in_array($s['type'] ?? '', ['text', 'buttons', 'list', 'multi', 'calendar_slot', 'complete'], true)
                ? $s['type']
                : 'text';

            if ($sType === 'calendar_slot') {
                $hasCalendarStep = true;
            }

            $cleanOpts = [];
            if ($sType === 'buttons' || $sType === 'list' || $sType === 'multi') {
                foreach (($s['options'] ?? []) as $oIdx => $o) {
                    $oTitle = trim((string)($o['title'] ?? ''));
                    if ($oTitle === '') continue;
                    $oId = preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string)($o['id'] ?? '')));
                    if ($oId === '') $oId = $sId . '_opt_' . ($oIdx + 1);
                    $cleanOpts[] = [
                        'id' => $oId,
                        'title' => $oTitle,
                        'desc' => trim((string)($o['desc'] ?? '')),
                        'value' => trim((string)($o['value'] ?? $oTitle)) ?: $oTitle,
                        'reaction' => trim((string)($o['reaction'] ?? '')),
                        'next_step' => ($o['next_step'] ?? '') === $sId ? '' : trim((string)($o['next_step'] ?? '')),
                    ];
                }
            }

            $saveTo = trim((string)($s['save_to'] ?? ('qualification.' . $sId)));
            if ($sType === 'calendar_slot') {
                $saveTo = 'qualification.appointment_slot';
            } elseif ($sType !== 'complete' && strpos($saveTo, 'profile.') !== 0) {
                if ($saveTo === '' || isset($usedCustomSaveKeys[$saveTo])) {
                    $saveTo = 'qualification.' . $sId;
                }
                $usedCustomSaveKeys[$saveTo] = true;
            }

            $nextStep = trim((string)($s['next_step'] ?? ''));
            if ($nextStep === $sId) $nextStep = '';

            $normalized = [
                'id' => $sId,
                'title' => trim((string)($s['title'] ?? ($sType === 'complete' ? 'Closing Message' : ('Step ' . ($idx + 1))))),
                'type' => $sType,
                'save_to' => $saveTo,
                'min_length' => max(1, (int)($s['min_length'] ?? 2)),
                'message' => trim((string)($s['message'] ?? '')),
                'reaction' => trim((string)($s['reaction'] ?? '')),
                'button_label' => trim((string)($s['button_label'] ?? 'Choose Option')),
                'section_title' => trim((string)($s['section_title'] ?? 'Options')),
                'options' => $cleanOpts,
                'next_step' => $nextStep,
                'cta_label' => trim((string)($s['cta_label'] ?? '')),
                'cta_url' => trim((string)($s['cta_url'] ?? '')),
                'include_social' => !empty($s['include_social']),
            ];

            if ($sType === 'complete') {
                // Keep at most ONE Closing Message, always placed at the end of the flow
                if ($closingStep === null) {
                    $closingStep = $normalized;
                }
            } else {
                $questionSteps[] = $normalized;
            }
        }

        $cleanSteps = $questionSteps;
        if ($closingStep !== null) {
            $cleanSteps[] = $closingStep;
        }

        $isDefault = !empty($wf['is_default']);
        if ($isDefault) {
            foreach ($workflows as &$existing) {
                $existing['is_default'] = false;
            }
            unset($existing);
        }

        $cleanKeywords = array_values(array_filter(array_map('trim', $wf['keywords'] ?? [])));
        $cleanAdIds = array_values(array_filter(array_map('trim', $wf['ad_ids'] ?? [])));

        $planState = getActiveSaasPlanState();
        $planLimits = $planState['limits'];
        $wfLang = strtolower(trim((string)($wf['language'] ?? 'en'))) ?: 'en';

        $newRecord = normalizeWorkflowDripConfig([
            'id' => $wfId,
            'name' => trim((string)$wf['name']),
            'language' => $wfLang,
            'description' => trim((string)($wf['description'] ?? '')),
            'enabled' => !isset($wf['enabled']) || !empty($wf['enabled']),
            'is_default' => $isDefault,
            'reminder_enabled' => !empty($planLimits['meeting_reminders']) && $hasCalendarStep && !empty($wf['reminder_enabled']),
            'reminder_minutes' => max(5, min(10080, (int)($wf['reminder_minutes'] ?? 60))),
            'reminder_message' => trim((string)($wf['reminder_message'] ?? '')),
            'reminder_template_name' => !empty($planLimits['custom_reminder_template']) ? trim((string)($wf['reminder_template_name'] ?? '')) : WA_REMINDER_TEMPLATE_NAME,
            'reminder_template_lang' => !empty($planLimits['custom_reminder_template']) ? trim((string)($wf['reminder_template_lang'] ?? '')) : WA_REMINDER_TEMPLATE_LANG,
            'drip_enabled' => !empty($planLimits['drip_enabled']) && (!array_key_exists('drip_enabled', $wf) ? true : !empty($wf['drip_enabled'])),
            'drip_quiet_start' => isset($wf['drip_quiet_start']) ? (int)$wf['drip_quiet_start'] : 9,
            'drip_quiet_end' => isset($wf['drip_quiet_end']) ? (int)$wf['drip_quiet_end'] : 20,
            'drip_steps' => array_slice(is_array($wf['drip_steps'] ?? null) ? $wf['drip_steps'] : getDefaultDripSteps(), 0, max(1, (int)($planLimits['max_drip_touches'] ?: 4))),
            'keywords' => $cleanKeywords,
            'ad_ids' => $cleanAdIds,
            'created_at' => (int)($wf['created_at'] ?? time()),
            'updated_at' => time(),
            'steps' => $cleanSteps,
        ]);

        $planErr = validateWorkflowAgainstPlan($newRecord, $workflows, $planState);
        if ($planErr !== null) {
            echo json_encode(['ok' => false, 'plan_locked' => true, 'error' => $planErr]);
            exit;
        }

        $replaced = false;
        foreach ($workflows as $i => $existing) {
            if (($existing['id'] ?? '') === $wfId) {
                $workflows[$i] = $newRecord;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $workflows[] = $newRecord;
        }

        $hasDefault = false;
        foreach ($workflows as $item) {
            if (!empty($item['is_default'])) { $hasDefault = true; break; }
        }
        if (!$hasDefault && !empty($workflows)) {
            $workflows[0]['is_default'] = true;
        }

        saveWorkflows($workflows);

        // Automatically sync Google Sheet tab & exact question column headers!
        $qHeaders = ['Lead Status'];
        foreach ($cleanSteps as $st) {
            if (($st['type'] ?? '') === 'complete') continue;
            $t = trim((string)($st['title'] ?? ''));
            if ($t !== '' && !in_array($t, $qHeaders, true)) {
                $qHeaders[] = $t;
            }
        }
        $cleanTabName = preg_replace('/[:\\\\\\/\\?\\*\\[\\]]+/', ' ', $newRecord['name']);
        $cleanTabName = preg_replace('/\s+/', ' ', trim((string)$cleanTabName));
        if ($cleanTabName === '') $cleanTabName = 'Qualification Funnel';
        $sheetTab = 'WA - ' . mb_substr($cleanTabName, 0, 85, 'UTF-8');

        $chSchema = curl_init(getActiveGoogleScriptUrl());
        applyCurlSslCompat($chSchema);
        curl_setopt($chSchema, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($chSchema, CURLOPT_POST, true);
        curl_setopt($chSchema, CURLOPT_POSTFIELDS, json_encode([
            'action' => 'SYNC_WORKFLOW_SCHEMA',
            'spreadsheetId' => getActiveGoogleSpreadsheetId(),
            'workflowName' => $newRecord['name'],
            'sheetTab' => $sheetTab,
            'questionHeaders' => $qHeaders,
        ]));
        curl_setopt($chSchema, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($chSchema, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($chSchema, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($chSchema, CURLOPT_TIMEOUT, 6);
        curl_setopt($chSchema, CURLOPT_HTTPHEADER, ['Content-Type: text/plain;charset=utf-8']);
        @curl_exec($chSchema);
        curl_close($chSchema);

        echo json_encode(['ok' => true, 'workflow' => $newRecord, 'workflows' => $workflows]);
        exit;
    }

    // --- 7. TOGGLE ENABLED / SET DEFAULT ---
    if ($apiAction === 'toggle_workflow' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $wfId = $input['id'] ?? '';
        $mode = $input['mode'] ?? 'enabled';
        $workflows = loadWorkflows();
        $planState = getActiveSaasPlanState();

        if (($mode === 'set_default' || !empty($input['enabled']))) {
            $cand = findWorkflowById($workflows, $wfId);
            if ($cand) {
                $cand['enabled'] = true;
                $planErr = validateWorkflowAgainstPlan($cand, $workflows, $planState);
                if ($planErr !== null) {
                    echo json_encode(['ok' => false, 'plan_locked' => true, 'error' => $planErr]);
                    exit;
                }
            }
        }

        foreach ($workflows as &$wf) {
            if ($mode === 'set_default') {
                $wf['is_default'] = ($wf['id'] === $wfId);
                if ($wf['id'] === $wfId) $wf['enabled'] = true;
            } elseif ($wf['id'] === $wfId) {
                $wf['enabled'] = !empty($input['enabled']);
                $wf['updated_at'] = time();
            }
        }
        unset($wf);
        saveWorkflows($workflows);
        echo json_encode(['ok' => true, 'workflows' => $workflows]);
        exit;
    }

    // --- 8. DUPLICATE WORKFLOW ---
    if ($apiAction === 'duplicate_workflow' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $wfId = $input['id'] ?? '';
        $workflows = loadWorkflows();
        $planLimits = getActiveSaasPlanState()['limits'];
        if (count($workflows) >= (int)$planLimits['max_flows']) {
            echo json_encode(['ok' => false, 'plan_locked' => true, 'error' => "Plan Limit: {$planLimits['name']} Plan allows up to {$planLimits['max_flows']} chatbot flow(s). Upgrade plan to duplicate or create more flows."]);
            exit;
        }
        $source = findWorkflowById($workflows, $wfId);
        if (!$source) {
            echo json_encode(['ok' => false, 'error' => 'Workflow not found']);
            exit;
        }
        $copy = $source;
        $copy['id'] = 'wf_' . time() . '_' . rand(100, 999);
        $copy['name'] = $source['name'] . ' (Copy)';
        $copy['is_default'] = false;
        $copy['keywords'] = ['custom_trigger_' . rand(10, 99)];
        $copy['ad_ids'] = [];
        $copy['created_at'] = time();
        $copy['updated_at'] = time();
        $workflows[] = $copy;
        saveWorkflows($workflows);
        echo json_encode(['ok' => true, 'workflow' => $copy, 'workflows' => $workflows]);
        exit;
    }

    // --- 9. DELETE WORKFLOW ---
    if ($apiAction === 'delete_workflow' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $wfId = $input['id'] ?? '';
        $workflows = loadWorkflows();
        if (count($workflows) <= 1) {
            echo json_encode(['ok' => false, 'error' => 'Cannot delete the only remaining workflow']);
            exit;
        }
        $workflows = array_values(array_filter($workflows, function ($w) use ($wfId) {
            return ($w['id'] ?? '') !== $wfId;
        }));
        $hasDefault = false;
        foreach ($workflows as $w) {
            if (!empty($w['is_default'])) { $hasDefault = true; break; }
        }
        if (!$hasDefault && !empty($workflows)) {
            $workflows[0]['is_default'] = true;
        }
        saveWorkflows($workflows);
        echo json_encode(['ok' => true, 'workflows' => $workflows]);
        exit;
    }

    // --- 10. WHATSAPP ICE BREAKERS & AUTO-WELCOME ---
    if ($apiAction === 'get_ice_breakers') {
        $res = callGraphApiRaw(
            'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . WA_PHONE_NUMBER_ID . '?fields=conversational_automation',
            'GET'
        );
        echo json_encode(['ok' => $res['code'] >= 200 && $res['code'] < 300, 'data' => json_decode($res['body'], true)]);
        exit;
    }

    if ($apiAction === 'set_ice_breakers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $prompts = array_values(array_filter(array_map('trim', $input['prompts'] ?? [])));
        $prompts = array_slice($prompts, 0, 4);
        $enableWelcome = !empty($input['enable_welcome']);

        $payload = [
            'enable_welcome_message' => $enableWelcome,
            'prompts' => $prompts,
        ];
        $res = callGraphApiRaw(
            'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . WA_PHONE_NUMBER_ID . '/conversational_automation',
            'POST',
            $payload
        );
        $decoded = json_decode($res['body'], true);
        echo json_encode([
            'ok' => $res['code'] >= 200 && $res['code'] < 300,
            'data' => $decoded,
            'error' => $decoded['error']['message'] ?? '',
        ]);
        exit;
    }

    // --- 11. MONTHLY 1,000 LIMIT ALERT SETTINGS & TEST ---
    if ($apiAction === 'alert_settings') {
        echo json_encode([
            'ok' => true,
            'settings' => getAlertSettings(),
            'usage' => getMonthlyUsage(),
        ]);
        exit;
    }

    if ($apiAction === 'save_alert_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $saved = saveAlertSettings($input);
        echo json_encode(['ok' => true, 'settings' => $saved]);
        exit;
    }

    if ($apiAction === 'test_alert' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $saved = saveAlertSettings($input);
        $resMsg = sendTestAlertsNow(WA_PHONE_NUMBER_ID);
        echo json_encode(['ok' => true, 'result' => $resMsg, 'settings' => $saved]);
        exit;
    }

    // --- 11b. REMINDER QUEUE STATUS & MANUAL RUN ---
    if ($apiAction === 'reminders_status') {
        $res = processDueAppointmentReminders(['dry_run' => true, 'source' => 'status_check']);
        echo json_encode($res);
        exit;
    }

    if ($apiAction === 'run_reminders' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $forceId = trim((string)($input['booking_id'] ?? ''));
        $forceDripPhone = preg_replace('/\D/', '', (string)($input['drip_phone'] ?? ''));
        $res = processDueAppointmentReminders([
            'dry_run' => false,
            'force_booking_id' => $forceId,
            'force_drip_phone' => $forceDripPhone,
            'source' => ($forceId !== '' || $forceDripPhone !== '') ? 'manual_single' : 'manual_dashboard',
        ]);
        echo json_encode($res);
        exit;
    }

    // --- 11c. CLEAR ALL STORED CHATS & TEST BOOKINGS (PRESERVES WORKFLOWS & SETTINGS) ---
    if ($apiAction === 'clear_all_chats' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $resetUsage = !empty($input['reset_usage']);

        $deletedChats = 0;
        $chatFiles = glob(SESSIONS_DIR . '/[0-9]*.json') ?: [];
        foreach ($chatFiles as $cf) {
            if (@unlink($cf)) {
                $deletedChats++;
            }
        }

        foreach (['bookings.json', 'booked_slots.json', 'webhook_debug.log', 'reminder_cron_status.json'] as $metaFile) {
            $path = SESSIONS_DIR . '/' . $metaFile;
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        if ($resetUsage) {
            foreach ((glob(SESSIONS_DIR . '/usage_*.json') ?: []) as $uf) {
                @unlink($uf);
            }
        }

        echo json_encode([
            'ok' => true,
            'deleted_chats' => $deletedChats,
            'reset_usage' => $resetUsage,
        ]);
        exit;
    }

    // --- 12. ADMIN BRANDING, LOGO & PASSWORD MANAGEMENT ---
    if ($apiAction === 'admin_settings') {
        $b = getBrandSettings();
        $b['smtp_pass_set'] = !empty($b['smtp_pass']);
        unset($b['password_hash'], $b['smtp_pass']);
        echo json_encode([
            'ok' => true,
            'brand' => $b,
            'logo_url' => getBrandLogoUrlPath(),
            'alerts' => getAlertSettings(),
        ]);
        exit;
    }

    if ($apiAction === 'save_branding' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $planLimits = getActiveSaasPlanState()['limits'];
        $patch = [];
        foreach ([
            'app_name', 'business_name', 'sender_name', 'sender_email',
            'website_url', 'instagram_url', 'linkedin_url', 'facebook_url', 'youtube_url',
            'google_script_url', 'google_sheet_id', 'calendar_email',
            'smtp_host', 'smtp_user',
        ] as $fieldKey) {
            if (isset($_POST[$fieldKey])) {
                if (empty($planLimits['whitelabel_full']) && in_array($fieldKey, ['app_name', 'sender_name', 'sender_email'], true)) {
                    continue;
                }
                if (empty($planLimits['custom_smtp']) && in_array($fieldKey, ['smtp_host', 'smtp_user'], true)) {
                    continue;
                }
                if (empty($planLimits['multi_calendar_host']) && $fieldKey === 'calendar_email') {
                    continue;
                }
                $patch[$fieldKey] = trim((string)$_POST[$fieldKey]);
            }
        }
        if (!empty($planLimits['custom_smtp'])) {
            if (isset($_POST['smtp_port'])) $patch['smtp_port'] = (int)$_POST['smtp_port'];
            if (isset($_POST['smtp_pass']) && trim((string)$_POST['smtp_pass']) !== '') {
                $patch['smtp_pass'] = (string)$_POST['smtp_pass'];
            }
        }

        if (!empty($_POST['reset_logo']) && !empty($planLimits['whitelabel_logo'])) {
            $curBrand = getBrandSettings();
            if (!empty($curBrand['logo_file']) && file_exists(SESSIONS_DIR . '/' . $curBrand['logo_file'])) {
                @unlink(SESSIONS_DIR . '/' . $curBrand['logo_file']);
            }
            $patch['logo_file'] = '';
        } elseif (!empty($_FILES['logo']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if (empty($planLimits['whitelabel_logo'])) {
                echo json_encode(['ok' => false, 'plan_locked' => true, 'error' => 'Plan Limit: Custom Logo upload requires Medium or Pro Plan.']);
                exit;
            }
            $tmp = $_FILES['logo']['tmp_name'];
            $size = (int)($_FILES['logo']['size'] ?? 0);
            $ext = strtolower(pathinfo((string)($_FILES['logo']['name'] ?? ''), PATHINFO_EXTENSION));
            if ($size > 2 * 1024 * 1024) {
                echo json_encode(['ok' => false, 'error' => 'Logo file must be under 2 MB']);
                exit;
            }
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true)) {
                echo json_encode(['ok' => false, 'error' => 'Only PNG, JPG, WEBP, or SVG logos allowed']);
                exit;
            }
            $curBrand = getBrandSettings();
            if (!empty($curBrand['logo_file']) && file_exists(SESSIONS_DIR . '/' . $curBrand['logo_file'])) {
                @unlink(SESSIONS_DIR . '/' . $curBrand['logo_file']);
            }
            $destName = 'brand_logo_' . time() . '.' . $ext;
            if (@move_uploaded_file($tmp, SESSIONS_DIR . '/' . $destName)) {
                $patch['logo_file'] = $destName;
            }
        }

        $saved = saveBrandSettings($patch);
        $saved['smtp_pass_set'] = !empty($saved['smtp_pass']);
        unset($saved['password_hash'], $saved['smtp_pass']);
        echo json_encode(['ok' => true, 'brand' => $saved, 'logo_url' => getBrandLogoUrlPath()]);
        exit;
    }

    if ($apiAction === 'apps_script_code') {
        $gsCandidates = [
            __DIR__ . '/google-apps-script-multi-tab.gs',
            dirname(__DIR__) . '/google-apps-script-multi-tab.gs',
        ];
        $code = '';
        foreach ($gsCandidates as $cand) {
            if (file_exists($cand)) {
                $code = (string)@file_get_contents($cand);
                if ($code !== '') break;
            }
        }
        echo json_encode(['ok' => $code !== '', 'code' => $code]);
        exit;
    }

    if ($apiAction === 'test_google_script' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $scriptUrl = trim((string)($input['google_script_url'] ?? ''));
        $sheetIdRaw = trim((string)($input['google_sheet_id'] ?? ''));
        $calEmail = trim((string)($input['calendar_email'] ?? ''));
        if ($scriptUrl === '' || strpos($scriptUrl, 'script.google.com/macros/s/') === false) {
            echo json_encode(['ok' => false, 'error' => 'Paste a valid Google Apps Script Web App URL (ending in /exec)']);
            exit;
        }
        $cleanSheetId = extractGoogleSpreadsheetId($sheetIdRaw) ?: GOOGLE_SPREADSHEET_ID;
        saveBrandSettings([
            'google_script_url' => $scriptUrl,
            'google_sheet_id' => $cleanSheetId,
            'calendar_email' => $calEmail,
        ]);
        $pingUrl = $scriptUrl . (strpos($scriptUrl, '?') === false ? '?' : '&') . 'action=PING_STATUS'
            . '&spreadsheetId=' . rawurlencode($cleanSheetId)
            . ($calEmail !== '' ? ('&calendarId=' . rawurlencode($calEmail)) : '');
        $ch = curl_init($pingUrl);
        applyCurlSslCompat($ch);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cErr = curl_error($ch);
        curl_close($ch);

        $parsed = $res ? json_decode($res, true) : null;
        if ($code >= 200 && $code < 300 && is_array($parsed) && !empty($parsed['ok'])) {
            echo json_encode(['ok' => true, 'info' => $parsed]);
        } else {
            echo json_encode([
                'ok' => false,
                'error' => $parsed['error'] ?? ($cErr ?: ('HTTP ' . $code . ' — make sure Who has access is set to "Anyone"')),
            ]);
        }
        exit;
    }

    if ($apiAction === 'change_password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $curPwd = (string)($input['current_password'] ?? '');
        $newPwd = (string)($input['new_password'] ?? '');
        $confPwd = (string)($input['confirm_password'] ?? '');

        if (!verifyAdminPassword($curPwd)) {
            echo json_encode(['ok' => false, 'error' => 'Current password is incorrect']);
            exit;
        }
        if (strlen($newPwd) < 6) {
            echo json_encode(['ok' => false, 'error' => 'New password must be at least 6 characters']);
            exit;
        }
        if ($newPwd !== $confPwd) {
            echo json_encode(['ok' => false, 'error' => 'New password and confirm password do not match']);
            exit;
        }

        saveBrandSettings(['password_hash' => password_hash($newPwd, PASSWORD_DEFAULT)]);
        echo json_encode(['ok' => true, 'message' => 'Login password updated successfully!']);
        exit;
    }

    if ($apiAction === 'sync_all_chats_to_sheet' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        @set_time_limit(180);
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        if (!empty($input['google_sheet_id'])) {
            saveBrandSettings(['google_sheet_id' => (string)$input['google_sheet_id']]);
        }
        if (!empty($input['google_script_url']) && strpos((string)$input['google_script_url'], 'script.google.com/macros/s/') !== false) {
            saveBrandSettings(['google_script_url' => (string)$input['google_script_url']]);
        }

        $workflows = loadWorkflows();
        $files = glob(SESSIONS_DIR . '/[0-9]*.json') ?: [];
        // Sort oldest -> newest so rows append in clean chronological order
        usort($files, function ($a, $b) {
            return (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0);
        });

        $synced = 0;
        $failed = 0;
        foreach ($files as $f) {
            $s = json_decode(@file_get_contents($f), true);
            if (!is_array($s) || empty($s['profile']['phone'])) continue;
            if (empty($s['session_id'])) {
                $phoneDigits = preg_replace('/\D/', '', (string)$s['profile']['phone']);
                $s['session_id'] = 'wa_' . $phoneDigits . '_' . ((int)($s['updated_at'] ?? (@filemtime($f) ?: time())));
            }

            $wf = findWorkflowById($workflows, $s['workflow_id'] ?? '') ?: ($workflows[0] ?? getDefaultQualificationWorkflow());
            $tag = deriveSessionLeadTag($s);
            $step = (string)($s['step'] ?? 'start');

            if ($tag === 'booked') {
                $stage = 'BOOKED';
                $lastStep = "WhatsApp [{$wf['name']}]: Booked (" . ($s['qualification']['appointment_slot'] ?? 'Slot Confirmed') . ")";
            } elseif ($tag === 'completed' || $step === 'completed') {
                $stage = 'COMPLETED';
                $lastStep = "WhatsApp [{$wf['name']}]: Completed";
            } elseif ($tag === 'call_requested') {
                $stage = 'CALL_REQUESTED';
                $lastStep = "WhatsApp [{$wf['name']}]: Call / Human Reply Requested";
            } elseif ($tag === 'not_interested' || $step === 'closed_optout') {
                $stage = 'CLOSED_NOT_INTERESTED';
                $lastStep = "WhatsApp [{$wf['name']}]: Closed (Not Interested)";
            } elseif ($tag === 'cold') {
                $stage = 'COLD_NO_REPLY';
                $lastStep = "WhatsApp [{$wf['name']}]: Drop-off at {$step} (Cold)";
            } elseif ($step !== 'start') {
                $hasAnyAnswer = !empty($s['qualification']) || (($s['profile']['businessType'] ?? '') !== '' && ($s['profile']['businessType'] ?? '') !== 'WhatsApp Funnel Lead');
                $stage = $hasAnyAnswer ? ('CHAT_STEP_' . strtoupper($step)) : 'WA_STARTED';
                $lastStep = "WhatsApp [{$wf['name']}]: At step {$step}";
            } else {
                $stage = 'WA_STARTED';
                $lastStep = "WhatsApp [{$wf['name']}]: Started";
            }

            $origTs = (int)($s['last_user_msg_at'] ?? ($s['updated_at'] ?? (@filemtime($f) ?: time())));
            $ok = syncSessionLeadStageToSheet($s, $stage, $lastStep, $wf, $origTs);
            if ($ok) $synced++; else $failed++;
        }

        echo json_encode([
            'ok' => true,
            'total' => count($files),
            'synced' => $synced,
            'failed' => $failed,
            'sheet_id' => getActiveGoogleSpreadsheetId(),
        ]);
        exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown API action']);
    exit;
}

function mb_strimwidth_safe($str, $maxLen = 90) {
    $clean = trim(preg_replace('/\s+/', ' ', (string)$str));
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return mb_strlen($clean, 'UTF-8') > $maxLen
            ? mb_substr($clean, 0, $maxLen - 1, 'UTF-8') . '…'
            : $clean;
    }
    return strlen($clean) > $maxLen ? substr($clean, 0, $maxLen - 1) . '…' : $clean;
}

function sendManualWhatsAppMessage($phoneNumberId, $to, $text) {
    return callGraphApiRaw(
        'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages',
        'POST',
        [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => true, 'body' => $text],
        ]
    );
}

function callGraphApiRaw($url, $method = 'GET', $body = null) {
    $ch = curl_init($url);
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    $headers = ['Authorization: Bearer ' . WA_ACCESS_TOKEN];
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $httpCode, 'body' => $response];
}
header('Location: ./dashboard/', true, 302);
exit;
?>
