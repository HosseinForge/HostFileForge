<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

header('X-FilmBaz-Server-Time: ' . time());
if (!isLoggedIn()) {
    json_response(['status' => 'error', 'reason' => 'authentication', 'msg' => t('نشست ورود پایان یافته است. دوباره وارد شوید.')], 401);
}
foreach ([$_GET, $_POST] as $input) {
    if (array_key_exists('action', $input) && !is_string($input['action'])) {
        json_response(['status' => 'error', 'reason' => 'invalid_parameters', 'msg' => t('نوع پارامتر درخواست معتبر نیست.')], 400);
    }
}
$action = request_string($_GET, 'action') ?: request_string($_POST, 'action');
$method = match ($action) {
    'progress', 'jobs' => 'GET',
    'download', 'step', 'resume', 'pause', 'cancel', 'delete_partial', 'cleanup', 'get_filename' => 'POST',
    default => null,
};
if ($method === null || $method !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    if ($method !== null) {
        header('Allow: ' . $method);
    }
    json_response(['status' => 'error', 'msg' => t('درخواست معتبر نیست.')], $method === null ? 400 : 405);
}
if ($method === 'POST' && !csrf_valid()) {
    json_response(['status' => 'error', 'reason' => 'csrf', 'msg' => t('اعتبار فرم پایان یافته است. صفحه را تازه‌سازی کنید.')], 403);
}
if ($method === 'POST' && $action !== 'step') {
    touch_session();
}
session_write_close();

try {
    require_transfer_runtime();
    if ($action === 'jobs' || $action === 'download') {
        StorageInitializer::ensure();
    }
    $input = $method === 'POST' ? $_POST : $_GET;
    foreach (['uid' => 80, 'url' => 4096, 'save_dir' => 1000, 'file_name' => 235, 'sha256' => 128] as $field => $limit) {
        if (array_key_exists($field, $input) && (!is_string($input[$field]) || strlen($input[$field]) > $limit)) {
            throw new JobError('invalid_parameters', t('نوع پارامتر درخواست معتبر نیست.'), 400);
        }
    }
    $uid = request_string($input, 'uid');
    if (!in_array($action, ['jobs', 'get_filename'], true) && !valid_uid($uid)) {
        throw new JobError('invalid_uid', t('شناسه دانلود نامعتبر است.'), 400);
    }
    $downloader = new Downloader();
    $url = trim(request_string($_POST, 'url'));
    if ($action === 'step') {
        ignore_user_abort(true);
    }
    $result = match ($action) {
        'get_filename' => ['status' => 'ok', 'filename' => $downloader->filename($url)],
        'jobs' => $downloader->jobs(),
        'progress' => $downloader->get($uid),
        'download' => $downloader->create(
            $uid, $url, request_string($_POST, 'save_dir'),
            trim(request_string($_POST, 'file_name')), trim(request_string($_POST, 'sha256'))
        ),
        'step' => $downloader->step($uid),
        'pause' => $downloader->pause($uid),
        'cancel' => $downloader->cancel($uid),
        default => $downloader->change($uid, $action, $url),
    };
    json_response($result, $action === 'download' ? 202 : 200);
} catch (JobError $e) {
    json_response(['status' => 'error', 'reason' => $e->reason, 'msg' => $e->getMessage()], $e->httpStatus);
} catch (Throwable $e) {
    error_log('HostFileForge API failed with ' . get_class($e));
    json_response(['status' => 'error', 'msg' => t('خطای داخلی سرور.')], 500);
}
