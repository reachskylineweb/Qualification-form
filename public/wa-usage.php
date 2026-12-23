<?php
/**
 * Reach Skyline — Monthly 1,000 Service Message Counter & Alert Engine
 * Tracks monthly outgoing replies per Meta Cloud API billing rules:
 *  - service_used: Normal 24h replies (counts toward 1,000 free/month)
 *  - ad_free_used: 72h Click-to-WhatsApp Ad replies (FREE, exempt from 1,000 limit)
 *  - template_used: Utility / Marketing template messages
 * Fires instant WhatsApp & Email alerts at 800 (80%), 950 (95%), and 1,000 (100%).
 */

require_once __DIR__ . '/wa-config.php';

define('WA_ALERT_SETTINGS_FILE', SESSIONS_DIR . '/alert_settings.json');
define('WA_BRAND_SETTINGS_FILE', SESSIONS_DIR . '/brand_settings.json');
define('WA_MONTHLY_FREE_LIMIT', 1000);

function getBrandSettings() {
    $defaults = [
        'app_name' => 'ReachSkyline Booking',
        'business_name' => 'Reach Skyline',
        'sender_name' => 'ReachSkyline Booking',
        'sender_email' => 'booking@reachskyline.com',
        'website_url' => 'https://reachskyline.com/',
        'instagram_url' => 'https://www.instagram.com/reachskyline',
        'linkedin_url' => 'https://in.linkedin.com/company/reach-skyline',
        'facebook_url' => 'https://www.facebook.com/reachskylinedigital/',
        'youtube_url' => 'https://youtube.com/@reachskyline',
        'google_script_url' => '',
        'google_sheet_id' => '',
        'calendar_email' => '',
        'logo_file' => '',
        'password_hash' => '',
        'smtp_host' => '',
        'smtp_port' => 465,
        'smtp_user' => '',
        'smtp_pass' => '',
    ];
    if (!file_exists(WA_BRAND_SETTINGS_FILE)) {
        return $defaults;
    }
    $data = json_decode(@file_get_contents(WA_BRAND_SETTINGS_FILE), true);
    if (!is_array($data)) return $defaults;
    $appName = trim((string)($data['app_name'] ?? '')) ?: 'ReachSkyline Booking';
    return [
        'app_name' => $appName,
        'business_name' => trim((string)($data['business_name'] ?? '')) ?: $appName,
        'sender_name' => trim((string)($data['sender_name'] ?? '')) ?: $appName,
        'sender_email' => trim((string)($data['sender_email'] ?? '')) ?: 'booking@reachskyline.com',
        'website_url' => array_key_exists('website_url', $data) ? trim((string)$data['website_url']) : $defaults['website_url'],
        'instagram_url' => array_key_exists('instagram_url', $data) ? trim((string)$data['instagram_url']) : $defaults['instagram_url'],
        'linkedin_url' => array_key_exists('linkedin_url', $data) ? trim((string)$data['linkedin_url']) : $defaults['linkedin_url'],
        'facebook_url' => array_key_exists('facebook_url', $data) ? trim((string)$data['facebook_url']) : $defaults['facebook_url'],
        'youtube_url' => array_key_exists('youtube_url', $data) ? trim((string)$data['youtube_url']) : $defaults['youtube_url'],
        'google_script_url' => trim((string)($data['google_script_url'] ?? '')),
        'google_sheet_id' => extractGoogleSpreadsheetId((string)($data['google_sheet_id'] ?? '')),
        'calendar_email' => trim((string)($data['calendar_email'] ?? '')),
        'logo_file' => basename((string)($data['logo_file'] ?? '')),
        'password_hash' => (string)($data['password_hash'] ?? ''),
        'smtp_host' => trim((string)($data['smtp_host'] ?? '')),
        'smtp_port' => (int)($data['smtp_port'] ?? 465) ?: 465,
        'smtp_user' => trim((string)($data['smtp_user'] ?? '')),
        'smtp_pass' => (string)($data['smtp_pass'] ?? ''),
    ];
}

