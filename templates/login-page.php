<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/ApplicationShell.php';

function renderLoginPage(string $error, string $success): void
{
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php ApplicationShell::preferencesHead(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= SiteBranding::title(t('branding.login')) ?></title>
    <?php I18n::assets(); ApplicationShell::head(); ?>
</head>
<body class="hff-page">
<a class="hff-skip" href="#hff-main"><?= th('shell.skip') ?></a>
<div class="hff-auth">
    <div class="hff-auth-aside">
        <?php SiteBranding::header(); ?>
        <div class="hff-auth-message">
            <div class="hff-auth-rule" aria-hidden="true"></div>
            <p class="hff-auth-heading"><?= th('shell.login_heading') ?></p>
            <p><?= th('shell.login_description') ?></p>
        </div>
    </div>
    <main class="hff-auth-main" id="hff-main" tabindex="-1">
        <div class="hff-auth-settings"><?php ApplicationShell::preferences(false); ?></div>
        <section class="hff-panel hff-login-box login-box" aria-labelledby="hff-login-title">
            <header>
                <h1 id="hff-login-title"><?= th('branding.login') ?></h1>
                <p class="hff-muted"><?= th('shell.login_intro') ?></p>
            </header>
            <?php if ($success !== ''): ?>
                <p class="hff-notice hff-success success-msg" role="status"><?= escape_html($success) ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="hff-notice hff-danger error" id="hff-login-error" tabindex="-1"
                    role="alert" data-hff-login-error><?= escape_html($error) ?></p>
            <?php endif; ?>
            <form method="post" class="login-form hff-login-form"<?= $error !== '' ? ' aria-describedby="hff-login-error"' : '' ?>>
                <input type="hidden" name="csrf" value="<?= escape_html(csrf_token()) ?>">
                <div class="hff-field">
                    <label for="username"><?= th('نام کاربری:') ?></label>
                    <input class="hff-control" id="username" name="username" required autocomplete="username"
                        autocapitalize="none" spellcheck="false" dir="auto">
                </div>
                <div class="hff-field">
                    <label for="password"><?= th('رمز عبور:') ?></label>
                    <div class="hff-password-field">
                        <input class="hff-control" id="password" type="password" name="password" dir="ltr"
                            required maxlength="1024" autocomplete="current-password">
                        <button class="hff-button hff-icon-button" id="hff-password-toggle" type="button"
                            aria-pressed="false" aria-controls="password" aria-label="<?= th('shell.show_password') ?>">
                            <?= ApplicationShell::icon('eye') ?>
                        </button>
                    </div>
                </div>
                <button class="hff-button hff-primary" type="submit"><?= th('ورود') ?></button>
            </form>
            <p class="hff-login-status hff-muted" id="hff-login-status" role="status"
                data-pending="<?= th('shell.signing_in') ?>"></p>
            <p class="hff-muted"><?= th('نام کاربری و رمز عبور را می‌توانید از مدیریت سایت دریافت کنید.') ?></p>
        </section>
        <?php SiteBranding::footer(); ?>
    </main>
</div>
</body>
</html>
<?php
}
