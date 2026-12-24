<?php
/**
 * Reach Skyline — Dynamic Official Meta WhatsApp Cloud API Webhook Engine
 * Endpoint: https://reachskyline.com/chat-session/whatsapp-webhook.php
 *
 * Reads all workflows, questions, options, branching rules, and final CTAs
 * dynamically from wa_sessions/workflows.json (managed via wa-inbox.php Dashboard).
 */

// ==================== CONFIGURATION & WORKFLOW STORE ====================
require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-workflows.php';
require_once __DIR__ . '/wa-usage.php';
if (!defined('WA_REMINDERS_LIB_ONLY')) {
    define('WA_REMINDERS_LIB_ONLY', true);
}
require_once __DIR__ . '/wa-reminders.php';

// ==================== 1. WEBHOOK VERIFICATION (GET) ====================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';

    if ($mode === 'subscribe' && $token === WA_VERIFY_TOKEN) {
        header('Content-Type: text/plain');
        http_response_code(200);
        echo $challenge;
        exit;
    }

    header('Content-Type: application/json');
    http_response_code(200);
    $debugOut = null;
    if (!empty($_GET['debug']) && ($_GET['token'] ?? '') === WA_VERIFY_TOKEN) {
        $logFile = SESSIONS_DIR . '/webhook_debug.log';
        $debugOut = file_exists($logFile) ? array_slice(file($logFile, FILE_IGNORE_NEW_LINES), -20) : [];
    }
    $wfs = loadWorkflows();
    echo json_encode([
        'ok' => true,
        'service' => 'Reach Skyline Dynamic WhatsApp Workflow Webhook',
        'verify_token_ready' => true,
        'workflows_count' => count($wfs),
        'mbstring' => function_exists('mb_strlen'),
        'debug_log' => $debugOut,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// ==================== 2. READ INCOMING META PAYLOAD ====================
$rawInput = file_get_contents('php://input');
$payload = json_decode($rawInput, true);

http_response_code(200);
header('Content-Type: application/json');

if (!$payload || empty($payload['entry'])) {
    echo json_encode(['status' => 'ignored']);
    exit;
}

$value = $payload['entry'][0]['changes'][0]['value'] ?? null;
if (!$value || empty($value['messages'])) {
    echo json_encode(['status' => 'no_messages']);
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    triggerRemindersThrottled('webhook', 120);
    exit;
}

$message = $value['messages'][0];
$contact = $value['contacts'][0] ?? [];

$fromPhone = $message['from'] ?? '';
$msgId = $message['id'] ?? '';
$msgType = $message['type'] ?? '';
$profileName = trim($contact['profile']['name'] ?? 'there');
$activePhoneNumberId = $value['metadata']['phone_number_id'] ?? WA_PHONE_NUMBER_ID;
$adSourceId = trim((string)($message['referral']['source_id'] ?? ''));

if (!$fromPhone) {
    echo json_encode(['status' => 'no_sender']);
    exit;
}

// Extract user's reply (text, interactive button/list, quick reply, or request_welcome)
$userText = '';
$selectedId = '';
$selectedTitle = '';

if ($msgType === 'text') {
    $userText = trim($message['text']['body'] ?? '');
} elseif ($msgType === 'interactive') {
    $intType = $message['interactive']['type'] ?? '';
    if ($intType === 'button_reply') {
        $selectedId = $message['interactive']['button_reply']['id'] ?? '';
        $selectedTitle = $message['interactive']['button_reply']['title'] ?? '';
        $userText = $selectedTitle;
    } elseif ($intType === 'list_reply') {
        $selectedId = $message['interactive']['list_reply']['id'] ?? '';
        $selectedTitle = $message['interactive']['list_reply']['title'] ?? '';
        $userText = $selectedTitle;
    }
} elseif ($msgType === 'button') {
    $userText = trim($message['button']['text'] ?? '');
} elseif ($msgType === 'request_welcome') {
    $userText = 'hi';
}

// ==================== 3. SESSION MANAGEMENT & DEDUP ====================
$sessionFile = SESSIONS_DIR . '/' . preg_replace('/\D/', '', $fromPhone) . '.json';
$session = loadSession($sessionFile, $fromPhone, $profileName);

if ($msgId && isset($session['last_msg_id']) && $session['last_msg_id'] === $msgId) {
    echo json_encode(['status' => 'duplicate_ignored']);
    exit;
}
$session['last_msg_id'] = $msgId;
$session['phone_number_id'] = $activePhoneNumberId;
$session['last_user_msg_at'] = time();
if ($profileName && $profileName !== 'there') {
    $session['profile']['name'] = $profileName;
}

$incomingDisplay = $msgType === 'request_welcome'
    ? '[Opened New Chat]'
    : ($userText ?: ('[' . ($msgType ?: 'message') . ']'));
appendChatHistory($session, 'in', 'customer', $incomingDisplay);

markMessageAsRead($activePhoneNumberId, $msgId);

$lowerText = strtolower(trim($userText));
$cleanLowerText = trim(preg_replace('/\s+/', ' ', preg_replace('/[!.,?]+/', '', $lowerText)));

// If team manually paused the bot for this customer in wa-inbox.php, log & do not auto-reply
// (Unless customer explicitly restarts or taps a 1-tap "Book Slot" drip button)
if (!empty($session['bot_paused']) && !in_array($cleanLowerText, ['restart', 'reset', 'start over'], true) && $selectedId !== 'drip_book') {
    saveSession($sessionFile, $session);
    echo json_encode(['status' => 'bot_paused_logged']);
    exit;
}

// Load all live workflows
$workflows = loadWorkflows();

// Determine if this starts/restarts a workflow
// IMPORTANT: Do NOT wipe a completed lead when the customer simply replies "Thank you!" or asks a follow-up question.
// Only start a fresh session on explicit restart, new Meta Ad click, welcome event, or an enabled workflow's Start Word.
$isExplicitRestart = in_array($cleanLowerText, ['restart', 'reset', 'start over'], true);
$isTerminalStep = in_array(($session['step'] ?? ''), ['completed', 'closed_optout'], true);
$isNewAdClick = ($adSourceId !== '' && $isTerminalStep);
$isCompletedReentry = ($isTerminalStep && $selectedId === '' && ($msgType === 'request_welcome' || matchesWorkflowTriggerKeyword($workflows, $userText)));

if ($isExplicitRestart || $isNewAdClick || $isCompletedReentry) {
    $prevMessages = $session['messages'] ?? [];
    $session = createFreshSession($fromPhone, $profileName);
    $session['last_msg_id'] = $msgId;
    $session['phone_number_id'] = $activePhoneNumberId;
    $session['last_user_msg_at'] = time();
    $session['messages'] = $prevMessages;
}

$GLOBALS['ACTIVE_WA_SESSION'] = &$session;
$GLOBALS['ACTIVE_WA_SESSION_FILE'] = $sessionFile;

if ($adSourceId !== '') {
    $session['ad_source_id'] = $adSourceId;
    $session['ad_referral_at'] = time();
}

// Optional safety: pause automated non-Ad bot replies if user enabled stop-at-1000
if (isServiceBotBlockedByLimit($session)) {
    saveSession($sessionFile, $session);
    logWebhookDebug("Bot auto-paused: monthly 1000 free limit reached for {$fromPhone}");
    echo json_encode(['status' => 'monthly_limit_paused']);
    exit;
}

// ==================== 3B. DRIP QUICK-ACTIONS, OPT-OUT & HUMAN HANDOVER ====================
$optOutPhrases = [
    'not interested', 'not right now', 'not now', 'close lead', 'close enquiry',
    'close file', 'stop', 'unsubscribe', 'no thanks', 'no thank you',
    'do not call', 'dont call', "don't call", 'dont disturb', "don't disturb",
    'வேண்டாம்', 'முடித்துக்கொள்', 'vendaam', 'vendam',
    'रुचि नहीं है', 'बंद करें', 'താൽപ്പര്യമില്ല', 'ఆసక్తి లేదు',
    'ಆಸಕ್ತಿ ಇಲ್ಲ', 'ಬೇಡ', 'ಮುಕ್ತಾಯಗೊಳಿಸಿ',
    'स्वारस्य नाही', 'सध्या नको', 'बंद करा', 'नको',
    'غير مهتم', 'إغلاق الطلب', 'لا شكرا', 'لا شكراً', 'إلغاء', 'توقف',
];
$isOptOutAction = ($selectedId === 'drip_optout') || (
    $selectedId === ''
    && ($session['step'] ?? '') !== 'completed'
    && empty($session['qualification']['appointment_slot'])
    && (in_array($cleanLowerText, $optOutPhrases, true) || in_array(trim($userText), $optOutPhrases, true))
);

if ($isOptOutAction) {
    $brand = getBrandSettings();
    $teamName = trim((string)($brand['business_name'] ?? $brand['app_name'] ?? 'our')) ?: 'our';
    $firstName = explode(' ', trim($session['profile']['name'] ?: 'there'))[0] ?: 'there';
    $wfForSync = findWorkflowById($workflows, $session['workflow_id'] ?? '') ?: pickWorkflowForIncoming($workflows, '', $adSourceId);
    $rtSync = getBotRuntimeStrings($wfForSync['language'] ?? 'en');

    $session['lead_tag'] = 'not_interested';
    $session['step'] = 'closed_optout';
    $session['drip_stopped'] = true;
    unset($session['cal_selected_date'], $session['cal_days']);
    saveSession($sessionFile, $session);

    $closeMsg = strtr($rtSync['optout_close'], [
        '{first_name}' => $firstName,
        '{brand}' => $teamName,
    ]);
    sendWhatsAppText($activePhoneNumberId, $fromPhone, $closeMsg);
    syncToGoogleSheet($session, 'CLOSED_NOT_INTERESTED', "WhatsApp: Lead opted out ({$userText})", $wfForSync);

    echo json_encode(['status' => 'ok', 'step' => 'closed_optout', 'lead_tag' => 'not_interested']);
    exit;
}

$isCallMeAction = ($selectedId === 'drip_callme') || (
    $selectedId === ''
    && (
        in_array($cleanLowerText, ['call me', 'call me instead', 'please call me'], true)
        || in_array(trim($userText), ['என்னை அழைக்கவும்', 'मुझे कॉल करें', 'എന്നെ വിളിക്കൂ', 'నాకు కాల్ చేయండి', 'ನನಗೆ ಕರೆ ಮಾಡಿ', 'मला कॉल करा', 'اتصل بي'], true)
    )
);
$isQuestionAction = ($selectedId === 'drip_question');

if ($isCallMeAction || $isQuestionAction) {
    $brand = getBrandSettings();
    $teamName = trim((string)($brand['business_name'] ?? $brand['app_name'] ?? 'our')) ?: 'our';
    $firstName = explode(' ', trim($session['profile']['name'] ?: 'there'))[0] ?: 'there';
    $wfForSync = findWorkflowById($workflows, $session['workflow_id'] ?? '') ?: pickWorkflowForIncoming($workflows, '', $adSourceId);
    if (empty($session['workflow_id']) && $wfForSync) {
        $session['workflow_id'] = $wfForSync['id'];
        $session['workflow_name'] = $wfForSync['name'];
    }
    $rtSync = getBotRuntimeStrings($wfForSync['language'] ?? 'en');

    $session['lead_tag'] = 'call_requested';
    $session['bot_paused'] = true;
    $session['drip_stopped'] = true;
    saveSession($sessionFile, $session);

    if ($isCallMeAction) {
        $replyMsg = strtr($rtSync['callme_ack'], [
            '{first_name}' => $firstName,
            '{brand}' => $teamName,
            '{phone}' => $fromPhone,
        ]);
        $sheetStage = 'CALL_REQUESTED';
        $actionLabel = 'Call Requested';
    } else {
        $replyMsg = strtr($rtSync['question_ack'], [
            '{first_name}' => $firstName,
            '{brand}' => $teamName,
            '{phone}' => $fromPhone,
        ]);
        $sheetStage = 'HUMAN_QUESTION';
        $actionLabel = 'Question / Human Chat';
    }

    sendWhatsAppText($activePhoneNumberId, $fromPhone, $replyMsg);
    syncToGoogleSheet($session, $sheetStage, "WhatsApp [{$session['workflow_name']}]: {$actionLabel}", $wfForSync);

    $rawInd = trim((string)($session['profile']['businessType'] ?? ''));
    if ($rawInd === 'WhatsApp Funnel Lead') $rawInd = '';
    sendLeadHandoverAlertEmail([
        'name' => $session['profile']['name'] ?? 'WhatsApp Lead',
        'phone' => preg_replace('/\D/', '', $fromPhone),
        'industry' => $rawInd,
        'workflow_name' => $session['workflow_name'] ?: ($wfForSync['name'] ?? ''),
        'action_type' => $actionLabel,
        'user_text' => $userText,
    ]);

    echo json_encode(['status' => 'ok', 'lead_tag' => 'call_requested', 'bot_paused' => true]);
    exit;
}

if ($selectedId === 'drip_book') {
    $wfForBook = findWorkflowById($workflows, $session['workflow_id'] ?? '') ?: pickWorkflowForIncoming($workflows, '', $adSourceId);
    $session['workflow_id'] = $wfForBook['id'];
    $session['workflow_name'] = $wfForBook['name'];
    $session['bot_paused'] = false;
    if (empty($session['qualification']['appointment_slot'])) {
        $session['lead_tag'] = 'open';
        $session['drip_stopped'] = false;
    }

    $calStep = findFirstCalendarStepInWorkflow($wfForBook);
    $targetStep = $calStep ?: ($wfForBook['steps'][0] ?? null);

    if ($targetStep) {
        $session['step'] = $targetStep['id'];
        saveSession($sessionFile, $session);
        sendWorkflowStep($activePhoneNumberId, $fromPhone, $targetStep, $session, '', $wfForBook['language'] ?? 'en');
        saveSession($sessionFile, $session);
        syncToGoogleSheet($session, 'BOOKING_STARTED', "WhatsApp [{$wfForBook['name']}]: 1-Tap Direct Slot Picker", $wfForBook);
        echo json_encode(['status' => 'ok', 'workflow' => $wfForBook['id'], 'step' => $session['step']]);
        exit;
    }
}

// ==================== 4. DYNAMIC WORKFLOW ENGINE ====================

// CASE A: Start a fresh workflow!
if ($session['step'] === 'start') {
    $planState = getActiveSaasPlanState();
    $planLimits = $planState['limits'];
    if (countCurrentMonthLeads() > (int)$planLimits['max_monthly_leads']) {
        saveSession($sessionFile, $session);
        logWebhookDebug("Bot paused: plan monthly lead limit ({$planLimits['max_monthly_leads']}) reached for {$fromPhone}");
        echo json_encode(['status' => 'plan_monthly_leads_limit']);
        exit;
    }

    $workflow = pickWorkflowForIncoming($workflows, $userText, empty($planLimits['max_ad_ids']) ? '' : $adSourceId);
    $wfLang = $workflow['language'] ?? 'en';
    $steps = $workflow['steps'] ?? [];
    $firstStep = $steps[0] ?? null;

    $session['workflow_id'] = $workflow['id'];
    $session['workflow_name'] = $workflow['name'];
    if ($adSourceId !== '') {
        $session['ad_source_id'] = $adSourceId;
        $session['ad_referral_at'] = time();
    }

    if (!$firstStep) {
        $session['step'] = 'completed';
        saveSession($sessionFile, $session);
        echo json_encode(['status' => 'empty_workflow']);
        exit;
    }

    if (($firstStep['type'] ?? '') === 'complete') {
        $session['step'] = 'completed';
        $session['lead_tag'] = 'completed';
        $session['drip_stopped'] = true;
        saveSession($sessionFile, $session);
        sendCompletionStep($activePhoneNumberId, $fromPhone, $firstStep, $session, '', $userText);
        syncToGoogleSheet($session, 'COMPLETED', "WhatsApp [{$workflow['name']}]: Completed", $workflow);
    } else {
        $session['step'] = $firstStep['id'];
        $session['lead_tag'] = 'open';
        $session['drip_stopped'] = false;
        saveSession($sessionFile, $session);
        sendWorkflowStep($activePhoneNumberId, $fromPhone, $firstStep, $session, '', $wfLang);
        syncToGoogleSheet($session, 'WA_STARTED', "WhatsApp [{$workflow['name']}]: Started ({$firstStep['title']})", $workflow);
    }

    echo json_encode(['status' => 'ok', 'workflow' => $workflow['id'], 'step' => $session['step']]);
    exit;
}

// CASE B: Completed state — keep lead marked Completed & log follow-up messages for human team in Chat Inbox!
if ($session['step'] === 'completed') {
    $politeClosers = ['ok', 'okay', 'k', 'kk', 'thanks', 'thank you', 'thankyou', 'thx', 'tnx', 'got it', 'noted', 'super', 'great', 'awesome', 'done', 'yes', 'sure', 'fine', '👍', '🙏', '🙌', '👌'];
    $cleanReply = trim(preg_replace('/[!.,?]+/', '', $lowerText));
    $isPoliteAck = ($cleanReply === '' || in_array($cleanReply, $politeClosers, true));
    $alreadyAckedRecently = !empty($session['post_complete_ack_at']) && ((time() - (int)$session['post_complete_ack_at']) < 21600);

    if (!$isPoliteAck && !$alreadyAckedRecently) {
        $brand = getBrandSettings();
        $teamName = trim((string)($brand['business_name'] ?? $brand['app_name'] ?? 'our')) ?: 'our';
        $firstName = explode(' ', trim($session['profile']['name'] ?: 'there'))[0] ?: 'there';
        $hasSlot = !empty($session['qualification']['appointment_slot']);
        $session['post_complete_ack_at'] = time();
        saveSession($sessionFile, $session);

        $ackText = $hasSlot
            ? "Thanks for your message, {$firstName}! Your appointment (*{$session['qualification']['appointment_slot']}*) is confirmed and our *{$teamName}* team has received your note here. 🙌\n\n_(Reply *restart* anytime if you want to start a new request.)_"
            : "Thanks for your message, {$firstName}! Our *{$teamName}* team has received your note and will reply to you right here shortly. 🙌\n\n_(Reply *restart* anytime if you want to start a new request.)_";
        sendWhatsAppText($activePhoneNumberId, $fromPhone, $ackText);
    } else {
        saveSession($sessionFile, $session);
    }

    echo json_encode(['status' => 'ok', 'step' => 'completed']);
    exit;
}

// CASE B2: Closed / Opted-out state — stay quiet on polite closers, or hand over to human if customer asks a new question
if ($session['step'] === 'closed_optout') {
    $politeClosers = ['ok', 'okay', 'k', 'kk', 'thanks', 'thank you', 'thankyou', 'thx', 'tnx', 'got it', 'noted', 'bye', '👍', '🙏'];
    if ($cleanLowerText !== '' && !in_array($cleanLowerText, $politeClosers, true)) {
        $brand = getBrandSettings();
        $teamName = trim((string)($brand['business_name'] ?? $brand['app_name'] ?? 'our')) ?: 'our';
        $firstName = explode(' ', trim($session['profile']['name'] ?: 'there'))[0] ?: 'there';
        $session['lead_tag'] = 'call_requested';
        $session['bot_paused'] = true;
        saveSession($sessionFile, $session);
        sendWhatsAppText($activePhoneNumberId, $fromPhone, "Thanks for reaching back out, {$firstName}! Our *{$teamName}* team has received your message and will reply here shortly. 🙌\n\n_(Or send *Hi* / *restart* anytime to book a 1-on-1 slot.)_");
    } else {
        saveSession($sessionFile, $session);
    }
    echo json_encode(['status' => 'ok', 'step' => 'closed_optout']);
    exit;
}

// CASE C: In-progress step inside the active workflow
$activeWfId = $session['workflow_id'] ?? 'wf_qualification';
$workflow = findWorkflowById($workflows, $activeWfId);
if (!$workflow) {
    $workflow = pickWorkflowForIncoming($workflows, '', '');
    $session['workflow_id'] = $workflow['id'];
    $session['workflow_name'] = $workflow['name'];
}

$wfLang = $workflow['language'] ?? 'en';
$rt = getBotRuntimeStrings($wfLang);
$curStepId = $session['step'];
$curInfo = getWorkflowStepById($workflow, $curStepId);

if (!$curInfo) {
    // Fallback if workflow was edited mid-session and current step ID was removed
    $firstStep = $workflow['steps'][0] ?? null;
    if ($firstStep) {
        $session['step'] = $firstStep['id'];
        saveSession($sessionFile, $session);
        sendWorkflowStep($activePhoneNumberId, $fromPhone, $firstStep, $session, '', $wfLang);
    }
    echo json_encode(['status' => 'step_reset_to_start']);
    exit;
}

$stepObj = $curInfo['step'];
$stepType = $stepObj['type'] ?? 'text';
$saveTo = trim((string)($stepObj['save_to'] ?? ('qualification.' . $curStepId)));
$reaction = '';
$overrideNextId = '';
$savedValue = '';

if ($stepType === 'text') {
    $minLen = max(1, (int)($stepObj['min_length'] ?? 2));
    if (safeStrLen($userText) < $minLen) {
        $promptName = $stepObj['title'] ?: 'your reply';
        sendWhatsAppText($activePhoneNumberId, $fromPhone, strtr($rt['reprompt_text'], ['{field}' => $promptName]));
        echo json_encode(['status' => 'validation_reprompt']);
        exit;
    }
    $savedValue = $userText;
    saveAnswerToSession($session, $saveTo, $savedValue);
    $reaction = renderTemplateText($stepObj['reaction'] ?? '', $session, $savedValue);
    $overrideNextId = trim((string)($stepObj['next_step'] ?? ''));
} elseif ($stepType === 'calendar_slot') {
    $days = is_array($session['cal_days'] ?? null) ? $session['cal_days'] : [];
    if (empty($days)) {
        $days = fetchCalendarDays();
        $session['cal_days'] = $days;
    }

    $selDateKey = trim((string)($session['cal_selected_date'] ?? ''));

    // Stage 1: Picking a Date
    if ($selDateKey === '') {
        $matchedDay = findMatchedCalendarDay($days, $selectedId, $userText);
        if (!$matchedDay) {
            sendCalendarDatePicker($activePhoneNumberId, $fromPhone, $rt['reprompt_date'], $days, $wfLang);
            saveSession($sessionFile, $session);
            echo json_encode(['status' => 'cal_date_reprompt']);
            exit;
        }
        $session['cal_selected_date'] = $matchedDay['dateKey'];
        saveSession($sessionFile, $session);
        sendCalendarTimePicker($activePhoneNumberId, $fromPhone, $matchedDay, '', $wfLang);
        echo json_encode(['status' => 'cal_date_picked', 'date' => $matchedDay['dateKey']]);
        exit;
    }

    // Stage 2: Picking a Time Slot (or going back to pick another date)
    if ($selectedId === 'cal_back_date' || stripos($userText, 'change date') !== false || strtolower(trim($userText)) === 'back') {
        $days = fetchCalendarDays();
        $session['cal_days'] = $days;
        $session['cal_selected_date'] = '';
        saveSession($sessionFile, $session);
        sendCalendarDatePicker($activePhoneNumberId, $fromPhone, $rt['reprompt_date'], $days, $wfLang);
        echo json_encode(['status' => 'cal_back_to_dates']);
        exit;
    }

    $activeDay = null;
    foreach ($days as $d) {
        if (($d['dateKey'] ?? '') === $selDateKey) {
            $activeDay = $d;
            break;
        }
    }
    if (!$activeDay) {
        $days = fetchCalendarDays();
        $session['cal_days'] = $days;
        $session['cal_selected_date'] = '';
        saveSession($sessionFile, $session);
        sendCalendarDatePicker($activePhoneNumberId, $fromPhone, $rt['reprompt_date'], $days, $wfLang);
        echo json_encode(['status' => 'cal_day_missing_reprompt']);
        exit;
    }

    $slots = $activeDay['slots'] ?? [];
    $matchedSlot = findMatchedCalendarSlot($slots, $selectedId, $userText);
    if (!$matchedSlot) {
        sendCalendarTimePicker($activePhoneNumberId, $fromPhone, $activeDay, $rt['reprompt_time'], $wfLang);
        echo json_encode(['status' => 'cal_time_reprompt']);
        exit;
    }

    $bookRes = bookCalendarSlotOnGoogle($session, $activeDay, $matchedSlot, $workflow);
    if (!empty($bookRes['slot_taken'])) {
        $days = fetchCalendarDays();
        $session['cal_days'] = $days;
        foreach ($days as $d) {
            if (($d['dateKey'] ?? '') === $selDateKey) { $activeDay = $d; break; }
        }
        saveSession($sessionFile, $session);
        sendCalendarTimePicker($activePhoneNumberId, $fromPhone, $activeDay, $rt['slot_taken'], $wfLang);
        echo json_encode(['status' => 'cal_slot_taken']);
        exit;
    }

    $savedValue = $bookRes['slotLabel'] ?: ($activeDay['displayDate'] . ' • ' . $matchedSlot['label'] . ' IST');
    $meetLink = trim((string)($bookRes['meetLink'] ?? ''));
    saveAnswerToSession($session, $saveTo, $savedValue);
    $session['qualification']['appointment_booked_link_clicked'] = 'Booked In-Chat (Google Calendar)';
    if ($meetLink !== '') {
        $session['qualification']['meet_link'] = $meetLink;
    }
    $session['lead_tag'] = 'booked';
    $session['drip_stopped'] = true;
    unset($session['cal_selected_date'], $session['cal_days']);
    $reaction = renderTemplateText($stepObj['reaction'] ?? '', $session, $savedValue);
    $overrideNextId = trim((string)($stepObj['next_step'] ?? ''));
} elseif ($stepType === 'multi') {
    $options = $stepObj['options'] ?? [];
    $matchedList = findAllMatchedOptions($options, $userText);

    if (empty($matchedList)) {
        sendWorkflowStep($activePhoneNumberId, $fromPhone, $stepObj, $session, "Please reply with the number(s) or option name(s) below (e.g. 1 or 1, 3) 👇");
        echo json_encode(['status' => 'multi_option_reprompt']);
        exit;
    }

    $vals = array_map(function ($m) {
        return $m['value'] ?? $m['title'] ?? '';
    }, $matchedList);
    $savedValue = implode(', ', array_filter($vals));
    saveAnswerToSession($session, $saveTo, $savedValue);

    $reaction = renderTemplateText($stepObj['reaction'] ?? '', $session, $savedValue);
    $overrideNextId = trim((string)($stepObj['next_step'] ?? ''));
} elseif ($stepType === 'buttons' || $stepType === 'list') {
    $options = $stepObj['options'] ?? [];
    $matchedOpt = findMatchedOption($options, $selectedId, $userText);

    if (!$matchedOpt) {
        sendWorkflowStep($activePhoneNumberId, $fromPhone, $stepObj, $session, $rt['reprompt_option'], $wfLang);
        echo json_encode(['status' => 'option_reprompt']);
        exit;
    }

    $savedValue = $matchedOpt['value'] ?? $matchedOpt['title'] ?? $userText;
    saveAnswerToSession($session, $saveTo, $savedValue);

    if ($curStepId === 'appointment_preference' || $saveTo === 'qualification.appointment_preference') {
        $isSelfBook = ($savedValue === 'Book by myself');
        $session['qualification']['appointment_booked_link_clicked'] = $isSelfBook
            ? 'WhatsApp: Sent Calendar Link'
            : 'WhatsApp: Team to schedule';
    }

    $reaction = renderTemplateText($matchedOpt['reaction'] ?? '', $session, $savedValue);
    $overrideNextId = trim((string)($matchedOpt['next_step'] ?? ''));
}

// Advance to next step (including In-Chat Multi-Language Cross-Flow jump 'flow:<wfId>')
$nextStepId = getNextWorkflowStepId($workflow, $curStepId, $overrideNextId);

if (strpos($nextStepId, 'flow:') === 0) {
    $targetWfId = trim(substr($nextStepId, 5));
    $targetWf = findWorkflowById($workflows, $targetWfId);
    if ($targetWf && !empty($targetWf['steps'][0])) {
        $targetFirst = $targetWf['steps'][0];
        $targetLang = $targetWf['language'] ?? 'en';
        $session['workflow_id'] = $targetWf['id'];
        $session['workflow_name'] = $targetWf['name'];
        if (($targetFirst['type'] ?? '') === 'complete') {
            $session['step'] = 'completed';
            $session['lead_tag'] = 'completed';
            $session['drip_stopped'] = true;
            saveSession($sessionFile, $session);
            sendCompletionStep($activePhoneNumberId, $fromPhone, $targetFirst, $session, $reaction, $savedValue);
            syncToGoogleSheet($session, 'COMPLETED', "WhatsApp [{$targetWf['name']}]: Completed", $targetWf);
        } else {
            $session['step'] = $targetFirst['id'];
            saveSession($sessionFile, $session);
            sendWorkflowStep($activePhoneNumberId, $fromPhone, $targetFirst, $session, $reaction, $targetLang);
            syncToGoogleSheet($session, 'FLOW_SWITCHED', "WhatsApp: Switched to [{$targetWf['name']}]", $targetWf);
        }
        echo json_encode(['status' => 'ok', 'workflow' => $targetWf['id'], 'step' => $session['step']]);
        exit;
    }
    $nextStepId = 'completed';
}

if ($nextStepId === 'completed') {
    $session['step'] = 'completed';
    $session['lead_tag'] = !empty($session['qualification']['appointment_slot']) ? 'booked' : 'completed';
    $session['drip_stopped'] = true;
    saveSession($sessionFile, $session);
    if ($reaction !== '') {
        sendWhatsAppText($activePhoneNumberId, $fromPhone, $reaction);
    }
    $doneStage = ($session['lead_tag'] === 'booked') ? 'BOOKED' : 'COMPLETED';
    syncToGoogleSheet($session, $doneStage, "WhatsApp [{$workflow['name']}]: Completed", $workflow);
    echo json_encode(['status' => 'ok', 'step' => 'completed']);
    exit;
}

$nextInfo = getWorkflowStepById($workflow, $nextStepId);
$nextStepObj = $nextInfo['step'] ?? null;

if (!$nextStepObj || ($nextStepObj['type'] ?? '') === 'complete') {
    $session['step'] = 'completed';
    $session['lead_tag'] = !empty($session['qualification']['appointment_slot']) ? 'booked' : 'completed';
    $session['drip_stopped'] = true;
    saveSession($sessionFile, $session);
    if ($nextStepObj) {
        sendCompletionStep($activePhoneNumberId, $fromPhone, $nextStepObj, $session, $reaction, $savedValue);
    } elseif ($reaction !== '') {
        sendWhatsAppText($activePhoneNumberId, $fromPhone, $reaction);
    }
    $doneStage = ($session['lead_tag'] === 'booked') ? 'BOOKED' : 'COMPLETED';
    syncToGoogleSheet($session, $doneStage, "WhatsApp [{$workflow['name']}]: Completed ({$savedValue})", $workflow);
} else {
    $session['step'] = $nextStepId;
    saveSession($sessionFile, $session);
    sendWorkflowStep($activePhoneNumberId, $fromPhone, $nextStepObj, $session, $reaction, $wfLang);
    syncToGoogleSheet(
        $session,
        'CHAT_STEP_' . strtoupper($curStepId),
        "WhatsApp [{$workflow['name']}]: Answered {$stepObj['title']} -> {$nextStepObj['title']}",
        $workflow
    );
}

echo json_encode(['status' => 'ok', 'workflow' => $workflow['id'], 'step' => $session['step']]);
exit;

// ==================== RENDER & SEND WORKFLOW STEPS ====================

function renderTemplateText($text, $session, $lastAnswer = '') {
    $brand = getBrandSettings();
    $fullName = trim((string)($session['profile']['name'] ?? 'there')) ?: 'there';
    $firstName = explode(' ', $fullName)[0] ?: 'there';
    $company = trim((string)($session['profile']['businessName'] ?? '')) ?: 'your company';
    $role = trim((string)($session['profile']['designation'] ?? '')) ?: 'your role';
    $rawIndustry = trim((string)($session['profile']['businessType'] ?? ''));
    if ($rawIndustry === 'WhatsApp Funnel Lead') $rawIndustry = '';
    $phone = trim((string)($session['profile']['phone'] ?? ''));
    $email = trim((string)($session['profile']['email'] ?? ''));
    $location = trim((string)($session['profile']['location'] ?? ''));
    $bookedSlot = trim((string)($session['qualification']['appointment_slot'] ?? '')) ?: $lastAnswer;
    $meetLink = trim((string)($session['qualification']['meet_link'] ?? ''));

    $replacements = [
        '{first_name}'  => $firstName,
        '{name}'        => $fullName,
        '{company}'     => $company,
        '{industry}'    => $rawIndustry ?: 'your industry',
        '{role}'        => $role,
        '{phone}'       => $phone,
        '{email}'       => $email,
        '{location}'    => $location,
        '{booked_slot}' => $bookedSlot,
        '{last_answer}' => $lastAnswer,
        '{meet_link}'   => $meetLink,
        '{brand}'       => $brand['business_name'] ?: $brand['app_name'],
    ];
    return strtr((string)$text, $replacements);
}

function sendNumberedMenu($phoneNumberId, $to, $bodyText, $options, $isMulti = false) {
    $lines = [$bodyText];
    if ($isMulti) {
        $lines[] = "_(Reply with one or more numbers separated by comma — e.g. 1 or 1, 3)_";
    } else {
        $lines[] = "_(Reply with the number or option name)_";
    }
    $optLabels = [];
    $menuItems = [];
    foreach ($options as $idx => $opt) {
        $num = $idx + 1;
        $title = trim((string)($opt['title'] ?? ('Option ' . $num)));
        $menuItems[] = "*{$num}.* {$title}";
        $optLabels[] = "{$num}. {$title}";
    }
    $lines[] = implode("\n", $menuItems);
    $fullMsg = implode("\n\n", $lines);
    $res = callMetaGraphApi($phoneNumberId, [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $fullMsg],
    ]);
    recordOutgoingBotHistory($bodyText, $optLabels);
    return $res;
}

function sendWorkflowStep($phoneNumberId, $to, $stepObj, &$session, $reaction = '', $langCode = 'en') {
    $rawBody = renderTemplateText($stepObj['message'] ?? '', $session);
    $body = trim($reaction) !== '' ? (trim($reaction) . "\n\n" . $rawBody) : $rawBody;
    $type = $stepObj['type'] ?? 'text';
    $allOpts = $stepObj['options'] ?? [];

    if ($type === 'calendar_slot') {
        $days = fetchCalendarDays();
        $session['cal_days'] = $days;
        $session['cal_selected_date'] = '';
        sendCalendarDatePicker($phoneNumberId, $to, $body, $days, $langCode);
        return;
    }

    if ($type === 'multi') {
        sendNumberedMenu($phoneNumberId, $to, $body, $allOpts, true);
        return;
    }

    if ($type === 'buttons') {
        $exceedsMeta = count($allOpts) > 3;
        if (!$exceedsMeta) {
            foreach ($allOpts as $opt) {
                if (safeStrLen(trim((string)($opt['title'] ?? ''))) > 20) {
                    $exceedsMeta = true;
                    break;
                }
            }
        }
        if ($exceedsMeta) {
            sendNumberedMenu($phoneNumberId, $to, $body, $allOpts, false);
            return;
        }
        $buttons = [];
        foreach ($allOpts as $idx => $opt) {
            $buttons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => ($opt['id'] ?? ('btn_' . $idx)),
                    'title' => safeSubStr($opt['title'] ?? 'Option', 0, 20),
                ],
            ];
        }
        sendWhatsAppButtons($phoneNumberId, $to, $body, $buttons);
    } elseif ($type === 'list') {
        $exceedsMeta = count($allOpts) > 10;
        if (!$exceedsMeta) {
            foreach ($allOpts as $opt) {
                if (safeStrLen(trim((string)($opt['title'] ?? ''))) > 24) {
                    $exceedsMeta = true;
                    break;
                }
            }
        }
        if ($exceedsMeta) {
            sendNumberedMenu($phoneNumberId, $to, $body, $allOpts, false);
            return;
        }
        $rows = [];
        foreach ($allOpts as $idx => $opt) {
            $row = [
                'id' => ($opt['id'] ?? ('row_' . $idx)),
                'title' => safeSubStr($opt['title'] ?? 'Option', 0, 24),
            ];
            if (!empty($opt['desc'])) {
                $row['description'] = safeSubStr($opt['desc'], 0, 72);
            }
            $rows[] = $row;
        }
        $btnLabel = $stepObj['button_label'] ?? 'Choose Option';
        $secTitle = $stepObj['section_title'] ?? 'Options';
        sendWhatsAppList($phoneNumberId, $to, $body, $btnLabel, $secTitle, $rows);
    } else {
        sendWhatsAppText($phoneNumberId, $to, $body);
    }
}

