<?php
/**
 * Reach Skyline — Dynamic WhatsApp Workflows Store & Seed Definitions
 * Stored at wa_sessions/workflows.json so workflows & questions can be edited live
 * from wa-inbox.php without touching code!
 */

require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-plans.php';

define('WORKFLOWS_FILE', SESSIONS_DIR . '/workflows.json');

function getDefaultMeetingReminderMessage() {
    return "⏰ *Meeting Reminder!*\n\nHi {first_name}, looking forward to our *{brand} 1-on-1 Meet*!\n\n📅 *Date:* {slot_date}\n🕐 *Time:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nSee you soon on the meet! 🚀";
}

function getDefaultDripSteps() {
    return [
        [
            'id' => 'drip_1',
            'title' => 'Follow-Up 1 — Quick Intro & Call Agenda',
            'delay_minutes' => 240,
            'delay_hours' => 4,
            'delay_unit' => 'hrs',
            'ad_72h_only' => false,
            'message' => "Hi {first_name}! 👋 Quick intro from *{brand}*.\n\nWe help businesses build predictable qualified leads & conversions without wasting ad spend.\n\nOn a short *15–20 min 1-on-1 call* we cover:\n• Your current growth bottleneck\n• What's working vs. leaking\n• A clear next step (no hard sell)\n\nWould you like to pick a time slot right here in chat?",
            'buttons' => [
                ['id' => 'drip_book',     'title' => 'Book 1-on-1 Slot'],
                ['id' => 'drip_question', 'title' => 'Have a Question'],
                ['id' => 'drip_optout',   'title' => 'Not Interested'],
            ],
        ],
        [
            'id' => 'drip_2',
            'title' => 'Follow-Up 2 — Direct 10-Sec Calendar Nudge',
            'delay_minutes' => 1200,
            'delay_hours' => 20,
            'delay_unit' => 'hrs',
            'ad_72h_only' => false,
            'message' => "Hi {first_name}, just checking in before our 24h chat window closes! 🙂\n\nYou can pick a convenient *1-on-1 Google Meet slot* right inside this WhatsApp chat in 10 seconds.\n\nIf the timing isn't right, tap *Not Interested* and we'll close your enquiry cleanly so no one disturbs you.",
            'buttons' => [
                ['id' => 'drip_book',   'title' => 'Pick Call Slot'],
                ['id' => 'drip_callme', 'title' => 'Call Me Instead'],
                ['id' => 'drip_optout', 'title' => 'Not Interested'],
            ],
        ],
        [
            'id' => 'drip_3',
            'title' => 'Follow-Up 3 — Social Proof & Roadmap',
            'delay_minutes' => 2880,
            'delay_hours' => 48,
            'delay_unit' => 'hrs',
            'ad_72h_only' => true,
            'message' => "Hi {first_name}, many business owners in *{industry}* reached out at a similar stage before streamlining their lead pipeline with *{brand}*.\n\nHappy to share a quick roadmap tailored to your business on a short 1-on-1 call — or tap *Close Enquiry* if this isn't a priority right now.",
            'buttons' => [
                ['id' => 'drip_book',     'title' => 'Book Slot Now'],
                ['id' => 'drip_question', 'title' => 'Ask a Question'],
                ['id' => 'drip_optout',   'title' => 'Close Enquiry'],
            ],
        ],
        [
            'id' => 'drip_4',
            'title' => 'Follow-Up 4 — Polite Final Close',
            'delay_minutes' => 4080,
            'delay_hours' => 68,
            'delay_unit' => 'hrs',
            'ad_72h_only' => true,
            'message' => "Hi {first_name}, this will be our last automatic message here so we don't crowd your WhatsApp. 🙏\n\nIf you'd still like to explore how *{brand}* can help, tap *Book Call* below before this window closes — otherwise we'll close your file cleanly.\n\nWishing you great growth ahead!",
            'buttons' => [
                ['id' => 'drip_book',   'title' => 'Book Call'],
                ['id' => 'drip_optout', 'title' => 'Not Interested'],
            ],
        ],
    ];
}

