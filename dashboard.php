<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

if (!isLoggedIn()) {
    header('Location: ' . I18n::basePath() . 'login.php', true, 303);
    exit;
}
if (request_string($_SERVER, 'REQUEST_METHOD') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

touch_session();
session_write_close();
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; "
    . SiteBranding::imagePolicy());

require_once __DIR__ . '/lib/DashboardSnapshot.php';
require_once __DIR__ . '/lib/ApplicationShell.php';
$snapshot = DashboardSnapshot::read();
$cards = [
    'downloads' => ['shell.downloads', 'download', 'remote-downloader.php'],
    'uploads' => ['مدیریت آپلودها', 'upload', 'downloadFileManager/uploads.php'],
    'operations' => ['مرکز عملیات فایل', 'queue', 'downloadFileManager/operations.php'],
];
$clock = static function (int $at): string {
    return '<time datetime="' . gmdate('c', $at) . '"><bdi dir="ltr">' . escape_html(I18n::dateTime($at)) . ' UTC</bdi></time>';
};
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php ApplicationShell::preferencesHead(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= escape_html(csrf_token()) ?>">
    <meta name="robots" content="noindex, nofollow">
    <title><?= SiteBranding::title(t('shell.overview')) ?></title>
    <?php I18n::assets(); ApplicationShell::head(); ?>
</head>
<body class="hff-page">
<?php ApplicationShell::start('overview', $snapshot['complete'] ? $snapshot['totals']['active'] : null); ?>
<main class="hff-overview" aria-labelledby="hff-overview-title">
    <header class="hff-lead">
        <div>
            <h1 id="hff-overview-title"><?= th('shell.overview') ?></h1>
            <p class="hff-muted"><?= th('dashboard.intro') ?></p>
        </div>
        <div class="hff-actions" role="group" aria-label="<?= th('dashboard.quick_actions') ?>">
            <a class="hff-button" href="<?= ApplicationShell::url('remote-downloader.php') ?>">
                <?= ApplicationShell::icon('download') ?><?= th('shell.downloads') ?>
            </a>
            <a class="hff-button hff-primary" href="<?= ApplicationShell::url('downloadFileManager/downloadFileManager.php') ?>">
                <?= ApplicationShell::icon('folder') ?><?= th('مدیریت فایل') ?>
            </a>
        </div>
    </header>
    <div class="hff-board">
        <?php foreach ($cards as $key => [$title, $icon, $route]): ?>
            <?php $summary = $snapshot['sources'][$key]; ?>
            <section class="hff-panel hff-card" data-dashboard-source="<?= $key ?>" data-coverage="<?= $summary['coverage'] ?>">
                <div class="hff-card-heading">
                    <h2><?= th($title) ?></h2>
                    <?= ApplicationShell::icon($icon) ?>
                </div>
                <?php if ($summary['coverage'] === 'unavailable'): ?>
                    <p class="hff-notice hff-warning"><?= th('dashboard.unavailable') ?></p>
                <?php else: ?>
                    <p>
                        <strong class="hff-metric" data-count="active"><?= escape_html(I18n::number($summary['active'])) ?></strong>
                        <span class="hff-muted"><?= th('dashboard.active') ?></span>
                    </p>
                    <dl>
                        <div><dt><?= th('dashboard.paused') ?></dt><dd data-count="paused"><?= escape_html(I18n::number($summary['paused'])) ?></dd></div>
                        <div><dt><?= th('dashboard.attention') ?></dt><dd data-count="attention"><?= escape_html(I18n::number($summary['attention'])) ?></dd></div>
                    </dl>
                    <?php if ($summary['coverage'] === 'partial'): ?>
                        <p class="hff-notice hff-warning"><?= th('dashboard.partial_source') ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <a href="<?= ApplicationShell::url($route) ?>"><?= th('dashboard.open_section', ['section' => t($title)]) ?></a>
            </section>
        <?php endforeach; ?>
    </div>
    <div class="hff-board-detail">
        <section class="hff-panel hff-card" id="activity" aria-labelledby="hff-activity-title">
            <div class="hff-card-heading">
                <h2 id="hff-activity-title"><?= th('dashboard.recent') ?></h2>
                <p class="hff-activity-meta"><?= th('dashboard.as_of') ?> <?= $clock($snapshot['captured']) ?></p>
            </div>
            <?php if ($snapshot['recent'] === []): ?>
                <p class="hff-muted" data-dashboard-empty><?= th($snapshot['complete'] ? 'dashboard.no_activity' : 'dashboard.activity_unknown') ?></p>
            <?php else: ?>
                <?php if (!$snapshot['complete']): ?><p class="hff-muted"><?= th('dashboard.activity_partial') ?></p><?php endif; ?>
                <ul class="hff-activity-list" data-dashboard-recent>
                    <?php foreach ($snapshot['recent'] as $row): ?>
                        <?php $kind = th('dashboard.kind.' . $row['kind']); ?>
                        <li>
                            <div class="hff-activity-title">
                                <a href="<?= ApplicationShell::url($row['route']) ?>">
                                    <?= $kind ?><?php if ($row['name'] !== ''): ?> <bdi dir="auto"><?= escape_html($row['name']) ?></bdi><?php endif; ?>
                                </a>
                                <span class="hff-activity-meta"><?= $clock($row['at']) ?></span>
                            </div>
                            <span class="hff-pill<?= in_array($row['state'], ['failed', 'partially_completed', 'recovery_required'], true) ? ' hff-warning' : '' ?>">
                                <?= th('dashboard.state.' . $row['state']) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <section class="hff-panel hff-card" aria-labelledby="hff-hosting-title">
            <div class="hff-card-heading">
                <h2 id="hff-hosting-title"><?= th('dashboard.environment') ?></h2>
                <?= ApplicationShell::icon('shield') ?>
            </div>
            <dl>
                <div><dt><?= th('dashboard.web_php') ?></dt><dd><bdi dir="ltr"><?= escape_html($snapshot['php']) ?></bdi></dd></div>
                <div><dt><?= th('dashboard.directory_mode') ?></dt><dd><?= th('dashboard.mode.' . $snapshot['mode']) ?></dd></div>
                <div><dt><?= th('dashboard.free_space') ?></dt><dd>
                    <?= $snapshot['free_bytes'] === null ? th('dashboard.not_measured') :
                        '<bdi dir="ltr">' . escape_html(I18n::number($snapshot['free_bytes'] / (1024 ** 3), 1)) . ' GiB</bdi>' ?>
                </dd></div>
                <div><dt><?= th('dashboard.last_worker') ?></dt><dd>
                    <?= $snapshot['worker'] === null ? th('dashboard.unknown') : $clock($snapshot['worker']['at']) ?>
                </dd></div>
                <?php if ($snapshot['worker'] !== null): ?>
                    <div><dt><?= th('dashboard.worker_context') ?></dt><dd><?= th($snapshot['worker']['scheduled'] ? 'dashboard.cron' : 'dashboard.cli') ?></dd></div>
                <?php endif; ?>
            </dl>
            <p class="hff-muted"><?= th('dashboard.environment_hint') ?></p>
            <a href="<?= ApplicationShell::url('hosting-diagnostics.php') ?>"><?= th('تشخیص هاست') ?></a>
        </section>
    </div>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
