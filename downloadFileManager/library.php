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
$extract = $zip;
if ($zip) {
    try {
        (new FileManagerOperations(new ProgressManager()))->requireDirectoryPublication();
    } catch (JobError $failure) {
        $extract = false;
    }
}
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
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('library'); ?>
<main class="container media-library" data-folder="<?= e($folder) ?>" data-job="<?= e($id) ?>" data-undo="<?= e($undo) ?>">
    <header class="top-bar">
        <h1><?= th('کتابخانهٔ رسانه') ?></h1>
        <div class="hff-context-links">
            <a href="downloadFileManager.php?<?= e(buildQuery(['path' => $folder])) ?>"><?= th('مدیریت فایل') ?></a>
            <a href="uploads.php?<?= e(buildQuery(['path' => $folder])) ?>"><?= th('آپلود') ?></a>
        </div>
    </header>
    <p><?= th('پوشهٔ جاری') ?> <bdi><?= e($folder === '' ? '/' : $folder) ?></bdi></p>
    <div class="media-layout">
        <section class="media-panel" aria-labelledby="selection-title">
            <h2 id="selection-title"><?= th('فایل‌ها و پوشه‌ها') ?></h2>
            <label for="media-paths"><?= th('مسیرهای نسبی، هر مورد در یک سطر') ?></label>
            <textarea id="media-paths" dir="auto" rows="5" spellcheck="false"><?= e(implode("\n", $selected)) ?></textarea>
            <div class="toolbar">
                <button type="button" data-ui="info"><?= th('مشخصات و پیش‌نمایش فایل') ?></button>
                <button type="button" data-ui="media-hash"><?= th('محاسبهٔ SHA-256') ?></button>
                <button type="button" data-ui="media-export"><?= th('خروجی لینک‌ها') ?></button>
            </div>
            <label for="media-expected"><?= th('SHA-256 مورد انتظار برای یک فایل، اختیاری') ?></label>
            <input id="media-expected" dir="ltr" maxlength="64">
        </section>
        <section class="media-panel" aria-labelledby="inventory-title">
            <h2 id="inventory-title"><?= th('فضا و تاریخچه') ?></h2>
            <p><?= th('با انتخاب خالی، اسکن از پوشهٔ جاری آغاز می‌شود.') ?></p>
            <div class="toolbar">
                <button type="button" data-ui="media-storage"><?= th('تحلیل فضا و اندازهٔ پوشه') ?></button>
                <button type="button" data-ui="media-duplicates"><?= th('شناسایی فایل‌های تکراری') ?></button>
                <button type="button" data-ui="media-history"><?= th('تطبیق تاریخچه و مسیرها') ?></button>
            </div>
            <label for="media-bookmark-title"><?= th('عنوان نشانک پوشهٔ جاری') ?></label>
            <input id="media-bookmark-title" maxlength="90">
            <div class="toolbar">
                <button type="button" data-ui="save-folder"><?= th('ذخیرهٔ نشانک') ?></button>
                <button type="button" data-ui="folders"><?= th('نشانک‌ها و پوشه‌های اخیر') ?></button>
            </div>
        </section>
        <details class="media-panel"<?= $selected === [] ? '' : ' open' ?>>
            <summary><strong><?= th('تغییر نام گروهی') ?></strong></summary>
            <form id="media-rules">
                <div class="media-fields">
                    <label><?= th('جستجو') ?> <input name="find" maxlength="120"></label>
                    <label><?= th('جایگزین') ?> <input name="replace" maxlength="120"></label>
                    <label><?= th('نام پایه') ?> <input name="base" maxlength="120"></label>
                    <label><?= th('پیشوند') ?> <input name="prefix" maxlength="60"></label>
                    <label><?= th('پسوندِ نام') ?> <input name="suffix" maxlength="60"></label>
                    <label><?= th('جایگزین فاصله') ?> <input name="space" maxlength="4"></label>
                    <label><?= th('اندازهٔ حروف') ?> <select name="case"><option value=""><?= th('همان نام') ?></option><option value="lower"><?= th('کوچک') ?></option><option value="upper"><?= th('بزرگ') ?></option></select></label>
                    <label><?= th('شمارهٔ شروع') ?> <input name="start" type="number" min="0" max="99999" value="1"></label>
                    <label><?= th('گام') ?> <input name="step" type="number" min="1" max="1000" value="1"></label>
                    <label><?= th('تعداد رقم') ?> <input name="width" type="number" min="1" max="8" value="2"></label>
                    <label><?= th('فصل') ?> <input name="season" type="number" min="0" max="999"></label>
                    <label><?= th('کیفیت') ?> <input name="quality" maxlength="30"></label>
                    <label><?= th('نام سایت') ?> <input name="site" maxlength="35"></label>
                    <label><?= th('الگو') ?> <input name="template" dir="ltr" maxlength="160" placeholder="{name}.S{season}E{episode}.{extension}"></label>
                </div>
                <div class="toolbar">
                    <label><input name="trim" type="checkbox"> <?= th('مرتب‌سازی فاصله‌ها') ?></label>
                    <label><input name="dedupe" type="checkbox"> <?= th('حذف جداکنندهٔ تکراری') ?></label>
                    <label><input name="number" type="checkbox"> <?= th('شماره‌گذاری') ?></label>
                </div>
                <button type="submit"><?= th('پیش‌نمایش تغییر نام') ?></button>
            </form>
        </details>
        <details class="media-panel">
            <summary><strong><?= th('مدیریت ZIP') ?></strong></summary>
            <?php if (!$zip): ?><p><?= th('افزونهٔ ZIP یا امکانات لازم libzip در این محیط در دسترس نیست.') ?></p><?php endif; ?>
            <?php if ($zip && !$extract): ?><p><?= th('استخراج به انتشار پوشه بدون بازنویسی نیاز دارد. این قابلیت در این محیط در دسترس نیست.') ?></p><?php endif; ?>
            <label for="media-zip-target"><?= th('مسیر نسبی مقصد ZIP یا پوشهٔ تازه') ?></label>
            <input id="media-zip-target" dir="auto">
            <div class="toolbar">
                <button type="button" data-ui="archive" <?= $zip ? '' : 'disabled' ?>><?= th('فهرست اعضای ZIP انتخاب‌شده') ?></button>
                <button type="button" data-ui="media-zip" <?= $zip ? '' : 'disabled' ?>><?= th('ساخت ZIP از انتخاب') ?></button>
                <button type="button" data-ui="media-extract" <?= $extract ? '' : 'disabled' ?>><?= th('استخراج در پوشهٔ تازه') ?></button>
            </div>
        </details>
    </div>
    <section class="media-panel" aria-labelledby="media-result-title">
        <h2 id="media-result-title"><?= th('نتیجه') ?></h2>
        <p id="media-status" role="status" aria-live="polite"></p>
        <div id="media-result"></div>
    </section>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
