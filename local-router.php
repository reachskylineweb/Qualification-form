<?php
/**
 * Localhost Development Router for PHP Built-in Server (127.0.0.1:8080)
 * Mirrors public/.htaccess clean extensionless URLs locally.
 */
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$query = $_SERVER['QUERY_STRING'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pubDir = __DIR__ . '/public';

if ($method === 'GET') {
    if ($uriPath === '/wa-inbox.php' && !preg_match('/(^|&)(api|asset)=/i', $query)) {
        header('Location: /dashboard' . ($query !== '' ? ('?' . $query) : ''), true, 302);
        exit;
    }
    if ($uriPath === '/pricing.html' || $uriPath === '/pricing.php') {
        header('Location: /pricing' . ($query !== '' ? ('?' . $query) : ''), true, 302);
        exit;
    }
    if ($uriPath === '/index.html') {
        header('Location: /' . ($query !== '' ? ('?' . $query) : ''), true, 302);
        exit;
    }
}

$trimmed = rtrim($uriPath, '/');
if (in_array($trimmed, ['/dashboard', '/studio', '/inbox'], true)) {
    chdir($pubDir);
    require $pubDir . '/wa-inbox.php';
    return true;
}
if ($trimmed === '/pricing') {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($pubDir . '/pricing.html');
    return true;
}
if ($trimmed === '/webhook') {
    chdir($pubDir);
    require $pubDir . '/whatsapp-webhook.php';
    return true;
}
if ($trimmed === '/reminders') {
    chdir($pubDir);
    require $pubDir . '/wa-reminders.php';
    return true;
}

$candidate = realpath($pubDir . $uriPath);
if ($uriPath !== '/' && $candidate && strpos($candidate, realpath($pubDir)) === 0 && is_file($candidate)) {
    return false; // Let PHP built-in server serve static/PHP asset directly
}

if (is_file($pubDir . '/index.html')) {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($pubDir . '/index.html');
    return true;
}
http_response_code(404);
echo 'Not Found';
