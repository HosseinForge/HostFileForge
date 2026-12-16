<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!csrf_valid()) {
    http_response_code(403);
    exit(t('نشانهٔ امنیتی درخواست معتبر نیست.'));
}
if (!I18n::setPreference(request_string($_POST, 'locale'))) {
    http_response_code(400);
    exit(t('زبان انتخاب‌شده معتبر نیست.'));
}
header('Location: ' . I18n::returnLocation(request_string($_POST, 'page'), request_string($_POST, 'query')), true, 303);
