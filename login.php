<?php
// login.php
require_once __DIR__ . '/bootstrap.php';

if (isLoggedIn()) {
    header('Location: remote-downloader.php');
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
            header('Location: remote-downloader.php', true, 303);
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
header('Content-Security-Policy: ' . SiteBranding::imagePolicy());
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= SiteBranding::title(t('branding.login')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
        }

        .login-box {
            max-width: 420px;
            margin: 80px auto;
            padding: 40px 35px;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.1);
        }

        .login-box h2 {
            text-align: center;
            margin-bottom: 35px;
            color: #333;
            font-size: 22px;
        }

        .login-form {
            display: grid;
            gap: 24px;
            width: 100%;
        }

        .form-group {
            width: 100%;
            display: block;
            margin: 0;
            padding: 0;
        }

        .form-group label {
            display: block;
            width: 100%;
            text-align: start;
            margin: 0 0 8px 0;
            padding: 0;
            font-weight: bold;
            color: #555;
            font-size: 14.5px;
        }

        .form-group input,
        .form-group input[type="text"],
        .form-group input[type="password"] {
            display: block;
            width: 100%;
            max-width: 100%;
            height: 52px;
            margin: 0;
            padding: 14px 16px;
            border: 2px solid #ddd;
            border-radius: 6px;
            font-size: 16px;
            line-height: normal;
            direction: ltr;
            text-align: left;
            background: #fff;
            outline: none;
            appearance: none;
            -webkit-appearance: none;
            transition: all 0.3s;
        }

        .form-group input:focus {
            border-color: #28a745;
            box-shadow: 0 0 0 3px rgba(40, 167, 69, 0.15);
        }

        button {
            width: 100%;
            padding: 15px;
            background: #28a745;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
            margin-top: 10px;
        }

        button:hover {
            background: #218838;
        }

        .error {
            color: #dc3545;
            background: #f8d7da;
            padding: 12px;
            border-radius: 6px;
            text-align: center;
            margin-bottom: 18px;
        }

        .success-msg {
            color: #155724;
            background: #d4edda;
            padding: 12px;
            border-radius: 6px;
            text-align: center;
            margin-bottom: 18px;
        }

        .login-help {
            text-align: center;
            margin-top: 25px;
            color: #666;
            font-size: 13px;
        }

        @media (max-width: 480px) {
            .login-box {
                max-width: calc(100% - 30px);
                margin: 40px auto;
                padding: 30px 22px;
            }
        }
    </style>
</head>

<body class="localized-page">
<?php SiteBranding::header(); I18n::selector(); ?>
<div class="container login-box">
    <h2><?= th('branding.login') ?></h2>

    <?php if ($success): ?>
        <div class="success-msg">
            <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="POST" class="login-form">
        <input type="hidden" name="csrf" value="<?= escape_html(csrf_token()) ?>">
        <div class="form-group">
            <label for="username"><?= th('نام کاربری:') ?></label>
            <input id="username" type="text" name="username" value="admin" required autofocus autocomplete="username">
        </div>

        <div class="form-group">
            <label for="password"><?= th('رمز عبور:') ?></label>
            <input id="password" type="password" name="password" required maxlength="1024" autocomplete="current-password">
        </div>

        <button type="submit"><?= th('ورود') ?></button>
    </form>

    <p class="login-help">
        <?= th('نام کاربری و رمز عبور را می‌توانید از مدیریت سایت دریافت کنید.') ?>
    </p>
</div>
<?php SiteBranding::footer(); ?>
</body>
</html>
