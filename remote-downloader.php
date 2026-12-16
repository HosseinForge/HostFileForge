<?php
// remote-downloader.php
require_once __DIR__ . '/bootstrap.php';

if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

// اگر action وجود داشته باشد → api.php
if (!empty($_GET['action']) || !empty($_POST['action'])) {
    require_once __DIR__ . '/api.php';
    exit;
}

// نمایش صفحه اصلی (بدون action)
try {
    StorageInitializer::ensure();
} catch (JobError $e) {
    http_response_code($e->httpStatus);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<p lang="', I18n::locale(), '" dir="', I18n::direction(), '">', th($e->getMessage()),
        ' <a href="hosting-diagnostics.php">', th('تشخیص هاست'), '</a></p>';
    exit;
}
$pageTitle = t('دانلود فایل روی هاست');
touch_session();
$downloadFolder = '';
try {
    $downloadFolder = safe_relative_dir(request_string($_GET, 'path'));
} catch (JobError $failure) {
    $downloadFolder = '';
}
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; " . SiteBranding::imagePolicy());
include __DIR__ . '/templates/download-page.php';
