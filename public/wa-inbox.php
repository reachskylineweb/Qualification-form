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
    if (!$isAuthenticated) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }

    $apiAction = $_GET['api'];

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
        ]);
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

        $newRecord = normalizeWorkflowDripConfig([
            'id' => $wfId,
            'name' => trim((string)$wf['name']),
            'description' => trim((string)($wf['description'] ?? '')),
            'enabled' => !isset($wf['enabled']) || !empty($wf['enabled']),
            'is_default' => $isDefault,
            'reminder_enabled' => $hasCalendarStep && !empty($wf['reminder_enabled']),
            'reminder_minutes' => max(5, min(10080, (int)($wf['reminder_minutes'] ?? 60))),
            'reminder_message' => trim((string)($wf['reminder_message'] ?? '')),
            'reminder_template_name' => trim((string)($wf['reminder_template_name'] ?? '')),
            'reminder_template_lang' => trim((string)($wf['reminder_template_lang'] ?? '')),
            'drip_enabled' => !array_key_exists('drip_enabled', $wf) ? true : !empty($wf['drip_enabled']),
            'drip_quiet_start' => isset($wf['drip_quiet_start']) ? (int)$wf['drip_quiet_start'] : 9,
            'drip_quiet_end' => isset($wf['drip_quiet_end']) ? (int)$wf['drip_quiet_end'] : 20,
            'drip_steps' => is_array($wf['drip_steps'] ?? null) ? $wf['drip_steps'] : getDefaultDripSteps(),
            'keywords' => $cleanKeywords,
            'ad_ids' => $cleanAdIds,
            'created_at' => (int)($wf['created_at'] ?? time()),
            'updated_at' => time(),
            'steps' => $cleanSteps,
        ]);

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
        $patch = [];
        foreach ([
            'app_name', 'business_name', 'sender_name', 'sender_email',
            'website_url', 'instagram_url', 'linkedin_url', 'facebook_url', 'youtube_url',
            'google_script_url', 'calendar_email',
            'smtp_host', 'smtp_user',
        ] as $fieldKey) {
            if (isset($_POST[$fieldKey])) {
                $patch[$fieldKey] = trim((string)$_POST[$fieldKey]);
            }
        }
        if (isset($_POST['smtp_port'])) $patch['smtp_port'] = (int)$_POST['smtp_port'];
        if (isset($_POST['smtp_pass']) && trim((string)$_POST['smtp_pass']) !== '') {
            $patch['smtp_pass'] = (string)$_POST['smtp_pass'];
        }

        if (!empty($_POST['reset_logo'])) {
            $curBrand = getBrandSettings();
            if (!empty($curBrand['logo_file']) && file_exists(SESSIONS_DIR . '/' . $curBrand['logo_file'])) {
                @unlink(SESSIONS_DIR . '/' . $curBrand['logo_file']);
            }
            $patch['logo_file'] = '';
        } elseif (!empty($_FILES['logo']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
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
        $calEmail = trim((string)($input['calendar_email'] ?? ''));
        if ($scriptUrl === '' || strpos($scriptUrl, 'script.google.com/macros/s/') === false) {
            echo json_encode(['ok' => false, 'error' => 'Paste a valid Google Apps Script Web App URL (ending in /exec)']);
            exit;
        }
        saveBrandSettings([
            'google_script_url' => $scriptUrl,
            'calendar_email' => $calEmail,
        ]);
        $pingUrl = $scriptUrl . (strpos($scriptUrl, '?') === false ? '?' : '&') . 'action=PING_STATUS'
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
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/png" href="<?= htmlspecialchars($brandLogoUrl) ?>" />
  <title><?= htmlspecialchars($brandCfg['app_name']) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg: #f8fafc;
      --surface: #ffffff;
      --surface-2: #f1f5f9;
      --border: #e2e8f0;
      --border-strong: #cbd5e1;
      --text: #0f172a;
      --muted: #64748b;
      --muted-light: #94a3b8;
      --primary: #059669;
      --primary-hover: #047857;
      --primary-soft: #ecfdf5;
      --primary-border: #a7f3d0;
      --gold: #d39c12;
      --gold-soft: #fef9e7;
      --amber: #d97706;
      --amber-soft: #fffbeb;
      --danger: #e11d48;
      --danger-soft: #fff1f2;
      --shadow-sm: 0 1px 2px rgba(15, 23, 42, 0.05);
      --shadow-md: 0 4px 12px rgba(15, 23, 42, 0.06);
    }

    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      height: 100dvh;
      overflow: hidden;
      display: flex;
      flex-direction: column;
      -webkit-font-smoothing: antialiased;
    }
    button, input, select, textarea { font-family: inherit; }

    /* Clean Login Screen */
    .login-wrap {
      height: 100dvh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 16px;
      background: linear-gradient(135deg, #f8fafc 0%, #ecfdf5 100%);
    }
    .login-card {
      width: 100%;
      max-width: 390px;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 32px 28px;
      text-align: center;
      box-shadow: 0 20px 45px -15px rgba(15, 23, 42, 0.12);
    }
    .login-logo-box {
      width: 56px; height: 56px; border-radius: 14px; background: #0f172a;
      display: inline-flex; align-items: center; justify-content: center; margin-bottom: 14px;
    }
    .login-logo-box img { height: 34px; }
    .login-card h1 { font-size: 20px; font-weight: 700; color: var(--text); margin-bottom: 6px; }
    .login-card p { font-size: 13px; color: var(--muted); margin-bottom: 22px; line-height: 1.5; }
    .login-card input {
      width: 100%; padding: 11px 42px 11px 14px; border-radius: 10px; background: var(--surface);
      border: 1px solid var(--border-strong); color: var(--text); font-size: 14px; margin-bottom: 0; outline: none;
    }
    .login-card input:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(5, 150, 105, 0.12); }
    .login-card button[type="submit"] {
      width: 100%; padding: 11px; border: none; border-radius: 10px; background: var(--primary);
      color: #fff; font-weight: 600; font-size: 14px; cursor: pointer; transition: 0.15s;
    }
    .login-card button[type="submit"]:hover { background: var(--primary-hover); }
    .pwd-field-wrap { position: relative; width: 100%; }
    .login-card .pwd-field-wrap { margin-bottom: 12px; }
    .pwd-field-wrap input { padding-right: 42px !important; }
    .pwd-eye-btn {
      position: absolute; top: 50%; right: 10px; transform: translateY(-50%);
      width: 28px; height: 28px; border: none; background: transparent;
      color: var(--muted); border-radius: 6px; padding: 0;
      display: inline-flex; align-items: center; justify-content: center;
      cursor: pointer; transition: color 0.15s, background 0.15s;
    }
    .pwd-eye-btn:hover { color: var(--text); background: var(--surface-2); }
    .err { color: var(--danger); font-size: 12.5px; margin-bottom: 10px; font-weight: 500; }

    /* AskEva-Style App Shell & Clean White Sidebar */
    .studio-shell { display: flex; width: 100%; height: 100dvh; overflow: hidden; }
    .app-sidebar {
      position: relative; width: 244px; flex-shrink: 0; background: var(--surface); border-right: 1px solid var(--border);
      display: flex; flex-direction: column; height: 100dvh; transition: width 0.2s ease, transform 0.2s ease, border-color 0.2s ease; z-index: 40;
    }
    .app-sidebar.collapsed { width: 0; min-width: 0; border-right-color: transparent; }
    .app-sidebar.collapsed > *:not(.sb-line-toggle) { opacity: 0; visibility: hidden; pointer-events: none; overflow: hidden; }
    .sb-line-toggle {
      position: absolute; top: 50%; right: -13px; transform: translateY(-50%);
      width: 26px; height: 42px; border-radius: 999px;
      background: var(--surface); border: 1px solid var(--border-strong); color: var(--muted);
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.10);
      display: inline-flex; align-items: center; justify-content: center; cursor: pointer; z-index: 45;
      transition: all 0.18s ease;
    }
    .sb-line-toggle:hover { color: var(--primary); border-color: var(--primary); background: var(--primary-soft); }
    .sb-line-toggle svg { transition: transform 0.2s ease; }
    .app-sidebar.collapsed .sb-line-toggle {
      right: -24px; border-left: none; border-radius: 0 10px 10px 0; background: var(--surface);
    }
    .app-sidebar.collapsed .sb-line-toggle svg { transform: rotate(180deg); }

    .sb-brand {
      height: 62px; padding: 0 14px; border-bottom: 1px solid var(--border);
      display: flex; align-items: center; justify-content: space-between; gap: 8px;
    }
    .sb-brand-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .sb-logo-pill {
      width: 34px; height: 34px; border-radius: 9px; background: #0f172a;
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .sb-logo-pill img { height: 22px; width: 22px; object-fit: contain; }
    .sb-title { font-size: 14px; font-weight: 700; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .sb-live { font-size: 11px; color: var(--primary); font-weight: 600; white-space: nowrap; display: flex; align-items: center; gap: 5px; }
    .sb-dot { width: 7px; height: 7px; border-radius: 50%; background: #10b981; display: inline-block; }

    .sb-nav { flex: 1; overflow-y: auto; padding: 12px 10px; display: flex; flex-direction: column; gap: 3px; }
    .sb-group-label {
      font-size: 10.5px; font-weight: 700; color: var(--muted-light); letter-spacing: 0.6px; text-transform: uppercase;
      padding: 12px 10px 5px;
    }
    .sb-group-label:first-child { padding-top: 2px; }
    .sb-item {
      width: 100%; background: transparent; border: none; color: #475569;
      border-radius: 9px; padding: 9px 11px; font-size: 13.5px; font-weight: 500; cursor: pointer;
      display: flex; align-items: center; justify-content: space-between; gap: 8px; transition: 0.14s; text-align: left;
    }
    .sb-item-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .sb-icon { width: 18px; height: 18px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; color: #64748b; }
    .sb-item:hover { background: var(--surface-2); color: var(--text); }
    .sb-item:hover .sb-icon { color: var(--text); }
    .sb-item.active {
      background: var(--primary-soft); color: var(--primary); font-weight: 600;
    }
    .sb-item.active .sb-icon { color: var(--primary); }
    .tab-pill {
      display: inline-block; background: #e2e8f0; color: #334155;
      border-radius: 999px; padding: 1px 7px; font-size: 11px; font-weight: 600;
    }
    .sb-item.active .tab-pill { background: var(--primary); color: #fff; }

    .sb-footer { padding: 10px; border-top: 1px solid var(--border); }
    .logout-btn {
      font-size: 12.5px; color: #475569; text-decoration: none; border: 1px solid var(--border); background: var(--bg);
      padding: 8px 11px; border-radius: 9px; display: flex; align-items: center; justify-content: center; gap: 7px; font-weight: 600;
    }
    .logout-btn:hover { color: var(--danger); border-color: #fecdd3; background: var(--danger-soft); }

    .studio-main { flex: 1; min-width: 0; height: 100dvh; display: flex; flex-direction: column; overflow: hidden; background: var(--bg); }
    .mobile-topbar {
      display: none; height: 54px; flex-shrink: 0; background: var(--surface); border-bottom: 1px solid var(--border);
      padding: 0 14px; align-items: center; justify-content: space-between;
    }
    .sb-backdrop { display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.45); z-index: 35; }
    .sb-backdrop.open { display: block; }

    .view-panel { flex: 1; min-height: 0; display: none; }
    .view-panel.active { display: flex; }

    /* Common SaaS Buttons & Cards */
    .studio-scroll { width: 100%; height: 100%; overflow-y: auto; padding: 24px 28px; }
    .studio-container { max-width: 1180px; margin: 0 auto; }
    .page-header { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-bottom: 22px; flex-wrap: wrap; }
    .page-title { font-size: 21px; font-weight: 700; color: var(--text); letter-spacing: -0.3px; }
    .page-sub { font-size: 13px; color: var(--muted); margin-top: 3px; }

    .btn-primary {
      background: var(--primary); color: #fff; border: none; border-radius: 9px; padding: 9px 15px;
      font-weight: 600; font-size: 13px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;
      box-shadow: var(--shadow-sm); transition: 0.15s; text-decoration: none;
    }
    .btn-primary:hover { background: var(--primary-hover); }
    .btn-outline {
      background: var(--surface); color: #334155; border: 1px solid var(--border-strong); border-radius: 9px;
      padding: 8px 13px; font-weight: 600; font-size: 12.5px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;
      transition: 0.15s; text-decoration: none;
    }
    .btn-outline:hover { background: var(--bg); border-color: #94a3b8; color: var(--text); }
    .btn-outline.paused { background: var(--amber-soft); border-color: #fcd34d; color: #b45309; }
    .btn-danger {
      background: var(--danger-soft); color: var(--danger); border: 1px solid #fecdd3; border-radius: 9px;
      padding: 7px 12px; font-weight: 600; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px;
    }
    .btn-danger:hover { background: #ffe4e6; }

    .card-box {
      background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
      padding: 18px 20px; margin-bottom: 16px; box-shadow: var(--shadow-sm);
    }

    /* Dashboard Metrics */
    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 20px; }
    .kpi-card {
      background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
      padding: 16px 18px; box-shadow: var(--shadow-sm); display: flex; align-items: flex-start; justify-content: space-between; gap: 12px;
    }
    .kpi-label { font-size: 12px; font-weight: 600; color: var(--muted); }
    .kpi-val { font-size: 28px; font-weight: 700; color: var(--text); margin-top: 6px; line-height: 1.1; letter-spacing: -0.5px; }
    .kpi-hint { font-size: 11.5px; color: var(--muted); margin-top: 6px; }
    .kpi-icon-box {
      width: 40px; height: 40px; border-radius: 11px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .dash-split { display: grid; grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr); gap: 16px; align-items: start; }

    /* Badges & Avatars */
    .avatar-circle {
      width: 34px; height: 34px; border-radius: 50%; background: var(--primary-soft); color: var(--primary);
      border: 1px solid var(--primary-border); font-weight: 700; font-size: 12.5px;
      display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .badge-row { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; }
    .badge { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; display: inline-flex; align-items: center; gap: 4px; }
    .badge-done { background: #ecfdf5; color: #059669; border: 1px solid #a7f3d0; }
    .badge-call { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
    .badge-prog { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
    .badge-paused { background: #fff1f2; color: #e11d48; border: 1px solid #fecdd3; }
    .badge-cold { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
    .badge-wf { background: var(--surface-2); color: #475569; border: 1px solid var(--border); font-weight: 500; }

    /* CRM Tables */
    .crm-table-wrap { background: var(--surface); border: 1px solid var(--border); border-radius: 14px; overflow: hidden; box-shadow: var(--shadow-sm); }
    .crm-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .crm-table th { text-align: left; padding: 11px 14px; background: #f8fafc; color: var(--muted); font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid var(--border); }
    .crm-table td { padding: 11px 14px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .crm-table tr:last-child td { border-bottom: none; }
    .crm-table tr:hover td { background: #f8fafc; }

    /* === TEAM INBOX (Light Clean WhatsApp CRM) === */
    .inbox-app { display: flex; width: 100%; height: 100%; }
    .sidebar {
      width: 340px; min-width: 295px; background: var(--surface); border-right: 1px solid var(--border);
      display: flex; flex-direction: column; height: 100%;
    }
    .search-box { padding: 12px; border-bottom: 1px solid var(--border); display: flex; flex-direction: column; gap: 8px; }
    .search-box input, .search-box select {
      width: 100%; padding: 8px 11px; border-radius: 8px; border: 1px solid var(--border-strong);
      background: var(--bg); color: var(--text); font-size: 12.5px; outline: none;
    }
    .search-box input:focus, .search-box select:focus { border-color: var(--primary); background: #fff; }
    .filter-pills { display: flex; flex-wrap: wrap; gap: 5px; }
    .filter-pill {
      padding: 5px 8px; border-radius: 7px; border: 1px solid var(--border); background: var(--bg);
      color: var(--muted); font-size: 11px; font-weight: 600; cursor: pointer; white-space: nowrap;
    }
    .filter-pill.active { background: var(--primary-soft); color: var(--primary); border-color: var(--primary-border); }

    .chat-list { flex: 1; overflow-y: auto; }
    .chat-item { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; cursor: pointer; transition: 0.12s; display: flex; gap: 10px; align-items: flex-start; }
    .chat-item:hover { background: #f8fafc; }
    .chat-item.active { background: var(--primary-soft); border-left: 3px solid var(--primary); }
    .chat-item-body { flex: 1; min-width: 0; }
    .chat-item-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2px; gap: 6px; }
    .chat-name { font-weight: 600; font-size: 13.5px; color: var(--text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .chat-time { font-size: 10.5px; color: var(--muted-light); flex-shrink: 0; }
    .chat-sub { font-size: 11.5px; color: var(--primary); font-weight: 500; margin-bottom: 3px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .chat-preview { font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

    .main { flex: 1; display: flex; flex-direction: column; background: #efeae2; height: 100%; min-width: 0; }
    .empty-state { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; color: var(--muted); gap: 10px; padding: 24px; text-align: center; background: var(--bg); }
    .main-header { padding: 11px 16px; background: var(--surface); border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .header-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .back-btn { display: none; background: var(--bg); color: var(--text); border: 1px solid var(--border-strong); border-radius: 8px; padding: 6px 10px; font-size: 12.5px; font-weight: 600; cursor: pointer; }
    .header-actions { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; }

    .summary-drawer { display: none; background: #f8fafc; border-bottom: 1px solid var(--border); padding: 12px 16px; font-size: 12px; max-height: 220px; overflow-y: auto; }
    .summary-drawer.open { display: block; }
    .summary-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(175px, 1fr)); gap: 8px; }
    .summary-cell { background: #fff; border: 1px solid var(--border); border-radius: 8px; padding: 7px 10px; }
    .summary-label { font-size: 10px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.4px; font-weight: 600; }
    .summary-val { font-size: 12.5px; color: var(--text); font-weight: 600; margin-top: 2px; word-break: break-word; }

    .messages {
      flex: 1; overflow-y: auto; padding: 18px; display: flex; flex-direction: column; gap: 10px;
      background-color: #f0f2f5;
      background-image: radial-gradient(rgba(15, 23, 42, 0.05) 1px, transparent 0);
      background-size: 20px 20px;
    }
    .msg-row { display: flex; flex-direction: column; max-width: 76%; }
    .msg-row.in { align-self: flex-start; }
    .msg-row.out { align-self: flex-end; }
    .msg-bubble { padding: 10px 13px; border-radius: 12px; font-size: 13.5px; line-height: 1.5; white-space: pre-wrap; word-break: break-word; box-shadow: 0 1px 2px rgba(15,23,42,0.06); }
    .msg-row.in .msg-bubble { background: #ffffff; border: 1px solid #e2e8f0; color: var(--text); border-top-left-radius: 3px; }
    .msg-row.out.bot .msg-bubble { background: #fef9e7; border: 1px solid #fde68a; color: #1e293b; border-top-right-radius: 3px; }
    .msg-row.out.team .msg-bubble { background: #d9fdd3; border: 1px solid #bbf7d0; color: #0f172a; border-top-right-radius: 3px; }
    .msg-meta { font-size: 10.5px; color: var(--muted); margin-top: 3px; padding: 0 4px; }
    .msg-row.out .msg-meta { text-align: right; }
    .msg-options { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 8px; }
    .msg-opt-chip { font-size: 11px; font-weight: 500; padding: 3px 9px; border-radius: 999px; background: #fff; border: 1px solid #cbd5e1; color: #334155; }

    .composer-wrap { background: var(--surface); border-top: 1px solid var(--border); padding: 10px 16px; }
    .window-bar { font-size: 11.5px; margin-bottom: 8px; display: flex; align-items: center; justify-content: space-between; color: var(--muted); }
    .window-open { color: var(--primary); font-weight: 600; }
    .window-closed { color: var(--amber); font-weight: 600; }
    .composer { display: flex; gap: 8px; }
    .composer input {
      flex: 1; padding: 10px 14px; border-radius: 10px; background: var(--bg);
      border: 1px solid var(--border-strong); color: var(--text); font-size: 13.5px; outline: none;
    }
    .composer input:focus { border-color: var(--primary); background: #fff; }
    .composer button { padding: 10px 18px; border-radius: 10px; border: none; background: var(--primary); color: #fff; font-weight: 600; font-size: 13.5px; cursor: pointer; }
    .composer button:disabled { opacity: 0.45; cursor: not-allowed; }
    .send-status { font-size: 11.5px; color: var(--danger); margin-top: 5px; }

    /* === CHATBOT FLOWS & GOOGLE FORMS FLOW BUILDER === */
    .wf-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(335px, 1fr)); gap: 14px; }
    .wf-card { background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 18px; display: flex; flex-direction: column; gap: 12px; box-shadow: var(--shadow-sm); }
    .wf-card-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .wf-name { font-size: 15.5px; font-weight: 700; color: var(--text); }
    .wf-desc { font-size: 12.5px; color: var(--muted); margin-top: 3px; line-height: 1.4; }
    .wf-meta-row { display: flex; flex-wrap: wrap; gap: 6px; }
    .wf-link-box { background: var(--bg); border: 1px solid var(--border); border-radius: 9px; padding: 7px 10px; display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 12px; color: #334155; }
    .wf-link-box span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .wf-actions { display: flex; flex-wrap: wrap; gap: 7px; padding-top: 8px; border-top: 1px solid #f1f5f9; }

    .editor-top {
      position: sticky; top: 0; z-index: 20; background: var(--surface); border: 1px solid var(--border);
      border-radius: 12px; padding: 11px 16px; margin-bottom: 16px; display: flex; align-items: center;
      justify-content: space-between; gap: 10px; flex-wrap: wrap; box-shadow: var(--shadow-sm);
    }
    .editor-split { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 18px; align-items: start; }
    .gf-header-card { background: var(--surface); border: 1px solid var(--border); border-top: 6px solid var(--primary); border-radius: 14px; padding: 18px 20px; margin-bottom: 14px; box-shadow: var(--shadow-sm); }
    .gf-title-input { width: 100%; background: transparent; border: none; border-bottom: 1px solid var(--border); color: var(--text); font-size: 19px; font-weight: 700; padding: 6px 0; outline: none; margin-bottom: 8px; }
    .gf-title-input:focus { border-bottom-color: var(--primary); }
    .gf-desc-input { width: 100%; background: transparent; border: none; border-bottom: 1px solid #f1f5f9; color: var(--muted); font-size: 13px; padding: 5px 0; outline: none; margin-bottom: 12px; }
    .gf-desc-input:focus { border-bottom-color: var(--primary); }

    .gf-card { background: var(--surface); border: 1px solid var(--border); border-left: 4px solid #cbd5e1; border-radius: 14px; padding: 16px 18px; margin-bottom: 12px; box-shadow: var(--shadow-sm); transition: 0.15s; }
    .gf-card.gf-active { border-color: var(--primary-border); border-left-color: var(--primary); box-shadow: var(--shadow-md); }
    .gf-top-row { display: grid; grid-template-columns: minmax(0, 1fr) 230px; gap: 12px; align-items: start; margin-bottom: 10px; }
    .gf-q-badge { display: inline-flex; align-items: center; gap: 8px; margin-bottom: 8px; }
    .gf-q-badge span.pill { background: var(--primary-soft); color: var(--primary); border: 1px solid var(--primary-border); padding: 2px 9px; border-radius: 999px; font-weight: 700; font-size: 11px; }
    .gf-short-title { background: var(--bg); border: 1px solid var(--border); color: var(--text); border-radius: 7px; padding: 4px 10px; font-size: 12px; font-weight: 600; outline: none; min-width: 160px; }
    .gf-short-title:focus { border-color: var(--primary); background: #fff; }
    .gf-opt-row { display: flex; align-items: center; gap: 9px; margin-top: 7px; }
    .gf-opt-bullet { width: 20px; text-align: center; color: var(--primary); font-size: 13px; font-weight: 700; flex-shrink: 0; }
    .gf-opt-input { flex: 1; background: transparent; border: none; border-bottom: 1px solid var(--border); color: var(--text); font-size: 13.5px; padding: 6px 4px; outline: none; }
    .gf-opt-input:focus { border-bottom-color: var(--primary); background: var(--bg); }
    .gf-opt-remove { background: transparent; border: none; color: var(--muted-light); font-size: 16px; cursor: pointer; padding: 4px 7px; border-radius: 6px; }
    .gf-opt-remove:hover { color: var(--danger); background: var(--danger-soft); }
    .gf-add-opt { background: transparent; border: none; color: var(--primary); font-size: 12.5px; font-weight: 600; cursor: pointer; padding: 7px 2px; display: inline-flex; align-items: center; gap: 6px; margin-top: 4px; }
    .gf-add-opt:hover { text-decoration: underline; }
    .gf-text-preview { border: 1px dashed var(--border-strong); border-radius: 9px; padding: 10px 12px; color: var(--muted); font-size: 12.5px; margin-top: 8px; background: var(--bg); }
    .gf-footer { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 14px; padding-top: 10px; border-top: 1px solid #f1f5f9; flex-wrap: wrap; }
    .gf-adv-box { margin-top: 10px; padding: 12px; border-radius: 10px; background: var(--bg); border: 1px solid var(--border); }
    .gf-add-bar { display: flex; justify-content: center; gap: 9px; padding: 10px 0 28px; flex-wrap: wrap; }

    /* Realistic Light WhatsApp Phone Preview */
    .wa-phone-mock { position: sticky; top: 76px; background: var(--surface); border: 1px solid var(--border-strong); border-radius: 22px; overflow: hidden; box-shadow: var(--shadow-md); }
    .wa-phone-head { background: #075e54; padding: 11px 14px; display: flex; align-items: center; gap: 10px; }
    .wa-phone-head img { width: 32px; height: 32px; border-radius: 50%; object-fit: contain; background: #000; padding: 3px; }
    .wa-phone-body { padding: 12px; min-height: 360px; max-height: 480px; overflow-y: auto; background: #efeae2; display: flex; flex-direction: column; gap: 8px; }
    .wa-prev-bubble { background: #ffffff; color: #111b21; padding: 9px 11px; border-radius: 10px; border-top-left-radius: 2px; font-size: 12.5px; line-height: 1.45; white-space: pre-wrap; max-width: 92%; box-shadow: 0 1px 1px rgba(0,0,0,0.08); }
    .wa-prev-btn { margin-top: 3px; background: #ffffff; color: #027eb5; text-align: center; padding: 8px 10px; border-radius: 8px; font-size: 12px; font-weight: 600; box-shadow: 0 1px 1px rgba(0,0,0,0.08); }
    .wa-prev-list-btn { margin-top: 3px; background: #ffffff; color: #008069; text-align: center; padding: 8px 10px; border-radius: 8px; font-size: 12.5px; font-weight: 600; box-shadow: 0 1px 1px rgba(0,0,0,0.08); }
    .wa-prev-sheet { margin-top: 5px; background: #ffffff; border-radius: 10px; padding: 6px 10px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); }
    .wa-prev-sheet-row { padding: 6px 2px; border-bottom: 1px solid #f1f5f9; font-size: 12px; color: #1e293b; display: flex; justify-content: space-between; }
    .wa-prev-sheet-row:last-child { border-bottom: none; }

    .form-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 12px; }
    .field-label { display: block; font-size: 11.5px; color: var(--muted); margin-bottom: 5px; font-weight: 600; }
    .field-input, .field-textarea, .field-select {
      width: 100%; background: var(--bg); border: 1px solid var(--border-strong); color: var(--text);
      border-radius: 8px; padding: 8px 11px; font-size: 13px; outline: none;
    }
    .field-input:focus, .field-textarea:focus, .field-select:focus { border-color: var(--primary); background: #fff; }
    .field-textarea { min-height: 70px; resize: vertical; line-height: 1.45; background: #fff; }
    .var-chips { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 7px; }
    .var-chip { font-size: 11px; font-weight: 600; background: var(--bg); color: #334155; border: 1px solid var(--border); border-radius: 6px; padding: 3px 8px; cursor: pointer; }
    .var-chip:hover { border-color: var(--primary); color: var(--primary); }

    .toast { position: fixed; bottom: 18px; right: 18px; z-index: 99; background: #0f172a; color: #fff; padding: 10px 16px; border-radius: 10px; font-size: 13px; font-weight: 600; box-shadow: 0 10px 25px rgba(15,23,42,0.2); display: none; }

    .gf-adv-opt-row { display: grid; grid-template-columns: 130px 1fr 180px; gap: 8px; margin-top: 6px; align-items: center; }
    .contacts-toolbar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }

    @media (max-width: 1050px) {
      .dash-split, .editor-split { grid-template-columns: 1fr; }
      .wa-phone-mock { position: static; margin-top: 10px; }
    }
    @media (max-width: 768px) {
      .mobile-topbar { display: flex; }
      .app-sidebar { position: fixed; top: 0; left: 0; bottom: 0; transform: translateX(-100%); width: 260px !important; border-right: 1px solid var(--border) !important; }
      .app-sidebar.mobile-open { transform: translateX(0); }
      .app-sidebar.collapsed > *:not(.sb-line-toggle) { opacity: 1 !important; visibility: visible !important; pointer-events: auto !important; }
      .sb-line-toggle { display: none !important; }
      .sidebar { width: 100%; min-width: 0; }
      .main { display: none; width: 100%; }
      .inbox-app.chat-open .sidebar { display: none; }
      .inbox-app.chat-open .main { display: flex; }
      .back-btn { display: inline-flex; }
      .msg-row { max-width: 88%; }
      .studio-scroll { padding: 14px 14px 28px; }
      .page-header { flex-direction: column; align-items: stretch; gap: 10px; margin-bottom: 16px; }
      .page-title { font-size: 19px; }
      .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
      .kpi-card { padding: 12px 13px; border-radius: 12px; gap: 8px; }
      .kpi-val { font-size: 22px; }
      .kpi-icon-box { width: 34px; height: 34px; border-radius: 9px; }
      .card-box { padding: 14px 15px; border-radius: 12px; margin-bottom: 12px; }
      .wf-grid { grid-template-columns: minmax(0, 1fr); gap: 12px; }
      .wf-card { padding: 14px 15px; }
      .contacts-toolbar { width: 100%; }
      .contacts-toolbar select, .contacts-toolbar input { width: 100% !important; min-width: 0 !important; }
      .main-header { padding: 10px 12px; gap: 8px; }
      .header-actions { width: 100%; justify-content: flex-start; }
      .header-actions .btn-outline { padding: 6px 10px; font-size: 12px; }
      .messages { padding: 12px; }
      .composer-wrap { padding: 10px 12px; }
      .composer input { font-size: 15px; padding: 9px 12px; }
      .composer button { padding: 9px 14px; }
      .window-bar { flex-wrap: wrap; gap: 4px; }
      .editor-top { padding: 10px 12px; }
      .gf-header-card, .gf-card { padding: 14px; border-radius: 12px; }
      .gf-top-row { grid-template-columns: 1fr; }
      .gf-q-badge { flex-wrap: wrap; width: 100%; }
      .gf-short-title { min-width: 0; flex: 1; }
      .gf-adv-opt-row { grid-template-columns: 1fr; }
      .gf-add-bar { gap: 7px; padding-bottom: 22px; }
      .gf-add-bar button { flex: 1 1 calc(50% - 5px); justify-content: center; padding: 8px 10px; font-size: 12px; }
      .form-grid-2 { grid-template-columns: 1fr; }
      .toast { left: 14px; right: 14px; bottom: 14px; text-align: center; }
    }
  </style>
</head>
<body>
<?php if (!$isAuthenticated): ?>
  <div class="login-wrap">
    <form method="POST" class="login-card">
      <div class="login-logo-box"><img src="<?= htmlspecialchars($brandLogoUrl) ?>" alt="<?= htmlspecialchars($brandCfg['app_name']) ?>" /></div>
      <h1><?= htmlspecialchars($brandCfg['app_name']) ?></h1>
      <p>Sign in to manage bookings, live WhatsApp chats &amp; automation flows.</p>
      <?php if ($loginError): ?>
        <div class="err"><?= htmlspecialchars($loginError) ?></div>
      <?php endif; ?>
      <div class="pwd-field-wrap">
        <input type="password" id="loginPwdInput" name="inbox_password" placeholder="Enter Studio Password" autofocus required />
        <button type="button" class="pwd-eye-btn" onclick="togglePwdEye(this)" aria-label="Show password" title="Show password">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>
      <button type="submit">Sign In to Dashboard</button>
      <div style="margin-top:14px;">
        <a href="./pricing" style="font-size:12.5px;color:var(--primary);font-weight:600;text-decoration:none;">View SaaS Pricing &amp; Plans →</a>
      </div>
    </form>
  </div>
  <script>
    function togglePwdEye(btn) {
      const inp = btn.parentElement.querySelector('input');
      if (!inp) return;
      const show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.setAttribute('title', show ? 'Hide password' : 'Show password');
      btn.innerHTML = show
        ? '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>'
        : '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    }
  </script>
<?php else: ?>
  <div class="sb-backdrop" id="sbBackdrop" onclick="closeMobileSidebar()"></div>
  <div class="studio-shell">
    <!-- CLEAN ASKEVA-STYLE LEFT SIDEBAR -->
    <aside class="app-sidebar" id="appSidebar">
      <button type="button" class="sb-line-toggle" id="sbLineToggleBtn" title="Hide Sidebar" onclick="toggleSidebarCollapse()">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M15 18l-6-6 6-6"/></svg>
      </button>
      <div class="sb-brand">
        <div class="sb-brand-left">
          <div class="sb-logo-pill"><img id="sidebarBrandLogo" src="<?= htmlspecialchars($brandLogoUrl) ?>" alt="<?= htmlspecialchars($brandCfg['app_name']) ?>" /></div>
          <div class="sb-hide">
            <div class="sb-title" id="sidebarBrandName"><?= htmlspecialchars($brandCfg['app_name']) ?></div>
            <div class="sb-live"><span class="sb-dot"></span> +91 79044 49342</div>
          </div>
        </div>
      </div>

      <nav class="sb-nav">
        <div class="sb-group-label sb-hide">Workspace</div>

        <button type="button" class="sb-item active" data-tab="dashboard" onclick="switchTab('dashboard')">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg></span>
            <span class="sb-hide">Dashboard</span>
          </span>
        </button>

        <button type="button" class="sb-item" data-tab="inbox" onclick="switchTab('inbox')">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
            <span class="sb-hide">Chat Inbox</span>
          </span>
          <span class="tab-pill sb-hide" id="navLeadsCount">0</span>
        </button>

        <button type="button" class="sb-item" data-tab="contacts" onclick="switchTab('contacts')">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
            <span class="sb-hide">Contacts</span>
          </span>
        </button>

        <div class="sb-group-label sb-hide">Automation</div>

        <button type="button" class="sb-item" data-tab="workflows" onclick="switchTab('workflows')">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></span>
            <span class="sb-hide">Chatbot Flows</span>
          </span>
          <span class="tab-pill sb-hide" id="navWfCount">0</span>
        </button>

        <button type="button" class="sb-item" data-tab="editor" id="navEditorTab" style="display:none;" onclick="switchTab('editor')">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 1 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg></span>
            <span class="sb-hide">Flow Builder</span>
          </span>
        </button>

        <div class="sb-group-label sb-hide">Administration</div>

        <button type="button" class="sb-item" data-tab="admin" onclick="switchTab('admin')">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></span>
            <span class="sb-hide">Admin Settings</span>
          </span>
        </button>

        <a href="./pricing" target="_blank" class="sb-item" style="text-decoration:none;">
          <span class="sb-item-left">
            <span class="sb-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></span>
            <span class="sb-hide">Pricing Page ↗</span>
          </span>
        </a>
      </nav>

      <div class="sb-footer">
        <a href="?logout=1" class="logout-btn">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
          <span class="sb-hide">Sign Out</span>
        </a>
      </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="studio-main">
      <div class="mobile-topbar">
        <button type="button" class="btn-outline" style="padding:6px 10px;" onclick="openMobileSidebar()">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
          Menu
        </button>
        <span style="font-weight:700;font-size:14px;color:var(--text);" id="mobileViewTitle">Dashboard</span>
        <span class="badge badge-done"><span class="sb-dot"></span> Live</span>
      </div>

      <!-- TAB 0: DASHBOARD (DEFAULT HOME) -->
      <div class="view-panel active" id="panel-dashboard">
        <div class="studio-scroll">
          <div class="studio-container">
            <div class="page-header">
              <div>
                <h1 class="page-title">Dashboard</h1>
                <p class="page-sub">WhatsApp Lead Funnel Overview &amp; Live Activity for <strong>+91 79044 49342</strong></p>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="btn-outline" onclick="switchTab('inbox')">Open Chat Inbox</button>
                <button type="button" class="btn-primary" onclick="createNewWorkflow()">+ New Chatbot Flow</button>
              </div>
            </div>

            <div id="dashUsageAlertBanner" style="display:none;padding:12px 16px;border-radius:10px;margin-bottom:16px;font-size:13px;font-weight:500;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;"></div>

            <div class="card-box" id="dashUsageCard" style="margin-bottom:16px;padding:14px 18px;">
              <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:8px;">
                <div>
                  <span style="font-size:13px;font-weight:700;color:var(--text);">Monthly Free Quota (Meta Cloud API)</span>
                  <span id="dashUsageMonth" style="font-size:11.5px;color:var(--muted);margin-left:6px;"></span>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                  <span class="badge badge-done" id="dashAdFreeBadge">Ad 72h Free: 0</span>
                  <span class="badge badge-wf" id="dashTplBadge">Templates: 0</span>
                  <button type="button" class="btn-outline" style="padding:3px 9px;font-size:11px;" onclick="switchTab('admin')">Alert Settings</button>
                </div>
              </div>
              <div style="display:flex;justify-content:space-between;align-items:baseline;font-size:12.5px;margin-bottom:6px;">
                <span><strong id="dashUsageCount" style="font-size:15px;">0</strong> / 1,000 Free Service Replies Used</span>
                <span id="dashUsagePct" style="font-weight:700;color:var(--primary);">0% (1,000 left)</span>
              </div>
              <div style="width:100%;height:8px;background:#e2e8f0;border-radius:999px;overflow:hidden;">
                <div id="dashUsageBar" style="width:0%;height:100%;background:var(--primary);border-radius:999px;transition:width 0.3s ease;"></div>
              </div>
            </div>

            <div class="kpi-grid">
              <div class="kpi-card">
                <div>
                  <div class="kpi-label">Total WhatsApp Leads</div>
                  <div class="kpi-val" id="dashTotalLeads">0</div>
                  <div class="kpi-hint">Unique numbers messaged</div>
                </div>
                <div class="kpi-icon-box" style="background:#ecfdf5;color:#059669;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </div>
              </div>

              <div class="kpi-card">
                <div>
                  <div class="kpi-label">Completed Flows</div>
                  <div class="kpi-val" id="dashCompleted">0</div>
                  <div class="kpi-hint" id="dashRateText">0% completion rate</div>
                </div>
                <div class="kpi-icon-box" style="background:#eff6ff;color:#2563eb;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                </div>
              </div>

              <div class="kpi-card">
                <div>
                  <div class="kpi-label">In Progress / Mid-Flow</div>
                  <div class="kpi-val" id="dashInProgress">0</div>
                  <div class="kpi-hint">Currently answering or paused</div>
                </div>
                <div class="kpi-icon-box" style="background:#fffbeb;color:#d97706;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </div>
              </div>

              <div class="kpi-card">
                <div>
                  <div class="kpi-label">Active Chatbot Flows</div>
                  <div class="kpi-val" id="dashActiveWf">0</div>
                  <div class="kpi-hint">Live on +91 79044 49342</div>
                </div>
                <div class="kpi-icon-box" style="background:#fef9e7;color:#d39c12;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                </div>
              </div>
            </div>

            <div class="dash-split">
              <!-- Left: Recent Leads Table -->
              <div class="card-box" style="padding:0;overflow:hidden;">
                <div style="padding:14px 18px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;">
                  <h3 style="font-size:14.5px;font-weight:700;">Recent Conversations</h3>
                  <button type="button" class="btn-outline" style="padding:5px 10px;font-size:12px;" onclick="switchTab('inbox')">View All</button>
                </div>
                <div id="dashRecentList" style="overflow-x:auto;"></div>
              </div>

              <!-- Right: Active Flows + System Status -->
              <div>
                <div class="card-box">
                  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                    <h3 style="font-size:14.5px;font-weight:700;">Active Workflows</h3>
                    <button type="button" class="btn-outline" style="padding:4px 9px;font-size:11.5px;" onclick="switchTab('workflows')">Manage</button>
                  </div>
                  <div id="dashWorkflowSummary" style="display:flex;flex-direction:column;gap:10px;"></div>
                </div>

                <div class="card-box">
                  <h3 style="font-size:14px;font-weight:700;margin-bottom:10px;">Connection Status</h3>
                  <div style="display:flex;flex-direction:column;gap:8px;font-size:12.5px;">
                    <div style="display:flex;justify-content:space-between;">
                      <span style="color:var(--muted);">WhatsApp Business API</span>
                      <span style="color:var(--primary);font-weight:600;">● Connected (+91 79044 49342)</span>
                    </div>
                    <div style="display:flex;justify-content:space-between;">
                      <span style="color:var(--muted);">Webhook Bot</span>
                      <span style="color:var(--primary);font-weight:600;">● Active (24x7)</span>
                    </div>
                    <div style="display:flex;justify-content:space-between;">
                      <span style="color:var(--muted);">Google Sheets Sync</span>
                      <span style="color:var(--primary);font-weight:600;">● Real-Time Sync On</span>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- TAB 1: TEAM INBOX -->
      <div class="view-panel" id="panel-inbox">
        <div class="inbox-app" id="appRoot">
          <aside class="sidebar">
            <div class="search-box">
              <input type="text" id="searchInput" placeholder="Search name, company, or phone..." />
              <div class="filter-pills">
                <button type="button" class="filter-pill active" id="inboxPillAll" data-status="all" onclick="setInboxStatusFilter('all')">All</button>
                <button type="button" class="filter-pill" id="inboxPillBooked" data-status="booked" onclick="setInboxStatusFilter('booked')">Booked</button>
                <button type="button" class="filter-pill" id="inboxPillCall" data-status="call_requested" onclick="setInboxStatusFilter('call_requested')">Call Req</button>
                <button type="button" class="filter-pill" id="inboxPillOpen" data-status="open" onclick="setInboxStatusFilter('open')">Open</button>
                <button type="button" class="filter-pill" id="inboxPillOptout" data-status="not_interested" onclick="setInboxStatusFilter('not_interested')">Closed</button>
                <button type="button" class="filter-pill" id="inboxPillCold" data-status="cold" onclick="setInboxStatusFilter('cold')">Cold</button>
              </div>
              <select id="wfFilterSelect">
                <option value="">All Workflows</option>
              </select>
            </div>
            <div class="chat-list" id="chatList"></div>
          </aside>

          <section class="main">
            <div class="empty-state" id="emptyState">
              <div class="login-logo-box" style="width:48px;height:48px;border-radius:12px;margin-bottom:4px;"><img id="emptyInboxLogo" src="<?= htmlspecialchars($brandLogoUrl) ?>" alt="<?= htmlspecialchars($brandCfg['app_name']) ?>" style="height:28px;" /></div>
              <h2 style="color:var(--text);font-size:17px;">Select a Conversation</h2>
              <p style="max-width:340px;font-size:13px;">Choose any customer on the left to inspect their WhatsApp bot answers, pause automation, or send a manual reply.</p>
            </div>

            <div id="activeChatWrap" style="display:none; flex-direction:column; height:100%;">
              <div class="main-header">
                <div class="header-left">
                  <button type="button" class="back-btn" id="backBtn">← Back</button>
                  <div class="avatar-circle" id="activeAvatar">RS</div>
                  <div style="min-width:0;">
                    <div style="font-weight:700;font-size:14.5px;color:var(--text);" id="activeName"></div>
                    <div style="font-size:12px;color:var(--muted);" id="activeSub"></div>
                  </div>
                </div>
                <div class="header-actions">
                  <a href="#" class="btn-outline" id="callBtn">Call</a>
                  <button type="button" class="btn-outline" id="toggleSummaryBtn">Lead Details</button>
                  <button type="button" class="btn-outline" id="toggleBotBtn">Bot Active</button>
                </div>
              </div>

              <div class="summary-drawer" id="summaryDrawer"></div>
              <div class="messages" id="messagesList"></div>

              <div class="composer-wrap">
                <div class="window-bar">
                  <span id="windowStatus"></span>
                  <span style="font-size:11px;color:var(--muted-light);">Auto-syncing every 4s</span>
                </div>
                <form class="composer" id="replyForm">
                  <input type="text" id="replyInput" placeholder="Type a manual WhatsApp reply..." autocomplete="off" />
                  <button type="submit" id="sendBtn">Send</button>
                </form>
                <div class="send-status" id="sendStatus"></div>
              </div>
            </div>
          </section>
        </div>
      </div>

      <!-- TAB 2: CONTACTS CRM -->
      <div class="view-panel" id="panel-contacts">
        <div class="studio-scroll">
          <div class="studio-container">
            <div class="page-header">
              <div>
                <h1 class="page-title">Contacts &amp; Leads</h1>
                <p class="page-sub">Filter by workflow &amp; completion status, inspect answers, or jump into live WhatsApp chat.</p>
              </div>
              <div class="contacts-toolbar">
                <select id="contactsWfSelect" class="field-select" style="width:auto;min-width:190px;background:#fff;" onchange="renderContactsTable()">
                  <option value="">All Workflows</option>
                </select>
                <input type="text" id="contactsSearchInput" class="field-input" style="width:220px;background:#fff;" placeholder="Search name, industry, phone..." oninput="renderContactsTable()" />
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;" id="contactsStatusPills">
              <button type="button" class="filter-pill active" id="cPillAll" data-cstatus="all" onclick="setContactsStatusFilter('all')">All</button>
              <button type="button" class="filter-pill" id="cPillBooked" data-cstatus="booked" onclick="setContactsStatusFilter('booked')">Booked / Done</button>
              <button type="button" class="filter-pill" id="cPillCall" data-cstatus="call_requested" onclick="setContactsStatusFilter('call_requested')">Call Requested</button>
              <button type="button" class="filter-pill" id="cPillOpen" data-cstatus="open" onclick="setContactsStatusFilter('open')">Open (In Drip)</button>
              <button type="button" class="filter-pill" id="cPillOptout" data-cstatus="not_interested" onclick="setContactsStatusFilter('not_interested')">Not Interested</button>
              <button type="button" class="filter-pill" id="cPillCold" data-cstatus="cold" onclick="setContactsStatusFilter('cold')">Cold (No Reply)</button>
            </div>
            <div class="crm-table-wrap" style="overflow-x:auto;" id="contactsTableWrap"></div>
          </div>
        </div>
      </div>

      <!-- TAB 3: CHATBOT FLOWS -->
      <div class="view-panel" id="panel-workflows">
        <div class="studio-scroll">
          <div class="studio-container">
            <div class="page-header">
              <div>
                <h1 class="page-title">Chatbot Flows</h1>
                <p class="page-sub">Create separate WhatsApp flows for different ads or campaigns — edit questions live without code.</p>
              </div>
              <button type="button" class="btn-primary" onclick="createNewWorkflow()">+ Create New Flow</button>
            </div>
            <div class="wf-grid" id="workflowsGrid"></div>
          </div>
        </div>
      </div>

      <!-- TAB 4: SAAS WHATSAPP VISUAL FLOW BUILDER -->
      <div class="view-panel" id="panel-editor">
        <div class="studio-scroll">
          <div class="studio-container">
            <div class="editor-top">
              <div style="display:flex;align-items:center;gap:10px;">
                <button type="button" class="btn-outline" onclick="switchTab('workflows')">← Back to Flows</button>
                <div>
                  <div style="font-weight:700;font-size:15px;" id="editorHeading">Flow Builder</div>
                  <div style="font-size:11.5px;color:var(--muted);">Visual WhatsApp Chatbot Builder — publishes live immediately</div>
                </div>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="btn-outline" onclick="addEditorStep('buttons')">+ Add Step</button>
                <button type="button" class="btn-primary" id="saveWfBtn" onclick="saveCurrentWorkflow()">Save &amp; Publish Live</button>
              </div>
            </div>

            <div class="editor-split">
              <div>
                <div class="gf-header-card">
                  <input type="text" id="wfNameInput" class="gf-title-input" placeholder="Untitled WhatsApp Flow" oninput="syncMetaAndPreview()" />
                  <input type="text" id="wfDescInput" class="gf-desc-input" placeholder="Internal description (for your team)" />

                  <div class="form-grid-2" style="margin-top:8px;">
                    <div>
                      <label class="field-label">Trigger Keywords (Customer message that starts this flow)</label>
                      <input type="text" id="wfKeywordsInput" class="field-input" style="background:#fff;" placeholder="e.g. hi, book, demo" oninput="updateLiveTriggerLinkPreview()" />
                    </div>
                    <div>
                      <label class="field-label">Direct WhatsApp Share Link</label>
                      <div class="wf-link-box">
                        <span id="editorLiveLinkPreview">https://wa.me/917904449342?text=Hi</span>
                        <button type="button" class="btn-outline" style="padding:3px 9px;font-size:11.5px;" onclick="copyText(document.getElementById('editorLiveLinkPreview').textContent)">Copy</button>
                      </div>
                    </div>
                  </div>

                  <div id="wfReminderCardWrap" style="margin-top:12px;padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:#f8fafc;">
                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                      <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:var(--text);cursor:pointer;">
                        <input type="checkbox" id="wfReminderEnabled" onchange="toggleWfReminderUI()" />
                        <span>Send Automated WhatsApp Meeting Reminder</span>
                      </label>
                      <div id="wfReminderMinsWrap" style="display:none;align-items:center;gap:6px;flex-wrap:wrap;">
                        <span style="font-size:12px;color:var(--muted);">Remind before:</span>
                        <input type="number" id="wfReminderMins" class="field-input" min="5" max="10080" value="60" style="width:76px;padding:5px 8px;background:#fff;text-align:center;" />
                        <span style="font-size:12px;color:var(--muted);">mins</span>
                        <button type="button" class="var-chip" onclick="setReminderPreset(30)">30m</button>
                        <button type="button" class="var-chip" onclick="setReminderPreset(60)">1h</button>
                        <button type="button" class="var-chip" onclick="setReminderPreset(120)">2h</button>
                        <button type="button" class="var-chip" onclick="setReminderPreset(1440)">1 day</button>
                        <button type="button" class="btn-outline" style="padding:4px 9px;font-size:11.5px;background:#fff;" onclick="toggleReminderMsgPanel()">Customize Message ▾</button>
                      </div>
                      <span id="wfReminderOffHint" style="font-size:11.5px;color:var(--muted);">Add a Calendar Slot step to enable reminders</span>
                    </div>
                    <div id="wfReminderMsgBox" style="display:none;margin-top:10px;padding-top:10px;border-top:1px solid var(--border);">
                      <label class="field-label">Pre-Call WhatsApp Reminder Message (Sent inside open 24h / 72h free window)</label>
                      <textarea id="wfReminderMsgInput" class="field-textarea" style="min-height:84px;font-size:12.5px;background:#fff;" placeholder="Type your custom meeting reminder..."></textarea>
                      <div class="var-chips" style="margin-bottom:8px;">
                        <button type="button" class="var-chip" onclick="insertReminderVar('{first_name}')">+ Name</button>
                        <button type="button" class="var-chip" onclick="insertReminderVar('{brand}')">+ Brand</button>
                        <button type="button" class="var-chip" onclick="insertReminderVar('{slot_date}')">+ Date</button>
                        <button type="button" class="var-chip" onclick="insertReminderVar('{slot_time}')">+ Time</button>
                        <button type="button" class="var-chip" onclick="insertReminderVar('{meet_link}')">+ Google Meet Link</button>
                      </div>
                      <div class="form-grid-2" style="margin-top:8px;">
                        <div>
                          <label class="field-label">Meta Utility Template Name (Used ONLY if slot is &gt;24h / &gt;72h later)</label>
                          <input type="text" id="wfReminderTplName" class="field-input" style="background:#fff;font-size:12px;" placeholder="e.g. appointment_reminder" />
                        </div>
                        <div>
                          <label class="field-label">Template Language Code</label>
                          <input type="text" id="wfReminderTplLang" class="field-input" style="background:#fff;font-size:12px;" placeholder="e.g. en" />
                        </div>
                      </div>
                    </div>
                  </div>

                  <div id="wfDripCardWrap" style="margin-top:10px;padding:10px 12px;border:1px solid #a7f3d0;border-radius:10px;background:#ecfdf5;">
                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                      <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#065f46;cursor:pointer;">
                        <input type="checkbox" id="wfDripEnabled" checked onchange="toggleWfDripUI()" />
                        <span>Auto Follow-Up Drop-Off Leads (₹0 Free Window)</span>
                      </label>
                      <button type="button" class="btn-outline" style="padding:4px 10px;font-size:11.5px;background:#fff;" onclick="toggleDripEditorPanel()">
                        Customize Timings &amp; Add Follow-Ups ▾
                      </button>
                    </div>
                    <div style="font-size:11.5px;color:#047857;margin-top:4px;">
                      Set timings in <strong>minutes</strong> (for quick testing / fast nudges) or <strong>hours</strong> (up to 71h) • Add or remove touches freely • ₹0 Meta template fees.
                    </div>
                    <div id="wfDripConfigBox" style="display:none;margin-top:10px;padding-top:10px;border-top:1px solid #a7f3d0;">
                      <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
                        <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;font-size:12px;color:#064e3b;">
                          <strong>Daytime Window (IST):</strong>
                          <input type="number" id="wfDripQuietStart" class="field-input" min="0" max="23" value="9" style="width:58px;padding:4px 6px;background:#fff;text-align:center;" onchange="updateDripHoursUI()" />
                          <span>:00 to</span>
                          <input type="number" id="wfDripQuietEnd" class="field-input" min="1" max="24" value="20" style="width:58px;padding:4px 6px;background:#fff;text-align:center;" onchange="updateDripHoursUI()" />
                          <span>:00</span>
                        </div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                          <button type="button" class="var-chip" style="background:#fff;border-color:#059669;color:#059669;" onclick="applyDripTimingPreset('test')">⚡ 2-Min Test Mode (1m / 3m / 5m / 7m)</button>
                          <button type="button" class="var-chip" style="background:#fff;" onclick="applyDripTimingPreset('prod')">↺ Production (4h / 20h / 48h / 68h)</button>
                        </div>
                      </div>
                      <div id="wfDripStepsEditorList" style="display:flex;flex-direction:column;gap:8px;"></div>
                      <div style="margin-top:10px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                        <button type="button" class="btn-outline" style="padding:6px 12px;font-size:12px;background:#fff;" onclick="addDripTouchUI()">+ Add Another Follow-Up Message</button>
                        <span style="font-size:11px;color:#047857;">Tip: Keep 3–5 spaced touches in production so customers don't report spam.</span>
                      </div>
                    </div>
                  </div>

                  <div style="margin-top:10px;">
                    <button type="button" class="gf-add-opt" style="font-size:11.5px;color:var(--muted);" onclick="document.getElementById('advAdBox').style.display = document.getElementById('advAdBox').style.display === 'none' ? 'block' : 'none'">
                      Optional: Route Specific Meta Click-to-WhatsApp Ad IDs
                    </button>
                    <div id="advAdBox" style="display:none;margin-top:6px;">
                      <label class="field-label">Meta Ads Manager Ad IDs (comma-separated, optional)</label>
                      <input type="text" id="wfAdIdsInput" class="field-input" style="background:#fff;" placeholder="e.g. 120214567890..." />
                    </div>
                  </div>
                </div>

                <div id="editorStepsContainer"></div>

                <div class="gf-add-bar">
                  <button type="button" class="btn-outline" onclick="addEditorStep('text')">+ Text Question</button>
                  <button type="button" class="btn-outline" onclick="addEditorStep('buttons')">+ Quick Buttons</button>
                  <button type="button" class="btn-outline" onclick="addEditorStep('list')">+ Dropdown List</button>
                  <button type="button" class="btn-outline" onclick="addEditorStep('multi')">+ Multi-Select</button>
                  <button type="button" class="btn-outline" onclick="addEditorStep('calendar_slot')">+ Calendar Slot</button>
                  <button type="button" class="btn-outline" id="addClosingStepBtn" onclick="addEditorStep('complete')">+ Closing Message</button>
                  <button type="button" class="btn-primary" onclick="saveCurrentWorkflow()">Save &amp; Publish Live</button>
                </div>
              </div>

              <div class="wa-phone-mock">
                <div class="wa-phone-head">
                  <img id="previewPhoneLogo" src="<?= htmlspecialchars($brandLogoUrl) ?>" alt="<?= htmlspecialchars($brandCfg['app_name']) ?>" />
                  <div>
                    <div style="font-size:13px;font-weight:700;color:#fff;" id="previewPhoneBrand"><?= htmlspecialchars($brandCfg['business_name'] ?: $brandCfg['app_name']) ?></div>
                    <div style="font-size:10.5px;color:#a7f3d0;">WhatsApp Live Simulator</div>
                  </div>
                </div>
                <div class="wa-phone-body" id="waPreviewBody"></div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- TAB 5: ADMIN SETTINGS (BRANDING, LOGO, PASSWORD, ALERTS, CHANNEL & ENTRY LINKS) -->
      <div class="view-panel" id="panel-admin">
        <div class="studio-scroll">
          <div class="studio-container" style="max-width:920px;">
            <div class="page-header">
              <div>
                <h1 class="page-title">Admin Settings</h1>
                <p class="page-sub">Manage branding, logo, password, email alerts, WhatsApp links &amp; channel setup.</p>
              </div>
            </div>

            <!-- Card 1: Software Name, Logo, Brand Links & Email Sender -->
            <div class="card-box">
              <h2 style="font-size:16px;font-weight:700;margin-bottom:6px;">Branding, Logo &amp; Social Links</h2>
              <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">
                Configure your SaaS workspace name, WhatsApp business display name, logo, email identity, and optional social links appended to Closing Messages.
              </p>

              <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;padding:12px 14px;border:1px solid var(--border);border-radius:10px;background:var(--bg);margin-bottom:14px;">
                <div style="width:58px;height:58px;border-radius:12px;border:1px solid var(--border);background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;">
                  <img id="adminLogoPreview" src="<?= htmlspecialchars($brandLogoUrl) ?>" alt="Logo Preview" style="max-width:48px;max-height:48px;object-fit:contain;" />
                </div>
                <div style="flex:1;min-width:220px;">
                  <label class="field-label">Upload Brand Logo (PNG / JPG / SVG, max 2MB)</label>
                  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <input type="file" id="brandLogoInput" accept="image/png,image/jpeg,image/webp,image/svg+xml" style="font-size:12.5px;" />
                    <button type="button" class="btn-outline" style="padding:5px 10px;font-size:11.5px;" onclick="resetLogoUI()">Reset Default</button>
                  </div>
                </div>
              </div>

              <div class="form-grid-2" style="margin-bottom:12px;">
                <div>
                  <label class="field-label">Software / Workspace Name</label>
                  <input type="text" id="brandAppName" class="field-input" value="<?= htmlspecialchars($brandCfg['app_name']) ?>" placeholder="e.g. ReachSkyline Booking" />
                </div>
                <div>
                  <label class="field-label">Business Brand Name (Used in Bot &amp; Preview)</label>
                  <input type="text" id="brandBusinessName" class="field-input" value="<?= htmlspecialchars($brandCfg['business_name']) ?>" placeholder="e.g. Reach Skyline" />
                </div>
                <div>
                  <label class="field-label">Email Display Name (From Name)</label>
                  <input type="text" id="brandSenderName" class="field-input" value="<?= htmlspecialchars($brandCfg['sender_name']) ?>" placeholder="e.g. ReachSkyline Booking" />
                </div>
                <div>
                  <label class="field-label">Sender Email Address</label>
                  <input type="email" id="brandSenderEmail" class="field-input" value="<?= htmlspecialchars($brandCfg['sender_email']) ?>" placeholder="booking@yourdomain.com" />
                </div>
              </div>

              <div style="margin-bottom:14px;">
                <button type="button" class="btn-outline" style="font-size:12px;padding:6px 12px;" onclick="const el=document.getElementById('brandSocialBox');el.style.display=el.style.display==='none'?'block':'none';">
                  🌐 Website &amp; Social Media Links (Optional — used in Closing Messages)
                </button>
                <div id="brandSocialBox" style="display:none;margin-top:8px;padding:12px;border:1px solid var(--border);border-radius:10px;background:var(--bg);">
                  <div class="form-grid-2">
                    <div style="grid-column:1 / -1;">
                      <label class="field-label">Website URL</label>
                      <input type="url" id="brandWebsiteUrl" class="field-input" style="background:#fff;" value="<?= htmlspecialchars($brandCfg['website_url']) ?>" placeholder="https://yourdomain.com/" />
                    </div>
                    <div>
                      <label class="field-label">Instagram URL (Optional)</label>
                      <input type="url" id="brandInstagramUrl" class="field-input" style="background:#fff;" value="<?= htmlspecialchars($brandCfg['instagram_url']) ?>" placeholder="https://instagram.com/..." />
                    </div>
                    <div>
                      <label class="field-label">LinkedIn URL (Optional)</label>
                      <input type="url" id="brandLinkedinUrl" class="field-input" style="background:#fff;" value="<?= htmlspecialchars($brandCfg['linkedin_url']) ?>" placeholder="https://linkedin.com/company/..." />
                    </div>
                    <div>
                      <label class="field-label">Facebook URL (Optional)</label>
                      <input type="url" id="brandFacebookUrl" class="field-input" style="background:#fff;" value="<?= htmlspecialchars($brandCfg['facebook_url']) ?>" placeholder="https://facebook.com/..." />
                    </div>
                    <div>
                      <label class="field-label">YouTube URL (Optional)</label>
                      <input type="url" id="brandYoutubeUrl" class="field-input" style="background:#fff;" value="<?= htmlspecialchars($brandCfg['youtube_url']) ?>" placeholder="https://youtube.com/@..." />
                    </div>
                  </div>
                </div>
              </div>

              <button type="button" class="btn-primary" onclick="saveBrandingUI()">Save Branding &amp; Links</button>
              <p id="brandStatusMsg" style="font-size:12px;color:var(--primary);font-weight:500;margin-top:10px;"></p>
            </div>

            <!-- Card 1b: Google Calendar, Meet, Sheet & 0%-Spam Direct Gmail Integration -->
            <div class="card-box" style="border-color:#a7f3d0;">
              <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
                <div>
                  <h2 style="font-size:16px;font-weight:700;margin-bottom:4px;">Google Calendar, Meet, Sheet &amp; Direct Gmail (0% Spam)</h2>
                  <p style="font-size:12.5px;color:var(--muted);">
                    Connect the exact Google Account whose <strong>Google Calendar &amp; Google Meet</strong> should host bookings AND send <strong>Primary Inbox emails</strong> (no Spam, no App Password needed).
                  </p>
                </div>
                <button type="button" class="btn-outline" style="padding:7px 12px;font-size:12px;font-weight:600;white-space:nowrap;" onclick="copyAppsScriptCodeUI()">
                  📋 Copy Full Apps Script Code
                </button>
              </div>

              <div class="form-grid-2" style="margin-bottom:12px;">
                <div style="grid-column:1 / -1;">
                  <label class="field-label">Google Apps Script Web App URL (Deployed as "Execute as: Me" &amp; "Anyone")</label>
                  <input type="url" id="googleScriptUrlInput" class="field-input" value="<?= htmlspecialchars($brandCfg['google_script_url'] ?: GOOGLE_SCRIPT_URL) ?>" placeholder="https://script.google.com/macros/s/AKfycb.../exec" />
                </div>
                <div style="grid-column:1 / -1;">
                  <label class="field-label">Target Google Calendar Email (Optional — leave blank to use the Apps Script owner's primary calendar)</label>
                  <input type="email" id="calendarEmailInput" class="field-input" value="<?= htmlspecialchars($brandCfg['calendar_email']) ?>" placeholder="e.g. booking@reachskyline.com (leave empty if deployed directly in that email)" />
                </div>
              </div>

              <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn-primary" onclick="saveAndTestGoogleScriptUI()">Save &amp; Verify Google Connection</button>
              </div>
              <p id="googleScriptStatusMsg" style="font-size:12px;color:var(--primary);font-weight:500;margin-top:10px;"></p>
            </div>

            <!-- Card 2: Email Alerts -->
            <div class="card-box">
              <h2 style="font-size:16px;font-weight:700;margin-bottom:6px;">Email Alerts: New Appointments &amp; 1,000 Free Limit</h2>
              <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">
                Receive instant ₹0 free emails whenever a customer books a 1-on-1 slot AND when monthly free service replies reach <strong>80% (800)</strong>, <strong>95% (950)</strong>, and <strong>100% (1,000)</strong>.
              </p>
              <div class="form-grid-2" style="margin-bottom:12px;">
                <div>
                  <label class="field-label">Admin Alert Email (₹0 Free Forever)</label>
                  <input type="email" id="alertAdminEmail" class="field-input" placeholder="e.g. reachskylineweb187@gmail.com" />
                </div>
                <div>
                  <label class="field-label">Admin WhatsApp Number (Optional, with 91)</label>
                  <input type="text" id="alertAdminPhone" class="field-input" placeholder="e.g. 919876543210" />
                </div>
              </div>
              <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;margin-bottom:8px;">
                <input type="checkbox" id="alertBookingCheck" checked />
                <span>Send instant Email notification whenever a customer books an Appointment slot</span>
              </label>
              <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;margin-bottom:12px;">
                <input type="checkbox" id="alertPauseCheck" />
                <span>Auto-pause non-Ad bot replies after 1,000 messages (leave unchecked to continue on Meta billing)</span>
              </label>
              <div style="margin-bottom:12px;">
                <button type="button" class="btn-outline" style="font-size:12px;padding:6px 12px;" onclick="const el=document.getElementById('smtpAdvBox');el.style.display=el.style.display==='none'?'block':'none';">
                  ⚙️ Optional: SMTP Mail Server (Gmail App Password — 100% Inbox)
                </button>
                <div id="smtpAdvBox" style="display:none;margin-top:8px;padding:12px;border:1px solid var(--border);border-radius:10px;background:var(--bg);">
                  <div class="form-grid-2">
                    <div>
                      <label class="field-label">SMTP Host (e.g. smtp.gmail.com or mail.reachskyline.com)</label>
                      <input type="text" id="smtpHostInput" class="field-input" style="background:#fff;" placeholder="smtp.gmail.com" />
                    </div>
                    <div>
                      <label class="field-label">SMTP Port (465 SSL or 587 TLS)</label>
                      <input type="number" id="smtpPortInput" class="field-input" style="background:#fff;" value="465" />
                    </div>
                    <div>
                      <label class="field-label">SMTP Email / Username</label>
                      <input type="text" id="smtpUserInput" class="field-input" style="background:#fff;" placeholder="your@gmail.com or booking@reachskyline.com" />
                    </div>
                    <div>
                      <label class="field-label">SMTP Password / Gmail App Password</label>
                      <div class="pwd-field-wrap">
                        <input type="password" id="smtpPassInput" class="field-input" style="background:#fff;" placeholder="Leave blank to keep saved" />
                        <button type="button" class="pwd-eye-btn" onclick="togglePwdEye(this)" aria-label="Show password" title="Show password">
                          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
              <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn-primary" onclick="saveAlertSettingsUI()">Save Email &amp; Alert Settings</button>
                <button type="button" class="btn-outline" onclick="sendTestAlertUI()">Send Test Alert</button>
              </div>
              <p id="alertStatusMsg" style="font-size:12px;color:var(--primary);font-weight:500;margin-top:10px;"></p>
            </div>

            <!-- Card 3: Security & Password -->
            <div class="card-box">
              <h2 style="font-size:16px;font-weight:700;margin-bottom:6px;">Security &amp; Admin Password</h2>
              <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">
                Change the login password for <?= htmlspecialchars($brandCfg['app_name']) ?> anytime.
              </p>
              <div class="form-grid-2" style="margin-bottom:12px;">
                <div style="grid-column:1 / -1;">
                  <label class="field-label">Current Password</label>
                  <div class="pwd-field-wrap">
                    <input type="password" id="pwdCurrentInput" class="field-input" placeholder="Enter current password" />
                    <button type="button" class="pwd-eye-btn" onclick="togglePwdEye(this)" aria-label="Show password" title="Show password">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                  </div>
                </div>
                <div>
                  <label class="field-label">New Password (min 6 chars)</label>
                  <div class="pwd-field-wrap">
                    <input type="password" id="pwdNewInput" class="field-input" placeholder="Enter new password" />
                    <button type="button" class="pwd-eye-btn" onclick="togglePwdEye(this)" aria-label="Show password" title="Show password">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                  </div>
                </div>
                <div>
                  <label class="field-label">Confirm New Password</label>
                  <div class="pwd-field-wrap">
                    <input type="password" id="pwdConfirmInput" class="field-input" placeholder="Re-enter new password" />
                    <button type="button" class="pwd-eye-btn" onclick="togglePwdEye(this)" aria-label="Show password" title="Show password">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                  </div>
                </div>
              </div>
              <button type="button" class="btn-primary" onclick="changePasswordUI()">Update Login Password</button>
              <p id="pwdStatusMsg" style="font-size:12px;color:var(--primary);font-weight:500;margin-top:10px;"></p>
            </div>

            <!-- Card 4: Pre-Filled WhatsApp Links & Ice Breakers -->
            <div class="card-box">
              <h2 style="font-size:16px;font-weight:700;margin-bottom:6px;">WhatsApp Entry Links &amp; 1-Tap Ice Breakers</h2>
              <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">Share pre-filled "Hi" links on ads or configure 1-tap starter prompts for first-time visitors.</p>

              <label class="field-label">Default Qualification Link</label>
              <div class="wf-link-box" style="margin-bottom:10px;">
                <span>https://wa.me/917904449342?text=Hi</span>
                <button type="button" class="btn-primary" style="padding:5px 12px;font-size:12px;" onclick="copyText('https://wa.me/917904449342?text=Hi')">Copy Link</button>
              </div>

              <label class="field-label">Custom Branded Pre-fill Link</label>
              <div class="wf-link-box" style="margin-bottom:16px;">
                <span>https://wa.me/917904449342?text=Hi%2C%20I%20would%20like%20to%20connect%20with%20Reach%20Skyline</span>
                <button type="button" class="btn-outline" style="padding:5px 12px;font-size:12px;" onclick="copyText('https://wa.me/917904449342?text=Hi%2C%20I%20would%20like%20to%20connect%20with%20Reach%20Skyline')">Copy Link</button>
              </div>

              <div style="margin-bottom:12px;padding-top:12px;border-top:1px solid var(--border);">
                <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">
                  <input type="checkbox" id="ibWelcomeCheck" checked />
                  <span>Auto-send welcome greeting when a new customer opens the chat</span>
                </label>
              </div>

              <div class="form-grid-2" style="margin-bottom:14px;">
                <div>
                  <label class="field-label">Ice Breaker Prompt 1</label>
                  <input type="text" id="ibPrompt1" class="field-input" maxlength="80" value="Hi, let's connect with Reach Skyline" />
                </div>
                <div>
                  <label class="field-label">Prompt 2 (Optional)</label>
                  <input type="text" id="ibPrompt2" class="field-input" maxlength="80" placeholder="e.g. I want to book a 1-on-1 discovery call" />
                </div>
                <div>
                  <label class="field-label">Prompt 3 (Optional)</label>
                  <input type="text" id="ibPrompt3" class="field-input" maxlength="80" placeholder="Optional starter prompt" />
                </div>
                <div>
                  <label class="field-label">Prompt 4 (Optional)</label>
                  <input type="text" id="ibPrompt4" class="field-input" maxlength="80" placeholder="Optional starter prompt" />
                </div>
              </div>

              <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn-primary" onclick="saveIceBreakers()">Save Ice Breakers Live</button>
                <button type="button" class="btn-outline" onclick="loadIceBreakers()">Refresh Current</button>
              </div>
              <p id="ibStatusMsg" style="font-size:12px;color:var(--primary);font-weight:500;margin-top:10px;"></p>
            </div>

            <!-- Card 5: Channel Health & Automated Appointment Reminders Cron -->
            <div class="card-box">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
                <h2 style="font-size:16px;font-weight:700;margin:0;">Connected Channel &amp; Automated Reminders</h2>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                  <button type="button" class="btn-outline" style="padding:6px 12px;font-size:12px;" onclick="loadRemindersStatus()">Refresh Queue</button>
                  <button type="button" class="btn-primary" style="padding:6px 14px;font-size:12px;" onclick="runRemindersNowUI()">Run Reminders Now</button>
                </div>
              </div>

              <div id="reminderEngineHealth" style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px 12px;margin-bottom:12px;font-size:12px;color:var(--text);">
                Checking reminder engine status...
              </div>

              <div id="reminderQueueBox" style="margin-bottom:14px;"></div>

              <div class="form-grid-2" style="margin-bottom:14px;">
                <div>
                  <div class="summary-label">WhatsApp Number</div>
                  <div class="summary-val" style="color:var(--primary);">+91 79044 49342 (Live)</div>
                </div>
                <div>
                  <div class="summary-label">Phone Number ID</div>
                  <div class="summary-val"><?= htmlspecialchars(WA_PHONE_NUMBER_ID) ?></div>
                </div>
                <div>
                  <div class="summary-label">Webhook URL</div>
                  <div class="summary-val" style="font-size:12px;">https://reachskyline.com/chat-session/webhook</div>
                </div>
                <div>
                  <div class="summary-label">Chat Storage &amp; Google Sheet</div>
                  <div class="summary-val" style="color:var(--primary);">Saved permanently + Syncing live</div>
                </div>
              </div>

              <?php $cronScriptPath = realpath(__DIR__ . '/wa-reminders.php') ?: (__DIR__ . '/wa-reminders.php'); ?>
              <label class="field-label">Recommended cPanel Cron Command (PHP CLI — Every 5 Mins, No Curl Block)</label>
              <div class="wf-link-box" style="margin-bottom:10px;">
                <span>*/5 * * * * php -q "<?= htmlspecialchars($cronScriptPath) ?>" &gt;/dev/null 2&gt;&amp;1</span>
                <button type="button" class="btn-outline" style="padding:4px 10px;font-size:11.5px;" onclick="copyText('php -q &quot;<?= htmlspecialchars($cronScriptPath) ?>&quot; >/dev/null 2>&1')">Copy</button>
              </div>
              <label class="field-label">Alternative HTTP Cron URL (For cron-job.org or cPanel curl)</label>
              <div class="wf-link-box" style="margin-bottom:10px;">
                <span>https://reachskyline.com/chat-session/reminders?key=<?= htmlspecialchars(WA_VERIFY_TOKEN) ?></span>
                <button type="button" class="btn-outline" style="padding:4px 10px;font-size:11.5px;" onclick="copyText('https://reachskyline.com/chat-session/reminders?key=<?= htmlspecialchars(WA_VERIFY_TOKEN) ?>')">Copy</button>
              </div>
              <label class="field-label">Meta Utility Template (Required ONLY if booking is &gt;24h ahead — Category = Utility, Name = <code><?= htmlspecialchars(WA_REMINDER_TEMPLATE_NAME) ?></code>, Language = <code><?= htmlspecialchars(WA_REMINDER_TEMPLATE_LANG) ?></code>)</label>
              <div class="wf-link-box">
                <span>Hi {{1}}, gentle reminder for your 1-on-1 Reach Skyline Discovery Meet on {{2}} at {{3}}. See you in the meet!</span>
                <button type="button" class="btn-outline" style="padding:4px 10px;font-size:11.5px;" onclick="copyText('Hi {{1}}, gentle reminder for your 1-on-1 Reach Skyline Discovery Meet on {{2}} at {{3}}. See you in the meet!')">Copy</button>
              </div>
            </div>

            <!-- Card 6: Reset Test Chats & Bookings -->
            <div class="card-box" style="border-color:#fecaca;">
              <h2 style="font-size:16px;font-weight:700;color:#b91c1c;margin-bottom:6px;">Reset Stored Chats &amp; Test Bookings</h2>
              <p style="font-size:12.5px;color:var(--muted);margin-bottom:12px;">
                Delete all old test customer chats, booked calendar slots, and reminder history from the server database so you can start completely fresh on live. Your Chatbot Flows, Branding, Password, and Email Settings stay untouched.
              </p>
              <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;margin-bottom:12px;">
                <input type="checkbox" id="clearUsageCheck" />
                <span>Also reset this month's message counter back to 0 / 1,000</span>
              </label>
              <button type="button" class="btn-danger" style="padding:9px 16px;font-size:13px;font-weight:600;border-radius:10px;cursor:pointer;" onclick="clearAllChatsUI()">Clear All Stored Chats &amp; Bookings</button>
              <p id="clearChatsStatusMsg" style="font-size:12px;color:#b91c1c;font-weight:500;margin-top:10px;"></p>
            </div>
          </div>
        </div>
      </div>

    </main>
  </div>

  <div class="toast" id="toastEl"></div>

  <script>
    let allChats = [];
    let usageData = { month: '', limit: 1000, service_used: 0, ad_free_used: 0, template_used: 0 };
    let totalLeadsCount = 0;
    let completedLeadsCount = 0;
    let activePhoneKey = null;
    let activeChatDetail = null;
    let lastMessageCount = 0;
    let searchDebounceTimer = null;
    let inboxStatusFilter = 'all';
    let contactsStatusFilter = 'all';

    let allWorkflows = [];
    let workflowStats = {};
    let waPhoneDisplay = '917904449342';
    let editingWorkflow = null;
    let activePreviewStepIdx = 0;
    let brandConfig = <?= json_encode([
        'app_name' => $brandCfg['app_name'],
        'business_name' => $brandCfg['business_name'],
        'website_url' => $brandCfg['website_url'],
        'instagram_url' => $brandCfg['instagram_url'],
        'linkedin_url' => $brandCfg['linkedin_url'],
        'facebook_url' => $brandCfg['facebook_url'],
        'youtube_url' => $brandCfg['youtube_url'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

    const appRoot = document.getElementById('appRoot');
    const chatListEl = document.getElementById('chatList');
    const searchInput = document.getElementById('searchInput');
    const wfFilterSelect = document.getElementById('wfFilterSelect');
    const contactsWfSelect = document.getElementById('contactsWfSelect');
    const emptyState = document.getElementById('emptyState');
    const activeChatWrap = document.getElementById('activeChatWrap');
    const activeNameEl = document.getElementById('activeName');
    const activeSubEl = document.getElementById('activeSub');
    const activeAvatarEl = document.getElementById('activeAvatar');
    const callBtn = document.getElementById('callBtn');
    const toggleSummaryBtn = document.getElementById('toggleSummaryBtn');
    const toggleBotBtn = document.getElementById('toggleBotBtn');
    const summaryDrawer = document.getElementById('summaryDrawer');
    const messagesList = document.getElementById('messagesList');
    const windowStatus = document.getElementById('windowStatus');
    const replyForm = document.getElementById('replyForm');
    const replyInput = document.getElementById('replyInput');
    const sendBtn = document.getElementById('sendBtn');
    const sendStatus = document.getElementById('sendStatus');
    const backBtn = document.getElementById('backBtn');

    function showToast(msg) {
      const el = document.getElementById('toastEl');
      el.textContent = msg;
      el.style.display = 'block';
      setTimeout(() => { el.style.display = 'none'; }, 3000);
    }

    function copyText(txt) {
      navigator.clipboard?.writeText(txt).then(() => showToast('Copied to clipboard!'));
    }

    function getInitials(name) {
      const parts = String(name || 'RS').trim().split(/\s+/);
      if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
      return String(name || 'RS').slice(0, 2).toUpperCase();
    }

    const TAB_TITLES = {
      dashboard: 'Dashboard',
      inbox: 'Chat Inbox',
      contacts: 'Contacts & Leads',
      workflows: 'Chatbot Flows',
      editor: 'Flow Builder',
      admin: 'Admin Settings',
    };

    function toggleSidebarCollapse() {
      const sb = document.getElementById('appSidebar');
      const isHidden = sb.classList.toggle('collapsed');
      const btn = document.getElementById('sbLineToggleBtn');
      if (btn) btn.title = isHidden ? 'Show Sidebar' : 'Hide Sidebar';
    }
    function openMobileSidebar() {
      document.getElementById('appSidebar').classList.add('mobile-open');
      document.getElementById('sbBackdrop').classList.add('open');
    }
    function closeMobileSidebar() {
      document.getElementById('appSidebar').classList.remove('mobile-open');
      document.getElementById('sbBackdrop').classList.remove('open');
    }

    function switchTab(tabName) {
      document.querySelectorAll('.sb-item').forEach(b => b.classList.toggle('active', b.dataset.tab === tabName));
      document.querySelectorAll('.view-panel').forEach(p => p.classList.toggle('active', p.id === 'panel-' + tabName));
      const mobTitle = document.getElementById('mobileViewTitle');
      if (mobTitle) mobTitle.textContent = TAB_TITLES[tabName] || 'ReachSkyline Booking';
      closeMobileSidebar();
      if (tabName === 'workflows') fetchWorkflows();
      if (tabName === 'admin') { loadAdminSettings(); loadAlertSettings(); loadIceBreakers(); loadRemindersStatus(); }
      if (tabName === 'dashboard') renderDashboard();
      if (tabName === 'contacts') renderContactsTable();
    }

    function esc(str) {
      return String(str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function formatWaText(str) {
      let html = esc(str);
      html = html.replace(/\*([^*]+)\*/g, '<strong>$1</strong>');
      html = html.replace(/_([^_]+)_/g, '<em>$1</em>');
      html = html.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" style="color:#0284c7;text-decoration:underline;">$1</a>');
      return html;
    }

    function formatTime(ts) {
      if (!ts) return '';
      return new Date(ts * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function getReadableStepTitle(wfId, stepId) {
      if (!stepId || stepId === 'start') return 'Started';
      if (stepId === 'completed') return 'Completed';
      if (stepId === 'closed_optout') return 'Closed (Not Interested)';
      const wf = allWorkflows.find(w => w.id === wfId);
      const step = wf?.steps?.find(s => s.id === stepId);
      return step?.title ? ('At: ' + step.title) : stepId.replace(/_/g, ' ');
    }

    function getDefaultClientDripSteps() {
      return [
        {
          id: 'drip_1', title: 'Follow-Up 1 — Quick Intro & Call Agenda', delay_minutes: 240, delay_hours: 4, delay_unit: 'hrs', ad_72h_only: false,
          message: "Hi {first_name}! 👋 Quick intro from *{brand}*.\n\nWe help businesses build predictable qualified leads & conversions without wasting ad spend.\n\nOn a short *15–20 min 1-on-1 call* we cover:\n• Your current growth bottleneck\n• What's working vs. leaking\n• A clear next step (no hard sell)\n\nWould you like to pick a time slot right here in chat?",
          buttons: [{ id: 'drip_book', title: 'Book 1-on-1 Slot' }, { id: 'drip_question', title: 'Have a Question' }, { id: 'drip_optout', title: 'Not Interested' }],
        },
        {
          id: 'drip_2', title: 'Follow-Up 2 — Direct 10-Sec Calendar Nudge', delay_minutes: 1200, delay_hours: 20, delay_unit: 'hrs', ad_72h_only: false,
          message: "Hi {first_name}, just checking in before our 24h chat window closes! 🙂\n\nYou can pick a convenient *1-on-1 Google Meet slot* right inside this WhatsApp chat in 10 seconds.\n\nIf the timing isn't right, tap *Not Interested* and we'll close your enquiry cleanly so no one disturbs you.",
          buttons: [{ id: 'drip_book', title: 'Pick Call Slot' }, { id: 'drip_callme', title: 'Call Me Instead' }, { id: 'drip_optout', title: 'Not Interested' }],
        },
        {
          id: 'drip_3', title: 'Follow-Up 3 — Social Proof & Roadmap', delay_minutes: 2880, delay_hours: 48, delay_unit: 'hrs', ad_72h_only: true,
          message: "Hi {first_name}, many business owners in *{industry}* reached out at a similar stage before streamlining their lead pipeline with *{brand}*.\n\nHappy to share a quick roadmap tailored to your business on a short 1-on-1 call — or tap *Close Enquiry* if this isn't a priority right now.",
          buttons: [{ id: 'drip_book', title: 'Book Slot Now' }, { id: 'drip_question', title: 'Ask a Question' }, { id: 'drip_optout', title: 'Close Enquiry' }],
        },
        {
          id: 'drip_4', title: 'Follow-Up 4 — Polite Final Close', delay_minutes: 4080, delay_hours: 68, delay_unit: 'hrs', ad_72h_only: true,
          message: "Hi {first_name}, this will be our last automatic message here so we don't crowd your WhatsApp. 🙏\n\nIf you'd still like to explore how *{brand}* can help, tap *Book Call* below before this window closes — otherwise we'll close your file cleanly.\n\nWishing you great growth ahead!",
          buttons: [{ id: 'drip_book', title: 'Book Call' }, { id: 'drip_optout', title: 'Not Interested' }],
        },
      ];
    }

    function getLeadTag(c) {
      if (!c) return 'open';
      if (c.lead_tag) return c.lead_tag;
      if (c.step === 'closed_optout') return 'not_interested';
      if (c.step === 'completed') return 'completed';
      return 'open';
    }

    function matchesLeadFilter(c, filterVal) {
      if (!filterVal || filterVal === 'all') return true;
      const tag = getLeadTag(c);
      if (filterVal === 'booked') return tag === 'booked' || tag === 'completed';
      return tag === filterVal;
    }

    function renderLeadStatusBadge(c) {
      const tag = getLeadTag(c);
      if (tag === 'booked') return '<span class="badge badge-done">📅 Booked</span>';
      if (tag === 'call_requested') return '<span class="badge badge-call">📞 Call Requested</span>';
      if (tag === 'completed') return '<span class="badge badge-done">✓ Completed</span>';
      if (tag === 'not_interested') return '<span class="badge badge-cold">✕ Not Interested</span>';
      if (tag === 'cold') return '<span class="badge badge-cold">❄ Cold (No Reply)</span>';
      const wfObj = allWorkflows.find(w => w.id === c.workflow_id);
      const wfDrips = wfObj?.drip_steps || [];
      const maxD = wfDrips.length
        ? (c.is_ad_lead ? wfDrips.length : wfDrips.filter(d => ((d.delay_minutes ?? (d.delay_hours * 60)) <= 1410)).length)
        : (c.is_ad_lead ? 4 : 2);
      const dripNote = c.drip_stage > 0 ? ` • Drip ${c.drip_stage}/${Math.max(c.drip_stage, maxD)}` : '';
      return `<span class="badge badge-prog">● Open${esc(dripNote)} (${esc(getReadableStepTitle(c.workflow_id, c.step))})</span>`;
    }

    window.openWorkflowLeads = function(wfId, targetTab = 'contacts') {
      if (targetTab === 'inbox') {
        if (wfFilterSelect) wfFilterSelect.value = wfId || '';
        setInboxStatusFilter('all');
        switchTab('inbox');
      } else {
        if (contactsWfSelect) contactsWfSelect.value = wfId || '';
        setContactsStatusFilter('all');
        switchTab('contacts');
        renderContactsTable();
      }
    };

    function renderUsageQuota() {
      const u = usageData || {};
      const used = Number(u.service_used || 0);
      const limit = Number(u.limit || 1000);
      const pct = Math.min(100, Math.round((used / limit) * 100));
      const left = Math.max(0, limit - used);

      const monthEl = document.getElementById('dashUsageMonth');
      const countEl = document.getElementById('dashUsageCount');
      const pctEl = document.getElementById('dashUsagePct');
      const barEl = document.getElementById('dashUsageBar');
      const adBadge = document.getElementById('dashAdFreeBadge');
      const tplBadge = document.getElementById('dashTplBadge');
      const bannerEl = document.getElementById('dashUsageAlertBanner');

      if (monthEl) monthEl.textContent = u.month ? `(${u.month})` : '';
      if (countEl) countEl.textContent = used.toLocaleString();
      if (adBadge) adBadge.textContent = `Ad 72h Free: ${Number(u.ad_free_used || 0).toLocaleString()}`;
      if (tplBadge) tplBadge.textContent = `Templates: ${Number(u.template_used || 0).toLocaleString()}`;
      if (barEl) {
        barEl.style.width = pct + '%';
        barEl.style.background = used >= limit ? '#dc2626' : (used >= 800 ? '#d97706' : 'var(--primary)');
      }
      if (pctEl) {
        pctEl.style.color = used >= limit ? '#dc2626' : (used >= 800 ? '#d97706' : 'var(--primary)');
        pctEl.textContent = used >= limit
          ? `100% — Limit Reached (+${used - limit} paid)`
          : `${pct}% (${left.toLocaleString()} left)`;
      }
      if (bannerEl) {
        if (used >= limit) {
          bannerEl.style.display = 'flex';
          bannerEl.style.background = '#fef2f2';
          bannerEl.style.border = '1px solid #fecaca';
          bannerEl.style.color = '#991b1b';
          bannerEl.innerHTML = `<span>🚨 <strong>1,000 Free Monthly Service Limit Reached (${used.toLocaleString()} / 1,000)!</strong> Additional non-Ad replies cost ~₹0.136/msg. Click-to-WhatsApp Ad (72h) chats remain ₹0 FREE.</span><button type="button" class="btn-outline" style="padding:4px 10px;font-size:11.5px;border-color:#fca5a5;color:#991b1b;" onclick="switchTab('admin')">Manage Alerts</button>`;
        } else if (used >= 800) {
          bannerEl.style.display = 'flex';
          bannerEl.style.background = '#fffbeb';
          bannerEl.style.border = '1px solid #fde68a';
          bannerEl.style.color = '#92400e';
          bannerEl.innerHTML = `<span>⚠️ <strong>Heads Up:</strong> You have used <strong>${used.toLocaleString()} / 1,000 (${pct}%)</strong> free monthly WhatsApp replies (${left} left).</span><button type="button" class="btn-outline" style="padding:4px 10px;font-size:11.5px;border-color:#fcd34d;color:#92400e;" onclick="switchTab('admin')">Alert Settings</button>`;
        } else {
          bannerEl.style.display = 'none';
        }
      }
    }

    // ==================== DASHBOARD & CONTACTS ====================
    function renderDashboard() {
      renderUsageQuota();
      const inProg = Math.max(0, totalLeadsCount - completedLeadsCount);
      const rate = totalLeadsCount > 0 ? Math.round((completedLeadsCount / totalLeadsCount) * 100) : 0;
      const activeWf = allWorkflows.filter(w => w.enabled).length;

      document.getElementById('dashTotalLeads').textContent = totalLeadsCount;
      document.getElementById('dashCompleted').textContent = completedLeadsCount;
      document.getElementById('dashRateText').textContent = `${rate}% completion rate`;
      document.getElementById('dashInProgress').textContent = inProg;
      document.getElementById('dashActiveWf').textContent = activeWf;

      const wrap = document.getElementById('dashRecentList');
      const recent = allChats.slice(0, 7);
      if (!recent.length) {
        wrap.innerHTML = '<div style="padding:28px;color:var(--muted);text-align:center;font-size:13px;">No WhatsApp conversations yet. Share your link to receive leads!</div>';
      } else {
        wrap.innerHTML = `<table class="crm-table">
          <thead><tr><th>Customer</th><th>Company / Industry</th><th>Status</th><th>Last Active</th><th></th></tr></thead>
          <tbody>${recent.map(c => `
            <tr>
              <td>
                <div style="display:flex;align-items:center;gap:9px;">
                  <span class="avatar-circle" style="width:30px;height:30px;font-size:11px;">${esc(getInitials(c.name))}</span>
                  <div>
                    <div style="font-weight:600;color:var(--text);">${esc(c.name)}</div>
                    <div style="font-size:11px;color:var(--muted);">+${esc(c.phone)}</div>
                  </div>
                </div>
              </td>
              <td>${esc(c.businessName || '-')}</td>
              <td>${renderLeadStatusBadge(c)}</td>
              <td style="color:var(--muted);font-size:12px;">${formatTime(c.updated_at)}</td>
              <td style="text-align:right;"><button type="button" class="btn-outline" style="padding:4px 10px;font-size:12px;" onclick="switchTab('inbox'); selectChat('${c.phone_key}');">Chat</button></td>
            </tr>`).join('')}</tbody></table>`;
      }

      const wfSummaryEl = document.getElementById('dashWorkflowSummary');
      if (!allWorkflows.length) {
        wfSummaryEl.innerHTML = '<div style="color:var(--muted);font-size:12.5px;">Loading workflows...</div>';
      } else {
        wfSummaryEl.innerHTML = allWorkflows.map(w => {
          const st = workflowStats[w.id] || { leads: 0, completed: 0 };
          const pct = st.leads > 0 ? Math.round((st.completed / st.leads) * 100) : 0;
          const inc = Math.max(0, st.leads - st.completed);
          return `
            <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--bg);">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
                <span style="font-weight:600;font-size:13px;color:var(--text);">${esc(w.name)}</span>
                <span class="badge ${w.enabled ? 'badge-done' : 'badge-paused'}">${w.enabled ? 'Active' : 'Paused'}</span>
              </div>
              <div style="display:flex;justify-content:space-between;font-size:11.5px;color:var(--muted);margin-bottom:5px;">
                <span>${st.leads} leads • ${st.completed} done • ${inc} pending</span>
                <span>${pct}%</span>
              </div>
              <div style="width:100%;height:5px;background:#e2e8f0;border-radius:999px;overflow:hidden;margin-bottom:8px;">
                <div style="width:${pct}%;height:100%;background:var(--primary);border-radius:999px;"></div>
              </div>
              <div style="display:flex;gap:6px;">
                <button type="button" class="btn-outline" style="padding:3px 9px;font-size:11px;" onclick="openWorkflowLeads('${esc(w.id)}', 'inbox')">View Chats</button>
                <button type="button" class="btn-outline" style="padding:3px 9px;font-size:11px;" onclick="openWorkflowLeads('${esc(w.id)}', 'contacts')">Filter Leads</button>
              </div>
            </div>`;
        }).join('');
      }
    }

    window.setContactsStatusFilter = function(status) {
      contactsStatusFilter = status;
      document.querySelectorAll('#contactsStatusPills .filter-pill').forEach(p => {
        p.classList.toggle('active', p.dataset.cstatus === status);
      });
      renderContactsTable();
    };

    function renderContactsTable() {
      const wrap = document.getElementById('contactsTableWrap');
      const wfFilter = contactsWfSelect ? (contactsWfSelect.value || '') : '';
      const q = (document.getElementById('contactsSearchInput')?.value || '').trim().toLowerCase();

      const wfScoped = allChats.filter(c => {
        const matchWf = !wfFilter || c.workflow_id === wfFilter;
        const matchQ = !q || (c.name || '').toLowerCase().includes(q) || (c.businessName || '').toLowerCase().includes(q) || (c.phone || '').includes(q) || (c.answers_preview || '').toLowerCase().includes(q);
        return matchWf && matchQ;
      });

      const bookedCount = wfScoped.filter(c => matchesLeadFilter(c, 'booked')).length;
      const callCount = wfScoped.filter(c => getLeadTag(c) === 'call_requested').length;
      const openCount = wfScoped.filter(c => getLeadTag(c) === 'open').length;
      const optCount = wfScoped.filter(c => getLeadTag(c) === 'not_interested').length;
      const coldCount = wfScoped.filter(c => getLeadTag(c) === 'cold').length;

      const setTxt = (id, lbl) => { const el = document.getElementById(id); if (el) el.textContent = lbl; };
      setTxt('cPillAll', `All (${wfScoped.length})`);
      setTxt('cPillBooked', `Booked / Done (${bookedCount})`);
      setTxt('cPillCall', `Call Requested (${callCount})`);
      setTxt('cPillOpen', `Open (${openCount})`);
      setTxt('cPillOptout', `Not Interested (${optCount})`);
      setTxt('cPillCold', `Cold (${coldCount})`);

      const rows = wfScoped.filter(c => matchesLeadFilter(c, contactsStatusFilter));

      if (!rows.length) {
        wrap.innerHTML = '<div style="padding:28px;color:var(--muted);text-align:center;">No contacts match this filter.</div>';
        return;
      }
      wrap.innerHTML = `<table class="crm-table">
        <thead><tr><th>Contact</th><th>Industry / Company</th><th>Captured Answers</th><th>Workflow</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>${rows.map(c => `
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:9px;">
                <span class="avatar-circle">${esc(getInitials(c.name))}</span>
                <div>
                  <div style="font-weight:600;color:var(--text);">${esc(c.name)}</div>
                  <div style="font-size:11.5px;color:var(--muted);">+${esc(c.phone)}</div>
                </div>
              </div>
            </td>
            <td>${esc(c.businessName || '-')}${c.designation ? '<br/><span style="color:var(--muted);font-size:11.5px;">' + esc(c.designation) + '</span>' : ''}</td>
            <td style="max-width:260px;">${c.answers_preview ? '<span style="font-size:12px;color:var(--text);">' + esc(c.answers_preview) + '</span>' : '<span style="color:var(--muted);">-</span>'}</td>
            <td><span class="badge badge-wf">${esc(c.workflow_name || '')}</span>${c.is_ad_lead ? ' <span class="badge badge-done">72h Ad</span>' : ''}</td>
            <td>${renderLeadStatusBadge(c)}</td>
            <td>
              <div style="display:flex;gap:6px;">
                <button type="button" class="btn-primary" style="padding:4px 10px;font-size:12px;" onclick="switchTab('inbox'); selectChat('${c.phone_key}');">Live Chat</button>
                <a href="tel:+${esc(c.phone)}" class="btn-outline" style="padding:4px 10px;font-size:12px;">Call</a>
              </div>
            </td>
          </tr>`).join('')}</tbody></table>`;
    }

    // ==================== TEAM INBOX ====================
    window.setInboxStatusFilter = function(status) {
      inboxStatusFilter = status;
      document.querySelectorAll('#panel-inbox .filter-pill').forEach(p => p.classList.toggle('active', p.dataset.status === status));
      renderChatList();
    };

    function renderChatList() {
      document.getElementById('navLeadsCount').textContent = totalLeadsCount;
      renderDashboard();
      if (document.getElementById('panel-contacts').classList.contains('active')) renderContactsTable();

      const wfId = wfFilterSelect ? (wfFilterSelect.value || '') : '';
      const q = (searchInput.value || '').trim().toLowerCase();
      const wfScoped = allChats.filter(c => {
        const matchWf = !wfId || c.workflow_id === wfId;
        const matchQ = !q || (c.name || '').toLowerCase().includes(q) || (c.businessName || '').toLowerCase().includes(q) || (c.phone || '').includes(q);
        return matchWf && matchQ;
      });

      const bookedCount = wfScoped.filter(c => matchesLeadFilter(c, 'booked')).length;
      const callCount = wfScoped.filter(c => getLeadTag(c) === 'call_requested').length;
      const openCount = wfScoped.filter(c => getLeadTag(c) === 'open').length;
      const optCount = wfScoped.filter(c => getLeadTag(c) === 'not_interested').length;
      const coldCount = wfScoped.filter(c => getLeadTag(c) === 'cold').length;

      const setTxt = (id, lbl) => { const el = document.getElementById(id); if (el) el.textContent = lbl; };
      setTxt('inboxPillAll', `All (${wfScoped.length})`);
      setTxt('inboxPillBooked', `Booked (${bookedCount})`);
      setTxt('inboxPillCall', `Call Req (${callCount})`);
      setTxt('inboxPillOpen', `Open (${openCount})`);
      setTxt('inboxPillOptout', `Closed (${optCount})`);
      setTxt('inboxPillCold', `Cold (${coldCount})`);

      const filtered = wfScoped.filter(c => matchesLeadFilter(c, inboxStatusFilter));

      if (!filtered.length) {
        chatListEl.innerHTML = '<div style="padding:28px;text-align:center;color:var(--muted);font-size:13px;">No matching WhatsApp chats found.</div>';
        return;
      }

      chatListEl.innerHTML = filtered.map(c => {
        const isActive = c.phone_key === activePhoneKey;
        const statusBadge = renderLeadStatusBadge(c) + (c.bot_paused && getLeadTag(c) !== 'call_requested' ? ' <span class="badge badge-paused">Bot Paused</span>' : '');
        const wfBadge = (c.workflow_name ? `<span class="badge badge-wf">${esc(c.workflow_name)}</span>` : '') + (c.is_ad_lead ? '<span class="badge badge-done">Ad 72h</span>' : '');
        const sub = [c.businessName, c.designation, '+' + c.phone].filter(Boolean).join(' • ');
        return `
          <div class="chat-item ${isActive ? 'active' : ''}" onclick="selectChat('${c.phone_key}')">
            <span class="avatar-circle">${esc(getInitials(c.name))}</span>
            <div class="chat-item-body">
              <div class="chat-item-top">
                <div class="chat-name">${esc(c.name)}</div>
                <div class="chat-time">${formatTime(c.updated_at)}</div>
              </div>
              <div class="chat-sub">${esc(sub)}</div>
              <div class="chat-preview">${c.last_dir === 'out' ? 'You: ' : ''}${esc(c.last_message)}</div>
              <div class="badge-row">${statusBadge}${wfBadge}</div>
            </div>
          </div>
        `;
      }).join('');
    }

    function renderActiveChat(scrollIfNew = false) {
      const chat = activeChatDetail;
      if (!chat || chat.phone_key !== activePhoneKey) return;

      emptyState.style.display = 'none';
      activeChatWrap.style.display = 'flex';
      activeAvatarEl.textContent = getInitials(chat.name);
      activeNameEl.textContent = chat.name;
      activeSubEl.textContent = [chat.businessName, chat.designation, '+' + chat.phone, chat.workflow_name].filter(Boolean).join(' • ');
      callBtn.href = 'tel:+' + chat.phone;

      toggleBotBtn.textContent = chat.bot_paused ? 'Resume Bot' : 'Pause Bot';
      toggleBotBtn.className = 'btn-outline' + (chat.bot_paused ? ' paused' : '');

      if (chat.window_seconds_left > 0) {
        const hrs = Math.ceil(chat.window_seconds_left / 3600);
        const winType = chat.is_ad_lead ? '72h Meta Ad free reply window' : 'Free 24h reply window';
        windowStatus.innerHTML = `<span class="window-open">● ${winType} open (~${hrs}h left — ₹0)</span>`;
        replyInput.disabled = false;
        replyInput.placeholder = 'Type a manual WhatsApp reply...';
        sendBtn.disabled = false;
      } else {
        windowStatus.innerHTML = `<span class="window-closed">24h window closed — Call customer directly or wait for reply</span>`;
        replyInput.disabled = true;
        replyInput.value = '';
        replyInput.placeholder = 'Reply locked (24h window expired)';
        sendBtn.disabled = true;
      }

      const q = chat.qualification || {};
      const knownLabels = {
        revenue_today: 'Monthly Revenue', team_size: 'Team Size', market_size: 'Market Reach',
        profitability: 'Profit Margin', future_revenue: 'Future Target', future_timeline: 'Timeline',
        has_strategy: 'Has Strategy?', marketing_spend: 'Ad Spend', marketing_conversion: 'Conversion & ROI',
        funnel_automated: 'Funnel Automated?', capabilities_selected: 'Top Priority',
        appointment_preference: 'Appointment', appointment_booked_link_clicked: 'Booking Status',
      };
      const items = [
        ['Lead Status', (chat.lead_tag || 'open').replace(/_/g, ' ').toUpperCase()],
        ['Source', chat.is_ad_lead ? 'Meta Click-to-WhatsApp Ad (72h Free)' : 'Direct WhatsApp (24h Window)'],
        ['Follow-Ups Sent', `${chat.drip_stage || 0} / ${chat.is_ad_lead ? 4 : 2}`],
        ['Workflow', chat.workflow_name],
        ['Name', chat.name],
        ['Phone', '+' + chat.phone],
        ['Company', chat.businessName],
        ['Role', chat.designation],
      ];
      Object.keys(q).forEach(k => {
        const raw = q[k];
        const val = Array.isArray(raw) ? raw.join(', ') : String(raw || '');
        if (val) items.push([knownLabels[k] || k.replace(/_/g, ' '), val]);
      });

      summaryDrawer.innerHTML = '<div class="summary-grid">' + items.filter(x => x[1]).map(([k, v]) => `
        <div class="summary-cell"><div class="summary-label">${esc(k)}</div><div class="summary-val">${esc(v)}</div></div>
      `).join('') + '</div>';

      const msgs = chat.messages || [];
      if (!msgs.length) {
        messagesList.innerHTML = '<div style="text-align:center;color:var(--muted);font-size:13px;margin:auto;">No message history recorded yet.</div>';
        return;
      }

      const prevCount = lastMessageCount;
      lastMessageCount = msgs.length;
      messagesList.innerHTML = msgs.map(m => {
        const dirClass = m.dir === 'out' ? ('out ' + (m.sender === 'team' ? 'team' : 'bot')) : 'in';
        const senderLabel = m.dir === 'in' ? chat.name : (m.sender === 'team' ? 'You (Team)' : 'Reach Skyline Bot');
        const optsHtml = (Array.isArray(m.options) && m.options.length)
          ? '<div class="msg-options">' + m.options.map(o => `<span class="msg-opt-chip">${esc(o)}</span>`).join('') + '</div>' : '';
        return `<div class="msg-row ${dirClass}"><div class="msg-bubble">${formatWaText(m.text)}${optsHtml}</div><div class="msg-meta">${esc(senderLabel)} • ${formatTime(m.ts)}</div></div>`;
      }).join('');

      if (scrollIfNew || msgs.length !== prevCount) {
        messagesList.scrollTop = messagesList.scrollHeight;
      }
    }

    async function fetchSingleChat(phoneKey, forceScroll = false) {
      if (!phoneKey) return;
      try {
        const res = await fetch(`./dashboard?api=chat&phone=${encodeURIComponent(phoneKey)}`, { cache: 'no-store' });
        if (res.status === 401) { window.location.reload(); return; }
        const json = await res.json();
        if (json.ok && json.chat && activePhoneKey === phoneKey) {
          activeChatDetail = json.chat;
          renderActiveChat(forceScroll);
        }
      } catch {}
    }

    window.selectChat = function(phoneKey) {
      activePhoneKey = phoneKey;
      lastMessageCount = -1;
      sendStatus.textContent = '';
      appRoot.classList.add('chat-open');
      emptyState.style.display = 'none';
      activeChatWrap.style.display = 'flex';
      messagesList.innerHTML = '<div style="text-align:center;color:var(--muted);font-size:13px;margin:auto;">Loading conversation...</div>';
      renderChatList();
      fetchSingleChat(phoneKey, true);
    };

    backBtn.addEventListener('click', () => appRoot.classList.remove('chat-open'));
    toggleSummaryBtn.addEventListener('click', () => summaryDrawer.classList.toggle('open'));

    toggleBotBtn.addEventListener('click', async () => {
      if (!activeChatDetail) return;
      const nextPaused = !activeChatDetail.bot_paused;
      const res = await fetch('./dashboard?api=toggle_bot', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone_key: activePhoneKey, paused: nextPaused }),
      });
      const json = await res.json();
      if (json.ok) {
        activeChatDetail.bot_paused = nextPaused;
        const s = allChats.find(c => c.phone_key === activePhoneKey);
        if (s) s.bot_paused = nextPaused;
        renderChatList();
        renderActiveChat(false);
      }
    });

    replyForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const text = replyInput.value.trim();
      if (!text || !activePhoneKey) return;
      sendBtn.disabled = true;
      sendStatus.textContent = '';
      try {
        const res = await fetch('./dashboard?api=send', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ phone_key: activePhoneKey, text }),
        });
        const json = await res.json();
        if (json.ok) {
          replyInput.value = '';
          await Promise.all([fetchChats(), fetchSingleChat(activePhoneKey, true)]);
        } else {
          sendStatus.textContent = json.error || 'Failed to send reply.';
        }
      } catch {
        sendStatus.textContent = 'Network error sending reply.';
      } finally {
        sendBtn.disabled = false;
        replyInput.focus();
      }
    });

    searchInput.addEventListener('input', () => {
      clearTimeout(searchDebounceTimer);
      searchDebounceTimer = setTimeout(() => renderChatList(), 150);
    });
    wfFilterSelect.addEventListener('change', () => renderChatList());

    async function fetchChats() {
      try {
        const res = await fetch('./dashboard?api=chats', { cache: 'no-store' });
        if (res.status === 401) { window.location.reload(); return; }
        const json = await res.json();
        if (json.ok) {
          allChats = json.chats || [];
          totalLeadsCount = json.total_leads || 0;
          completedLeadsCount = json.completed_leads || 0;
          if (json.usage) usageData = json.usage;
          renderChatList();
        }
      } catch {}
    }

    // ==================== WORKFLOWS & GOOGLE-FORMS FLOW BUILDER ====================
    async function fetchWorkflows() {
      try {
        const res = await fetch('./dashboard?api=workflows', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok) {
          allWorkflows = json.workflows || [];
          workflowStats = json.stats || {};
          waPhoneDisplay = json.wa_phone_display || '917904449342';
          renderWorkflows();
          renderDashboard();
        }
      } catch {}
    }

    function renderWorkflows() {
      document.getElementById('navWfCount').textContent = allWorkflows.length;

      const prevFilter = wfFilterSelect.value;
      const optionsHtml = '<option value="">All Workflows</option>' + allWorkflows.map(w =>
        `<option value="${esc(w.id)}">${esc(w.name)}</option>`
      ).join('');
      wfFilterSelect.innerHTML = optionsHtml;
      wfFilterSelect.value = prevFilter;
      if (contactsWfSelect) {
        const prevCFilter = contactsWfSelect.value;
        contactsWfSelect.innerHTML = optionsHtml;
        contactsWfSelect.value = prevCFilter;
      }

      const grid = document.getElementById('workflowsGrid');
      grid.innerHTML = allWorkflows.map(w => {
        const st = workflowStats[w.id] || { leads: 0, completed: 0 };
        const firstKw = (w.keywords && w.keywords[0]) ? w.keywords[0] : 'Hi';
        const waLink = `https://wa.me/${waPhoneDisplay}?text=${encodeURIComponent(firstKw)}`;
        const stepsArr = w.steps || [];
        const qCount = stepsArr.filter(s => s.type !== 'complete').length;
        const hasClosing = stepsArr.some(s => s.type === 'complete');
        const hasCal = stepsArr.some(s => s.type === 'calendar_slot');

        return `
          <div class="wf-card">
            <div class="wf-card-top">
              <div>
                <div class="wf-name">${esc(w.name)}</div>
                <div class="wf-desc">${esc(w.description || 'Automated WhatsApp conversation flow')}</div>
              </div>
              <span class="badge ${w.enabled ? 'badge-done' : 'badge-paused'}">${w.enabled ? 'Active' : 'Paused'}</span>
            </div>

            <div class="wf-meta-row">
              ${w.is_default ? '<span class="badge badge-prog">Default</span>' : ''}
              <span class="badge badge-wf">${qCount} ${qCount === 1 ? 'Question' : 'Questions'}${hasClosing ? ' + Closing' : ''}</span>
              ${hasCal ? '<span class="badge badge-prog">📅 Calendar Booking</span>' : ''}
              <span class="badge badge-wf">${st.leads} Leads</span>
              <span class="badge badge-done">${st.completed} Done</span>
              ${hasCal ? (w.reminder_enabled ? `<span class="badge badge-prog">⏰ ${w.reminder_minutes || 60}m Reminder</span>` : `<span class="badge badge-paused">Reminder OFF</span>`) : ''}
              ${w.drip_enabled !== false ? `<span class="badge badge-done">💬 ₹0 Drip Follow-Up ON</span>` : `<span class="badge badge-cold">Drip OFF</span>`}
            </div>

            <div style="font-size:12px;color:var(--muted);">
              <strong>Trigger Keywords:</strong> ${esc((w.keywords || []).join(', ') || 'Default fallback')}
            </div>

            <div class="wf-link-box">
              <span>${esc(waLink)}</span>
              <button type="button" class="btn-outline" style="padding:4px 9px;font-size:11.5px;" onclick="copyText('${esc(waLink)}')">Copy Link</button>
            </div>

            <div class="wf-actions">
              <button type="button" class="btn-primary" style="padding:7px 12px;font-size:12px;" onclick="openFlowEditor('${esc(w.id)}')">Edit Flow</button>
              <button type="button" class="btn-outline" style="padding:6px 10px;font-size:12px;" onclick="openWorkflowLeads('${esc(w.id)}', 'inbox')">Chats (${st.leads})</button>
              <button type="button" class="btn-outline" style="padding:6px 10px;font-size:12px;" onclick="duplicateWf('${esc(w.id)}')">Duplicate</button>
              ${!w.is_default ? `<button type="button" class="btn-outline" style="padding:6px 10px;font-size:12px;" onclick="setDefaultWf('${esc(w.id)}')">Set Default</button>` : ''}
              <button type="button" class="btn-outline" style="padding:6px 10px;font-size:12px;" onclick="toggleWfEnabled('${esc(w.id)}', ${w.enabled ? 'false' : 'true'})">${w.enabled ? 'Pause' : 'Enable'}</button>
              ${allWorkflows.length > 1 ? `<button type="button" class="btn-danger" style="padding:6px 10px;" onclick="deleteWf('${esc(w.id)}')">Delete</button>` : ''}
            </div>
          </div>
        `;
      }).join('');
    }

    function normalizeEditingWorkflowSteps() {
      if (!editingWorkflow || !Array.isArray(editingWorkflow.steps)) return;
      const questions = [];
      let closing = null;
      editingWorkflow.steps.forEach(st => {
        if (st.type === 'complete') {
          if (!closing) closing = st;
        } else {
          questions.push(st);
        }
      });
      editingWorkflow.steps = closing ? [...questions, closing] : questions;
    }

    window.createNewWorkflow = function() {
      const ts = Date.now();
      const bName = brandConfig.business_name || brandConfig.app_name || 'our team';
      const bWeb = brandConfig.website_url || '';
      editingWorkflow = {
        id: 'wf_' + ts,
        name: 'New WhatsApp Flow',
        description: 'Automated WhatsApp lead qualification flow',
        enabled: true,
        is_default: false,
        reminder_enabled: false,
        reminder_minutes: 60,
        reminder_message: "⏰ *Meeting Reminder!*\n\nHi {first_name}, looking forward to our *{brand} 1-on-1 Meet*!\n\n📅 *Date:* {slot_date}\n🕐 *Time:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nSee you soon on the meet! 🚀",
        reminder_template_name: <?= json_encode(WA_REMINDER_TEMPLATE_NAME) ?>,
        reminder_template_lang: <?= json_encode(WA_REMINDER_TEMPLATE_LANG) ?>,
        drip_enabled: true,
        drip_quiet_start: 9,
        drip_quiet_end: 20,
        drip_steps: getDefaultClientDripSteps(),
        keywords: ['flow_' + String(ts).slice(-3)],
        ad_ids: [],
        steps: [
          {
            id: 'q1_company_' + String(ts).slice(-3),
            title: 'Company Name',
            type: 'text',
            save_to: 'profile.businessName',
            min_length: 2,
            message: `Hi {first_name}! 👋 Welcome to *{brand}*. What is your *Company / Business Name*?`,
            next_step: '',
          },
          {
            id: 'q2_interest_' + String(ts).slice(-3),
            title: 'Requirement',
            type: 'buttons',
            save_to: 'qualification.q2_interest_' + String(ts).slice(-3),
            message: 'Great to connect, {first_name}! How can we help *{company}* today?',
            options: [
              { id: 'opt_1', title: 'Book Consultation', desc: '', value: 'Book Consultation', reaction: '', next_step: '' },
              { id: 'opt_2', title: 'Get Pricing / Info', desc: '', value: 'Get Pricing / Info', reaction: '', next_step: '' },
            ],
            next_step: '',
          },
          {
            id: 'end_closing_' + String(ts).slice(-3),
            title: 'Closing Message',
            type: 'complete',
            message: `Thank you, *{first_name}*! Our *{brand}* team has received your details and will reach out shortly.`,
            cta_label: bWeb ? ('Visit ' + bName).slice(0, 20) : '',
            cta_url: bWeb,
            include_social: false,
          },
        ],
      };
      openEditorUI();
    };

    window.openFlowEditor = function(wfId) {
      const found = allWorkflows.find(w => w.id === wfId);
      if (!found) return;
      editingWorkflow = JSON.parse(JSON.stringify(found));
      normalizeEditingWorkflowSteps();
      openEditorUI();
    };

    function openEditorUI() {
      activePreviewStepIdx = 0;
      normalizeEditingWorkflowSteps();
      document.getElementById('navEditorTab').style.display = 'flex';
      document.getElementById('editorHeading').textContent = editingWorkflow.name || 'Flow Builder';
      document.getElementById('wfNameInput').value = editingWorkflow.name || '';
      document.getElementById('wfDescInput').value = editingWorkflow.description || '';
      document.getElementById('wfKeywordsInput').value = (editingWorkflow.keywords || []).join(', ');
      document.getElementById('wfAdIdsInput').value = (editingWorkflow.ad_ids || []).join(', ');
      document.getElementById('wfReminderEnabled').checked = !!editingWorkflow.reminder_enabled;
      document.getElementById('wfReminderMins').value = editingWorkflow.reminder_minutes || 60;
      const defRemMsg = "⏰ *Meeting Reminder!*\n\nHi {first_name}, looking forward to our *{brand} 1-on-1 Meet*!\n\n📅 *Date:* {slot_date}\n🕐 *Time:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nSee you soon on the meet! 🚀";
      document.getElementById('wfReminderMsgInput').value = editingWorkflow.reminder_message || defRemMsg;
      document.getElementById('wfReminderTplName').value = editingWorkflow.reminder_template_name || <?= json_encode(WA_REMINDER_TEMPLATE_NAME) ?>;
      document.getElementById('wfReminderTplLang').value = editingWorkflow.reminder_template_lang || <?= json_encode(WA_REMINDER_TEMPLATE_LANG) ?>;
      document.getElementById('wfReminderMsgBox').style.display = 'none';
      if (!Array.isArray(editingWorkflow.drip_steps) || !editingWorkflow.drip_steps.length) {
        editingWorkflow.drip_steps = getDefaultClientDripSteps();
      }
      document.getElementById('wfDripEnabled').checked = editingWorkflow.drip_enabled !== false;
      document.getElementById('wfDripQuietStart').value = editingWorkflow.drip_quiet_start ?? 9;
      document.getElementById('wfDripQuietEnd').value = editingWorkflow.drip_quiet_end ?? 20;
      document.getElementById('wfDripConfigBox').style.display = 'none';
      renderDripStepsEditor();
      document.getElementById('advAdBox').style.display = (editingWorkflow.ad_ids && editingWorkflow.ad_ids.length) ? 'block' : 'none';
      updateLiveTriggerLinkPreview();
      renderEditorSteps();
      switchTab('editor');
    }

    function syncReminderAvailabilityUI() {
      const hasCal = (editingWorkflow?.steps || []).some(s => s.type === 'calendar_slot');
      const chk = document.getElementById('wfReminderEnabled');
      const wrap = document.getElementById('wfReminderMinsWrap');
      const hint = document.getElementById('wfReminderOffHint');
      if (!chk) return;

      chk.disabled = !hasCal;
      if (!hasCal) {
        chk.checked = false;
        if (editingWorkflow) editingWorkflow.reminder_enabled = false;
        if (wrap) wrap.style.display = 'none';
        const rBox = document.getElementById('wfReminderMsgBox');
        if (rBox) rBox.style.display = 'none';
        if (hint) {
          hint.style.display = 'inline';
          hint.textContent = 'Add a "+ Calendar Slot" step below to enable automated meeting reminders';
        }
      } else {
        const on = chk.checked;
        if (wrap) wrap.style.display = on ? 'flex' : 'none';
        if (!on) {
          const rBox = document.getElementById('wfReminderMsgBox');
          if (rBox) rBox.style.display = 'none';
        }
        if (hint) {
          hint.style.display = on ? 'none' : 'inline';
          hint.textContent = 'Reminder OFF (turn ON to send pre-call WhatsApp reminder)';
        }
      }

      const closingBtn = document.getElementById('addClosingStepBtn');
      const hasClosing = (editingWorkflow?.steps || []).some(s => s.type === 'complete');
      if (closingBtn) {
        closingBtn.textContent = hasClosing ? '✓ Closing Message Added' : '+ Closing Message';
      }
    }

    window.toggleWfReminderUI = function() {
      if (editingWorkflow) {
        editingWorkflow.reminder_enabled = !!document.getElementById('wfReminderEnabled')?.checked;
      }
      syncReminderAvailabilityUI();
    };

    window.setReminderPreset = function(mins) {
      const inp = document.getElementById('wfReminderMins');
      if (inp) inp.value = mins;
    };

    window.toggleReminderMsgPanel = function() {
      const box = document.getElementById('wfReminderMsgBox');
      if (!box) return;
      box.style.display = box.style.display === 'none' ? 'block' : 'none';
    };

    window.insertReminderVar = function(token) {
      const ta = document.getElementById('wfReminderMsgInput');
      if (!ta) return;
      const start = ta.selectionStart ?? ta.value.length;
      ta.value = ta.value.slice(0, start) + token + ta.value.slice(ta.selectionEnd ?? start);
      ta.focus();
    };

    window.toggleWfDripUI = function() {
      if (!editingWorkflow) return;
      editingWorkflow.drip_enabled = !!document.getElementById('wfDripEnabled')?.checked;
    };

    window.toggleDripEditorPanel = function() {
      const box = document.getElementById('wfDripConfigBox');
      if (!box) return;
      box.style.display = box.style.display === 'none' ? 'block' : 'none';
      if (box.style.display === 'block') renderDripStepsEditor();
    };

    window.updateDripHoursUI = function() {
      if (!editingWorkflow) return;
      editingWorkflow.drip_quiet_start = Math.max(0, Math.min(23, parseInt(document.getElementById('wfDripQuietStart')?.value || '9', 10) || 9));
      editingWorkflow.drip_quiet_end = Math.max(1, Math.min(24, parseInt(document.getElementById('wfDripQuietEnd')?.value || '20', 10) || 20));
    };

    function getDripStepMinutes(ds) {
      if (ds.delay_minutes !== undefined && ds.delay_minutes !== null) {
        return Math.max(1, Math.min(4260, parseInt(ds.delay_minutes, 10) || 60));
      }
      return Math.max(1, Math.min(4260, Math.round((parseFloat(ds.delay_hours) || 4) * 60)));
    }

    window.updateDripDelayUI = function(idx) {
      if (!editingWorkflow || !Array.isArray(editingWorkflow.drip_steps) || !editingWorkflow.drip_steps[idx]) return;
      const valEl = document.getElementById(`dripDelayVal_${idx}`);
      const unitEl = document.getElementById(`dripDelayUnit_${idx}`);
      const rawVal = Math.max(1, parseFloat(valEl?.value || '1') || 1);
      const unit = unitEl?.value === 'mins' ? 'mins' : 'hrs';
      const mins = Math.max(1, Math.min(4260, Math.round(unit === 'mins' ? rawVal : (rawVal * 60))));
      editingWorkflow.drip_steps[idx].delay_minutes = mins;
      editingWorkflow.drip_steps[idx].delay_hours = +(mins / 60).toFixed(2);
      editingWorkflow.drip_steps[idx].delay_unit = unit;
      editingWorkflow.drip_steps[idx].ad_72h_only = mins > 1410;
      renderDripStepsEditor();
    };

    window.updateDripStepField = function(idx, key, val) {
      if (!editingWorkflow || !Array.isArray(editingWorkflow.drip_steps) || !editingWorkflow.drip_steps[idx]) return;
      editingWorkflow.drip_steps[idx][key] = val;
    };

    window.addDripTouchUI = function() {
      if (!editingWorkflow) return;
      if (!Array.isArray(editingWorkflow.drip_steps)) editingWorkflow.drip_steps = getDefaultClientDripSteps();
      if (editingWorkflow.drip_steps.length >= 10) {
        showToast('Maximum 10 follow-up messages per flow (to protect WhatsApp spam rating).');
        return;
      }
      const last = editingWorkflow.drip_steps[editingWorkflow.drip_steps.length - 1];
      const lastMins = last ? getDripStepMinutes(last) : 60;
      const useMins = (last?.delay_unit === 'mins' || lastMins < 60);
      const nextMins = Math.min(4260, useMins ? (lastMins + 5) : (lastMins + 360));
      const num = editingWorkflow.drip_steps.length + 1;
      editingWorkflow.drip_steps.push({
        id: 'drip_' + Date.now() + '_' + num,
        title: 'Follow-Up #' + num,
        delay_minutes: nextMins,
        delay_hours: +(nextMins / 60).toFixed(2),
        delay_unit: useMins ? 'mins' : 'hrs',
        ad_72h_only: nextMins > 1410,
        message: "Hi {first_name}! Checking in from *{brand}*. Tap *Book 1-on-1 Slot* below to pick a convenient time right inside WhatsApp, or tap *Not Interested* to close.",
        buttons: [
          { id: 'drip_book', title: 'Book 1-on-1 Slot' },
          { id: 'drip_callme', title: 'Call Me Instead' },
          { id: 'drip_optout', title: 'Not Interested' },
        ],
      });
      renderDripStepsEditor();
      showToast(`Added Follow-Up #${num}!`);
    };

    window.removeDripTouchUI = function(idx) {
      if (!editingWorkflow || !Array.isArray(editingWorkflow.drip_steps)) return;
      if (editingWorkflow.drip_steps.length <= 1) {
        showToast('Keep at least 1 follow-up message (or uncheck Auto Follow-Up above to turn off).');
        return;
      }
      editingWorkflow.drip_steps.splice(idx, 1);
      renderDripStepsEditor();
    };

    window.applyDripTimingPreset = function(mode) {
      if (!editingWorkflow) return;
      if (!Array.isArray(editingWorkflow.drip_steps) || !editingWorkflow.drip_steps.length) {
        editingWorkflow.drip_steps = getDefaultClientDripSteps();
      }
      const prodHours = [4, 20, 48, 68, 70, 71];
      editingWorkflow.drip_steps.forEach((ds, idx) => {
        if (mode === 'test') {
          const m = (idx * 2) + 1; // 1m, 3m, 5m, 7m...
          ds.delay_minutes = m;
          ds.delay_hours = +(m / 60).toFixed(2);
          ds.delay_unit = 'mins';
          ds.ad_72h_only = false;
        } else {
          const h = prodHours[idx] || Math.min(71, 20 + (idx * 12));
          ds.delay_minutes = h * 60;
          ds.delay_hours = h;
          ds.delay_unit = 'hrs';
          ds.ad_72h_only = (h * 60) > 1410;
        }
      });
      if (mode === 'test') {
        editingWorkflow.drip_quiet_start = 0;
        editingWorkflow.drip_quiet_end = 24;
        document.getElementById('wfDripQuietStart').value = 0;
        document.getElementById('wfDripQuietEnd').value = 24;
        showToast('Live Test Mode set (1m / 3m / 5m... & 24h daytime)! Click Save & Publish Live to test.');
      } else {
        editingWorkflow.drip_quiet_start = 9;
        editingWorkflow.drip_quiet_end = 20;
        document.getElementById('wfDripQuietStart').value = 9;
        document.getElementById('wfDripQuietEnd').value = 20;
        showToast('Restored Production Schedule (4h / 20h / 48h / 68h, 9 AM–8 PM IST)!');
      }
      renderDripStepsEditor();
    };

    window.updateDripBtnField = function(tIdx, bIdx, key, val) {
      const btns = editingWorkflow?.drip_steps?.[tIdx]?.buttons;
      if (!btns || !btns[bIdx]) return;
      btns[bIdx][key] = key === 'title' ? String(val || '').slice(0, 20) : val;
    };

    window.insertDripVar = function(idx, token) {
      const ta = document.getElementById(`dripMsgArea_${idx}`);
      if (!ta || !editingWorkflow?.drip_steps?.[idx]) return;
      const start = ta.selectionStart ?? ta.value.length;
      ta.value = ta.value.slice(0, start) + token + ta.value.slice(ta.selectionEnd ?? start);
      editingWorkflow.drip_steps[idx].message = ta.value;
      ta.focus();
    };

    function renderDripStepsEditor() {
      const wrap = document.getElementById('wfDripStepsEditorList');
      if (!wrap || !editingWorkflow) return;
      const dSteps = editingWorkflow.drip_steps || getDefaultClientDripSteps();
      const actionOpts = [
        { id: 'drip_book', label: '📅 Jump to Calendar Slot' },
        { id: 'drip_callme', label: '📞 Request Team Call' },
        { id: 'drip_question', label: '💬 Ask Human Question' },
        { id: 'drip_optout', label: '✕ Close / Not Interested' },
      ];
      wrap.innerHTML = dSteps.map((ds, idx) => {
        const mins = getDripStepMinutes(ds);
        const unit = (ds.delay_unit === 'mins' || (ds.delay_unit !== 'hrs' && (mins < 60 || mins % 60 !== 0))) ? 'mins' : 'hrs';
        const dispVal = unit === 'mins' ? mins : +(mins / 60).toFixed(2);
        const winBadge = (mins > 1410)
          ? '<span class="badge badge-call">72h Ad Leads Only (₹0)</span>'
          : '<span class="badge badge-done">All Leads &lt;24h (₹0)</span>';
        const btnsHtml = (ds.buttons || []).map((b, bIdx) => `
          <div style="display:flex;gap:5px;align-items:center;flex:1;min-width:210px;">
            <input type="text" class="field-input" maxlength="20" value="${esc(b.title || '')}" placeholder="Button text (≤20)" style="padding:4px 8px;font-size:11.5px;background:#fff;" oninput="updateDripBtnField(${idx}, ${bIdx}, 'title', this.value)" />
            <select class="field-select" style="padding:4px 6px;font-size:11px;background:#fff;width:155px;" onchange="updateDripBtnField(${idx}, ${bIdx}, 'id', this.value)">
              ${actionOpts.map(ao => `<option value="${ao.id}" ${b.id === ao.id ? 'selected' : ''}>${ao.label}</option>`).join('')}
            </select>
          </div>
        `).join('');
        return `
          <div style="background:#fff;border:1px solid var(--border);border-radius:9px;padding:10px 12px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <strong style="font-size:12.5px;color:var(--text);">Touch #${idx + 1}</strong>
                ${winBadge}
              </div>
              <div style="display:flex;align-items:center;gap:5px;font-size:12px;">
                <span style="color:var(--muted);">Send after:</span>
                <input type="number" id="dripDelayVal_${idx}" class="field-input" min="1" max="${unit === 'mins' ? 4260 : 71}" value="${esc(dispVal)}" style="width:66px;padding:3px 6px;background:#fff;text-align:center;" onchange="updateDripDelayUI(${idx})" />
                <select id="dripDelayUnit_${idx}" class="field-select" style="width:74px;padding:3px 6px;background:#fff;" onchange="updateDripDelayUI(${idx})">
                  <option value="mins" ${unit === 'mins' ? 'selected' : ''}>mins</option>
                  <option value="hrs" ${unit === 'hrs' ? 'selected' : ''}>hrs</option>
                </select>
                ${dSteps.length > 1 ? `<button type="button" class="btn-danger" style="padding:3px 7px;font-size:11px;" title="Remove Touch" onclick="removeDripTouchUI(${idx})">✕</button>` : ''}
              </div>
            </div>
            <textarea id="dripMsgArea_${idx}" class="field-textarea" style="min-height:66px;font-size:12.5px;" oninput="updateDripStepField(${idx}, 'message', this.value)">${esc(ds.message || '')}</textarea>
            <div class="var-chips" style="margin-bottom:7px;">
              <button type="button" class="var-chip" onclick="insertDripVar(${idx}, '{first_name}')">+ Name</button>
              <button type="button" class="var-chip" onclick="insertDripVar(${idx}, '{brand}')">+ Brand</button>
              <button type="button" class="var-chip" onclick="insertDripVar(${idx}, '{industry}')">+ Industry</button>
            </div>
            <div style="font-size:11px;color:var(--muted);font-weight:600;margin-bottom:4px;">Quick Reply Buttons (Max 20 chars each — editable in any language):</div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">${btnsHtml}</div>
          </div>`;
      }).join('');
    }

    window.syncMetaAndPreview = function() {
      const nameVal = document.getElementById('wfNameInput').value.trim();
      document.getElementById('editorHeading').textContent = nameVal || 'Untitled WhatsApp Flow';
    };

    window.updateLiveTriggerLinkPreview = function() {
      const raw = document.getElementById('wfKeywordsInput').value || '';
      const firstKw = raw.split(',').map(s => s.trim()).filter(Boolean)[0] || 'Hi';
      document.getElementById('editorLiveLinkPreview').textContent = `https://wa.me/${waPhoneDisplay}?text=${encodeURIComponent(firstKw)}`;
    };

    function buildBrandSocialPreviewHtml(hasCalendar) {
      const lines = [];
      if (brandConfig.website_url)   lines.push(`🌐 Website: ${brandConfig.website_url}`);
      if (brandConfig.instagram_url) lines.push(`📸 Instagram: ${brandConfig.instagram_url}`);
      if (brandConfig.linkedin_url)  lines.push(`💼 LinkedIn: ${brandConfig.linkedin_url}`);
      if (brandConfig.facebook_url)  lines.push(`📘 Facebook: ${brandConfig.facebook_url}`);
      if (brandConfig.youtube_url)   lines.push(`▶️ YouTube: ${brandConfig.youtube_url}`);
      if (!lines.length) return '';
      return (hasCalendar ? '\n\n✨ *See you on the live call!*\n\n' : '\n\n') + lines.join('\n');
    }

    window.stepPreviewNav = function(delta) {
      const steps = editingWorkflow?.steps || [];
      if (!steps.length) return;
      const next = Math.max(0, Math.min(steps.length - 1, activePreviewStepIdx + delta));
      selectPreviewStep(next);
      const cards = document.querySelectorAll('#editorStepsContainer .gf-card');
      if (cards[next]) cards[next].scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    };

    function renderWaPhonePreview() {
      const previewEl = document.getElementById('waPreviewBody');
      if (!previewEl || !editingWorkflow) return;
      const steps = editingWorkflow.steps || [];
      const s = steps[activePreviewStepIdx] || steps[0];
      if (!s) {
        previewEl.innerHTML = '<div style="color:#64748b;text-align:center;margin:auto;font-size:12px;">Add a step on the left to simulate it in WhatsApp.</div>';
        return;
      }

      const curIdx = steps.indexOf(s);
      const hasCalendarBeforeOrHere = steps.slice(0, curIdx + 1).some(st => st.type === 'calendar_slot');
      const bName = brandConfig.business_name || brandConfig.app_name || 'Our Brand';

      let sampleMsg = (s.message || '(Type your WhatsApp message...)')
        .replace(/\{first_name\}/g, 'Karthik')
        .replace(/\{name\}/g, 'Karthik Raj')
        .replace(/\{company\}/g, 'Apex Labs')
        .replace(/\{industry\}/g, 'IT, SaaS & Tech')
        .replace(/\{role\}/g, 'Founder')
        .replace(/\{email\}/g, 'karthik@apexlabs.in')
        .replace(/\{location\}/g, 'Chennai')
        .replace(/\{phone\}/g, '919876543210')
        .replace(/\{brand\}/g, bName)
        .replace(/\{booked_slot\}/g, 'Tue, 22 Dec • 11:00 AM IST')
        .replace(/\{last_answer\}/g, hasCalendarBeforeOrHere ? 'Tue, 22 Dec • 11:00 AM IST' : 'Sample Reply')
        .replace(/\{meet_link\}/g, 'https://meet.google.com/abc-defg-hij');

      if (s.type === 'complete') {
        if (hasCalendarBeforeOrHere && sampleMsg.indexOf('meet.google.com') === -1) {
          sampleMsg += '\n\n🎥 *Google Meet Link:*\nhttps://meet.google.com/abc-defg-hij';
        }
        if (s.include_social) {
          sampleMsg += buildBrandSocialPreviewHtml(hasCalendarBeforeOrHere);
        }
      }

      const stepTag = s.type === 'complete' ? 'End • Closing Message' : `Step ${curIdx + 1} of ${steps.filter(x => x.type !== 'complete').length}`;
      let html = `
        <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;background:rgba(255,255,255,0.88);padding:4px 8px;border-radius:999px;margin-bottom:6px;font-size:10.5px;color:#334155;">
          <button type="button" onclick="stepPreviewNav(-1)" ${curIdx <= 0 ? 'disabled' : ''} style="border:none;background:transparent;cursor:${curIdx <= 0 ? 'default' : 'pointer'};opacity:${curIdx <= 0 ? '0.35' : '1'};font-weight:700;padding:0 5px;">◀ Prev</button>
          <span style="font-weight:600;">${esc(stepTag)}</span>
          <button type="button" onclick="stepPreviewNav(1)" ${curIdx >= steps.length - 1 ? 'disabled' : ''} style="border:none;background:transparent;cursor:${curIdx >= steps.length - 1 ? 'default' : 'pointer'};opacity:${curIdx >= steps.length - 1 ? '0.35' : '1'};font-weight:700;padding:0 5px;">Next ▶</button>
        </div>
      `;
      html += `<div class="wa-prev-bubble">${formatWaText(sampleMsg)}${s.type === 'complete' && s.cta_url ? `<div style="font-size:10.5px;color:#64748b;margin-top:6px;">${esc(bName)}</div>` : ''}</div>`;

      if (s.type === 'text') {
        html += `<div style="align-self:flex-end;background:#d9fdd3;color:#111b21;padding:7px 11px;border-radius:10px;font-size:12px;margin-top:6px;box-shadow:0 1px 1px rgba(0,0,0,0.08);">Customer types free-text answer...</div>`;
      } else if (s.type === 'calendar_slot') {
        html += `<div class="wa-prev-list-btn">📅 ${esc(s.button_label || 'Select Date')}</div>`;
        html += `<div class="wa-prev-sheet">
          <div class="wa-prev-sheet-row"><span>Today • Tue, 22 Dec</span><span style="color:#008069;font-size:11px;">6 slots open</span></div>
          <div class="wa-prev-sheet-row"><span>Tomorrow • Wed, 23 Dec</span><span style="color:#008069;font-size:11px;">8 slots open</span></div>
        </div>`;
        html += `<div style="align-self:flex-end;background:#d9fdd3;color:#111b21;padding:6px 10px;border-radius:10px;font-size:11.5px;margin-top:6px;">2nd tap in chat: Pick Time → Auto-books Calendar &amp; Meet link</div>`;
      } else if (s.type === 'multi') {
        const opts = s.options || [];
        html += `<div class="wa-prev-sheet">` + opts.map((o, i) =>
          `<div class="wa-prev-sheet-row"><span><strong>${i + 1}.</strong> ${esc(o.title || 'Option')}</span><span style="color:#008069;">☑</span></div>`
        ).join('') + `</div>`;
        html += `<div style="align-self:flex-end;background:#d9fdd3;color:#111b21;padding:6px 10px;border-radius:10px;font-size:11.5px;margin-top:6px;">Reply: 1, 3 (Multiple choices allowed)</div>`;
      } else if (s.type === 'buttons') {
        const opts = s.options || [];
        const useNumbered = opts.length > 3 || opts.some(o => (o.title || '').trim().length > 20);
        if (useNumbered) {
          html += `<div class="wa-prev-sheet">` + opts.map((o, i) =>
            `<div class="wa-prev-sheet-row"><span><strong>${i + 1}.</strong> ${esc(o.title || 'Option')}</span><span style="color:#008069;">○</span></div>`
          ).join('') + `</div>`;
        } else {
          html += opts.map(o => `<div class="wa-prev-btn">↩ ${esc(o.title || 'Option')}</div>`).join('');
        }
      } else if (s.type === 'list') {
        const opts = s.options || [];
        const useNumbered = opts.length > 10 || opts.some(o => (o.title || '').trim().length > 24);
        if (!useNumbered) {
          html += `<div class="wa-prev-list-btn">☰ ${esc(s.button_label || 'Choose Option')}</div>`;
        }
        html += `<div class="wa-prev-sheet">` + opts.map((o, i) =>
          `<div class="wa-prev-sheet-row"><span>${useNumbered ? '<strong>' + (i + 1) + '.</strong> ' : ''}${esc(o.title || 'Option')}</span><span style="color:#008069;">○</span></div>`
        ).join('') + `</div>`;
      } else if (s.type === 'complete') {
        if (s.cta_url) {
          html += `<div class="wa-prev-btn">↗ ${esc(s.cta_label || 'Open Link')}</div>`;
        }
        html += `<div style="font-size:10.5px;color:#065f46;background:#ecfdf5;border:1px solid #a7f3d0;padding:4px 10px;border-radius:999px;align-self:center;margin-top:6px;">✓ Flow Ends &amp; Marks Lead "Completed"</div>`;
      }

      previewEl.innerHTML = html;
    }

    window.selectPreviewStep = function(idx) {
      if (activePreviewStepIdx === idx) return;
      activePreviewStepIdx = idx;
      document.querySelectorAll('.gf-card').forEach((card, i) => card.classList.toggle('gf-active', i === idx));
      renderWaPhonePreview();
    };

    function getAvailableVarsForStep(steps, currentIdx) {
      const chips = [
        { label: '+ Name', token: '{first_name}', tip: 'Customer WhatsApp profile first name' },
        { label: '+ Brand', token: '{brand}', tip: 'Your Business Brand Name from Admin Settings' },
      ];
      const prior = steps.slice(0, currentIdx);
      if (prior.some(st => st.save_to === 'profile.businessName')) {
        chips.push({ label: '+ Company', token: '{company}', tip: 'Saved Company / Business Name' });
      }
      if (prior.some(st => st.save_to === 'profile.businessType')) {
        chips.push({ label: '+ Industry', token: '{industry}', tip: 'Saved Industry / Category' });
      }
      if (prior.some(st => st.save_to === 'profile.designation')) {
        chips.push({ label: '+ Role', token: '{role}', tip: 'Saved Role / Job Title' });
      }
      if (prior.some(st => st.type === 'calendar_slot')) {
        chips.push({ label: '+ Booked Slot', token: '{booked_slot}', tip: 'Confirmed Calendar Date & Time' });
        chips.push({ label: '+ Meet Link', token: '{meet_link}', tip: 'Generated Google Meet URL' });
      } else if (currentIdx > 0) {
        chips.push({ label: '+ Previous Answer', token: '{last_answer}', tip: 'Answer from immediately preceding step' });
      }
      return chips;
    }

    function buildCrmFieldOptionsHtml(step) {
      const autoKey = (step.save_to && !step.save_to.startsWith('profile.')) ? step.save_to : ('qualification.' + step.id);
      const presets = [
        { val: autoKey, label: 'Auto Sheet Column (Named from Step Label)' },
        { val: 'profile.name', label: 'CRM: Customer Full Name' },
        { val: 'profile.businessName', label: 'CRM: Company / Business Name' },
        { val: 'profile.businessType', label: 'CRM: Industry / Business Category' },
        { val: 'profile.designation', label: 'CRM: Role / Job Title' },
        { val: 'profile.email', label: 'CRM: Email Address' },
        { val: 'profile.location', label: 'CRM: City / Location' },
        { val: 'profile.website', label: 'CRM: Website URL' },
      ];
      const cur = step.save_to || autoKey;
      return presets.map(p => `<option value="${esc(p.val)}" ${cur === p.val ? 'selected' : ''}>${esc(p.label)}</option>`).join('');
    }

    function renderEditorSteps() {
      normalizeEditingWorkflowSteps();
      syncReminderAvailabilityUI();

      const container = document.getElementById('editorStepsContainer');
      const steps = editingWorkflow.steps || [];
      if (activePreviewStepIdx >= steps.length) activePreviewStepIdx = Math.max(0, steps.length - 1);

      const questionStepsCount = steps.filter(st => st.type !== 'complete').length;
      const hasCalendarInFlow = steps.some(st => st.type === 'calendar_slot');

      const stepJumpOptions = (currentIdx, selectedVal) => {
        let qCounter = 0;
        const jumpList = steps.map((st, i) => {
          const isClosing = st.type === 'complete';
          if (!isClosing) qCounter++;
          if (i === currentIdx) return ''; // Never allow a step to jump to itself (infinite loop)
          const lbl = isClosing
            ? `Go to Closing Message: ${st.title || 'End of Flow'}`
            : `Jump to Step ${qCounter}: ${st.title || ('Question ' + qCounter)}`;
          return `<option value="${esc(st.id)}" ${selectedVal === st.id ? 'selected' : ''}>${esc(lbl)}</option>`;
        }).filter(Boolean).join('');

        return `<option value="">Next step in order</option>` +
          jumpList +
          `<option value="completed" ${selectedVal === 'completed' ? 'selected' : ''}>End Chat Immediately (Skip Closing Message)</option>`;
      };

      let qNumber = 0;
      container.innerHTML = steps.map((s, idx) => {
        const isChoice = s.type === 'buttons' || s.type === 'list' || s.type === 'multi';
        const isComplete = s.type === 'complete';
        if (!isComplete) qNumber++;
        const thisStepNum = qNumber;
        const advOpen = !!s._advOpen;
        const varChips = getAvailableVarsForStep(steps, idx);

        let bodyHtml = '';
        if (s.type === 'text') {
          bodyHtml = `<div class="gf-text-preview">Free-text reply (Customer types their answer directly in WhatsApp)</div>`;
        } else if (s.type === 'calendar_slot') {
          bodyHtml = `<div class="gf-text-preview" style="border-color:#a7f3d0;background:#ecfdf5;color:#065f46;"><strong>📅 Live In-Chat Google Calendar Booker:</strong> Shows real free Dates &amp; Time Slots inside WhatsApp without opening an external browser, creates the Google Calendar event + Meet link, and prevents double-booking.</div>`;
        } else if (isChoice) {
          const opts = s.options || [];
          const hasLongOpt = opts.some(o => (o.title || '').trim().length > (s.type === 'buttons' ? 20 : 24));
          const exceedsInteractive = (s.type === 'buttons' && (opts.length > 3 || hasLongOpt)) || (s.type === 'list' && (opts.length > 10 || hasLongOpt));
          bodyHtml = `
            <div style="margin-top:8px;">
              ${opts.map((o, oIdx) => `
                <div class="gf-opt-row">
                  <span class="gf-opt-bullet">${s.type === 'multi' ? '☑' : (s.type === 'buttons' ? '○' : (oIdx + 1) + '.')}</span>
                  <input type="text" class="gf-opt-input" maxlength="120" value="${esc(o.title)}" placeholder="Option ${oIdx + 1}" oninput="updateOptTitle(${idx}, ${oIdx}, this.value)" />
                  <div style="display:flex;gap:3px;align-items:center;">
                    ${oIdx > 0 ? `<button type="button" class="gf-opt-remove" title="Move option up" onclick="moveStepOption(${idx}, ${oIdx}, -1)" style="font-size:12px;">↑</button>` : ''}
                    ${oIdx < opts.length - 1 ? `<button type="button" class="gf-opt-remove" title="Move option down" onclick="moveStepOption(${idx}, ${oIdx}, 1)" style="font-size:12px;">↓</button>` : ''}
                    ${opts.length > 1 ? `<button type="button" class="gf-opt-remove" title="Remove option" onclick="removeStepOption(${idx}, ${oIdx})">×</button>` : ''}
                  </div>
                </div>
              `).join('')}
              <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-top:6px;">
                <button type="button" class="gf-add-opt" style="margin-top:0;" onclick="addStepOption(${idx})">
                  <span>+</span> Add option <span style="color:var(--muted);font-weight:400;">(${opts.length} options)</span>
                </button>
                ${opts.length > 1 ? `<button type="button" class="btn-outline" style="padding:3px 9px;font-size:11px;" onclick="sortStepOptions(${idx})">Sort A–Z</button>` : ''}
              </div>
              ${s.type === 'multi' ? `<div style="font-size:11px;color:var(--primary);margin-top:6px;">Customers can pick multiple options by replying e.g. <strong>1, 3</strong>.</div>` : (exceedsInteractive ? `<div style="font-size:11px;color:#0284c7;margin-top:6px;">Note: WhatsApp interactive ${s.type === 'buttons' ? 'buttons allow up to 3 short options (≤20 chars)' : 'lists allow up to 10 options (≤24 chars)'} — this step will automatically send as a numbered WhatsApp text menu so no text gets cut off.</div>` : '')}
            </div>`;
        } else if (isComplete) {
          bodyHtml = `
            <div style="font-size:11.5px;color:#065f46;background:#ecfdf5;border:1px solid #a7f3d0;padding:8px 11px;border-radius:8px;margin-top:8px;">
              🏁 <strong>End-of-Flow WhatsApp Message:</strong> Sent automatically after the customer finishes the final step, and marks the lead <strong>Completed</strong>.${hasCalendarInFlow ? ' The generated <strong>Google Meet link</strong> is included automatically.' : ''}
            </div>
            <div class="form-grid-2" style="margin-top:10px;">
              <div>
                <label class="field-label">Optional Link Button Label (Max 20 chars)</label>
                <input type="text" class="field-input" style="background:#fff;" maxlength="20" value="${esc(s.cta_label || '')}" placeholder="e.g. Visit Website" oninput="updateStepFieldLive(${idx}, 'cta_label', this.value)" />
              </div>
              <div>
                <label class="field-label">Optional Link Button URL (Website / Payment / Brochure)</label>
                <input type="url" class="field-input" style="background:#fff;" value="${esc(s.cta_url || '')}" placeholder="https://..." oninput="updateStepFieldLive(${idx}, 'cta_url', this.value)" />
              </div>
            </div>
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;margin-top:10px;cursor:pointer;color:#334155;">
              <input type="checkbox" ${s.include_social ? 'checked' : ''} onchange="updateStepFieldLive(${idx}, 'include_social', this.checked)" />
              <span>Append Brand Website &amp; Social Media Links (configured in Admin Settings)</span>
            </label>`;
        }

        let advHtml = '';
        if (!isComplete && advOpen) {
          const opts = s.options || [];
          advHtml = `
            <div class="gf-adv-box">
              <div class="form-grid-2">
                ${s.type === 'list' ? `
                <div>
                  <label class="field-label">WhatsApp Menu Button Label (Max 20 chars)</label>
                  <input type="text" class="field-input" style="background:#fff;" maxlength="20" value="${esc(s.button_label || 'Choose Option')}" oninput="updateStepFieldLive(${idx}, 'button_label', this.value)" />
                </div>` : ''}
                <div>
                  <label class="field-label">After Answering, Go To</label>
                  <select class="field-select" style="background:#fff;" onchange="updateStepField(${idx}, 'next_step', this.value)">${stepJumpOptions(idx, s.next_step || '')}</select>
                </div>
                ${s.type !== 'calendar_slot' ? `
                <div>
                  <label class="field-label">Save Answer To (CRM &amp; Google Sheet)</label>
                  <select class="field-select" style="background:#fff;" onchange="updateStepField(${idx}, 'save_to', this.value); renderEditorSteps();">${buildCrmFieldOptionsHtml(s)}</select>
                </div>` : ''}
              </div>
              ${isChoice && opts.length ? `
                <div style="margin-top:10px;font-size:11.5px;color:var(--primary);font-weight:600;">Per-Option Conditional Branching &amp; Reaction Reply:</div>
                ${opts.map((o, oIdx) => `
                  <div class="gf-adv-opt-row">
                    <span style="font-size:12px;color:var(--text);font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(o.title)}</span>
                    <input type="text" class="field-input" style="background:#fff;padding:6px 9px;font-size:12px;" value="${esc(o.reaction || '')}" placeholder="Instant bot reaction line (optional)" onchange="updateOptField(${idx}, ${oIdx}, 'reaction', this.value)" />
                    <select class="field-select" style="background:#fff;padding:6px 8px;font-size:12px;" onchange="updateOptField(${idx}, ${oIdx}, 'next_step', this.value)">${stepJumpOptions(idx, o.next_step || '')}</select>
                  </div>
                `).join('')}
              ` : ''}
            </div>`;
        }

        const canMoveUp = !isComplete && idx > 0;
        const canMoveDown = !isComplete && idx < (questionStepsCount - 1);

        return `
          <div class="gf-card ${idx === activePreviewStepIdx ? 'gf-active' : ''}" onclick="selectPreviewStep(${idx})" style="${isComplete ? 'border-left:4px solid var(--primary);' : ''}">
            <div class="gf-q-badge">
              <span class="pill" style="${isComplete ? 'background:#065f46;color:#fff;' : ''}">${isComplete ? 'End' : 'Step ' + thisStepNum}</span>
              <input type="text" class="gf-short-title" value="${esc(s.title)}" placeholder="${isComplete ? 'Closing Message Label' : 'Column / Step Label (e.g. Industry)'}" onchange="updateStepField(${idx}, 'title', this.value); renderEditorSteps();" />
            </div>

            <div class="gf-top-row">
              <textarea id="msgArea_${idx}" class="field-textarea" placeholder="${isComplete ? 'Type your final WhatsApp confirmation / closing message...' : 'Type the WhatsApp question sent to the customer...'}" oninput="updateStepFieldLive(${idx}, 'message', this.value)">${esc(s.message || '')}</textarea>
              <div>
                ${isComplete ? `
                  <div style="padding:9px 12px;border:1px solid #a7f3d0;border-radius:10px;background:#ecfdf5;color:#065f46;font-size:12.5px;font-weight:600;">
                    🏁 Closing Message (End of Chat)
                  </div>
                ` : `
                  <select class="field-select" style="background:#fff;" onchange="changeStepType(${idx}, this.value)">
                    <option value="text" ${s.type === 'text' ? 'selected' : ''}>Text Question (Free Reply)</option>
                    <option value="buttons" ${s.type === 'buttons' ? 'selected' : ''}>Quick Buttons (1–3 Taps)</option>
                    <option value="list" ${s.type === 'list' ? 'selected' : ''}>Dropdown Menu (List)</option>
                    <option value="multi" ${s.type === 'multi' ? 'selected' : ''}>Multi-Select (Pick Many)</option>
                    <option value="calendar_slot" ${s.type === 'calendar_slot' ? 'selected' : ''}>Calendar Slot Booker (In-Chat)</option>
                  </select>
                `}
                <div class="var-chips">
                  ${varChips.map(vc => `<button type="button" class="var-chip" title="${esc(vc.tip)}" onclick="insertVar(${idx}, '${vc.token}')">${esc(vc.label)}</button>`).join('')}
                </div>
              </div>
            </div>

            ${bodyHtml}
            ${advHtml}

            <div class="gf-footer">
              <div>
                ${!isComplete ? `<button type="button" class="btn-outline" style="padding:5px 10px;font-size:11.5px;" onclick="toggleStepAdv(${idx})">${advOpen ? 'Hide Branching &amp; CRM Mapping' : 'Branching &amp; CRM Mapping'}</button>` : '<span style="font-size:11.5px;color:var(--muted);">Always stays at the end of the flow</span>'}
              </div>
              <div style="display:flex;gap:6px;align-items:center;">
                ${canMoveUp ? `<button type="button" class="btn-outline" style="padding:4px 9px;" title="Move Up" onclick="moveStep(${idx}, -1)">↑</button>` : ''}
                ${canMoveDown ? `<button type="button" class="btn-outline" style="padding:4px 9px;" title="Move Down" onclick="moveStep(${idx}, 1)">↓</button>` : ''}
                ${!isComplete ? `<button type="button" class="btn-outline" style="padding:4px 9px;" title="Duplicate Step" onclick="duplicateStep(${idx})">Duplicate</button>` : ''}
                ${steps.length > 1 ? `<button type="button" class="btn-danger" style="padding:4px 9px;" title="Delete" onclick="deleteStep(${idx})">Delete</button>` : ''}
              </div>
            </div>
          </div>`;
      }).join('');

      renderWaPhonePreview();
    }

    window.updateStepField = (idx, key, val) => { editingWorkflow.steps[idx][key] = val; };
    window.updateStepFieldLive = (idx, key, val) => {
      editingWorkflow.steps[idx][key] = val;
      activePreviewStepIdx = idx;
      renderWaPhonePreview();
    };
    window.updateOptTitle = (sIdx, oIdx, val) => {
      const opt = editingWorkflow.steps[sIdx].options[oIdx];
      const wasMatching = !opt.value || opt.value === opt.title;
      opt.title = val;
      if (wasMatching) opt.value = val;
      activePreviewStepIdx = sIdx;
      renderWaPhonePreview();
    };
    window.updateOptField = (sIdx, oIdx, key, val) => { editingWorkflow.steps[sIdx].options[oIdx][key] = val; };
    window.toggleStepAdv = (idx) => {
      editingWorkflow.steps[idx]._advOpen = !editingWorkflow.steps[idx]._advOpen;
      renderEditorSteps();
    };
    window.duplicateStep = (idx) => {
      const orig = editingWorkflow.steps[idx];
      if (!orig || orig.type === 'complete') return;
      if (orig.type === 'calendar_slot') {
        showToast('Only one Calendar Slot Booker step is needed per flow.');
        return;
      }
      const clone = JSON.parse(JSON.stringify(orig));
      const newId = 'q_' + String(Date.now()).slice(-5);
      clone.id = newId;
      clone.title = (clone.title || 'Step') + ' (Copy)';
      // Give duplicated question its own unique storage key so it never overwrites the original step's answer!
      clone.save_to = 'qualification.' + newId;
      editingWorkflow.steps.splice(idx + 1, 0, clone);
      activePreviewStepIdx = idx + 1;
      renderEditorSteps();
    };

    window.insertVar = (idx, token) => {
      const ta = document.getElementById(`msgArea_${idx}`);
      if (!ta) return;
      const start = ta.selectionStart ?? ta.value.length;
      ta.value = ta.value.slice(0, start) + token + ta.value.slice(ta.selectionEnd ?? start);
      editingWorkflow.steps[idx].message = ta.value;
      ta.focus();
      renderWaPhonePreview();
    };

    window.changeStepType = (idx, newType) => {
      const step = editingWorkflow.steps[idx];
      if (newType === 'calendar_slot' && editingWorkflow.steps.some((st, i) => i !== idx && st.type === 'calendar_slot')) {
        showToast('This flow already has a Calendar Slot Booker step.');
        renderEditorSteps();
        return;
      }
      step.type = newType;
      if (newType === 'calendar_slot') {
        step.save_to = 'qualification.appointment_slot';
        editingWorkflow.reminder_enabled = true;
        const chk = document.getElementById('wfReminderEnabled');
        if (chk) chk.checked = true;
      } else if (step.save_to === 'qualification.appointment_slot') {
        step.save_to = 'qualification.' + step.id;
      }
      if ((newType === 'buttons' || newType === 'list' || newType === 'multi') && (!step.options || !step.options.length)) {
        step.options = [
          { id: step.id + '_1', title: 'Option 1', desc: '', value: 'Option 1', reaction: '', next_step: '' },
          { id: step.id + '_2', title: 'Option 2', desc: '', value: 'Option 2', reaction: '', next_step: '' },
        ];
      }
      renderEditorSteps();
    };

    window.addStepOption = (idx) => {
      const step = editingWorkflow.steps[idx];
      if (!step.options) step.options = [];
      const n = step.options.length + 1;
      step.options.push({ id: step.id + '_opt_' + Date.now() + '_' + n, title: 'Option ' + n, desc: '', value: 'Option ' + n, reaction: '', next_step: '' });
      renderEditorSteps();
    };

    window.moveStepOption = (sIdx, oIdx, dir) => {
      const opts = editingWorkflow.steps[sIdx]?.options;
      if (!opts) return;
      const target = oIdx + dir;
      if (target < 0 || target >= opts.length) return;
      [opts[oIdx], opts[target]] = [opts[target], opts[oIdx]];
      renderEditorSteps();
    };

    window.sortStepOptions = (sIdx) => {
      const opts = editingWorkflow.steps[sIdx]?.options;
      if (!opts || opts.length < 2) return;
      opts.sort((a, b) => String(a.title || '').localeCompare(String(b.title || ''), undefined, { sensitivity: 'base' }));
      renderEditorSteps();
      showToast('Options sorted A–Z!');
    };

    window.removeStepOption = (sIdx, oIdx) => {
      if ((editingWorkflow.steps[sIdx].options || []).length <= 1) {
        showToast('Choice steps need at least 1 option.');
        return;
      }
      editingWorkflow.steps[sIdx].options.splice(oIdx, 1);
      renderEditorSteps();
    };

    window.addEditorStep = (type) => {
      const steps = editingWorkflow.steps;
      if (type === 'complete') {
        const existingClosingIdx = steps.findIndex(s => s.type === 'complete');
        if (existingClosingIdx !== -1) {
          selectPreviewStep(existingClosingIdx);
          const cards = document.querySelectorAll('#editorStepsContainer .gf-card');
          if (cards[existingClosingIdx]) cards[existingClosingIdx].scrollIntoView({ behavior: 'smooth', block: 'center' });
          showToast('Closing Message is already at the bottom of this flow!');
          return;
        }
      }
      if (type === 'calendar_slot') {
        const existingCalIdx = steps.findIndex(s => s.type === 'calendar_slot');
        if (existingCalIdx !== -1) {
          selectPreviewStep(existingCalIdx);
          const cards = document.querySelectorAll('#editorStepsContainer .gf-card');
          if (cards[existingCalIdx]) cards[existingCalIdx].scrollIntoView({ behavior: 'smooth', block: 'center' });
          showToast('This flow already has a Calendar Slot step!');
          return;
        }
      }

      const qNum = steps.filter(s => s.type !== 'complete').length + 1;
      const newId = (type === 'complete' ? 'end_' : 'q_') + (steps.length + 1) + '_' + String(Date.now()).slice(-4);
      const newStep = (type === 'complete') ? {
        id: newId, title: 'Closing Message', type: 'complete',
        message: 'Thank you, *{first_name}*! Our *{brand}* team has received your details and will be in touch shortly.',
        cta_label: '', cta_url: '', include_social: false,
      } : (type === 'calendar_slot') ? {
        id: newId, title: 'Book Appointment Slot', type: 'calendar_slot',
        save_to: 'qualification.appointment_slot',
        message: "Awesome, *{first_name}*! 🎉 Let's schedule your *1-on-1 Call* right here on WhatsApp.\n\nPlease select a convenient *Date* below:",
        button_label: 'Select Date', section_title: 'Available Dates',
        options: [],
        next_step: '',
      } : {
        id: newId, title: 'Step ' + qNum, type: type,
        save_to: 'qualification.' + newId,
        message: '',
        button_label: 'Choose Option', section_title: 'Options',
        options: type === 'text' ? [] : [
          { id: newId + '_1', title: 'Option 1', desc: '', value: 'Option 1', reaction: '', next_step: '' },
          { id: newId + '_2', title: 'Option 2', desc: '', value: 'Option 2', reaction: '', next_step: '' },
        ],
        next_step: '',
      };

      if (type === 'calendar_slot') {
        editingWorkflow.reminder_enabled = true;
        const chk = document.getElementById('wfReminderEnabled');
        if (chk) chk.checked = true;
      }

      const endIdx = (type !== 'complete') ? steps.findIndex(s => s.type === 'complete') : -1;
      if (endIdx !== -1) {
        steps.splice(endIdx, 0, newStep);
        activePreviewStepIdx = endIdx;
      } else {
        steps.push(newStep);
        activePreviewStepIdx = steps.length - 1;
      }
      renderEditorSteps();
    };

    window.moveStep = (idx, dir) => {
      const arr = editingWorkflow.steps;
      if (!arr[idx] || arr[idx].type === 'complete') return;
      const target = idx + dir;
      if (target < 0 || target >= arr.length || arr[target].type === 'complete') return;
      [arr[idx], arr[target]] = [arr[target], arr[idx]];
      activePreviewStepIdx = target;
      renderEditorSteps();
    };

    window.deleteStep = (idx) => {
      const isClosing = editingWorkflow.steps[idx]?.type === 'complete';
      if (!confirm(isClosing ? 'Remove the Closing Message from this flow?' : 'Delete this step?')) return;
      editingWorkflow.steps.splice(idx, 1);
      activePreviewStepIdx = Math.max(0, idx - 1);
      renderEditorSteps();
    };

    window.saveCurrentWorkflow = async () => {
      normalizeEditingWorkflowSteps();
      editingWorkflow.name = document.getElementById('wfNameInput').value.trim();
      editingWorkflow.description = document.getElementById('wfDescInput').value.trim();
      editingWorkflow.keywords = document.getElementById('wfKeywordsInput').value.split(',').map(s => s.trim()).filter(Boolean);
      editingWorkflow.ad_ids = document.getElementById('wfAdIdsInput').value.split(',').map(s => s.trim()).filter(Boolean);
      const hasCal = (editingWorkflow.steps || []).some(s => s.type === 'calendar_slot');
      editingWorkflow.reminder_enabled = hasCal && !!document.getElementById('wfReminderEnabled')?.checked;
      editingWorkflow.reminder_minutes = Math.max(5, Math.min(10080, parseInt(document.getElementById('wfReminderMins')?.value || '60', 10) || 60));
      editingWorkflow.reminder_message = document.getElementById('wfReminderMsgInput')?.value.trim() || '';
      editingWorkflow.reminder_template_name = document.getElementById('wfReminderTplName')?.value.trim() || '';
      editingWorkflow.reminder_template_lang = document.getElementById('wfReminderTplLang')?.value.trim() || 'en';
      editingWorkflow.drip_enabled = !!document.getElementById('wfDripEnabled')?.checked;
      editingWorkflow.drip_quiet_start = Math.max(0, Math.min(23, parseInt(document.getElementById('wfDripQuietStart')?.value || '9', 10) || 9));
      editingWorkflow.drip_quiet_end = Math.max(1, Math.min(24, parseInt(document.getElementById('wfDripQuietEnd')?.value || '20', 10) || 20));

      if (!editingWorkflow.name) {
        showToast('Flow Name is required');
        document.getElementById('wfNameInput').focus();
        return;
      }
      if (!editingWorkflow.is_default && editingWorkflow.keywords.length === 0 && editingWorkflow.ad_ids.length === 0) {
        showToast('Add at least one Trigger Keyword or Meta Ad ID so customers can start this flow');
        document.getElementById('wfKeywordsInput').focus();
        return;
      }
      if (!editingWorkflow.steps || editingWorkflow.steps.length === 0) {
        showToast('Add at least one step to this flow');
        return;
      }

      for (let i = 0; i < editingWorkflow.steps.length; i++) {
        const st = editingWorkflow.steps[i];
        const stepLabel = st.type === 'complete' ? 'Closing Message' : `Step ${i + 1} (${st.title || 'Untitled'})`;
        if (!String(st.message || '').trim()) {
          selectPreviewStep(i);
          showToast(`${stepLabel}: WhatsApp message cannot be empty`);
          document.getElementById(`msgArea_${i}`)?.focus();
          return;
        }
        if (st.type === 'buttons' || st.type === 'list' || st.type === 'multi') {
          const validOpts = (st.options || []).filter(o => String(o.title || '').trim() !== '');
          if (validOpts.length === 0) {
            selectPreviewStep(i);
            showToast(`${stepLabel}: Add at least one option`);
            return;
          }
        }
        if (st.type === 'complete') {
          const rawUrl = String(st.cta_url || '').trim();
          const rawLbl = String(st.cta_label || '').trim();
          if (rawUrl && !/^https?:\/\//i.test(rawUrl)) {
            st.cta_url = 'https://' + rawUrl;
          }
          if (rawLbl && !st.cta_url) {
            selectPreviewStep(i);
            showToast('Closing Message: Enter a Button URL or clear the Button Label');
            return;
          }
        }
      }

      const res = await fetch('./dashboard?api=save_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ workflow: editingWorkflow }),
      });
      const json = await res.json();
      if (json.ok) {
        allWorkflows = json.workflows;
        editingWorkflow = JSON.parse(JSON.stringify(json.workflow));
        renderWorkflows();
        renderEditorSteps();
        showToast('Flow saved & published live!');
      } else {
        showToast(json.error || 'Save failed');
      }
    };

    window.toggleWfEnabled = async (id, enabled) => {
      const res = await fetch('./dashboard?api=toggle_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, mode: 'enabled', enabled }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); renderDashboard(); showToast(enabled ? 'Workflow enabled' : 'Workflow paused'); }
    };

    window.setDefaultWf = async (id) => {
      const res = await fetch('./dashboard?api=toggle_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, mode: 'set_default' }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); showToast('Default workflow updated'); }
    };

    window.duplicateWf = async (id) => {
      const res = await fetch('./dashboard?api=duplicate_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); showToast('Workflow duplicated!'); }
    };

    window.deleteWf = async (id) => {
      if (!confirm('Delete this workflow? Existing chat logs will remain safe.')) return;
      const res = await fetch('./dashboard?api=delete_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); renderDashboard(); showToast('Workflow deleted'); }
    };

    // ==================== ICE BREAKERS API ====================
    window.loadIceBreakers = async () => {
      const statusEl = document.getElementById('ibStatusMsg');
      statusEl.textContent = 'Checking live WhatsApp settings...';
      try {
        const res = await fetch('./dashboard?api=get_ice_breakers');
        const json = await res.json();
        const cfg = json.data?.conversational_automation;
        if (cfg) {
          document.getElementById('ibWelcomeCheck').checked = !!cfg.enable_welcome_message;
          const prompts = cfg.prompts || [];
          [1, 2, 3, 4].forEach(i => {
            if (prompts[i - 1] !== undefined) document.getElementById(`ibPrompt${i}`).value = prompts[i - 1];
          });
          statusEl.textContent = 'Loaded current settings from live WhatsApp number.';
        } else {
          statusEl.textContent = 'Ready to configure Ice Breakers for +91 79044 49342.';
        }
      } catch {
        statusEl.textContent = 'Could not load settings.';
      }
    };

    window.saveIceBreakers = async () => {
      const statusEl = document.getElementById('ibStatusMsg');
      statusEl.textContent = 'Saving to Meta WhatsApp Cloud API...';
      const prompts = [1, 2, 3, 4].map(i => document.getElementById(`ibPrompt${i}`).value.trim()).filter(Boolean);
      const enable_welcome = document.getElementById('ibWelcomeCheck').checked;
      const res = await fetch('./dashboard?api=set_ice_breakers', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ prompts, enable_welcome }),
      });
      const json = await res.json();
      if (json.ok) {
        statusEl.textContent = 'Ice Breakers & Auto-Welcome activated live on +91 79044 49342!';
        showToast('Ice Breakers live!');
      } else {
        statusEl.textContent = json.error || 'Could not update Ice Breakers';
      }
    };

    window.loadAlertSettings = async () => {
      try {
        const res = await fetch('./dashboard?api=alert_settings', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok && json.settings) {
          document.getElementById('alertAdminPhone').value = json.settings.admin_phone || '';
          document.getElementById('alertAdminEmail').value = json.settings.admin_email || '';
          document.getElementById('alertBookingCheck').checked = json.settings.notify_on_booking !== false;
          document.getElementById('alertPauseCheck').checked = !!json.settings.pause_at_limit;
        }
      } catch {}
    };

    window.saveAlertSettingsUI = async () => {
      const statusEl = document.getElementById('alertStatusMsg');
      statusEl.textContent = 'Saving alert & SMTP settings...';
      const fd = new FormData();
      fd.append('app_name', document.getElementById('brandAppName').value.trim());
      fd.append('sender_name', document.getElementById('brandSenderName').value.trim());
      fd.append('sender_email', document.getElementById('brandSenderEmail').value.trim());
      fd.append('smtp_host', document.getElementById('smtpHostInput').value.trim());
      fd.append('smtp_port', document.getElementById('smtpPortInput').value.trim() || '465');
      fd.append('smtp_user', document.getElementById('smtpUserInput').value.trim());
      const sp = document.getElementById('smtpPassInput').value;
      if (sp) fd.append('smtp_pass', sp);
      await fetch('./dashboard?api=save_branding', { method: 'POST', body: fd });

      const payload = {
        admin_phone: document.getElementById('alertAdminPhone').value.trim(),
        admin_email: document.getElementById('alertAdminEmail').value.trim(),
        notify_on_booking: document.getElementById('alertBookingCheck').checked,
        pause_at_limit: document.getElementById('alertPauseCheck').checked,
      };
      const res = await fetch('./dashboard?api=save_alert_settings', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const json = await res.json();
      if (json.ok) {
        document.getElementById('alertAdminPhone').value = json.settings.admin_phone || '';
        document.getElementById('smtpPassInput').value = '';
        statusEl.textContent = 'Saved! Email alerts enabled for new bookings + 800/950/1,000 limit milestones.';
        showToast('Alert settings saved!');
      } else {
        statusEl.textContent = 'Failed to save alert settings.';
      }
    };

    window.sendTestAlertUI = async () => {
      const statusEl = document.getElementById('alertStatusMsg');
      statusEl.textContent = 'Sending test alert...';
      const fd = new FormData();
      fd.append('app_name', document.getElementById('brandAppName').value.trim());
      fd.append('sender_name', document.getElementById('brandSenderName').value.trim());
      fd.append('sender_email', document.getElementById('brandSenderEmail').value.trim());
      fd.append('smtp_host', document.getElementById('smtpHostInput').value.trim());
      fd.append('smtp_port', document.getElementById('smtpPortInput').value.trim() || '465');
      fd.append('smtp_user', document.getElementById('smtpUserInput').value.trim());
      const sp = document.getElementById('smtpPassInput').value;
      if (sp) fd.append('smtp_pass', sp);
      await fetch('./dashboard?api=save_branding', { method: 'POST', body: fd });

      const payload = {
        admin_phone: document.getElementById('alertAdminPhone').value.trim(),
        admin_email: document.getElementById('alertAdminEmail').value.trim(),
        notify_on_booking: document.getElementById('alertBookingCheck').checked,
        pause_at_limit: document.getElementById('alertPauseCheck').checked,
      };
      const res = await fetch('./dashboard?api=test_alert', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const json = await res.json();
      statusEl.textContent = json.ok ? ('Test result: ' + (json.result || 'Done')) : 'Test alert failed.';
      showToast('Test alert triggered!');
    };

    window.loadAdminSettings = async () => {
      try {
        const res = await fetch('./dashboard?api=admin_settings', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok && json.brand) {
          brandConfig = { ...brandConfig, ...json.brand };
          document.getElementById('brandAppName').value = json.brand.app_name || 'ReachSkyline Booking';
          document.getElementById('brandBusinessName').value = json.brand.business_name || json.brand.app_name || 'Reach Skyline';
          document.getElementById('brandSenderName').value = json.brand.sender_name || 'ReachSkyline Booking';
          document.getElementById('brandSenderEmail').value = json.brand.sender_email || 'booking@reachskyline.com';
          document.getElementById('brandWebsiteUrl').value = json.brand.website_url ?? '';
          document.getElementById('brandInstagramUrl').value = json.brand.instagram_url ?? '';
          document.getElementById('brandLinkedinUrl').value = json.brand.linkedin_url ?? '';
          document.getElementById('brandFacebookUrl').value = json.brand.facebook_url ?? '';
          document.getElementById('brandYoutubeUrl').value = json.brand.youtube_url ?? '';
          const gsInp = document.getElementById('googleScriptUrlInput');
          if (gsInp) gsInp.value = json.brand.google_script_url || <?= json_encode(GOOGLE_SCRIPT_URL) ?>;
          const calInp = document.getElementById('calendarEmailInput');
          if (calInp) calInp.value = json.brand.calendar_email || '';
          document.getElementById('smtpHostInput').value = json.brand.smtp_host || '';
          document.getElementById('smtpPortInput').value = json.brand.smtp_port || 465;
          document.getElementById('smtpUserInput').value = json.brand.smtp_user || '';
          if (json.brand.smtp_pass_set) {
            document.getElementById('smtpPassInput').placeholder = 'Saved (enter new password to change)';
          }
          if (json.brand.smtp_host) {
            document.getElementById('smtpAdvBox').style.display = 'block';
          }
          if (json.logo_url) {
            document.getElementById('adminLogoPreview').src = json.logo_url;
            const prevLogo = document.getElementById('previewPhoneLogo');
            if (prevLogo) prevLogo.src = json.logo_url;
          }
        }
      } catch {}
    };

    window.copyAppsScriptCodeUI = async () => {
      try {
        const res = await fetch('./dashboard?api=apps_script_code', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok && json.code) {
          await navigator.clipboard.writeText(json.code);
          showToast('Full Apps Script code copied! Paste into Code.gs (Ctrl+V)');
        } else {
          showToast('Could not load Apps Script code.');
        }
      } catch {
        showToast('Copy failed — open google-apps-script-multi-tab.gs directly.');
      }
    };

    window.saveAndTestGoogleScriptUI = async () => {
      const statusEl = document.getElementById('googleScriptStatusMsg');
      const urlVal = document.getElementById('googleScriptUrlInput').value.trim();
      const calVal = document.getElementById('calendarEmailInput').value.trim();
      statusEl.style.color = 'var(--muted)';
      statusEl.textContent = 'Saving & testing Google Sheet, Calendar, Meet & Email connection...';
      try {
        const res = await fetch('./dashboard?api=test_google_script', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ google_script_url: urlVal, calendar_email: calVal }),
        });
        const json = await res.json();
        if (json.ok && json.info) {
          const inf = json.info;
          const meetTxt = inf.meetApiEnabled ? '✅ Google Meet API Active' : '⚠️ Enable "Google Calendar API" under Services (+) for auto Meet links';
          statusEl.style.color = inf.meetApiEnabled ? 'var(--primary)' : '#d97706';
          statusEl.textContent = `Connected! Sheet: "${inf.sheet || 'OK'}" • Calendar: "${inf.calendar || 'Primary'}" • ${meetTxt} • Daily Inbox Email Quota: ${inf.mailQuota ?? 'OK'}`;
          showToast('Google Calendar, Sheet & Direct Gmail connected!');
        } else {
          statusEl.style.color = '#dc2626';
          statusEl.textContent = json.error || 'Connection failed — check Web App URL & "Who has access: Anyone"';
        }
      } catch {
        statusEl.style.color = '#dc2626';
        statusEl.textContent = 'Network error verifying Google Web App URL.';
      }
    };

    window.saveBrandingUI = async () => {
      const statusEl = document.getElementById('brandStatusMsg');
      statusEl.textContent = 'Saving branding & social links...';
      const fd = new FormData();
      fd.append('app_name', document.getElementById('brandAppName').value.trim());
      fd.append('business_name', document.getElementById('brandBusinessName').value.trim());
      fd.append('sender_name', document.getElementById('brandSenderName').value.trim());
      fd.append('sender_email', document.getElementById('brandSenderEmail').value.trim());
      fd.append('website_url', document.getElementById('brandWebsiteUrl').value.trim());
      fd.append('instagram_url', document.getElementById('brandInstagramUrl').value.trim());
      fd.append('linkedin_url', document.getElementById('brandLinkedinUrl').value.trim());
      fd.append('facebook_url', document.getElementById('brandFacebookUrl').value.trim());
      fd.append('youtube_url', document.getElementById('brandYoutubeUrl').value.trim());
      const fileInp = document.getElementById('brandLogoInput');
      if (fileInp && fileInp.files && fileInp.files[0]) {
        fd.append('logo', fileInp.files[0]);
      }
      const res = await fetch('./dashboard?api=save_branding', { method: 'POST', body: fd });
      const json = await res.json();
      if (json.ok) {
        if (fileInp) fileInp.value = '';
        brandConfig = { ...brandConfig, ...json.brand };
        document.getElementById('sidebarBrandName').textContent = json.brand.app_name;
        document.title = json.brand.app_name;
        const prevBrandEl = document.getElementById('previewPhoneBrand');
        if (prevBrandEl) prevBrandEl.textContent = json.brand.business_name || json.brand.app_name;
        if (json.logo_url) {
          document.getElementById('sidebarBrandLogo').src = json.logo_url;
          document.getElementById('adminLogoPreview').src = json.logo_url;
          const prevLogo = document.getElementById('previewPhoneLogo');
          if (prevLogo) prevLogo.src = json.logo_url;
          const emptyLogo = document.getElementById('emptyInboxLogo');
          if (emptyLogo) emptyLogo.src = json.logo_url;
        }
        if (editingWorkflow) renderWaPhonePreview();
        statusEl.textContent = 'Branding, logo & social links updated across dashboard, bot & emails!';
        showToast('Branding updated!');
      } else {
        statusEl.textContent = json.error || 'Could not update branding.';
      }
    };

    window.resetLogoUI = async () => {
      const fd = new FormData();
      fd.append('app_name', document.getElementById('brandAppName').value.trim());
      fd.append('sender_name', document.getElementById('brandSenderName').value.trim());
      fd.append('sender_email', document.getElementById('brandSenderEmail').value.trim());
      fd.append('reset_logo', '1');
      const res = await fetch('./dashboard?api=save_branding', { method: 'POST', body: fd });
      const json = await res.json();
      if (json.ok && json.logo_url) {
        document.getElementById('sidebarBrandLogo').src = json.logo_url;
        document.getElementById('adminLogoPreview').src = json.logo_url;
        showToast('Logo reset to default!');
      }
    };

    window.changePasswordUI = async () => {
      const statusEl = document.getElementById('pwdStatusMsg');
      statusEl.style.color = 'var(--primary)';
      statusEl.textContent = 'Updating password...';
      const payload = {
        current_password: document.getElementById('pwdCurrentInput').value,
        new_password: document.getElementById('pwdNewInput').value,
        confirm_password: document.getElementById('pwdConfirmInput').value,
      };
      const res = await fetch('./dashboard?api=change_password', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const json = await res.json();
      if (json.ok) {
        document.getElementById('pwdCurrentInput').value = '';
        document.getElementById('pwdNewInput').value = '';
        document.getElementById('pwdConfirmInput').value = '';
        statusEl.textContent = json.message || 'Password updated!';
        showToast('Password updated!');
      } else {
        statusEl.style.color = '#dc2626';
        statusEl.textContent = json.error || 'Failed to update password.';
      }
    };

    window.renderRemindersQueue = (json) => {
      const healthEl = document.getElementById('reminderEngineHealth');
      const boxEl = document.getElementById('reminderQueueBox');
      if (!healthEl || !boxEl) return;

      const cs = json?.cron_status || {};
      if (cs.last_run_at) {
        healthEl.innerHTML = `<span style="color:var(--primary);font-weight:700;">● Auto-Checker Active</span> &nbsp;•&nbsp; Last checked: <strong>${esc(formatTime(cs.last_run_at))}</strong> (${esc(cs.last_source || 'cron')}) &nbsp;•&nbsp; Checked: ${cs.checked || 0}, Sent: ${cs.sent || 0}, Failed: ${cs.failed || 0}`;
      } else {
        healthEl.innerHTML = `<span style="color:#d97706;font-weight:700;">⚠ Reminder Cron Not Run Automatically Yet</span> — Click <strong>Run Reminders Now</strong> or add the cPanel Cron / cron-job.org URL below so reminders trigger even when the dashboard is closed.`;
      }

      const q = Array.isArray(json?.queue) ? json.queue : [];
      const dq = Array.isArray(json?.drip_queue) ? json.drip_queue : [];

      const statusBadge = (s) => {
        if (s === 'sent' || s === 'completed_touches') return `<span class="badge badge-done">${s === 'sent' ? 'Sent' : 'All Sent'}</span>`;
        if (s === 'due_now') return `<span class="badge badge-prog">Due Now</span>`;
        if (s === 'scheduled') return `<span class="badge badge-prog">Scheduled</span>`;
        if (s === 'quiet_hours') return `<span class="badge badge-call">Quiet Hours (9–20 IST)</span>`;
        if (s === 'cold_expired') return `<span class="badge badge-cold">Auto-Tagged Cold</span>`;
        if (s === 'failed') return `<span class="badge" style="background:#fee2e2;color:#b91c1c;">Failed</span>`;
        if (s === 'skipped_off' || s === 'limit_paused') return `<span class="badge badge-paused">Paused / OFF</span>`;
        return `<span class="badge badge-paused">Missed &gt;2h</span>`;
      };

      const bookingHtml = !q.length
        ? `<div style="font-size:12px;color:var(--muted);padding:10px 12px;border:1px dashed var(--border);border-radius:10px;margin-bottom:12px;">No booked calendar slots recorded yet. Once a customer picks a date &amp; time in WhatsApp chat, their scheduled reminder appears here.</div>`
        : `
          <div style="font-size:12px;font-weight:700;margin-bottom:6px;">Scheduled Booking Reminders (${q.length})</div>
          <div style="display:flex;flex-direction:column;gap:8px;max-height:240px;overflow-y:auto;margin-bottom:14px;">
            ${q.map(item => `
              <div style="border:1px solid var(--border);border-radius:10px;padding:10px 12px;background:#fff;display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;">
                <div style="min-width:200px;flex:1;">
                  <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <strong style="font-size:13px;">${esc(item.name)}</strong>
                    <span style="font-size:11.5px;color:var(--muted);">+${esc(item.phone)}</span>
                    ${statusBadge(item.status)}
                  </div>
                  <div style="font-size:12px;margin-top:4px;color:var(--text);">Slot: <strong>${esc(item.slot_label)}</strong> &nbsp;•&nbsp; Mode: ${esc(item.window_mode)}</div>
                  <div style="font-size:11.5px;margin-top:2px;color:${item.status === 'failed' ? '#b91c1c' : 'var(--muted)'};">${esc(item.reason || '')}</div>
                </div>
                ${item.status !== 'sent' ? `<button type="button" class="btn-outline" style="padding:5px 10px;font-size:11.5px;" onclick="runRemindersNowUI('${esc(item.booking_id)}')">Send Now</button>` : ''}
              </div>
            `).join('')}
          </div>`;

      const dripHtml = !dq.length
        ? `<div style="font-size:12px;color:var(--muted);padding:10px 12px;border:1px dashed var(--border);border-radius:10px;">No mid-flow drop-off leads waiting for follow-up right now. Leads who stop before booking automatically enter the ₹0 Free-Window Drip Queue here.</div>`
        : `
          <div style="font-size:12px;font-weight:700;margin-bottom:6px;">Drop-Off Follow-Up Drip Queue — ₹0 Free Window (${dq.length})</div>
          <div style="display:flex;flex-direction:column;gap:8px;max-height:240px;overflow-y:auto;">
            ${dq.map(item => `
              <div style="border:1px solid var(--border);border-radius:10px;padding:10px 12px;background:#fff;display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;">
                <div style="min-width:200px;flex:1;">
                  <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <strong style="font-size:13px;">${esc(item.name)}</strong>
                    <span style="font-size:11.5px;color:var(--muted);">+${esc(item.phone)}</span>
                    ${statusBadge(item.status)}
                    <span class="badge badge-wf">Drip ${item.drip_stage}/${item.max_touches}</span>
                  </div>
                  <div style="font-size:12px;margin-top:4px;color:var(--text);">Paused at: <strong>${esc(item.current_step)}</strong> &nbsp;•&nbsp; ${esc(item.window_mode)}</div>
                  <div style="font-size:11.5px;margin-top:2px;color:${item.status === 'failed' ? '#b91c1c' : 'var(--muted)'};">${esc(item.reason || '')}</div>
                </div>
                ${(item.status === 'scheduled' || item.status === 'due_now' || item.status === 'quiet_hours') ? `<button type="button" class="btn-outline" style="padding:5px 10px;font-size:11.5px;" onclick="runDripFollowUpNowUI('${esc(item.phone)}')">Send Follow-Up Now</button>` : ''}
              </div>
            `).join('')}
          </div>`;

      boxEl.innerHTML = bookingHtml + dripHtml;
    };

    window.loadRemindersStatus = async () => {
      try {
        const res = await fetch('./dashboard?api=reminders_status', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok) renderRemindersQueue(json);
      } catch {}
    };

    window.runRemindersNowUI = async (forceBookingId = '', forceDripPhone = '') => {
      const healthEl = document.getElementById('reminderEngineHealth');
      if (healthEl) healthEl.textContent = (forceBookingId || forceDripPhone) ? 'Sending WhatsApp message now...' : 'Running due reminders & drop-off follow-ups check...';
      try {
        const res = await fetch('./dashboard?api=run_reminders', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ booking_id: forceBookingId || '', drip_phone: forceDripPhone || '' }),
        });
        const json = await res.json();
        if (json.ok) {
          await loadRemindersStatus();
          fetchChats();
          if (json.sent > 0) {
            showToast(`Sent ${json.sent} message(s)!`);
          } else if (json.failed > 0) {
            showToast('Send failed — check status in queue!');
          } else {
            showToast('Checked bookings & drop-off leads — none due right now.');
          }
        }
      } catch {
        showToast('Could not run reminder check.');
      }
    };

    window.runDripFollowUpNowUI = (phone) => runRemindersNowUI('', phone);

    window.clearAllChatsUI = async () => {
      if (!confirm('Delete ALL stored customer chats and test bookings from the database? Your Chatbot Flows and Settings will NOT be deleted.')) {
        return;
      }
      const statusEl = document.getElementById('clearChatsStatusMsg');
      const resetUsage = !!document.getElementById('clearUsageCheck')?.checked;
      if (statusEl) { statusEl.style.color = 'var(--muted)'; statusEl.textContent = 'Clearing stored chats & bookings...'; }
      try {
        const res = await fetch('./dashboard?api=clear_all_chats', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ reset_usage: resetUsage }),
        });
        const json = await res.json();
        if (json.ok) {
          allChats = [];
          activePhoneKey = null;
          activeChatDetail = null;
          if (statusEl) {
            statusEl.style.color = 'var(--primary)';
            statusEl.textContent = `Cleared ${json.deleted_chats || 0} stored chat(s) & all test bookings! Ready for fresh live test.`;
          }
          showToast(`Cleared ${json.deleted_chats || 0} chats!`);
          fetchChats();
          fetchWorkflows();
          loadRemindersStatus();
        } else {
          if (statusEl) { statusEl.style.color = '#b91c1c'; statusEl.textContent = 'Failed to clear chats.'; }
        }
      } catch {
        if (statusEl) { statusEl.style.color = '#b91c1c'; statusEl.textContent = 'Network error clearing chats.'; }
      }
    };

    window.togglePwdEye = (btn) => {
      const inp = btn.parentElement.querySelector('input');
      if (!inp) return;
      const show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.setAttribute('title', show ? 'Hide password' : 'Show password');
      btn.innerHTML = show
        ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>'
        : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    };

    // Initial Load + Live Polling
    fetchChats();
    fetchWorkflows();
    setInterval(() => {
      fetchChats();
      if (activePhoneKey) fetchSingleChat(activePhoneKey, false);
    }, 4000);
  </script>
<?php endif; ?>
</body>
</html>