function sendCompletionStep($phoneNumberId, $to, $stepObj, $session, $reaction = '', $lastAnswer = '') {
    $brand = getBrandSettings();
    $hasBookedSlot = !empty($session['qualification']['appointment_slot']);
    if ($lastAnswer === '' && $hasBookedSlot) {
        $lastAnswer = (string)$session['qualification']['appointment_slot'];
    }
    $rawBody = renderTemplateText($stepObj['message'] ?? '', $session, $lastAnswer);
    $meetLink = trim((string)($session['qualification']['meet_link'] ?? ''));
    if ($meetLink !== '' && strpos($rawBody, $meetLink) === false) {
        $rawBody .= "\n\n🎥 *Google Meet Link:*\n{$meetLink}";
    }
    $body = trim($reaction) !== '' ? (trim($reaction) . "\n\n" . $rawBody) : $rawBody;

    if (!empty($stepObj['include_social'])) {
        $socialBlock = buildBrandSocialLinksText($brand);
        if ($socialBlock !== '') {
            if ($hasBookedSlot) {
                $body .= "\n\n✨ *See you on the live call!*";
            }
            $body .= "\n\n" . $socialBlock;
        }
    }

    $ctaUrl = trim((string)($stepObj['cta_url'] ?? ''));
    $ctaLabel = trim((string)($stepObj['cta_label'] ?? 'Open Link')) ?: 'Open Link';
    $footerBrand = safeSubStr(trim((string)($brand['business_name'] ?: $brand['app_name'])), 0, 60);

    if ($ctaUrl !== '') {
        $interactive = [
            'type' => 'cta_url',
            'body' => ['text' => $body],
            'action' => [
                'name' => 'cta_url',
                'parameters' => [
                    'display_text' => safeSubStr($ctaLabel, 0, 20),
                    'url' => $ctaUrl,
                ],
            ],
        ];
        if ($footerBrand !== '') {
            $interactive['footer'] = ['text' => $footerBrand];
        }
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => $interactive,
        ];
        $res = callMetaGraphApi($phoneNumberId, $payload);
        if ($res['code'] < 200 || $res['code'] >= 300) {
            sendWhatsAppText($phoneNumberId, $to, $body . "\n\n🔗 {$ctaLabel}:\n" . $ctaUrl);
        } else {
            recordOutgoingBotHistory($body, ["🔗 {$ctaLabel}"]);
        }
    } else {
        sendWhatsAppText($phoneNumberId, $to, $body);
    }
}

