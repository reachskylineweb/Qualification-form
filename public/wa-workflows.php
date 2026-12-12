<?php
/**
 * Reach Skyline — Dynamic WhatsApp Workflows Store & Seed Definitions
 * Stored at wa_sessions/workflows.json so workflows & questions can be edited live
 * from wa-inbox.php without touching code!
 */

require_once __DIR__ . '/wa-config.php';

define('WORKFLOWS_FILE', SESSIONS_DIR . '/workflows.json');

function getDefaultQualificationWorkflow() {
    return [
        'id' => 'wf_qualification',
        'name' => 'Reach Skyline Qualification Funnel',
        'description' => 'Full 1-on-1 discovery qualification flow (Company, Role, Revenue to Appointment).',
        'enabled' => true,
        'is_default' => true,
        'keywords' => ['hi', 'hello', 'hey', 'start', '1-on-1', 'discovery', 'session', 'connect'],
        'ad_ids' => [],
        'created_at' => time(),
        'updated_at' => time(),
        'steps' => [
            [
                'id' => 'ask_company',
                'title' => 'Greeting & Company Name',
                'type' => 'text',
                'save_to' => 'profile.businessName',
                'min_length' => 2,
                'message' => "Hi {first_name}! 👋 Good to connect with *Reach Skyline*!\n\nTo make our upcoming 1-on-1 discovery session truly relevant to you, let's do a quick 2-minute check-in right here.\n\nFirst, what is your *Company / Business Name*?",
                'next_step' => 'ask_role',
            ],
            [
                'id' => 'ask_role',
                'title' => 'Role / Designation',
                'type' => 'list',
                'save_to' => 'profile.designation',
                'message' => "Great, *{company}*! What is your *Role / Designation* in the company?",
                'button_label' => 'Select Your Role',
                'section_title' => 'Your Role',
                'options' => [
                    ['id' => 'role_founder',  'title' => 'Founder / Co-Founder',    'desc' => '', 'value' => 'Founder / Co-Founder',    'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_ceo',      'title' => 'CEO / Managing Director', 'desc' => '', 'value' => 'CEO / Managing Director', 'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_owner',    'title' => 'Owner / Proprietor',      'desc' => '', 'value' => 'Owner / Proprietor',      'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_director', 'title' => 'Director / Partner',      'desc' => '', 'value' => 'Director / Partner',      'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_cmo',      'title' => 'CMO / Marketing Head',    'desc' => '', 'value' => 'CMO / Marketing Head',    'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_sales',    'title' => 'VP / Head of Sales',      'desc' => '', 'value' => 'VP / Head of Sales',      'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_gm',       'title' => 'Business Head / GM',      'desc' => '', 'value' => 'Business Head / GM',      'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_manager',  'title' => 'Manager / Team Lead',     'desc' => '', 'value' => 'Manager / Team Lead',     'reaction' => '', 'next_step' => 'revenue_today'],
                    ['id' => 'role_others',   'title' => 'Others',                  'desc' => '', 'value' => 'Others',                  'reaction' => '', 'next_step' => 'ask_role_custom'],
                ],
                'next_step' => 'revenue_today',
            ],
            [
                'id' => 'ask_role_custom',
                'title' => 'Custom Role (if Others)',
                'type' => 'text',
                'save_to' => 'profile.designation',
                'min_length' => 2,
                'message' => "Got it! Please type your exact *Role / Designation* at *{company}*:",
                'next_step' => 'revenue_today',
            ],
            [
                'id' => 'revenue_today',
                'title' => 'Q1: Monthly Revenue',
                'type' => 'list',
                'save_to' => 'qualification.revenue_today',
                'message' => "Hey {first_name}, Ram here from *Reach Skyline*! Thank you for sharing your details about *{company}*.\n\nTo make our upcoming conversation truly relevant to you, what is your *current monthly revenue*?",
                'button_label' => 'Select Revenue',
                'section_title' => 'Monthly Revenue',
                'options' => [
                    ['id' => 'rev_1', 'title' => 'Pre-revenue / Startup', 'desc' => 'Starting up', 'value' => 'Pre-revenue',
                     'reaction' => "Starting from scratch is always a bold move, {first_name}. Building the right foundation early on makes all the difference."],
                    ['id' => 'rev_2', 'title' => '₹1L to ₹5L / month', 'desc' => '', 'value' => '₹1L to ₹5L / mo',
                     'reaction' => "That is a great early run rate. You already have paying customers for what you offer."],
                    ['id' => 'rev_3', 'title' => '₹5L to ₹25L / month', 'desc' => '', 'value' => '₹5L to ₹25L / mo',
                     'reaction' => "That is a solid monthly run rate, {first_name}. You clearly have strong product-market fit at {company}."],
                    ['id' => 'rev_4', 'title' => '₹25L to ₹1Cr / month', 'desc' => '', 'value' => '₹25L to ₹1Cr / mo',
                     'reaction' => "Generating ₹25L+ a month takes real execution. You have built strong traction in your market."],
                    ['id' => 'rev_5', 'title' => 'Above ₹1Cr / month', 'desc' => '', 'value' => 'Above ₹1Cr / mo',
                     'reaction' => "Crossing ₹1Cr a month is a major milestone, {first_name}. Huge respect for scaling {company} to this level."],
                ],
                'next_step' => 'team_size',
            ],
            [
                'id' => 'team_size',
                'title' => 'Q2: Team Size',
                'type' => 'list',
                'save_to' => 'qualification.team_size',
                'message' => "How big is the team working with you right now?",
                'button_label' => 'Select Team Size',
                'section_title' => 'Current Team Size',
                'options' => [
                    ['id' => 'tm_1', 'title' => 'Just me (1)', 'desc' => '', 'value' => '1',
                     'reaction' => "Running the entire operation as a solo founder takes serious dedication. You are wearing every hat right now."],
                    ['id' => 'tm_2', 'title' => '2 to 5 people', 'desc' => '', 'value' => '2 to 5',
                     'reaction' => "A lean, close-knit team is always fast on execution and easy to coordinate."],
                    ['id' => 'tm_3', 'title' => '6 to 15 people', 'desc' => '', 'value' => '6 to 15',
                     'reaction' => "That is a healthy team size with dedicated people handling key functions."],
                    ['id' => 'tm_4', 'title' => '16 to 50 people', 'desc' => '', 'value' => '16 to 50',
                     'reaction' => "Managing a team of that size means your day-to-day operations are moving at a strong pace."],
                    ['id' => 'tm_5', 'title' => '50+ people', 'desc' => '', 'value' => '50+',
                     'reaction' => "That is a full-fledged organization with strong manpower behind {company}."],
                ],
                'next_step' => 'market_size',
            ],
            [
                'id' => 'market_size',
                'title' => 'Q3: Market Reach',
                'type' => 'list',
                'save_to' => 'qualification.market_size',
                'message' => "Where do most of your customers come from today?",
                'button_label' => 'Select Market Reach',
                'section_title' => 'Customer Reach',
                'options' => [
                    ['id' => 'mk_1', 'title' => 'Single City', 'desc' => 'Within my city', 'value' => 'Single City',
                     'reaction' => "Building a strong reputation in your home city first is always a great foundation."],
                    ['id' => 'mk_2', 'title' => 'Nearby Cities/Districts', 'desc' => '', 'value' => 'Multi-City / District Level',
                     'reaction' => "Expanding across nearby districts shows your brand reputation is travelling well."],
                    ['id' => 'mk_3', 'title' => 'Across the Entire State', 'desc' => '', 'value' => 'State-Wide',
                     'reaction' => "Serving customers across the entire state gives you a wide market to operate in."],
                    ['id' => 'mk_4', 'title' => 'Regional (Multi-State)', 'desc' => '', 'value' => 'Regional (Multi-State)',
                     'reaction' => "Having an active customer base across multiple states is a strong position to be in."],
                    ['id' => 'mk_5', 'title' => 'Pan-India', 'desc' => 'Across India', 'value' => 'Pan-India',
                     'reaction' => "Operating pan-India is fantastic because your growth is not limited to a single region."],
                    ['id' => 'mk_6', 'title' => 'India + Overseas', 'desc' => 'India + Selected Countries', 'value' => 'International',
                     'reaction' => "Serving both Indian and overseas clients is a great mix for long-term stability."],
                    ['id' => 'mk_7', 'title' => 'Worldwide', 'desc' => 'Global Clients', 'value' => 'Worldwide',
                     'reaction' => "Serving clients around the world is a major advantage for {company}."],
                ],
                'next_step' => 'profitability',
            ],
            [
                'id' => 'profitability',
                'title' => 'Q4: Profit Margin',
                'type' => 'list',
                'save_to' => 'qualification.profitability',
                'message' => "What does your current monthly profit margin look like?",
                'button_label' => 'Select Profit Margin',
                'section_title' => 'Profit Margin',
                'options' => [
                    ['id' => 'pr_1', 'title' => 'Negative Profit', 'desc' => 'In Loss / Investing', 'value' => 'Negative Profit',
                     'reaction' => "I appreciate your honesty, {first_name}. Almost every growing business goes through an investment phase before turning profitable."],
                    ['id' => 'pr_2', 'title' => 'Break-even', 'desc' => 'No Profit, No Loss', 'value' => 'Break-even',
                     'reaction' => "Covering all your operating costs is a solid baseline as you work toward healthy monthly margins."],
                    ['id' => 'pr_3', 'title' => '0% to 9% Margin', 'desc' => '', 'value' => '0% to 9% Margin',
                     'reaction' => "Staying profitable while running operations is good, even if the margin feels a bit tight right now."],
                    ['id' => 'pr_4', 'title' => '10% to 19% Margin', 'desc' => 'Good Margin', 'value' => '10% to 19% (Good Margin)',
                     'reaction' => "A 10% to 19% margin is a healthy, sustainable range for a growing business."],
                    ['id' => 'pr_5', 'title' => '20% to 29% Margin', 'desc' => 'Strong Margin', 'value' => '20% to 29% (Strong Margin)',
                     'reaction' => "Maintaining a 20%+ margin means your pricing and operations are well balanced."],
                    ['id' => 'pr_6', 'title' => '30% & Above', 'desc' => 'High Margin', 'value' => '30%+ Margin',
                     'reaction' => "A 30%+ margin is impressive and gives you strong room to scale."],
                ],
                'next_step' => 'future_revenue',
            ],
            [
                'id' => 'future_revenue',
                'title' => 'Q5: Future Growth Target',
                'type' => 'list',
                'save_to' => 'qualification.future_revenue',
                'message' => "Looking ahead, where do you want to take *{company}*'s revenue next?",
                'button_label' => 'Select Growth Goal',
                'section_title' => 'Revenue Growth Goal',
                'options' => [
                    ['id' => 'fg_1', 'title' => '1x (Consistent Growth)', 'desc' => '', 'value' => '1x',
                     'reaction' => "Making your current revenue steady and predictable month after month is a very practical priority."],
                    ['id' => 'fg_2', 'title' => '3x Growth', 'desc' => '', 'value' => '3x',
                     'reaction' => "Tripling from where you are today is an exciting and achievable milestone to aim for."],
                    ['id' => 'fg_3', 'title' => '7x Growth', 'desc' => '', 'value' => '7x',
                     'reaction' => "Aiming for 7x growth shows you have ambitious plans for {company}."],
                    ['id' => 'fg_4', 'title' => '10x Growth', 'desc' => '', 'value' => '10x',
                     'reaction' => "I love that 10x ambition, {first_name}. Thinking big is how category leaders are built."],
                ],
                'next_step' => 'future_timeline',
            ],
            [
                'id' => 'future_timeline',
                'title' => 'Q6: Target Timeline',
                'type' => 'list',
                'save_to' => 'qualification.future_timeline',
                'message' => "What timeline do you have in mind to reach that goal?",
                'button_label' => 'Select Timeline',
                'section_title' => 'Target Timeline',
                'options' => [
                    ['id' => 'tl_1', 'title' => '1 Month', 'desc' => '', 'value' => '1 Month',
                     'reaction' => "You are looking at an immediate, fast-paced sprint right now."],
                    ['id' => 'tl_2', 'title' => '6 Months', 'desc' => '', 'value' => '6 Months',
                     'reaction' => "Six months is a great runway to see meaningful growth in a business."],
                    ['id' => 'tl_3', 'title' => '1 Year', 'desc' => '', 'value' => '1 Year',
                     'reaction' => "A one-year horizon gives you the right room to build something solid and sustainable."],
                    ['id' => 'tl_4', 'title' => '3 Years', 'desc' => '', 'value' => '3 Years',
                     'reaction' => "Having a clear three-year vision shows you are building {company} for long-term success."],
                ],
                'next_step' => 'has_strategy',
            ],
            [
                'id' => 'has_strategy',
                'title' => 'Q7: Have Strategy?',
                'type' => 'buttons',
                'save_to' => 'qualification.has_strategy',
                'message' => "Do you already have a clear roadmap or strategy in place to achieve this?",
                'options' => [
                    ['id' => 'st_yes', 'title' => 'Yes, clear strategy', 'value' => 'Yes',
                     'reaction' => "Having clarity on your strategy already puts you ahead of most businesses."],
                    ['id' => 'st_no', 'title' => 'No, figuring it out', 'value' => 'No',
                     'reaction' => "Fair enough, {first_name}. Many founders have a clear target in mind, and mapping out the right strategy is the natural next step."],
                ],
                'next_step' => 'marketing_spend',
            ],
            [
                'id' => 'marketing_spend',
                'title' => 'Q8: Monthly Marketing Spend',
                'type' => 'list',
                'save_to' => 'qualification.marketing_spend',
                'message' => "Moving to your current marketing, roughly how much do you invest in ads or marketing each month?",
                'button_label' => 'Select Ad Spend',
                'section_title' => 'Monthly Ad Spend',
                'options' => [
                    ['id' => 'sp_0', 'title' => 'No spend yet', 'desc' => '', 'value' => 'No spend yet',
                     'reaction' => "Interesting, so {company} has grown purely through organic channels without paid ads so far.",
                     'next_step' => 'capabilities_interest'],
                    ['id' => 'sp_1', 'title' => 'Under ₹50k / month', 'desc' => '', 'value' => 'Under ₹50k / month',
                     'reaction' => "You are testing the waters with a lean monthly marketing budget right now.",
                     'next_step' => 'marketing_conversion'],
                    ['id' => 'sp_2', 'title' => '₹50k to ₹2L / month', 'desc' => '', 'value' => '₹50k to ₹2L / month',
                     'reaction' => "That is a consistent monthly budget to keep campaigns running steadily.",
                     'next_step' => 'marketing_conversion'],
                    ['id' => 'sp_3', 'title' => '₹2L to ₹5L / month', 'desc' => '', 'value' => '₹2L to ₹5L / month',
                     'reaction' => "Investing ₹2L to ₹5L a month shows you are actively pushing for scale.",
                     'next_step' => 'marketing_conversion'],
                    ['id' => 'sp_4', 'title' => '₹5L to ₹10L / month', 'desc' => '', 'value' => '₹5L to ₹10L / month',
                     'reaction' => "A ₹5L to ₹10L monthly budget provides strong fuel for consistent customer acquisition.",
                     'next_step' => 'marketing_conversion'],
                    ['id' => 'sp_5', 'title' => 'Above ₹10L / month', 'desc' => '', 'value' => 'Above ₹10L / month',
                     'reaction' => "Investing ₹10L+ every month is serious scale in the market.",
                     'next_step' => 'marketing_conversion'],
                ],
                'next_step' => 'marketing_conversion',
            ],
            [
                'id' => 'marketing_conversion',
                'title' => 'Q9: Conversion & ROI',
                'type' => 'list',
                'save_to' => 'qualification.marketing_conversion',
                'message' => "What does your lead-to-sale conversion rate and overall ROI look like from that marketing spend?",
                'button_label' => 'Select ROI',
                'section_title' => 'Conversion & ROI',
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
                'next_step' => 'funnel_automated',
            ],
            [
                'id' => 'funnel_automated',
                'title' => 'Q10: Funnel Automated?',
                'type' => 'buttons',
                'save_to' => 'qualification.funnel_automated',
                'message' => "Right now, is your lead follow-up and sales process automated?",
                'options' => [
                    ['id' => 'fn_yes', 'title' => 'Yes, fully automated', 'value' => 'Yes',
                     'reaction' => "Having automation in place already saves a lot of daily manual effort for your team."],
                    ['id' => 'fn_no', 'title' => 'No, handled manually', 'value' => 'No',
                     'reaction' => "Handling every follow-up manually across calls and messages definitely takes up significant bandwidth."],
                    ['id' => 'fn_part', 'title' => 'Partially automated', 'value' => 'Partly',
                     'reaction' => "So you have a few tools in place, while your team still handles the rest of the follow-ups manually."],
                ],
                'next_step' => 'capabilities_interest',
            ],
            [
                'id' => 'capabilities_interest',
                'title' => 'Q11: Top Priority Area',
                'type' => 'list',
                'save_to' => 'qualification.capabilities_selected',
                'message' => "That gives me a clear picture of *{company}*, {first_name}. Out of these four areas, which is your top priority right now?",
                'button_label' => 'Select Priority',
                'section_title' => 'Top Priority Area',
                'options' => [
                    ['id' => 'cap_1', 'title' => 'Automating your sales',    'desc' => '', 'value' => 'Automating your sales',    'reaction' => ''],
                    ['id' => 'cap_2', 'title' => 'Optimizing digital spend', 'desc' => '', 'value' => 'Optimizing digital spend', 'reaction' => ''],
                    ['id' => 'cap_3', 'title' => 'Improving lead quality',   'desc' => '', 'value' => 'Improving lead quality',   'reaction' => ''],
                    ['id' => 'cap_4', 'title' => 'Others',                   'desc' => '', 'value' => 'Others',                   'reaction' => ''],
                ],
                'next_step' => 'appointment_preference',
            ],
            [
                'id' => 'appointment_preference',
                'title' => 'Q12: Book Your Slot',
                'type' => 'buttons',
                'save_to' => 'qualification.appointment_preference',
                'message' => "Thank you so much for sharing these insights about *{company}*, {first_name}! It gives me a clear understanding of your current scale and where you want to take the business next.\n\nHow would you like to schedule your *1-on-1 session* with us?",
                'options' => [
                    ['id' => 'apt_self', 'title' => 'Book a slot myself', 'value' => 'Book by myself', 'reaction' => '', 'next_step' => 'end_self_book'],
                    ['id' => 'apt_team', 'title' => 'Have team schedule', 'value' => 'Book for me (Team will contact)', 'reaction' => '', 'next_step' => 'end_team'],
                ],
                'next_step' => 'end_self_book',
            ],
            [
                'id' => 'end_self_book',
                'title' => 'Final: Self-Booking Thank You',
                'type' => 'complete',
                'message' => "Thank you for your time, *{first_name}*! 🎉\n\nTap the button below to pick a convenient slot for your 1-on-1 discovery session for *{company}*.",
                'cta_label' => 'Book Your 1-on-1 Slot',
                'cta_url' => GOOGLE_CALENDAR_BOOKING_URL,
                'include_social' => true,
            ],
            [
                'id' => 'end_team',
                'title' => 'Final: Team Will Schedule Thank You',
                'type' => 'complete',
                'message' => "Thank you for your time, *{first_name}*! 🎉\n\nWe truly appreciate you sharing your insights and growth goals for *{company}*. Our team is reviewing your details and will reach out to you shortly to schedule your 1-on-1 session!",
                'cta_label' => '',
                'cta_url' => '',
                'include_social' => true,
            ],
        ],
    ];
}

