<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/Batch.php';
require_once __DIR__ . '/lib/Operations.php';
require_once dirname(__DIR__) . '/lib/TransferConsole.php';

const QUEUE_TYPES = [
    'bulk'=>'fm.batchTitle', 'copy'=>'کپی', 'move'=>'انتقال', 'trash'=>'انتقال به سطل زباله',
    'restore'=>'بازیابی از سطل زباله', 'purge'=>'حذف دائمی',
    'media-rename'=>'تغییر نام گروهی', 'media-undo'=>'بازگردانی مسیر', 'media-hash'=>'SHA-256',
    'media-storage'=>'تحلیل فضا', 'media-duplicates'=>'فایل‌های تکراری', 'media-zip'=>'ساخت ZIP',
    'media-extract'=>'استخراج ZIP', 'media-export'=>'گزارش لینک', 'media-history'=>'تطبیق تاریخچه',
];
const QUEUE_STATES = [
    'pending'=>'در انتظار', 'queued'=>'در صف', 'scanning'=>'در حال بررسی فایل‌ها', 'running'=>'در حال اجرا',
    'verifying'=>'در حال راستی‌آزمایی', 'finalizing'=>'در حال پایان دادن', 'retry_wait'=>'در انتظار تلاش مجدد',
    'paused'=>'مکث‌شده', 'awaiting_approval'=>'fm.mergeApproval', 'interrupted'=>'متوقف‌شده', 'completed'=>'تکمیل‌شده',
    'partially_completed'=>'تکمیل جزئی', 'failed'=>'ناموفق', 'recovery_required'=>'نیازمند بازیابی',
    'cancelled'=>'لغوشده', 'skipped'=>'fm.batchSkipped', 'processing'=>'در حال اجرا',
];
const QUEUE_PHASES = [
    'prepare'=>'آماده‌سازی', 'inventory'=>'فهرست‌برداری', 'scan_move'=>'فهرست‌برداری', 'scan_copy'=>'فهرست‌برداری',
    'transfer_copy'=>'انتقال و راستی‌آزمایی داده', 'validate_copy'=>'transfer.validating', 'transfer'=>'انتقال و راستی‌آزمایی داده',
    'merge_scan'=>'فهرست‌برداری', 'merge_plan'=>'fm.mergePlanning', 'merge_approval'=>'fm.mergeApproval',
    'merge_validate'=>'transfer.validating', 'merge_cleanup'=>'پاک‌سازی موقت',
    'validate_move'=>'transfer.validating', 'merge'=>'transfer.merging', 'verifying'=>'در حال راستی‌آزمایی',
    'ready'=>'آمادهٔ انتشار', 'publishing'=>'در حال انتشار', 'published'=>'منتشرشده',
    'removing_source'=>'در حال برداشتن مبدأ', 'history'=>'ثبت تاریخچه',
    'cleanup'=>'پاک‌سازی موقت', 'purging'=>'حذف دائمی', 'done'=>'پایان',
];
const QUEUE_FILTERS = [
    'all'=>['همهٔ عملیات', []],
    'running'=>['در حال اجرا', ['scanning','running','verifying','finalizing']],
    'queued'=>['در صف', ['pending','queued','retry_wait']],
    'paused'=>['مکث‌شده', ['paused','awaiting_approval']],
    'completed'=>['تکمیل‌شده', ['completed']],
    'partial'=>['تکمیل جزئی', ['partially_completed']],
    'failed'=>['transfer.failedOrPartial', ['failed','partially_completed']],
    'recovery'=>['نیازمند بازیابی', ['interrupted','recovery_required']],
    'cancelled'=>['لغوشده', ['cancelled']],
];
const QUEUE_REPORT_FIELDS = [
    'id','type','state','phase','source','destination','created_at','started_at','updated_at','finished_at',
    'bytes','total_bytes','committed_bytes','processed_bytes','verified_bytes','reprocessed_bytes',
    'total_files','processed_files','successful_files','failed_files','checkpoint_count','attempts','retries','reason',
    'copy_ms','verify_ms','fsync_ms','journal_ms','lock_ms','peak_memory_bytes',
    'conflict_policy','metadata_bytes','processed_entries','remaining_entries','merged_directories',
    'replaced_files','skipped_files','renamed_conflicts','type_conflicts',
    'inventory_entries','validation_entries','total_entries','merge_planned','merge_plan_ms',
    'merge_manifest_bytes','merge_plan_bytes','copied_files','moved_files','peak_slice_ms',
];