function saveAnswerToSession(&$session, $saveTo, $value) {
    if ($saveTo === '') return;
    if (strpos($saveTo, 'profile.') === 0) {
        $key = substr($saveTo, 8);
        if ($key !== '') {
            $session['profile'][$key] = $value;
        }
        return;
    }
    $key = strpos($saveTo, 'qualification.') === 0 ? substr($saveTo, 14) : $saveTo;
    if ($key === 'capabilities_selected') {
        $session['qualification']['capabilities_selected'] = [$value];
    } elseif ($key !== '') {
        $session['qualification'][$key] = $value;
    }
}

// ==================== META WHATSAPP CLOUD API CALLERS ====================

function sendWhatsAppText($phoneNumberId, $to, $text) {
    $hasMeetUrl = (strpos((string)$text, 'meet.google.com') !== false);
    $res = callMetaGraphApi($phoneNumberId, [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'text',
        'text' => [
            'preview_url' => $hasMeetUrl,
            'body' => $text,
        ],
    ]);
    recordOutgoingBotHistory($text, []);
    return $res;
}

function sendWhatsAppButtons($phoneNumberId, $to, $bodyText, $buttons) {
    $res = callMetaGraphApi($phoneNumberId, [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'interactive',
        'interactive' => [
            'type' => 'button',
            'body' => ['text' => $bodyText],
            'action' => ['buttons' => $buttons],
        ],
    ]);
    $labels = [];
    foreach ($buttons as $b) {
        if (!empty($b['reply']['title'])) $labels[] = $b['reply']['title'];
    }
    recordOutgoingBotHistory($bodyText, $labels);
    return $res;
}

