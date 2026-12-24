<?php
/**
 * ReachSkyline SaaS — Plan-Wise Tier Limits & Multi-Language Bot Starter Packs
 * Tiers: free | starter | medium | pro (Default workspace tier: pro)
 * Supported Starter Languages: en, ta, tanglish, hi, ml, te, kn, mr, ar (+ custom on Pro)
 */

define('WA_SAAS_PLAN_FILE', SESSIONS_DIR . '/saas_plan.json');

function getSaasPlanCatalog() {
    return [
        'free' => [
            'id' => 'free',
            'name' => 'Free',
            'badge' => 'Free Trial',
            'price_inr' => '₹0',
            'max_flows' => 1,
            'max_steps_per_flow' => 4, // question steps (excluding closing)
            'max_languages' => 1,
            'english_only' => true,
            'max_monthly_leads' => 50,
            'calendar_booking' => false,
            'multi_calendar_host' => false,
            'meeting_reminders' => false,
            'custom_reminder_template' => false,
            'drip_enabled' => false,
            'max_drip_touches' => 0,
            'ad_72h_drip' => false,
            'max_ad_ids' => 0,
            'whitelabel_logo' => false,
            'whitelabel_full' => false,
            'custom_smtp' => false,
        ],
        'starter' => [
            'id' => 'starter',
            'name' => 'Starter',
            'badge' => 'Starter Plan',
            'price_inr' => '₹999/mo',
            'max_flows' => 3,
            'max_steps_per_flow' => 999,
            'max_languages' => 1,
            'english_only' => false, // Any 1 chosen language
            'max_monthly_leads' => 500,
            'calendar_booking' => false,
            'multi_calendar_host' => false,
            'meeting_reminders' => false,
            'custom_reminder_template' => false,
            'drip_enabled' => true,
            'max_drip_touches' => 2, // <24h basic drip only
            'ad_72h_drip' => false,
            'max_ad_ids' => 0,
            'whitelabel_logo' => false,
            'whitelabel_full' => false,
            'custom_smtp' => false,
        ],
        'medium' => [
            'id' => 'medium',
            'name' => 'Medium',
            'badge' => 'Medium Plan',
            'price_inr' => '₹2,499/mo',
            'max_flows' => 10,
            'max_steps_per_flow' => 999,
            'max_languages' => 3,
            'english_only' => false,
            'max_monthly_leads' => 2500,
            'calendar_booking' => true,
            'multi_calendar_host' => false,
            'meeting_reminders' => true,
            'custom_reminder_template' => false,
            'drip_enabled' => true,
            'max_drip_touches' => 4,
            'ad_72h_drip' => true,
            'max_ad_ids' => 10,
            'whitelabel_logo' => true,
            'whitelabel_full' => false,
            'custom_smtp' => false,
        ],
        'pro' => [
            'id' => 'pro',
            'name' => 'Pro',
            'badge' => 'Pro Plan',
            'price_inr' => '₹4,999/mo',
            'max_flows' => 9999,
            'max_steps_per_flow' => 999,
            'max_languages' => 99,
            'english_only' => false,
            'max_monthly_leads' => 999999,
            'calendar_booking' => true,
            'multi_calendar_host' => true,
            'meeting_reminders' => true,
            'custom_reminder_template' => true,
            'drip_enabled' => true,
            'max_drip_touches' => 10,
            'ad_72h_drip' => true,
            'max_ad_ids' => 9999,
            'whitelabel_logo' => true,
            'whitelabel_full' => true,
            'custom_smtp' => true,
        ],
    ];
}

function getActiveSaasPlanState() {
    $catalog = getSaasPlanCatalog();
    $defaults = [
        'plan_id' => 'pro', // Default Pro (All Unlocked) for main ReachSkyline workspace
        'primary_language' => 'en',
        'updated_at' => 0,
    ];
    if (file_exists(WA_SAAS_PLAN_FILE)) {
        $raw = json_decode(@file_get_contents(WA_SAAS_PLAN_FILE), true);
        if (is_array($raw)) {
            $defaults = array_merge($defaults, $raw);
        }
    }
    $pid = isset($catalog[$defaults['plan_id']]) ? $defaults['plan_id'] : 'pro';
    $limits = $catalog[$pid];
    $langs = getSupportedBotLanguages();
    $primLang = isset($langs[$defaults['primary_language']]) ? $defaults['primary_language'] : 'en';
    if (!empty($limits['english_only'])) {
        $primLang = 'en';
    }
    return [
        'plan_id' => $pid,
        'primary_language' => $primLang,
        'limits' => $limits,
        'catalog' => $catalog,
        'updated_at' => (int)($defaults['updated_at'] ?? 0),
    ];
}