$method = request_string($_SERVER, 'REQUEST_METHOD');
if (!in_array($method, ['GET','POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}
if ($method === 'POST' && !csrf_valid()) {
    http_response_code(403);
    exit(t('نشانهٔ امنیتی درخواست معتبر نیست.'));
}
$csrf = csrf_token();
$flash = $_SESSION['file_queue_notice'] ?? null;
if (request_string($_GET, 'view') !== 'live') {
    touch_session();
    unset($_SESSION['file_queue_notice']);
}
session_write_close();
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; " . SiteBranding::imagePolicy());

$tab = request_string($_GET, 'tab') === 'trash' ? 'trash' : 'jobs';
$state = request_string($_GET, 'state');
$state = isset(QUEUE_FILTERS[$state]) ? $state : 'all';
$jobId = request_string($_GET, 'job');
$query = request_string($_GET, 'q');
$query = strlen($query) <= 400 && preg_match('//u', $query) ? $query : '';
$sort = request_string($_GET, 'sort');
$sort = in_array($sort, ['new','old','name','size'], true) ? $sort : 'new';
$rawPage = request_string($_GET, 'page');
$page = preg_match('/\A[0-9]{1,6}\z/D', $rawPage) ? max(1, (int)$rawPage) : 1;
$confirmation = null;
$overview = ['jobs'=>[], 'trash'=>[], 'retention_days'=>0, 'worker_busy'=>false];
$available = true;

try {
    if ($method === 'POST') {
        $command = request_string($_POST, 'command');
        $tab = in_array($command, ['restore','review_purge','review_all','review_expired','purge','retention'], true) ? 'trash' : 'jobs';
        fmQueueValidatePost();
        $id = request_string($_POST, 'job_id');
        if (in_array($command, ['pause','resume','retry','cancel','recover'], true)) {
            $job = FileOperationQueue::control(fmQueueId($id), $command === 'recover' ? 'retry' : $command);
            $statusMessage = !empty($job['cancel_requested']) && $job['state'] !== 'cancelled' ? t('transfer.cancelPending')
                : (!empty($job['pause_requested']) ? t('transfer.pausePending')
                    : t('درخواست ثبت شد. وضعیت کنونی: ') . fmQueueState($job['state']));
            fmQueueRedirect('jobs', ['message'=>$statusMessage], $id);
        }
        if ($command === 'approve_merge') {
            FileOperationQueue::approveMerge(fmQueueId($id), $csrf, request_string($_POST, 'approval_token'),
                request_string($_POST, 'confirm_replace') === 'yes');
            fmQueueRedirect('jobs', ['message'=>t('fm.mergeValidating')], $id);
        }
        if ($command === 'step') {
            $job = FileOperationQueue::step($id === '' ? null : fmQueueId($id), microtime(true) + 2.0);
            fmQueueRedirect('jobs', ['message'=>$job === null ? t('در این نوبت کاری اجرا نشد. صف یا وضعیت Worker را بررسی کنید.')
                : t('یک نوبت اجرا شد. وضعیت کنونی: ') . fmQueueState($job['state'])], $id);
        }
        if ($command === 'retention') {
            $days = request_string($_POST, 'retention_days');
            if (!preg_match('/\A[0-9]{1,3}\z/D', $days) || (int)$days > 365) {
                throw new JobError('retention_days', t('مدت نگه‌داری باید از صفر تا ۳۶۵ روز باشد.'), 422);
            }
            if ((int)$days > 0 && request_string($_POST, 'enable_expiry') !== 'yes') {
                throw new JobError('retention_confirmation', t('فعال‌سازی حذف خودکار به تأیید شما نیاز دارد.'), 422);
            }
            FileOperationQueue::setRetention((int)$days);
            fmQueueRedirect('trash', ['message'=>t('سیاست نگه‌داری ذخیره شد.')]);
        }
        if (!in_array($command, ['restore','review_purge','review_all','review_expired','purge'], true)) {
            throw new JobError('queue_command', t('دستور عملیات معتبر نیست.'), 400);
        }
        $overview = FileOperationQueue::overview($tab === 'trash', $tab === 'jobs');
        if (in_array($command, ['review_all','review_expired'], true)) {
            $candidates = array_values(array_filter($overview['trash'], static fn(array $item): bool =>
                fmQueueTrashReady($item) && ($command === 'review_all' || !empty($item['eligible']))));
            $ids = array_column(array_slice($candidates, 0, FileManagerBatch::MAX_ITEMS), 'id');
        } else {
            $ids = fmQueueTrashIds($_POST['trash_ids'] ?? []);
        }
        $items = array_intersect_key(array_column($overview['trash'], null, 'id'), array_flip($ids));
        if ($ids === []) {
            throw new JobError('trash_empty', t('موردی برای این عملیات انتخاب نشده یا در دسترس نیست.'), 422);
        }
        if (str_starts_with($command, 'review_')) {
            if (count($items) !== count($ids) || array_filter($items, static fn(array $item): bool => !fmQueueTrashReady($item))) {
                throw new JobError('trash_changed', t('بعضی از موارد تغییر کرده‌اند یا عملیات دیگری دارند. فهرست را بازخوانی کنید.'), 409);
            }
            $requestId = bin2hex(random_bytes(16));
            $confirmation = [
                'items'=>$items, 'request_id'=>$requestId, 'signature'=>fmQueueSignature($ids, $requestId, $csrf),
                'remaining'=>isset($candidates) ? count($candidates) - count($ids) : 0,
            ];
        } else {
            $requestId = fmQueueId(request_string($_POST, 'request_id'));
            sort($ids, SORT_STRING);
            if ($command === 'purge' && !hash_equals(fmQueueSignature($ids, $requestId, $csrf), request_string($_POST, 'signature'))) {
                throw new JobError('trash_confirmation', t('تأیید حذف معتبر نیست. موارد را دوباره بررسی کنید.'), 422);
            }
            $alternate = $command === 'restore' && request_string($_POST, 'alternate_target') === 'yes';
            $target = $alternate ? FileManagerState::relative(request_string($_POST, 'restore_target')) : null;
            if ($target !== null && (managerEntry($target)['mode'] & 0170000) !== 0040000) {
                throw new JobError('trash_destination', t('مقصد بازیابی باید یک پوشه باشد.'), 422);
            }
            $accepted = 0;
            $errors = [];
            foreach ($ids as $index => $trashId) {
                try {
                    $item = $items[$trashId] ?? null;
                    $destination = $item !== null && $target !== null
                        ? FileManagerState::relative(($target === '' ? '' : $target . '/') . basename($item['source'])) : null;
                    $itemRequest = substr(hash('sha256', $requestId . ':' . $index), 0, 32);
                    FileOperationQueue::enqueue($command, null, $destination, trashId: $trashId, requestId: $itemRequest);
                    $accepted++;
                } catch (JobError $error) {
                    $errors[] = ['source'=>$items[$trashId]['source'] ?? $trashId, 'message'=>t($error->getMessage())];
                }
            }
            fmQueueRedirect('trash', ['message'=>t('queue.accepted', ['accepted'=>I18n::number($accepted), 'total'=>I18n::number(count($ids))]),
                'errors'=>$errors, 'error'=>$accepted === 0]);
        }
    } else {
        $overview = FileOperationQueue::overview($tab === 'trash', $tab === 'jobs');
        if ($jobId !== '') {
            fmQueueId($jobId);
            if (!in_array($jobId, array_column($overview['jobs'], 'id'), true)) {
                throw new JobError('queue_missing', t('این عملیات در تاریخچهٔ موجود پیدا نشد.'), 404);
            }
        }
        $format = request_string($_GET, 'export');
        if ($format !== '') {
            fmQueueExport($overview['jobs'], $jobId, $format);
        }
    }
} catch (Throwable $failure) {
    $failure = $failure instanceof JobError ? $failure : new JobError('queue_unavailable', t('خواندن یا ثبت وضعیت عملیات فایل ممکن نشد.'), 503);
    http_response_code($failure->httpStatus);
    $available = $failure->httpStatus < 500;
    $flash = ['message'=>t($failure->getMessage()), 'error'=>true];
    if (request_string($_GET, 'view') === 'live') {
        json_response($flash, $failure->httpStatus);
    }
    if ($method === 'POST' && $overview['jobs'] === [] && $overview['trash'] === []) {
        try {
            $overview = FileOperationQueue::overview();
        } catch (Throwable $unavailable) {
            $available = false;
        }
    }
}

$jobs = array_values(array_filter($overview['jobs'], static fn(array $job): bool => $jobId !== ''
    ? $job['id'] === $jobId : ($state === 'all' || in_array($job['state'], QUEUE_FILTERS[$state][1], true))));
usort($jobs, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']) ?: strcmp($b['id'], $a['id']));
$trash = $overview['trash'];
$days = $overview['retention_days'];
$workerBusy = !empty($overview['worker_busy']);

if ($tab === 'jobs' && $method === 'GET' && request_string($_GET, 'view') === 'live') {
    header('Content-Type: text/html; charset=UTF-8');
    fmQueueJobs($jobs, $page, $csrf, $workerBusy, $state, $jobId);
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once dirname(__DIR__) . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= SiteBranding::title($tab === 'trash' ? t('سطل زباله') : t('مرکز عملیات فایل')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <?php ApplicationShell::head(); ?>
    <?php TransferConsole::head(); ?>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start($tab === 'trash' ? 'trash' : 'operations'); ?>
<main class="container queue-page transfer-console transfer-queue">
    <header class="transfer-heading">
        <h1><?= $tab === 'trash' ? t('سطل زباله') : t('مرکز عملیات فایل') ?></h1>
        <div class="transfer-controls">
            <a class="transfer-button" href="downloadFileManager.php"><?= ApplicationShell::icon('folder') ?><?= th('مدیریت فایل') ?></a>
        </div>
    </header>
    <nav class="transfer-switcher" aria-label="<?= th('transfer.related') ?>">
        <a class="transfer-button" href="operations.php"<?= $tab === 'jobs' ? ' aria-current="location"' : '' ?>><?= ApplicationShell::icon('queue') ?><?= th('مرکز عملیات فایل') ?></a>
        <a class="transfer-button" href="operations.php?tab=trash"<?= $tab === 'trash' ? ' aria-current="location"' : '' ?>><?= ApplicationShell::icon('trash') ?><?= th('سطل زباله') ?></a>
    </nav>
    <?php if (is_array($flash)): ?>
        <div class="alert <?= !empty($flash['error']) ? 'error' : 'success' ?>" role="status"><?= e($flash['message']) ?>
            <?php if (!empty($flash['errors'])): ?><ul>
                <?php foreach ($flash['errors'] as $error): ?><li><bdi><?= e($error['source']) ?></bdi> · <?= e($error['message']) ?></li><?php endforeach; ?>
            </ul><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($available && $tab === 'jobs'): ?>
        <section class="transfer-panel" aria-label="<?= th('صف و تاریخچهٔ عملیات') ?>">
            <div class="transfer-panel-body">
                <p class="transfer-quiet"><?= th('صف روی سرور ذخیره می‌شود. برای ادامهٔ خودکار پس از بستن مرورگر، اجرای زمان‌بندی‌شدهٔ Worker لازم است.') ?></p>
                <?php TransferConsole::worker(); ?>
                <div class="transfer-controls queue-tools">
            <?php if ($jobId !== ''): ?>
                <a href="operations.php"><?= th('بازگشت به همهٔ عملیات') ?></a>
            <?php else: ?>
                <form method="get" action="operations.php" class="transfer-controls">
                    <label class="transfer-field"><span><?= th('وضعیت') ?></span><select name="state">
                        <?php foreach (QUEUE_FILTERS as $value=>$filter): ?>
                            <option value="<?= e($value) ?>"<?= $value === $state ? ' selected' : '' ?>><?= th($filter[0]) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <button type="submit"><?= th('اعمال فیلتر') ?></button>
                </form>
            <?php endif; ?>
            <?php fmQueueControl('step', t('اجرای یک نوبت از صف'), $csrf); ?>
            <a class="transfer-button" href="<?= e(fmQueueUrl($jobId !== '' ? ['job'=>$jobId] : ['state'=>$state,'page'=>$page])) ?>"><?= th('بازخوانی') ?></a>
            <?php fmQueueExports($jobId); ?>
                </div>
            </div>
        </section>
        <p id="queue-poll-status" role="status" hidden></p>
        <?php fmQueueJobs($jobs, $page, $csrf, $workerBusy, $state, $jobId); ?>
    <?php elseif ($available): ?>
        <?php if ($confirmation !== null): ?>
            <?php fmQueueConfirmation($confirmation, $csrf); ?>
        <?php else: ?>
            <?php fmQueueTrash($trash, $days, $query, $sort, $page, $csrf); ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php TransferConsole::dialogs($tab === 'trash'); ?>
</main>
<script src="assets/js/operations.js" defer></script>
<?php ApplicationShell::end(); ?>
</body>
</html>
<?php

function fmQueueValidatePost(): void
{
    $keys = ['csrf','command','job_id','retention_days','enable_expiry','trash_ids','request_id','signature',
        'alternate_target','restore_target','approval_token','confirm_replace'];
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 16000) {
        throw new JobError('queue_input', t('اندازهٔ درخواست از حد مجاز بیشتر است.'), 413);
    }
    foreach ($_POST as $key=>$value) {
        if (!in_array($key, $keys, true)
            || ($key === 'trash_ids' ? !is_array($value) : !is_string($value) || strlen($value) > 4000)) {
            throw new JobError('queue_input', t('پارامترهای درخواست معتبر نیستند.'), 400);
        }
    }
    if (strtolower(trim(explode(';', request_string($_SERVER, 'CONTENT_TYPE'), 2)[0])) === 'application/x-www-form-urlencoded') {
        $body = file_get_contents('php://input', false, null, 0, 16001);
        if ($body === false || strlen($body) > 16000) {
            throw new JobError('queue_input', t('اندازهٔ درخواست از حد مجاز بیشتر است.'), 413);
        }
        $seen = [];
        foreach (explode('&', $body) as $field) {
            $key = urldecode(explode('=', $field, 2)[0]);
            if ($field !== '' && $key !== 'trash_ids[]' && (!in_array($key, $keys, true) || isset($seen[$key]))) {
                throw new JobError('queue_input', t('پارامتر تکراری یا نامعتبر در درخواست وجود دارد.'), 400);
            }
            $seen[$key] = true;
        }
    }
}

function fmQueueId(string $id): string
{
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
        throw new JobError('queue_id', t('شناسهٔ عملیات معتبر نیست.'), 400);
    }
    return $id;
}

function fmQueueTrashIds($values): array
{
    if (!array_is_list($values) || count($values) > FileManagerBatch::MAX_ITEMS
        || count(array_filter($values, 'is_string')) !== count($values)) {
        throw new JobError('trash_selection', t('هر درخواست حداکثر هشت مورد معتبر دارد.'), 422);
    }
    $values = array_map('fmQueueId', $values);
    if (count(array_unique($values)) !== count($values)) {
        throw new JobError('trash_selection', t('یک مورد چند بار انتخاب شده است.'), 422);
    }
    return $values;
}

function fmQueueSignature(array $ids, string $requestId, string $csrf): string
{
    sort($ids, SORT_STRING);
    return hash_hmac('sha256', "purge\0" . $requestId . "\0" . implode(',', $ids), $csrf);
}

function fmQueueRedirect(string $tab, array $notice, string $id = ''): never
{
    if (session_start()) {
        if (isLoggedIn()) {
            $_SESSION['file_queue_notice'] = $notice;
        }
        session_write_close();
    }
    $url = $tab === 'trash' ? fmQueueUrl(['tab'=>'trash']) : fmQueueUrl($id === '' ? [] : ['job'=>$id]);
    header('Location: ' . $url, true, 303);
    exit;
}

function fmQueueUrl(array $options = []): string
{
    return 'operations.php' . ($options === [] ? '' : '?' . buildQuery($options));
}

function fmQueueState(string $state): string
{
    return t(QUEUE_STATES[$state] ?? 'نامشخص');
}

function fmQueueControl(string $command, string $label, string $csrf, string $id = '', string $subject = ''): void
{
    ?>
    <form method="post" action="operations.php" class="queue-control"<?= $command === 'cancel' ? ' data-queue-confirm="' . e($subject) . '"' : '' ?>>
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <?php if ($id !== ''): ?><input type="hidden" name="job_id" value="<?= e($id) ?>"><?php endif; ?>
        <button type="submit" name="command" value="<?= e($command) ?>"<?= $command === 'cancel' ? ' class="danger"' : '' ?>><?= e($label) ?></button>
    </form>
    <?php
}

function fmQueuePage(array $rows, int $page, int $limit): array
{
    $pages = max(1, (int)ceil(count($rows) / $limit));
    $page = min($page, $pages);
    return [array_slice($rows, ($page - 1) * $limit, $limit), $page, $pages];
}

function fmQueuePager(int $page, int $pages, array $options): void
{
    if ($pages < 2) {
        return;
    }
    ?>
    <nav class="pager" aria-label="<?= th('صفحه‌بندی') ?>">
        <?php if ($page > 1): ?><a href="<?= e(fmQueueUrl($options + ['page'=>$page - 1])) ?>"><?= th('قبلی') ?></a><?php endif; ?>
        <span><?= th('صفحهٔ') ?> <?= $page ?> <?= th('از') ?> <?= $pages ?></span>
        <?php if ($page < $pages): ?><a href="<?= e(fmQueueUrl($options + ['page'=>$page + 1])) ?>"><?= th('بعدی') ?></a><?php endif; ?>
    </nav>
    <?php
}

function fmQueueValue(?int $value, bool $bytes = false): string
{
    return $value === null ? t('نامشخص') : ($bytes ? formatBytes($value) : I18n::number($value));
}

function fmQueueTime(?string $value): string
{
    $stamp = $value === null ? false : strtotime($value);
    return $stamp === false ? '—' : I18n::dateTime($stamp) . ' UTC';
}

function fmQueueDuration(?int $seconds): string
{
    if ($seconds === null) {
        return '—';
    }
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
}

function fmQueueJobs(array $jobs, int $page, string $csrf, bool $workerBusy, string $state, string $jobId): void
{
    [$rows, $page, $pages] = fmQueuePage($jobs, $page, 12);
    ?>
    <section id="queue-jobs" aria-label="<?= th('صف و تاریخچهٔ عملیات') ?>">
        <header class="transfer-section-heading">
            <h2><?= th('صف و تاریخچهٔ عملیات') ?></h2>
            <div class="transfer-execution">
                <span><?= th('تعداد موارد') ?> <?= I18n::number(count($jobs)) ?></span>
                <span><?= th('وضعیت Worker ·') ?> <?= $workerBusy ? t('در حال پردازش') : t('اکنون عملیات فعالی ندارد') ?></span>
            </div>
        </header>
        <?php if ($rows === []): ?><p class="transfer-empty"><?= th('عملیاتی برای نمایش وجود ندارد.') ?></p><?php endif; ?>
        <div class="queue-grid">
        <?php foreach ($rows as $job): ?>
            <?php fmQueueJob($job, $csrf, $jobId !== ''); ?>
        <?php endforeach; ?>
        </div>
        <?php fmQueuePager($page, $pages, ['state'=>$state]); ?>
    </section>
    <?php
}

function fmQueueJob(array $job, string $csrf, bool $detailed): void
{
    $state = $job['state'];
    $phase = $job['phase'] ?? '';
    $id = $job['id'];
    $source = $job['source'] ?? $job['trash_source'] ?? null;
    $total = $job['total_bytes'] ?? null;
    $processed = $job['bytes'] ?? null;
    $rateBytes = $job['processed_bytes'] ?? null;
    $started = isset($job['started_at']) ? strtotime($job['started_at']) : false;
    $ended = isset($job['finished_at']) ? strtotime($job['finished_at']) : false;
    $elapsed = $started !== false ? max(0, ($ended === false ? time() : $ended) - $started) : null;
    $percent = $total > 0 && $processed !== null && ($rateBytes !== null || $phase === 'transfer')
        ? min($state === 'completed' ? 100 : 99, 100 * $processed / $total) : null;
    $rate = $elapsed > 0 && $rateBytes > 0 ? (int)($rateBytes / $elapsed) : null;
    $lastError = $job['reason'] ?? null;
    if ($lastError === 'fm_directory_noreplace') {
        $lastError = t(FileManagerOperations::DIRECTORY_PUBLICATION_UNAVAILABLE);
    } elseif ($lastError === 'fm_merge_stale') {
        $lastError = t(DirectoryMergePlan::STALE);
    } elseif ($lastError === 'fm_merge_expired') {
        $lastError = t('fm.mergeExpired');
    } elseif ($lastError === 'fm_merge_changed') {
        $lastError = t('مسیر یا هویت یکی از اعضای ادغام تغییر کرده و به بررسی نیاز دارد.');
    }
    $title = t(QUEUE_TYPES[$job['type']] ?? 'عملیات فایل');
    $canStep = in_array($state, ['queued','running','retry_wait'], true);
    $pending = $job['pending_command'] ?? (!empty($job['cancel_requested']) ? 'cancel' : null);
    $canCancel = in_array($state, ['queued','running','retry_wait','paused','recovery_required','awaiting_approval'], true)
        && in_array($phase, ['prepare','inventory','scan_move','scan_copy','transfer_copy','validate_copy','transfer','ready','merge',
            'merge_scan','merge_plan','merge_approval','merge_validate'], true) && $pending !== 'cancel';
    ?>
    <article class="queue-card transfer-record" data-queue-id="<?= e($id) ?>" data-state="<?= e($state) ?>" data-phase="<?= e($phase) ?>"
             data-bytes="<?= $processed ?>" data-total="<?= $total ?>" data-rate-bytes="<?= $rateBytes ?>">
        <header class="queue-card-heading">
            <h2><?php if ($detailed): ?><?= e($title) ?><?php else: ?><a href="<?= e(fmQueueUrl(['job'=>$id])) ?>"><?= e($title) ?></a><?php endif; ?></h2>
            <span class="transfer-badge" data-state="<?= e($state) ?>"><?= e(fmQueueState($state)) ?></span>
        </header>
        <dl class="transfer-phase">
            <dt><?= th('مرحلهٔ فعلی') ?></dt><dd><?= th(QUEUE_PHASES[$phase] ?? 'نامشخص') ?></dd>
        </dl>
        <?php if ($pending === 'cancel' && $state !== 'cancelled'): ?><p class="transfer-quiet"><?= th($job['type'] === 'bulk' ? 'fm.batchCancelPending' : 'transfer.cancelPending') ?></p>
        <?php elseif ($pending === 'pause'): ?><p class="transfer-quiet"><?= th('transfer.pausePending') ?></p>
        <?php elseif ($pending === 'unknown'): ?><p class="transfer-quiet"><?= th('transfer.stale') ?></p><?php endif; ?>
        <dl class="queue-metrics queue-paths">
            <?php if (is_string($source)): ?><div><dt><?= th('مبدأ') ?></dt><dd><bdi><?= e($source) ?></bdi></dd></div><?php endif; ?>
            <?php if (is_string($job['destination'] ?? null)): ?><div><dt><?= th('مقصد') ?></dt><dd><bdi><?= e($job['destination']) ?></bdi></dd></div><?php endif; ?>
        </dl>
        <?php if (isset($job['conflict_policy'])): ?>
        <dl class="queue-metrics">
            <div><dt><?= th('سیاست تعارض') ?></dt><dd><bdi><?= e($job['conflict_policy']) ?></bdi></dd></div>
            <div><dt><?= th('بایت منتقل‌شده با تغییر متادیتا') ?></dt><dd><?= e((string)($job['metadata_bytes'] ?? 0)) ?></dd></div>
            <div><dt><?= th('اعضای بررسی‌شده') ?></dt><dd><?= e((string)($job['processed_entries'] ?? 0)) ?></dd></div>
            <?php foreach (['merged_directories'=>'transfer.mergedFolders','replaced_files'=>'transfer.replacedFiles',
                'skipped_files'=>'transfer.skippedFiles','renamed_conflicts'=>'transfer.renamedConflicts',
                'type_conflicts'=>'تعارض نوع عضو','remaining_entries'=>'transfer.remainingEntries'] as $metric=>$label): ?>
                <?php if (isset($job[$metric])): ?><div><dt><?= th($label) ?></dt><dd><?= I18n::number($job[$metric]) ?></dd></div><?php endif; ?>
            <?php endforeach; ?>
        </dl>
        <?php endif; ?>
        <?php if (isset($job['inventory_entries'])): ?>
        <dl class="queue-metrics">
            <div><dt><?= th('اعضای فهرست‌شده') ?></dt><dd data-operation-inventory="<?= (int)$job['inventory_entries'] ?>"><?= I18n::number($job['inventory_entries']) ?></dd></div>
            <div><dt><?= th('transfer.validatedEntries') ?></dt><dd><?= e(fmQueueValue($job['validation_entries'] ?? null)) ?></dd></div>
            <div><dt><?= th('بایت منتقل‌شده با تغییر متادیتا') ?></dt><dd><?= e((string)($job['metadata_bytes'] ?? 0)) ?></dd></div>
        </dl>
        <?php endif; ?>
        <?php if ($percent !== null): ?>
            <div class="queue-progress"><progress value="<?= $percent ?>" max="100" aria-label="<?= th('پیشرفت انتقال داده') ?>"></progress><bdi><?= I18n::number($percent, 1) ?><?= th('٪') ?></bdi></div>
        <?php endif; ?>
        <?php if ($rateBytes > 0 || $phase === 'transfer'): ?>
        <dl class="queue-metrics">
            <div><dt><?= th('حجم پردازش‌شده') ?></dt><dd><bdi><?= e(fmQueueValue($rateBytes, true)) ?></bdi></dd></div>
            <div><dt><?= th('حجم کل') ?></dt><dd><bdi><?= e(fmQueueValue($total, true)) ?></bdi></dd></div>
            <div><dt><?= th('سرعت فعلی') ?></dt><dd data-queue-speed>—</dd></div>
            <div><dt><?= th('سرعت متوسط') ?></dt><dd><bdi><?= $rate === null ? '—' : e(formatBytes($rate)) . '/s' ?></bdi></dd></div>
            <div><dt><?= th('زمان سپری‌شده') ?></dt><dd><bdi><?= e(fmQueueDuration($elapsed)) ?></bdi></dd></div>
            <div><dt><?= th('زمان باقی‌ماندهٔ تقریبی') ?></dt><dd data-queue-eta>—</dd></div>
        </dl>
        <?php endif; ?>
        <?php if ($lastError !== null && $lastError !== ''): ?><p class="queue-error"><?= th('آخرین خطا ·') ?> <bdi><?= e($lastError) ?></bdi></p><?php endif; ?>
        <details data-queue-details="main"<?= $detailed ? ' open' : '' ?>>
            <summary><?= th('جزئیات عملیات') ?></summary>
            <dl class="queue-metrics">
                <div><dt><?= th('شناسه') ?></dt><dd><bdi><?= e($id) ?></bdi></dd></div>
                <div><dt><?= th('مرحلهٔ فعلی') ?></dt><dd><?= th(QUEUE_PHASES[$phase] ?? '—') ?></dd></div>
                <div><dt><?= th('فایل جاری') ?></dt><dd><bdi><?= e($job['current_file'] ?? '—') ?></bdi></dd></div>
                <div><dt><?= th('تعداد کل فایل‌ها') ?></dt><dd><?= e(fmQueueValue($job['total_files'] ?? null)) ?></dd></div>
                <div><dt><?= th('تعداد پردازش‌شده') ?></dt><dd><?= e(fmQueueValue($job['processed_files'] ?? null)) ?></dd></div>
                <div><dt><?= th('تعداد موفق') ?></dt><dd><?= e(fmQueueValue($job['successful_files'] ?? null)) ?></dd></div>
                <div><dt><?= th('تعداد ناموفق') ?></dt><dd><?= e(fmQueueValue($job['failed_files'] ?? null)) ?></dd></div>
                <div><dt><?= th('حجم منطقی انجام‌شده') ?></dt><dd><bdi><?= e(fmQueueValue($processed, true)) ?></bdi></dd></div>
                <div><dt><?= th('حجم ثبت‌شده') ?></dt><dd><bdi><?= e(fmQueueValue($job['committed_bytes'] ?? null, true)) ?></bdi></dd></div>
                <div><dt><?= th('حجم راستی‌آزمایی‌شده') ?></dt><dd><bdi><?= e(fmQueueValue($job['verified_bytes'] ?? null, true)) ?></bdi></dd></div>
                <div><dt><?= th('حجم بازپردازش') ?></dt><dd><bdi><?= e(fmQueueValue($job['reprocessed_bytes'] ?? null, true)) ?></bdi></dd></div>
                <div><dt><?= th('تعداد نقطهٔ ادامه') ?></dt><dd><?= e(fmQueueValue($job['checkpoint_count'] ?? null)) ?></dd></div>
                <div><dt><?= th('حجم کل') ?></dt><dd><bdi><?= e(fmQueueValue($total, true)) ?></bdi></dd></div>
                <div><dt><?= th('تعداد تلاش مجدد') ?></dt><dd><?= max(0, ($job['attempts'] ?? 0) - 1) ?></dd></div>
                <div><dt><?= th('ثبت درخواست') ?></dt><dd><bdi><?= e(fmQueueTime($job['created_at'])) ?></bdi></dd></div>
                <div><dt><?= th('شروع') ?></dt><dd><bdi><?= e(fmQueueTime($job['started_at'] ?? null)) ?></bdi></dd></div>
                <div><dt><?= th('پایان') ?></dt><dd><bdi><?= e(fmQueueTime($job['finished_at'] ?? null)) ?></bdi></dd></div>
                <div><dt><?= th('آخرین به‌روزرسانی') ?></dt><dd><bdi><?= e(fmQueueTime($job['updated_at'] ?? null)) ?></bdi></dd></div>
                <div><dt><?= th('آخرین فعالیت Worker') ?></dt><dd><bdi><?= e(fmQueueTime($job['heartbeat_at'] ?? null)) ?></bdi></dd></div>
                <?php if (isset($job['retry_at'])): ?><div><dt><?= th('تلاش مجدد بعدی') ?></dt><dd><bdi><?= e(fmQueueTime($job['retry_at'])) ?></bdi></dd></div><?php endif; ?>
            </dl>
            <?php foreach (['successful_items'=>t('موارد موفق'),'failed_items'=>t('موارد ناموفق'),'recovery_history'=>t('تاریخچهٔ بازیابی')] as $field=>$label): ?>
                <?php $entries = fmQueueReportItems($job[$field] ?? []); ?>
                <?php if ($entries !== []): ?>
                    <details data-queue-details="<?= e($field) ?>"><summary><?= e($label) ?></summary><ul>
                    <?php foreach ($entries as $entry): ?>
                        <li><bdi><?= e(implode(' · ', $entry)) ?></bdi></li>
                    <?php endforeach; ?>
                    </ul></details>
                <?php endif; ?>
            <?php endforeach; ?>
            <p><?php fmQueueExports($id); ?></p>
            <?php if (in_array($job['type'], MediaLibraryJobs::TYPES, true)): ?>
                <p><a href="library.php?<?= e(buildQuery(['id' => $id])) ?>"><?= th('نتیجهٔ کتابخانه') ?></a></p>
            <?php elseif ($job['type'] === 'move' && $state === 'completed' && !$job['directory']): ?>
                <p><a href="library.php?<?= e(buildQuery(['undo' => $id])) ?>"><?= th('بررسی بازگردانی انتقال') ?></a></p>
            <?php endif; ?>
        </details>
        <?php if ($job['large_merge'] ?? false): ?>
            <dl class="queue-metrics">
                <?php foreach (['inventory_entries'=>'اعضای فهرست‌شده','merge_planned'=>'fm.mergePlanned',
                    'validation_entries'=>'transfer.validatedEntries','processed_entries'=>'اعضای بررسی‌شده',
                    'copied_files'=>'fm.mergeCopied','moved_files'=>'fm.mergeMoved','total_entries'=>'fm.mergeEntries'] as $metric=>$label): ?>
                    <?php if (isset($job[$metric])): ?><div><dt><?= th($label) ?></dt><dd><?= I18n::number($job[$metric]) ?></dd></div><?php endif; ?>
                <?php endforeach; ?>
            </dl>
            <?php if ($detailed && $state === 'awaiting_approval') fmQueueMergeReview($id, $csrf); ?>
        <?php endif; ?>
        <?php $batch = $detailed && $job['type'] === 'bulk' ? fmQueueBatch($id) : null; ?>
        <div class="transfer-controls">
            <?php if ($canStep): ?>
                <?php fmQueueControl('step', t('اجرای یک نوبت'), $csrf, $id); ?>
                <?php if ($pending === null && $job['type'] !== 'bulk'): ?><?php fmQueueControl('pause', t('مکث'), $csrf, $id); ?><?php endif; ?>
                <?php if ($state === 'retry_wait'): ?><?php fmQueueControl('retry', t('تلاش مجدد'), $csrf, $id); ?><?php endif; ?>
            <?php elseif ($state === 'paused'): ?>
                <?php fmQueueControl('resume', t('ادامه'), $csrf, $id); ?>
            <?php elseif ($state === 'recovery_required'): ?>
                <?php fmQueueControl('recover', t('بررسی بازیابی'), $csrf, $id); ?>
            <?php endif; ?>
            <?php if ($batch !== null && $batch['can_retry'] && in_array($state, ['failed','partially_completed'], true)): ?>
                <?php fmQueueControl('retry', t('fm.batchRetry'), $csrf, $id); ?>
            <?php endif; ?>
            <?php if ($canCancel): ?><?php fmQueueControl('cancel', t($job['type'] === 'bulk' ? 'fm.batchCancel' : 'لغو'), $csrf, $id, $source ?? $title); ?><?php endif; ?>
        </div>
    </article>
    <?php
}

function fmQueueMergeReview(string $id, string $csrf): void
{
    $input = request_string($_GET, 'merge_page');
    $page = preg_match('/\A[0-9]{1,5}\z/D', $input) === 1 ? max(1, (int)$input) : 1;
    try {
        $review = FileOperationQueue::mergeReview($id, $csrf, $page);
    } catch (JobError $failure) {
        ?><p class="queue-error"><?= th($failure->getMessage()) ?></p><?php
        return;
    }
    $summary = $review['summary'];
    $labels = ['merge'=>'transfer.mergedFolders','mkdir'=>'fm.mergeNewFolders','add'=>'fm.mergeNewFiles',
        'replace'=>'transfer.replacedFiles','skip'=>'transfer.skippedFiles','keep'=>'transfer.renamedConflicts',
        'conflict'=>'تعارض نوع عضو'];
    ?>
    <section aria-label="<?= th('fm.mergeApproval') ?>">
        <h3><?= th('fm.mergeApproval') ?></h3>
        <dl class="queue-metrics">
        <?php foreach ($labels as $key=>$label): ?>
            <div><dt><?= th($label) ?></dt><dd><?= I18n::number($summary[$key]) ?></dd></div>
        <?php endforeach; ?>
        </dl>
        <p><?= th('fm.mergeReviewExpiry') ?> <time datetime="<?= e(gmdate('c',$review['expires'])) ?>"><?= e(gmdate('H:i', $review['expires'])) ?> UTC</time></p>
        <ul class="queue-paths">
            <?php foreach ($review['rows'] as $item): ?>
                <li><bdi><?= e($item['source'] === '' ? '.' : $item['source']) ?></bdi>
                    · <?= th($labels[$item['action']]) ?>
                    <?php if ($item['source'] !== $item['target']): ?><div><bdi><?= e($item['target']) ?></bdi></div><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <nav class="transfer-controls" aria-label="<?= th('صفحه‌بندی') ?>">
            <?php if ($review['page'] > 1): ?><a href="<?= e(fmQueueUrl(['job'=>$id,'merge_page'=>$review['page']-1])) ?>"><?= th('قبلی') ?></a><?php endif; ?>
            <span><?= I18n::number($review['page']) ?> / <?= I18n::number($review['pages']) ?></span>
            <?php if ($review['page'] < $review['pages']): ?><a href="<?= e(fmQueueUrl(['job'=>$id,'merge_page'=>$review['page']+1])) ?>"><?= th('بعدی') ?></a><?php endif; ?>
        </nav>
        <?php if ($summary['conflict'] === 0): ?>
            <form method="post" class="transfer-controls">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="job_id" value="<?= e($id) ?>">
                <input type="hidden" name="approval_token" value="<?= e($review['token']) ?>">
                <?php if ($summary['replace'] > 0): ?>
                    <label><input type="checkbox" name="confirm_replace" value="yes" required> <?= th('fm.confirmReplace') ?></label>
                <?php endif; ?>
                <button class="transfer-button" type="submit" name="command" value="approve_merge"><?= th('fm.mergeApprove') ?></button>
            </form>
        <?php else: ?>
            <p class="queue-error"><?= th('fm.mergeResolveTypes') ?></p>
        <?php endif; ?>
    </section>
    <?php
}

function fmQueueBatch(string $id): ?array
{
    $input = request_string($_GET, 'batch_page');
    $page = preg_match('/\A[0-9]{1,3}\z/D', $input) === 1 ? max(1, (int)$input) : 1;
    try {
        $batch = FileOperationQueue::batchResults($id, $page);
    } catch (JobError $failure) {
        ?><p class="queue-error"><?= th($failure->getMessage()) ?></p><?php
        return null;
    }
    ?>
    <section aria-label="<?= th('fm.batchResults') ?>">
        <h3><?= th('fm.batchResults') ?></h3>
        <dl class="queue-metrics queue-paths">
            <div><dt><?= th('fm.batchTotal') ?></dt><dd><?= I18n::number(array_sum($batch['counts'])) ?></dd></div>
            <div><dt><?= th('نوع عملیات') ?></dt><dd><?= th(QUEUE_TYPES[$batch['kind']]) ?></dd></div>
            <?php if ($batch['kind'] !== 'trash'): ?>
                <div><dt><?= th('مقصد') ?></dt><dd><bdi><?= e($batch['target'] === '' ? '/' : $batch['target']) ?></bdi></dd></div>
            <?php endif; ?>
            <?php foreach ($batch['counts'] as $state => $count): ?>
                <div><dt><?= e(fmQueueState($state)) ?></dt><dd><?= I18n::number($count) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <ul class="queue-paths">
            <?php foreach ($batch['rows'] as $row): ?>
                <li><bdi><?= e($row['source']) ?></bdi> · <?= e(fmQueueState($row['state'])) ?>
                    <?php if (is_string($row['destination'])): ?><div><bdi><?= e($row['destination']) ?></bdi></div><?php endif; ?>
                    <?php if (is_string($row['reason'])): ?><small><bdi><?= e($row['reason']) ?></bdi></small><?php endif; ?>
                    <?php if (isset($row['child']) && in_array($row['state'], ['processing','recovery_required'], true)): ?>
                        <a href="<?= e(fmQueueUrl(['job'=>$row['child']])) ?>"><?= th('وضعیت عملیات') ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <nav class="transfer-controls" aria-label="<?= th('صفحه‌بندی') ?>">
            <?php if ($batch['page'] > 1): ?><a href="<?= e(fmQueueUrl(['job'=>$id,'batch_page'=>$batch['page']-1])) ?>"><?= th('قبلی') ?></a><?php endif; ?>
            <span><?= I18n::number($batch['page']) ?> / <?= I18n::number($batch['pages']) ?></span>
            <?php if ($batch['page'] < $batch['pages']): ?><a href="<?= e(fmQueueUrl(['job'=>$id,'batch_page'=>$batch['page']+1])) ?>"><?= th('بعدی') ?></a><?php endif; ?>
        </nav>
    </section>
    <?php
    return $batch;
}

function fmQueueExports(string $id): void
{
    $options = $id === '' ? [] : ['job'=>$id];
    ?>
    <span class="queue-exports"><?= th('گزارش') ?>
    <?php foreach (['json'=>'JSON','csv'=>'CSV','txt'=>'TXT'] as $format=>$label): ?>
        <a href="<?= e(fmQueueUrl($options + ['export'=>$format])) ?>" download><?= e($label) ?></a>
    <?php endforeach; ?>
    </span>
    <?php
}

function fmQueueReportItems(array $entries): array
{
    $result = [];
    foreach (array_slice($entries, 0, 200) as $entry) {
        $fields = is_string($entry) ? ['path'=>$entry] : (is_array($entry) ? $entry : []);
        $row = [];
        foreach (['path','source','destination','status','state','action','reason','phase','at','bytes'] as $field) {
            $value = $fields[$field] ?? null;
            if ($field === 'bytes' && is_int($value)) {
                $row[$field] = $value;
            } elseif (is_string($value)) {
                if (in_array($field, ['path','source','destination'], true)) {
                    try {
                        $row[$field] = FileManagerState::relative($value);
                    } catch (JobError $error) {
                        // A report only needs archive-relative paths.
                    }
                } elseif (preg_match('/\A[a-zA-Z0-9_:+.\-]{1,80}\z/D', $value)) {
                    $row[$field] = $value;
                }
            }
        }
        if ($row !== []) {
            $result[] = $row;
        }
    }
    return $result;
}

function fmQueueExport(array $jobs, string $id, string $format): never
{
    $mime = ['json'=>'application/json','csv'=>'text/csv','txt'=>'text/plain'][$format] ?? null;
    if ($mime === null) {
        throw new JobError('queue_format', t('قالب گزارش معتبر نیست.'), 400);
    }
    $rows = [];
    $details = ['successful_items','failed_items','recovery_history'];
    foreach ($jobs as $job) {
        if ($id !== '' && $job['id'] !== $id) {
            continue;
        }
        $row = [];
        foreach (QUEUE_REPORT_FIELDS as $field) {
            $row[$field] = $job[$field] ?? null;
        }
        $row['source'] ??= $job['trash_source'] ?? null;
        $row['retries'] = max(0, ($job['attempts'] ?? 0) - 1);
        foreach ($details as $field) {
            $row[$field] = fmQueueReportItems($job[$field] ?? []);
        }
        $rows[] = $row;
    }
    header('Content-Type: ' . $mime . '; charset=UTF-8');
    header('Content-Disposition: attachment; filename="hostfileforge-file-operations' . ($id === '' ? '' : '-' . $id) . '.' . $format . '"');
    $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
    if ($format === 'json') {
        echo json_encode(['operations'=>$rows], $jsonFlags | JSON_PRETTY_PRINT);
    } elseif ($format === 'csv') {
        $output = fopen('php://output', 'wb');
        fputcsv($output, [...QUEUE_REPORT_FIELDS, ...$details], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($output, array_map(static function (mixed $value) use ($jsonFlags): string|int|float|null {
                if (is_array($value)) {
                    return json_encode($value, $jsonFlags);
                }
                return is_string($value) && preg_match('/\A\s*[=+@\-]|\A[\t\r\n]/u', $value) ? "'" . $value : $value;
            }, $row), ',', '"', '');
        }
        fclose($output);
    } else {
        foreach ($rows as $row) {
            foreach ($row as $key=>$value) {
                echo $key . '=' . json_encode($value, $jsonFlags) . PHP_EOL;
            }
            echo PHP_EOL;
        }
    }
    exit;
}

function fmQueueTrash(array $trash, int $days, string $query, string $sort, int $page, string $csrf): void
{
    $knownBytes = 0;
    $unknown = 0;
    $expired = 0;
    $eligible = 0;
    $available = 0;
    foreach ($trash as $item) {
        $size = $item['size'] ?? null;
        if ($size === null || $size > PHP_INT_MAX - $knownBytes) {
            $unknown++;
        } else {
            $knownBytes += $size;
        }
        $expired += fmQueueTrashExpired($item, $days) ? 1 : 0;
        $eligible += !empty($item['eligible']) ? 1 : 0;
        $available += fmQueueTrashReady($item) ? 1 : 0;
    }
    $filtered = $query === '' ? $trash : array_values(array_filter($trash, static fn(array $item): bool =>
        stripos($item['source'], $query) !== false));
    usort($filtered, static function (array $a, array $b) use ($sort): int {
        $comparison = match ($sort) {
            'old' => strcmp($a['deleted_at'], $b['deleted_at']),
            'name' => strnatcasecmp(basename($a['source']), basename($b['source'])),
            'size' => ($b['size'] ?? -1) <=> ($a['size'] ?? -1),
            default => strcmp($b['deleted_at'], $a['deleted_at']),
        };
        return $comparison ?: strcmp($a['id'], $b['id']);
    });
    [$rows, $page, $pages] = fmQueuePage($filtered, $page, FileManagerBatch::MAX_ITEMS);
    ?>
    <dl class="transfer-metrics transfer-panel transfer-panel-body queue-trash-summary">
        <div><dt><?= th('تعداد موارد') ?></dt><dd><?= I18n::number(count($trash)) ?></dd></div>
        <div><dt><?= th('حجم منطقی محاسبه‌شده') ?></dt><dd><bdi><?= e(formatBytes($knownBytes)) ?></bdi></dd></div>
        <div><dt><?= th('موارد با حجم نامعلوم') ?></dt><dd><?= I18n::number($unknown) ?></dd></div>
        <div><dt><?= th('موارد منقضی') ?></dt><dd><?= I18n::number($expired) ?></dd></div>
        <div><dt><?= th('سیاست نگه‌داری') ?></dt><dd><?= $days > 0 ? $days . t(' روز') : t('بدون انقضای خودکار') ?></dd></div>
    </dl>
    <p class="transfer-quiet"><?= th('انتقال به سطل زباله فضای دیسک را آزاد نمی‌کند. حجم منطقی اقلام ممکن است با فضای فیزیکی اشغال‌شده فرق داشته باشد.') ?></p>
    <details class="queue-retention">
        <summary><?= th('تنظیم سیاست نگه‌داری') ?></summary>
        <form method="post" action="operations.php">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <p><?= th('با فعال‌کردن انقضا، اجرای زمان‌بندی‌شدهٔ Worker موارد منقضی را برای حذف دائمی صف‌بندی می‌کند. پس از حذف دائمی، بازیابی از سطل زباله ممکن نیست.') ?></p>
            <label><?= th('روز نگه‌داری') ?>
                <input type="number" name="retention_days" min="0" max="365" value="<?= $days ?>" required>
            </label>
            <small><?= th('صفر برای غیرفعال‌کردن انقضا. می‌توانید ۷، ۱۵، ۳۰ یا مقدار دلخواه وارد کنید.') ?></small>
            <label class="queue-check"><input type="checkbox" name="enable_expiry" value="yes"> <?= th('حذف خودکار اقلام منقضی را تأیید می‌کنم') ?></label>
            <button type="submit" name="command" value="retention"><?= th('ذخیرهٔ سیاست') ?></button>
        </form>
    </details>
    <form method="get" action="operations.php" class="transfer-controls transfer-panel transfer-panel-body">
        <input type="hidden" name="tab" value="trash">
        <label class="transfer-field"><span><?= th('جستجوی مسیر یا نام') ?></span><input type="search" name="q" value="<?= e($query) ?>" maxlength="100"></label>
        <label class="transfer-field"><span><?= th('مرتب‌سازی') ?></span><select name="sort">
            <?php foreach (['new'=>t('تازه‌ترین'),'old'=>t('قدیمی‌ترین'),'name'=>t('نام'),'size'=>t('بزرگ‌ترین حجم')] as $value=>$label): ?>
                <option value="<?= e($value) ?>"<?= $sort === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit"><?= th('جستجو') ?></button>
        <a href="<?= e(fmQueueUrl(['tab'=>'trash','q'=>$query,'sort'=>$sort,'page'=>$page])) ?>"><?= th('بازخوانی') ?></a>
    </form>
    <?php if ($available > 0): ?>
        <div class="toolbar">
            <?php fmQueueControl('review_all', t('خالی کردن سطل زباله'), $csrf); ?>
            <?php if ($eligible > 0): ?><?php fmQueueControl('review_expired', t('پاک‌سازی موارد منقضی'), $csrf); ?><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($rows === []): ?>
        <p><?= th('موردی برای نمایش وجود ندارد.') ?></p>
    <?php else: ?>
        <form method="post" action="operations.php" id="trash-selection">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="request_id" value="<?= e(bin2hex(random_bytes(16))) ?>">
            <div class="queue-trash-table">
                <table>
                    <thead><tr>
                        <th scope="col"><label class="transfer-checkbox" title="<?= th('انتخاب موارد در این صفحه') ?>"><input type="checkbox" id="trash-select-all" aria-label="<?= th('انتخاب موارد در این صفحه') ?>" hidden><span class="transfer-visually-hidden"><?= th('انتخاب') ?></span></label></th>
                        <th scope="col"><?= th('نام اصلی') ?></th><th scope="col"><?= th('مسیر اصلی') ?></th><th scope="col"><?= th('حجم') ?></th>
                        <th scope="col"><?= th('زمان حذف') ?></th><th scope="col"><?= th('تاریخ انقضا') ?></th><th scope="col"><?= th('وضعیت') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $item): ?>
                        <?php
                        $name = basename($item['source']);
                        $deleted = strtotime($item['deleted_at']);
                        $readiness = fmQueueTrashReady($item) ? 'ready' : (!empty($item['busy']) ? 'queued' : 'unverified');
                        $availability = match ($readiness) {
                            'ready' => t('آمادهٔ بازیابی'), 'queued' => t('در صف عملیات یا در حال پردازش'),
                            default => t('نیازمند بررسی یکپارچگی'),
                        };
                        ?>
                        <tr>
                            <td><label class="transfer-checkbox"><input type="checkbox" name="trash_ids[]" value="<?= e($item['id']) ?>" aria-label="<?= e(t('انتخاب ') . $name) ?>"<?= $readiness === 'ready' ? '' : ' disabled' ?>></label></td>
                            <td>
                                <bdi><?= e($name) ?></bdi> · <?= !empty($item['directory']) ? th('پوشه') : th('فایل') ?>
                                <small class="transfer-secondary"><bdi dir="ltr"><?= e($item['source']) ?></bdi> · <bdi><?= e(fmQueueValue($item['size'] ?? null, true)) ?></bdi></small>
                                <small class="transfer-secondary"><bdi dir="ltr"><?= e(fmQueueTime($item['deleted_at'])) ?></bdi><?= fmQueueTrashExpired($item, $days) ? ' · ' . th('منقضی') : '' ?></small>
                                <span class="transfer-secondary transfer-badge" data-state="<?= e($readiness) ?>"><?= e($availability) ?></span>
                            </td>
                            <td><bdi><?= e($item['source']) ?></bdi></td>
                            <td><bdi><?= e(fmQueueValue($item['size'] ?? null, true)) ?></bdi></td>
                            <td><bdi><?= e(fmQueueTime($item['deleted_at'])) ?></bdi></td>
                            <td><bdi><?= $days > 0 && $deleted !== false ? e(fmQueueTime(gmdate(DATE_ATOM, $deleted + $days * 86400))) : '—' ?></bdi>
                                <?php if (fmQueueTrashExpired($item, $days)): ?><small><?= th('منقضی') ?></small><?php endif; ?>
                            </td>
                            <td><span class="transfer-badge" data-state="<?= e($readiness) ?>"><?= e($availability) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p id="trash-selection-status" class="transfer-feedback" role="status"></p>
            <div class="toolbar transfer-controls">
                <button type="submit" class="btn" name="command" value="restore"><?= th('بازیابی انتخاب‌ها') ?></button>
                <button type="submit" class="danger" name="command" value="review_purge"><?= th('حذف دائمی انتخاب‌ها') ?></button>
            </div>
            <details class="queue-retention">
                <summary><?= th('مقصد جایگزین بازیابی') ?></summary>
                <label class="queue-check"><input type="checkbox" name="alternate_target" value="yes"> <?= th('بازیابی در پوشهٔ جایگزین') ?></label>
                <label for="restore-target"><?= th('مسیر نسبی پوشهٔ مقصد (خالی برای پوشهٔ اصلی)') ?></label>
                <input type="text" name="restore_target" id="restore-target" dir="ltr" maxlength="1000">
                <button type="button" id="restore-pick-folder" hidden><?= th('مرور پوشه‌ها') ?></button>
                <p class="transfer-quiet"><?= th('transfer.restoreConflict') ?></p>
            </details>
        </form>
    <?php endif; ?>
    <?php fmQueuePager($page, $pages, ['tab'=>'trash','q'=>$query,'sort'=>$sort]); ?>
    <?php
}

function fmQueueTrashReady(array $item): bool
{
    return empty($item['busy']) && ($item['integrity_status'] ?? 'verified_identity') === 'verified_identity';
}

function fmQueueTrashExpired(array $item, int $days): bool
{
    $deleted = strtotime($item['deleted_at']);
    return $days > 0 && $deleted !== false && $deleted + $days * 86400 <= time();
}

function fmQueueConfirmation(array $confirmation, string $csrf): void
{
    $items = $confirmation['items'];
    $bytes = 0;
    $unknown = 0;
    foreach ($items as $item) {
        $size = $item['size'] ?? null;
        if ($size === null || $size > PHP_INT_MAX - $bytes) {
            $unknown++;
        } else {
            $bytes += $size;
        }
    }
    ?>
    <section class="queue-card queue-confirm" id="trash-purge-review" aria-labelledby="trash-confirm-title">
        <h2 id="trash-confirm-title"><?= th('تأیید حذف دائمی') ?></h2>
        <p><?= count($items) ?> <?= th('مورد · حجم منطقی محاسبه‌شده') ?> <bdi><?= e(formatBytes($bytes)) ?></bdi><?php if ($unknown > 0): ?> · <?= $unknown ?> <?= th('مورد با حجم نامعلوم') ?><?php endif; ?></p>
        <ul><?php foreach ($items as $item): ?><li><bdi><?= e($item['source']) ?></bdi></li><?php endforeach; ?></ul>
        <p class="queue-error"><?= th('پس از انجام حذف دائمی، این موارد از سطل زباله قابل بازیابی نخواهند بود.') ?></p>
        <?php if ($confirmation['remaining'] > 0): ?>
            <p><?= $confirmation['remaining'] ?> <?= th('مورد دیگر در دسته‌های بعدی قابل بررسی هستند.') ?></p>
        <?php endif; ?>
        <form method="post" action="operations.php" class="toolbar">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="request_id" value="<?= e($confirmation['request_id']) ?>">
            <input type="hidden" name="signature" value="<?= e($confirmation['signature']) ?>">
            <?php foreach ($items as $item): ?><input type="hidden" name="trash_ids[]" value="<?= e($item['id']) ?>"><?php endforeach; ?>
            <button type="submit" class="btn danger" name="command" value="purge"><?= th('تأیید و ثبت حذف دائمی در صف') ?></button>
            <a class="transfer-button" data-trash-cancel href="operations.php?tab=trash"><?= th('انصراف') ?></a>
        </form>
    </section>
    <?php
}
