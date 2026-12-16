<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/OptimizerBenchmark.php';
require_once __DIR__ . '/lib/OptimizerAnalysis.php';
require_once __DIR__ . '/lib/HostingDiagnostics.php';
require_once __DIR__ . '/lib/OptimizerReport.php';

if (PHP_SAPI === 'cli') {
    exit(2);
}
if (!isLoggedIn()) {
    header('Location: login.php', true, 303);
    exit;
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    json_response(['status' => 'error', 'msg' => t('روش درخواست مجاز نیست.')], 405);
}
if ($method === 'POST' && !csrf_valid()) {
    json_response(['status' => 'error', 'msg' => t('نشانهٔ امنیتی درخواست معتبر نیست.')], 403);
}
$action = request_string($method === 'POST' ? $_POST : $_GET, 'action');
if ($action !== 'benchmark_status') {
    touch_session();
}
$csrf = csrf_token();
session_write_close();
$async = request_string($_SERVER, 'HTTP_X_FILMBAZ_JSON') === '1' || $action === 'benchmark_status';
$error = '';
$notice = match (request_string($_GET, 'done')) {
    'benchmark' => t('نتیجهٔ آزمون به‌روز شد.'),
    'analysis' => t('تحلیل جدید در دسترس است.'),
    'configuration' => t('نسخهٔ تنظیمات ثبت شد.'),
    'clear' => t('داده‌های پایش عملکرد پاک شدند.'),
    'clear_benchmarks' => t('تاریخچهٔ آزمون و آخرین پیشنهاد پاک شدند.'),
    default => '',
};

try {
    $root = OptimizerStore::root($action === 'benchmark_status' ? ['benchmarks', 'temp'] : ['benchmarks', 'metrics', 'reports', 'recommendations', 'config-history', 'temp']);
    $benchmark = new OptimizerBenchmark($root);
    if ($method === 'GET' && $action === 'benchmark_status') {
        $latest = $benchmark->status();
        json_response(['status' => 'ok', 'state' => $latest['state'] ?? 'idle', 'id' => $latest['id'] ?? null]);
    }
    $configuration = OptimizerConfig::view($root);
    $recommendationPath = $root . '/recommendations/latest.json';
    $cached = OptimizerStore::read($recommendationPath);
    $recommendation = is_array($cached['analysis'] ?? null) ? $cached['analysis'] : null;
    $latest = $benchmark->status();
    $eligible = $recommendation !== null && is_int($recommendation['expires_at'] ?? null)
        && $recommendation['expires_at'] > time() && ($cached['generation'] ?? null) === $configuration['generation']
        && ($cached['benchmark_id'] ?? null) === ($latest['id'] ?? null)
        && ($cached['benchmark_state'] ?? null) === ($latest['state'] ?? null);

    if ($method === 'POST') {
        $confirmed = request_string($_POST, 'confirmed') === 'yes';
        $done = match ($action) {
            'benchmark_start' => optimizer_start_benchmark($benchmark, $confirmed),
            'benchmark_cancel' => optimizer_cancel_benchmark($benchmark),
            'analyze' => optimizer_analyze($root, $benchmark, $configuration, $recommendationPath),
            'apply', 'apply_profile', 'default', 'rollback' => optimizer_change($root, $action, $confirmed, $eligible ? $cached : null),
            'clear_metrics' => optimizer_clear($root, $confirmed, $recommendationPath),
            'clear_benchmarks' => optimizer_clear($root, $confirmed, $recommendationPath, $benchmark),
            default => throw new JobError('optimizer_action', t('عملیات درخواستی معتبر نیست.'), 400),
        };
        if ($async) {
            json_response(['status' => 'ok', 'done' => $done]);
        }
        header('Location: optimizer.php?done=' . $done, true, 303);
        exit;
    }

    $monitor = OptimizerMonitor::summary($root);
    $format = request_string($_GET, 'format');
    if ($format !== '') {
        $types = ['json' => 'application/json', 'txt' => 'text/plain', 'md' => 'text/markdown'];
        if (!isset($types[$format])) {
            throw new JobError('optimizer_export', t('قالب گزارش مجاز نیست.'), 400);
        }
        $report = OptimizerReport::build($configuration, $latest, $monitor, $recommendation);
        $report['recommendation_applicable'] = $eligible;
        header('Content-Type: ' . $types[$format] . '; charset=UTF-8');
        header('Content-Disposition: attachment; filename="hostfileforge-optimizer.' . $format . '"');
        echo OptimizerReport::encode($report, $format);
        exit;
    }
    $environment = (new HostingDiagnostics())->collect(false, false, $monitor['scheduler'] ?? []);
    $benchmarkHistory = $benchmark->history();
    $benchmarkLimits = OptimizerBenchmark::limits();
    $profiles = require __DIR__ . '/config.profiles.php';
} catch (Throwable $failure) {
    $error = $failure instanceof JobError ? t($failure->getMessage()) : t('اجرای عملیات بهینه‌ساز کامل نشد. پیکربندی و دسترسی‌ها را بررسی کنید.');
    $code = $failure instanceof JobError ? $failure->httpStatus : 503;
    if ($async || request_string($_GET, 'format') !== '') {
        json_response(['status' => 'error', 'msg' => $error], $code);
    }
    http_response_code($code);
}

