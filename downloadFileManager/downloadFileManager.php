<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/list.php';
require_once __DIR__ . '/lib/Browse.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
touch_session();
$csrf = csrf_token();
$result = $_SESSION['file_manager_result'] ?? [];
unset($_SESSION['file_manager_result']);
session_write_close();

$currentPath = '';
$listing = ['items' => [], 'truncated' => false];
$pending = null;
$orphans = [];
$listingError = $recoveryError = '';
$options = FileManagerBrowse::options([]);
$view = request_string($_GET, 'view');
$ajax = in_array($view, ['listing','picker','info'], true);
try {
    $currentPath = safeRelativePathFromRequest('path');
    if ($view === 'info') {
        $relative = safeRelativePathFromRequest('item');
        $entry = managerEntry($relative);
        $folder = ($entry['mode'] & 0170000) === 0040000;
        $pending = FileManagerState::pending();
        $reserved = $pending !== null && (FileManagerState::overlap($relative, $pending['source'])
            || ($pending['destination'] !== null && FileManagerState::overlap($relative, $pending['destination'])));
        $progress = new ProgressManager();
        $jobState = null;
        $deadline = hrtime(true) + 2e8;
        foreach (array_slice($progress->ids(), 0, 500) as $uid) {
            if (hrtime(true) > $deadline) break;
            $job = $progress->read($uid);
            if ($job === null || $job['status'] === 'deleted_partial') continue;
            $location = isset($job['managed_publication']) ? $job['managed_publication']['location'] : $job;
            if ($location === null) continue;
            $jobPath = $location['dir'] === '' ? $location['file'] : $location['dir'] . '/' . $location['file'];
            if (FileManagerState::overlap($relative, $jobPath)) {
                $jobState = $job['status'];
                $reserved = $reserved || $jobState !== 'completed';
                if ($jobState !== 'completed') break;
            }
        }
        json_response(['path'=>$relative,'folder'=>$folder,'bytes'=>$folder ? null : $entry['size'],
            'size'=>$folder ? null : formatBytes($entry['size']), 'mtime'=>date(DATE_ATOM,$entry['mtime']),
            'extension'=>$folder ? null : strtolower(pathinfo($relative, PATHINFO_EXTENSION)), 'job'=>$jobState,
            'reserved'=>$reserved ? true : null, 'link'=>$folder ? null : build_file_url(getParentRelativePath($relative),basename($relative))]);
    }
    $options = FileManagerBrowse::options($view === 'picker' ? ['type'=>'folder','limit'=>'50','page'=>$_GET['page'] ?? '1'] : $_GET);
    $listing = FileManagerBrowse::page($currentPath, $options);
    if ($view === 'picker') {
        json_response(['path'=>$currentPath,'page'=>$listing['page'],'pages'=>$listing['pages'],'truncated'=>$listing['truncated'],
            'folders'=>array_map(static fn(array $item): array => ['name'=>$item['name'],'path'=>$item['relative']], $listing['items'])]);
    }
    if ($view === 'listing') {
        ob_start();
        renderFileView($listing, $currentPath, $options, $csrf);
        json_response(['html'=>(string)ob_get_clean(), 'path'=>$currentPath,'page'=>$listing['page']]);
    }
} catch (JobError $failure) {
    if ($ajax) json_response(['message'=>$failure->getMessage()], $failure->httpStatus);
    http_response_code($failure->httpStatus);
    $listingError = t($failure->getMessage());
}
try {
    $pending = FileManagerState::pending();
    $orphans = FileManagerState::orphanSummary($pending);
} catch (Throwable $failure) {
    $recoveryError = $failure instanceof JobError ? t($failure->getMessage()) : t('بررسی وضعیت خصوصی عملیات ممکن نشد.');
}
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; " . SiteBranding::imagePolicy());
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e($csrf) ?>">
    <title><?= SiteBranding::title(t('مدیریت فایل')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="localized-page">
<?php SiteBranding::header(); I18n::selector(); ?>
<div class="container">
    <header class="top-bar"><h1><?= th('مدیریت فایل') ?></h1><nav aria-label="<?= th('بخش‌های HostFileForge') ?>">
        <a href="uploads.php?<?= e(buildQuery(['path' => $currentPath])) ?>"><?= th('آپلود فایل') ?></a>
        <a href="library.php?<?= e(buildQuery(['path' => $currentPath])) ?>"><?= th('کتابخانهٔ رسانه') ?></a>
        <a href="operations.php"><?= th('مرکز عملیات فایل') ?></a>
        <a href="operations.php?tab=trash"><?= th('سطل زباله') ?></a>
        <a href="../remote-downloader.php"><?= th('دانلودر HostFileForge') ?></a>
    </nav></header>
    <div id="current-path" data-path="<?= e($currentPath) ?>" hidden></div>
    <div class="toolbar" role="group" aria-label="<?= th('عملیات فایل') ?>">
        <button type="button" class="btn" data-command="mkdir"><?= th('+ پوشهٔ جدید') ?></button>
        <button type="button" data-command="copy" data-selection><?= th('کپی') ?></button>
        <button type="button" data-command="move" data-selection><?= th('انتقال') ?></button>
        <button type="button" data-command="paste" id="paste-files" disabled><?= th('چسباندن') ?></button>
        <button type="button" data-command="delete" data-selection><?= th('انتقال به سطل زباله') ?></button>
        <button type="button" data-command="refresh"><?= th('↻ بازخوانی') ?></button>
        <details class="more-tools">
            <summary><?= th('عملیات بیشتر') ?></summary>
            <div class="toolbar">
                <button type="button" data-command="cut" data-selection><?= th('برش') ?></button>
                <button type="button" data-command="stash" data-selection><?= th('حافظهٔ کپی') ?></button>
                <button type="button" data-command="clear-clipboard" id="clear-clipboard" disabled><?= th('پاک‌کردن حافظه') ?></button>
                <button type="button" data-command="rename" data-single><?= th('تغییر نام') ?></button>
                <button type="button" data-command="links" data-selection><?= th('کپی لینک‌ها') ?></button>
                <button type="button" data-command="library" data-selection><?= th('ابزارهای رسانه برای انتخاب') ?></button>
                <button type="button" data-command="paths" data-selection><?= th('کپی مسیرها') ?></button>
                <button type="button" data-command="invert"><?= th('معکوس انتخاب') ?></button>
                <button type="button" data-command="clear"><?= th('لغو انتخاب') ?></button>
                <button type="button" id="copy-current-path"><?= th('کپی مسیر فعلی') ?></button>
            </div>
        </details>
    </div>

    <?php if (is_string($result['message'] ?? null)): ?>
        <div class="alert <?= in_array($result['status'] ?? '', ['success','queued'], true) ? 'success' : 'error' ?>" role="status"><?= th($result['message']) ?>
            <?php if (($result['status'] ?? '') === 'queued' || ($result['counts']['queued'] ?? 0) > 0): ?><a href="operations.php"><?= th('مشاهدهٔ صف') ?></a><?php endif; ?>
            <?php if (isset($result['operation_id'])): ?><small dir="ltr"><?= e($result['operation_id']) ?></small><?php endif; ?>
            <?php if (is_array($result['quarantine'] ?? null)): ?>
                <details><summary><?= th('وضعیت فایل‌های قرنطینه') ?></summary>
                    <?php foreach (['remaining_files' => t('باقی‌مانده'), 'removed_files' => t('دیگر موجود نیست'), 'unverified_files' => t('مالکیت تأیید نشد')] as $key => $label): ?>
                        <p><?= e($label) ?> · <?= count($result['quarantine'][$key]) ?></p>
                        <?php foreach ($result['quarantine'][$key] as $entry): ?><div><bdi><?= e($entry) ?></bdi></div><?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php if ($result['quarantine']['summary_truncated']): ?><p><?= th('فهرست بررسی‌شده به بودجهٔ زمانی رسید.') ?></p><?php endif; ?>
                </details>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (($orphans['unowned_candidates'] ?? 0) > 0 || !empty($orphans['unfinished_first_write'])): ?>
        <p role="status"><?= th('در فضای خصوصی بقایای موقتی دیده شدند که به عملیات فعال وصل نیستند. فایل‌ها برای بررسی مدیر حفظ شدند.') ?></p>
    <?php endif; ?>

    <?php if ($recoveryError !== ''): ?>
        <div class="alert error" role="alert"><?= e($recoveryError) ?></div>
    <?php elseif ($pending !== null): ?>
        <div class="alert error" role="status">
            <p><?= th('یک عملیات در انتظار بررسی است. بازیابی ممکن است پاک‌کردن فایل‌های متعلق به همان عملیات را تکمیل کند.') ?></p>
            <p><bdi><?= e($pending['source']) ?></bdi><?php if ($pending['destination'] !== null): ?> ← <bdi><?= e($pending['destination']) ?></bdi><?php endif; ?> · <bdi><?= e($pending['phase']) ?></bdi> · <?= count($pending['plan']) ?> <?= th('عضو') ?></p>
            <form method="post" action="actions.php" class="confirm-operation" data-confirm="<?= th('بازیابی این عملیات را تأیید می‌کنید؟') ?>">
                <input type="hidden" name="action" value="recover">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="current_path" value="<?= e($currentPath) ?>">
                <input type="hidden" name="operation_id" value="<?= e($pending['id']) ?>">
                <button class="btn" type="submit"><?= th('بررسی و بازیابی عملیات') ?></button>
            </form>
        </div>
    <?php endif; ?>

    <p id="clipboard-status" role="status" hidden></p>
    <p id="selection-status" role="status"></p>
    <div class="workspace">
        <aside class="folder-panel">
            <h2><?= th('پوشه‌ها') ?></h2>
            <button id="show-folders" type="button"><?= th('مرور پوشه‌ها') ?></button>
            <div id="folder-tree"></div>
        </aside>
        <section class="browser-panel" aria-label="<?= th('فایل‌ها') ?>">
            <?php renderFileFilters($currentPath,$options); ?>
            <p id="view-status" role="status" hidden></p>
            <div id="file-view">
                <?php if ($listingError !== ''): ?>
                    <div class="alert error" role="alert"><?= e($listingError) ?> <a href="?path="><?= th('پوشهٔ اصلی') ?></a></div>
                <?php else: ?>
                    <?php renderFileView($listing,$currentPath,$options,$csrf); ?>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <?php renderFileModal($currentPath,$csrf); ?>
    <dialog id="operation-dialog" aria-labelledby="operation-title">
        <h2 id="operation-title"></h2>
        <form id="advanced-form">
            <div id="operation-content"></div>
            <p id="operation-status" role="status"></p>
            <div class="toolbar"><button type="button" id="operation-close"><?= th('بستن') ?></button><button type="submit" class="btn" id="operation-confirm"><?= th('تأیید') ?></button></div>
        </form>
    </dialog>
</div>

<script src="assets/js/app.js"></script>
<?php SiteBranding::footer(); ?>
</body>
</html>