function sendWhatsAppList($phoneNumberId, $to, $bodyText, $buttonLabel, $sectionTitle, $rows) {
    $res = callMetaGraphApi($phoneNumberId, [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'interactive',
        'interactive' => [
            'type' => 'list',
            'body' => ['text' => $bodyText],
            'action' => [
                'button' => safeSubStr($buttonLabel, 0, 20),
                'sections' => [
                    [
                        'title' => safeSubStr($sectionTitle, 0, 24),
                        'rows' => $rows,
                    ],
                ],
            ],
        ],
    ]);
    $labels = [];
    foreach ($rows as $r) {
        if (!empty($r['title'])) $labels[] = $r['title'];
    }
    recordOutgoingBotHistory($bodyText, $labels);
    return $res;
}

function markMessageAsRead($phoneNumberId, $msgId) {
    if (!$msgId) return;
    callMetaGraphApi($phoneNumberId, [
        'messaging_product' => 'whatsapp',
        'status' => 'read',
        'message_id' => $msgId,
    ]);
}

function callMetaGraphApi($phoneNumberId, $data) {
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages';
    $ch = curl_init($url);
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . WA_ACCESS_TOKEN,
        'Content-Type: application/json',
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        logWebhookDebug("Meta API Error ($httpCode): $err $response");
    } elseif (!isset($data['status'])) {
        // Record outgoing message against monthly 1,000 limit (excluding read receipts)
        $isAdFree = !empty($GLOBALS['ACTIVE_WA_SESSION']) && isSessionWithinAd72hWindow($GLOBALS['ACTIVE_WA_SESSION']);
        recordOutgoingUsage($isAdFree ? 'ad_free' : 'service', $phoneNumberId);
    }

    return ['code' => $httpCode, 'body' => $response];
}

