<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/Operations.php';
require_once __DIR__ . '/lib/Batch.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (!csrf_valid()) {
    http_response_code(403);
    exit(t('نشانهٔ امنیتی درخواست معتبر نیست.'));
}
$csrf = csrf_token();
touch_session();
$requested = request_string($_POST, 'action');
$advanced = $requested === 'mkdir' || str_starts_with($requested, 'bulk_');
$mode = request_string($_POST, 'run_mode');
$policy = request_string($_POST, 'conflict_policy') ?: 'abort';
$previewMode = request_string($_POST, 'merge_preview');
$backgroundPreview = $previewMode === 'background';
$preview = $previewMode === '1' || $backgroundPreview;
$durable = request_string($_POST, 'durable_batch') === '1' && str_starts_with($requested, 'bulk_');
$queued = $durable || in_array($requested, ['delete', 'bulk_delete'], true)
    || (($mode === 'background' || $policy !== 'abort' || $preview)
        && in_array($requested, ['copy', 'move', 'bulk_copy', 'bulk_move'], true));
$requestId = request_string($_POST, 'request_id');
$repeated = false;
if ($advanced && !$queued && preg_match('/\A[a-f0-9]{32}\z/D', $requestId)) {
    $recent = $_SESSION['file_manager_requests'] ?? [];
    $repeated = in_array($requestId, $recent, true);
    $_SESSION['file_manager_requests'] = array_slice([...$recent, $requestId], -32);
}
session_write_close();
$current = '';
$statusCode = 200;

