<?php
// templates/download-page.php
$downloadFolder = $downloadFolder ?? '';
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
    <?php require_once dirname(__DIR__) . '/lib/TransferConsole.php'; TransferConsole::head(); ?>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('downloads'); ?>
<main class="container transfer-console transfer-downloads">
    <header class="transfer-heading">
        <h1><?= th('دانلود فایل روی هاست') ?></h1>
        <div class="transfer-controls">
            <button class="btn" type="button" id="newDownload"><?= ApplicationShell::icon('plus') ?><?= th('دانلود جدید') ?></button>
            <button type="button" id="refreshJobs"><?= ApplicationShell::icon('refresh') ?><?= th('بازخوانی') ?></button>
        </div>
    </header>
    <div class="transfer-split">
        <section class="transfer-panel transfer-download-detail" aria-labelledby="download-title" aria-busy="true">
            <header class="transfer-section-heading">
                <h2 id="download-title"><?= th('دانلود جدید') ?></h2>
                <span class="transfer-badge" id="download-state" hidden></span>
            </header>
            <p class="transfer-panel-body transfer-quiet" id="download-detail-loading" role="status"><?= th('transfer.loading') ?></p>
            <div class="transfer-panel-body" id="download-details" hidden>
                <div id="download-inspector" class="transfer-fields" hidden>
                    <p class="transfer-location"><bdi id="download-path" dir="ltr"></bdi></p>
                    <div class="transfer-progress" id="progressContainer"
                         data-step-budget="<?= max((int)FILMBAZ['slice_seconds'], (int)(FILMBAZ['continuous_seconds'] ?? 0)) ?>">
                        <progress id="progressBar" max="100" aria-label="<?= th('transfer.committedProgress') ?>"></progress>
                        <span class="transfer-quiet" id="download-percent"></span>
                    </div>
                    <dl class="transfer-metrics" id="download-metrics"></dl>
                    <div class="transfer-controls" id="download-links"></div>
                    <p class="transfer-quiet" id="browser-step-state"></p>
                </div>
                <form id="downloadForm" class="transfer-fields">
                    <label id="download-url-field" for="url"><span><?= th('لینک مستقیم فایل:') ?></span>
                        <input type="text" inputmode="url" id="url" dir="ltr" placeholder="https://example.com/file.zip" maxlength="4096" autocomplete="off">
                    </label>
                    <p class="transfer-alert" id="download-replacement-note" hidden><?= th('transfer.replaceHelp') ?></p>
                    <div class="transfer-controls" id="download-destination-field">
                        <label class="transfer-field" for="save_dir"><span><?= th('پوشهٔ مقصد') ?></span>
                            <input type="text" id="save_dir" dir="ltr" value="<?= escape_html($downloadFolder) ?>" maxlength="1000"
                                   placeholder="<?= th('پوشهٔ اصلی') ?>" data-initial-folder="<?= escape_html($downloadFolder) ?>">
                        </label>
                        <button type="button" id="downloadPicker"><?= th('انتخاب پوشه') ?></button>
                    </div>
                    <label id="download-filename-field" for="file_name"><span><?= th('نام فایل برای ذخیره:') ?></span>
                        <input type="text" id="file_name" dir="auto" required placeholder="video.mp4" maxlength="235">
                    </label>
                    <details id="checksumOptions">
                        <summary><?= th('بررسی SHA-256 مبدأ (اختیاری)') ?></summary>
                        <input type="text" id="sha256" dir="ltr" placeholder="SHA-256" aria-label="SHA-256" maxlength="64" autocomplete="off">
                    </details>
                    <div class="btn-row transfer-controls">
                        <button class="btn" type="submit" id="submitBtn"><?= th('شروع دانلود') ?></button>
                        <button type="button" id="browserStepBtn" hidden><?= th('transfer.driveHere') ?></button>
                        <button type="button" id="pauseBtn" hidden><?= th('مکث دانلود') ?></button>
                        <button type="button" id="cancelBtn" hidden><?= th('لغو دانلود') ?></button>
                        <button type="button" id="deletePartialBtn" hidden><?= th('حذف فایل ناقص') ?></button>
                        <button type="button" id="forgetJob" hidden><?= th('حذف از فهرست') ?></button>
                    </div>
                </form>
                <p id="statusText" role="status"></p>
                <p class="transfer-alert" id="errorMsg" role="alert" hidden></p>
            </div>
        </section>
        <section class="transfer-panel transfer-download-list" aria-labelledby="download-list-title">
            <header class="transfer-section-heading">
                <h2 id="download-list-title"><?= th('دانلودهای ذخیره‌شده') ?></h2>
                <p id="download-summary" class="transfer-quiet"></p>
            </header>
            <div class="transfer-panel-body">
                <div class="transfer-row-controls">
                    <label class="transfer-field"><span><?= th('جستجو') ?></span><input id="download-query" type="search" maxlength="100" placeholder="<?= th('نام فایل یا پوشه') ?>"></label>
                    <label class="transfer-field"><span><?= th('وضعیت') ?></span><select id="download-filter">
                        <option value="all"><?= th('transfer.all') ?></option>
                        <option value="active"><?= th('transfer.active') ?></option>
                        <option value="paused"><?= th('مکث‌شده') ?></option>
                        <option value="completed"><?= th('تکمیل‌شده') ?></option>
                        <option value="problem"><?= th('transfer.needsAttention') ?></option>
                    </select></label>
                    <label class="transfer-field"><span><?= th('مرتب‌سازی') ?></span><select id="download-sort">
                        <option value="updated"><?= th('آخرین به‌روزرسانی') ?></option>
                        <option value="created"><?= th('ثبت درخواست') ?></option>
                        <option value="name"><?= th('نام') ?></option>
                    </select></label>
                </div>
                <details>
                    <summary><?= th('transfer.jump') ?></summary>
                    <label for="jobSelect" class="transfer-visually-hidden"><?= th('دانلودهای ذخیره‌شده') ?></label>
                    <select id="jobSelect"><option value=""><?= th('دانلود جدید') ?></option></select>
                </details>
                <?php TransferConsole::worker(); ?>
            </div>
            <div class="transfer-queue-frame">
                <p class="transfer-feedback" id="download-list-status" role="status"><?= th('transfer.loading') ?></p>
                <div class="transfer-grid" id="download-rows"></div>
            </div>
            <nav class="transfer-controls transfer-panel-body" id="download-pages" aria-label="<?= th('صفحه‌بندی') ?>" hidden></nav>
        </section>
    </div>
    <?php TransferConsole::dialogs(); ?>
</main>

<script src="assets/js/app.js" defer></script>
<?php ApplicationShell::end(); ?>
</body>
</html>
