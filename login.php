<?php
// login.php
require_once __DIR__ . '/bootstrap.php';

if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$success = '';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

if ($method === 'GET') {
    try {
        StorageInitializer::ensure();
    } catch (JobError $e) {
        http_response_code($e->httpStatus);
        $error = t($e->getMessage());
    }
}

if (isset($_GET['logout']) && $_GET['logout'] === 'success') {
    $success = t('با موفقیت خارج شدید.');
}

if ($method === 'POST') {
    $lock = null;
    try {
        if (!csrf_valid()) {
            throw new JobError('csrf', t('فرم ورود منقضی شده است. دوباره تلاش کنید.'), 403);
        }
        if (!EnvironmentConfig::validCredentials(FILMBAZ['username'], FILMBAZ['password_hash'])) {
            throw new JobError('configuration', t('مدیر باید رمز عبور برنامه را تنظیم کند.'), 503);
        }
        $progress = new ProgressManager();
        $address = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '');
        $bucket = substr(hash('sha256', $address === false ? 'unavailable' : $address), 0, 24);
        $lock = LockManager::acquire('login:rate');
        if ($lock === null) {
            header('Retry-After: 1');
            throw new JobError('rate_busy', t('ورود موقتاً مشغول است. دوباره تلاش کنید.'), 429);
        }
        $path = FILMBAZ['state_dir'] . '/login-rate.json';
        $now = time();
        $rate = $progress->readJson($path) ?? [];
        if (($rate['expires'] ?? 0) <= $now) {
            $rate = ['expires' => $now + 300, 'total' => 0, 'addresses' => []];
        }
        if (!is_int($rate['expires']) || !is_int($rate['total'] ?? null) || !is_array($rate['addresses'] ?? null)
            || !is_int($rate['addresses'][$bucket] ?? 0)) {
            throw new JobError('metadata', t('خواندن وضعیت محدودیت ورود ناموفق بود.'), 503);
        }
        $failures = $rate['addresses'][$bucket] ?? 0;
        if ($failures >= 5 || $rate['total'] >= 60) {
            header('Retry-After: ' . max(1, $rate['expires'] - $now));
            throw new JobError('rate_limit', t('تعداد تلاش‌ها زیاد بود. چند دقیقه صبر کنید.'), 429);
        }
        $username = trim(request_string($_POST, 'username'));
        $password = request_string($_POST, 'password');
        if (strlen($password) <= 1024 && password_verify($password, FILMBAZ['password_hash'])
            && hash_equals(FILMBAZ['username'], $username)) {
            if ($failures > 0) {
                unset($rate['addresses'][$bucket]);
                $progress->writeJson($path, $rate);
            }
            if (!session_regenerate_id(true)) {
                throw new JobError('session', t('ایجاد نشست جدید ناموفق بود.'), 503);
            }
            $_SESSION = [
                'principal' => session_principal(),
            ];
            touch_session();
            session_write_close();
            LockManager::release($lock);
            header('Location: dashboard.php', true, 303);
            exit;
        }
        $rate['addresses'][$bucket] = $failures + 1;
        $rate['total']++;
        $progress->writeJson($path, $rate);
        $error = t('نام کاربری یا رمز عبور اشتباه است.');
    } catch (JobError $e) {
        http_response_code($e->httpStatus);
        $error = t($e->getMessage());
    } catch (Throwable $e) {
        http_response_code(503);
        $error = t('ورود موقتاً در دسترس نیست.');
        error_log('HostFileForge login failed with ' . get_class($e));
    } finally {
        LockManager::release($lock);
    }
}
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; "
    . SiteBranding::imagePolicy());
require __DIR__ . '/templates/login-page.php';
renderLoginPage($error, $success);