function normalizeWorkflowDripConfig($wf) {
    if (!is_array($wf)) return $wf;
    $wf['language'] = strtolower(trim((string)($wf['language'] ?? 'en'))) ?: 'en';
    $remMsg = trim((string)($wf['reminder_message'] ?? ''));
    $wf['reminder_message'] = $remMsg !== '' ? $remMsg : getDefaultMeetingReminderMessage();
    $wf['reminder_template_name'] = trim((string)($wf['reminder_template_name'] ?? '')) ?: WA_REMINDER_TEMPLATE_NAME;
    $wf['reminder_template_lang'] = trim((string)($wf['reminder_template_lang'] ?? '')) ?: WA_REMINDER_TEMPLATE_LANG;

    if (!array_key_exists('drip_enabled', $wf)) {
        $wf['drip_enabled'] = true;
    } else {
        $wf['drip_enabled'] = !empty($wf['drip_enabled']);
    }
    $qs = isset($wf['drip_quiet_start']) ? (int)$wf['drip_quiet_start'] : 9;
    $qe = isset($wf['drip_quiet_end']) ? (int)$wf['drip_quiet_end'] : 20;
    $wf['drip_quiet_start'] = ($qs >= 0 && $qs <= 23) ? $qs : 9;
    $wf['drip_quiet_end'] = ($qe >= 1 && $qe <= 24) ? $qe : 20;

    $defaults = getDefaultDripSteps();
    $fallbackButtons = [
        ['id' => 'drip_book',     'title' => 'Book 1-on-1 Slot'],
        ['id' => 'drip_question', 'title' => 'Have a Question'],
        ['id' => 'drip_optout',   'title' => 'Not Interested'],
    ];
    if (empty($wf['drip_steps']) || !is_array($wf['drip_steps'])) {
        $wf['drip_steps'] = $defaults;
    } else {
        $normSteps = [];
        $rawList = array_slice(array_values($wf['drip_steps']), 0, 12);
        foreach ($rawList as $idx => $raw) {
            if (!is_array($raw)) continue;
            $defStep = $defaults[$idx] ?? [
                'id' => 'drip_' . ($idx + 1),
                'title' => 'Follow-Up #' . ($idx + 1),
                'delay_minutes' => min(4200, ($idx + 1) * 240),
                'delay_unit' => 'hrs',
                'message' => "Hi {first_name}! Checking in from *{brand}*. Would you like to pick a *1-on-1 Call Slot* right here in WhatsApp?",
                'buttons' => $fallbackButtons,
            ];

            if (isset($raw['delay_minutes']) && is_numeric($raw['delay_minutes'])) {
                $delayMins = max(1, min(4260, (int)round((float)$raw['delay_minutes'])));
            } elseif (isset($raw['delay_hours']) && is_numeric($raw['delay_hours'])) {
                $delayMins = max(1, min(4260, (int)round(((float)$raw['delay_hours']) * 60)));
            } else {
                $delayMins = (int)($defStep['delay_minutes'] ?? 240);
            }

            $unit = (($raw['delay_unit'] ?? '') === 'mins' || ($delayMins < 60 || ($delayMins % 60 !== 0))) ? 'mins' : 'hrs';
            $adOnly = ($delayMins > 1410); // > 23.5h requires 72h Click-to-WhatsApp Ad window for ₹0 free send

            $btns = (!empty($raw['buttons']) && is_array($raw['buttons'])) ? array_slice($raw['buttons'], 0, 3) : ($defStep['buttons'] ?? $fallbackButtons);
            $cleanBtns = [];
            foreach ($btns as $bIdx => $b) {
                $bTitle = trim((string)($b['title'] ?? 'Option'));
                $bTitle = function_exists('mb_substr') ? mb_substr($bTitle, 0, 20, 'UTF-8') : substr($bTitle, 0, 20);
                $cleanBtns[] = [
                    'id' => trim((string)($b['id'] ?? ('drip_btn_' . $bIdx))) ?: ('drip_btn_' . $bIdx),
                    'title' => $bTitle ?: 'Select',
                ];
            }
            $normSteps[] = [
                'id' => trim((string)($raw['id'] ?? ('drip_' . ($idx + 1)))) ?: ('drip_' . ($idx + 1)),
                'title' => trim((string)($raw['title'] ?? ('Follow-Up #' . ($idx + 1)))) ?: ('Follow-Up #' . ($idx + 1)),
                'delay_minutes' => $delayMins,
                'delay_hours' => round($delayMins / 60, 2),
                'delay_unit' => $unit,
                'ad_72h_only' => $adOnly,
                'message' => trim((string)($raw['message'] ?? '')) !== '' ? (string)$raw['message'] : $defStep['message'],
                'buttons' => !empty($cleanBtns) ? $cleanBtns : $fallbackButtons,
            ];
        }
        $wf['drip_steps'] = !empty($normSteps) ? $normSteps : $defaults;
    }
    return $wf;
}

