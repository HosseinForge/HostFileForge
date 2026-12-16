<?php
// templates/download-page.php
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once dirname(__DIR__) . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= escape_html(csrf_token()) ?>">
    <title><?= SiteBranding::title($pageTitle ?? t('دانلود فایل روی هاست')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <?php ApplicationShell::head(); ?>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('downloads'); ?>
<main class="container">

    <h1><?= th('دانلود فایل روی هاست') ?></h1>

    <label for="jobSelect"><?= th('دانلودهای ذخیره‌شده') ?></label>
    <select id="jobSelect"><option value=""><?= th('دانلود جدید') ?></option></select>
    <button type="button" id="refreshJobs"><?= th('به‌روزرسانی فهرست') ?></button>

    <form id="downloadForm">
        <label for="url"><?= th('لینک مستقیم فایل:') ?></label>
        <input type="text" id="url" placeholder="https://example.com/file.zip" maxlength="4096" autocomplete="off">

        <label for="save_dir"><?= th('مسیر ذخیره (اختیاری):') ?></label>
        <input type="text" id="save_dir" placeholder="serial" maxlength="1000">

        <label for="file_name"><?= th('نام فایل برای ذخیره:') ?></label>
        <input type="text" id="file_name" required placeholder="video.mp4" maxlength="235">

        <details id="checksumOptions">
            <summary><?= th('بررسی SHA-256 مبدأ (اختیاری)') ?></summary>
            <input type="text" id="sha256" placeholder="SHA-256" aria-label="SHA-256" maxlength="64" autocomplete="off">
        </details>

        <div class="btn-row">
            <button type="submit" id="submitBtn"><?= th('شروع دانلود') ?></button>
            <button type="button" id="pauseBtn" hidden><?= th('مکث دانلود') ?></button>
            <button type="button" id="cancelBtn" hidden><?= th('لغو دانلود') ?></button>
            <button type="button" id="deletePartialBtn" hidden><?= th('حذف فایل ناقص') ?></button>
            <button type="button" id="forgetJob" hidden><?= th('حذف از فهرست') ?></button>
        </div>
    </form>

    <div class="progress-container" id="progressContainer" role="progressbar" aria-label="<?= th('پیشرفت دانلود') ?>"
         aria-valuemin="0" aria-valuemax="100"
         data-step-budget="<?= max((int)FILMBAZ['slice_seconds'], (int)(FILMBAZ['continuous_seconds'] ?? 0)) ?>">
        <div class="progress-bar" id="progressBar">0%</div>
    </div>

    <div class="status" id="statusText" role="status"></div>
    <div class="error-msg" id="errorMsg"></div>
</main>

<script src="assets/js/app.js"></script>
<?php ApplicationShell::end(); ?>
</body>
</html>
