<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/Operations.php';

$csrf = csrf_token();
$folder = request_string($_GET, 'path');
$selected = $_GET['selected'] ?? [];
$id = request_string($_GET, 'id');
$undo = request_string($_GET, 'undo');
try {
    MediaFiles::directory($folder);
    if ($selected !== []) {
        $selected = MediaFiles::selection($selected);
    }
    if ($id !== '') {
        FileOperationStore::id($id);
    }
    if ($undo !== '') {
        FileOperationStore::id($undo);
    }
} catch (JobError $failure) {
    http_response_code($failure->httpStatus);
    header('Content-Type: text/plain; charset=UTF-8');
    exit(t($failure->getMessage()));
}
$zip = MediaArchive::supported();
$archiveLimits = null;
if ($zip) {
    try {
        $archiveLimits = MediaArchive::limitView();
    } catch (JobError $failure) {
        $zip = false;
    }
}
$inventoryLimits = MediaInventory::limits();
$fileManagerUrl = 'downloadFileManager.php?' . buildQuery(['path' => $folder]);
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; " . SiteBranding::imagePolicy());
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once dirname(__DIR__) . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrf) ?>">
    <title><?= SiteBranding::title(t('کتابخانهٔ رسانه')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/library.css">
    <script defer src="assets/js/library.js"></script>
    <?php ApplicationShell::head(); ?>
    <link rel="stylesheet" href="../assets/css/tool-workspace.css">
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('library'); ?>
<main class="container media-library hff-tool-page" data-folder="<?= e($folder) ?>" data-job="<?= e($id) ?>"
      data-undo="<?= e($undo) ?>" data-selection-limit="<?= MediaFiles::MAX_SELECTION ?>">
    <header class="hff-lead">
        <div>
            <h1><?= th('کتابخانهٔ رسانه') ?></h1>
            <p class="hff-muted"><?= th('tools.mediaIntro') ?></p>
        </div>
        <div class="hff-tool-actions">
            <a class="hff-button" href="<?= e($fileManagerUrl) ?>"><?= ApplicationShell::icon('folder') ?><?= th('مدیریت فایل') ?></a>
            <a class="hff-button" href="operations.php"><?= ApplicationShell::icon('queue') ?><?= th('مرکز عملیات') ?></a>
        </div>
    </header>
    <div class="media-layout hff-tool-split">
        <div class="media-workbench">
            <section id="media-selection" class="media-panel hff-panel hff-tool-panel" aria-labelledby="selection-title">
                <h2 id="selection-title"><?= th('tools.selection') ?></h2>
                <p class="media-location"><span><?= th('پوشهٔ جاری') ?></span>
                    <bdi dir="auto"><?= e($folder === '' ? '/' : $folder) ?></bdi></p>
                <div class="hff-tool-actions">
                    <button class="hff-button hff-primary" type="button" id="media-choose"><?= th('tools.choose') ?></button>
                    <button type="button" id="media-clear" hidden><?= th('tools.clearSelection') ?></button>
                    <span class="hff-pill" id="media-selection-count" role="status"><?= th('tools.selectionCount', ['count' => I18n::number(count($selected))]) ?></span>
                </div>
                <p class="hff-muted" id="media-selection-empty"><?= th('tools.noSelection') ?></p>
                <ul id="media-selection-list" class="media-list"></ul>
                <details id="media-advanced">
                    <summary><?= th('tools.advancedInput') ?></summary>
                    <label for="media-paths"><?= th('مسیرهای نسبی، هر مورد در یک سطر') ?></label>
                    <textarea id="media-paths" dir="auto" rows="4" spellcheck="false"><?= e(implode("\n", $selected)) ?></textarea>
                </details>
                <div class="hff-tool-actions">
                    <button type="button" data-ui="info"><?= th('tools.fileInfo') ?></button>
                </div>
            </section>
        <div class="media-tools">
        <details id="media-integrity" class="media-panel hff-panel hff-tool-panel">
            <summary><?= th('tools.integrity') ?></summary>
            <label for="media-expected"><?= th('SHA-256 مورد انتظار برای یک فایل، اختیاری') ?></label>
            <input id="media-expected" dir="ltr" maxlength="64">
            <div class="toolbar">
                <button type="button" data-ui="media-hash"><?= th('محاسبهٔ SHA-256') ?></button>
                <button type="button" data-ui="media-export"><?= th('خروجی لینک‌ها') ?></button>
            </div>
        </details>
        <details id="media-inventory" class="media-panel hff-panel hff-tool-panel">
            <summary><?= th('فضا و تاریخچه') ?></summary>
            <p><?= th('با انتخاب خالی، اسکن از پوشهٔ جاری آغاز می‌شود.') ?></p>
            <div class="toolbar">
                <button type="button" data-ui="media-storage"><?= th('تحلیل فضا و اندازهٔ پوشه') ?></button>
                <button type="button" data-ui="media-duplicates"><?= th('شناسایی فایل‌های تکراری') ?></button>
                <button type="button" data-ui="media-history"><?= th('تطبیق تاریخچه و مسیرها') ?></button>
            </div>
            <p class="hff-muted"><?= th('tools.scanLimit') ?> <bdi><?= e(I18n::number($inventoryLimits['entries'])) ?></bdi>
                · <?= th('tools.candidateLimit') ?> <bdi><?= e(I18n::number($inventoryLimits['candidates'])) ?></bdi></p>
        </details>
        <details id="media-folders" class="media-panel hff-panel hff-tool-panel">
            <summary><?= th('نشانک‌ها و پوشه‌های اخیر') ?></summary>
            <label for="media-bookmark-title"><?= th('عنوان نشانک پوشهٔ جاری') ?></label>
            <input id="media-bookmark-title" maxlength="90">
            <div class="toolbar">
                <button type="button" data-ui="save-folder"><?= th('ذخیرهٔ نشانک') ?></button>
                <button type="button" data-ui="folders"><?= th('نشانک‌ها و پوشه‌های اخیر') ?></button>
            </div>
        </details>
        <details class="media-panel hff-panel hff-tool-panel" id="media-rename">
            <summary><strong><?= th('تغییر نام گروهی') ?></strong></summary>
            <form id="media-rules">
                <fieldset><legend><?= th('tools.basicRules') ?></legend><div class="media-fields">
                    <label><?= th('جستجو') ?> <input name="find" maxlength="120"></label>
                    <label><?= th('جایگزین') ?> <input name="replace" maxlength="120"></label>
                    <label><?= th('نام پایه') ?> <input name="base" maxlength="120"></label>
                    <label><?= th('پیشوند') ?> <input name="prefix" maxlength="60"></label>
                    <label><?= th('پسوندِ نام') ?> <input name="suffix" maxlength="60"></label>
                    <label><?= th('جایگزین فاصله') ?> <input name="space" maxlength="4"></label>
                    <label><?= th('اندازهٔ حروف') ?> <select name="case"><option value=""><?= th('همان نام') ?></option><option value="lower"><?= th('کوچک') ?></option><option value="upper"><?= th('بزرگ') ?></option></select></label>
                </div></fieldset>
                <details><summary><?= th('tools.numbering') ?></summary>
                <div class="media-fields">
                    <label><?= th('شمارهٔ شروع') ?> <input name="start" type="number" min="0" max="99999" value="1"></label>
                    <label><?= th('گام') ?> <input name="step" type="number" min="1" max="1000" value="1"></label>
                    <label><?= th('تعداد رقم') ?> <input name="width" type="number" min="1" max="8" value="2"></label>
                </div>
                <label class="hff-check"><input name="number" type="checkbox"> <?= th('شماره‌گذاری') ?></label>
                </details>
                <details><summary><?= th('tools.advancedRules') ?></summary>
                <div class="media-fields">
                    <label><?= th('فصل') ?> <input name="season" type="number" min="0" max="999"></label>
                    <label><?= th('کیفیت') ?> <input name="quality" maxlength="30"></label>
                    <label><?= th('نام سایت') ?> <input name="site" maxlength="35"></label>
                    <label><?= th('الگو') ?> <input name="template" dir="ltr" maxlength="160" placeholder="{name}.S{season}E{episode}.{extension}"></label>
                </div>
                </details>
                <div class="toolbar">
                    <label class="hff-check"><input name="trim" type="checkbox"> <?= th('مرتب‌سازی فاصله‌ها') ?></label>
                    <label class="hff-check"><input name="dedupe" type="checkbox"> <?= th('حذف جداکنندهٔ تکراری') ?></label>
                </div>
                <button type="submit"><?= th('پیش‌نمایش تغییر نام') ?></button>
            </form>
        </details>
        <details id="media-archives" class="media-panel hff-panel hff-tool-panel">
            <summary><?= th('مدیریت ZIP') ?></summary>
            <?php if (!$zip): ?><p><?= th('افزونهٔ ZIP یا امکانات لازم libzip در این محیط در دسترس نیست.') ?></p><?php endif; ?>
            <p class="hff-muted"><?= th('tools.zipPolicy') ?></p>
            <?php if ($archiveLimits !== null): ?>
                <dl class="hff-tool-metrics" aria-label="<?= th('tools.zipRuntime') ?>">
                    <div><dt><?= th('tools.zipMembers') ?></dt><dd><bdi><?= e(I18n::number($archiveLimits['effective']['members'])) ?> / <?= e(I18n::number($archiveLimits['maximum']['members'])) ?></bdi></dd></div>
                    <div><dt><?= th('tools.zipMemberSize') ?></dt><dd><bdi dir="ltr"><?= e(formatBytes($archiveLimits['effective']['entry_bytes'])) ?> / <?= e(formatBytes($archiveLimits['maximum']['entry_bytes'])) ?></bdi></dd></div>
                    <div><dt><?= th('tools.zipTotal') ?></dt><dd><bdi dir="ltr"><?= e(formatBytes($archiveLimits['effective']['total_bytes'])) ?> / <?= e(formatBytes($archiveLimits['maximum']['total_bytes'])) ?></bdi></dd></div>
                    <div><dt><?= th('tools.zipRatio') ?></dt><dd><?= e(I18n::number($archiveLimits['ratio'])) ?></dd></div>
                    <div><dt><?= th('tools.zipDepth') ?></dt><dd><?= e(I18n::number($archiveLimits['depth'])) ?></dd></div>
                </dl>
            <?php endif; ?>
            <label for="media-zip-target"><?= th('مسیر نسبی مقصد ZIP یا پوشهٔ تازه') ?></label>
            <div class="hff-tool-actions">
                <input id="media-zip-target" dir="auto">
                <button type="button" id="media-choose-destination" <?= $zip ? '' : 'disabled' ?>><?= th('tools.chooseDestination') ?></button>
            </div>
            <div class="toolbar">
                <button type="button" data-ui="archive" <?= $zip ? '' : 'disabled' ?>><?= th('فهرست اعضای ZIP انتخاب‌شده') ?></button>
                <button type="button" data-ui="media-zip" <?= $zip ? '' : 'disabled' ?>><?= th('ساخت ZIP از انتخاب') ?></button>
                <button type="button" data-ui="media-extract" <?= $zip ? '' : 'disabled' ?>><?= th('استخراج در پوشهٔ تازه') ?></button>
            </div>
        </details>
        </div>
        </div>
        <section class="media-panel hff-panel hff-tool-panel" id="media-results" aria-labelledby="media-result-title">
            <h2 id="media-result-title" tabindex="-1"><?= th('tools.result') ?></h2>
            <p id="media-status" role="status" aria-live="polite"></p>
            <div id="media-result"><p class="hff-muted"><?= th('tools.noResult') ?></p></div>
        </section>
    </div>
    <dialog id="media-picker" aria-labelledby="media-picker-title">
        <header class="hff-tool-actions">
            <h2 id="media-picker-title"><?= th('tools.browse') ?></h2>
            <form method="dialog"><button type="submit"><?= th('tools.close') ?></button></form>
        </header>
        <p id="media-picker-status" role="status"></p>
        <div id="media-picker-content"></div>
        <form id="media-destination" hidden>
            <label for="media-target-name"><?= th('tools.zipName') ?></label>
            <input id="media-target-name" dir="auto" required>
            <button type="submit"><?= th('tools.useFolder') ?></button>
        </form>
    </dialog>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