function deriveSessionLeadTag($s) {
    if (!is_array($s)) return 'open';
    $explicit = strtolower(trim((string)($s['lead_tag'] ?? '')));
    if (!empty($s['qualification']['appointment_slot'])) {
        return 'booked';
    }
    if (in_array($explicit, ['booked', 'call_requested', 'not_interested', 'cold', 'completed'], true)) {
        return $explicit;
    }
    $step = (string)($s['step'] ?? 'start');
    if ($step === 'closed_optout') {
        return 'not_interested';
    }
    if ($step === 'completed') {
        return 'completed';
    }
    $lastUserAt = (int)($s['last_user_msg_at'] ?? ($s['updated_at'] ?? 0));
    if ($lastUserAt > 0 && $step !== 'start') {
        $isAd = !empty($s['ad_source_id']);
        $limit = $isAd ? 255600 : 84600;
        if ((time() - $lastUserAt) >= $limit) {
            return 'cold';
        }
    }
    return 'open';
}

function getDefaultQualificationWorkflow() {
    return [
        'id' => 'wf_qualification',
        'name' => 'Reach Skyline Qualification Funnel',
        'language' => 'en',
        'description' => 'Simple 3-step qualification flow (Greeting with Name, Type of Industry, Book Appointment, Thank You).',
        'enabled' => true,
        'is_default' => true,
        'reminder_enabled' => true,
        'reminder_minutes' => 60,
        'reminder_message' => getDefaultMeetingReminderMessage(),
        'reminder_template_name' => WA_REMINDER_TEMPLATE_NAME,
        'reminder_template_lang' => WA_REMINDER_TEMPLATE_LANG,
        'drip_enabled' => true,
        'drip_quiet_start' => 9,
        'drip_quiet_end' => 20,
        'drip_steps' => getDefaultDripSteps(),
        'keywords' => ['hi', 'hello', 'hey', 'start', '1-on-1', 'discovery', 'session', 'connect'],
        'ad_ids' => [],
        'created_at' => time(),
        'updated_at' => time(),
        'steps' => [
            [
                'id' => 'type_of_industry',
                'title' => 'Greetings & Type of Industry',
                'type' => 'list',
                'save_to' => 'profile.businessType',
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
                'save_to' => 'profile.businessType',
                'min_length' => 2,
                'message' => "Got it, {first_name}! Please type your exact *Industry / Business Type*:",
                'next_step' => 'book_appointment',
            ],
            [
                'id' => 'book_appointment',
                'title' => 'Book an Appointment',
                'type' => 'calendar_slot',
                'save_to' => 'qualification.appointment_slot',
                'message' => "Awesome, *{first_name}*! 🎉 Let's book your *1-on-1 Discovery Meet* right here on WhatsApp.\n\nPlease select a convenient *Date* from our available calendar slots:",
                'button_label' => 'Select Date',
                'section_title' => 'Available Dates',
                'next_step' => 'end_meet',
            ],
            [
                'id' => 'end_meet',
                'title' => 'Closing Confirmation Message',
                'type' => 'complete',
                'message' => "Thank you, *{first_name}*! 🙌\n\n📅 *Your Slot:* {booked_slot}\n\nYour 1-on-1 appointment is confirmed on our calendar — *we will meet in the meet!* 🚀",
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
    return array_values(array_map('normalizeWorkflowDripConfig', $data));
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

function matchesWorkflowTriggerKeyword($workflows, $userText) {
    $lowerText = strtolower(trim((string)$userText));
    if ($lowerText === '') return false;

    foreach ($workflows as $wf) {
        if (empty($wf['enabled'])) continue;
        foreach (($wf['keywords'] ?? []) as $kw) {
            $kwLower = strtolower(trim((string)$kw));
            if ($kwLower === '') continue;
            if ($lowerText === $kwLower) return true;
            if (strlen($kwLower) <= 3) {
                if (preg_match('/^' . preg_quote($kwLower, '/') . '($|\s|[!,.?])/i', $lowerText)) {
                    return true;
                }
            } elseif (preg_match('/(^|\s)' . preg_quote($kwLower, '/') . '($|\s|[!,.?])/i', $lowerText)) {
                return true;
            }
        }
    }
    return false;
}

function getNextWorkflowStepId($workflow, $currentStepId, $overrideNextId = '') {
    if ($overrideNextId !== '') {
        if ($overrideNextId === 'completed' || strpos($overrideNextId, 'flow:') === 0 || getWorkflowStepById($workflow, $overrideNextId)) {
            return $overrideNextId;
        }
    }

    $steps = $workflow['steps'] ?? [];
    $cur = getWorkflowStepById($workflow, $currentStepId);
    if (!$cur) {
        return $steps[0]['id'] ?? 'completed';
    }

    $explicitNext = trim((string)($cur['step']['next_step'] ?? ''));
    if ($explicitNext !== '') {
        if ($explicitNext === 'completed' || strpos($explicitNext, 'flow:') === 0 || getWorkflowStepById($workflow, $explicitNext)) {
            return $explicitNext;
        }
    }

    $nextIdx = $cur['index'] + 1;
    if (isset($steps[$nextIdx])) {
        return $steps[$nextIdx]['id'];
    }
    return 'completed';
}

function findFirstCalendarStepInWorkflow($workflow) {
    foreach (($workflow['steps'] ?? []) as $st) {
        if (($st['type'] ?? '') === 'calendar_slot') {
            return $st;
        }
    }
    return null;
}

function buildWorkflowSheetTabName($workflowName) {
    $clean = preg_replace('/[:\\\\\\/\\?\\*\\[\\]]+/', ' ', trim((string)$workflowName));
    $clean = preg_replace('/\s+/', ' ', $clean);
    if ($clean === '') {
        $clean = 'Qualification Funnel';
    }
    $tab = 'WA - ' . $clean;
    return function_exists('mb_substr') ? mb_substr($tab, 0, 90, 'UTF-8') : substr($tab, 0, 90);
}

function syncSessionLeadStageToSheet($session, $stage, $lastStep, $workflow = null, $overrideTs = 0) {
    if (!is_array($session) || empty($session['session_id'])) return false;
    $wfName = !empty($session['workflow_name'])
        ? $session['workflow_name']
        : ($workflow['name'] ?? 'Reach Skyline Qualification Funnel');

    $answersMap = [];
    $wfHeaders = ['Lead Status'];
    $leadTagUpper = strtoupper(deriveSessionLeadTag($session));
    $answersMap['Lead Status'] = $leadTagUpper;

    if (is_array($workflow) && !empty($workflow['steps'])) {
        foreach ($workflow['steps'] as $idx => $st) {
            if (($st['type'] ?? '') === 'complete') continue;
            $t = trim((string)($st['title'] ?? '')) ?: ('Question ' . ($idx + 1));
            if (!in_array($t, $wfHeaders, true)) {
                $wfHeaders[] = $t;
            }
            $saveTo = trim((string)($st['save_to'] ?? ('qualification.' . ($st['id'] ?? ('step_' . ($idx + 1))))));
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
                $answersMap[$t] = $valStr;
            }
        }
    }

    $isoTs = $overrideTs > 0 ? gmdate('c', (int)$overrideTs) : gmdate('c');
    $record = [
        'action' => 'UPSERT_LEAD',
        'spreadsheetId' => getActiveGoogleSpreadsheetId(),
        'source' => !empty($session['ad_source_id']) ? ('WhatsApp Ad (' . $session['ad_source_id'] . ')') : 'WhatsApp',
        'workflowId' => !empty($session['workflow_id']) ? $session['workflow_id'] : ($workflow['id'] ?? 'wf_qualification'),
        'workflowName' => $wfName,
        'sheetTab' => buildWorkflowSheetTabName($wfName),
        'workflowHeaders' => $wfHeaders,
        'sessionId' => $session['session_id'],
        'stage' => $stage,
        'lastStep' => $lastStep,
        'timestamp' => $isoTs,
        'profile' => $session['profile'] ?? [],
        'qualification' => $session['qualification'] ?? [],
        'answersMap' => (object)$answersMap,
    ];

    $ch = curl_init(getActiveGoogleScriptUrl());
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($record));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: text/plain;charset=utf-8']);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($code >= 200 && $code < 400 && $res !== false);
}
?>