try {
    $keys = ['csrf', 'action', 'item_path', 'current_path', 'target_path', 'new_name', 'item_guard', 'operation_id',
        'items', 'request_id', 'run_mode', 'conflict_policy', 'merge_preview', 'preview_token', 'durable_batch'];
    $bodyLimit = $durable ? 1048576 : ($advanced ? 65536 : 16384);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $bodyLimit) {
        throw new JobError('fm_large_request', t('اندازهٔ درخواست از حد مجاز بیشتر است.'), 413);
    }
    foreach ($_POST as $name => $value) {
        if (!in_array($name, $keys, true) || !is_string($value)) {
            throw new JobError('fm_input', t('پارامترهای درخواست معتبر نیستند.'), 400);
        }
    }
    if (strtolower(trim(explode(';', request_string($_SERVER, 'CONTENT_TYPE'), 2)[0])) === 'application/x-www-form-urlencoded') {
        $seen = [];
        $body = file_get_contents('php://input', false, null, 0, $bodyLimit + 1);
        if ($body === false || strlen($body) > $bodyLimit) {
            throw new JobError('fm_large_request', t('اندازهٔ درخواست از حد مجاز بیشتر است.'), 413);
        }
        foreach (explode('&', (string)$body) as $field) {
            $key = urldecode(explode('=', $field, 2)[0]);
            if ($field !== '' && (!in_array($key, $keys, true) || isset($seen[$key]))) {
                throw new JobError('fm_input', t('پارامتر تکراری یا نامعتبر در درخواست وجود دارد.'), 400);
            }
            $seen[$key] = true;
        }
    }
    if ((isset($_POST['durable_batch']) && !$durable) || ($previewMode !== '' && !$preview)) {
        throw new JobError('fm_input', t('پارامترهای درخواست معتبر نیستند.'), 400);
    }
    $current = safeRelativePathFromRequest('current_path');
    $action = request_string($_POST, 'action');
    DirectoryMergePlan::requirePolicy(str_starts_with($action, 'bulk_') ? substr($action, 5) : $action, $policy);
    if ($preview && !in_array($action, ['copy', 'move', 'bulk_copy', 'bulk_move'], true)) {
        throw new JobError('fm_conflict_policy', 'سیاست تعارض برای این عملیات معتبر نیست.', 422);
    }
    if (($advanced || $requestId !== '') && ($repeated || !preg_match('/\A[a-f0-9]{32}\z/D', $requestId))) {
        throw new JobError('fm_repeated', t('درخواست تکراری یا نامعتبر است. وضعیت فعلی را بازخوانی کنید.'), 409);
    }
    if ($mode !== '' && !in_array($mode, ['direct', 'background'], true)) {
        throw new JobError('fm_input', t('روش اجرای عملیات معتبر نیست.'), 400);
    }
    $operations = new FileManagerOperations(new ProgressManager());
    if ($action === 'recover') {
        $result = $operations->recover(request_string($_POST, 'operation_id'));
    } elseif ($action === 'mkdir') {
        $parent = safeRelativePathFromRequest('target_path');
        $name = FileManagerState::relative(request_string($_POST, 'new_name'));
        $result = $operations->createDirectory($name === '' || $parent === '' ? $name : $parent . '/' . $name);
    } elseif (str_starts_with($action, 'bulk_')) {
        $result = FileManagerBatch::run($action, request_string($_POST, 'items'),
            safeRelativePathFromRequest('target_path'), $csrf, $queued, $requestId, $policy, $preview, $durable, $backgroundPreview);
    } else {
        $source = safeRelativePathFromRequest('item_path');
        $base = basename($source);
        $destination = match ($action) {
            'delete' => null,
            'rename' => managerDestination(getParentRelativePath($source), request_string($_POST, 'new_name')),
            'move', 'copy' => managerDestination(safeRelativePathFromRequest('target_path'), $base),
            default => throw new JobError('fm_action', t('عملیات مدیریت فایل معتبر نیست.'), 400),
        };
        $guard = request_string($_POST, 'item_guard');
        if ($preview) {
            if ($destination === null) {
                throw new JobError('fm_conflict_policy', 'سیاست تعارض برای این عملیات معتبر نیست.', 422);
            }
            $result = ['status' => 'preview'] + FileOperationQueue::preview($action, $source, $destination, $policy, $csrf,
                    $requestId === '' ? null : $requestId, $guard, $backgroundPreview)
                + ['message' => t('پیش‌نمایش تعارض')];
        } elseif ($queued) {
            $job = FileOperationQueue::enqueue($action === 'delete' ? 'trash' : $action, $source, $destination,
                $guard, $csrf, requestId: $requestId === '' ? null : $requestId, conflictPolicy: $policy,
                previewToken: request_string($_POST, 'preview_token'));
            $result = ['status'=>'queued', 'operation_id'=>$job['id'], 'message'=>t('عملیات در صف ثبت شد.')];
        } else {
            $result = $operations->run($action, $source, $destination, $guard, $csrf);
        }
    }
    $statusCode = match ($result['status']) {
        'success', 'preview' => 200,
        'queued' => 202,
        'partial' => $queued ? 202 : 409,
        default => 409,
    };
} catch (Throwable $failure) {
    $reason = $failure instanceof JobError ? $failure->reason : 'fm_internal';
    $result = ['status' => match ($reason) {
        'busy' => 'busy', 'fm_recovery', 'fm_journal', 'fm_recovery_required' => 'recovery_required',
        'fm_exists', 'fm_job_conflict', 'fm_stale', 'fm_reserved', 'fm_merge_stale', 'fm_merge_target' => 'conflict', default => 'rejected',
    }, 'reason' => $reason, 'recovery_required' => in_array($reason, ['fm_recovery', 'fm_journal', 'fm_recovery_required'], true),
        'message' => $failure instanceof JobError ? $failure->getMessage() : t('اجرای عملیات فایل کامل نشد.')];
    $statusCode = $failure instanceof JobError ? $failure->httpStatus : 503;
}

$result['quota_status'] = ($result['reason'] ?? null) === 'fm_quota' ? 'EXCEEDED' : 'UNKNOWN';
if (request_string($_SERVER, 'HTTP_ACCEPT') === 'application/json') {
    json_response($result, $statusCode);
}
if (session_start()) {
    if (isLoggedIn()) {
        $_SESSION['file_manager_result'] = $result;
    }
    session_write_close();
}
header('Location: downloadFileManager.php?' . buildQuery(['path' => $current]), true, 303);

function managerDestination(string $parent, string $name): string
{
    if (!valid_component($name)) {
        throw new JobError('fm_invalid_name', t('نام فایل یا پوشهٔ مقصد معتبر نیست.'), 400);
    }
    return FileManagerState::relative($parent === '' ? $name : $parent . '/' . $name);
}
