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
        'description' => 'Simple 3-step qualification flow (Greeting with Name, Type of Industry, Book Appointment, Thank You).',
        'enabled' => true,
        'is_default' => true,
        'keywords' => ['hi', 'hello', 'hey', 'start', '1-on-1', 'discovery', 'session', 'connect'],
        'ad_ids' => [],
        'created_at' => time(),
        'updated_at' => time(),
        'steps' => [
            [
                'id' => 'type_of_industry',
                'title' => 'Greetings & Type of Industry',
                'type' => 'list',
                'save_to' => 'qualification.industry',
                'message' => "Hi {first_name}! 👋 Welcome to *Reach Skyline*.\n\nGreat connecting with you! Before our *1-on-1 discovery call*, could you please share what *Type of Industry* your business is in?",
                'button_label' => 'Select Industry',
                'section_title' => 'Type of Industry',
                'options' => [
                    ['id' => 'ind_it',      'title' => 'IT, SaaS & Tech',        'desc' => '', 'value' => 'IT, SaaS & Tech',        'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_ecom',    'title' => 'E-Commerce & D2C',       'desc' => '', 'value' => 'E-Commerce & D2C',       'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_real',    'title' => 'Real Estate & Builders', 'desc' => '', 'value' => 'Real Estate & Builders', 'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_health',  'title' => 'Healthcare & Clinics',   'desc' => '', 'value' => 'Healthcare & Clinics',   'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_edu',     'title' => 'Education & EdTech',     'desc' => '', 'value' => 'Education & EdTech',     'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_mfg',     'title' => 'Manufacturing & MSME',   'desc' => '', 'value' => 'Manufacturing & MSME',   'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_retail',  'title' => 'Retail & Franchise',     'desc' => '', 'value' => 'Retail & Franchise',     'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_food',    'title' => 'Food, Hotels & Travel',  'desc' => '', 'value' => 'Food, Hotels & Travel',  'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_fin',     'title' => 'Finance & Consulting',   'desc' => '', 'value' => 'Finance & Consulting',   'reaction' => '', 'next_step' => 'book_appointment'],
                    ['id' => 'ind_others',  'title' => 'Others',                 'desc' => '', 'value' => 'Others',                 'reaction' => '', 'next_step' => 'industry_custom'],
                ],
                'next_step' => 'book_appointment',
            ],
            [
                'id' => 'industry_custom',
                'title' => 'Custom Industry (if Others)',
                'type' => 'text',
                'save_to' => 'qualification.industry',
                'min_length' => 2,
                'message' => "Got it, {first_name}! Please type your exact *Industry / Business Type*:",
                'next_step' => 'book_appointment',
            ],
            [
                'id' => 'book_appointment',
                'title' => 'Book an Appointment',
                'type' => 'buttons',
                'save_to' => 'qualification.appointment_preference',
                'message' => "Awesome, *{first_name}*! 🎉\n\nPlease *Book your 1-on-1 Appointment* slot using the calendar link below:\n📅 " . GOOGLE_CALENDAR_BOOKING_URL . "\n\nOnce you pick your time slot, tap *Confirm Booking ✅* below (or ask our team to schedule):",
                'options' => [
                    ['id' => 'apt_self', 'title' => 'Confirm Booking ✅',  'value' => 'Book by myself',                 'reaction' => '', 'next_step' => 'end_meet'],
                    ['id' => 'apt_team', 'title' => 'Have Team Schedule', 'value' => 'Book for me (Team will contact)', 'reaction' => '', 'next_step' => 'end_team'],
                ],
                'next_step' => 'end_meet',
            ],
            [
                'id' => 'end_meet',
                'title' => 'Final: We Will Meet in the Meet',
                'type' => 'complete',
                'message' => "Thank you, *{first_name}*! 🙌 Your appointment is confirmed — *we will meet in the meet!* 🚀\n\nWe look forward to helping you scale your business.",
                'cta_label' => 'Open Booking Link',
                'cta_url' => GOOGLE_CALENDAR_BOOKING_URL,
                'include_social' => true,
            ],
            [
                'id' => 'end_team',
                'title' => 'Final: Team Will Schedule',
                'type' => 'complete',
                'message' => "Thank you, *{first_name}*! 🙌 Our Reach Skyline team will contact you shortly to fix your 1-on-1 slot — *we will meet in the meet soon!* 🚀",
                'cta_label' => 'Visit Reach Skyline',
                'cta_url' => 'https://reachskyline.com/',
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
