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
    <?php ApplicationShell::head(); ?>
    <?php require_once dirname(__DIR__) . '/lib/TransferConsole.php'; TransferConsole::head(); ?>
    <script defer src="assets/js/upload-hash.js"></script>
    <script defer src="assets/js/uploads.js"></script>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('uploads'); ?>
<main class="container uploads transfer-console transfer-uploads">
    <header class="transfer-heading">
        <h1><?= th('مدیریت آپلودها') ?></h1>
        <div class="transfer-controls">
            <a class="transfer-button" id="upload-open-folder" href="downloadFileManager.php?<?= e(buildQuery(['path' => $path])) ?>"><?= ApplicationShell::icon('folder') ?><?= th('مدیریت فایل') ?></a>
            <button type="button" id="upload-refresh"><?= ApplicationShell::icon('refresh') ?><?= th('بازخوانی وضعیت') ?></button>
        </div>
    </header>
    <div class="transfer-split">
        <section class="transfer-panel" aria-labelledby="upload-setup-title">
            <header class="transfer-section-heading"><h2 id="upload-setup-title"><?= th('انتخاب فایل و مقصد') ?></h2></header>
            <div class="transfer-panel-body transfer-fields">
                <label for="upload-folder"><span><?= th('پوشهٔ مقصد') ?></span>
                    <input id="upload-folder" dir="ltr" value="<?= e($path) ?>" placeholder="<?= th('ریشهٔ دانلود') ?>" maxlength="760">
                </label>
                <div class="transfer-controls">
                    <button type="button" id="upload-picker"><?= th('انتخاب پوشه') ?></button>
                    <button type="button" id="upload-mkdir"><?= th('ساخت پوشهٔ مقصد') ?></button>
                </div>
                <div id="upload-drop">
                    <label for="upload-files"><span><?= ApplicationShell::icon('upload') ?> <?= th('انتخاب یا رها کردن فایل‌ها') ?></span>
                        <input id="upload-files" type="file" multiple>
                    </label>
                    <label id="upload-directory-option" hidden><?= th('انتخاب پوشه') ?>
                        <input id="upload-directory" type="file" webkitdirectory multiple>
                    </label>
                </div>
                <div class="transfer-controls">
                    <button type="button" class="btn" id="upload-start"><?= th('شروع صف') ?></button>
                </div>
                <p class="transfer-quiet"><?= th('پس از بستن مرورگر بایت تازه‌ای ارسال نمی‌شود. برای ادامه، همان فایل را دوباره انتخاب کنید. Worker فایل‌های کامل را بررسی و منتشر می‌کند.') ?></p>
                <?php TransferConsole::worker(); ?>
            </div>
        </section>
        <section class="transfer-panel" aria-labelledby="upload-list-title">
            <header class="transfer-section-heading">
                <h2 id="upload-list-title"><?= th('صف و تاریخچهٔ آپلود') ?></h2>
                <div class="transfer-controls">
                    <button type="button" id="upload-pause-all"><?= th('توقف همه') ?></button>
                    <button type="button" id="upload-cancel-all"><?= th('لغو همه') ?></button>
                </div>
            </header>
            <div class="transfer-panel-body transfer-controls">
                <label><input id="upload-hide-completed" type="checkbox"> <?= th('پنهان کردن تکمیل‌شده‌ها') ?></label>
                <p id="upload-notice" class="transfer-feedback" role="status"><?= th('transfer.loading') ?></p>
            </div>
            <section id="upload-rows" aria-labelledby="upload-list-title">
                <div class="transfer-section-heading">
                    <h3><?= th('transfer.localFiles') ?></h3>
                    <p id="upload-local-count" class="transfer-quiet"></p>
                </div>
                <div id="upload-local" class="transfer-grid"></div>
                <p id="upload-local-empty" class="transfer-panel-body transfer-quiet"><?= th('transfer.emptyLocal') ?></p>
                <div class="transfer-section-heading">
                    <h3><?= th('transfer.serverUploads') ?></h3>
                    <p id="upload-persistent-count" class="transfer-quiet"></p>
                </div>
                <div id="upload-persistent" class="transfer-grid"></div>
                <p id="upload-persistent-empty" class="transfer-panel-body transfer-quiet"><?= th('transfer.emptyUploads') ?></p>
            </section>
        </section>
    </div>
    <?php TransferConsole::dialogs(); ?>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