function saveBrandSettings($patch) {
    $current = getBrandSettings();
    $textKeys = [
        'app_name', 'business_name', 'sender_name', 'sender_email',
        'website_url', 'instagram_url', 'linkedin_url', 'facebook_url', 'youtube_url',
        'google_script_url', 'google_sheet_id', 'calendar_email',
        'logo_file', 'password_hash', 'smtp_host', 'smtp_user',
    ];
    foreach ($textKeys as $k) {
        if (array_key_exists($k, $patch)) {
            if ($k === 'logo_file') {
                $current[$k] = basename((string)$patch[$k]);
            } elseif ($k === 'google_sheet_id') {
                $current[$k] = extractGoogleSpreadsheetId((string)$patch[$k]);
            } else {
                $current[$k] = trim((string)$patch[$k]);
            }
        }
    }
    if (array_key_exists('smtp_port', $patch)) {
        $current['smtp_port'] = max(25, (int)$patch['smtp_port']);
    }
    if (array_key_exists('smtp_pass', $patch) && trim((string)$patch['smtp_pass']) !== '') {
        $current['smtp_pass'] = (string)$patch['smtp_pass'];
    }
    if ($current['app_name'] === '') $current['app_name'] = 'ReachSkyline Booking';
    if ($current['business_name'] === '') $current['business_name'] = $current['app_name'];
    if ($current['sender_name'] === '') $current['sender_name'] = $current['app_name'];
    if ($current['sender_email'] === '' || !filter_var($current['sender_email'], FILTER_VALIDATE_EMAIL)) {
        $current['sender_email'] = 'booking@reachskyline.com';
    }
    $current['updated_at'] = time();
    @file_put_contents(WA_BRAND_SETTINGS_FILE, json_encode($current, JSON_PRETTY_PRINT), LOCK_EX);
    return $current;
}

function buildBrandSocialLinksText($brand = null) {
    $b = is_array($brand) ? $brand : getBrandSettings();
    $lines = [];
    if (!empty($b['website_url']))   $lines[] = "🌐 Website: " . $b['website_url'];
    if (!empty($b['instagram_url'])) $lines[] = "📸 Instagram: " . $b['instagram_url'];
    if (!empty($b['linkedin_url']))  $lines[] = "💼 LinkedIn: " . $b['linkedin_url'];
    if (!empty($b['facebook_url']))  $lines[] = "📘 Facebook: " . $b['facebook_url'];
    if (!empty($b['youtube_url']))   $lines[] = "▶️ YouTube: " . $b['youtube_url'];
    return implode("\n", $lines);
}

function extractGoogleSpreadsheetId($raw) {
    $val = trim((string)$raw);
    if ($val === '') return '';
    if (preg_match('/\/spreadsheets\/d\/([a-zA-Z0-9-_]+)/', $val, $m)) {
        return $m[1];
    }
    return preg_replace('/[^a-zA-Z0-9-_]/', '', $val);
}

function getActiveGoogleSpreadsheetId() {
    $brand = getBrandSettings();
    $custom = extractGoogleSpreadsheetId($brand['google_sheet_id'] ?? '');
    return $custom !== '' ? $custom : GOOGLE_SPREADSHEET_ID;
}

function getActiveGoogleScriptUrl() {
    $brand = getBrandSettings();
    $custom = trim((string)($brand['google_script_url'] ?? ''));
    return $custom !== '' ? $custom : GOOGLE_SCRIPT_URL;
}

function getActiveCalendarEmail() {
    $brand = getBrandSettings();
    return trim((string)($brand['calendar_email'] ?? ''));
}

function verifyAdminPassword($inputPassword) {
    $brand = getBrandSettings();
    $pwd = (string)$inputPassword;
    if (!empty($brand['password_hash'])) {
        return password_verify($pwd, $brand['password_hash']);
    }
    return hash_equals(WA_INBOX_PASSWORD, $pwd);
}

function getBrandLogoUrlPath() {
    $brand = getBrandSettings();
    if (!empty($brand['logo_file']) && file_exists(SESSIONS_DIR . '/' . $brand['logo_file'])) {
        return './dashboard?asset=logo&v=' . (@filemtime(SESSIONS_DIR . '/' . $brand['logo_file']) ?: time());
    }
    return './logo.png';
}

function getAlertSettings() {
    $defaults = [
        'admin_phone' => '',
        'admin_email' => '',
        'pause_at_limit' => false,
        'notify_on_booking' => true,
    ];
    if (!file_exists(WA_ALERT_SETTINGS_FILE)) {
        return $defaults;
    }
    $data = json_decode(@file_get_contents(WA_ALERT_SETTINGS_FILE), true);
    if (!is_array($data)) return $defaults;
    return [
        'admin_phone' => preg_replace('/\D/', '', (string)($data['admin_phone'] ?? '')),
        'admin_email' => trim((string)($data['admin_email'] ?? '')),
        'pause_at_limit' => !empty($data['pause_at_limit']),
        'notify_on_booking' => !isset($data['notify_on_booking']) || !empty($data['notify_on_booking']),
    ];
}