// ==================== GOOGLE SHEETS REAL-TIME SYNC ====================

function buildSheetTabName($workflowName) {
    $clean = preg_replace('/[:\\\\\\/\\?\\*\\[\\]]+/', ' ', trim((string)$workflowName));
    $clean = preg_replace('/\s+/', ' ', $clean);
    if ($clean === '') {
        $clean = 'Qualification Funnel';
    }
    $tab = 'WA - ' . $clean;
    return safeSubStr($tab, 0, 90);
}

function buildReadableAnswersMap($session, $workflow) {
    $map = [];
    if (!is_array($workflow) || empty($workflow['steps'])) {
        return $map;
    }
    foreach ($workflow['steps'] as $idx => $step) {
        if (($step['type'] ?? '') === 'complete') continue;
        $saveTo = trim((string)($step['save_to'] ?? ('qualification.' . ($step['id'] ?? ('step_' . ($idx + 1))))));
        $val = '';
        if (strpos($saveTo, 'profile.') === 0) {
            $k = substr($saveTo, 8);
            $val = $session['profile'][$k] ?? '';
            if ($k === 'businessType' && $val === 'WhatsApp Funnel Lead') {
                $val = '';
            }
        } else {
            $k = strpos($saveTo, 'qualification.') === 0 ? substr($saveTo, 14) : $saveTo;
            $val = $session['qualification'][$k] ?? '';
        }
        if (is_array($val)) {
            $val = implode(', ', $val);
        }
        $valStr = trim((string)$val);
        if ($valStr !== '') {
            $label = trim((string)($step['title'] ?? '')) ?: ('Question ' . ($idx + 1));
            $map[$label] = $valStr;
        }
    }
    return $map;
}

