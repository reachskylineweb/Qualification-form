<?php
/**
 * Reach Skyline — Official Meta WhatsApp Cloud API Qualification Funnel Webhook
 * Endpoint: https://reachskyline.com/chat-session/whatsapp-webhook.php
 *
 * Flow:
 * 1. User clicks Meta Click-to-WhatsApp Ad (or sends "Hi")
 * 2. Auto-captures WhatsApp Profile Name + Verified Phone Number
 * 3. Warm greeting -> Company / Business Name -> Role / Designation (Interactive List)
 * 4. Full Qualification Chatbot (Q1 to Q13) with Clickable Buttons & Interactive Lists
 *    + Exact conditional branching after Marketing Spend ("No spend yet" -> Priority Areas; Paid -> ROI)
 * 5. Real-time sync to Google Sheets on every single step
 * 6. Appointment Booking (Google Calendar CTA URL Button or Team Schedule) + Social Links
 */

// ==================== CONFIGURATION ====================
require_once __DIR__ . '/wa-config.php';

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
    echo json_encode([
        'ok' => true,
        'service' => 'Reach Skyline WhatsApp Qualification Funnel Webhook',
        'verify_token_ready' => true,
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

// Always return 200 OK quickly to Meta after processing
http_response_code(200);
header('Content-Type: application/json');

if (!$payload || empty($payload['entry'])) {
    echo json_encode(['status' => 'ignored']);
    exit;
}

$value = $payload['entry'][0]['changes'][0]['value'] ?? null;
if (!$value || empty($value['messages'])) {
    // Delivery/read status webhook — ignore cleanly
    echo json_encode(['status' => 'no_messages']);
    exit;
}

$message = $value['messages'][0];
$contact = $value['contacts'][0] ?? [];

$fromPhone = $message['from'] ?? '';
$msgId = $message['id'] ?? '';
$msgType = $message['type'] ?? '';
$profileName = trim($contact['profile']['name'] ?? 'there');
$activePhoneNumberId = $value['metadata']['phone_number_id'] ?? WA_PHONE_NUMBER_ID;

if (!$fromPhone) {
    echo json_encode(['status' => 'no_sender']);
    exit;
}

// Extract user's reply (text, interactive button, or interactive list row)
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
}

// ==================== 3. SESSION MANAGEMENT & DEDUP ====================
$sessionFile = SESSIONS_DIR . '/' . preg_replace('/\D/', '', $fromPhone) . '.json';
$session = loadSession($sessionFile, $fromPhone, $profileName);

// Prevent duplicate processing on Meta webhook retries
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

// Record incoming user message into chat history (for wa-inbox.php Live Inbox!)
$incomingDisplay = $userText ?: ('[' . ($msgType ?: 'message') . ']');
appendChatHistory($session, 'in', 'customer', $incomingDisplay);

// Mark message as read (blue ticks)
markMessageAsRead($activePhoneNumberId, $msgId);

$lowerText = strtolower(trim($userText));

// If team manually paused the bot for this customer in wa-inbox.php, log message & do NOT auto-reply
if (!empty($session['bot_paused']) && !in_array($lowerText, ['restart', 'reset'], true)) {
    saveSession($sessionFile, $session);
    echo json_encode(['status' => 'bot_paused_logged']);
    exit;
}

// Restart trigger (manual "restart"/"reset", or new greeting after completing previous session)
if (
    in_array($lowerText, ['restart', 'reset', 'start over'], true) ||
    ($session['step'] === 'completed' && in_array($lowerText, ['hi', 'hello', 'hey', 'start'], true))
) {
    $prevMessages = $session['messages'] ?? [];
    $session = createFreshSession($fromPhone, $profileName);
    $session['last_msg_id'] = $msgId;
    $session['phone_number_id'] = $activePhoneNumberId;
    $session['last_user_msg_at'] = time();
    $session['messages'] = $prevMessages;
}

// Expose session ref for outgoing history logging
$GLOBALS['ACTIVE_WA_SESSION'] = &$session;
$GLOBALS['ACTIVE_WA_SESSION_FILE'] = $sessionFile;

// ==================== 4. CONVERSATION STATE MACHINE ====================
$firstName = explode(' ', trim($session['profile']['name'] ?: 'there'))[0];
$bizName = $session['profile']['businessName'] ?: 'your business';
$step = $session['step'];

switch ($step) {
    // --- STEP 0: NEW VISITOR FROM AD / FIRST MESSAGE ---
    case 'start':
        $session['step'] = 'ask_company';
        saveSession($sessionFile, $session);

        $greeting = "Hi {$firstName}! 👋 Good to connect with *Reach Skyline*!\n\n"
            . "To make our upcoming 1-on-1 discovery session truly relevant to you, let's do a quick 2-minute check-in right here.\n\n"
            . "First, what is your *Company / Business Name*?";
        sendWhatsAppText($activePhoneNumberId, $fromPhone, $greeting);
        syncToGoogleSheet($session, 'WA_STARTED', 'WhatsApp Funnel Started (Asked Company Name)');
        break;

    // --- STEP 1: COMPANY / BUSINESS NAME ---
    case 'ask_company':
        if (safeStrLen($userText) < 2) {
            sendWhatsAppText($activePhoneNumberId, $fromPhone, "Please reply with your *Company / Business Name* so we can continue.");
            break;
        }
        $session['profile']['businessName'] = $userText;
        $bizName = $userText;
        $session['step'] = 'ask_role';
        saveSession($sessionFile, $session);

        sendRoleList($activePhoneNumberId, $fromPhone, $firstName, $bizName);
        syncToGoogleSheet($session, 'WA_COMPANY_ENTERED', 'WhatsApp: Entered Company Name (Asked Role)');
        break;

    // --- STEP 2: DESIGNATION / ROLE ---
    case 'ask_role':
        $roleMap = getRoleOptions();
        $chosenRole = resolveOptionValue($roleMap, $selectedId, $userText);

        if (!$chosenRole) {
            sendRoleList($activePhoneNumberId, $fromPhone, $firstName, $bizName, "Please tap *Select Your Role* below to choose your designation:");
            break;
        }

        if ($chosenRole === 'Others') {
            $session['step'] = 'ask_role_custom';
            saveSession($sessionFile, $session);
            sendWhatsAppText($activePhoneNumberId, $fromPhone, "Got it! Please type your exact *Role / Designation* at *{$bizName}*:");
            break;
        }

        $session['profile']['designation'] = $chosenRole;
        $session['step'] = 'revenue_today';
        saveSession($sessionFile, $session);

        sendQuestion($activePhoneNumberId, $fromPhone, 'revenue_today', $session, '');
        syncToGoogleSheet($session, 'WA_ROLE_SELECTED', 'WhatsApp: Selected Role (At Q1: Monthly Revenue)');
        break;

    case 'ask_role_custom':
        if (safeStrLen($userText) < 2) {
            sendWhatsAppText($activePhoneNumberId, $fromPhone, "Please type your *Role / Designation* so we can proceed.");
            break;
        }
        $session['profile']['designation'] = $userText;
        $session['step'] = 'revenue_today';
        saveSession($sessionFile, $session);

        sendQuestion($activePhoneNumberId, $fromPhone, 'revenue_today', $session, '');
        syncToGoogleSheet($session, 'WA_ROLE_SELECTED', 'WhatsApp: Entered Custom Role (At Q1: Monthly Revenue)');
        break;

    // --- Q1 to Q13: QUALIFICATION CHATBOT QUESTIONS ---
    case 'revenue_today':
    case 'team_size':
    case 'market_size':
    case 'profitability':
    case 'future_revenue':
    case 'future_timeline':
    case 'has_strategy':
    case 'marketing_spend':
    case 'marketing_conversion':
    case 'funnel_automated':
    case 'capabilities_interest':
    case 'appointment_preference':
        $qDef = getQuestionDefinition($step, $firstName, $bizName);
        $matchedOpt = findMatchedOption($qDef['options'], $selectedId, $userText);

        if (!$matchedOpt) {
            // Re-prompt cleanly with the clickable options
            sendQuestion($activePhoneNumberId, $fromPhone, $step, $session, "Please choose one of the options below 👇");
            break;
        }

        // Save answer
        if ($step === 'capabilities_interest') {
            $session['qualification']['capabilities_selected'] = [$matchedOpt['value']];
        } else {
            $session['qualification'][$step] = $matchedOpt['value'];
        }

        $reaction = $matchedOpt['reaction'] ?? '';

        // Handle final step (appointment_preference)
        if ($step === 'appointment_preference') {
            $isSelfBook = ($matchedOpt['value'] === 'Book by myself');
            $session['qualification']['appointment_booked_link_clicked'] = $isSelfBook
                ? 'WhatsApp: Sent Calendar Link'
                : 'WhatsApp: Team to schedule';
            $session['step'] = 'completed';
            saveSession($sessionFile, $session);

            sendThankYouAndBooking($activePhoneNumberId, $fromPhone, $firstName, $bizName, $isSelfBook);
            syncToGoogleSheet($session, 'COMPLETED', "WhatsApp Completed ({$matchedOpt['value']})");
            break;
        }

        // Determine next question (with exact conditional branching after marketing_spend!)
        $nextStep = getNextStep($step, $matchedOpt['value']);
        $session['step'] = $nextStep;
        saveSession($sessionFile, $session);

        sendQuestion($activePhoneNumberId, $fromPhone, $nextStep, $session, $reaction);
        syncToGoogleSheet(
            $session,
            'CHAT_STEP_' . strtoupper($step),
            "WhatsApp: Answered {$step} (Next: {$nextStep})"
        );
        break;

    // --- COMPLETED STATE ---
    case 'completed':
    default:
        sendWhatsAppText(
            $activePhoneNumberId,
            $fromPhone,
            "Thank you again, {$firstName}! Your details for *{$bizName}* are already saved with our team. See you on the live call! 🙌\n\n_(Reply *restart* anytime if you want to submit another enquiry.)_"
        );
        break;
}

echo json_encode(['status' => 'ok', 'step' => $session['step']]);
exit;

// ==================== FLOW DEFINITIONS (EXACT MATCH TO WEB CHATBOT) ====================

function getRoleOptions() {
    return [
        ['id' => 'role_founder',   'title' => 'Founder / Co-Founder',    'value' => 'Founder / Co-Founder'],
        ['id' => 'role_ceo',       'title' => 'CEO / Managing Director', 'value' => 'CEO / Managing Director'],
        ['id' => 'role_owner',     'title' => 'Owner / Proprietor',      'value' => 'Owner / Proprietor'],
        ['id' => 'role_director',  'title' => 'Director / Partner',      'value' => 'Director / Partner'],
        ['id' => 'role_cmo',       'title' => 'CMO / Marketing Head',    'value' => 'CMO / Marketing Head'],
        ['id' => 'role_sales',     'title' => 'VP / Head of Sales',      'value' => 'VP / Head of Sales'],
        ['id' => 'role_gm',        'title' => 'Business Head / GM',      'value' => 'Business Head / GM'],
        ['id' => 'role_manager',   'title' => 'Manager / Team Lead',     'value' => 'Manager / Team Lead'],
        ['id' => 'role_others',    'title' => 'Others',                  'value' => 'Others'],
    ];
}

function getNextStep($currentStep, $selectedValue) {
    // Exact conditional branching from ChatbotFlow.jsx:
    // - marketing_spend === 'No spend yet' -> jump straight to capabilities_interest
    // - marketing_spend !== 'No spend yet' -> skip marketing_leads, jump straight to marketing_conversion (ROI)
    if ($currentStep === 'marketing_spend') {
        if ($selectedValue === 'No spend yet') {
            return 'capabilities_interest';
        }
        return 'marketing_conversion';
    }

    $order = [
        'revenue_today'          => 'team_size',
        'team_size'              => 'market_size',
        'market_size'            => 'profitability',
        'profitability'          => 'future_revenue',
        'future_revenue'         => 'future_timeline',
        'future_timeline'        => 'has_strategy',
        'has_strategy'           => 'marketing_spend',
        'marketing_conversion'   => 'funnel_automated',
        'funnel_automated'       => 'capabilities_interest',
        'capabilities_interest'  => 'appointment_preference',
    ];

    return $order[$currentStep] ?? 'appointment_preference';
}

function getQuestionDefinition($stepId, $firstName, $bizName) {
    switch ($stepId) {
        case 'revenue_today':
            return [
                'ui' => 'list',
                'button' => 'Select Revenue',
                'section' => 'Monthly Revenue',
                'body' => "Hey {$firstName}, Ram here from *Reach Skyline*! Thank you for sharing your details about *{$bizName}*.\n\nTo make our upcoming conversation truly relevant to you, what is your *current monthly revenue*?",
                'options' => [
                    ['id' => 'rev_1', 'title' => 'Pre-revenue / Startup', 'desc' => 'Starting up', 'value' => 'Pre-revenue',
                     'reaction' => "Starting from scratch is always a bold move, {$firstName}. Building the right foundation early on makes all the difference."],
                    ['id' => 'rev_2', 'title' => '₹1L to ₹5L / month', 'value' => '₹1L to ₹5L / mo',
                     'reaction' => "That is a great early run rate. You already have paying customers for what you offer."],
                    ['id' => 'rev_3', 'title' => '₹5L to ₹25L / month', 'value' => '₹5L to ₹25L / mo',
                     'reaction' => "That is a solid monthly run rate, {$firstName}. You clearly have strong product-market fit at {$bizName}."],
                    ['id' => 'rev_4', 'title' => '₹25L to ₹1Cr / month', 'value' => '₹25L to ₹1Cr / mo',
                     'reaction' => "Generating ₹25L+ a month takes real execution. You have built strong traction in your market."],
                    ['id' => 'rev_5', 'title' => 'Above ₹1Cr / month', 'value' => 'Above ₹1Cr / mo',
                     'reaction' => "Crossing ₹1Cr a month is a major milestone, {$firstName}. Huge respect for scaling {$bizName} to this level."],
                ],
            ];

        case 'team_size':
            return [
                'ui' => 'list',
                'button' => 'Select Team Size',
                'section' => 'Current Team Size',
                'body' => "How big is the team working with you right now?",
                'options' => [
                    ['id' => 'tm_1', 'title' => 'Just me (1)', 'value' => '1',
                     'reaction' => "Running the entire operation as a solo founder takes serious dedication. You are wearing every hat right now."],
                    ['id' => 'tm_2', 'title' => '2 to 5 people', 'value' => '2 to 5',
                     'reaction' => "A lean, close-knit team is always fast on execution and easy to coordinate."],
                    ['id' => 'tm_3', 'title' => '6 to 15 people', 'value' => '6 to 15',
                     'reaction' => "That is a healthy team size with dedicated people handling key functions."],
                    ['id' => 'tm_4', 'title' => '16 to 50 people', 'value' => '16 to 50',
                     'reaction' => "Managing a team of that size means your day-to-day operations are moving at a strong pace."],
                    ['id' => 'tm_5', 'title' => '50+ people', 'value' => '50+',
                     'reaction' => "That is a full-fledged organization with strong manpower behind {$bizName}."],
                ],
            ];

        case 'market_size':
            return [
                'ui' => 'list',
                'button' => 'Select Market Reach',
                'section' => 'Customer Reach',
                'body' => "Where do most of your customers come from today?",
                'options' => [
                    ['id' => 'mk_1', 'title' => 'Single City', 'desc' => 'Within my city', 'value' => 'Single City',
                     'reaction' => "Building a strong reputation in your home city first is always a great foundation."],
                    ['id' => 'mk_2', 'title' => 'Nearby Cities/Districts', 'value' => 'Multi-City / District Level',
                     'reaction' => "Expanding across nearby districts shows your brand reputation is travelling well."],
                    ['id' => 'mk_3', 'title' => 'Across the Entire State', 'value' => 'State-Wide',
                     'reaction' => "Serving customers across the entire state gives you a wide market to operate in."],
                    ['id' => 'mk_4', 'title' => 'Regional (Multi-State)', 'value' => 'Regional (Multi-State)',
                     'reaction' => "Having an active customer base across multiple states is a strong position to be in."],
                    ['id' => 'mk_5', 'title' => 'Pan-India', 'desc' => 'Across India', 'value' => 'Pan-India',
                     'reaction' => "Operating pan-India is fantastic because your growth is not limited to a single region."],
                    ['id' => 'mk_6', 'title' => 'India + Overseas', 'desc' => 'India + Selected Countries', 'value' => 'International',
                     'reaction' => "Serving both Indian and overseas clients is a great mix for long-term stability."],
                    ['id' => 'mk_7', 'title' => 'Worldwide', 'desc' => 'Global Clients', 'value' => 'Worldwide',
                     'reaction' => "Serving clients around the world is a major advantage for {$bizName}."],
                ],
            ];

        case 'profitability':
            return [
                'ui' => 'list',
                'button' => 'Select Profit Margin',
                'section' => 'Profit Margin',
                'body' => "What does your current monthly profit margin look like?",
                'options' => [
                    ['id' => 'pr_1', 'title' => 'Negative Profit', 'desc' => 'In Loss / Investing', 'value' => 'Negative Profit',
                     'reaction' => "I appreciate your honesty, {$firstName}. Almost every growing business goes through an investment phase before turning profitable."],
                    ['id' => 'pr_2', 'title' => 'Break-even', 'desc' => 'No Profit, No Loss', 'value' => 'Break-even',
                     'reaction' => "Covering all your operating costs is a solid baseline as you work toward healthy monthly margins."],
                    ['id' => 'pr_3', 'title' => '0% to 9% Margin', 'value' => '0% to 9% Margin',
                     'reaction' => "Staying profitable while running operations is good, even if the margin feels a bit tight right now."],
                    ['id' => 'pr_4', 'title' => '10% to 19% Margin', 'desc' => 'Good Margin', 'value' => '10% to 19% (Good Margin)',
                     'reaction' => "A 10% to 19% margin is a healthy, sustainable range for a growing business."],
                    ['id' => 'pr_5', 'title' => '20% to 29% Margin', 'desc' => 'Strong Margin', 'value' => '20% to 29% (Strong Margin)',
                     'reaction' => "Maintaining a 20%+ margin means your pricing and operations are well balanced."],
                    ['id' => 'pr_6', 'title' => '30% & Above', 'desc' => 'High Margin', 'value' => '30%+ Margin',
                     'reaction' => "A 30%+ margin is impressive and gives you strong room to scale."],
                ],
            ];

        case 'future_revenue':
            return [
                'ui' => 'list',
                'button' => 'Select Growth Goal',
                'section' => 'Revenue Growth Goal',
                'body' => "Looking ahead, where do you want to take *{$bizName}*'s revenue next?",
                'options' => [
                    ['id' => 'fg_1', 'title' => '1x (Consistent Growth)', 'value' => '1x',
                     'reaction' => "Making your current revenue steady and predictable month after month is a very practical priority."],
                    ['id' => 'fg_2', 'title' => '3x Growth', 'value' => '3x',
                     'reaction' => "Tripling from where you are today is an exciting and achievable milestone to aim for."],
                    ['id' => 'fg_3', 'title' => '7x Growth', 'value' => '7x',
                     'reaction' => "Aiming for 7x growth shows you have ambitious plans for {$bizName}."],
                    ['id' => 'fg_4', 'title' => '10x Growth', 'value' => '10x',
                     'reaction' => "I love that 10x ambition, {$firstName}. Thinking big is how category leaders are built."],
                ],
            ];

        case 'future_timeline':
            return [
                'ui' => 'list',
                'button' => 'Select Timeline',
                'section' => 'Target Timeline',
                'body' => "What timeline do you have in mind to reach that goal?",
                'options' => [
                    ['id' => 'tl_1', 'title' => '1 Month', 'value' => '1 Month',
                     'reaction' => "You are looking at an immediate, fast-paced sprint right now."],
                    ['id' => 'tl_2', 'title' => '6 Months', 'value' => '6 Months',
                     'reaction' => "Six months is a great runway to see meaningful growth in a business."],
                    ['id' => 'tl_3', 'title' => '1 Year', 'value' => '1 Year',
                     'reaction' => "A one-year horizon gives you the right room to build something solid and sustainable."],
                    ['id' => 'tl_4', 'title' => '3 Years', 'value' => '3 Years',
                     'reaction' => "Having a clear three-year vision shows you are building {$bizName} for long-term success."],
                ],
            ];

        case 'has_strategy':
            return [
                'ui' => 'buttons',
                'body' => "Do you already have a clear roadmap or strategy in place to achieve this?",
                'options' => [
                    ['id' => 'st_yes', 'title' => 'Yes, clear strategy', 'value' => 'Yes',
                     'reaction' => "Having clarity on your strategy already puts you ahead of most businesses."],
                    ['id' => 'st_no', 'title' => 'No, figuring it out', 'value' => 'No',
                     'reaction' => "Fair enough, {$firstName}. Many founders have a clear target in mind, and mapping out the right strategy is the natural next step."],
                ],
            ];

        case 'marketing_spend':
            return [
                'ui' => 'list',
                'button' => 'Select Ad Spend',
                'section' => 'Monthly Ad Spend',
                'body' => "Moving to your current marketing, roughly how much do you invest in ads or marketing each month?",
                'options' => [
                    ['id' => 'sp_0', 'title' => 'No spend yet', 'value' => 'No spend yet',
                     'reaction' => "Interesting, so {$bizName} has grown purely through organic channels without paid ads so far."],
                    ['id' => 'sp_1', 'title' => 'Under ₹50k / month', 'value' => 'Under ₹50k / month',
                     'reaction' => "You are testing the waters with a lean monthly marketing budget right now."],
                    ['id' => 'sp_2', 'title' => '₹50k to ₹2L / month', 'value' => '₹50k to ₹2L / month',
                     'reaction' => "That is a consistent monthly budget to keep campaigns running steadily."],
                    ['id' => 'sp_3', 'title' => '₹2L to ₹5L / month', 'value' => '₹2L to ₹5L / month',
                     'reaction' => "Investing ₹2L to ₹5L a month shows you are actively pushing for scale."],
                    ['id' => 'sp_4', 'title' => '₹5L to ₹10L / month', 'value' => '₹5L to ₹10L / month',
                     'reaction' => "A ₹5L to ₹10L monthly budget provides strong fuel for consistent customer acquisition."],
                    ['id' => 'sp_5', 'title' => 'Above ₹10L / month', 'value' => 'Above ₹10L / month',
                     'reaction' => "Investing ₹10L+ every month is serious scale in the market."],
                ],
            ];

        case 'marketing_conversion':
            return [
                'ui' => 'list',
                'button' => 'Select ROI',
                'section' => 'Conversion & ROI',
                'body' => "What does your lead-to-sale conversion rate and overall ROI look like from that marketing spend?",
                'options' => [
                    ['id' => 'roi_1', 'title' => 'Below 2% | Low ROI', 'desc' => 'Below 2% Conversion | Low ROI', 'value' => 'Below 2% Conv | Low ROI',
                     'reaction' => "Seeing leads come in while conversions stay under 2% is a common challenge for growing businesses."],
                    ['id' => 'roi_2', 'title' => '2% to 5% | 1x-2x ROI', 'desc' => '2% to 5% Conversion | 1x to 2x ROI', 'value' => '2% to 5% Conv | 1x to 2x ROI',
                     'reaction' => "A 2% to 5% conversion rate keeps things moving, while 1x to 2x ROI leaves room for better efficiency."],
                    ['id' => 'roi_3', 'title' => '5% to 15% | 3x-5x ROI', 'desc' => '5% to 15% Conversion | 3x to 5x ROI', 'value' => '5% to 15% Conv | 3x to 5x ROI',
                     'reaction' => "A 3x to 5x return with up to 15% conversion means your campaigns are performing well."],
                    ['id' => 'roi_4', 'title' => 'Above 15% | 5x+ ROI', 'desc' => 'Above 15% Conversion | 5x+ ROI', 'value' => 'Above 15% Conv | 5x+ ROI',
                     'reaction' => "Achieving 15%+ conversion and 5x+ ROI is top-tier performance in any industry."],
                    ['id' => 'roi_5', 'title' => 'Not tracked yet', 'desc' => 'Not tracked properly yet', 'value' => 'Not tracked',
                     'reaction' => "That happens quite often when you are focused on running daily operations."],
                ],
            ];

        case 'funnel_automated':
            return [
                'ui' => 'buttons',
                'body' => "Right now, is your lead follow-up and sales process automated?",
                'options' => [
                    ['id' => 'fn_yes',  'title' => 'Yes, fully automated', 'value' => 'Yes',
                     'reaction' => "Having automation in place already saves a lot of daily manual effort for your team."],
                    ['id' => 'fn_no',   'title' => 'No, handled manually', 'value' => 'No',
                     'reaction' => "Handling every follow-up manually across calls and messages definitely takes up significant bandwidth."],
                    ['id' => 'fn_part', 'title' => 'Partially automated', 'value' => 'Partly',
                     'reaction' => "So you have a few tools in place, while your team still handles the rest of the follow-ups manually."],
                ],
            ];

        case 'capabilities_interest':
            return [
                'ui' => 'list',
                'button' => 'Select Priority',
                'section' => 'Top Priority Area',
                'body' => "That gives me a clear picture of *{$bizName}*, {$firstName}. Out of these four areas, which is your top priority right now?",
                'options' => [
                    ['id' => 'cap_1', 'title' => 'Automating your sales',    'value' => 'Automating your sales',    'reaction' => ''],
                    ['id' => 'cap_2', 'title' => 'Optimizing digital spend', 'value' => 'Optimizing digital spend', 'reaction' => ''],
                    ['id' => 'cap_3', 'title' => 'Improving lead quality',   'value' => 'Improving lead quality',   'reaction' => ''],
                    ['id' => 'cap_4', 'title' => 'Others',                   'value' => 'Others',                   'reaction' => ''],
                ],
            ];

        case 'appointment_preference':
        default:
            return [
                'ui' => 'buttons',
                'body' => "Thank you so much for sharing these insights about *{$bizName}*, {$firstName}! It gives me a clear understanding of your current scale and where you want to take the business next.\n\nHow would you like to schedule your *1-on-1 session* with us?",
                'options' => [
                    ['id' => 'apt_self', 'title' => 'Book a slot myself', 'value' => 'Book by myself', 'reaction' => ''],
                    ['id' => 'apt_team', 'title' => 'Have team schedule', 'value' => 'Book for me (Team will contact)', 'reaction' => ''],
                ],
            ];
    }
}

// ==================== SEND INTERACTIVE MESSAGES ====================

function sendRoleList($phoneNumberId, $to, $firstName, $bizName, $customPrompt = '') {
    $body = $customPrompt ?: "Great, *{$bizName}*! What is your *Role / Designation* in the company?";
    $rows = [];
    foreach (getRoleOptions() as $opt) {
        $rows[] = ['id' => $opt['id'], 'title' => $opt['title']];
    }
    sendWhatsAppList($phoneNumberId, $to, $body, 'Select Your Role', 'Your Role', $rows);
}

function sendQuestion($phoneNumberId, $to, $stepId, $session, $reaction = '') {
    $firstName = explode(' ', trim($session['profile']['name'] ?: 'there'))[0];
    $bizName = $session['profile']['businessName'] ?: 'your business';
    $q = getQuestionDefinition($stepId, $firstName, $bizName);

    $body = $reaction ? ($reaction . "\n\n" . $q['body']) : $q['body'];

    if ($q['ui'] === 'buttons') {
        $buttons = [];
        foreach ($q['options'] as $opt) {
            $buttons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => $opt['id'],
                    'title' => safeSubStr($opt['title'], 0, 20),
                ],
            ];
        }
        sendWhatsAppButtons($phoneNumberId, $to, $body, $buttons);
    } else {
        $rows = [];
        foreach ($q['options'] as $opt) {
            $row = [
                'id' => $opt['id'],
                'title' => safeSubStr($opt['title'], 0, 24),
            ];
            if (!empty($opt['desc'])) {
                $row['description'] = safeSubStr($opt['desc'], 0, 72);
            }
            $rows[] = $row;
        }
        sendWhatsAppList($phoneNumberId, $to, $body, $q['button'], $q['section'], $rows);
    }
}

