<?php
/**
 * Reach Skyline — WhatsApp Studio: Live Team Inbox + No-Code Multi-Workflow Builder
 * URL: https://reachskyline.com/chat-session/wa-inbox.php
 */

session_start();
require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-workflows.php';

// ==================== AUTHENTICATION ====================
$loginError = '';
if (isset($_GET['logout'])) {
    $_SESSION['rs_wa_inbox_auth'] = false;
    session_destroy();
    header('Location: wa-inbox.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['inbox_password'])) {
    if (hash_equals(WA_INBOX_PASSWORD, (string)$_POST['inbox_password'])) {
        $_SESSION['rs_wa_inbox_auth'] = true;
        header('Location: wa-inbox.php');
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
        $limit = 150;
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
            $bizName = (string)($data['profile']['businessName'] ?? '');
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
            $windowSecondsLeft = max(0, ($lastUserAt + 86400) - time());

            $chats[] = [
                'phone_key' => $phoneKey,
                'phone' => $phone,
                'name' => $name,
                'businessName' => $bizName,
                'designation' => $designation,
                'workflow_id' => $wfId,
                'workflow_name' => $wfName,
                'step' => $data['step'] ?? 'start',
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

        echo json_encode([
            'ok' => true,
            'total_leads' => $totalLeads,
            'completed_leads' => $completedLeads,
            'chats' => $chats,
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
        $windowSecondsLeft = max(0, ($lastUserAt + 86400) - time());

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

        $cleanSteps = [];
        $rawSteps = is_array($wf['steps'] ?? null) ? $wf['steps'] : [];
        foreach ($rawSteps as $idx => $s) {
            $sId = preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string)($s['id'] ?? '')));
            if ($sId === '') $sId = 'step_' . ($idx + 1) . '_' . substr(md5(uniqid('', true)), 0, 4);
            $sType = in_array($s['type'] ?? '', ['text', 'buttons', 'list', 'complete'], true)
                ? $s['type']
                : 'text';

            $cleanOpts = [];
            if ($sType === 'buttons' || $sType === 'list') {
                $maxOpts = $sType === 'buttons' ? 3 : 10;
                foreach (array_slice($s['options'] ?? [], 0, $maxOpts) as $oIdx => $o) {
                    $oId = preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string)($o['id'] ?? '')));
                    if ($oId === '') $oId = $sId . '_opt_' . ($oIdx + 1);
                    $cleanOpts[] = [
                        'id' => $oId,
                        'title' => trim((string)($o['title'] ?? 'Option')),
                        'desc' => trim((string)($o['desc'] ?? '')),
                        'value' => trim((string)($o['value'] ?? $o['title'] ?? 'Option')),
                        'reaction' => trim((string)($o['reaction'] ?? '')),
                        'next_step' => trim((string)($o['next_step'] ?? '')),
                    ];
                }
            }

            $cleanSteps[] = [
                'id' => $sId,
                'title' => trim((string)($s['title'] ?? ('Step ' . ($idx + 1)))),
                'type' => $sType,
                'save_to' => trim((string)($s['save_to'] ?? ('qualification.' . $sId))),
                'min_length' => max(1, (int)($s['min_length'] ?? 2)),
                'message' => trim((string)($s['message'] ?? '')),
                'reaction' => trim((string)($s['reaction'] ?? '')),
                'button_label' => trim((string)($s['button_label'] ?? 'Choose Option')),
                'section_title' => trim((string)($s['section_title'] ?? 'Options')),
                'options' => $cleanOpts,
                'next_step' => trim((string)($s['next_step'] ?? '')),
                'cta_label' => trim((string)($s['cta_label'] ?? '')),
                'cta_url' => trim((string)($s['cta_url'] ?? '')),
                'include_social' => !empty($s['include_social']),
            ];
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

        $newRecord = [
            'id' => $wfId,
            'name' => trim((string)$wf['name']),
            'description' => trim((string)($wf['description'] ?? '')),
            'enabled' => !isset($wf['enabled']) || !empty($wf['enabled']),
            'is_default' => $isDefault,
            'keywords' => $cleanKeywords,
            'ad_ids' => $cleanAdIds,
            'created_at' => (int)($wf['created_at'] ?? time()),
            'updated_at' => time(),
            'steps' => $cleanSteps,
        ];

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

        // Ensure at least one workflow is default
        $hasDefault = false;
        foreach ($workflows as $item) {
            if (!empty($item['is_default'])) { $hasDefault = true; break; }
        }
        if (!$hasDefault && !empty($workflows)) {
            $workflows[0]['is_default'] = true;
        }

        saveWorkflows($workflows);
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
  <link rel="icon" type="image/png" href="./logo.png" />
  <title>Reach Skyline | WhatsApp Studio &amp; Live Inbox</title>
  <style>
    :root {
      --bg: #070707;
      --panel: #101010;
      --panel-2: #171717;
      --border: rgba(211, 156, 18, 0.25);
      --gold: #d39c12;
      --gold-soft: rgba(211, 156, 18, 0.14);
      --text: #f5f5f5;
      --muted: #9a9a9a;
      --green: #22c55e;
      --danger: #f43f5e;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Inter, Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      height: 100dvh;
      overflow: hidden;
      display: flex;
      flex-direction: column;
    }
    button, input, select, textarea { font-family: inherit; }

    /* Login */
    .login-wrap { height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 16px; }
    .login-card {
      width: 100%; max-width: 380px; background: var(--panel);
      border: 1px solid rgba(211, 156, 18, 0.4); border-radius: 16px;
      padding: 28px 24px; text-align: center; box-shadow: 0 0 50px -15px rgba(211, 156, 18, 0.3);
    }
    .login-card img { height: 48px; margin-bottom: 14px; }
    .login-card h1 { font-size: 20px; margin-bottom: 6px; }
    .login-card p { font-size: 13px; color: var(--muted); margin-bottom: 20px; }
    .login-card input {
      width: 100%; padding: 12px 14px; border-radius: 10px; background: #000;
      border: 1px solid rgba(211, 156, 18, 0.4); color: #fff; font-size: 14px; margin-bottom: 12px; outline: none;
    }
    .login-card input:focus { border-color: var(--gold); }
    .login-card button {
      width: 100%; padding: 12px; border: none; border-radius: 10px; background: var(--gold);
      color: #000; font-weight: 700; font-size: 14px; cursor: pointer;
    }
    .err { color: var(--danger); font-size: 12px; margin-bottom: 10px; }

    /* Top Studio Nav */
    .topbar {
      height: 56px; flex-shrink: 0; background: #0c0c0c; border-bottom: 1px solid var(--border);
      padding: 0 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px;
    }
    .brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .brand img { height: 30px; }
    .brand-title { font-size: 14px; font-weight: 700; color: #fff; white-space: nowrap; }
    .brand-sub { font-size: 11px; color: var(--gold); white-space: nowrap; }
    .nav-tabs { display: flex; align-items: center; gap: 6px; overflow-x: auto; }
    .nav-tab {
      background: transparent; color: var(--muted); border: 1px solid transparent;
      border-radius: 9px; padding: 7px 12px; font-size: 12.5px; font-weight: 600;
      cursor: pointer; white-space: nowrap; transition: 0.15s;
    }
    .nav-tab:hover { color: #fff; background: #181818; }
    .nav-tab.active { background: var(--gold-soft); color: var(--gold); border-color: rgba(211,156,18,0.45); }
    .tab-pill {
      display: inline-block; background: rgba(211,156,18,0.25); color: var(--gold);
      border-radius: 999px; padding: 1px 7px; font-size: 11px; margin-left: 5px;
    }
    .logout-btn {
      font-size: 11.5px; color: var(--muted); text-decoration: none;
      border: 1px solid #333; padding: 6px 11px; border-radius: 8px; white-space: nowrap;
    }
    .logout-btn:hover { color: #fff; border-color: var(--gold); }

    /* View Containers */
    .view-panel { flex: 1; min-height: 0; display: none; }
    .view-panel.active { display: flex; }

    /* === VIEW 1: LIVE INBOX === */
    .inbox-app { display: flex; width: 100%; height: 100%; }
    .sidebar {
      width: 340px; min-width: 290px; background: var(--panel); border-right: 1px solid var(--border);
      display: flex; flex-direction: column; height: 100%;
    }
    .search-box { padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.06); display: flex; flex-direction: column; gap: 7px; }
    .search-box input, .search-box select {
      width: 100%; padding: 8px 11px; border-radius: 8px; border: 1px solid #2a2a2a;
      background: #000; color: #fff; font-size: 12.5px; outline: none;
    }
    .search-box input:focus, .search-box select:focus { border-color: var(--gold); }
    .chat-list { flex: 1; overflow-y: auto; }
    .chat-item { padding: 12px 14px; border-bottom: 1px solid rgba(255,255,255,0.05); cursor: pointer; transition: 0.15s; }
    .chat-item:hover { background: rgba(211, 156, 18, 0.08); }
    .chat-item.active { background: rgba(211, 156, 18, 0.16); border-left: 3px solid var(--gold); }
    .chat-item-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 3px; gap: 8px; }
    .chat-name { font-weight: 600; font-size: 13.5px; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .chat-time { font-size: 10.5px; color: var(--muted); flex-shrink: 0; }
    .chat-sub { font-size: 11.5px; color: var(--gold); margin-bottom: 4px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .chat-preview { font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .badge-row { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; }
    .badge { font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 999px; }
    .badge-done { background: rgba(34,197,94,0.16); color: #4ade80; border: 1px solid rgba(34,197,94,0.35); }
    .badge-prog { background: var(--gold-soft); color: var(--gold); border: 1px solid rgba(211,156,18,0.35); }
    .badge-paused { background: rgba(249,115,22,0.18); color: #fb923c; border: 1px solid rgba(249,115,22,0.4); }
    .badge-wf { background: #1e1e1e; color: #ccc; border: 1px solid #333; font-weight: 500; }

    .main { flex: 1; display: flex; flex-direction: column; background: #0b0b0b; height: 100%; min-width: 0; }
    .empty-state { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; color: var(--muted); gap: 10px; padding: 24px; text-align: center; }
    .main-header { padding: 11px 16px; background: var(--panel); border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .header-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .back-btn { display: none; background: #1d1d1d; color: #fff; border: 1px solid #333; border-radius: 8px; padding: 6px 10px; font-size: 13px; cursor: pointer; }
    .header-actions { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; }
    .action-btn {
      background: #181818; color: #e5e5e5; border: 1px solid #333; border-radius: 8px;
      padding: 6px 10px; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 5px;
    }
    .action-btn:hover { border-color: var(--gold); color: var(--gold); }
    .action-btn.paused { background: rgba(249,115,22,0.18); border-color: #fb923c; color: #fb923c; }

    .summary-drawer { display: none; background: #12100a; border-bottom: 1px solid var(--border); padding: 12px 16px; font-size: 12px; max-height: 220px; overflow-y: auto; }
    .summary-drawer.open { display: block; }
    .summary-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(175px, 1fr)); gap: 8px; }
    .summary-cell { background: #0a0a0a; border: 1px solid rgba(211,156,18,0.2); border-radius: 8px; padding: 7px 10px; }
    .summary-label { font-size: 10px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.4px; }
    .summary-val { font-size: 12px; color: #fff; font-weight: 600; margin-top: 2px; word-break: break-word; }

    .messages { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 10px; background-image: radial-gradient(rgba(211, 156, 18, 0.07) 1px, transparent 0); background-size: 20px 20px; }
    .msg-row { display: flex; flex-direction: column; max-width: 78%; }
    .msg-row.in { align-self: flex-start; }
    .msg-row.out { align-self: flex-end; }
    .msg-bubble { padding: 10px 13px; border-radius: 13px; font-size: 13.5px; line-height: 1.48; white-space: pre-wrap; word-break: break-word; }
    .msg-row.in .msg-bubble { background: #1a1a1a; border: 1px solid #2b2b2b; color: #f5f5f5; border-top-left-radius: 4px; }
    .msg-row.out.bot .msg-bubble { background: #1b1609; border: 1px solid rgba(211, 156, 18, 0.35); color: #fef3c7; border-top-right-radius: 4px; }
    .msg-row.out.team .msg-bubble { background: #d39c12; color: #000; font-weight: 500; border-top-right-radius: 4px; }
    .msg-meta { font-size: 10px; color: var(--muted); margin-top: 3px; padding: 0 4px; }
    .msg-row.out .msg-meta { text-align: right; }
    .msg-options { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 7px; }
    .msg-opt-chip { font-size: 11px; padding: 3px 8px; border-radius: 999px; background: rgba(211, 156, 18, 0.14); border: 1px solid rgba(211, 156, 18, 0.35); color: #f5d061; }

    .composer-wrap { background: var(--panel); border-top: 1px solid var(--border); padding: 10px 14px; }
    .window-bar { font-size: 11px; margin-bottom: 8px; display: flex; align-items: center; justify-content: space-between; color: var(--muted); }
    .window-open { color: #4ade80; font-weight: 600; }
    .window-closed { color: #fb923c; font-weight: 600; }
    .composer { display: flex; gap: 8px; }
    .composer input { flex: 1; padding: 10px 14px; border-radius: 10px; background: #000; border: 1px solid rgba(211,156,18,0.35); color: #fff; font-size: 13.5px; outline: none; }
    .composer input:focus { border-color: var(--gold); }
    .composer button { padding: 10px 18px; border-radius: 10px; border: none; background: var(--gold); color: #000; font-weight: 700; font-size: 13.5px; cursor: pointer; }
    .composer button:disabled { opacity: 0.45; cursor: not-allowed; }
    .send-status { font-size: 11px; color: var(--danger); margin-top: 5px; }

    /* === VIEW 2 & 3: WORKFLOWS & FLOW EDITOR === */
    .studio-scroll { width: 100%; height: 100%; overflow-y: auto; padding: 20px; }
    .studio-container { max-width: 1120px; margin: 0 auto; space-y: 18px; }
    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 20px; }
    .kpi-card { background: var(--panel); border: 1px solid var(--border); border-radius: 13px; padding: 14px 16px; }
    .kpi-label { font-size: 11px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.5px; }
    .kpi-val { font-size: 26px; font-weight: 800; color: var(--gold); margin-top: 4px; }

    .section-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; flex-wrap: wrap; }
    .btn-gold { background: var(--gold); color: #000; border: none; border-radius: 9px; padding: 9px 15px; font-weight: 700; font-size: 13px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
    .btn-gold:hover { background: #e5b126; }
    .btn-dark { background: #191919; color: #e5e5e5; border: 1px solid #333; border-radius: 9px; padding: 7px 12px; font-weight: 600; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; }
    .btn-dark:hover { border-color: var(--gold); color: var(--gold); }
    .btn-danger { background: rgba(244,63,94,0.12); color: #fb7185; border: 1px solid rgba(244,63,94,0.35); border-radius: 9px; padding: 7px 12px; font-weight: 600; font-size: 12px; cursor: pointer; }

    .wf-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(330px, 1fr)); gap: 14px; }
    .wf-card { background: var(--panel); border: 1px solid var(--border); border-radius: 14px; padding: 16px; display: flex; flex-direction: column; gap: 12px; }
    .wf-card-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .wf-name { font-size: 16px; font-weight: 700; color: #fff; }
    .wf-desc { font-size: 12px; color: var(--muted); margin-top: 3px; line-height: 1.4; }
    .wf-meta-row { display: flex; flex-wrap: wrap; gap: 6px; font-size: 11px; }
    .wf-link-box { background: #000; border: 1px solid #2a2a2a; border-radius: 8px; padding: 8px 10px; display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 11.5px; color: #ccc; }
    .wf-link-box span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .wf-actions { display: flex; flex-wrap: wrap; gap: 7px; padding-top: 6px; border-top: 1px solid rgba(255,255,255,0.07); }

    /* Flow Editor */
    .editor-top { position: sticky; top: 0; z-index: 20; background: #0d0d0d; border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .card-box { background: var(--panel); border: 1px solid var(--border); border-radius: 14px; padding: 16px; margin-bottom: 14px; }
    .form-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 12px; }
    .field-label { display: block; font-size: 11.5px; color: var(--muted); margin-bottom: 5px; font-weight: 600; }
    .field-input, .field-textarea, .field-select {
      width: 100%; background: #000; border: 1px solid #2e2e2e; color: #fff;
      border-radius: 8px; padding: 8px 11px; font-size: 13px; outline: none;
    }
    .field-input:focus, .field-textarea:focus, .field-select:focus { border-color: var(--gold); }
    .field-textarea { min-height: 76px; resize: vertical; line-height: 1.45; }

    .step-card { background: var(--panel); border: 1px solid rgba(211,156,18,0.3); border-radius: 14px; padding: 15px; margin-bottom: 12px; }
    .step-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; flex-wrap: wrap; padding-bottom: 10px; border-bottom: 1px solid rgba(255,255,255,0.06); }
    .step-num { background: var(--gold); color: #000; font-weight: 800; font-size: 11px; padding: 3px 9px; border-radius: 999px; }
    .var-chips { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 5px; }
    .var-chip { font-size: 11px; background: #191919; color: var(--gold); border: 1px solid rgba(211,156,18,0.3); border-radius: 6px; padding: 2px 7px; cursor: pointer; }
    .opt-card { background: #0b0b0b; border: 1px solid #262626; border-radius: 10px; padding: 10px; margin-top: 8px; }
    .opt-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 8px; }
    .toast { position: fixed; bottom: 18px; right: 18px; z-index: 99; background: #141414; border: 1px solid var(--gold); color: #fff; padding: 10px 16px; border-radius: 10px; font-size: 13px; font-weight: 600; box-shadow: 0 10px 30px rgba(0,0,0,0.6); display: none; }

    @media (max-width: 768px) {
      .brand-sub { display: none; }
      .sidebar { width: 100%; min-width: 0; }
      .main { display: none; width: 100%; }
      .inbox-app.chat-open .sidebar { display: none; }
      .inbox-app.chat-open .main { display: flex; }
      .back-btn { display: inline-flex; }
      .msg-row { max-width: 88%; }
      .studio-scroll { padding: 12px; }
    }
  </style>
</head>
<body>
<?php if (!$isAuthenticated): ?>
  <div class="login-wrap">
    <form method="POST" class="login-card">
      <img src="./logo.png" alt="Reach Skyline" />
      <h1>Reach Skyline WhatsApp Studio</h1>
      <p>View live chats, manage multiple workflows, and edit bot questions anytime.</p>
      <?php if ($loginError): ?>
        <div class="err"><?= htmlspecialchars($loginError) ?></div>
      <?php endif; ?>
      <input type="password" name="inbox_password" placeholder="Enter Studio Password" autofocus required />
      <button type="submit">Unlock Studio</button>
    </form>
  </div>
<?php else: ?>
  <!-- TOP NAVIGATION -->
  <header class="topbar">
    <div class="brand">
      <img src="./logo.png" alt="Reach Skyline" />
      <div>
        <div class="brand-title">WhatsApp Studio</div>
        <div class="brand-sub">+91 79044 49342 • Live</div>
      </div>
    </div>

    <nav class="nav-tabs">
      <button type="button" class="nav-tab active" data-tab="inbox" onclick="switchTab('inbox')">
        💬 Live Inbox <span class="tab-pill" id="navLeadsCount">0</span>
      </button>
      <button type="button" class="nav-tab" data-tab="workflows" onclick="switchTab('workflows')">
        ⚡ Workflows <span class="tab-pill" id="navWfCount">0</span>
      </button>
      <button type="button" class="nav-tab" data-tab="entry" onclick="switchTab('entry')">
        👋 Entry &amp; Links
      </button>
      <button type="button" class="nav-tab" data-tab="editor" id="navEditorTab" style="display:none;" onclick="switchTab('editor')">
        🛠️ Flow Editor
      </button>
    </nav>

    <a href="?logout=1" class="logout-btn">Logout</a>
  </header>

  <!-- TAB 1: LIVE INBOX -->
  <div class="view-panel active" id="panel-inbox">
    <div class="inbox-app" id="appRoot">
      <aside class="sidebar">
        <div class="search-box">
          <input type="text" id="searchInput" placeholder="Search name, company, or phone..." />
          <select id="wfFilterSelect">
            <option value="">All Workflows</option>
          </select>
        </div>
        <div class="chat-list" id="chatList"></div>
      </aside>

      <section class="main">
        <div class="empty-state" id="emptyState">
          <img src="./logo.png" alt="Reach Skyline" style="height: 52px; opacity: 0.85;" />
          <h2 style="color:#fff;font-size:18px;">Reach Skyline Live Inbox</h2>
          <p style="max-width:360px;font-size:13px;">Select any customer on the left to view their WhatsApp chat, workflow answers, or reply manually.</p>
        </div>

        <div id="activeChatWrap" style="display:none; flex-direction:column; height:100%;">
          <div class="main-header">
            <div class="header-left">
              <button type="button" class="back-btn" id="backBtn">← Back</button>
              <div style="min-width:0;">
                <div style="font-weight:700;font-size:15px;color:#fff;" id="activeName"></div>
                <div style="font-size:12px;color:var(--gold);" id="activeSub"></div>
              </div>
            </div>
            <div class="header-actions">
              <a href="#" class="action-btn" id="callBtn">📞 Call</a>
              <button type="button" class="action-btn" id="toggleSummaryBtn">📋 Lead Answers</button>
              <button type="button" class="action-btn" id="toggleBotBtn">🤖 Bot Active</button>
            </div>
          </div>

          <div class="summary-drawer" id="summaryDrawer"></div>
          <div class="messages" id="messagesList"></div>

          <div class="composer-wrap">
            <div class="window-bar">
              <span id="windowStatus"></span>
              <span style="font-size:11px;color:#777;">Auto-syncing every 4s</span>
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

  <!-- TAB 2: WORKFLOWS OVERVIEW -->
  <div class="view-panel" id="panel-workflows">
    <div class="studio-scroll">
      <div class="studio-container">
        <div class="kpi-grid">
          <div class="kpi-card">
            <div class="kpi-label">Total Workflows</div>
            <div class="kpi-val" id="kpiTotalWf">0</div>
          </div>
          <div class="kpi-card">
            <div class="kpi-label">Active Workflows</div>
            <div class="kpi-val" id="kpiActiveWf">0</div>
          </div>
          <div class="kpi-card">
            <div class="kpi-label">Total WhatsApp Chats</div>
            <div class="kpi-val" id="kpiTotalLeads">0</div>
          </div>
          <div class="kpi-card">
            <div class="kpi-label">Completed Flows</div>
            <div class="kpi-val" id="kpiCompletedLeads">0</div>
          </div>
        </div>

        <div class="section-head">
          <div>
            <h2 style="font-size:19px;">Your WhatsApp Workflows</h2>
            <p style="font-size:12.5px;color:var(--muted);margin-top:2px;">Edit any question, option, reaction, or add new workflows anytime — changes go live immediately without touching code.</p>
          </div>
          <button type="button" class="btn-gold" onclick="createNewWorkflow()">+ Create New Workflow</button>
        </div>

        <div class="wf-grid" id="workflowsGrid"></div>
      </div>
    </div>
  </div>

  <!-- TAB 3: DEFAULT ENTRY LINKS & ICE BREAKERS -->
  <div class="view-panel" id="panel-entry">
    <div class="studio-scroll">
      <div class="studio-container" style="max-width:780px;">
        <div class="card-box">
          <h2 style="font-size:18px;margin-bottom:6px;">1. Pre-Filled "Hi" WhatsApp Links</h2>
          <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">Share these links on your Website, Instagram Bio, Email, or QR Codes. When users tap, <strong>"Hi" is already typed</strong> inside their WhatsApp message box — they only tap Send!</p>

          <label class="field-label">Default Qualification Link (Pre-filled "Hi")</label>
          <div class="wf-link-box" style="margin-bottom:10px;">
            <span id="defaultWaLink">https://wa.me/917904449342?text=Hi</span>
            <button type="button" class="btn-gold" style="padding:6px 12px;font-size:12px;" onclick="copyText('https://wa.me/917904449342?text=Hi')">Copy Link</button>
          </div>

          <label class="field-label">Custom Branded Pre-fill Link</label>
          <div class="wf-link-box">
            <span>https://wa.me/917904449342?text=Hi%2C%20I%20would%20like%20to%20connect%20with%20Reach%20Skyline</span>
            <button type="button" class="btn-dark" onclick="copyText('https://wa.me/917904449342?text=Hi%2C%20I%20would%20like%20to%20connect%20with%20Reach%20Skyline')">Copy Link</button>
          </div>
        </div>

        <div class="card-box">
          <h2 style="font-size:18px;margin-bottom:6px;">2. WhatsApp Ice Breakers (1-Tap Start Inside Chat)</h2>
          <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">Even if someone saves <strong>+91 79044 49342</strong> directly without a link, WhatsApp displays up to 4 clickable starter buttons inside an empty chat! <em>(No emojis allowed by Meta; max 80 chars each.)</em></p>

          <div style="margin-bottom:12px;">
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">
              <input type="checkbox" id="ibWelcomeCheck" checked />
              <span>Enable Auto-Welcome trigger when someone opens a brand-new chat</span>
            </label>
          </div>

          <div class="form-grid-2" style="margin-bottom:14px;">
            <div>
              <label class="field-label">Ice Breaker 1</label>
              <input type="text" id="ibPrompt1" class="field-input" maxlength="80" value="Hi, let's connect with Reach Skyline" />
            </div>
            <div>
              <label class="field-label">Ice Breaker 2 (Optional)</label>
              <input type="text" id="ibPrompt2" class="field-input" maxlength="80" placeholder="e.g. I want to book a 1-on-1 discovery call" />
            </div>
            <div>
              <label class="field-label">Ice Breaker 3 (Optional)</label>
              <input type="text" id="ibPrompt3" class="field-input" maxlength="80" placeholder="Optional starter prompt" />
            </div>
            <div>
              <label class="field-label">Ice Breaker 4 (Optional)</label>
              <input type="text" id="ibPrompt4" class="field-input" maxlength="80" placeholder="Optional starter prompt" />
            </div>
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <button type="button" class="btn-gold" onclick="saveIceBreakers()">💾 Save Ice Breakers to Live Number</button>
            <button type="button" class="btn-dark" onclick="loadIceBreakers()">🔄 Load Current Settings</button>
          </div>
          <p id="ibStatusMsg" style="font-size:12px;color:var(--gold);margin-top:10px;"></p>
        </div>
      </div>
    </div>
  </div>

  <!-- TAB 4: VISUAL WORKFLOW & QUESTION EDITOR -->
  <div class="view-panel" id="panel-editor">
    <div class="studio-scroll">
      <div class="studio-container">
        <div class="editor-top">
          <div style="display:flex;align-items:center;gap:10px;">
            <button type="button" class="btn-dark" onclick="switchTab('workflows')">← All Workflows</button>
            <div>
              <div style="font-weight:700;font-size:15px;" id="editorHeading">Edit Workflow</div>
              <div style="font-size:11.5px;color:var(--muted);" id="editorSub">Edit questions, options, reactions &amp; branching</div>
            </div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="btn-dark" onclick="addEditorStep('list')">+ Add Question</button>
            <button type="button" class="btn-dark" onclick="addEditorStep('complete')">+ Add Final Card</button>
            <button type="button" class="btn-gold" id="saveWfBtn" onclick="saveCurrentWorkflow()">💾 Save &amp; Publish Live</button>
          </div>
        </div>

        <!-- Workflow Settings -->
        <div class="card-box">
          <h3 style="font-size:14px;color:var(--gold);margin-bottom:10px;">Workflow Trigger Settings</h3>
          <div class="form-grid-2">
            <div>
              <label class="field-label">Workflow Name *</label>
              <input type="text" id="wfNameInput" class="field-input" />
            </div>
            <div>
              <label class="field-label">Short Description</label>
              <input type="text" id="wfDescInput" class="field-input" />
            </div>
            <div>
              <label class="field-label">Trigger Keywords (comma-separated, e.g. hi, audit, pricing)</label>
              <input type="text" id="wfKeywordsInput" class="field-input" placeholder="hi, hello, audit" />
            </div>
            <div>
              <label class="field-label">Meta Ad IDs (Optional, comma-separated referral source IDs)</label>
              <input type="text" id="wfAdIdsInput" class="field-input" placeholder="120214567890..." />
            </div>
          </div>
        </div>

        <!-- Ordered Steps -->
        <div id="editorStepsContainer"></div>

        <div style="display:flex;justify-content:center;gap:10px;padding:12px 0 28px;">
          <button type="button" class="btn-dark" onclick="addEditorStep('list')">+ Add Question Step</button>
          <button type="button" class="btn-dark" onclick="addEditorStep('complete')">+ Add Final Thank You Step</button>
          <button type="button" class="btn-gold" onclick="saveCurrentWorkflow()">💾 Save &amp; Publish Live</button>
        </div>
      </div>
    </div>
  </div>

  <div class="toast" id="toastEl"></div>

  <script>
    let allChats = [];
    let totalLeadsCount = 0;
    let completedLeadsCount = 0;
    let activePhoneKey = null;
    let activeChatDetail = null;
    let lastMessageCount = 0;
    let searchDebounceTimer = null;

    let allWorkflows = [];
    let workflowStats = {};
    let waPhoneDisplay = '917904449342';
    let editingWorkflow = null;

    const appRoot = document.getElementById('appRoot');
    const chatListEl = document.getElementById('chatList');
    const searchInput = document.getElementById('searchInput');
    const wfFilterSelect = document.getElementById('wfFilterSelect');
    const emptyState = document.getElementById('emptyState');
    const activeChatWrap = document.getElementById('activeChatWrap');
    const activeNameEl = document.getElementById('activeName');
    const activeSubEl = document.getElementById('activeSub');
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
      navigator.clipboard?.writeText(txt).then(() => showToast('✅ Copied to clipboard!'));
    }

    function switchTab(tabName) {
      document.querySelectorAll('.nav-tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tabName));
      document.querySelectorAll('.view-panel').forEach(p => p.classList.toggle('active', p.id === 'panel-' + tabName));
      if (tabName === 'workflows') fetchWorkflows();
      if (tabName === 'entry') loadIceBreakers();
    }

    function esc(str) {
      return String(str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function formatWaText(str) {
      let html = esc(str);
      html = html.replace(/\*([^*]+)\*/g, '<strong>$1</strong>');
      html = html.replace(/_([^_]+)_/g, '<em>$1</em>');
      html = html.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" style="color:#f5d061;text-decoration:underline;">$1</a>');
      return html;
    }

    function formatTime(ts) {
      if (!ts) return '';
      return new Date(ts * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    // ==================== LIVE INBOX LOGIC ====================
    function renderChatList() {
      document.getElementById('navLeadsCount').textContent = totalLeadsCount;
      document.getElementById('kpiTotalLeads').textContent = totalLeadsCount;
      document.getElementById('kpiCompletedLeads').textContent = completedLeadsCount;

      if (!allChats.length) {
        chatListEl.innerHTML = '<div style="padding:24px;text-align:center;color:#777;font-size:13px;">No matching WhatsApp chats found.</div>';
        return;
      }

      chatListEl.innerHTML = allChats.map(c => {
        const isActive = c.phone_key === activePhoneKey;
        const statusBadge = c.bot_paused
          ? '<span class="badge badge-paused">⏸ Bot Paused</span>'
          : (c.step === 'completed'
            ? '<span class="badge badge-done">✓ Completed</span>'
            : `<span class="badge badge-prog">● ${esc(c.step)}</span>`);
        const wfBadge = c.workflow_name ? `<span class="badge badge-wf">${esc(c.workflow_name)}</span>` : '';
        const sub = [c.businessName, c.designation, '+' + c.phone].filter(Boolean).join(' • ');
        return `
          <div class="chat-item ${isActive ? 'active' : ''}" onclick="selectChat('${c.phone_key}')">
            <div class="chat-item-top">
              <div class="chat-name">${esc(c.name)}</div>
              <div class="chat-time">${formatTime(c.updated_at)}</div>
            </div>
            <div class="chat-sub">${esc(sub)}</div>
            <div class="chat-preview">${c.last_dir === 'out' ? 'You: ' : ''}${esc(c.last_message)}</div>
            <div class="badge-row">${statusBadge}${wfBadge}</div>
          </div>
        `;
      }).join('');
    }

    function renderActiveChat(scrollIfNew = false) {
      const chat = activeChatDetail;
      if (!chat || chat.phone_key !== activePhoneKey) return;

      emptyState.style.display = 'none';
      activeChatWrap.style.display = 'flex';
      activeNameEl.textContent = chat.name;
      activeSubEl.textContent = [chat.businessName, chat.designation, '+' + chat.phone, chat.workflow_name].filter(Boolean).join(' • ');
      callBtn.href = 'tel:+' + chat.phone;

      toggleBotBtn.textContent = chat.bot_paused ? '⏸️ Bot Paused (Resume)' : '🤖 Bot Active (Pause)';
      toggleBotBtn.className = 'action-btn' + (chat.bot_paused ? ' paused' : '');

      if (chat.window_seconds_left > 0) {
        const hrs = Math.ceil(chat.window_seconds_left / 3600);
        windowStatus.innerHTML = `<span class="window-open">🟢 Free 24h Reply Window Open (~${hrs}h left — ₹0)</span>`;
        replyInput.disabled = false;
        replyInput.placeholder = 'Type a manual WhatsApp reply...';
        sendBtn.disabled = false;
      } else {
        windowStatus.innerHTML = `<span class="window-closed">🔒 24h Window Closed — Call customer directly (free) or wait for reply</span>`;
        replyInput.disabled = true;
        replyInput.value = '';
        replyInput.placeholder = 'Reply locked (24h window expired — call customer or wait)';
        sendBtn.disabled = true;
      }

      // Dynamic Lead Summary (Built-in + Any Custom Workflow Keys)
      const q = chat.qualification || {};
      const knownLabels = {
        revenue_today: 'Monthly Revenue', team_size: 'Team Size', market_size: 'Market Reach',
        profitability: 'Profit Margin', future_revenue: 'Future Target', future_timeline: 'Timeline',
        has_strategy: 'Has Strategy?', marketing_spend: 'Ad Spend', marketing_conversion: 'Conversion & ROI',
        funnel_automated: 'Funnel Automated?', capabilities_selected: 'Top Priority',
        appointment_preference: 'Appointment', appointment_booked_link_clicked: 'Booking Status',
      };
      const items = [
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
        messagesList.innerHTML = '<div style="text-align:center;color:#777;font-size:13px;margin:auto;">No message history recorded yet.</div>';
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
        const res = await fetch(`wa-inbox.php?api=chat&phone=${encodeURIComponent(phoneKey)}`, { cache: 'no-store' });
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
      messagesList.innerHTML = '<div style="text-align:center;color:#9a9a9a;font-size:13px;margin:auto;">Loading conversation...</div>';
      renderChatList();
      fetchSingleChat(phoneKey, true);
    };

    backBtn.addEventListener('click', () => appRoot.classList.remove('chat-open'));
    toggleSummaryBtn.addEventListener('click', () => summaryDrawer.classList.toggle('open'));

    toggleBotBtn.addEventListener('click', async () => {
      if (!activeChatDetail) return;
      const nextPaused = !activeChatDetail.bot_paused;
      const res = await fetch('wa-inbox.php?api=toggle_bot', {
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
        const res = await fetch('wa-inbox.php?api=send', {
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
      searchDebounceTimer = setTimeout(() => fetchChats(), 250);
    });
    wfFilterSelect.addEventListener('change', fetchChats);

    async function fetchChats() {
      try {
        const q = (searchInput.value || '').trim();
        const wf = wfFilterSelect.value || '';
        const params = new URLSearchParams({ api: 'chats' });
        if (q) params.set('q', q);
        if (wf) params.set('wf', wf);
        const res = await fetch(`wa-inbox.php?${params.toString()}`, { cache: 'no-store' });
        if (res.status === 401) { window.location.reload(); return; }
        const json = await res.json();
        if (json.ok) {
          allChats = json.chats || [];
          totalLeadsCount = json.total_leads || 0;
          completedLeadsCount = json.completed_leads || 0;
          renderChatList();
        }
      } catch {}
    }

    // ==================== WORKFLOWS & FLOW EDITOR LOGIC ====================
    async function fetchWorkflows() {
      try {
        const res = await fetch('wa-inbox.php?api=workflows', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok) {
          allWorkflows = json.workflows || [];
          workflowStats = json.stats || {};
          waPhoneDisplay = json.wa_phone_display || '917904449342';
          renderWorkflows();
        }
      } catch {}
    }

    function renderWorkflows() {
      const total = allWorkflows.length;
      const active = allWorkflows.filter(w => w.enabled).length;
      document.getElementById('navWfCount').textContent = total;
      document.getElementById('kpiTotalWf').textContent = total;
      document.getElementById('kpiActiveWf').textContent = active;

      // Refresh Inbox workflow filter dropdown
      const prevFilter = wfFilterSelect.value;
      wfFilterSelect.innerHTML = '<option value="">All Workflows</option>' + allWorkflows.map(w =>
        `<option value="${esc(w.id)}">${esc(w.name)}</option>`
      ).join('');
      wfFilterSelect.value = prevFilter;

      const grid = document.getElementById('workflowsGrid');
      grid.innerHTML = allWorkflows.map(w => {
        const st = workflowStats[w.id] || { leads: 0, completed: 0 };
        const firstKw = (w.keywords && w.keywords[0]) ? w.keywords[0] : 'Hi';
        const waLink = `https://wa.me/${waPhoneDisplay}?text=${encodeURIComponent(firstKw)}`;
        const stepCount = (w.steps || []).length;

        return `
          <div class="wf-card">
            <div class="wf-card-top">
              <div>
                <div class="wf-name">${esc(w.name)}</div>
                <div class="wf-desc">${esc(w.description || 'Custom WhatsApp conversation flow')}</div>
              </div>
              <span class="badge ${w.enabled ? 'badge-done' : 'badge-paused'}">${w.enabled ? '● Active' : '⏸ Paused'}</span>
            </div>

            <div class="wf-meta-row">
              ${w.is_default ? '<span class="badge badge-prog">⭐ Default</span>' : ''}
              <span class="badge badge-wf">${stepCount} Steps</span>
              <span class="badge badge-wf">👥 ${st.leads} Chats</span>
              <span class="badge badge-done">✓ ${st.completed} Done</span>
            </div>

            <div style="font-size:11.5px;color:var(--muted);">
              <strong>Triggers:</strong> ${esc((w.keywords || []).join(', ') || 'Default fallback')}
              ${(w.ad_ids && w.ad_ids.length) ? `<br/><strong>Ad IDs:</strong> ${esc(w.ad_ids.join(', '))}` : ''}
            </div>

            <div class="wf-link-box">
              <span>${esc(waLink)}</span>
              <button type="button" class="btn-dark" style="padding:4px 9px;" onclick="copyText('${esc(waLink)}')">Copy Link</button>
            </div>

            <div class="wf-actions">
              <button type="button" class="btn-gold" style="padding:7px 12px;font-size:12px;" onclick="openFlowEditor('${esc(w.id)}')">✏️ Edit Questions</button>
              <button type="button" class="btn-dark" onclick="duplicateWf('${esc(w.id)}')">📋 Duplicate</button>
              ${!w.is_default ? `<button type="button" class="btn-dark" onclick="setDefaultWf('${esc(w.id)}')">⭐ Set Default</button>` : ''}
              <button type="button" class="btn-dark" onclick="toggleWfEnabled('${esc(w.id)}', ${w.enabled ? 'false' : 'true'})">${w.enabled ? 'Pause' : 'Enable'}</button>
              ${allWorkflows.length > 1 ? `<button type="button" class="btn-danger" onclick="deleteWf('${esc(w.id)}')">Delete</button>` : ''}
            </div>
          </div>
        `;
      }).join('');
    }

    window.createNewWorkflow = function() {
      const ts = Date.now();
      editingWorkflow = {
        id: 'wf_' + ts,
        name: 'New Custom Workflow',
        description: 'Custom WhatsApp funnel',
        enabled: true,
        is_default: false,
        keywords: ['enquiry_' + String(ts).slice(-3)],
        ad_ids: [],
        steps: [
          {
            id: 'q1_welcome',
            title: 'Greeting & Name / Requirement',
            type: 'text',
            save_to: 'profile.businessName',
            min_length: 2,
            message: 'Hi {first_name}! Thanks for messaging *Reach Skyline*. What is your *Company Name*?',
            next_step: 'q2_goal',
          },
          {
            id: 'q2_goal',
            title: 'Select Service',
            type: 'buttons',
            save_to: 'qualification.service_interest',
            message: 'Nice to meet you, {first_name}! What are you looking for at *{company}*?',
            options: [
              { id: 'opt_ads', title: 'Performance Ads', value: 'Performance Ads', reaction: 'Awesome, we love scaling ad campaigns!', next_step: 'end_card' },
              { id: 'opt_web', title: 'Website / Funnel', value: 'Website / Funnel', reaction: 'Great choice!', next_step: 'end_card' },
            ],
            next_step: 'end_card',
          },
          {
            id: 'end_card',
            title: 'Thank You Message',
            type: 'complete',
            message: 'Thank you, *{first_name}*! Our Reach Skyline team will contact you shortly.',
            cta_label: 'Visit Reach Skyline',
            cta_url: 'https://reachskyline.com/',
            include_social: true,
          },
        ],
      };
      openEditorUI();
    };

    window.openFlowEditor = function(wfId) {
      const found = allWorkflows.find(w => w.id === wfId);
      if (!found) return;
      editingWorkflow = JSON.parse(JSON.stringify(found));
      openEditorUI();
    };

    function openEditorUI() {
      document.getElementById('navEditorTab').style.display = 'inline-block';
      document.getElementById('editorHeading').textContent = 'Editing: ' + editingWorkflow.name;
      document.getElementById('wfNameInput').value = editingWorkflow.name || '';
      document.getElementById('wfDescInput').value = editingWorkflow.description || '';
      document.getElementById('wfKeywordsInput').value = (editingWorkflow.keywords || []).join(', ');
      document.getElementById('wfAdIdsInput').value = (editingWorkflow.ad_ids || []).join(', ');
      renderEditorSteps();
      switchTab('editor');
    }

    function renderEditorSteps() {
      const container = document.getElementById('editorStepsContainer');
      const steps = editingWorkflow.steps || [];

      const stepJumpOptions = (selectedVal) => {
        return `<option value="">-- Next Step in Order --</option>` +
          steps.map((st, i) => `<option value="${esc(st.id)}" ${selectedVal === st.id ? 'selected' : ''}>Jump to Step ${i + 1}: ${esc(st.title)}</option>`).join('') +
          `<option value="completed" ${selectedVal === 'completed' ? 'selected' : ''}>End Flow Immediately</option>`;
      };

      container.innerHTML = steps.map((s, idx) => {
        const isChoice = s.type === 'buttons' || s.type === 'list';
        const isComplete = s.type === 'complete';
        const maxOpts = s.type === 'buttons' ? 3 : 10;
        const maxTitleLen = s.type === 'buttons' ? 20 : 24;

        let extraHtml = '';
        if (s.type === 'list') {
          extraHtml += `
            <div class="form-grid-2" style="margin-top:10px;">
              <div>
                <label class="field-label">Menu Button Text (max 20 chars)</label>
                <input type="text" class="field-input" maxlength="20" value="${esc(s.button_label || 'Choose Option')}" onchange="updateStepField(${idx}, 'button_label', this.value)" />
              </div>
              <div>
                <label class="field-label">List Section Title (max 24 chars)</label>
                <input type="text" class="field-input" maxlength="24" value="${esc(s.section_title || 'Options')}" onchange="updateStepField(${idx}, 'section_title', this.value)" />
              </div>
            </div>`;
        }

        if (isChoice) {
          const opts = s.options || [];
          extraHtml += `
            <div style="margin-top:12px;">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <span class="field-label" style="margin:0;color:var(--gold);">Clickable Options (${opts.length}/${maxOpts} max • Title max ${maxTitleLen} chars)</span>
                ${opts.length < maxOpts ? `<button type="button" class="btn-dark" style="padding:4px 9px;" onclick="addStepOption(${idx})">+ Add Option</button>` : ''}
              </div>
              ${opts.map((o, oIdx) => `
                <div class="opt-card">
                  <div class="opt-grid">
                    <div>
                      <label class="field-label">Button Label (max ${maxTitleLen})</label>
                      <input type="text" class="field-input" maxlength="${maxTitleLen}" value="${esc(o.title)}" onchange="updateOptField(${idx}, ${oIdx}, 'title', this.value)" />
                    </div>
                    <div>
                      <label class="field-label">Saved Sheet Value</label>
                      <input type="text" class="field-input" value="${esc(o.value)}" onchange="updateOptField(${idx}, ${oIdx}, 'value', this.value)" />
                    </div>
                    ${s.type === 'list' ? `
                    <div>
                      <label class="field-label">Subtitle / Description (optional)</label>
                      <input type="text" class="field-input" maxlength="72" value="${esc(o.desc || '')}" onchange="updateOptField(${idx}, ${oIdx}, 'desc', this.value)" />
                    </div>` : ''}
                    <div>
                      <label class="field-label">If Chosen -> Jump To</label>
                      <select class="field-select" onchange="updateOptField(${idx}, ${oIdx}, 'next_step', this.value)">${stepJumpOptions(o.next_step || '')}</select>
                    </div>
                  </div>
                  <div style="display:flex;gap:8px;align-items:flex-end;margin-top:8px;">
                    <div style="flex:1;">
                      <label class="field-label">Bot Reaction Reply (optional, shown before next question)</label>
                      <input type="text" class="field-input" value="${esc(o.reaction || '')}" placeholder="e.g. Great choice, {first_name}!" onchange="updateOptField(${idx}, ${oIdx}, 'reaction', this.value)" />
                    </div>
                    <button type="button" class="btn-danger" onclick="removeStepOption(${idx}, ${oIdx})">Remove</button>
                  </div>
                </div>
              `).join('')}
            </div>`;
        }

        if (isComplete) {
          extraHtml += `
            <div class="form-grid-2" style="margin-top:10px;">
              <div>
                <label class="field-label">CTA URL Button Text (optional, max 20 chars)</label>
                <input type="text" class="field-input" maxlength="20" value="${esc(s.cta_label || '')}" placeholder="Book Your 1-on-1 Slot" onchange="updateStepField(${idx}, 'cta_label', this.value)" />
              </div>
              <div>
                <label class="field-label">CTA URL Link (optional, e.g. Calendar or Payment link)</label>
                <input type="text" class="field-input" value="${esc(s.cta_url || '')}" placeholder="https://..." onchange="updateStepField(${idx}, 'cta_url', this.value)" />
              </div>
            </div>
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;margin-top:10px;cursor:pointer;">
              <input type="checkbox" ${s.include_social ? 'checked' : ''} onchange="updateStepField(${idx}, 'include_social', this.checked)" />
              <span>Include "See you on the live call" &amp; Reach Skyline Social Media Links</span>
            </label>`;
        }

        return `
          <div class="step-card">
            <div class="step-head">
              <div style="display:flex;align-items:center;gap:8px;">
                <span class="step-num">Step ${idx + 1}</span>
                <strong>${esc(s.title)}</strong>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                ${idx > 0 ? `<button type="button" class="btn-dark" style="padding:4px 8px;" onclick="moveStep(${idx}, -1)">↑</button>` : ''}
                ${idx < steps.length - 1 ? `<button type="button" class="btn-dark" style="padding:4px 8px;" onclick="moveStep(${idx}, 1)">↓</button>` : ''}
                ${steps.length > 1 ? `<button type="button" class="btn-danger" style="padding:4px 9px;" onclick="deleteStep(${idx})">Delete Step</button>` : ''}
              </div>
            </div>

            <div class="form-grid-2">
              <div>
                <label class="field-label">Step Title</label>
                <input type="text" class="field-input" value="${esc(s.title)}" onchange="updateStepField(${idx}, 'title', this.value); renderEditorSteps();" />
              </div>
              <div>
                <label class="field-label">Question Type</label>
                <select class="field-select" onchange="changeStepType(${idx}, this.value)">
                  <option value="text" ${s.type === 'text' ? 'selected' : ''}>Text Reply (User types answer)</option>
                  <option value="buttons" ${s.type === 'buttons' ? 'selected' : ''}>Clickable Buttons (Max 3)</option>
                  <option value="list" ${s.type === 'list' ? 'selected' : ''}>Clickable List Menu (Max 10)</option>
                  <option value="complete" ${s.type === 'complete' ? 'selected' : ''}>Final Thank You / CTA Card</option>
                </select>
              </div>
              ${!isComplete ? `
              <div>
                <label class="field-label">Save Answer To (Inbox / Sheet Field)</label>
                <input type="text" class="field-input" value="${esc(s.save_to || ('qualification.' + s.id))}" onchange="updateStepField(${idx}, 'save_to', this.value)" />
              </div>
              <div>
                <label class="field-label">Default Next Step</label>
                <select class="field-select" onchange="updateStepField(${idx}, 'next_step', this.value)">${stepJumpOptions(s.next_step || '')}</select>
              </div>` : ''}
            </div>

            <div style="margin-top:10px;">
              <label class="field-label">WhatsApp Message / Question Text</label>
              <textarea id="msgArea_${idx}" class="field-textarea" onchange="updateStepField(${idx}, 'message', this.value)">${esc(s.message || '')}</textarea>
              <div class="var-chips">
                <span style="font-size:11px;color:var(--muted);padding-top:2px;">Insert variable:</span>
                <button type="button" class="var-chip" onclick="insertVar(${idx}, '{first_name}')">{first_name}</button>
                <button type="button" class="var-chip" onclick="insertVar(${idx}, '{company}')">{company}</button>
                <button type="button" class="var-chip" onclick="insertVar(${idx}, '{role}')">{role}</button>
              </div>
            </div>

            ${extraHtml}
          </div>`;
      }).join('');
    }

    window.updateStepField = (idx, key, val) => { editingWorkflow.steps[idx][key] = val; };
    window.updateOptField = (sIdx, oIdx, key, val) => { editingWorkflow.steps[sIdx].options[oIdx][key] = val; };

    window.insertVar = (idx, token) => {
      const ta = document.getElementById(`msgArea_${idx}`);
      if (!ta) return;
      const start = ta.selectionStart ?? ta.value.length;
      ta.value = ta.value.slice(0, start) + token + ta.value.slice(ta.selectionEnd ?? start);
      editingWorkflow.steps[idx].message = ta.value;
      ta.focus();
    };

    window.changeStepType = (idx, newType) => {
      const step = editingWorkflow.steps[idx];
      step.type = newType;
      if ((newType === 'buttons' || newType === 'list') && (!step.options || !step.options.length)) {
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

    window.removeStepOption = (sIdx, oIdx) => {
      editingWorkflow.steps[sIdx].options.splice(oIdx, 1);
      renderEditorSteps();
    };

    window.addEditorStep = (type) => {
      const n = editingWorkflow.steps.length + 1;
      const newId = (type === 'complete' ? 'end_' : 'q_') + n + '_' + String(Date.now()).slice(-4);
      editingWorkflow.steps.push(type === 'complete' ? {
        id: newId, title: 'Thank You Card', type: 'complete',
        message: 'Thank you, *{first_name}*! Our team will be in touch shortly.',
        cta_label: '', cta_url: '', include_social: true,
      } : {
        id: newId, title: 'Question ' + n, type: type,
        save_to: 'qualification.' + newId,
        message: 'Your question here...',
        button_label: 'Select Option', section_title: 'Options',
        options: [
          { id: newId + '_1', title: 'Option 1', desc: '', value: 'Option 1', reaction: '', next_step: '' },
          { id: newId + '_2', title: 'Option 2', desc: '', value: 'Option 2', reaction: '', next_step: '' },
        ],
        next_step: '',
      });
      renderEditorSteps();
    };

    window.moveStep = (idx, dir) => {
      const target = idx + dir;
      if (target < 0 || target >= editingWorkflow.steps.length) return;
      const arr = editingWorkflow.steps;
      [arr[idx], arr[target]] = [arr[target], arr[idx]];
      renderEditorSteps();
    };

    window.deleteStep = (idx) => {
      if (!confirm('Delete this question step?')) return;
      editingWorkflow.steps.splice(idx, 1);
      renderEditorSteps();
    };

    window.saveCurrentWorkflow = async () => {
      editingWorkflow.name = document.getElementById('wfNameInput').value.trim();
      editingWorkflow.description = document.getElementById('wfDescInput').value.trim();
      editingWorkflow.keywords = document.getElementById('wfKeywordsInput').value.split(',').map(s => s.trim()).filter(Boolean);
      editingWorkflow.ad_ids = document.getElementById('wfAdIdsInput').value.split(',').map(s => s.trim()).filter(Boolean);

      if (!editingWorkflow.name) {
        showToast('⚠️ Workflow Name is required');
        return;
      }

      const res = await fetch('wa-inbox.php?api=save_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ workflow: editingWorkflow }),
      });
      const json = await res.json();
      if (json.ok) {
        allWorkflows = json.workflows;
        editingWorkflow = JSON.parse(JSON.stringify(json.workflow));
        renderWorkflows();
        renderEditorSteps();
        showToast('✅ Workflow saved & published live!');
      } else {
        showToast('❌ ' + (json.error || 'Save failed'));
      }
    };

    window.toggleWfEnabled = async (id, enabled) => {
      const res = await fetch('wa-inbox.php?api=toggle_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, mode: 'enabled', enabled }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); showToast(enabled ? '✅ Workflow enabled' : '⏸ Workflow paused'); }
    };

    window.setDefaultWf = async (id) => {
      const res = await fetch('wa-inbox.php?api=toggle_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, mode: 'set_default' }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); showToast('⭐ Default workflow updated'); }
    };

    window.duplicateWf = async (id) => {
      const res = await fetch('wa-inbox.php?api=duplicate_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); showToast('📋 Workflow duplicated!'); }
    };

    window.deleteWf = async (id) => {
      if (!confirm('Delete this workflow? Existing chat logs will remain safe.')) return;
      const res = await fetch('wa-inbox.php?api=delete_workflow', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id }),
      });
      const json = await res.json();
      if (json.ok) { allWorkflows = json.workflows; renderWorkflows(); showToast('🗑️ Workflow deleted'); }
    };

    // ==================== ICE BREAKERS API ====================
    window.loadIceBreakers = async () => {
      const statusEl = document.getElementById('ibStatusMsg');
      statusEl.textContent = 'Checking live WhatsApp settings...';
      try {
        const res = await fetch('wa-inbox.php?api=get_ice_breakers');
        const json = await res.json();
        const cfg = json.data?.conversational_automation;
        if (cfg) {
          document.getElementById('ibWelcomeCheck').checked = !!cfg.enable_welcome_message;
          const prompts = cfg.prompts || [];
          [1, 2, 3, 4].forEach(i => {
            if (prompts[i - 1] !== undefined) document.getElementById(`ibPrompt${i}`).value = prompts[i - 1];
          });
          statusEl.textContent = '✅ Loaded current settings from live WhatsApp number.';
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
      const res = await fetch('wa-inbox.php?api=set_ice_breakers', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ prompts, enable_welcome }),
      });
      const json = await res.json();
      if (json.ok) {
        statusEl.textContent = '✅ Ice Breakers & Auto-Welcome activated live on +91 79044 49342!';
        showToast('✅ Ice Breakers live!');
      } else {
        statusEl.textContent = '❌ ' + (json.error || 'Could not update Ice Breakers');
      }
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