function saveAlertSettings($input) {
    $phone = preg_replace('/\D/', '', (string)($input['admin_phone'] ?? ''));
    if (strlen($phone) === 10) {
        $phone = '91' . $phone;
    }
    $clean = [
        'admin_phone' => $phone,
        'admin_email' => trim((string)($input['admin_email'] ?? '')),
        'pause_at_limit' => !empty($input['pause_at_limit']),
        'notify_on_booking' => !isset($input['notify_on_booking']) || !empty($input['notify_on_booking']),
        'updated_at' => time(),
    ];
    @file_put_contents(WA_ALERT_SETTINGS_FILE, json_encode($clean, JSON_PRETTY_PRINT), LOCK_EX);
    return $clean;
}

function getMonthlyUsageFile($monthKey = null) {
    $mk = $monthKey ?: gmdate('Y-m');
    return SESSIONS_DIR . '/usage_' . $mk . '.json';
}

function getMonthlyUsage($monthKey = null) {
    $mk = $monthKey ?: gmdate('Y-m');
    $file = getMonthlyUsageFile($mk);
    $defaults = [
        'month' => $mk,
        'limit' => WA_MONTHLY_FREE_LIMIT,
        'service_used' => 0,
        'ad_free_used' => 0,
        'template_used' => 0,
        'alerts_sent' => [],
        'last_alert_at' => 0,
        'last_alert_status' => '',
        'updated_at' => time(),
    ];
    if (!file_exists($file)) {
        return $defaults;
    }
    $data = json_decode(@file_get_contents($file), true);
    if (!is_array($data)) return $defaults;
    return array_merge($defaults, $data);
}

function isSessionWithinAd72hWindow($session) {
    if (!is_array($session) || empty($session['ad_source_id'])) {
        return false;
    }
    $refTs = (int)($session['ad_referral_at'] ?? $session['last_user_msg_at'] ?? 0);
    if ($refTs <= 0) return false;
    return (time() - $refTs) < 259200; // 72 hours
}

function isServiceBotBlockedByLimit($session) {
    $settings = getAlertSettings();
    if (empty($settings['pause_at_limit'])) return false;
    if (isSessionWithinAd72hWindow($session)) return false;
    $usage = getMonthlyUsage();
    return ((int)($usage['service_used'] ?? 0)) >= WA_MONTHLY_FREE_LIMIT;
}

function recordOutgoingUsage($category = 'service', $phoneNumberId = WA_PHONE_NUMBER_ID) {
    $usage = getMonthlyUsage();
    if ($category === 'ad_free') {
        $usage['ad_free_used'] = ((int)$usage['ad_free_used']) + 1;
    } elseif ($category === 'template') {
        $usage['template_used'] = ((int)$usage['template_used']) + 1;
    } else {
        $usage['service_used'] = ((int)$usage['service_used']) + 1;
    }
    $usage['updated_at'] = time();

    $triggeredMilestone = null;
    if ($category === 'service') {
        $count = (int)$usage['service_used'];
        $sent = is_array($usage['alerts_sent'] ?? null) ? $usage['alerts_sent'] : [];
        foreach ([1000, 950, 800] as $m) {
            if ($count >= $m && !in_array($m, $sent, true)) {
                $triggeredMilestone = $m;
                $sent[] = $m;
                $usage['alerts_sent'] = $sent;
                break;
            }
        }
    }

    @file_put_contents(getMonthlyUsageFile($usage['month']), json_encode($usage, JSON_PRETTY_PRINT), LOCK_EX);

    if ($triggeredMilestone !== null) {
        $status = dispatchUsageLimitAlert($triggeredMilestone, $usage, $phoneNumberId);
        $usage['last_alert_at'] = time();
        $usage['last_alert_status'] = $status;
        @file_put_contents(getMonthlyUsageFile($usage['month']), json_encode($usage, JSON_PRETTY_PRINT), LOCK_EX);
    }

    return $usage;
}

