<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/HostingDiagnostics.php';

$cli = PHP_SAPI === 'cli';
$csrf = '';
if ($cli) {
    $args = getopt('', ['probe', 'io-probe', 'format:', 'help']);
    if ($args === false || isset($args['help'])) {
        fwrite(STDOUT, "Usage: php hosting-diagnostics.php [--probe|--io-probe] [--format=json|txt]\n");
        exit($args === false ? 1 : 0);
    }
    $timedIo = isset($args['io-probe']);
    $active = $timedIo || isset($args['probe']);
    $format = $args['format'] ?? 'json';
    if (!in_array($format, ['json', 'txt'], true)) {
        fwrite(STDERR, "Unknown diagnostics format.\n");
        exit(1);
    }
} else {
    if (!isLoggedIn()) {
        header('Location: login.php', true, 303);
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    if ($method === 'POST' && !csrf_valid()) {
        http_response_code(403);
        exit(t('درخواست ابزار تشخیص معتبر نیست.'));
    }
    touch_session();
    $csrf = csrf_token();
    session_write_close();
    $probe = $method === 'POST' ? request_string($_POST, 'probe') : '';
    $timedIo = $probe === 'io';
    $active = $timedIo || $probe === '1';
    $format = request_string($method === 'POST' ? $_POST : $_GET, 'format') ?: 'html';
    if (!in_array($format, ['html', 'json', 'txt'], true)) {
        http_response_code(400);
        exit(t('نوع خروجی معتبر نیست.'));
    }
}

try {
    $report = (new HostingDiagnostics())->collect($active, $timedIo);
} catch (Throwable $failure) {
    if ($cli) {
        fwrite(STDERR, "Hosting diagnostics could not complete. Check PHP and configuration.\n");
        exit(1);
    }
    http_response_code(503);
    exit(t('اجرای ابزار تشخیص کامل نشد. تنظیمات PHP و دسترسی‌ها را بررسی کنید.'));
}

$plain = static function (array $report): string {
    $text = t('گزارش تشخیص هاست HostFileForge ') . $report['generated_at'] . "\n";
    foreach ($report['checks'] as $check) {
        $text .= $check['status'] . ' | ' . $check['label'] . ' | ' . $check['detail'];
        if ($check['action'] !== '') {
            $text .= ' | ' . $check['action'];
        }
        $text .= "\n";
    }
    return $text;
};
$encode = static fn(array $report): string =>
    json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
if ($format === 'json' || $format === 'txt') {
    if (!$cli) {
        header('Content-Type: ' . ($format === 'json' ? 'application/json' : 'text/plain') . '; charset=UTF-8');
        header('Content-Disposition: attachment; filename="hostfileforge-host-diagnostics.' . $format . '"');
    }
    echo $format === 'json' ? $encode($report) : $plain($report);
    exit;
}
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; "
    . SiteBranding::imagePolicy());
header('Cache-Control: no-store');
$categories = array_fill_keys(['runtime', 'files', 'storage', 'security', 'worker', 'archives'], []);
$counts = [];
foreach ($report['checks'] as $check) {
    $id = $check['id'];
    $category = match (true) {
        in_array($id, ['cli', 'cron', 'cli_continuous_budget'], true) => 'worker',
        in_array($id, ['https', 'session', 'session_expiry', 'public_download_url', 'http_access'], true)
            || str_starts_with($id, 'private_') || str_ends_with($id, '_policy_file') => 'security',
        str_starts_with($id, 'media_') || str_ends_with($id, '_zip_round_trip') => 'archives',
        in_array($id, ['host_limits', 'large_files', 'upload_tmp'], true) || str_ends_with($id, '_free')
            || str_ends_with($id, '_capacity') => 'storage',
        str_starts_with($id, 'state_') || str_starts_with($id, 'download_') || str_starts_with($id, 'legacy_') => 'files',
        default => 'runtime',
    };
    $categories[$category][] = $check;
    $counts[$check['status']] = ($counts[$check['status']] ?? 0) + 1;
}
$tone = static fn(string $status): string => match ($status) {
    'PASS', 'SUPPORTED' => 'good',
    'FAIL' => 'error',
    'WARNING', 'SUPPORTED WITH LIMITATIONS' => 'warning',
    default => 'neutral',
};
$runtime = $report['directory_capability']['runtime'];
$mode = $timedIo ? 'timed' : ($active ? 'active' : 'passive');
$worker = $report['environment']['worker'];
$lastAt = $worker['last_at'] ?? null;
$age = is_int($lastAt) && $lastAt <= time() ? time() - $lastAt : null;
$interval = $worker['configured_interval_seconds'] ?? null;
$workerState = $age === null ? 'diagnostics.UNKNOWN'
    : (($age > max(90, 3 * ($interval ?? 60))) ? 'host.workerStale' : 'diagnostics.OBSERVED');
