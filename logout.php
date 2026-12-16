<?php
// logout.php
require_once __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!isLoggedIn() || !csrf_valid()) {
    http_response_code(403);
    exit;
}
$_SESSION = [];
$params = session_get_cookie_params();
unset($params['lifetime']);
setcookie(session_name(), '', ['expires' => time() - 3600] + $params);
session_destroy();
header('Location: login.php?logout=success', true, 303);