function dispatchUsageLimitAlert($milestone, $usage, $phoneNumberId = WA_PHONE_NUMBER_ID) {
    $settings = getAlertSettings();
    $monthLabel = date('F Y');
    $used = (int)($usage['service_used'] ?? $milestone);

    if ($milestone >= 1000) {
        $msg = "🚨 *Reach Skyline WhatsApp Alert (100%)*\n\nMonthly *1,000 FREE Service Messages* limit for *{$monthLabel}* has been reached ({$used} / 1,000).\n\nSubsequent non-Ad replies will be billed at Meta's standard India rate (~₹0.115 + GST/msg). Click-to-WhatsApp Ad chats (72h) remain ₹0 FREE!";
        $subj = "[ALERT] WhatsApp 1,000 Free Monthly Limit Reached ({$monthLabel})";
    } else {
        $pct = round(($milestone / 1000) * 100);
        $left = max(0, 1000 - $used);
        $msg = "⚠️ *Reach Skyline WhatsApp Alert ({$pct}%)*\n\nYou have used *{$used} / 1,000* free monthly Service Messages for *{$monthLabel}* ({$left} free replies left).";
        $subj = "[Warning {$pct}%] WhatsApp {$used}/1000 Free Messages Used ({$monthLabel})";
    }

    $results = [];

    if (!empty($settings['admin_phone'])) {
        $waRes = sendUsageAlertWhatsApp($phoneNumberId, $settings['admin_phone'], $msg);
        $results[] = ($waRes['code'] >= 200 && $waRes['code'] < 300)
            ? 'WA alert sent'
            : ('WA err ' . $waRes['code']);
    }

    if (!empty($settings['admin_email']) && filter_var($settings['admin_email'], FILTER_VALIDATE_EMAIL)) {
        $brand = getBrandSettings();
        $appName = htmlspecialchars($brand['app_name'], ENT_QUOTES, 'UTF-8');
        $usedFmt = number_format($used);
        $leftFmt = number_format(max(0, 1000 - $used));
        $accent = $milestone >= 1000 ? '#dc2626' : '#d97706';
        $badgeTxt = $milestone >= 1000 ? 'LIMIT REACHED (100%)' : ('USAGE WARNING (' . round(($milestone / 1000) * 100) . '%)');
        $html = "
          <div style=\"font-family:Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
            <div style=\"background:#064e3b;color:#ffffff;padding:18px 22px;\">
              <div style=\"font-size:12px;opacity:0.85;letter-spacing:0.5px;text-transform:uppercase;\">{$appName}</div>
              <div style=\"font-size:18px;font-weight:700;margin-top:4px;\">{$badgeTxt}</div>
            </div>
            <div style=\"padding:20px 22px;color:#0f172a;font-size:14px;line-height:1.6;\">
              <p style=\"margin:0 0 12px;\">Monthly free Meta Service Messages usage for <strong>{$monthLabel}</strong>:</p>
              <div style=\"background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid {$accent};padding:12px 14px;border-radius:8px;margin-bottom:14px;\">
                <div style=\"font-size:20px;font-weight:700;color:{$accent};\">{$usedFmt} / 1,000 Used</div>
                <div style=\"font-size:12.5px;color:#475569;margin-top:2px;\">{$leftFmt} free replies remaining • Click-to-WhatsApp Ad (72h) chats remain ₹0 FREE.</div>
              </div>
              <a href=\"https://reachskyline.com/chat-session/dashboard\" style=\"display:inline-block;background:#059669;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600;font-size:13px;\">Open {$appName} Dashboard</a>
            </div>
          </div>";
        $plainText = trim(str_replace('*', '', $msg)) . "\n\nOpen Dashboard: https://reachskyline.com/chat-session/dashboard";
        $mailOk = sendBrandedHtmlEmail($settings['admin_email'], $subj, $html, $plainText);
        $errDetail = !empty($GLOBALS['WA_LAST_MAIL_ERROR']) ? (' (' . $GLOBALS['WA_LAST_MAIL_ERROR'] . ')') : '';
        $modeNote = !empty($GLOBALS['WA_LAST_MAIL_MODE']) ? (' via ' . $GLOBALS['WA_LAST_MAIL_MODE']) : '';
        $results[] = $mailOk ? ('Email sent' . $modeNote) : ('Email failed' . $errDetail);
    }

    return !empty($results) ? implode(' | ', $results) : 'Dashboard banner active (no admin phone/email set)';
}