function sendThankYouAndBooking($phoneNumberId, $to, $firstName, $bizName, $isSelfBook) {
    $socialFooter = "\n\n✨ *See you on the live call!*\n\n"
        . "🌐 Website: https://reachskyline.com/\n"
        . "📸 Instagram: https://www.instagram.com/reachskyline?avpt=OXByN3EycTIyamwx\n"
        . "💼 LinkedIn: https://in.linkedin.com/company/reach-skyline\n"
        . "📘 Facebook: https://www.facebook.com/reachskylinedigital/\n"
        . "▶️ YouTube: https://youtube.com/@reachskyline?si=cl7TBcva0ZtsDiQI";

    if ($isSelfBook) {
        $body = "Thank you for your time, *{$firstName}*! 🎉\n\n"
            . "Tap the button below to pick a convenient slot for your 1-on-1 discovery session for *{$bizName}*."
            . $socialFooter;

        // Interactive CTA URL Button directly inside WhatsApp
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => $body],
                'footer' => ['text' => 'Reach Skyline • Embrace Digital'],
                'action' => [
                    'name' => 'cta_url',
                    'parameters' => [
                        'display_text' => 'Book Your 1-on-1 Slot',
                        'url' => GOOGLE_CALENDAR_BOOKING_URL,
                    ],
                ],
            ],
        ];
        $res = callMetaGraphApi($phoneNumberId, $payload);
        // Fallback plain text link if CTA URL is unsupported on a test/legacy account
        if ($res['code'] < 200 || $res['code'] >= 300) {
            sendWhatsAppText($phoneNumberId, $to, $body . "\n\n📅 Book your slot here:\n" . GOOGLE_CALENDAR_BOOKING_URL);
        } else {
            recordOutgoingBotHistory($body, ['📅 Book Your 1-on-1 Slot (Link)']);
        }
    } else {
        $body = "Thank you for your time, *{$firstName}*! 🎉\n\n"
            . "We truly appreciate you sharing your insights and growth goals for *{$bizName}*. Our team is reviewing your details and will reach out to you shortly to schedule your 1-on-1 session!"
            . $socialFooter;
        sendWhatsAppText($phoneNumberId, $to, $body);
    }
}

