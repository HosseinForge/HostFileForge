<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (PHP_VERSION_ID < 80100) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "HostFileForge requires PHP 8.1 or later.\n");
        exit(1);
    }
    http_response_code(503);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['status' => 'error', 'msg' => 'HostFileForge requires PHP 8.1 or later.']);
    exit;
}

require_once __DIR__ . '/lib/I18n.php';
require_once __DIR__ . '/lib/ProjectIdentity.php';
require_once __DIR__ . '/lib/SiteBranding.php';
require_once __DIR__ . '/lib/functions.php';
require_once __DIR__ . '/lib/Logger.php';
require_once __DIR__ . '/lib/LockManager.php';
require_once __DIR__ . '/lib/StorageInitializer.php';
require_once __DIR__ . '/lib/ProgressManager.php';
require_once __DIR__ . '/lib/HttpClient.php';
require_once __DIR__ . '/lib/Downloader.php';
require_once __DIR__ . '/lib/OptimizerStore.php';
require_once __DIR__ . '/lib/OptimizerConfig.php';
require_once __DIR__ . '/lib/OptimizerMonitor.php';
require_once __DIR__ . '/lib/FileManagerState.php';
require_once __DIR__ . '/lib/DirectoryNativeProcess.php';
require_once __DIR__ . '/lib/DirectoryPublication.php';
require_once __DIR__ . '/lib/DirectoryMoveInventory.php';
require_once __DIR__ . '/lib/DirectoryMergePlan.php';
require_once __DIR__ . '/lib/DirectoryMergeWorkflow.php';
require_once __DIR__ . '/lib/DirectoryMergeExecution.php';
require_once __DIR__ . '/lib/FileOperationStore.php';
require_once __DIR__ . '/lib/FileOperationPayload.php';
require_once __DIR__ . '/lib/DirectoryCopyOperation.php';
require_once __DIR__ . '/lib/FileOperationRunner.php';
require_once __DIR__ . '/lib/FileOperationQueue.php';
require_once __DIR__ . '/lib/FileOperationBatch.php';
require_once __DIR__ . '/lib/UploadStore.php';
require_once __DIR__ . '/lib/UploadTransfer.php';
require_once __DIR__ . '/lib/Uploads.php';
require_once __DIR__ . '/lib/MediaFiles.php';
require_once __DIR__ . '/lib/MediaRename.php';
require_once __DIR__ . '/lib/MediaInventory.php';
require_once __DIR__ . '/lib/MediaArchive.php';
require_once __DIR__ . '/lib/MediaLibraryJobs.php';

try {
    define('FILMBAZ_BASE', require __DIR__ . '/config.php');
    define('FILMBAZ', OptimizerConfig::load(FILMBAZ_BASE));
    if (!is_int(FILMBAZ['session_idle_seconds']) || FILMBAZ['session_idle_seconds'] < 60
        || FILMBAZ['session_idle_seconds'] > 86400) {
        throw new RuntimeException('Invalid session configuration');
    }
    if (PHP_SAPI !== 'cli') {
        if (FILMBAZ['require_https'] && !is_https()) {
            http_response_code(403);
            exit(t('security.https_required'));
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_cookies', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string)FILMBAZ['session_idle_seconds']);
        // This name is part of the existing session protocol, independent of branding.
        session_name('FilmBazPro' . substr(hash('sha256', __DIR__), 0, 12));
        if (!session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax',
        ]) || !session_start()) {
            throw new RuntimeException('Session initialization');
        }
        csrf_token();
        header('Content-Language: ' . I18n::locale());
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
    }
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "HostFileForge initialization failed. Check PHP and configuration.\n");
        exit(1);
    }
    json_response(['status' => 'error', 'msg' => t('راه‌اندازی برنامه ناموفق بود. تنظیمات PHP و برنامه را بررسی کنید.')], 503);
}

function require_transfer_runtime(): void
{
    if (PHP_INT_SIZE < 8 || !extension_loaded('curl')) {
        throw new JobError('runtime', t('انتقال فایل به PHP ۶۴ بیتی و افزونه cURL نیاز دارد.'), 503);
    }
    if (!is_array(FILMBAZ['source_ports']) || !array_is_list(FILMBAZ['source_ports'])) {
        throw new JobError('configuration', t('فهرست درگاه‌های مبدأ معتبر نیست.'), 503);
    }
    foreach (FILMBAZ['source_ports'] as $port) {
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new JobError('configuration', t('درگاه تنظیم‌شده برای مبدأ معتبر نیست.'), 503);
        }
    }
    foreach ([
        'slice_seconds' => [1, 600], 'continuous_seconds' => [1, 86400],
        'worker_budget_seconds' => [1, 86400],
        'connect_seconds' => [1, 60], 'stall_seconds' => [1, 600],
        'chunk_bytes' => [1, 512 * 1024 * 1024], 'checkpoint_bytes' => [1, 512 * 1024 * 1024],
        'checkpoint_seconds' => [1, 60],
        'max_bytes' => [1, 512 * 1024 ** 4], 'reserve_bytes' => [0, 512 * 1024 ** 4],
        'max_retries' => [0, 30], 'retry_base_seconds' => [0, 86400], 'retry_max_seconds' => [0, 86400],
        'retry_after_max_seconds' => [1, 604800],
        'max_workers' => [1, 16], 'max_jobs' => [1, 5000],
    ] as $key => [$min, $max]) {
        if (!is_int(FILMBAZ[$key]) || FILMBAZ[$key] < $min || FILMBAZ[$key] > $max) {
            throw new JobError('configuration', t('مقادیر تنظیمات انتقال نامعتبرند.'), 503);
        }
    }
}

function isLoggedIn(): bool
{
    $principal = $_SESSION['principal'] ?? null;
    $lastActivity = $_SESSION['last_activity'] ?? null;
    $now = time();
    return EnvironmentConfig::validCredentials(FILMBAZ['username'], FILMBAZ['password_hash'])
        && is_string($principal) && hash_equals(session_principal(), $principal)
        && is_int($lastActivity) && $lastActivity <= $now
        && $now - $lastActivity < FILMBAZ['session_idle_seconds'];
}

function touch_session(): void
{
    $_SESSION['last_activity'] = time();
}

function session_principal(): string
{
    return hash('sha256', __DIR__ . "\0" . FILMBAZ['username'] . "\0" . FILMBAZ['password_hash']);
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_valid(): bool
{
    $token = $_SESSION['csrf'] ?? null;
    return is_string($token)
        && hash_equals($token, request_string($_SERVER, 'HTTP_X_CSRF_TOKEN') ?: request_string($_POST, 'csrf'));
}
