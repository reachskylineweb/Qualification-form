<?php
/**
 * Localhost Development Router for PHP Built-in Server (127.0.0.1:8080)
 * Mirrors public/.htaccess clean extensionless URLs locally.
 */
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$query = $_SERVER['QUERY_STRING'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pubDir = __DIR__ . '/public';
$trimmed = rtrim($uriPath, '/');

// Hard-block removed pricing page routes
if ($trimmed === '/pricing' || $uriPath === '/pricing.html' || $uriPath === '/pricing.php') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not Found';
    exit;
}

if ($method === 'GET') {
    if (($uriPath === '/wa-inbox.php' || $uriPath === '/dashboard/index.html') && !preg_match('/(^|&)(api|asset|logout)=/i', $query)) {
        header('Location: /dashboard' . ($query !== '' ? ('?' . $query) : ''), true, 302);
        exit;
    }
    if ($uriPath === '/index.html') {
        header('Location: /' . ($query !== '' ? ('?' . $query) : ''), true, 302);
        exit;
    }
}

if ($uriPath === '/wa-inbox.php') {
    chdir($pubDir);
    require $pubDir . '/wa-inbox.php';
    return true;
}

if (in_array($trimmed, ['/dashboard', '/studio', '/inbox'], true)) {
    if (preg_match('/(^|&)(api|asset|logout)=/i', $query)) {
        chdir($pubDir);
        require $pubDir . '/wa-inbox.php';
        return true;
    }
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($pubDir . '/dashboard/index.html');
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
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($pubDir . '/index.html');
    return true;
}
http_response_code(404);
echo 'Not Found';