function syncToGoogleSheet($session, $stage, $lastStep, $workflow = null) {
    syncSessionLeadStageToSheet($session, $stage, $lastStep, $workflow);
}

// ==================== HELPERS ====================

function createFreshSession($phone, $profileName) {
    return [
        'session_id' => 'wa_' . preg_replace('/\D/', '', $phone) . '_' . time(),
        'phone_number_id' => WA_PHONE_NUMBER_ID,
        'workflow_id' => '',
        'workflow_name' => '',
        'step' => 'start',
        'lead_tag' => 'open',
        'drip_stage' => 0,
        'last_drip_sent_at' => 0,
        'drip_stopped' => false,
        'bot_paused' => false,
        'last_msg_id' => '',
        'last_user_msg_at' => time(),
        'updated_at' => time(),
        'profile' => [
            'name' => $profileName ?: '',
            'phone' => $phone,
            'email' => '',
            'location' => '',
            'designation' => '',
            'businessName' => '',
            'businessType' => 'WhatsApp Funnel Lead',
            'website' => '',
            'socialLink' => '',
        ],
        'qualification' => [],
        'messages' => [],
    ];
}

function appendChatHistory(&$session, $direction, $sender, $text, $options = []) {
    if (!isset($session['messages']) || !is_array($session['messages'])) {
        $session['messages'] = [];
    }
    $session['messages'][] = [
        'dir' => $direction,
        'sender' => $sender,
        'text' => $text,
        'options' => $options,
        'ts' => time(),
    ];
    if (count($session['messages']) > 250) {
        $session['messages'] = array_slice($session['messages'], -250);
    }
}

function recordOutgoingBotHistory($text, $options = []) {
    if (isset($GLOBALS['ACTIVE_WA_SESSION']) && isset($GLOBALS['ACTIVE_WA_SESSION_FILE'])) {
        appendChatHistory($GLOBALS['ACTIVE_WA_SESSION'], 'out', 'bot', $text, $options);
        saveSession($GLOBALS['ACTIVE_WA_SESSION_FILE'], $GLOBALS['ACTIVE_WA_SESSION']);
    }
}