function loadWorkflows() {
    if (!file_exists(WORKFLOWS_FILE)) {
        $seed = [getDefaultQualificationWorkflow()];
        saveWorkflows($seed);
        return $seed;
    }
    $data = json_decode(@file_get_contents(WORKFLOWS_FILE), true);
    if (!is_array($data) || empty($data)) {
        $seed = [getDefaultQualificationWorkflow()];
        saveWorkflows($seed);
        return $seed;
    }
    return $data;
}

function saveWorkflows($workflows) {
    $encoded = json_encode(array_values($workflows), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    return @file_put_contents(WORKFLOWS_FILE, $encoded, LOCK_EX) !== false;
}

function findWorkflowById($workflows, $wfId) {
    foreach ($workflows as $wf) {
        if (($wf['id'] ?? '') === $wfId) {
            return $wf;
        }
    }
    return null;
}

function pickWorkflowForIncoming($workflows, $userText, $adId = '') {
    $enabledList = array_values(array_filter($workflows, function ($wf) {
        return !empty($wf['enabled']);
    }));

    if (empty($enabledList)) {
        $enabledList = $workflows;
    }

    // 1. Exact Meta Ad ID match (highest priority)
    if ($adId !== '') {
        foreach ($enabledList as $wf) {
            $adIds = array_map('trim', $wf['ad_ids'] ?? []);
            if (in_array($adId, $adIds, true)) {
                return $wf;
            }
        }
    }

    // 2. Specific keyword match (longer/more specific keywords checked first)
    $lowerText = strtolower(trim((string)$userText));
    if ($lowerText !== '') {
        $bestMatch = null;
        $bestScore = -1;
        foreach ($enabledList as $wf) {
            $keywords = $wf['keywords'] ?? [];
            foreach ($keywords as $kw) {
                $kwLower = strtolower(trim((string)$kw));
                if ($kwLower === '') continue;
                if ($lowerText === $kwLower) {
                    $score = 1000 + strlen($kwLower);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestMatch = $wf;
                    }
                } elseif (strpos($lowerText, $kwLower) !== false) {
                    $score = strlen($kwLower);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestMatch = $wf;
                    }
                }
            }
        }
        if ($bestMatch) {
            return $bestMatch;
        }
    }

    // 3. Default enabled workflow
    foreach ($enabledList as $wf) {
        if (!empty($wf['is_default'])) {
            return $wf;
        }
    }

    return $enabledList[0] ?? getDefaultQualificationWorkflow();
}

function getWorkflowStepById($workflow, $stepId) {
    $steps = $workflow['steps'] ?? [];
    foreach ($steps as $idx => $s) {
        if (($s['id'] ?? '') === $stepId) {
            return ['index' => $idx, 'step' => $s];
        }
    }
    return null;
}

function getNextWorkflowStepId($workflow, $currentStepId, $overrideNextId = '') {
    if ($overrideNextId !== '') {
        $found = getWorkflowStepById($workflow, $overrideNextId);
        if ($found) return $overrideNextId;
    }

    $steps = $workflow['steps'] ?? [];
    $cur = getWorkflowStepById($workflow, $currentStepId);
    if (!$cur) {
        return $steps[0]['id'] ?? 'completed';
    }

    $explicitNext = trim((string)($cur['step']['next_step'] ?? ''));
    if ($explicitNext !== '') {
        if ($explicitNext === 'completed' || getWorkflowStepById($workflow, $explicitNext)) {
            return $explicitNext;
        }
    }

    $nextIdx = $cur['index'] + 1;
    if (isset($steps[$nextIdx])) {
        return $steps[$nextIdx]['id'];
    }
    return 'completed';
}
?>