// ==================== META WHATSAPP CLOUD API CALLERS ====================

function sendWhatsAppText($phoneNumberId, $to, $text) {
    $res = callMetaGraphApi($phoneNumberId, [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'text',
        'text' => [
            'preview_url' => false,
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
    }

    return ['code' => $httpCode, 'body' => $response];
}

// ==================== GOOGLE SHEETS REAL-TIME SYNC ====================

function syncToGoogleSheet($session, $stage, $lastStep) {
    $record = [
        'action' => 'UPSERT_LEAD',
        'sessionId' => $session['session_id'],
        'stage' => $stage,
        'lastStep' => $lastStep,
        'timestamp' => gmdate('c'),
        'profile' => $session['profile'],
        'qualification' => $session['qualification'],
    ];

    $ch = curl_init(GOOGLE_SCRIPT_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($record));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: text/plain;charset=utf-8',
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// ==================== HELPERS ====================

function createFreshSession($phone, $profileName) {
    return [
        'session_id' => 'wa_' . preg_replace('/\D/', '', $phone) . '_' . time(),
        'phone_number_id' => WA_PHONE_NUMBER_ID,
        'step' => 'start',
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
        'dir' => $direction,     // 'in' | 'out'
        'sender' => $sender,     // 'customer' | 'bot' | 'team'
        'text' => $text,
        'options' => $options,
        'ts' => time(),
    ];
    // Keep last 200 messages per conversation so JSON stays super fast
    if (count($session['messages']) > 200) {
        $session['messages'] = array_slice($session['messages'], -200);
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
    @file_put_contents($file, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function resolveOptionValue($options, $selectedId, $userText) {
    $matched = findMatchedOption($options, $selectedId, $userText);
    return $matched ? $matched['value'] : '';
}

function findMatchedOption($options, $selectedId, $userText) {
    $lower = strtolower(trim($userText));
    foreach ($options as $opt) {
        if ($selectedId && $opt['id'] === $selectedId) {
            return $opt;
        }
        if ($lower && (strtolower($opt['title']) === $lower || strtolower($opt['value']) === $lower)) {
            return $opt;
        }
    }
    return null;
}

function safeStrLen($str) {
    if (function_exists('mb_strlen')) {
        return mb_strlen($str, 'UTF-8');
    }
    $chars = preg_split('//u', (string)$str, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($chars) ? count($chars) : strlen((string)$str);
}

function safeSubStr($str, $start, $length) {
    if (function_exists('mb_substr')) {
        return mb_substr($str, $start, $length, 'UTF-8');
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
?>