function toPlainEmailText($htmlBody) {
    $txt = preg_replace('/<\/(p|div|tr|li|h[1-6])>/i', "\n", (string)$htmlBody);
    $txt = preg_replace('/<br\s*\/?>/i', "\n", $txt);
    $txt = preg_replace('/<\/td>/i', ': ', $txt);
    $txt = strip_tags($txt);
    $txt = html_entity_decode($txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = array_map('trim', explode("\n", $txt));
    $lines = array_values(array_filter($lines, function ($l) { return $l !== ''; }));
    return implode("\n", $lines);
}

function sendBrandedHtmlEmail($toEmail, $subject, $htmlBody, $plainTextBody = '') {
    $GLOBALS['WA_LAST_MAIL_ERROR'] = '';
    $GLOBALS['WA_LAST_MAIL_MODE'] = '';
    $brand = getBrandSettings();
    $fromName = str_replace(["\r", "\n"], '', $brand['sender_name'] ?: 'ReachSkyline Booking');
    $fromEmail = str_replace(["\r", "\n"], '', $brand['sender_email'] ?: 'booking@reachskyline.com');

    $asciiSubject = str_replace(['—', '–', '•'], ['-', '-', '|'], (string)$subject);
    $encodedSubject = preg_match('/[^\x20-\x7E]/', $asciiSubject)
        ? ('=?UTF-8?B?' . base64_encode($asciiSubject) . '?=')
        : $asciiSubject;

    $plainBody = trim((string)$plainTextBody) !== '' ? trim((string)$plainTextBody) : toPlainEmailText($htmlBody);

    // 1. Use authenticated SMTP if configured (100% Gmail/cPanel Inbox delivery with rich HTML)
    if (!empty($brand['smtp_host']) && !empty($brand['smtp_user']) && !empty($brand['smtp_pass'])) {
        $smtpErr = '';
        if (sendViaSmtpSocket($brand['smtp_host'], (int)$brand['smtp_port'], $brand['smtp_user'], $brand['smtp_pass'], $fromName, $fromEmail, $toEmail, $encodedSubject, $htmlBody, $smtpErr)) {
            $GLOBALS['WA_LAST_MAIL_MODE'] = 'SMTP (' . $brand['smtp_host'] . ')';
            return true;
        }
        $GLOBALS['WA_LAST_MAIL_ERROR'] = 'SMTP: ' . $smtpErr;
    }

    // 2. Direct Google Apps Script Gmail Delivery (0% Spam — sends directly from your authorized Google Workspace Account!)
    $activeScriptUrl = getActiveGoogleScriptUrl();
    if ($activeScriptUrl !== '') {
        $gsErr = '';
        if (sendViaGoogleAppsScript($activeScriptUrl, $fromName, $fromEmail, $toEmail, $asciiSubject, $htmlBody, $plainBody, $gsErr)) {
            $GLOBALS['WA_LAST_MAIL_MODE'] = 'Google Account Direct (0% Spam)';
            return true;
        }
        if ($GLOBALS['WA_LAST_MAIL_ERROR'] === '' && $gsErr !== '') {
            $GLOBALS['WA_LAST_MAIL_ERROR'] = 'Google Script Mail: ' . $gsErr;
        }
    }

    // 3. Shared cPanel PHP mail(): use Linux LF (\n) headers + clean text/plain + server sender
    // Matches the exact format accepted into Gmail Inbox by peace.herosite.pro without CRLF/HTML/Reply-To drops.
    $sysUser = function_exists('get_current_user') ? preg_replace('/[^a-zA-Z0-9._-]/', '', (string)@get_current_user()) : '';
    $srvHost = function_exists('gethostname') ? trim((string)@gethostname()) : '';
    $serverFromAddr = ($sysUser !== '' && $srvHost !== '' && strpos($srvHost, '.') !== false && stripos(PHP_OS, 'WIN') !== 0)
        ? "{$sysUser}@{$srvHost}"
        : '';

    $eol = (stripos(PHP_OS, 'WIN') === 0) ? "\r\n" : "\n";
    $headers = ($serverFromAddr !== '' ? "From: {$serverFromAddr}{$eol}" : '')
        . "Content-Type: text/plain; charset=UTF-8{$eol}";

    if (@mail($toEmail, $encodedSubject, $plainBody, $headers)) {
        $GLOBALS['WA_LAST_MAIL_MODE'] = $serverFromAddr !== '' ? "Server mail ({$serverFromAddr})" : 'Server PHP mail()';
        return true;
    }

    $lastErr = error_get_last();
    if ($GLOBALS['WA_LAST_MAIL_ERROR'] === '' && !empty($lastErr['message'])) {
        $GLOBALS['WA_LAST_MAIL_ERROR'] = $lastErr['message'];
    }
    return false;
}

function sendViaGoogleAppsScript($scriptUrl, $fromName, $fromEmail, $toEmail, $subject, $htmlBody, $plainBody, &$errOut) {
    $ch = curl_init($scriptUrl);
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'action' => 'SEND_EMAIL',
        'to' => $toEmail,
        'subject' => $subject,
        'htmlBody' => $htmlBody,
        'plainBody' => $plainBody,
        'fromName' => $fromName,
        'replyTo' => filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ? $fromEmail : '',
    ]));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: text/plain;charset=utf-8']);
    $res = curl_exec($ch);
    $curlErr = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($res === false) {
        $errOut = $curlErr ?: 'Request failed';
        return false;
    }
    $parsed = json_decode($res, true);
    if ($code >= 200 && $code < 300 && !empty($parsed['ok']) && !empty($parsed['emailSent'])) {
        return true;
    }
    $errOut = $parsed['error'] ?? ('Unexpected response HTTP ' . $code);
    return false;
}