function loadSession($file, $phone, $profileName) {
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data) && isset($data['step'])) {
            return $data;
        }
    }
    return createFreshSession($phone, $profileName);
}

function saveSession($file, $session) {
    $session['updated_at'] = time();
    @file_put_contents($file, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function findMatchedOption($options, $selectedId, $userText) {
    $trimmed = trim((string)$userText);
    if (preg_match('/^\d+$/', $trimmed)) {
        $idx = ((int)$trimmed) - 1;
        if (isset($options[$idx])) {
            return $options[$idx];
        }
    }
    $lower = strtolower($trimmed);
    foreach ($options as $opt) {
        if ($selectedId !== '' && ($opt['id'] ?? '') === $selectedId) {
            return $opt;
        }
        $titleLower = strtolower(trim((string)($opt['title'] ?? '')));
        $valLower = strtolower(trim((string)($opt['value'] ?? '')));
        if ($lower !== '' && ($titleLower === $lower || $valLower === $lower)) {
            return $opt;
        }
    }
    return null;
}

function findAllMatchedOptions($options, $userText) {
    $trimmed = trim((string)$userText);
    if ($trimmed === '') return [];

    $matched = [];
    $seenIdx = [];
    $tokens = preg_split('/[,;\n&]+/', $trimmed);
    if (count($tokens) === 1 && preg_match('/^\d+(\s+\d+)+$/', $trimmed)) {
        $tokens = preg_split('/\s+/', $trimmed);
    }

    foreach ($tokens as $rawTok) {
        $tok = trim($rawTok);
        if ($tok === '') continue;
        if (preg_match('/^(\d+)\.?$/', $tok, $m)) {
            $idx = ((int)$m[1]) - 1;
            if (isset($options[$idx]) && !isset($seenIdx[$idx])) {
                $seenIdx[$idx] = true;
                $matched[] = $options[$idx];
            }
            continue;
        }
        $tokLower = strtolower($tok);
        foreach ($options as $idx => $opt) {
            if (isset($seenIdx[$idx])) continue;
            $titleLower = strtolower(trim((string)($opt['title'] ?? '')));
            $valLower = strtolower(trim((string)($opt['value'] ?? '')));
            if ($titleLower === $tokLower || $valLower === $tokLower || ($tokLower !== '' && strpos($titleLower, $tokLower) !== false)) {
                $seenIdx[$idx] = true;
                $matched[] = $opt;
                break;
            }
        }
    }
    return $matched;
}

function safeStrLen($str) {
    if (function_exists('mb_strlen')) {
        return mb_strlen((string)$str, 'UTF-8');
    }
    $chars = preg_split('//u', (string)$str, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($chars) ? count($chars) : strlen((string)$str);
}

function safeSubStr($str, $start, $length) {
    if (function_exists('mb_substr')) {
        return mb_substr((string)$str, $start, $length, 'UTF-8');
    }
    $chars = preg_split('//u', (string)$str, -1, PREG_SPLIT_NO_EMPTY);
    if (is_array($chars)) {
        return implode('', array_slice($chars, $start, $length));
    }
    return substr((string)$str, $start, $length);
}

function logWebhookDebug($msg) {
    @file_put_contents(
        SESSIONS_DIR . '/webhook_debug.log',
        '[' . gmdate('Y-m-d H:i:s') . '] ' . $msg . "\n",
        FILE_APPEND
    );
}

// ==================== IN-CHAT GOOGLE CALENDAR SLOT ENGINE ====================

function loadLocalBookedSlots() {
    $f = SESSIONS_DIR . '/booked_slots.json';
    if (!file_exists($f)) return [];
    $d = json_decode(@file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function saveLocalBookedSlot($slotId) {
    if (!$slotId) return;
    $f = SESSIONS_DIR . '/booked_slots.json';
    $list = loadLocalBookedSlots();
    if (!in_array($slotId, $list, true)) {
        $list[] = $slotId;
        if (count($list) > 300) $list = array_slice($list, -300);
        @file_put_contents($f, json_encode($list), LOCK_EX);
    }
}

function fetchCalendarDays() {
    $baseUrl = getActiveGoogleScriptUrl();
    $calEmail = getActiveCalendarEmail();
    $url = $baseUrl . (strpos($baseUrl, '?') === false ? '?' : '&') . 'action=GET_CALENDAR_SLOTS'
        . ($calEmail !== '' ? ('&calendarId=' . rawurlencode($calEmail)) : '');
    $ch = curl_init($url);
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $bookedLocal = loadLocalBookedSlots();
    if ($code >= 200 && $code < 300 && $res) {
        $parsed = json_decode($res, true);
        if (!empty($parsed['ok']) && !empty($parsed['days']) && is_array($parsed['days'])) {
            // Also filter out any locally booked slots just in case
            $filteredDays = [];
            foreach ($parsed['days'] as $day) {
                $free = [];
                foreach (($day['slots'] ?? []) as $sl) {
                    if (!in_array($sl['id'] ?? '', $bookedLocal, true)) {
                        $free[] = $sl;
                    }
                }
                if (!empty($free)) {
                    $day['slots'] = $free;
                    $filteredDays[] = $day;
                }
            }
            if (!empty($filteredDays)) return $filteredDays;
        }
    }

    // Fallback IST schedule if Apps Script Calendar GET isn't deployed yet
    $tz = new DateTimeZone('Asia/Kolkata');
    $now = new DateTime('now', $tz);
    $minTs = time() + 3600;
    $hours = [10, 11, 12, 14, 15, 16, 17, 18];
    $daysOut = [];

    for ($offset = 0; $offset < 14 && count($daysOut) < 8; $offset++) {
        $d = clone $now;
        $d->modify("+{$offset} day");
        $dow = (int)$d->format('w');
        if ($dow === 0 || $dow === 6) continue; // Skip Saturday & Sunday
        $dateKey = $d->format('Y-m-d');
        $freeSlots = [];
        foreach ($hours as $hr) {
            $slotStart = new DateTime($dateKey . sprintf(' %02d:00:00', $hr), $tz);
            if ($slotStart->getTimestamp() < $minTs) continue;
            $slotEnd = clone $slotStart;
            $slotEnd->modify('+30 minutes');
            $sid = $slotStart->format('Y-m-d_Hi');
            if (in_array($sid, $bookedLocal, true)) continue;
            $freeSlots[] = [
                'id' => $sid,
                'label' => $slotStart->format('h:i A'),
                'isoStart' => $slotStart->format(DateTime::ATOM),
                'isoEnd' => $slotEnd->format(DateTime::ATOM),
            ];
        }
        if (!empty($freeSlots)) {
            $prefix = $offset === 0 ? 'Today • ' : ($offset === 1 ? 'Tomorrow • ' : '');
            $daysOut[] = [
                'dateKey' => $dateKey,
                'label' => $prefix . $d->format('D, d M'),
                'displayDate' => $d->format('D, d M Y'),
                'slots' => $freeSlots,
            ];
        }
    }
    return $daysOut;
}

function sendCalendarDatePicker($phoneNumberId, $to, $bodyText, $days, $langCode = 'en') {
    $rt = getBotRuntimeStrings($langCode);
    $rows = [];
    foreach (array_slice($days, 0, 10) as $idx => $day) {
        $count = count($day['slots'] ?? []);
        $rows[] = [
            'id' => 'calday_' . ($day['dateKey'] ?? $idx),
            'title' => safeSubStr($day['label'] ?? $day['displayDate'], 0, 24),
            'description' => safeSubStr($count . ' ' . $rt['slots_avail_suffix'], 0, 72),
        ];
    }
    if (empty($rows)) {
        sendWhatsAppText($phoneNumberId, $to, $rt['slots_full']);
        return;
    }
    sendWhatsAppList($phoneNumberId, $to, $bodyText, $rt['select_date_btn'], $rt['avail_dates_sec'], $rows);
}

function sendCalendarTimePicker($phoneNumberId, $to, $day, $prefixMsg = '', $langCode = 'en') {
    $rt = getBotRuntimeStrings($langCode);
    $slots = $day['slots'] ?? [];
    $label = $day['displayDate'] ?? ($day['label'] ?? 'Selected Date');
    $headerText = strtr($rt['time_header'], ['{date}' => $label]);
    $body = ($prefixMsg ? $prefixMsg . "\n\n" : '') . $headerText;

    if (count($slots) <= 9) {
        $rows = [];
        foreach ($slots as $sl) {
            $rows[] = [
                'id' => 'calslot_' . ($sl['id'] ?? ''),
                'title' => safeSubStr(($sl['label'] ?? '') . ' IST', 0, 24),
                'description' => safeSubStr($rt['slot_desc'], 0, 72),
            ];
        }
        $rows[] = [
            'id' => 'cal_back_date',
            'title' => safeSubStr($rt['back_date_title'], 0, 24),
            'description' => safeSubStr($rt['back_date_desc'], 0, 72),
        ];
        sendWhatsAppList($phoneNumberId, $to, $body, $rt['pick_time_btn'], $rt['open_timings_sec'], $rows);
    } else {
        $opts = [];
        foreach ($slots as $sl) {
            $opts[] = ['id' => 'calslot_' . ($sl['id'] ?? ''), 'title' => ($sl['label'] ?? '') . ' IST'];
        }
        $opts[] = ['id' => 'cal_back_date', 'title' => $rt['back_date_title']];
        sendNumberedMenu($phoneNumberId, $to, $body, $opts, false);
    }
}

function findMatchedCalendarDay($days, $selectedId, $userText) {
    $trimmed = trim((string)$userText);
    if (preg_match('/^\d+$/', $trimmed)) {
        $idx = ((int)$trimmed) - 1;
        if (isset($days[$idx])) return $days[$idx];
    }
    $lower = strtolower($trimmed);
    foreach ($days as $day) {
        if ($selectedId !== '' && $selectedId === ('calday_' . ($day['dateKey'] ?? ''))) {
            return $day;
        }
        if ($lower !== '' && (
            strtolower($day['label'] ?? '') === $lower ||
            strtolower($day['displayDate'] ?? '') === $lower ||
            strpos(strtolower($day['label'] ?? ''), $lower) !== false
        )) {
            return $day;
        }
    }
    return null;
}

function findMatchedCalendarSlot($slots, $selectedId, $userText) {
    $trimmed = trim((string)$userText);
    if (preg_match('/^\d+$/', $trimmed)) {
        $idx = ((int)$trimmed) - 1;
        if (isset($slots[$idx])) return $slots[$idx];
    }
    $lower = strtolower(str_replace(' ist', '', $trimmed));
    foreach ($slots as $sl) {
        if ($selectedId !== '' && $selectedId === ('calslot_' . ($sl['id'] ?? ''))) {
            return $sl;
        }
        $lbl = strtolower(trim((string)($sl['label'] ?? '')));
        if ($lower !== '' && ($lbl === $lower || strpos($lbl, $lower) !== false)) {
            return $sl;
        }
    }
    return null;
}

function bookCalendarSlotOnGoogle($session, $day, $slot, $workflow) {
    $industry = $session['profile']['businessType'] ?? '';
    if ($industry === 'WhatsApp Funnel Lead') $industry = '';
    if ($industry === '' && !empty($session['profile']['businessName'])) {
        $industry = $session['profile']['businessName'];
    }
    $payload = [
        'action' => 'BOOK_CALENDAR_SLOT',
        'name' => $session['profile']['name'] ?? 'WhatsApp Lead',
        'phone' => $session['profile']['phone'] ?? '',
        'email' => $session['profile']['email'] ?? '',
        'industry' => $industry,
        'workflowName' => $session['workflow_name'] ?: ($workflow['name'] ?? 'Reach Skyline Qualification Funnel'),
        'isoStart' => $slot['isoStart'] ?? '',
        'isoEnd' => $slot['isoEnd'] ?? '',
        'calendarId' => getActiveCalendarEmail(),
    ];

    $ch = curl_init(getActiveGoogleScriptUrl());
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: text/plain;charset=utf-8']);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code >= 200 && $code < 300 && $res) {
        $parsed = json_decode($res, true);
        if (!empty($parsed['error']) && $parsed['error'] === 'slot_taken') {
            return ['slot_taken' => true];
        }
        if (!empty($parsed['ok'])) {
            saveLocalBookedSlot($slot['id'] ?? '');
            $finalLbl = $parsed['slotLabel'] ?: (($day['displayDate'] ?? '') . ' • ' . ($slot['label'] ?? '') . ' IST');
            $meetLink = trim((string)($parsed['meetLink'] ?? ''));
            saveBookedAppointment($session, $day, $slot, $finalLbl, $workflow, $meetLink);
            return ['ok' => true, 'slotLabel' => $finalLbl, 'meetLink' => $meetLink];
        }
    }

    saveLocalBookedSlot($slot['id'] ?? '');
    $fallbackLbl = ($day['displayDate'] ?? '') . ' • ' . ($slot['label'] ?? '') . ' IST';
    saveBookedAppointment($session, $day, $slot, $fallbackLbl, $workflow, '');
    return ['ok' => true, 'slotLabel' => $fallbackLbl, 'meetLink' => ''];
}

function saveBookedAppointment($session, $day, $slot, $slotLabel, $workflow, $meetLink = '') {
    $file = SESSIONS_DIR . '/bookings.json';
    $list = [];
    if (file_exists($file)) {
        $decoded = json_decode(@file_get_contents($file), true);
        if (is_array($decoded)) $list = $decoded;
    }

    $slotTs = !empty($slot['isoStart']) ? (int)strtotime((string)$slot['isoStart']) : 0;
    if ($slotTs <= 0) return;

    $phone = preg_replace('/\D/', '', (string)($session['profile']['phone'] ?? ''));
    if ($phone === '') return;

    $newBooking = [
        'booking_id' => 'bk_' . $phone . '_' . time(),
        'phone' => $phone,
        'phone_number_id' => $session['phone_number_id'] ?: WA_PHONE_NUMBER_ID,
        'name' => trim((string)($session['profile']['name'] ?? 'there')) ?: 'there',
        'industry' => trim((string)($session['profile']['businessType'] ?? $session['profile']['businessName'] ?? '')),
        'workflow_id' => $session['workflow_id'] ?: ($workflow['id'] ?? 'wf_qualification'),
        'workflow_name' => $session['workflow_name'] ?: ($workflow['name'] ?? 'Reach Skyline Qualification Funnel'),
        'reminder_enabled' => !empty($workflow['reminder_enabled']),
        'reminder_minutes' => max(5, (int)($workflow['reminder_minutes'] ?? WA_REMINDER_BEFORE_MINS)),
        'slot_id' => $slot['id'] ?? '',
        'slot_label' => $slotLabel,
        'slot_date' => $day['displayDate'] ?? date('D, d M Y', $slotTs),
        'slot_time' => ($slot['label'] ?? date('h:i A', $slotTs)) . ' IST',
        'slot_ts' => $slotTs,
        'meet_link' => $meetLink,
        'booked_at' => time(),
        'last_user_msg_at' => (int)($session['last_user_msg_at'] ?? time()),
        'is_ad_lead' => !empty($session['ad_source_id']),
        'reminded' => false,
        'reminded_at' => 0,
        'reminder_mode' => '',
    ];
    $list[] = $newBooking;

    if (count($list) > 500) {
        $list = array_slice($list, -500);
    }
    @file_put_contents($file, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    sendAppointmentBookingEmail($newBooking);
}
?>