$workerFields = [
    'host.workerLast' => is_int($lastAt) ? I18n::dateTime($lastAt) . ' UTC' : null,
    'host.workerAge' => $age,
    'host.workerConfigured' => $interval,
    'host.workerObserved' => $worker['observed_interval_seconds'] ?? null,
    'host.workerDuration' => ($worker['wall_ms'] ?? []) === [] ? null : $worker['wall_ms'][array_key_last($worker['wall_ms'])],
    'host.workerBudget' => (int)FILMBAZ['worker_budget_seconds'],
    'host.workerOverlap' => $worker['overlap_count'] ?? null,
    'host.workerContention' => $worker['contention_count'] ?? null,
    'host.workerMisses' => $worker['possible_missed_executions'] ?? null,
];
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once __DIR__ . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= SiteBranding::title(t('تشخیص هاست')) ?></title>
    <?php ApplicationShell::head(); ?>
    <link rel="stylesheet" href="assets/css/tool-workspace.css">
    <script defer src="assets/js/diagnostic-snapshot.js"></script>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('diagnostics'); ?>
<main class="container diagnostics hff-tool-page">
    <header class="hff-lead">
        <div>
            <h1><?= th('تشخیص هاست') ?></h1>
            <p class="hff-muted"><?= th('host.intro') ?></p>
        </div>
        <div class="hff-tool-actions">
            <a class="hff-button" href="optimizer.php"><?= ApplicationShell::icon('shield') ?><?= th('بهینه‌سازی هوشمند هاست') ?></a>
        </div>
    </header>
    <section class="hff-panel hff-tool-panel" aria-labelledby="health-overview">
        <h2 id="health-overview"><?= th('host.overview') ?></h2>
        <p><span class="hff-pill"><?= th('host.' . $mode) ?></span>
            · <?= th('host.generated') ?> <time datetime="<?= escape_html($report['generated_at']) ?>"><bdi dir="ltr"><?= escape_html($report['generated_at']) ?></bdi></time>
            · <bdi dir="ltr"><?= escape_html(PHP_SAPI) ?></bdi>
        </p>
        <dl class="hff-tool-metrics">
            <?php foreach ($counts as $label => $count): ?>
                <div><dt><span class="hff-pill" data-tone="<?= $tone($label) ?>"><?= th('diagnostics.' . $label) ?></span></dt>
                    <dd><?= escape_html(I18n::number($count)) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    </section>
    <nav class="hff-tool-nav" aria-label="<?= th('host.categories') ?>">
        <?php foreach ($categories as $category => $checks): ?>
            <a href="#diag-<?= $category ?>"><?= th('host.' . $category) ?></a>
        <?php endforeach; ?>
        <a href="#diag-probes"><?= th('host.probeSection') ?></a>
    </nav>
    <section id="diag-probes" class="hff-panel hff-tool-panel" aria-labelledby="probe-title">
        <h2 id="probe-title"><?= th('host.probeSection') ?></h2>
        <p class="hff-muted"><?= th('آزمون فعال دادهٔ مصنوعی را در پوشه‌های جدا ایجاد می‌کند و درخواست شبکه نمی‌فرستد. سنجش I/O حداکثر ۱ MiB در هر ریشه می‌نویسد.') ?></p>
        <form class="hff-tool-actions" method="post">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <button class="hff-button" type="submit" name="probe" value="1"><?= th('آزمون کوچک فایل‌سیستم') ?></button>
            <button class="hff-button" type="submit" name="probe" value="io"><?= th('سنجش نوشتن و fsync (۱ MiB در هر پوشه)') ?></button>
            <?php if ($active): ?><a href="hosting-diagnostics.php"><?= th('host.backPassive') ?></a><?php endif; ?>
        </form>
        <div class="hff-tool-actions" role="group" aria-label="<?= th('host.exportSnapshot') ?>">
            <?php foreach (['json', 'txt'] as $extension): ?>
                <a class="hff-button" download="hostfileforge-host-diagnostics.<?= $extension ?>"
                   href="<?= $active ? '#diag-probes' : '?format=' . $extension ?>" data-snapshot="<?= $extension ?>"><?= th('خروجی ' . strtoupper($extension)) ?></a>
            <?php endforeach; ?>
        </div>
        <textarea id="diag-snapshot-json" hidden aria-hidden="true"
                  data-text-heading="<?= th('گزارش تشخیص هاست HostFileForge ') ?>"><?= htmlspecialchars(json_encode($report,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        <?php if ($active): ?>
            <details>
                <summary><?= th('host.repeat') ?></summary>
                <form class="hff-tool-actions" method="post">
                    <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                    <input type="hidden" name="probe" value="<?= $timedIo ? 'io' : '1' ?>">
                    <button class="hff-button" type="submit" name="format" value="json"><?= th('آزمون و خروجی JSON') ?></button>
                    <button class="hff-button" type="submit" name="format" value="txt"><?= th('آزمون و خروجی TXT') ?></button>
                </form>
            </details>
        <?php endif; ?>
    </section>
    <?php foreach ($categories as $category => $checks): ?>
        <section class="hff-panel hff-tool-panel" id="diag-<?= $category ?>" aria-labelledby="diag-<?= $category ?>-title">
            <h2 id="diag-<?= $category ?>-title"><?= th('host.' . $category) ?></h2>
            <?php if ($category === 'files'): ?>
                <div class="hff-tool-split">
                    <div><h3><?= th('host.standard') ?></h3><p><?= th('host.standardHelp') ?></p></div>
                    <div><h3><?= th('host.strict') ?> <small class="hff-muted"><?= th('host.optional') ?></small></h3><p><?= th('host.strictHelp') ?></p></div>
                </div>
                <dl class="hff-tool-metrics">
                    <div><dt><?= th('host.selectedMode') ?></dt><dd><bdi dir="ltr"><?= escape_html($runtime['mode']) ?></bdi></dd></div>
                    <div><dt><?= th('host.phpCompat') ?></dt><dd><?= th($runtime['php_compatibility_available'] ? 'diagnostics.SUPPORTED' : 'diagnostics.UNSUPPORTED') ?></dd></div>
                    <div><dt><?= th('host.ffi') ?></dt><dd><?= th($runtime['ffi_usable'] ? 'diagnostics.SUPPORTED' : 'diagnostics.UNSUPPORTED') ?></dd></div>
                    <div><dt><?= th('host.native') ?></dt><dd><bdi dir="ltr"><?= escape_html($runtime['native_helper']) ?></bdi></dd></div>
                    <div><dt><?= th('host.otherSapi') ?></dt><dd><?= th('diagnostics.' . $report['directory_capability']['other_context']) ?></dd></div>
                </dl>
            <?php elseif ($category === 'worker'): ?>
                <p><span class="hff-pill"><?= th($workerState) ?></span> <?= th('host.workerEvidence') ?></p>
                <dl class="hff-tool-metrics">
                    <?php foreach ($workerFields as $label => $value): ?>
                        <div><dt><?= th($label) ?></dt><dd><bdi dir="auto"><?= $value === null ? th('common.unknown')
                                : escape_html(is_numeric($value) ? I18n::number($value) : $value) ?></bdi></dd></div>
                    <?php endforeach; ?>
                </dl>
            <?php elseif ($category === 'storage'): ?>
                <p><?= th('host.accountQuota') ?> · <span class="hff-pill" data-tone="neutral"><?= th('diagnostics.UNKNOWN') ?></span></p>
            <?php endif; ?>
            <dl class="diag-checks">
                <?php foreach ($checks as $check): ?>
                    <div class="diag-check" data-check="<?= escape_html($check['id']) ?>">
                        <dt><?= escape_html($check['label']) ?></dt>
                        <dd class="diag-state"><span class="hff-pill" data-tone="<?= $tone($check['status']) ?>"><?= th('diagnostics.' . $check['status']) ?></span></dd>
                        <dd><bdi dir="auto"><?= escape_html($check['detail']) ?></bdi>
                            <?php if ($check['action'] !== ''): ?><p class="hff-muted"><?= escape_html($check['action']) ?></p><?php endif; ?>
                        </dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>
    <?php endforeach; ?>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
