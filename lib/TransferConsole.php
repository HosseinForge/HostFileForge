<?php
declare(strict_types=1);

final class TransferConsole
{
    public static function head(): void
    {
        $base = escape_html(I18n::basePath());
        echo '<link rel="stylesheet" href="' . $base . 'assets/css/transfer-console.css">' . "\n";
        echo '<script defer src="' . $base . 'assets/js/transfer-console.js"></script>' . "\n";
    }

    public static function dialogs(bool $picker = true): void
    {
        if ($picker):
            $endpoint = I18n::basePath() . 'downloadFileManager/downloadFileManager.php';
        ?>
        <dialog class="transfer-dialog" id="transfer-picker" aria-labelledby="transfer-picker-title"
                data-endpoint="<?= escape_html($endpoint) ?>">
            <header><h2 id="transfer-picker-title"><?= th('پوشهٔ مقصد') ?></h2></header>
            <p class="transfer-location"><bdi dir="ltr" data-picker-path></bdi></p>
            <div class="transfer-controls">
                <button type="button" data-picker-root><?= th('پوشهٔ اصلی') ?></button>
                <button type="button" data-picker-parent><?= th('پوشهٔ والد') ?></button>
            </div>
            <p class="transfer-feedback" role="status" data-picker-status hidden></p>
            <ul class="transfer-folders" data-picker-folders></ul>
            <div class="transfer-controls">
                <button type="button" data-picker-page="-1"><?= th('قبلی') ?></button>
                <button type="button" data-picker-page="1"><?= th('بعدی') ?></button>
            </div>
            <footer class="transfer-controls">
                <form method="dialog"><button><?= th('بستن') ?></button></form>
                <button class="btn" type="button" data-picker-use disabled><?= th('انتخاب این پوشه') ?></button>
            </footer>
        </dialog>
        <?php endif; ?>
        <dialog class="transfer-dialog" id="transfer-confirm" aria-labelledby="transfer-confirm-title"
                aria-describedby="transfer-confirm-message">
            <h2 id="transfer-confirm-title"></h2>
            <p id="transfer-confirm-message"></p>
            <p class="transfer-location" data-confirm-subject hidden><bdi></bdi></p>
            <form method="dialog" class="transfer-controls">
                <button value="close" autofocus><?= th('انصراف') ?></button>
                <button class="btn danger" value="confirm" data-confirm-action></button>
            </form>
        </dialog>
        <?php
    }

    public static function worker(): void
    {
        try {
            $worker = OptimizerMonitor::observedWorker();
        } catch (RuntimeException $error) {
            $worker = null;
        }
        ?>
        <div class="transfer-execution">
            <span><?= th('transfer.worker') ?></span>
            <?php if ($worker === null): ?>
                <strong><?= th('نامشخص') ?></strong>
            <?php else: ?>
                <strong><?= th(time() - $worker['at'] > 900 ? 'transfer.workerStale'
                    : ($worker['scheduled'] ? 'transfer.workerScheduled' : 'transfer.workerCli')) ?></strong>
                <time datetime="<?= gmdate(DATE_ATOM, $worker['at']) ?>" dir="ltr"><?= date('Y-m-d H:i:s', $worker['at']) ?></time>
            <?php endif; ?>
        </div>
        <?php
    }
}