header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; " . SiteBranding::imagePolicy());
header('Content-Type: text/html; charset=UTF-8');
require __DIR__ . '/templates/optimizer-page.php';

function optimizer_start_benchmark(OptimizerBenchmark $benchmark, bool $confirmed): string
{
    $mode = request_string($_POST, 'mode');
    $urls = request_string($_POST, 'urls');
    if (strlen($urls) > 12300) {
        throw new JobError('optimizer_input', t('فهرست پیوندها بیش از حد طولانی است.'), 422);
    }
    $lines = preg_split('/\r\n|\r|\n/', trim($urls)) ?: [];
    $links = array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
    $options = ['mode' => $mode, 'urls' => $links, 'confirmed' => $confirmed];
    foreach (['traffic_mib' => 'traffic_bytes', 'disk_mib' => 'disk_bytes', 'duration_seconds' => 'duration_seconds'] as $name => $key) {
        $raw = request_string($_POST, $name);
        if ($raw === '') {
            continue;
        }
        $integer = parse_bytes($raw);
        if ($integer === null || $integer > 3600) {
            throw new JobError('optimizer_input', t('بودجهٔ آزمون معتبر نیست.'), 422);
        }
        $options[$key] = $name === 'duration_seconds' ? $integer : $integer * 1048576;
    }
    $benchmark->start($options);
    return 'benchmark';
}

function optimizer_cancel_benchmark(OptimizerBenchmark $benchmark): string
{
    $id = request_string($_POST, 'benchmark_id');
    $benchmark->cancel($id === '' ? null : $id);
    return 'benchmark';
}

/** @param array<string, mixed> $configuration */
function optimizer_analyze(string $root, OptimizerBenchmark $benchmark, array $configuration, string $path): string
{
    $goal = request_string($_POST, 'goal');
    if (!in_array($goal, ['speed', 'balanced', 'reliability', 'low-resource'], true)) {
        throw new JobError('optimizer_goal', t('هدف بهینه‌سازی معتبر نیست.'), 422);
    }
    $lock = LockManager::require('optimizer-analysis');
    try {
        $status = $benchmark->status();
        $analysis = OptimizerAnalysis::analyze($configuration['effective'], $status, OptimizerMonitor::summary($root), $goal, [
            'manual_keys' => $configuration['manual_keys'],
            'configured' => $configuration['configured'],
            'revision' => $configuration['revision'],
            'expected_cron_seconds' => FILMBAZ['optimizer_cron_interval_seconds'],
            'max_workers' => FILMBAZ['optimizer_max_workers'],
            'max_replay_bytes' => FILMBAZ['optimizer_max_replay_bytes'],
            'php_execution_seconds' => (int)ini_get('max_execution_time'),
        ]);
        OptimizerStore::write($path, [
            'id' => bin2hex(random_bytes(16)), 'generation' => $configuration['generation'],
            'benchmark_id' => $status['id'] ?? null, 'benchmark_state' => $status['state'] ?? null, 'analysis' => $analysis,
        ]);
    } finally {
        LockManager::release($lock);
    }
    return 'analysis';
}

/** @param array<string, mixed>|null $cached */
function optimizer_change(string $root, string $action, bool $confirmed, ?array $cached): string
{
    if (!$confirmed) {
        throw new JobError('optimizer_confirmation', t('تأیید مدیر برای تغییر تنظیمات لازم است.'), 422);
    }
    $generation = request_string($_POST, 'generation');
    if ($action === 'rollback') {
        OptimizerConfig::rollback($root, $generation, request_string($_POST, 'version'));
    } elseif ($action === 'default') {
        OptimizerConfig::apply($root, $generation, [], 'default');
    } elseif ($action === 'apply_profile') {
        $profiles = require __DIR__ . '/config.profiles.php';
        $name = request_string($_POST, 'profile');
        if (!isset($profiles[$name])) {
            throw new JobError('optimizer_profile', t('پروفایل انتخاب‌شده وجود ندارد.'), 422);
        }
        OptimizerConfig::apply($root, $generation, $profiles[$name], 'profile');
    } else {
        if (!is_string($cached['id'] ?? null) || !hash_equals($cached['id'], request_string($_POST, 'proposal'))
            || !is_array($cached['analysis']['custom'] ?? null) || $cached['analysis']['custom'] === []) {
            throw new JobError('optimizer_proposal', t('پیشنهاد منقضی یا نامعتبر است. تحلیل را دوباره اجرا کنید.'), 409);
        }
        $view = OptimizerConfig::view($root);
        $values = array_replace($view['runtime_values'], $cached['analysis']['custom']);
        OptimizerConfig::apply($root, $generation, $values, 'recommendation');
    }
    return 'configuration';
}

function optimizer_clear(string $root, bool $confirmed, string $path, ?OptimizerBenchmark $benchmark = null): string
{
    if (!$confirmed) {
        throw new JobError('optimizer_confirmation', t('تأیید مدیر برای حذف داده‌های پایش لازم است.'), 422);
    }
    $lock = LockManager::require('optimizer-analysis');
    try {
        if ($benchmark === null) {
            OptimizerMonitor::clear($root);
        } else {
            $benchmark->clear();
        }
        OptimizerStore::write($path, []);
    } finally {
        LockManager::release($lock);
    }
    return $benchmark === null ? 'clear' : 'clear_benchmarks';
}