function saveActiveSaasPlanState($planId, $primaryLang = 'en') {
    $catalog = getSaasPlanCatalog();
    $pid = isset($catalog[$planId]) ? $planId : 'pro';
    $langs = getSupportedBotLanguages();
    $pLang = isset($langs[$primaryLang]) ? $primaryLang : 'en';
    if (!empty($catalog[$pid]['english_only'])) {
        $pLang = 'en';
    }
    $record = [
        'plan_id' => $pid,
        'primary_language' => $pLang,
        'updated_at' => time(),
    ];
    @file_put_contents(WA_SAAS_PLAN_FILE, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    return getActiveSaasPlanState();
}

function countCurrentMonthLeads() {
    $curMonth = date('Y-m');
    $files = glob(SESSIONS_DIR . '/[0-9]*.json') ?: [];
    $count = 0;
    foreach ($files as $f) {
        $ts = @filemtime($f) ?: 0;
        if ($ts > 0 && date('Y-m', $ts) === $curMonth) {
            $count++;
        }
    }
    return $count;
}

function getSupportedBotLanguages() {
    return [
        'en' => [
            'code' => 'en',
            'name' => 'English',
            'native' => 'English',
            'flag' => '🇬🇧',
            'default_keywords' => ['hi', 'hello', 'book', 'start'],
            'runtime' => [
                'select_date_btn' => 'Select Date',
                'avail_dates_sec' => 'Available Dates',
                'pick_time_btn' => 'Pick Time Slot',
                'open_timings_sec' => 'Open Timings',
                'back_date_title' => '← Pick Another Date',
                'back_date_desc' => 'Go back to date list',
                'slot_desc' => '30-min 1-on-1 Discovery Meet',
                'slots_avail_suffix' => 'slots available',
                'reprompt_date' => 'Please select a valid *Date* from the list below 👇',
                'reprompt_time' => 'Please pick one of the available times below 👇',
                'reprompt_option' => 'Please choose one of the options below 👇',
                'reprompt_text' => 'Please reply with valid *{field}* so we can continue.',
                'slot_taken' => 'Oops! That slot was just booked. Please pick another time 👇',
                'slots_full' => 'All upcoming slots are currently full. Our team will message you shortly with fresh timings!',
                'time_header' => "📅 *{date}*\nSelect your preferred *Time Slot* (IST) below:",
                'optout_close' => "Understood, {first_name}! 🙏 We've closed your enquiry cleanly so our *{brand}* team won't follow up or disturb you.\n\nWhenever you'd like to connect in the future, just send *Hi* here anytime. Wishing you all the best!",
                'callme_ack' => "Sure thing, *{first_name}*! 📞 We've notified our *{brand}* team to call you on *+{phone}*.\n\nIf you have a preferred time to speak, feel free to drop a quick note right here!",
                'question_ack' => "Happy to help, *{first_name}*! 💬 Please type your question right here — we've paused the automated bot so a specialist from *{brand}* can reply to you personally.",
            ],
            'starter_template' => [
                'flow_desc' => 'English WhatsApp Lead Qualification & Booking Flow',
                'q1_title' => 'Business / Industry',
                'q1_msg' => "Hi {first_name}! 👋 Welcome to *{brand}*.\n\nBefore our *1-on-1 consultation*, which *Industry / Business Category* best describes you?",
                'q1_btn' => 'Select Category',
                'q1_opts' => ['IT, SaaS & Tech', 'E-Commerce & Retail', 'Healthcare & Clinics', 'Real Estate & Construction', 'Education & Coaching', 'Other Business'],
                'cal_title' => 'Book 1-on-1 Slot',
                'cal_msg' => "Awesome, *{first_name}*! 🎉 Let's schedule your *1-on-1 Google Meet* right here inside WhatsApp.\n\nPlease pick a convenient *Date* below:",
                'end_title' => 'Closing Confirmation',
                'end_msg' => "Thank you, *{first_name}*! 🙌\n\n📅 *Your Confirmed Slot:* {booked_slot}\n\nYour 1-on-1 session with *{brand}* is locked on our calendar. See you on the meet! 🚀",
                'reminder_msg' => "⏰ *Meeting Reminder!*\n\nHi {first_name}, looking forward to our *{brand} 1-on-1 Meet*!\n\n📅 *Date:* {slot_date}\n🕐 *Time:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nSee you soon! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}! 👋 Quick check-in from *{brand}*.\n\nOn a short *15–20 min 1-on-1 call* we cover your growth bottleneck and a clear action plan (no hard sell).\n\nWould you like to pick a time slot right here in chat?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book 1-on-1 Slot'],
                            ['id' => 'drip_question', 'title' => 'Have a Question'],
                            ['id' => 'drip_optout', 'title' => 'Not Interested'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}, just checking in before our 24h chat window closes! 🙂\n\nYou can pick a convenient *1-on-1 slot* right inside WhatsApp in 10 seconds, or tap *Not Interested* to close cleanly.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Pick Call Slot'],
                            ['id' => 'drip_callme', 'title' => 'Call Me Instead'],
                            ['id' => 'drip_optout', 'title' => 'Not Interested'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}, many businesses in *{industry}* reached out at a similar stage before scaling with *{brand}*.\n\nHappy to share a tailored roadmap on a short call — or tap *Close Enquiry* if not a priority.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Slot Now'],
                            ['id' => 'drip_question', 'title' => 'Ask a Question'],
                            ['id' => 'drip_optout', 'title' => 'Close Enquiry'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}, this will be our final automatic message here. 🙏\n\nTap *Book Call* below if you'd still like to connect with *{brand}*, otherwise we'll close your file cleanly.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Call'],
                            ['id' => 'drip_optout', 'title' => 'Not Interested'],
                        ],
                    ],
                ],
            ],
        ],
        'ta' => [
            'code' => 'ta',
            'name' => 'Tamil',
            'native' => 'தமிழ் (Tamil)',
            'flag' => '🇮🇳',
            'default_keywords' => ['வணக்கம்', 'vanakkam', 'tamil', 'முன்பதிவு'],
            'runtime' => [
                'select_date_btn' => 'தேதியை தேர்வுசெய்',
                'avail_dates_sec' => 'கிடைக்கும் தேதிகள்',
                'pick_time_btn' => 'நேரத்தை தேர்வுசெய்',
                'open_timings_sec' => 'கிடைக்கும் நேரங்கள்',
                'back_date_title' => '← வேறு தேதி',
                'back_date_desc' => 'தேதி பட்டியலுக்கு திரும்பவும்',
                'slot_desc' => '30 நிமிட 1-on-1 ஆலோசனை',
                'slots_avail_suffix' => 'நேரங்கள் உள்ளன',
                'reprompt_date' => 'கீழே உள்ள பட்டியலில் இருந்து ஒரு *தேதியை* தேர்ந்தெடுக்கவும் 👇',
                'reprompt_time' => 'கீழே உள்ள நேரங்களில் ஒன்றை தேர்ந்தெடுக்கவும் 👇',
                'reprompt_option' => 'கீழே உள்ள விருப்பங்களில் ஒன்றை தேர்ந்தெடுக்கவும் 👇',
                'reprompt_text' => 'தொடர சரியான *{field}* விவரத்தை பதிவிடவும்.',
                'slot_taken' => 'மன்னிக்கவும், அந்த நேரம் சற்று முன் முன்பதிவு செய்யப்பட்டது. வேறு நேரத்தை தேர்ந்தெடுக்கவும் 👇',
                'slots_full' => 'தற்போது அனைத்து நேரங்களும் நிரம்பியுள்ளன. எங்கள் குழு விரைவில் தொடர்பு கொள்ளும்!',
                'time_header' => "📅 *{date}*\nஉங்களுக்கு வசதியான *நேரத்தை* (IST) தேர்ந்தெடுக்கவும்:",
                'optout_close' => "புரிந்தது {first_name}! 🙏 உங்கள் கோரிக்கையை முடித்துக்கொண்டோம். எங்கள் *{brand}* குழு உங்களை தொந்தரவு செய்யாது.\n\nஎப்போது வேண்டுமானாலும் *Hi* என அனுப்பி மீண்டும் இணையலாம். நன்றி!",
                'callme_ack' => "நிச்சயமாக *{first_name}*! 📞 எங்கள் *{brand}* குழு உங்களை *+{phone}* எண்ணில் அழைக்கும்.\n\nஉங்களுக்கு பேச வசதியான நேரம் இருந்தால் இங்கே பதிவிடலாம்!",
                'question_ack' => "உதவ தயாராக உள்ளோம் *{first_name}*! 💬 உங்கள் கேள்வியை இங்கே டைப் செய்யவும் — எங்கள் *{brand}* நிபுணர் நேரடியாக பதிலளிப்பார்.",
            ],
            'starter_template' => [
                'flow_desc' => 'தமிழ் வாட்ஸ்அப் ஆலோசனை முன்பதிவு (Tamil Qualification & Booking Flow)',
                'q1_title' => 'தொழில் துறை (Industry)',
                'q1_msg' => "வணக்கம் {first_name}! 👋 *{brand}* உங்களை அன்புடன் வரவேற்கிறது.\n\nநமது *1-on-1 ஆலோசனைக்கு* முன், உங்கள் பிசினஸ் எந்த *துறையைச்* சார்ந்தது என்பதை தேர்ந்தெடுக்கவும்:",
                'q1_btn' => 'துறையை தேர்வுசெய்',
                'q1_opts' => ['IT & சாஃப்ட்வேர்', 'E-Commerce & ரீடெய்ல்', 'மருத்துவம் & கிளினிக்', 'ரியல் எஸ்டேட்', 'கல்வி & பயிற்சி', 'மற்றவை (Others)'],
                'cal_title' => 'நேரம் முன்பதிவு (Book Slot)',
                'cal_msg' => "மிக்க நன்றி *{first_name}*! 🎉 வாட்ஸ்அப் உள்ளேயே உங்கள் *1-on-1 Google Meet* நேரத்தை முன்பதிவு செய்யலாம்.\n\nஉங்களுக்கு வசதியான *தேதியை* கீழே தேர்ந்தெடுக்கவும்:",
                'end_title' => 'உறுதிப்படுத்தல் செய்தி',
                'end_msg' => "நன்றி *{first_name}*! 🙌\n\n📅 *உங்கள் நேரம்:* {booked_slot}\n\nஉங்கள் 1-on-1 ஆலோசனை உறுதி செய்யப்பட்டது — மீட்டிங்கில் சந்திப்போம்! 🚀",
                'end_msg_nocal' => "நன்றி *{first_name}*! 🙌 உங்கள் விவரங்கள் பெறப்பட்டன. எங்கள் *{brand}* குழு விரைவில் உங்களை தொடர்பு கொள்ளும்.",
                'reminder_msg' => "⏰ *மீட்டிங் நினைவூட்டல்!*\n\nவணக்கம் {first_name}, நமது *{brand} 1-on-1 ஆலோசனை* விரைவில் தொடங்க உள்ளது!\n\n📅 *தேதி:* {slot_date}\n🕐 *நேரம்:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nவிரைவில் சந்திப்போம்! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "வணக்கம் {first_name}! 👋 *{brand}* குழுவிலிருந்து ஒரு சிறிய நினைவூட்டல்.\n\n15 நிமிட *1-on-1 ஆலோசனையில்* உங்கள் பிசினஸ் வளர்ச்சிக்கான தெளிவான திட்டத்தை பகிர்வோம்.\n\nஇங்கேயே நேரத்தை தேர்வு செய்யலாமா?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'நேரம் முன்பதிவு'],
                            ['id' => 'drip_question', 'title' => 'கேள்வி உள்ளது'],
                            ['id' => 'drip_optout', 'title' => 'வேண்டாம்'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "வணக்கம் {first_name}, வாட்ஸ்அப் உள்ளேயே 10 வினாடியில் உங்கள் *1-on-1 Google Meet* நேரத்தை தேர்வு செய்யலாம்! 🙂\n\nஇப்போது வேண்டாம் என்றால் *வேண்டாம்* பட்டனை அழுத்தவும்.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'நேரம் தேர்வுசெய்'],
                            ['id' => 'drip_callme', 'title' => 'என்னை அழைக்கவும்'],
                            ['id' => 'drip_optout', 'title' => 'வேண்டாம்'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "வணக்கம் {first_name}, *{industry}* துறையில் பல நிறுவனங்கள் *{brand}* மூலம் சிறந்த முன்னேற்றம் கண்டுள்ளன.\n\nசுருக்கமாக பேச கீழே நேரத்தை தேர்வு செய்யவும், அல்லது *முடித்துக்கொள்* அழுத்தவும்.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'நேரம் முன்பதிவு'],
                            ['id' => 'drip_question', 'title' => 'கேள்வி கேட்க'],
                            ['id' => 'drip_optout', 'title' => 'முடித்துக்கொள்'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "வணக்கம் {first_name}, இது எங்களின் இறுதி நினைவூட்டல் செய்தி. 🙏\n\n*{brand}* குழுவுடன் பேச விரும்பினால் *முன்பதிவு செய்* அழுத்தவும், இல்லையெனில் உங்கள் கோரிக்கையை முடித்துக்கொள்கிறோம்.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'முன்பதிவு செய்'],
                            ['id' => 'drip_optout', 'title' => 'வேண்டாம்'],
                        ],
                    ],
                ],
            ],
        ],
        'tanglish' => [
            'code' => 'tanglish',
            'name' => 'Tanglish',
            'native' => 'Tanglish (Tamil + EN)',
            'flag' => '💬',
            'default_keywords' => ['vanakkam', 'pesalam', 'call', 'tanglish'],
            'runtime' => [
                'select_date_btn' => 'Select Date',
                'avail_dates_sec' => 'Available Dates',
                'pick_time_btn' => 'Pick Time Slot',
                'open_timings_sec' => 'Available Timings',
                'back_date_title' => '← Vera Date Pick Panna',
                'back_date_desc' => 'Back to date list',
                'slot_desc' => '30-min 1-on-1 Call',
                'slots_avail_suffix' => 'slots free-ah iruku',
                'reprompt_date' => 'Keela irukura list-la irundhu oru *Date* select pannunga 👇',
                'reprompt_time' => 'Keela irukura timings-la onnu choose pannunga 👇',
                'reprompt_option' => 'Keela irukura options-la onnu select pannunga 👇',
                'reprompt_text' => 'Continue panna unga *{field}* type pannunga.',
                'slot_taken' => 'Sorry, andha slot ipo dhaan book aagiruchu! Vera time select pannunga 👇',
                'slots_full' => 'Ipo ella slots-um full aagiruku. Enga team seekiram pudhu timings anupuvaanga!',
                'time_header' => "📅 *{date}*\nUngaluku convenient-aana *Time Slot* (IST) select pannunga:",
                'optout_close' => "Purinjadhu {first_name}! 🙏 Unga enquiry-ah close pannitom — enga *{brand}* team ungala disturb panna maataanga.\n\nFuture-la eppo venalum *Hi* anupi connect pannalam!",
                'callme_ack' => "Sure *{first_name}*! 📞 Enga *{brand}* team ungaluku *+{phone}* number-la call pannuvaanga.\n\nPreferred time edhavadhu irundha ingaye message podunga!",
                'question_ack' => "Sure *{first_name}*! 💬 Unga doubt-ah ingaye type pannunga — auto-bot pause pannitom, *{brand}* team direct-ah reply pannuvaanga.",
            ],
            'starter_template' => [
                'flow_desc' => 'Tanglish Conversational Lead Qualification & Slot Booking Flow',
                'q1_title' => 'Business Industry',
                'q1_msg' => "Vanakkam {first_name}! 👋 *{brand}*-ku welcome.\n\nNamma *1-on-1 call* book panradhuku munnadi, unga business entha *Industry* nu select pannunga:",
                'q1_btn' => 'Select Industry',
                'q1_opts' => ['IT, SaaS & Tech', 'E-Commerce & Retail', 'Clinic & Healthcare', 'Real Estate', 'Education & Coaching', 'Others'],
                'cal_title' => 'Book 1-on-1 Slot',
                'cal_msg' => "Super *{first_name}*! 🎉 WhatsApp chat-ah vittu veliya pogama ingaye unga *1-on-1 Google Meet* slot book pannikalam.\n\nUngaluku free-ah irukura *Date*-ah select pannunga:",
                'end_title' => 'Closing Confirmation',
                'end_msg' => "Nandri *{first_name}*! 🙌\n\n📅 *Unga Confirmed Slot:* {booked_slot}\n\nUnga 1-on-1 appointment calendar-la confirm aagiruchu — live Meet-la santhipom! 🚀",
                'end_msg_nocal' => "Nandri *{first_name}*! 🙌 Unga details receive aagiruchu. Enga *{brand}* team seekiram ungala contact pannuvaanga.",
                'reminder_msg' => "⏰ *Meeting Reminder!*\n\nHi {first_name}, namma *{brand} 1-on-1 Meet* start aaga pogudhu!\n\n📅 *Date:* {slot_date}\n🕐 *Time:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nMeet-la paakalam! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}! 👋 *{brand}*-la irundhu quick check-in.\n\n15-min *1-on-1 call*-la unga business leads & growth plan clear-ah discuss pannuvom (no hard sell).\n\nIngaye time slot pick panringala?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book 1-on-1 Slot'],
                            ['id' => 'drip_question', 'title' => 'Doubt Iruku'],
                            ['id' => 'drip_optout', 'title' => 'Not Interested'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}, 24h chat window close aagardhuku munnadi oru gentle reminder! 🙂\n\n10 seconds-la WhatsApp kullaye *1-on-1 slot* book pannikalam, illana *Not Interested* tap pannidunga.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Pick Call Slot'],
                            ['id' => 'drip_callme', 'title' => 'Call Me Instead'],
                            ['id' => 'drip_optout', 'title' => 'Not Interested'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}, *{industry}* field-la neriya business owners *{brand}* kooda pesi leads scale pannirukaanga.\n\nShort 1-on-1 call book panna keela tap pannunga, illana *Close Enquiry* kuduthudunga.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Slot Now'],
                            ['id' => 'drip_question', 'title' => 'Ask a Question'],
                            ['id' => 'drip_optout', 'title' => 'Close Enquiry'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "Hi {first_name}, idhu engaloda last automatic follow-up message. 🙏\n\n*{brand}* team kooda connect panna *Book Call* tap pannunga, illana unga file-ah cleanly close pannikrom!",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Call'],
                            ['id' => 'drip_optout', 'title' => 'Not Interested'],
                        ],
                    ],
                ],
            ],
        ],
        'hi' => [
            'code' => 'hi',
            'name' => 'Hindi',
            'native' => 'हिन्दी (Hindi)',
            'flag' => '🇮🇳',
            'default_keywords' => ['नमस्ते', 'namaste', 'hindi', 'demo'],
            'runtime' => [
                'select_date_btn' => 'तारीख़ चुनें',
                'avail_dates_sec' => 'उपलब्ध तारीख़ें',
                'pick_time_btn' => 'समय चुनें',
                'open_timings_sec' => 'उपलब्ध समय',
                'back_date_title' => '← दूसरी तारीख़ चुनें',
                'back_date_desc' => 'तारीख़ सूची पर वापस जाएं',
                'slot_desc' => '30-मिनट 1-on-1 मीटिंग',
                'slots_avail_suffix' => 'स्लॉट उपलब्ध',
                'reprompt_date' => 'कृपया नीचे दी गई सूची से एक *तारीख़* चुनें 👇',
                'reprompt_time' => 'कृपया नीचे दिए गए उपलब्ध समय में से एक चुनें 👇',
                'reprompt_option' => 'कृपया नीचे दिए गए विकल्पों में से एक चुनें 👇',
                'reprompt_text' => 'आगे बढ़ने के लिए कृपया सही *{field}* लिखें।',
                'slot_taken' => 'क्षमा करें, वह स्लॉट अभी बुक हो गया है। कृपया दूसरा समय चुनें 👇',
                'slots_full' => 'सभी स्लॉट अभी बुक हैं। हमारी टीम जल्द ही आपको नए समय भेजेगी!',
                'time_header' => "📅 *{date}*\nकृपया अपना पसंदीदा *समय* (IST) चुनें:",
                'optout_close' => "समझ गए {first_name}! 🙏 हमने आपकी इंक्वायरी बंद कर दी है ताकि हमारी *{brand}* टीम आपको परेशान न करे।\n\nभविष्य में कभी भी जुड़ने के लिए यहाँ *Hi* भेजें। शुभकामनाएँ!",
                'callme_ack' => "बिल्कुल *{first_name}*! 📞 हमने अपनी *{brand}* टीम को *+{phone}* पर कॉल करने के लिए सूचित कर दिया है।",
                'question_ack' => "ज़रूर *{first_name}*! 💬 कृपया अपना सवाल यहाँ लिखें — *{brand}* विशेषज्ञ जल्द ही आपको जवाब देंगे।",
            ],
            'starter_template' => [
                'flow_desc' => 'हिन्दी व्हाट्सएप लीड एवं मीटिंग बुकिंग फ़्लो (Hindi Flow)',
                'q1_title' => 'बिज़नेस श्रेणी (Industry)',
                'q1_msg' => "नमस्ते {first_name}! 👋 *{brand}* में आपका स्वागत है।\n\nहमारी *1-on-1 मीटिंग* से पहले, कृपया बताएं आपका बिज़नेस किस *क्षेत्र (Industry)* में है?",
                'q1_btn' => 'श्रेणी चुनें',
                'q1_opts' => ['IT, SaaS और टेक', 'ई-कॉमर्स और रिटेल', 'हेल्थकेयर और क्लिनिक', 'रियल एस्टेट', 'शिक्षा और कोचिंग', 'अन्य (Others)'],
                'cal_title' => 'मीटिंग स्लॉट बुक करें',
                'cal_msg' => "बहुत बढ़िया *{first_name}*! 🎉 आइए यहीं व्हाट्सएप में अपनी *1-on-1 Google Meet* बुक करें।\n\nकृपया नीचे सुविधाजनक *तारीख़* चुनें:",
                'end_title' => 'बुकिंग कन्फ़र्मेशन',
                'end_msg' => "धन्यवाद *{first_name}*! 🙌\n\n📅 *आपका स्लॉट:* {booked_slot}\n\nआपकी 1-on-1 मीटिंग कन्फ़र्म हो गई है — मीटिंग में मिलते हैं! 🚀",
                'end_msg_nocal' => "धन्यवाद *{first_name}*! 🙌 आपकी जानकारी मिल गई है। हमारी *{brand}* टीम जल्द ही आपसे संपर्क करेगी।",
                'reminder_msg' => "⏰ *मीटिंग रिमाइंडर!*\n\nनमस्ते {first_name}, हमारी *{brand} 1-on-1 मीटिंग* जल्द शुरू होने वाली है!\n\n📅 *तारीख़:* {slot_date}\n🕐 *समय:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nजल्द मिलते हैं! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "नमस्ते {first_name}! 👋 *{brand}* की ओर से एक संक्षिप्त संदेश।\n\n15 मिनट की *1-on-1 कॉल* में हम आपके बिज़नेस ग्रोथ प्लान पर चर्चा करेंगे।\n\nक्या आप यहीं चैट में समय चुनना चाहेंगे?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'स्लॉट बुक करें'],
                            ['id' => 'drip_question', 'title' => 'एक सवाल है'],
                            ['id' => 'drip_optout', 'title' => 'रुचि नहीं है'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "नमस्ते {first_name}, आप 10 सेकंड में यहीं व्हाट्सएप पर अपना *1-on-1 स्लॉट* चुन सकते हैं! 🙂\n\nयदि अभी आवश्यकता नहीं है तो *रुचि नहीं है* दबाएं।",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'समय चुनें'],
                            ['id' => 'drip_callme', 'title' => 'मुझे कॉल करें'],
                            ['id' => 'drip_optout', 'title' => 'रुचि नहीं है'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "नमस्ते {first_name}, *{industry}* के कई बिज़नेस *{brand}* के साथ जुड़कर तेजी से बढ़े हैं।\n\nबात करने के लिए स्लॉट चुनें या *बंद करें* दबाएं।",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'अभी बुक करें'],
                            ['id' => 'drip_question', 'title' => 'सवाल पूछें'],
                            ['id' => 'drip_optout', 'title' => 'बंद करें'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "नमस्ते {first_name}, यह हमारा अंतिम ऑटोमैटिक संदेश है। 🙏\n\n*{brand}* से जुड़ने के लिए *कॉल बुक करें* दबाएं, अन्यथा हम आपकी फाइल बंद कर देंगे।",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'कॉल बुक करें'],
                            ['id' => 'drip_optout', 'title' => 'रुचि नहीं है'],
                        ],
                    ],
                ],
            ],
        ],
        'ml' => [
            'code' => 'ml',
            'name' => 'Malayalam',
            'native' => 'മലയാളം (Malayalam)',
            'flag' => '🇮🇳',
            'default_keywords' => ['നമസ്കാരം', 'namaskaram', 'malayalam'],
            'runtime' => [
                'select_date_btn' => 'തീയതി തിരഞ്ഞെടുക്കൂ',
                'avail_dates_sec' => 'ലഭ്യമായ തീയതികൾ',
                'pick_time_btn' => 'സമയം തിരഞ്ഞെടുക്കൂ',
                'open_timings_sec' => 'ലഭ്യമായ സമയങ്ങൾ',
                'back_date_title' => '← മറ്റൊരു തീയതി',
                'back_date_desc' => 'തീയതികളിലേക്ക് മടങ്ങുക',
                'slot_desc' => '30-മിനിറ്റ് 1-on-1 മീറ്റിംഗ്',
                'slots_avail_suffix' => 'സ്ലോട്ടുകൾ ലഭ്യമാണ്',
                'reprompt_date' => 'ദയവായി താഴെയുള്ള പട്ടികയിൽ നിന്ന് ഒരു *തീയതി* തിരഞ്ഞെടുക്കുക 👇',
                'reprompt_time' => 'ദയവായി താഴെയുള്ള സമയങ്ങളിൽ ഒന്ന് തിരഞ്ഞെടുക്കുക 👇',
                'reprompt_option' => 'ദയവായി താഴെയുള്ള ഓപ്ഷനുകളിൽ ഒന്ന് തിരഞ്ഞെടുക്കുക 👇',
                'reprompt_text' => 'തുടരുന്നതിന് ദയവായി ശരിയായ *{field}* നൽകുക.',
                'slot_taken' => 'ക്ഷമിക്കണം, ആ സമയം ഇപ്പോൾ ബുക്ക് ചെയ്യപ്പെട്ടു. മറ്റൊരു സമയം തിരഞ്ഞെടുക്കുക 👇',
                'slots_full' => 'നിലവിൽ എല്ലാ സ്ലോട്ടുകളും ബുക്കാണ്. ഞങ്ങളുടെ ടീം ഉടൻ ബന്ധപ്പെടും!',
                'time_header' => "📅 *{date}*\nനിങ്ങൾക്ക് അനുയോജ്യമായ *സമയം* (IST) തിരഞ്ഞെടുക്കുക:",
                'optout_close' => "മനസ്സിലായി {first_name}! 🙏 നിങ്ങളുടെ എൻക്വയറി ഞങ്ങൾ ക്ലോസ് ചെയ്തിട്ടുണ്ട്.\n\nഭാവിയിൽ ബന്ധപ്പെടാൻ എപ്പോൾ വേണമെങ്കിലും *Hi* അയക്കാം!",
                'callme_ack' => "തീർച്ചയായും *{first_name}*! 📞 ഞങ്ങളുടെ *{brand}* ടീം *+{phone}* നമ്പറിൽ നിങ്ങളെ വിളിക്കുന്നതാണ്.",
                'question_ack' => "സന്തോഷം *{first_name}*! 💬 നിങ്ങളുടെ സംശയം ഇവിടെ ടൈപ്പ് ചെയ്യുക — *{brand}* ടീം നേരിട്ട് മറുപടി നൽകും.",
            ],
            'starter_template' => [
                'flow_desc' => 'മലയാളം വാട്ട്‌സ്ആപ്പ് ബുക്കിംഗ് ഫ്ലോ (Malayalam Flow)',
                'q1_title' => 'ബിസിനസ് വിഭാഗം (Industry)',
                'q1_msg' => "നമസ്കാരം {first_name}! 👋 *{brand}*-ലേക്ക് സ്വാഗതം.\n\nനമ്മുടെ *1-on-1 മീറ്റിംഗിന്* മുൻപ്, നിങ്ങളുടെ ബിസിനസ് ഏത് *മേഖലയിലാണ്* എന്ന് തിരഞ്ഞെടുക്കാമോ?",
                'q1_btn' => 'മേഖല തിരഞ്ഞെടുക്കുക',
                'q1_opts' => ['IT & സോഫ്റ്റ്‌വെയർ', 'ഇ-കൊമേഴ്‌സ് & റീട്ടെയിൽ', 'ഹെൽത്ത്കെയർ & ക്ലിനിക്', 'റിയൽ എസ്റ്റേറ്റ്', 'വിദ്യാഭ്യാസം', 'മറ്റുള്ളവ'],
                'cal_title' => 'സ്ലോട്ട് ബുക്ക് ചെയ്യുക',
                'cal_msg' => "നന്ദി *{first_name}*! 🎉 വാട്ട്‌സ്ആപ്പിനുള്ളിൽ തന്നെ നിങ്ങളുടെ *1-on-1 Google Meet* ബുക്ക് ചെയ്യാം.\n\nഅനുയോജ്യമായ *തീയതി* തിരഞ്ഞെടുക്കുക:",
                'end_title' => 'കൺഫർമേഷൻ സന്ദേശം',
                'end_msg' => "നന്ദി *{first_name}*! 🙌\n\n📅 *നിങ്ങളുടെ സമയം:* {booked_slot}\n\nനിങ്ങളുടെ 1-on-1 മീറ്റിംഗ് കൺഫേം ആയിരിക്കുന്നു! 🚀",
                'end_msg_nocal' => "നന്ദി *{first_name}*! 🙌 നിങ്ങളുടെ വിവരങ്ങൾ ലഭിച്ചു. ഞങ്ങളുടെ *{brand}* ടീം ഉടൻ ബന്ധപ്പെടും.",
                'reminder_msg' => "⏰ *മീറ്റിംഗ് ഓർമ്മപ്പെടുത്തൽ!*\n\nനമസ്കാരം {first_name}, നമ്മുടെ *{brand} 1-on-1 മീറ്റിംഗ്* ഉടൻ ആരംഭിക്കും!\n\n📅 *തീയതി:* {slot_date}\n🕐 *സമയം:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nഉടൻ കാണാം! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "നമസ്കാരം {first_name}! 👋 *{brand}* ടീമിൽ നിന്നുള്ള സന്ദേശം.\n\n15 മിനിറ്റ് *1-on-1 കോളിൽ* നിങ്ങളുടെ ബിസിനസ് വളർച്ചയ്ക്കുള്ള പ്ലാൻ ചർച്ച ചെയ്യാം.\n\nഇവിടെ സമയം ബുക്ക് ചെയ്യട്ടെ?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book 1-on-1 Slot'],
                            ['id' => 'drip_question', 'title' => 'സംശയമുണ്ട്'],
                            ['id' => 'drip_optout', 'title' => 'താൽപ്പര്യമില്ല'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "നമസ്കാരം {first_name}, വാട്ട്‌സ്ആപ്പിൽ തന്നെ 10 സെക്കൻഡിൽ *1-on-1 സ്ലോട്ട്* ബുക്ക് ചെയ്യാം! 🙂",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Pick Call Slot'],
                            ['id' => 'drip_callme', 'title' => 'എന്നെ വിളിക്കൂ'],
                            ['id' => 'drip_optout', 'title' => 'താൽപ്പര്യമില്ല'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "നമസ്കാരം {first_name}, *{industry}* മേഖലയിലെ നിരവധി ബിസിനസുകൾ *{brand}* വഴി വളർച്ച നേടിയിട്ടുണ്ട്.\n\nസംസാരിക്കാൻ താഴെ സ്ലോട്ട് ബുക്ക് ചെയ്യുക.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Slot Now'],
                            ['id' => 'drip_question', 'title' => 'സംശയമുണ്ട്'],
                            ['id' => 'drip_optout', 'title' => 'താൽപ്പര്യമില്ല'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "നമസ്കാരം {first_name}, ഇത് ഞങ്ങളുടെ അവസാന ഓട്ടോമാറ്റിക് സന്ദേശമാണ്. 🙏\n\n*{brand}* ടീമുമായി സംസാരിക്കാൻ *Book Call* അമർത്തുക.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Call'],
                            ['id' => 'drip_optout', 'title' => 'താൽപ്പര്യമില്ല'],
                        ],
                    ],
                ],
            ],
        ],
        'te' => [
            'code' => 'te',
            'name' => 'Telugu',
            'native' => 'తెలుగు (Telugu)',
            'flag' => '🇮🇳',
            'default_keywords' => ['నమస్కారం', 'namaskaram', 'telugu'],
            'runtime' => [
                'select_date_btn' => 'తేదీని ఎంచుకోండి',
                'avail_dates_sec' => 'అందుబాటులో ఉన్న తేదీలు',
                'pick_time_btn' => 'సమయం ఎంచుకోండి',
                'open_timings_sec' => 'అందుబాటులో ఉన్న సమయాలు',
                'back_date_title' => '← మరో తేదీ ఎంచుకోండి',
                'back_date_desc' => 'తేదీల జాబితాకు వెళ్ళండి',
                'slot_desc' => '30-నిమిషాల 1-on-1 మీటింగ్',
                'slots_avail_suffix' => 'స్లాట్లు అందుబాటులో',
                'reprompt_date' => 'దయచేసి క్రింది జాబితా నుండి ఒక *తేదీని* ఎంచుకోండి 👇',
                'reprompt_time' => 'దయచేసి క్రింది సమయాలలో ఒకదాన్ని ఎంచుకోండి 👇',
                'reprompt_option' => 'దయచేసి క్రింది ఎంపికలలో ఒకదాన్ని ఎంచుకోండి 👇',
                'reprompt_text' => 'కొనసాగించడానికి దయచేసి సరైన *{field}* నమోదు చేయండి.',
                'slot_taken' => 'క్షమించండి, ఆ స్లాట్ ఇప్పుడే బుక్ అయింది. మరో సమయం ఎంచుకోండి 👇',
                'slots_full' => 'ప్రస్తుతం అన్ని స్లాట్లు నిండిపోయాయి. మా టీమ్ త్వరలో మిమ్మల్ని సంప్రదిస్తుంది!',
                'time_header' => "📅 *{date}*\nమీకు అనుకూలమైన *సమయాన్ని* (IST) ఎంచుకోండి:",
                'optout_close' => "అర్థమైంది {first_name}! 🙏 మీ ఎంక్వైరీని క్లోజ్ చేశాము — మా *{brand}* టీమ్ మిమ్మల్ని ఇబ్బంది పెట్టదు.\n\nభవిష్యత్తులో ఎప్పుడైనా *Hi* అని పంపి కనెక్ట్ అవ్వవచ్చు!",
                'callme_ack' => "తప్పకుండా *{first_name}*! 📞 మా *{brand}* టీమ్ మీకు *+{phone}* నంబర్‌కు కాల్ చేస్తుంది.",
                'question_ack' => "సంతోషం *{first_name}*! 💬 మీ ప్రశ్నను ఇక్కడ టైప్ చేయండి — *{brand}* నిపుణులు మీకు నేరుగా సమాధానం ఇస్తారు.",
            ],
            'starter_template' => [
                'flow_desc' => 'తెలుగు వాట్సాప్ బుకింగ్ ఫ్లో (Telugu Flow)',
                'q1_title' => 'బిజినెస్ రంగం (Industry)',
                'q1_msg' => "నమస్కారం {first_name}! 👋 *{brand}* కు స్వాగతం.\n\nమన *1-on-1 మీటింగ్* కంటే ముందు, మీ బిజినెస్ ఏ *రంగానికి* చెందినదో ఎంచుకోండి:",
                'q1_btn' => 'రంగాన్ని ఎంచుకోండి',
                'q1_opts' => ['IT & సాఫ్ట్‌వేర్', 'ఇ-కామర్స్ & రిటైల్', 'హెల్త్‌కేర్ & క్లినిక్', 'రియల్ ఎస్టేట్', 'విద్య & కోచింగ్', 'ఇతరములు'],
                'cal_title' => 'స్లాట్ బుక్ చేయండి',
                'cal_msg' => "ధన్యవాదాలు *{first_name}*! 🎉 వాట్సాప్‌లోనే మీ *1-on-1 Google Meet* స్లాట్ బుక్ చేసుకోండి.\n\nమీకు అనుకూలమైన *తేదీని* ఎంచుకోండి:",
                'end_title' => 'కన్ఫర్మేషన్ మెసేజ్',
                'end_msg' => "ధన్యవాదాలు *{first_name}*! 🙌\n\n📅 *మీ స్లాట్:* {booked_slot}\n\nమీ 1-on-1 మీటింగ్ కన్ఫర్మ్ అయింది — మీటింగ్‌లో కలుద్దాం! 🚀",
                'end_msg_nocal' => "ధన్యవాదాలు *{first_name}*! 🙌 మీ వివరాలు అందాయి. మా *{brand}* టీమ్ త్వరలో మిమ్మల్ని సంప్రదిస్తుంది.",
                'reminder_msg' => "⏰ *మీటింగ్ రిమైండర్!*\n\nనమస్కారం {first_name}, మన *{brand} 1-on-1 మీటింగ్* త్వరలో ప్రారంభమవుతుంది!\n\n📅 *తేదీ:* {slot_date}\n🕐 *సమయం:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nత్వరలో కలుద్దాం! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "నమస్కారం {first_name}! 👋 *{brand}* నుండి చిన్న రిమైండర్.\n\n15 నిమిషాల *1-on-1 కాల్* లో మీ బిజినెస్ గ్రోత్ ప్లాన్ చర్చిద్దాం.\n\nఇక్కడే టైమ్ స్లాట్ బుక్ చేసుకుంటారా?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book 1-on-1 Slot'],
                            ['id' => 'drip_question', 'title' => 'ప్రశ్న ఉంది'],
                            ['id' => 'drip_optout', 'title' => 'ఆసక్తి లేదు'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "నమస్కారం {first_name}, వాట్సాప్‌లోనే 10 సెకన్లలో మీ *1-on-1 స్లాట్* ఎంచుకోవచ్చు! 🙂",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Pick Call Slot'],
                            ['id' => 'drip_callme', 'title' => 'నాకు కాల్ చేయండి'],
                            ['id' => 'drip_optout', 'title' => 'ఆసక్తి లేదు'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "నమస్కారం {first_name}, *{industry}* రంగంలోని అనేక వ్యాపారాలు *{brand}* తో కలిసి వేగంగా అభివృద్ధి చెందాయి.\n\nమాట్లాడటానికి స్లాట్ బుక్ చేయండి లేదా *ఆసక్తి లేదు* నొక్కండి.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Slot Now'],
                            ['id' => 'drip_question', 'title' => 'ప్రశ్న ఉంది'],
                            ['id' => 'drip_optout', 'title' => 'ఆసక్తి లేదు'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "నమస్కారం {first_name}, ఇది మా చివరి ఆటోమేటిక్ సందేశం. 🙏\n\n*{brand}* టీమ్‌తో మాట్లాడాలనుకుంటే *Book Call* నొక్కండి.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'Book Call'],
                            ['id' => 'drip_optout', 'title' => 'ఆసక్తి లేదు'],
                        ],
                    ],
                ],
            ],
        ],
        'kn' => [
            'code' => 'kn',
            'name' => 'Kannada',
            'native' => 'ಕನ್ನಡ (Kannada)',
            'flag' => '🇮🇳',
            'default_keywords' => ['ನಮಸ್ಕಾರ', 'namaskara', 'kannada'],
            'runtime' => [
                'select_date_btn' => 'ದಿನಾಂಕ ಆಯ್ಕೆಮಾಡಿ',
                'avail_dates_sec' => 'ಲಭ್ಯವಿರುವ ದಿನಾಂಕಗಳು',
                'pick_time_btn' => 'ಸಮಯ ಆಯ್ಕೆಮಾಡಿ',
                'open_timings_sec' => 'ಲಭ್ಯವಿರುವ ಸಮಯಗಳು',
                'back_date_title' => '← ಬೇರೆ ದಿನಾಂಕ',
                'back_date_desc' => 'ದಿನಾಂಕಗಳ ಪಟ್ಟಿಗೆ ಹಿಂತಿರುಗಿ',
                'slot_desc' => '30-ನಿಮಿಷದ 1-on-1 ಮೀಟಿಂಗ್',
                'slots_avail_suffix' => 'ಸ್ಲಾಟ್‌ಗಳು ಲಭ್ಯ',
                'reprompt_date' => 'ದಯವಿಟ್ಟು ಕೆಳಗಿನ ಪಟ್ಟಿಯಿಂದ ಸರಿಯಾದ *ದಿನಾಂಕವನ್ನು* ಆಯ್ಕೆಮಾಡಿ 👇',
                'reprompt_time' => 'ದಯವಿಟ್ಟು ಕೆಳಗಿನ ಸಮಯಗಳಲ್ಲಿ ಒಂದನ್ನು ಆಯ್ಕೆಮಾಡಿ 👇',
                'reprompt_option' => 'ದಯವಿಟ್ಟು ಕೆಳಗಿನ ಆಯ್ಕೆಗಳಲ್ಲಿ ಒಂದನ್ನು ಆರಿಸಿ 👇',
                'reprompt_text' => 'ಮುಂದುವರಿಯಲು ದಯವಿಟ್ಟು ಸರಿಯಾದ *{field}* ನಮೂದಿಸಿ.',
                'slot_taken' => 'ಕ್ಷಮಿಸಿ, ಆ ಸಮಯ ಈಗಷ್ಟೇ ಬುಕ್ ಆಗಿದೆ. ದಯವಿಟ್ಟು ಬೇರೆ ಸಮಯ ಆಯ್ಕೆಮಾಡಿ 👇',
                'slots_full' => 'ಪ್ರಸ್ತುತ ಎಲ್ಲಾ ಸ್ಲಾಟ್‌ಗಳು ಭರ್ತಿಯಾಗಿವೆ. ನಮ್ಮ ತಂಡ ಶೀಘ್ರದಲ್ಲೇ ನಿಮ್ಮನ್ನು ಸಂಪರ್ಕಿಸುತ್ತದೆ!',
                'time_header' => "📅 *{date}*\nನಿಮಗೆ ಅನುಕೂಲಕರವಾದ *ಸಮಯವನ್ನು* (IST) ಕೆಳಗೆ ಆಯ್ಕೆಮಾಡಿ:",
                'optout_close' => "ಅರ್ಥವಾಯಿತು {first_name}! 🙏 ನಿಮ್ಮ ವಿಚಾರಣೆಯನ್ನು ಮುಕ್ತಾಯಗೊಳಿಸಿದ್ದೇವೆ — ನಮ್ಮ *{brand}* ತಂಡ ನಿಮಗೆ ತೊಂದರೆ ನೀಡುವುದಿಲ್ಲ.\n\nಭವಿಷ್ಯದಲ್ಲಿ ಯಾವಾಗ ಬೇಕಾದರೂ *Hi* ಎಂದು ಕಳುಹಿಸಿ ಸಂಪರ್ಕಿಸಬಹುದು!",
                'callme_ack' => "ಖಂಡಿತ *{first_name}*! 📞 ನಮ್ಮ *{brand}* ತಂಡ ನಿಮಗೆ *+{phone}* ಸಂಖ್ಯೆಗೆ ಕರೆ ಮಾಡುತ್ತದೆ.\n\nಮಾತನಾಡಲು ಸೂಕ್ತ ಸಮಯವಿದ್ದರೆ ಇಲ್ಲಿ ತಿಳಿಸಿ!",
                'question_ack' => "ಸಂತೋಷ *{first_name}*! 💬 ನಿಮ್ಮ ಪ್ರಶ್ನೆಯನ್ನು ಇಲ್ಲಿ ಟೈಪ್ ಮಾಡಿ — ನಮ್ಮ *{brand}* ತಜ್ಞರು ನಿಮಗೆ ನೇರವಾಗಿ ಉತ್ತರಿಸುತ್ತಾರೆ.",
            ],
            'starter_template' => [
                'flow_desc' => 'ಕನ್ನಡ ವಾಟ್ಸಾಪ್ ಲೀಡ್ ಮತ್ತು ಮೀಟಿಂಗ್ ಬುಕಿಂಗ್ ಫ್ಲೋ (Kannada Flow)',
                'q1_title' => 'ಬಿಸಿನೆಸ್ ವಲಯ',
                'q1_msg' => "ನಮಸ್ಕಾರ {first_name}! 👋 *{brand}* ಗೆ ಸ್ವಾಗತ.\n\nನಮ್ಮ *1-on-1 ಸಮಾಲೋಚನೆಗೆ* ಮುನ್ನ, ನಿಮ್ಮ ಬಿಸಿನೆಸ್ ಯಾವ *ವಲಯಕ್ಕೆ (Industry)* ಸೇರಿದೆ ಎಂದು ಆಯ್ಕೆಮಾಡಿ:",
                'q1_btn' => 'ವಲಯ ಆಯ್ಕೆಮಾಡಿ',
                'q1_opts' => ['IT ಮತ್ತು ಸಾಫ್ಟ್‌ವೇರ್', 'ಇ-ಕಾಮರ್ಸ್ & ರೀಟೇಲ್', 'ಹೆಲ್ತ್‌ಕೇರ್ & ಕ್ಲಿನಿಕ್', 'ರಿಯಲ್ ಎಸ್ಟೇಟ್', 'ಶಿಕ್ಷಣ & ತರಬೇತಿ', 'ಇತರೆ (Others)'],
                'cal_title' => 'ಸ್ಲಾಟ್ ಬುಕ್ ಮಾಡಿ',
                'cal_msg' => "ಧನ್ಯವಾದಗಳು *{first_name}*! 🎉 ವಾಟ್ಸಾಪ್ ಒಳಗಡೆಯೇ ನಿಮ್ಮ *1-on-1 Google Meet* ಸಮಯವನ್ನು ಬುಕ್ ಮಾಡಿ.\n\nದಯವಿಟ್ಟು ಅನುಕೂಲಕರ *ದಿನಾಂಕವನ್ನು* ಆಯ್ಕೆಮಾಡಿ:",
                'end_title' => 'ಬುಕಿಂಗ್ ದೃಢೀಕರಣ',
                'end_msg' => "ಧನ್ಯವಾದಗಳು *{first_name}*! 🙌\n\n📅 *ನಿಮ್ಮ ಸಮಯ:* {booked_slot}\n\nನಿಮ್ಮ 1-on-1 ಮೀಟಿಂಗ್ ದೃಢೀಕರಿಸಲಾಗಿದೆ — ಮೀಟಿಂಗ್‌ನಲ್ಲಿ ಭೇಟಿಯಾಗೋಣ! 🚀",
                'end_msg_nocal' => "ಧನ್ಯವಾದಗಳು *{first_name}*! 🙌 ನಿಮ್ಮ ವಿವರಗಳನ್ನು ಸ್ವೀಕರಿಸಲಾಗಿದೆ. ನಮ್ಮ *{brand}* ತಂಡ ಶೀಘ್ರದಲ್ಲೇ ನಿಮ್ಮನ್ನು ಸಂಪರ್ಕಿಸುತ್ತದೆ.",
                'reminder_msg' => "⏰ *ಮೀಟಿಂಗ್ ಜ್ಞಾಪನೆ!*\n\nನಮಸ್ಕಾರ {first_name}, ನಮ್ಮ *{brand} 1-on-1 ಮೀಟಿಂಗ್* ಶೀಘ್ರದಲ್ಲೇ ಪ್ರಾರಂಭವಾಗಲಿದೆ!\n\n📅 *ದಿನಾಂಕ:* {slot_date}\n🕐 *ಸಮಯ:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nಶೀಘ್ರದಲ್ಲೇ ಭೇಟಿಯಾಗೋಣ! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "ನಮಸ್ಕಾರ {first_name}! 👋 *{brand}* ತಂಡದಿಂದ ಒಂದು ಸಣ್ಣ ಸಂದೇಶ.\n\n15 ನಿಮಿಷದ *1-on-1 ಕರೆಯಲ್ಲಿ* ನಿಮ್ಮ ಬಿಸಿನೆಸ್ ಬೆಳವಣಿಗೆಯ ಸ್ಪಷ್ಟ ಯೋಜನೆಯನ್ನು ಚರ್ಚಿಸೋಣ.\n\nಇಲ್ಲಿಯೇ ಸಮಯ ಆಯ್ಕೆ ಮಾಡುತ್ತೀರಾ?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'ಸ್ಲಾಟ್ ಬುಕ್ ಮಾಡಿ'],
                            ['id' => 'drip_question', 'title' => 'ಪ್ರಶ್ನೆ ಇದೆ'],
                            ['id' => 'drip_optout', 'title' => 'ಆಸಕ್ತಿ ಇಲ್ಲ'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "ನಮಸ್ಕಾರ {first_name}, ವಾಟ್ಸಾಪ್‌ನಲ್ಲೇ 10 ಸೆಕೆಂಡುಗಳಲ್ಲಿ ನಿಮ್ಮ *1-on-1 Google Meet* ಸ್ಲಾಟ್ ಬುಕ್ ಮಾಡಬಹುದು! 🙂\n\nಬೇಡವಾದಲ್ಲಿ *ಆಸಕ್ತಿ ಇಲ್ಲ* ಒತ್ತಿ.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'ಸಮಯ ಆಯ್ಕೆಮಾಡಿ'],
                            ['id' => 'drip_callme', 'title' => 'ನನಗೆ ಕರೆ ಮಾಡಿ'],
                            ['id' => 'drip_optout', 'title' => 'ಆಸಕ್ತಿ ಇಲ್ಲ'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "ನಮಸ್ಕಾರ {first_name}, *{industry}* ಕ್ಷೇತ್ರದ ಅನೇಕ ಉದ್ಯಮಗಳು *{brand}* ಮೂಲಕ ಉತ್ತಮ ಪ್ರಗತಿ ಸಾಧಿಸಿವೆ.\n\nಮಾತನಾಡಲು ಕೆಳಗೆ ಬುಕ್ ಮಾಡಿ ಅಥವಾ *ಮುಕ್ತಾಯಗೊಳಿಸಿ* ಒತ್ತಿ.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'ಸ್ಲಾಟ್ ಬುಕ್ ಮಾಡಿ'],
                            ['id' => 'drip_question', 'title' => 'ಪ್ರಶ್ನೆ ಇದೆ'],
                            ['id' => 'drip_optout', 'title' => 'ಮುಕ್ತಾಯಗೊಳಿಸಿ'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "ನಮಸ್ಕಾರ {first_name}, ಇದು ನಮ್ಮ ಕೊನೆಯ ಸ್ವಯಂಚಾಲಿತ ಸಂದೇಶ. 🙏\n\n*{brand}* ತಂಡದೊಂದಿಗೆ ಮಾತನಾಡಲು *ಸ್ಲಾಟ್ ಬುಕ್ ಮಾಡಿ* ಒತ್ತಿ, ಇಲ್ಲದಿದ್ದರೆ ನಿಮ್ಮ ಫೈಲ್ ಮುಕ್ತಾಯಗೊಳಿಸುತ್ತೇವೆ.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'ಸ್ಲಾಟ್ ಬುಕ್ ಮಾಡಿ'],
                            ['id' => 'drip_optout', 'title' => 'ಆಸಕ್ತಿ ಇಲ್ಲ'],
                        ],
                    ],
                ],
            ],
        ],
        'mr' => [
            'code' => 'mr',
            'name' => 'Marathi',
            'native' => 'मराठी (Marathi)',
            'flag' => '🇮🇳',
            'default_keywords' => ['नमस्कार', 'namaskar', 'marathi'],
            'runtime' => [
                'select_date_btn' => 'तारीख निवडा',
                'avail_dates_sec' => 'उपलब्ध तारखा',
                'pick_time_btn' => 'वेळ निवडा',
                'open_timings_sec' => 'उपलब्ध वेळा',
                'back_date_title' => '← दुसरी तारीख निवडा',
                'back_date_desc' => 'तारखांच्या यादीकडे परत जा',
                'slot_desc' => '30-मिनिटे 1-on-1 मीटिंग',
                'slots_avail_suffix' => 'स्लॉट्स उपलब्ध',
                'reprompt_date' => 'कृपया खालील यादीतून योग्य *तारीख* निवडा 👇',
                'reprompt_time' => 'कृपया खालील उपलब्ध वेळांपैकी एक निवडा 👇',
                'reprompt_option' => 'कृपया खालील पर्यायांपैकी एक निवडा 👇',
                'reprompt_text' => 'पुढे जाण्यासाठी कृपया योग्य *{field}* टाईप करा.',
                'slot_taken' => 'क्षमस्व, तो स्लॉट आत्ताच बुक झाला आहे. कृपया दुसरी वेळ निवडा 👇',
                'slots_full' => 'सध्या सर्व स्लॉट्स पूर्ण झाले आहेत. आमची टीम लवकरच तुमच्याशी संपर्क साधेल!',
                'time_header' => "📅 *{date}*\nकृपया तुमची सोयीची *वेळ* (IST) खाली निवडा:",
                'optout_close' => "समजले {first_name}! 🙏 आम्ही तुमची चौकशी बंद केली आहे जेणेकरून आमची *{brand}* टीम तुम्हाला त्रास देणार नाही.\n\nभविष्यात कधीही जोडण्यासाठी येथे *Hi* पाठवा. शुभेच्छा!",
                'callme_ack' => "नक्कीच *{first_name}*! 📞 आमची *{brand}* टीम तुम्हाला *+{phone}* वर कॉल करेल.\n\nबोलण्यासाठी तुमची सोयीची वेळ असल्यास येथे कळवा!",
                'question_ack' => "नक्कीच *{first_name}*! 💬 कृपया तुमचा प्रश्न येथे टाईप करा — आमचे *{brand}* तज्ञ तुम्हाला थेट उत्तर देतील.",
            ],
            'starter_template' => [
                'flow_desc' => 'मराठी व्हॉट्सॲप लीड आणि मीटिंग बुकिंग फ्लो (Marathi Flow)',
                'q1_title' => 'व्यवसाय क्षेत्र',
                'q1_msg' => "नमस्कार {first_name}! 👋 *{brand}* मध्ये तुमचे स्वागत आहे.\n\nआपल्या *1-on-1 मीटिंगपूर्वी*, तुमचा व्यवसाय कोणत्या *क्षेत्रातील (Industry)* आहे ते निवडा:",
                'q1_btn' => 'क्षेत्र निवडा',
                'q1_opts' => ['IT आणि सॉफ्टवेअर', 'ई-कॉमर्स आणि रिटेल', 'हेल्थकेअर व क्लिनिक', 'रिअल इस्टेट', 'शिक्षण आणि कोचिंग', 'इतर (Others)'],
                'cal_title' => 'मीटिंग स्लॉट बुक करा',
                'cal_msg' => "खूप छान *{first_name}*! 🎉 चला इथेच व्हॉट्सॲपमध्ये तुमची *1-on-1 Google Meet* बुक करूया.\n\nकृपया खाली सोयीची *तारीख* निवडा:",
                'end_title' => 'बुकिंग कन्फर्मेशन',
                'end_msg' => "धन्यवाद *{first_name}*! 🙌\n\n📅 *तुमचा स्लॉट:* {booked_slot}\n\nतुमची 1-on-1 मीटिंग कन्फर्म झाली आहे — मीटिंगमध्ये भेटूया! 🚀",
                'end_msg_nocal' => "धन्यवाद *{first_name}*! 🙌 तुमची माहिती मिळाली आहे. आमची *{brand}* टीम लवकरच तुमच्याशी संपर्क साधेल.",
                'reminder_msg' => "⏰ *मीटिंग रिमाइंडर!*\n\nनमस्कार {first_name}, आपली *{brand} 1-on-1 मीटिंग* लवकरच सुरू होणार आहे!\n\n📅 *तारीख:* {slot_date}\n🕐 *वेळ:* {slot_time}\n🎥 *Google Meet:* {meet_link}\n\nलवकरच भेटूया! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "नमस्कार {first_name}! 👋 *{brand}* कडून एक छोटा मेसेज.\n\n15 मिनिटांच्या *1-on-1 कॉलमध्ये* आपण तुमच्या व्यवसाय वाढीच्या योजनेवर चर्चा करू.\n\nइथेच वेळ निवडायची का?",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'स्लॉट बुक करा'],
                            ['id' => 'drip_question', 'title' => 'प्रश्न आहे'],
                            ['id' => 'drip_optout', 'title' => 'स्वारस्य नाही'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "नमस्कार {first_name}, तुम्ही 10 सेकंदात इथेच व्हॉट्सॲपवर तुमचा *1-on-1 स्लॉट* बुक करू शकता! 🙂\n\nसध्या गरज नसल्यास *सध्या नको* दाबा.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'वेळ निवडा'],
                            ['id' => 'drip_callme', 'title' => 'मला कॉल करा'],
                            ['id' => 'drip_optout', 'title' => 'सध्या नको'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "नमस्कार {first_name}, *{industry}* क्षेत्रातील अनेक व्यवसाय *{brand}* सोबत जोडून वेगाने वाढले आहेत.\n\nचर्चा करण्यासाठी खाली स्लॉट बुक करा किंवा *बंद करा* दाबा.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'स्लॉट बुक करा'],
                            ['id' => 'drip_question', 'title' => 'प्रश्न विचारा'],
                            ['id' => 'drip_optout', 'title' => 'बंद करा'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "नमस्कार {first_name}, हा आमचा शेवटचा ऑटोमॅटिक मेसेज आहे. 🙏\n\n*{brand}* टीमशी बोलण्यासाठी *स्लॉट बुक करा* दाबा, अन्यथा आम्ही तुमची चौकशी बंद करू.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'स्लॉट बुक करा'],
                            ['id' => 'drip_optout', 'title' => 'स्वारस्य नाही'],
                        ],
                    ],
                ],
            ],
        ],
        'ar' => [
            'code' => 'ar',
            'name' => 'Arabic',
            'native' => 'العربية (Arabic)',
            'flag' => '🇦🇪',
            'default_keywords' => ['مرحبا', 'السلام عليكم', 'marhaba', 'arabic', 'حجز'],
            'runtime' => [
                'select_date_btn' => 'اختر التاريخ',
                'avail_dates_sec' => 'التواريخ المتاحة',
                'pick_time_btn' => 'اختر الوقت',
                'open_timings_sec' => 'الأوقات المتاحة',
                'back_date_title' => '← اختر تاريخاً آخر',
                'back_date_desc' => 'العودة إلى قائمة التواريخ',
                'slot_desc' => 'اجتماع استشاري 1-on-1 (30 د)',
                'slots_avail_suffix' => 'مواعيد متاحة',
                'reprompt_date' => 'يرجى اختيار *تاريخ* صحيح من القائمة أدناه 👇',
                'reprompt_time' => 'يرجى اختيار أحد الأوقات المتاحة أدناه 👇',
                'reprompt_option' => 'يرجى اختيار أحد الخيارات أدناه 👇',
                'reprompt_text' => ' للمتابعة، يرجى إدخال *{field}* بشكل صحيح.',
                'slot_taken' => 'عذراً، تم حجز هذا الموعد للتو. يرجى اختيار وقت آخر 👇',
                'slots_full' => 'جميع المواعيد ممتلئة حالياً. سيتواصل معك فريقنا قريباً بمواعيد جديدة!',
                'time_header' => "📅 *{date}*\nيرجى اختيار *الوقت* المناسب لك أدناه:",
                'optout_close' => "تفهمنا ذلك يا {first_name}! 🙏 تم إغلاق طلبك حتى لا يزعجك فريق *{brand}*.\n\nيسعدنا تواصلك معنا في أي وقت مستقبلاً بإرسال *مرحبا*. نتمنى لك كل التوفيق!",
                'callme_ack' => "بكل سرور يا *{first_name}*! 📞 تم إبلاغ فريق *{brand}* للاتصال بك على الرقم *+{phone}*.\n\nإذا كان لديك وقت مفضل للمكالمة، يمكنك كتابته هنا!",
                'question_ack' => "يسعدنا مساعدتك يا *{first_name}*! 💬 تفضل بكتابة سؤالك هنا — تم إيقاف الرد الآلي مؤقتاً ليرد عليك مختص من *{brand}* مباشرة.",
            ],
            'starter_template' => [
                'flow_desc' => 'مسار واتساب لتأهيل العملاء وحجز المواعيد بالعربية (Arabic Booking Flow)',
                'q1_title' => 'مجال العمل',
                'q1_msg' => "مرحباً {first_name}! 👋 أهلاً بك في *{brand}*.\n\nقبل حجز *اجتماعنا الاستشاري (1-on-1)*، ما هو *قطاع أعمالك*؟",
                'q1_btn' => 'اختر القطاع',
                'q1_opts' => ['تقنية المعلومات وSaaS', 'التجارة الإلكترونية', 'الصحة والعيادات', 'العقارات والمقاولات', 'التعليم والتدريب', 'أعمال أخرى'],
                'cal_title' => 'حجز موعد الاجتماع',
                'cal_msg' => "ممتاز يا *{first_name}*! 🎉 يمكنك حجز موعد *اجتماع Google Meet* مباشرة هنا داخل واتساب.\n\nيرجى اختيار *التاريخ* المناسب لك أدناه:",
                'end_title' => 'تأكيد الحجز',
                'end_msg' => "شكراً لك يا *{first_name}*! 🙌\n\n📅 *موعدك المؤكد:* {booked_slot}\n\nتم تأكيد اجتماعك مع *{brand}* على التقويم — نراك في الاجتماع! 🚀",
                'end_msg_nocal' => "شكراً لك يا *{first_name}*! 🙌 تم استلام بياناتك بنجاح وسيتواصل معك فريق *{brand}* قريباً.",
                'reminder_msg' => "⏰ *تذكير بالاجتماع!*\n\nمرحباً {first_name}، نتطلع للقائك في اجتماع *{brand}* قريباً!\n\n📅 *التاريخ:* {slot_date}\n🕐 *الوقت:* {slot_time}\n🎥 *رابط Google Meet:* {meet_link}\n\nنراك قريباً! 🚀",
                'drip' => [
                    [
                        'delay_minutes' => 240, 'delay_unit' => 'hrs',
                        'message' => "مرحباً {first_name}! 👋 متابعة سريعة من فريق *{brand}*.\n\nفي مكالمة قصيرة لمدة *15 دقيقة* سنناقش خطة واضحة لنمو أعمالك.\n\nهل ترغب في اختيار موعد مناسب هنا في المحادثة؟",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'حجز موعد'],
                            ['id' => 'drip_question', 'title' => 'لدي استفسار'],
                            ['id' => 'drip_optout', 'title' => 'غير مهتم'],
                        ],
                    ],
                    [
                        'delay_minutes' => 1200, 'delay_unit' => 'hrs',
                        'message' => "مرحباً {first_name}، يمكنك اختيار موعد *اجتماع 1-on-1* مباشرة داخل واتساب في 10 ثوانٍ! 🙂\n\nإذا لم يكن الوقت مناسباً اضغط *غير مهتم*.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'اختر الوقت'],
                            ['id' => 'drip_callme', 'title' => 'اتصل بي'],
                            ['id' => 'drip_optout', 'title' => 'غير مهتم'],
                        ],
                    ],
                    [
                        'delay_minutes' => 2880, 'delay_unit' => 'hrs',
                        'message' => "مرحباً {first_name}، العديد من الشركات في قطاع *{industry}* حققت نمواً مميزاً مع *{brand}*.\n\nيسعدنا مشاركة خطة مناسبة لك في مكالمة قصيرة، أو اضغط *إغلاق الطلب*.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'حجز موعد الآن'],
                            ['id' => 'drip_question', 'title' => 'طرح سؤال'],
                            ['id' => 'drip_optout', 'title' => 'إغلاق الطلب'],
                        ],
                    ],
                    [
                        'delay_minutes' => 4080, 'delay_unit' => 'hrs',
                        'message' => "مرحباً {first_name}، هذه آخر رسالة متابعة تلقائية منا. 🙏\n\nاضغط *حجز موعد* أدناه للتحدث مع فريق *{brand}*، أو سنغلق ملفك بكل احترام.",
                        'buttons' => [
                            ['id' => 'drip_book', 'title' => 'حجز موعد'],
                            ['id' => 'drip_optout', 'title' => 'غير مهتم'],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

function getBotRuntimeStrings($langCode = 'en') {
    $all = getSupportedBotLanguages();
    if (isset($all[$langCode]['runtime'])) {
        return $all[$langCode]['runtime'];
    }
    return $all['en']['runtime'];
}

function validateWorkflowAgainstPlan($wfCandidate, $allWorkflows, $planState) {
    $limits = $planState['limits'];
    $planName = $limits['name'];
    $wfId = trim((string)($wfCandidate['id'] ?? ''));
    $isExisting = false;
    foreach ($allWorkflows as $existing) {
        if (($existing['id'] ?? '') === $wfId) {
            $isExisting = true;
            break;
        }
    }

    // 1. Max workflows check (when creating a new flow or enabling one beyond cap)
    if (!$isExisting && count($allWorkflows) >= (int)$limits['max_flows']) {
        return "Plan Limit: {$planName} Plan allows up to {$limits['max_flows']} chatbot flow(s). Upgrade plan to add more flows.";
    }
    $enabledCount = 0;
    foreach ($allWorkflows as $existing) {
        if (($existing['id'] ?? '') === $wfId) continue;
        if (!empty($existing['enabled'])) $enabledCount++;
    }
    if ((!isset($wfCandidate['enabled']) || !empty($wfCandidate['enabled'])) && ($enabledCount + 1) > (int)$limits['max_flows']) {
        return "Plan Limit: {$planName} Plan allows up to {$limits['max_flows']} active flow(s). Pause another flow or upgrade plan.";
    }

    // 2. Language allowance check
    $lang = strtolower(trim((string)($wfCandidate['language'] ?? 'en'))) ?: 'en';
    if (!empty($limits['english_only']) && $lang !== 'en') {
        return "Plan Limit: Free Plan supports English flows only. Upgrade to Starter (1 regional language), Medium (3 languages), or Pro (Unlimited languages).";
    }
    if ((int)$limits['max_languages'] === 1 && empty($limits['english_only'])) {
        $allowedLang = $planState['primary_language'] ?: 'en';
        if ($lang !== $allowedLang) {
            $langsMap = getSupportedBotLanguages();
            $allowedLabel = $langsMap[$allowedLang]['native'] ?? strtoupper($allowedLang);
            return "Plan Limit: Starter Plan supports 1 workspace language ({$allowedLabel}). Change your Primary Language in Plan Settings or upgrade to Medium (3 languages) / Pro (Unlimited).";
        }
    } elseif ((int)$limits['max_languages'] < 90) {
        $usedLangs = [$lang => true];
        foreach ($allWorkflows as $existing) {
            if (($existing['id'] ?? '') === $wfId) continue;
            if (empty($existing['enabled'])) continue;
            $el = strtolower(trim((string)($existing['language'] ?? 'en'))) ?: 'en';
            $usedLangs[$el] = true;
        }
        if (count($usedLangs) > (int)$limits['max_languages']) {
            return "Plan Limit: {$planName} Plan allows up to {$limits['max_languages']} distinct bot languages across active flows. Upgrade to Pro for Unlimited languages.";
        }
    }

    // 3. Question steps & Calendar Slot check
    $steps = is_array($wfCandidate['steps'] ?? null) ? $wfCandidate['steps'] : [];
    $qSteps = 0;
    $hasCal = false;
    foreach ($steps as $st) {
        $t = $st['type'] ?? 'text';
        if ($t !== 'complete') $qSteps++;
        if ($t === 'calendar_slot') $hasCal = true;
    }
    if ($qSteps > (int)$limits['max_steps_per_flow']) {
        return "Plan Limit: {$planName} Plan allows up to {$limits['max_steps_per_flow']} question steps per flow. Upgrade to Starter+ for unlimited questions.";
    }
    if ($hasCal && empty($limits['calendar_booking'])) {
        return "Plan Limit: In-Chat Google Calendar & Auto Google Meet booking requires Medium or Pro Plan.";
    }

    // 4. Meta Ad IDs check
    $adIds = array_values(array_filter(array_map('trim', $wfCandidate['ad_ids'] ?? [])));
    if (count($adIds) > (int)$limits['max_ad_ids']) {
        if ((int)$limits['max_ad_ids'] === 0) {
            return "Plan Limit: Meta Click-to-WhatsApp Ad ID routing requires Medium (up to 10 Ads) or Pro (Unlimited Ads).";
        }
        return "Plan Limit: {$planName} Plan allows up to {$limits['max_ad_ids']} Meta Ad IDs. Upgrade to Pro for Unlimited Ads.";
    }

    return null; // Valid!
}
?>
