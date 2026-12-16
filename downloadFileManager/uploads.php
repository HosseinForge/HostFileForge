<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
touch_session();
$csrf = csrf_token();
session_write_close();
$path = '';
try {
    $path = safeRelativePathFromRequest('path');
    if ((managerEntry($path)['mode'] & 0170000) !== 0040000) {
        $path = '';
    }
} catch (JobError $failure) {
    $path = '';
}
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; " . SiteBranding::imagePolicy());
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once dirname(__DIR__) . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrf) ?>">
    <title><?= SiteBranding::title(t('مدیریت آپلودها')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/uploads.css">
    <script defer src="assets/js/upload-hash.js"></script>
    <script defer src="assets/js/uploads.js"></script>
    <?php ApplicationShell::head(); ?>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('uploads'); ?>
<main class="container uploads">
    <header class="top-bar">
        <h1><?= th('مدیریت آپلودها') ?></h1>
        <div class="hff-context-links">
            <a href="downloadFileManager.php?<?= e(buildQuery(['path' => $path])) ?>"><?= th('مدیریت فایل') ?></a>
        </div>
    </header>
    <p><?= th('پس از بستن مرورگر بایت تازه‌ای ارسال نمی‌شود. برای ادامه، همان فایل را دوباره انتخاب کنید. Worker فایل‌های کامل را بررسی و منتشر می‌کند.') ?></p>
    <section class="upload-setup" aria-label="<?= th('انتخاب فایل و مقصد') ?>">
        <div class="upload-destination">
            <label for="upload-folder"><?= th('پوشهٔ مقصد') ?></label>
            <input id="upload-folder" value="<?= e($path) ?>" placeholder="<?= th('ریشهٔ دانلود') ?>" maxlength="760">
            <button type="button" id="upload-picker"><?= th('انتخاب پوشه') ?></button>
            <button type="button" id="upload-mkdir"><?= th('ساخت پوشهٔ مقصد') ?></button>
        </div>
        <div id="upload-drop">
            <label for="upload-files"><?= th('انتخاب یا رها کردن فایل‌ها') ?></label>
            <input id="upload-files" type="file" multiple>
            <label id="upload-directory-option" hidden><?= th('انتخاب پوشه') ?>
                <input id="upload-directory" type="file" webkitdirectory multiple>
            </label>
        </div>
    </section>
    <div class="upload-toolbar">
        <button type="button" id="upload-start"><?= th('شروع صف') ?></button>
        <button type="button" id="upload-pause-all"><?= th('توقف همه') ?></button>
        <button type="button" id="upload-cancel-all"><?= th('لغو همه') ?></button>
        <button type="button" id="upload-hide-completed"><?= th('پنهان کردن تکمیل‌شده‌ها') ?></button>
        <button type="button" id="upload-refresh"><?= th('بازخوانی وضعیت') ?></button>
    </div>
    <p id="upload-notice" role="status"></p>
    <section id="upload-rows" aria-label="<?= th('صف و تاریخچهٔ آپلود') ?>"></section>
    <dialog id="upload-folders">
        <h2><?= th('پوشهٔ مقصد آپلود') ?></h2>
        <p id="upload-picker-path"></p>
        <div id="upload-picker-list"></div>
        <button type="button" id="upload-picker-up"><?= th('پوشهٔ بالاتر') ?></button>
        <button type="button" id="upload-picker-next"><?= th('صفحهٔ بعد') ?></button>
        <button type="button" id="upload-picker-select"><?= th('انتخاب این پوشه') ?></button>
        <form method="dialog"><button><?= th('بستن') ?></button></form>
    </dialog>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
