<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$localNoAuth = PHP_SAPI === 'cli-server' && getenv('SUNDEM_LOCAL_NO_AUTH') === '1';
if ($localNoAuth) {
    if ($method === 'GET') {
        echo '{"admin":true,"local":true}';
    }
    exit;
}

$isAdmin = false;
if (isset($_COOKIE['sundem_catalog']) && is_string($_COOKIE['sundem_catalog']) && $_COOKIE['sundem_catalog'] !== '') {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_samesite', 'Strict');
    session_name('sundem_catalog');
    session_set_cookie_params(0, '/admindem/', '', true, true);
    if (@session_start(['read_and_close' => true])) {
        $isAdmin = ($_SESSION['expires'] ?? 0) > time();
    }
}

if ($method === 'GET') {
    echo $isAdmin ? '{"admin":true}' : '{"admin":false}';
}