function sendViaSmtpSocket($host, $port, $user, $pass, $fromName, $fromEmail, $toEmail, $encodedSubject, $htmlBody, &$errOut) {
    $proto = ($port === 465) ? 'ssl://' : 'tcp://';
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $fp = @stream_socket_client($proto . $host . ':' . $port, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $errOut = "Connect failed ({$errno}): {$errstr}";
        return false;
    }
    stream_set_timeout($fp, 8);

    $readResp = function () use ($fp) {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $out;
    };
    $sendCmd = function ($cmd, $expect) use ($fp, $readResp, &$errOut) {
        fwrite($fp, $cmd . "\r\n");
        $resp = $readResp();
        if (strpos($resp, (string)$expect) !== 0) {
            $errOut = trim($resp) ?: "Unexpected reply to {$cmd}";
            return false;
        }
        return true;
    };

    $greet = $readResp();
    if (strpos($greet, '220') !== 0) { $errOut = trim($greet); fclose($fp); return false; }
    if (!$sendCmd('EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'reachskyline.com'), '250')) { fclose($fp); return false; }

    if ($port === 587) {
        if (!$sendCmd('STARTTLS', '220')) { fclose($fp); return false; }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            $errOut = 'STARTTLS failed';
            fclose($fp);
            return false;
        }
        if (!$sendCmd('EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'reachskyline.com'), '250')) { fclose($fp); return false; }
    }

    if (!$sendCmd('AUTH LOGIN', '334')) { fclose($fp); return false; }
    if (!$sendCmd(base64_encode($user), '334')) { fclose($fp); return false; }
    if (!$sendCmd(base64_encode($pass), '235')) { fclose($fp); return false; }

    $envelopeFrom = filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : $fromEmail;
    if (!$sendCmd("MAIL FROM:<{$envelopeFrom}>", '250')) { fclose($fp); return false; }
    if (!$sendCmd("RCPT TO:<{$toEmail}>", '250')) { fclose($fp); return false; }
    if (!$sendCmd('DATA', '354')) { fclose($fp); return false; }

    $encodedFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
    $msg = "Date: " . date('r') . "\r\n"
        . "To: <{$toEmail}>\r\n"
        . "From: {$encodedFrom} <{$envelopeFrom}>\r\n"
        . "Reply-To: {$encodedFrom} <{$fromEmail}>\r\n"
        . "Subject: {$encodedSubject}\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
        . str_replace("\r\n.", "\r\n..", $htmlBody) . "\r\n.";

    if (!$sendCmd($msg, '250')) { fclose($fp); return false; }
    fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return true;
}

function sendTestAlertsNow($phoneNumberId = WA_PHONE_NUMBER_ID) {
    $settings = getAlertSettings();
    $brand = getBrandSettings();
    $usage = getMonthlyUsage();
    $used = (int)($usage['service_used'] ?? 0);
    $left = max(0, 1000 - $used);
    $monthLabel = date('F Y');
    $results = [];

    if (!empty($settings['admin_phone'])) {
        $waTxt = "✅ *{$brand['app_name']} Test Alert*\n\nAlerts are active! Current {$monthLabel} usage: *{$used} / 1,000* ({$left} free left).";
        $waRes = sendUsageAlertWhatsApp($phoneNumberId, $settings['admin_phone'], $waTxt);
        $results[] = ($waRes['code'] >= 200 && $waRes['code'] < 300) ? 'WA sent' : ('WA err ' . $waRes['code']);
    }

    if (!empty($settings['admin_email']) && filter_var($settings['admin_email'], FILTER_VALIDATE_EMAIL)) {
        $appName = htmlspecialchars($brand['app_name'], ENT_QUOTES, 'UTF-8');
        $subj = "[TEST] {$brand['app_name']} - Email & Limit Alerts Active";
        $html = "
          <div style=\"font-family:Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
            <div style=\"background:#064e3b;color:#ffffff;padding:18px 22px;\">
              <div style=\"font-size:12px;opacity:0.85;text-transform:uppercase;\">{$appName}</div>
              <div style=\"font-size:18px;font-weight:700;margin-top:4px;\">Email Alerts Verified &amp; Active</div>
            </div>
            <div style=\"padding:20px 22px;color:#0f172a;font-size:14px;line-height:1.6;\">
              <p style=\"margin:0 0 12px;\">Your email alerts from <strong>{$appName}</strong> are configured properly!</p>
              <ul style=\"margin:0 0 14px;padding-left:18px;color:#334155;\">
                <li><strong>New Appointments:</strong> Instant email with customer details &amp; Google Meet link.</li>
                <li><strong>1,000 Free Limit:</strong> Automatic alerts at 800 (80%), 950 (95%), &amp; 1,000 (100%).</li>
                <li><strong>Current Usage ({$monthLabel}):</strong> {$used} / 1,000 used ({$left} free left).</li>
              </ul>
              <a href=\"https://reachskyline.com/chat-session/dashboard\" style=\"display:inline-block;background:#059669;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600;font-size:13px;\">Open {$appName}</a>
            </div>
          </div>";
        $plainText = "{$brand['app_name']} - Email Alerts Verified & Active\n\n"
            . "Your email alerts are configured properly!\n"
            . "- New Appointments: Instant email with customer details & Google Meet link.\n"
            . "- 1,000 Free Limit: Automatic alerts at 800 (80%), 950 (95%), & 1,000 (100%).\n"
            . "- Current Usage ({$monthLabel}): {$used} / 1,000 used ({$left} free left).\n\n"
            . "Open Dashboard: https://reachskyline.com/chat-session/dashboard";
        $mailOk = sendBrandedHtmlEmail($settings['admin_email'], $subj, $html, $plainText);
        $errDetail = !empty($GLOBALS['WA_LAST_MAIL_ERROR']) ? (' (' . $GLOBALS['WA_LAST_MAIL_ERROR'] . ')') : '';
        $modeNote = !empty($GLOBALS['WA_LAST_MAIL_MODE']) ? (' via ' . $GLOBALS['WA_LAST_MAIL_MODE']) : '';
        $results[] = $mailOk ? ('Email sent' . $modeNote) : ('Email failed' . $errDetail);
    }

    return !empty($results) ? implode(' | ', $results) : 'Add an Admin Email or WhatsApp number first.';
}

function sendUsageAlertWhatsApp($phoneNumberId, $toPhone, $text) {
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages';
    $ch = curl_init($url);
    applyCurlSslCompat($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $toPhone,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $text],
    ]));
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . WA_ACCESS_TOKEN,
        'Content-Type: application/json',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body];
}

