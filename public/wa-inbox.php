<?php
/**
 * Reach Skyline — Private WhatsApp Live Team Inbox (₹0/month Custom CRM Inbox)
 * URL: https://reachskyline.com/chat-session/wa-inbox.php
 */

session_start();
require_once __DIR__ . '/wa-config.php';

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

// ==================== JSON API ENDPOINTS (AUTHENTICATED) ====================
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    if (!$isAuthenticated) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }

    $apiAction = $_GET['api'];

    if ($apiAction === 'chats') {
        $searchQ = strtolower(trim($_GET['q'] ?? ''));
        $limit = 150;
        $files = glob(SESSIONS_DIR . '/*.json') ?: [];
        $totalLeads = count($files);

        // Sort files by modified time DESC first so we only read the newest sessions when not searching!
        usort($files, function ($a, $b) {
            return (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0);
        });

        $chats = [];
        foreach ($files as $file) {
            if ($searchQ === '' && count($chats) >= $limit) {
                break;
            }
            $data = json_decode(@file_get_contents($file), true);
            if (!is_array($data) || empty($data['profile']['phone'])) continue;

            $phone = (string)$data['profile']['phone'];
            $name = (string)($data['profile']['name'] ?: $phone);
            $bizName = (string)($data['profile']['businessName'] ?? '');
            $designation = (string)($data['profile']['designation'] ?? '');

            if ($searchQ !== '') {
                $haystack = strtolower($name . ' ' . $bizName . ' ' . $designation . ' ' . $phone);
                if (strpos($haystack, $searchQ) === false) {
                    continue;
                }
            }

            $phoneKey = preg_replace('/\D/', '', $phone);
            $messages = is_array($data['messages'] ?? null) ? $data['messages'] : [];
            $lastMsg = !empty($messages) ? $messages[count($messages) - 1] : null;
            $lastUserAt = (int)($data['last_user_msg_at'] ?? ($data['updated_at'] ?? 0));
            $windowSecondsLeft = max(0, ($lastUserAt + 86400) - time());

            // Lightweight summary ONLY — full messages are loaded on-demand via ?api=chat&phone=...
            $chats[] = [
                'phone_key' => $phoneKey,
                'phone' => $phone,
                'name' => $name,
                'businessName' => $bizName,
                'designation' => $designation,
                'step' => $data['step'] ?? 'start',
                'bot_paused' => !empty($data['bot_paused']),
                'updated_at' => (int)($data['updated_at'] ?? (@filemtime($file) ?: 0)),
                'window_seconds_left' => $windowSecondsLeft,
                'last_message' => $lastMsg ? mb_strimwidth_safe($lastMsg['text'], 90) : ('Step: ' . ($data['step'] ?? 'start')),
                'last_dir' => $lastMsg ? $lastMsg['dir'] : 'in',
                'message_count' => count($messages),
            ];

            if ($searchQ !== '' && count($chats) >= $limit) {
                break;
            }
        }

        usort($chats, function ($a, $b) {
            return $b['updated_at'] <=> $a['updated_at'];
        });

        echo json_encode([
            'ok' => true,
            'total_leads' => $totalLeads,
            'chats' => $chats,
            'server_time' => time(),
        ]);
        exit;
    }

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
            @file_put_contents($file, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            echo json_encode(['ok' => true]);
        } else {
            $errJson = json_decode($res['body'], true);
            $errMsg = $errJson['error']['message'] ?? ('Meta API Error ' . $res['code']);
            echo json_encode(['ok' => false, 'error' => $errMsg]);
        }
        exit;
    }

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
        @file_put_contents($file, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        echo json_encode(['ok' => true, 'bot_paused' => $paused]);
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
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . $phoneNumberId . '/messages';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'text',
        'text' => ['preview_url' => true, 'body' => $text],
    ]));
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
  <title>Reach Skyline | WhatsApp Live Team Inbox</title>
  <style>
    :root {
      --bg: #070707;
      --panel: #101010;
      --panel-2: #161616;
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
    }
    /* Login Screen */
    .login-wrap {
      height: 100dvh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 16px;
    }
    .login-card {
      width: 100%;
      max-width: 380px;
      background: var(--panel);
      border: 1px solid rgba(211, 156, 18, 0.4);
      border-radius: 16px;
      padding: 28px 24px;
      text-align: center;
      box-shadow: 0 0 50px -15px rgba(211, 156, 18, 0.3);
    }
    .login-card img { height: 48px; margin-bottom: 14px; }
    .login-card h1 { font-size: 20px; margin-bottom: 6px; }
    .login-card p { font-size: 13px; color: var(--muted); margin-bottom: 20px; }
    .login-card input {
      width: 100%;
      padding: 12px 14px;
      border-radius: 10px;
      background: #000;
      border: 1px solid rgba(211, 156, 18, 0.4);
      color: #fff;
      font-size: 14px;
      margin-bottom: 12px;
      outline: none;
    }
    .login-card input:focus { border-color: var(--gold); }
    .login-card button {
      width: 100%;
      padding: 12px;
      border: none;
      border-radius: 10px;
      background: var(--gold);
      color: #000;
      font-weight: 700;
      font-size: 14px;
      cursor: pointer;
    }
    .login-card button:hover { background: #e5b126; }
    .err { color: var(--danger); font-size: 12px; margin-bottom: 10px; }

    /* Inbox Layout */
    .app {
      display: flex;
      height: 100dvh;
      width: 100%;
    }
    .sidebar {
      width: 340px;
      min-width: 300px;
      background: var(--panel);
      border-right: 1px solid var(--border);
      display: flex;
      flex-direction: column;
      height: 100dvh;
    }
    .sidebar-header {
      padding: 14px 16px;
      border-bottom: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
    }
    .brand { display: flex; align-items: center; gap: 10px; }
    .brand img { height: 32px; }
    .brand-title { font-size: 14px; font-weight: 700; color: #fff; }
    .brand-sub { font-size: 11px; color: var(--gold); }
    .logout-btn {
      font-size: 11px;
      color: var(--muted);
      text-decoration: none;
      border: 1px solid #333;
      padding: 5px 10px;
      border-radius: 8px;
    }
    .logout-btn:hover { color: #fff; border-color: var(--gold); }
    .search-box {
      padding: 10px 14px;
      border-bottom: 1px solid rgba(255,255,255,0.06);
    }
    .search-box input {
      width: 100%;
      padding: 9px 12px;
      border-radius: 9px;
      border: 1px solid #2a2a2a;
      background: #000;
      color: #fff;
      font-size: 13px;
      outline: none;
    }
    .search-box input:focus { border-color: var(--gold); }
    .chat-list {
      flex: 1;
      overflow-y: auto;
    }
    .chat-item {
      padding: 12px 14px;
      border-bottom: 1px solid rgba(255,255,255,0.05);
      cursor: pointer;
      transition: background 0.15s;
    }
    .chat-item:hover { background: rgba(211, 156, 18, 0.08); }
    .chat-item.active {
      background: rgba(211, 156, 18, 0.16);
      border-left: 3px solid var(--gold);
    }
    .chat-item-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 4px;
      gap: 8px;
    }
    .chat-name { font-weight: 600; font-size: 14px; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .chat-time { font-size: 11px; color: var(--muted); flex-shrink: 0; }
    .chat-sub { font-size: 12px; color: var(--gold); margin-bottom: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .chat-preview { font-size: 12px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .badge {
      display: inline-block;
      font-size: 10px;
      font-weight: 700;
      padding: 2px 7px;
      border-radius: 999px;
      margin-top: 5px;
    }
    .badge-done { background: rgba(34,197,94,0.16); color: #4ade80; border: 1px solid rgba(34,197,94,0.35); }
    .badge-prog { background: var(--gold-soft); color: var(--gold); border: 1px solid rgba(211,156,18,0.35); }
    .badge-paused { background: rgba(249,115,22,0.18); color: #fb923c; border: 1px solid rgba(249,115,22,0.4); }

    /* Main Chat Area */
    .main {
      flex: 1;
      display: flex;
      flex-direction: column;
      background: #0b0b0b;
      height: 100dvh;
      min-width: 0;
    }
    .empty-state {
      flex: 1;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      color: var(--muted);
      gap: 10px;
      padding: 24px;
      text-align: center;
    }
    .main-header {
      padding: 12px 16px;
      background: var(--panel);
      border-bottom: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
    }
    .header-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .back-btn {
      display: none;
      background: #1d1d1d;
      color: #fff;
      border: 1px solid #333;
      border-radius: 8px;
      padding: 6px 10px;
      font-size: 13px;
      cursor: pointer;
    }
    .header-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .action-btn {
      background: #181818;
      color: #e5e5e5;
      border: 1px solid #333;
      border-radius: 8px;
      padding: 6px 11px;
      font-size: 12px;
      font-weight: 600;
      cursor: pointer;
      text-decoration: none;
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }
    .action-btn:hover { border-color: var(--gold); color: var(--gold); }
    .action-btn.paused { background: rgba(249,115,22,0.18); border-color: #fb923c; color: #fb923c; }

    /* Lead Summary Drawer */
    .summary-drawer {
      display: none;
      background: #12100a;
      border-bottom: 1px solid var(--border);
      padding: 12px 16px;
      font-size: 12px;
      max-height: 220px;
      overflow-y: auto;
    }
    .summary-drawer.open { display: block; }
    .summary-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
      gap: 8px;
    }
    .summary-cell {
      background: #0a0a0a;
      border: 1px solid rgba(211,156,18,0.2);
      border-radius: 8px;
      padding: 7px 10px;
    }
    .summary-label { font-size: 10px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.4px; }
    .summary-val { font-size: 12px; color: #fff; font-weight: 600; margin-top: 2px; word-break: break-word; }

    /* Messages Stream */
    .messages {
      flex: 1;
      overflow-y: auto;
      padding: 16px;
      display: flex;
      flex-direction: column;
      gap: 10px;
      background-image: radial-gradient(rgba(211, 156, 18, 0.07) 1px, transparent 0);
      background-size: 20px 20px;
    }
    .msg-row { display: flex; flex-direction: column; max-width: 78%; }
    .msg-row.in { align-self: flex-start; }
    .msg-row.out { align-self: flex-end; }
    .msg-bubble {
      padding: 10px 13px;
      border-radius: 13px;
      font-size: 13.5px;
      line-height: 1.48;
      white-space: pre-wrap;
      word-break: break-word;
    }
    .msg-row.in .msg-bubble {
      background: #1a1a1a;
      border: 1px solid #2b2b2b;
      color: #f5f5f5;
      border-top-left-radius: 4px;
    }
    .msg-row.out.bot .msg-bubble {
      background: #1b1609;
      border: 1px solid rgba(211, 156, 18, 0.35);
      color: #fef3c7;
      border-top-right-radius: 4px;
    }
    .msg-row.out.team .msg-bubble {
      background: #d39c12;
      color: #000;
      font-weight: 500;
      border-top-right-radius: 4px;
    }
    .msg-meta {
      font-size: 10px;
      color: var(--muted);
      margin-top: 3px;
      padding: 0 4px;
    }
    .msg-row.out .msg-meta { text-align: right; }
    .msg-options {
      display: flex;
      flex-wrap: wrap;
      gap: 5px;
      margin-top: 7px;
    }
    .msg-opt-chip {
      font-size: 11px;
      padding: 3px 8px;
      border-radius: 999px;
      background: rgba(211, 156, 18, 0.14);
      border: 1px solid rgba(211, 156, 18, 0.35);
      color: #f5d061;
    }

    /* Composer */
    .composer-wrap {
      background: var(--panel);
      border-top: 1px solid var(--border);
      padding: 10px 14px;
    }
    .window-bar {
      font-size: 11px;
      margin-bottom: 8px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      color: var(--muted);
    }
    .window-open { color: #4ade80; font-weight: 600; }
    .window-closed { color: #fb923c; font-weight: 600; }
    .composer {
      display: flex;
      gap: 8px;
    }
    .composer input {
      flex: 1;
      padding: 11px 14px;
      border-radius: 10px;
      background: #000;
      border: 1px solid rgba(211,156,18,0.35);
      color: #fff;
      font-size: 13.5px;
      outline: none;
    }
    .composer input:focus { border-color: var(--gold); }
    .composer button {
      padding: 10px 18px;
      border-radius: 10px;
      border: none;
      background: var(--gold);
      color: #000;
      font-weight: 700;
      font-size: 13.5px;
      cursor: pointer;
    }
    .composer button:disabled { opacity: 0.45; cursor: not-allowed; }
    .send-status { font-size: 11px; color: var(--danger); margin-top: 5px; }

    /* Mobile Responsive */
    @media (max-width: 768px) {
      .sidebar { width: 100%; min-width: 0; }
      .main { display: none; width: 100%; }
      .app.chat-open .sidebar { display: none; }
      .app.chat-open .main { display: flex; }
      .back-btn { display: inline-flex; }
      .msg-row { max-width: 88%; }
    }
  </style>
</head>
<body>
<?php if (!$isAuthenticated): ?>
  <div class="login-wrap">
    <form method="POST" class="login-card">
      <img src="./logo.png" alt="Reach Skyline" />
      <h1>WhatsApp Live Inbox</h1>
      <p>Enter team password to view customer chats &amp; send manual replies.</p>
      <?php if ($loginError): ?>
        <div class="err"><?= htmlspecialchars($loginError) ?></div>
      <?php endif; ?>
      <input type="password" name="inbox_password" placeholder="Enter Inbox Password" autofocus required />
      <button type="submit">Unlock Inbox</button>
    </form>
  </div>
<?php else: ?>
  <div class="app" id="appRoot">
    <!-- Left Sidebar: Conversations -->
    <aside class="sidebar">
      <div class="sidebar-header">
        <div class="brand">
          <img src="./logo.png" alt="Reach Skyline" />
          <div>
            <div class="brand-title">WhatsApp Live Inbox</div>
            <div class="brand-sub" id="leadCount">Loading leads...</div>
          </div>
        </div>
        <a href="?logout=1" class="logout-btn">Logout</a>
      </div>
      <div class="search-box">
        <input type="text" id="searchInput" placeholder="Search name, company, or phone..." />
      </div>
      <div class="chat-list" id="chatList"></div>
    </aside>

    <!-- Right Panel: Active Chat -->
    <section class="main">
      <div class="empty-state" id="emptyState">
        <img src="./logo.png" alt="Reach Skyline" style="height: 52px; opacity: 0.85;" />
        <h2 style="color:#fff;font-size:18px;">Reach Skyline WhatsApp Inbox</h2>
        <p style="max-width:340px;font-size:13px;">Select any customer on the left to see their full WhatsApp conversation, qualification answers, or reply manually.</p>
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

  <script>
    let allChats = [];
    let totalLeadsCount = 0;
    let activePhoneKey = null;
    let activeChatDetail = null;
    let lastMessageCount = 0;
    let searchDebounceTimer = null;

    const appRoot = document.getElementById('appRoot');
    const chatListEl = document.getElementById('chatList');
    const leadCountEl = document.getElementById('leadCount');
    const searchInput = document.getElementById('searchInput');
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
      const d = new Date(ts * 1000);
      return d.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function renderChatList() {
      const displayTotal = totalLeadsCount || allChats.length;
      leadCountEl.textContent = `${displayTotal} WhatsApp Lead${displayTotal === 1 ? '' : 's'}`;

      if (!allChats.length) {
        chatListEl.innerHTML = '<div style="padding:24px;text-align:center;color:#777;font-size:13px;">No matching WhatsApp chats found.</div>';
        return;
      }

      chatListEl.innerHTML = allChats.map(c => {
        const isActive = c.phone_key === activePhoneKey;
        const badge = c.bot_paused
          ? '<span class="badge badge-paused">⏸ Bot Paused</span>'
          : (c.step === 'completed'
            ? '<span class="badge badge-done">✓ Completed</span>'
            : `<span class="badge badge-prog">● ${esc(c.step)}</span>`);
        const sub = [c.businessName, c.designation, '+' + c.phone].filter(Boolean).join(' • ');
        return `
          <div class="chat-item ${isActive ? 'active' : ''}" onclick="selectChat('${c.phone_key}')">
            <div class="chat-item-top">
              <div class="chat-name">${esc(c.name)}</div>
              <div class="chat-time">${formatTime(c.updated_at)}</div>
            </div>
            <div class="chat-sub">${esc(sub)}</div>
            <div class="chat-preview">${c.last_dir === 'out' ? 'You: ' : ''}${esc(c.last_message)}</div>
            ${badge}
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
      activeSubEl.textContent = [chat.businessName, chat.designation, '+' + chat.phone].filter(Boolean).join(' • ');
      callBtn.href = 'tel:+' + chat.phone;

      toggleBotBtn.textContent = chat.bot_paused ? '⏸️ Bot Paused (Resume)' : '🤖 Bot Active (Pause)';
      toggleBotBtn.className = 'action-btn' + (chat.bot_paused ? ' paused' : '');

      // 24h Window Status + Auto-Lock Composer after 24 hours
      if (chat.window_seconds_left > 0) {
        const hrs = Math.ceil(chat.window_seconds_left / 3600);
        windowStatus.innerHTML = `<span class="window-open">🟢 Free 24h Reply Window Open (~${hrs}h left — ₹0)</span>`;
        replyInput.disabled = false;
        replyInput.placeholder = 'Type a manual WhatsApp reply...';
        sendBtn.disabled = false;
      } else {
        windowStatus.innerHTML = `<span class="window-closed">🔒 24h Window Closed — Call customer directly (free) or wait for their reply</span>`;
        replyInput.disabled = true;
        replyInput.value = '';
        replyInput.placeholder = 'Reply locked (24h window expired — call customer or wait for reply)';
        sendBtn.disabled = true;
      }

      // Lead Summary Drawer
      const q = chat.qualification || {};
      const summaryItems = [
        ['Name', chat.name],
        ['Phone', '+' + chat.phone],
        ['Company', chat.businessName],
        ['Role', chat.designation],
        ['Monthly Revenue', q.revenue_today],
        ['Team Size', q.team_size],
        ['Market Reach', q.market_size],
        ['Profit Margin', q.profitability],
        ['Future Target', q.future_revenue],
        ['Timeline', q.future_timeline],
        ['Has Strategy?', q.has_strategy],
        ['Ad Spend', q.marketing_spend],
        ['Conversion & ROI', q.marketing_conversion],
        ['Funnel Automated?', q.funnel_automated],
        ['Top Priority', Array.isArray(q.capabilities_selected) ? q.capabilities_selected.join(', ') : ''],
        ['Appointment', q.appointment_preference],
      ].filter(item => item[1]);

      summaryDrawer.innerHTML = '<div class="summary-grid">' + summaryItems.map(([k, v]) => `
        <div class="summary-cell">
          <div class="summary-label">${esc(k)}</div>
          <div class="summary-val">${esc(v)}</div>
        </div>
      `).join('') + '</div>';

      const msgs = chat.messages || [];
      if (!msgs.length) {
        messagesList.innerHTML = '<div style="text-align:center;color:#777;font-size:13px;margin:auto;">No message history recorded yet for this session (answers are visible in Lead Answers above).</div>';
        return;
      }

      const prevCount = lastMessageCount;
      lastMessageCount = msgs.length;

      messagesList.innerHTML = msgs.map(m => {
        const dirClass = m.dir === 'out' ? ('out ' + (m.sender === 'team' ? 'team' : 'bot')) : 'in';
        const senderLabel = m.dir === 'in' ? chat.name : (m.sender === 'team' ? 'You (Team)' : 'Reach Skyline Bot');
        const optsHtml = (Array.isArray(m.options) && m.options.length)
          ? '<div class="msg-options">' + m.options.map(o => `<span class="msg-opt-chip">${esc(o)}</span>`).join('') + '</div>'
          : '';
        return `
          <div class="msg-row ${dirClass}">
            <div class="msg-bubble">${formatWaText(m.text)}${optsHtml}</div>
            <div class="msg-meta">${esc(senderLabel)} • ${formatTime(m.ts)}</div>
          </div>
        `;
      }).join('');

      if (scrollIfNew || msgs.length !== prevCount) {
        messagesList.scrollTop = messagesList.scrollHeight;
      }
    }

    async function fetchSingleChat(phoneKey, forceScroll = false) {
      if (!phoneKey) return;
      try {
        const res = await fetch(`wa-inbox.php?api=chat&phone=${encodeURIComponent(phoneKey)}`, { cache: 'no-store' });
        if (res.status === 401) {
          window.location.reload();
          return;
        }
        const json = await res.json();
        if (json.ok && json.chat && activePhoneKey === phoneKey) {
          activeChatDetail = json.chat;
          renderActiveChat(forceScroll);
        }
      } catch (err) {
        // ignore transient polling error
      }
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

    backBtn.addEventListener('click', () => {
      appRoot.classList.remove('chat-open');
    });

    toggleSummaryBtn.addEventListener('click', () => {
      summaryDrawer.classList.toggle('open');
    });

    toggleBotBtn.addEventListener('click', async () => {
      if (!activeChatDetail) return;
      const nextPaused = !activeChatDetail.bot_paused;
      const res = await fetch('wa-inbox.php?api=toggle_bot', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone_key: activePhoneKey, paused: nextPaused }),
      });
      const json = await res.json();
      if (json.ok) {
        activeChatDetail.bot_paused = nextPaused;
        const summaryItem = allChats.find(c => c.phone_key === activePhoneKey);
        if (summaryItem) summaryItem.bot_paused = nextPaused;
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
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ phone_key: activePhoneKey, text }),
        });
        const json = await res.json();
        if (json.ok) {
          replyInput.value = '';
          await Promise.all([fetchChats(), fetchSingleChat(activePhoneKey, true)]);
        } else {
          sendStatus.textContent = json.error || 'Failed to send reply.';
        }
      } catch (err) {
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

    async function fetchChats() {
      try {
        const q = (searchInput.value || '').trim();
        const url = q ? `wa-inbox.php?api=chats&q=${encodeURIComponent(q)}` : 'wa-inbox.php?api=chats';
        const res = await fetch(url, { cache: 'no-store' });
        if (res.status === 401) {
          window.location.reload();
          return;
        }
        const json = await res.json();
        if (json.ok) {
          allChats = json.chats || [];
          totalLeadsCount = json.total_leads || allChats.length;
          renderChatList();
        }
      } catch (err) {
        // ignore transient polling error
      }
    }

    fetchChats();
    setInterval(() => {
      fetchChats();
      if (activePhoneKey) {
        fetchSingleChat(activePhoneKey, false);
      }
    }, 4000);
  </script>
<?php endif; ?>
</body>
</html>
