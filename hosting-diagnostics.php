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

if ($format === 'json' || $format === 'txt') {
    if (!$cli) {
        header('Content-Type: ' . ($format === 'json' ? 'application/json' : 'text/plain') . '; charset=UTF-8');
        header('Content-Disposition: attachment; filename="hostfileforge-host-diagnostics.' . $format . '"');
    }
    if ($format === 'json') {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
    } else {
        echo t('گزارش تشخیص هاست HostFileForge '), $report['generated_at'], "\n";
        foreach ($report['checks'] as $check) {
            echo $check['status'], ' | ', $check['label'], ' | ', $check['detail'];
            if ($check['action'] !== '') echo ' | ', $check['action'];
            echo "\n";
        }
    }
    exit;
}
header('Content-Security-Policy: ' . SiteBranding::imagePolicy());
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once __DIR__ . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= SiteBranding::title(t('تشخیص هاست')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <?php ApplicationShell::head(); ?>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('diagnostics'); ?>
<main class="container diagnostics">
    <h1><?= th('تشخیص هاست') ?></h1>
    <p><?= th('آزمون فعال دادهٔ مصنوعی را در پوشه‌های جدا ایجاد می‌کند و درخواست شبکه نمی‌فرستد. سنجش I/O حداکثر ۱ MiB در هر ریشه می‌نویسد.') ?></p>
    <div class="diagnostics-controls">
        <form method="post">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <button type="submit" name="probe" value="1"><?= th('آزمون کوچک فایل‌سیستم') ?></button>
            <button type="submit" name="probe" value="io"><?= th('سنجش نوشتن و fsync (۱ MiB در هر پوشه)') ?></button>
        </form>
        <?php if ($active): ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <input type="hidden" name="probe" value="<?= $timedIo ? 'io' : '1' ?>">
                <button type="submit" name="format" value="json"><?= th('آزمون و خروجی JSON') ?></button>
                <button type="submit" name="format" value="txt"><?= th('آزمون و خروجی TXT') ?></button>
            </form>
        <?php else: ?>
            <a href="?format=json"><?= th('خروجی JSON') ?></a>
            <a href="?format=txt"><?= th('خروجی TXT') ?></a>
        <?php endif; ?>
    </div>
    <div class="diagnostics-scroll">
        <table>
            <thead><tr><th><?= th('معیار') ?></th><th><?= th('نتیجه') ?></th><th><?= th('شواهد') ?></th><th><?= th('اقدام پیشنهادی') ?></th></tr></thead>
            <tbody>
            <?php foreach ($report['checks'] as $check): ?>
                <tr>
                    <th scope="row"><?= escape_html($check['label']) ?></th>
                    <td><?= th('diagnostics.' . $check['status']) ?></td>
                    <td><?= escape_html($check['detail']) ?></td>
                    <td><?= escape_html($check['action']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
