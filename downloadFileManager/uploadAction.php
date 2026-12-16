<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';

if (!isLoggedIn()) {
    json_response(['reason' => 'authentication', 'message' => t('برای مدیریت آپلود دوباره وارد شوید.')], 401);
}
$method = request_string($_SERVER, 'REQUEST_METHOD');
if (!in_array($method, ['GET', 'POST', 'PUT'], true)) {
    header('Allow: GET, POST, PUT');
    json_response(['reason' => 'method'], 405);
}
if ($method !== 'GET' && !csrf_valid()) {
    json_response(['reason' => 'csrf', 'message' => t('نشانهٔ امنیتی درخواست معتبر نیست.')], 403);
}
if ($method !== 'GET') {
    touch_session();
}
session_write_close();

$id = request_string($_GET, 'id');
try {
    if ($method === 'GET') {
        json_response(Uploads::status($id === '' ? null : $id));
    }
    $length = parse_bytes(request_string($_SERVER, 'CONTENT_LENGTH'));
    if ($length === null || $length < 1) {
        throw new JobError('upload_length', t('اندازهٔ بدنهٔ درخواست باید مشخص باشد.'), 411);
    }
    $type = strtolower(trim(explode(';', request_string($_SERVER, 'CONTENT_TYPE'), 2)[0]));
    if ($method === 'PUT') {
        if ($type !== 'application/octet-stream') {
            throw new JobError('upload_content_type', t('نوع بدنهٔ قطعه معتبر نیست.'), 415);
        }
        $offset = parse_bytes(request_string($_SERVER, 'HTTP_UPLOAD_OFFSET'));
        if ($offset === null) {
            throw new JobError('upload_offset', t('نقطهٔ ادامه معتبر نیست.'), 400);
        }
        $input = fopen('php://input', 'rb');
        if ($input === false) {
            throw UploadStore::error();
        }
        try {
            $job = Uploads::receive($id, $offset, $length, request_string($_SERVER, 'HTTP_UPLOAD_SHA256'), $input);
        } finally {
            fclose($input);
        }
        json_response($job);
    }
    if ($type !== 'application/json' || $length > 4096) {
        throw new JobError('upload_request', t('قالب یا اندازهٔ درخواست معتبر نیست.'), $length > 4096 ? 413 : 415);
    }
    $body = file_get_contents('php://input', false, null, 0, 4097);
    $fields = is_string($body) && strlen($body) === $length ? json_decode($body, true, 6, JSON_THROW_ON_ERROR) : null;
    if (!is_array($fields) || array_is_list($fields)) {
        throw new JobError('upload_request', t('درخواست آپلود معتبر نیست.'), 400);
    }
    $action = request_string($fields, 'action');
    if ($action === 'create') {
        $size = $fields['size'] ?? null;
        if (!is_int($size) || !is_string($fields['folder'] ?? null)) {
            throw new JobError('upload_parameters', t('اندازه یا پوشهٔ مقصد معتبر نیست.'), 422);
        }
        json_response(Uploads::begin(request_string($fields, 'filename'), $fields['folder'],
            $size, request_string($fields, 'sha256'), request_string($fields, 'request')), 201);
    }
    if ($action === 'step') {
        FileOperationStore::id($id);
        json_response(Uploads::step($id, microtime(true) + 2.0) ?? Uploads::status($id));
    }
    json_response(Uploads::control($id, $action, request_string($fields, 'sha256')));
} catch (JsonException $error) {
    json_response(['reason' => 'upload_request', 'message' => t('ساختار JSON معتبر نیست.')], 400);
} catch (JobError $error) {
    if ($error->httpStatus === 429 || $error->reason === 'busy') {
        header('Retry-After: 2');
    }
    json_response(['reason' => $error->reason, 'message' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $failure) {
    error_log('HostFileForge upload request could not be completed.');
    json_response(['reason' => 'upload_storage', 'message' => t('ثبت درخواست آپلود ممکن نشد.')], 503);
}