function sendAppointmentBookingEmail($booking) {
    $settings = getAlertSettings();
    if (empty($settings['notify_on_booking'])) return false;
    $toEmail = trim((string)($settings['admin_email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $brand = getBrandSettings();
    $appName = htmlspecialchars($brand['app_name'], ENT_QUOTES, 'UTF-8');
    $name = trim((string)($booking['name'] ?? 'WhatsApp Lead')) ?: 'WhatsApp Lead';
    $phone = trim((string)($booking['phone'] ?? ''));
    $industry = trim((string)($booking['industry'] ?? '')) ?: 'Not specified';
    $wfName = trim((string)($booking['workflow_name'] ?? 'Reach Skyline Qualification Funnel'));
    $slotLabel = trim((string)($booking['slot_label'] ?? ''));
    $meetLink = trim((string)($booking['meet_link'] ?? ''));

    $subj = "[New Booking] {$name} - {$slotLabel}";
    $plainBooking = "{$brand['app_name']} - New 1-on-1 Appointment Booked\n\n"
        . "Customer Name: {$name}\n"
        . "WhatsApp / Phone: +{$phone}\n"
        . "Industry: {$industry}\n"
        . "Workflow: {$wfName}\n"
        . "Booked Slot: {$slotLabel}\n"
        . "Google Meet: " . ($meetLink !== '' ? $meetLink : 'Saved in Google Calendar') . "\n\n"
        . "Open Dashboard: https://reachskyline.com/chat-session/dashboard";
    $meetHtml = $meetLink !== ''
        ? "<a href=\"" . htmlspecialchars($meetLink, ENT_QUOTES, 'UTF-8') . "\" style=\"color:#059669;font-weight:600;\">" . htmlspecialchars($meetLink, ENT_QUOTES, 'UTF-8') . "</a>"
        : "<span style=\"color:#64748b;\">Saved in Google Calendar</span>";

    $html = "
      <div style=\"font-family:Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
        <div style=\"background:#064e3b;color:#ffffff;padding:18px 22px;\">
          <div style=\"font-size:12px;opacity:0.85;text-transform:uppercase;\">{$appName}</div>
          <div style=\"font-size:18px;font-weight:700;margin-top:4px;\">New 1-on-1 Appointment Booked</div>
        </div>
        <div style=\"padding:20px 22px;color:#0f172a;font-size:14px;\">
          <table style=\"width:100%;border-collapse:collapse;\">
            <tr><td style=\"padding:8px 0;color:#64748b;width:140px;\">Customer Name</td><td style=\"padding:8px 0;font-weight:700;\">" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">WhatsApp / Phone</td><td style=\"padding:8px 0;font-weight:600;\">+" . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Industry</td><td style=\"padding:8px 0;\">" . htmlspecialchars($industry, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Workflow</td><td style=\"padding:8px 0;\">" . htmlspecialchars($wfName, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Booked Slot</td><td style=\"padding:8px 0;font-weight:700;color:#059669;\">" . htmlspecialchars($slotLabel, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Google Meet</td><td style=\"padding:8px 0;\">{$meetHtml}</td></tr>
          </table>
          <div style=\"margin-top:16px;\">
            <a href=\"https://reachskyline.com/chat-session/dashboard\" style=\"display:inline-block;background:#059669;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600;font-size:13px;\">Open {$appName}</a>
          </div>
        </div>
      </div>";
    return sendBrandedHtmlEmail($toEmail, $subj, $html, $plainBooking);
}

function sendLeadHandoverAlertEmail($leadInfo) {
    $settings = getAlertSettings();
    $toEmail = trim((string)($settings['admin_email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $brand = getBrandSettings();
    $appName = htmlspecialchars($brand['app_name'], ENT_QUOTES, 'UTF-8');
    $name = trim((string)($leadInfo['name'] ?? 'WhatsApp Lead')) ?: 'WhatsApp Lead';
    $phone = trim((string)($leadInfo['phone'] ?? ''));
    $industry = trim((string)($leadInfo['industry'] ?? '')) ?: 'Not specified';
    $wfName = trim((string)($leadInfo['workflow_name'] ?? 'Reach Skyline Qualification Funnel'));
    $actionType = trim((string)($leadInfo['action_type'] ?? 'Call Requested'));
    $userNote = trim((string)($leadInfo['user_text'] ?? ''));

    $subj = "[{$actionType}] {$name} (+{$phone}) needs your reply";
    $plain = "{$brand['app_name']} - Lead Handover Alert ({$actionType})\n\n"
        . "Customer Name: {$name}\n"
        . "WhatsApp / Phone: +{$phone}\n"
        . "Request Type: {$actionType}\n"
        . "Industry: {$industry}\n"
        . "Workflow: {$wfName}\n"
        . ($userNote !== '' ? "Last Tap / Message: {$userNote}\n" : '')
        . "Bot Status: Auto-Paused for Human Reply\n\n"
        . "Reply in Live Chat Inbox: https://reachskyline.com/chat-session/dashboard";

    $html = "
      <div style=\"font-family:Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
        <div style=\"background:#0f172a;color:#ffffff;padding:18px 22px;\">
          <div style=\"font-size:12px;opacity:0.85;text-transform:uppercase;\">{$appName} • Human Handover</div>
          <div style=\"font-size:18px;font-weight:700;margin-top:4px;\">" . htmlspecialchars($actionType, ENT_QUOTES, 'UTF-8') . " on WhatsApp</div>
        </div>
        <div style=\"padding:20px 22px;color:#0f172a;font-size:14px;\">
          <p style=\"margin:0 0 14px;color:#334155;line-height:1.5;\">A WhatsApp lead tapped <strong>" . htmlspecialchars($userNote ?: $actionType, ENT_QUOTES, 'UTF-8') . "</strong>. The automated bot has been paused for this contact so your team can call or reply directly.</p>
          <table style=\"width:100%;border-collapse:collapse;\">
            <tr><td style=\"padding:8px 0;color:#64748b;width:140px;\">Customer Name</td><td style=\"padding:8px 0;font-weight:700;\">" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">WhatsApp / Phone</td><td style=\"padding:8px 0;font-weight:600;\">+" . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Request Type</td><td style=\"padding:8px 0;font-weight:700;color:#d97706;\">" . htmlspecialchars($actionType, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Industry</td><td style=\"padding:8px 0;\">" . htmlspecialchars($industry, ENT_QUOTES, 'UTF-8') . "</td></tr>
            <tr><td style=\"padding:8px 0;color:#64748b;\">Workflow</td><td style=\"padding:8px 0;\">" . htmlspecialchars($wfName, ENT_QUOTES, 'UTF-8') . "</td></tr>
          </table>
          <div style=\"margin-top:16px;\">
            <a href=\"https://reachskyline.com/chat-session/dashboard\" style=\"display:inline-block;background:#059669;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600;font-size:13px;\">Open Chat Inbox</a>
          </div>
        </div>
      </div>";
    return sendBrandedHtmlEmail($toEmail, $subj, $html, $plain);
}
?>
