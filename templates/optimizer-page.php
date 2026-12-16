<?php
declare(strict_types=1);

if (!isset($csrf, $error, $notice)) {
    http_response_code(404);
    return;
}
$benchmarkHistory = $benchmarkHistory ?? [];
$eligible = $eligible ?? false;
$profiles = $profiles ?? [];
$recommendation = $recommendation ?? null;

function optimizer_html(mixed $value): string
{
    if ($value === null) {
        return th('common.unknown');
    }
    if (is_float($value)) {
        return escape_html((string)round($value, 3));
    }
    if (is_scalar($value) && !is_bool($value)) {
        return escape_html((string)$value);
    }
    return escape_html(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
}

$labels = [
    'quick' => t('سریع'), 'standard' => t('استاندارد'), 'advanced' => t('پیشرفته'),
    'speed' => t('سرعت بیشتر'), 'balanced' => t('متعادل'), 'reliability' => t('پایداری بیشتر'), 'low-resource' => t('مصرف کم'),
    'apply' => t('اعمال پیشنهاد'), 'apply_profile' => t('اعمال پروفایل کارخانه'), 'default' => t('بازگشت به تنظیمات پایه'),
    'chunk_bytes' => t('اندازهٔ قطعه، بایت'), 'slice_seconds' => t('زمان هر گام، ثانیه'),
    'continuous_seconds' => t('بودجهٔ انتقال پیوسته، ثانیه'), 'checkpoint_bytes' => t('فاصلهٔ Checkpoint، بایت'),
    'checkpoint_seconds' => t('فاصلهٔ زمانی Checkpoint، ثانیه'), 'stall_seconds' => t('مهلت توقف جریان، ثانیه'),
    'connect_seconds' => t('مهلت اتصال، ثانیه'), 'max_workers' => t('حداکثر Worker'), 'worker_budget_seconds' => t('بودجهٔ Worker، ثانیه'),
    'max_retries' => t('حداکثر تلاش مجدد'), 'retry_base_seconds' => t('تأخیر پایهٔ Retry، ثانیه'),
    'retry_max_seconds' => t('حداکثر تأخیر Retry، ثانیه'), 'retry_after_max_seconds' => t('سقف Retry-After، ثانیه'),
];
$states = [
    'idle' => t('آزمونی ثبت نشده است'), 'pending' => t('در صف'), 'running' => t('در حال اجرا'), 'completed' => t('تکمیل شد'),
    'cancelled' => t('لغو شد'), 'interrupted' => t('قطع شد'), 'failed' => t('ناموفق'), 'insufficient_data' => t('optimizer.insufficient_data'),
];
?>
<!DOCTYPE html>
<html lang="<?= I18n::locale() ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="UTF-8">
    <?php require_once dirname(__DIR__) . '/lib/ApplicationShell.php'; ApplicationShell::preferencesHead(); ?>
    <?php I18n::assets(); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= SiteBranding::title(t('بهینه‌سازی هوشمند هاست')) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/optimizer.css">
    <script defer src="assets/js/optimizer.js"></script>
    <?php ApplicationShell::head(); ?>
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('optimizer'); ?>
<main class="container diagnostics optimizer">
    <header class="optimizer-header">
        <h1><?= th('بهینه‌سازی هوشمند هاست') ?></h1>
        <nav aria-label="<?= th('مسیرهای پنل') ?>">
            <?php if (isset($environment)): ?>
                <a href="?format=json"><?= th('خروجی JSON') ?></a>
                <a href="?format=txt"><?= th('خروجی TXT') ?></a>
                <a href="?format=md"><?= th('خروجی Markdown') ?></a>
            <?php endif; ?>
        </nav>
    </header>
    <p role="status" id="optimizer-message" <?= $notice === '' && $error === '' ? 'hidden' : '' ?>><?= escape_html($error ?: $notice) ?></p>
    <?php if (isset($environment, $benchmarkLimits, $latest, $monitor, $configuration)): ?>
    <div class="optimizer-grid">
        <section class="optimizer-card" aria-labelledby="host-title">
            <h2 id="host-title"><?= th('وضعیت هاست') ?></h2>
            <dl class="optimizer-summary">
                <dt><?= th('PHP و معماری') ?></dt><dd dir="ltr"><?= escape_html(PHP_VERSION) ?> · <?= PHP_INT_SIZE * 8 ?> bit · <?= escape_html(PHP_SAPI) ?></dd>
                <dt><?= th('حافظهٔ PHP') ?></dt><dd dir="ltr"><?= escape_html((string)ini_get('memory_limit')) ?></dd>
                <dt>cURL</dt><dd dir="ltr"><?= extension_loaded('curl') ? optimizer_html(curl_version()['version'] ?? null) : th('common.unknown') ?></dd>
                <dt><?= th('پروفایل پایه') ?></dt><dd dir="ltr"><?= optimizer_html($configuration['profile']) ?></dd>
                <dt><?= th('وضعیت تنظیمات پنل') ?></dt><dd dir="ltr"><?= optimizer_html($configuration['status']) ?></dd>
                <dt><?= th('پایش دانلودها') ?></dt><dd><?= ($monitor['enabled'] ?? false) ? t('فعال') : t('غیرفعال') ?></dd>
                <dt><?= th('اجرای زمان‌بندی‌شدهٔ ثبت‌شده') ?></dt><dd dir="ltr"><?= optimizer_html($monitor['scheduler']['scheduled_starts'] ?? null) ?></dd>
            </dl>
            <details><summary><?= th('جزئیات تشخیص و محدودیت‌های هاست') ?></summary><pre dir="ltr"><?= escape_html(json_encode($environment, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
        </section>
        <section class="optimizer-card" aria-labelledby="test-title">
            <h2 id="test-title"><?= th('آزمون عملکرد') ?></h2>
            <form method="post" id="benchmark-form">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <input type="hidden" name="action" value="benchmark_start">
                <label for="mode"><?= th('سطح آزمون') ?></label>
                <select id="mode" name="mode">
                    <?php foreach ($benchmarkLimits as $mode => $limits): ?>
                        <option value="<?= optimizer_html($mode) ?>" data-traffic="<?= (int)($limits['traffic_bytes'] / 1048576) ?>" data-disk="<?= (int)($limits['disk_bytes'] / 1048576) ?>" data-duration="<?= (int)$limits['duration_seconds'] ?>" data-confirm="<?= $limits['requires_confirmation'] ? 'yes' : 'no' ?>">
                            <?= optimizer_html($labels[$mode] ?? $mode) ?> · <?= (int)($limits['traffic_bytes'] / 1048576) ?> <?= th('MiB شبکه ·') ?> <?= (int)($limits['disk_bytes'] / 1048576) ?> <?= th('MiB دیسک ·') ?> <?= (int)$limits['duration_seconds'] ?> <?= th('ثانیه') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <label for="urls"><?= th('پیوند مستقیم مجاز برای آزمون شبکه') ?></label>
                <textarea id="urls" name="urls" rows="3" maxlength="12300" dir="ltr" spellcheck="false" autocomplete="off" placeholder="https://example.com/test-file"></textarea>
                <small><?= th('حداکثر سه پیوند، هر کدام در یک خط. با خالی‌گذاشتن پیوندها فقط CPU و دیسک سنجیده می‌شوند. یک Worker آزمون به‌کار می‌رود.') ?></small>
                <small><?= th('سقف شبکه برای دادهٔ قابل مشاهدهٔ HTTP است. سربار DNS، TLS و حمل شبکه بیرون از این اندازه‌گیری است.') ?></small>
                <details>
                    <summary><?= th('بودجهٔ سفارشی در محدودهٔ سطح انتخابی') ?></summary>
                    <div class="optimizer-fields">
                        <label><?= th('شبکه، MiB') ?> <input type="number" name="traffic_mib" min="0" step="1" inputmode="numeric" dir="ltr"></label>
                        <label><?= th('دیسک، MiB') ?> <input type="number" name="disk_mib" min="0" step="1" inputmode="numeric" dir="ltr"></label>
                        <label><?= th('زمان، ثانیه') ?> <input type="number" name="duration_seconds" min="1" step="1" inputmode="numeric" dir="ltr"></label>
                    </div>
                </details>
                <label class="optimizer-confirm"><input type="checkbox" name="confirmed" value="yes"> <?= th('مصرف منابع آزمون استاندارد یا پیشرفته را تأیید می‌کنم') ?></label>
                <button type="submit"><?= th('شروع آزمون') ?></button>
            </form>
            <form method="post" id="benchmark-cancel" data-state="<?= optimizer_html($latest['state'] ?? 'idle') ?>" data-id="<?= optimizer_html($latest['id'] ?? '') ?>">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <input type="hidden" name="action" value="benchmark_cancel">
                <input type="hidden" name="benchmark_id" value="<?= optimizer_html($latest['id'] ?? '') ?>">
                <button type="submit"><?= th('درخواست توقف آزمون') ?></button>
                <span id="benchmark-state" role="status"><?= optimizer_html($states[$latest['state'] ?? 'idle'] ?? $latest['state']) ?></span>
            </form>
        </section>
    </div>

    <section class="optimizer-card" aria-labelledby="results-title">
        <h2 id="results-title"><?= th('اندازه‌گیری‌های آزمون') ?></h2>
        <?php if (($latest['state'] ?? 'idle') === 'idle'): ?>
            <p><?= th('با اجرای آزمون، اندازه‌گیری CPU و دیسک و در صورت ورود پیوند، اندازه‌گیری شبکه اینجا نمایش داده می‌شود.') ?></p>
        <?php else: ?>
            <dl class="optimizer-summary">
                <dt><?= th('وضعیت') ?></dt><dd><?= optimizer_html($states[$latest['state']] ?? $latest['state']) ?></dd>
                <dt><?= th('دادهٔ دریافت‌شده، بایت') ?></dt><dd dir="ltr"><?= optimizer_html($latest['traffic_bytes'] ?? null) ?></dd>
                <dt><?= th('اوج حجم فایل موقت، بایت') ?></dt><dd dir="ltr"><?= optimizer_html($latest['disk_peak_bytes'] ?? null) ?></dd>
                <dt><?= th('مدت، ثانیه') ?></dt><dd dir="ltr"><?= optimizer_html($latest['duration_seconds'] ?? null) ?></dd>
            </dl>
            <?php foreach (['disk' => t('دیسک'), 'cpu' => t('CPU و هش'), 'checkpoints' => 'Checkpoint', 'network' => t('شبکه و مبدأ')] as $key => $label): ?>
                <details><summary><?= optimizer_html($label) ?></summary><pre dir="ltr"><?= escape_html(json_encode($latest[$key] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
            <?php endforeach; ?>
            <details><summary><?= th('جزئیات آزمون و تاریخچه') ?></summary><pre dir="ltr"><?= escape_html(json_encode(['latest' => $latest, 'history' => $benchmarkHistory], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
            <form method="post" class="optimizer-inline">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <label class="optimizer-confirm"><input type="checkbox" name="confirmed" value="yes" required> <?= th('پاک‌کردن تاریخچهٔ آزمون و آخرین پیشنهاد را تأیید می‌کنم') ?></label>
                <button type="submit" name="action" value="clear_benchmarks"><?= th('پاک‌کردن تاریخچهٔ آزمون') ?></button>
            </form>
        <?php endif; ?>
    </section>

    <section class="optimizer-card" aria-labelledby="analysis-title">
        <h2 id="analysis-title"><?= th('تحلیل و پیشنهاد تنظیمات') ?></h2>
        <form method="post" class="optimizer-inline">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <input type="hidden" name="action" value="analyze">
            <label for="goal"><?= th('هدف') ?></label>
            <select id="goal" name="goal">
                <?php foreach (['balanced', 'speed', 'reliability', 'low-resource'] as $goal): ?>
                    <option value="<?= optimizer_html($goal) ?>" <?= ($recommendation['goal'] ?? 'balanced') === $goal ? 'selected' : '' ?>><?= optimizer_html($labels[$goal]) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit"><?= th('تحلیل آزمون و دانلودهای قبلی') ?></button>
        </form>
        <?php if (is_array($recommendation)): ?>
            <p><?= th('اطمینان پیشنهاد') ?> <strong dir="ltr"><?= optimizer_html($recommendation['confidence'] ?? null) ?></strong>
                <?php if (!$eligible): ?> <?= th('· تحلیل به‌روزرسانی لازم دارد.') ?><?php endif; ?></p>
            <div class="diagnostics-scroll"><table>
                <thead><tr><th><?= th('پارامتر') ?></th><th><?= th('مؤثر') ?></th><th><?= th('پیشنهاد') ?></th><th><?= th('دلیل و اعتبارسنجی') ?></th><th><?= th('اطمینان') ?></th></tr></thead>
                <tbody>
                <?php foreach (($recommendation['parameters'] ?? []) as $name => $details): ?>
                    <tr><th><?= optimizer_html($labels[$name] ?? $name) ?></th><td dir="ltr"><?= optimizer_html($details['current'] ?? null) ?></td>
                        <td dir="ltr"><?= optimizer_html($details['recommended'] ?? null) ?></td>
                        <td><?= optimizer_html(I18n::analysis($details['reason'] ?? null)) ?>
                            <details><summary><?= th('شواهد، مزیت و ریسک') ?></summary><pre><?= optimizer_html(I18n::analysis(array_intersect_key($details, array_flip(['evidence', 'benefit', 'risk', 'validation'])))) ?></pre></details></td>
                        <td dir="ltr"><?= optimizer_html($details['confidence'] ?? null) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php foreach (['bottlenecks' => t('گلوگاه‌ها و عدم قطعیت'), 'profiles' => t('مقایسهٔ تخمینی پروفایل‌ها'), 'sources' => t('تحلیل مبدأها'), 'validation' => t('اعتبارسنجی عملکرد')] as $key => $label): ?>
                <details><summary><?= optimizer_html($label) ?></summary><pre dir="ltr"><?= escape_html(json_encode(I18n::analysis($recommendation[$key] ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
            <?php endforeach; ?>
            <?php if (!empty($recommendation['custom'])): ?>
                <details><summary><?= th('کد Profile پیشنهادی برای پیکربندی خصوصی') ?></summary><pre dir="ltr"><?= escape_html(var_export($recommendation['custom'], true)) ?></pre></details>
            <?php endif; ?>
        <?php else: ?>
            <p><strong><?= th('optimizer.insufficient_data') ?></strong> <?= th('· برای شروع تحلیل، آزمون یا نمونه‌های دانلود عادی را بررسی کنید.') ?></p>
        <?php endif; ?>
    </section>

    <section class="optimizer-card" aria-labelledby="config-title">
        <h2 id="config-title"><?= th('تنظیمات مؤثر و تاریخچه') ?></h2>
        <p><?= th('هر درخواست وب و هر اجرای CLI تنظیمات ابتدای اجرای خود را حفظ می‌کند. گام بعدی دانلود تنظیمات جدید را می‌خواند.') ?></p>
        <?php if (!$configuration['enabled']): ?><p><?= th('تغییر تنظیمات در پنل از پیکربندی خصوصی غیرفعال است.') ?></p><?php endif; ?>
        <?php if ($configuration['status'] === 'fallback' || $configuration['history_status'] === 'backup'): ?>
            <p><?= th('خواندن نسخهٔ اصلی موفق نبود. تنظیمات پایه برای اجرا و نسخه‌های معتبر پشتیبان برای بازیابی در دسترس‌اند.') ?></p>
        <?php endif; ?>
        <div class="diagnostics-scroll"><table>
            <thead><tr><th><?= th('پارامتر') ?></th><th><?= th('پایه') ?></th><th><?= th('مؤثر') ?></th><th><?= th('مقدار دستی محفوظ') ?></th></tr></thead>
            <tbody>
            <?php foreach ($configuration['effective'] as $name => $value): ?>
                <tr><th><?= optimizer_html($labels[$name] ?? $name) ?></th><td dir="ltr"><?= optimizer_html($configuration['configured'][$name] ?? null) ?></td>
                    <td dir="ltr"><?= optimizer_html($value) ?></td><td><?= in_array($name, $configuration['manual_keys'], true) ? t('بله') : '—' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($configuration['enabled']): ?>
        <form method="post" class="optimizer-inline">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <input type="hidden" name="generation" value="<?= optimizer_html($configuration['generation']) ?>">
            <input type="hidden" name="proposal" value="<?= optimizer_html($cached['id'] ?? '') ?>">
            <label for="profile"><?= th('پروفایل کارخانه') ?></label>
            <select id="profile" name="profile" dir="ltr">
                <?php foreach (array_keys($profiles) as $profile): ?><option><?= optimizer_html($profile) ?></option><?php endforeach; ?>
            </select>
            <label class="optimizer-confirm"><input type="checkbox" name="confirmed" value="yes" required> <?= th('تغییر تنظیمات را تأیید می‌کنم') ?></label>
            <?php foreach (['apply', 'apply_profile', 'default'] as $operation): ?>
                <button type="submit" name="action" value="<?= optimizer_html($operation) ?>" <?= $operation === 'apply' && (!$eligible || empty($recommendation['custom'])) ? 'disabled' : '' ?>><?= optimizer_html($labels[$operation]) ?></button>
            <?php endforeach; ?>
        </form>
        <?php endif; ?>
        <?php if ($configuration['history'] !== []): ?>
            <details><summary><?= th('تاریخچهٔ تغییرات تنظیمات') ?></summary><pre dir="ltr"><?= escape_html(json_encode($configuration['history'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) ?></pre></details>
            <?php if ($configuration['enabled']): ?>
            <form method="post" class="optimizer-inline">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <input type="hidden" name="generation" value="<?= optimizer_html($configuration['generation']) ?>">
                <label for="version"><?= th('نسخه برای بازگردانی') ?></label>
                <select name="version" id="version" dir="ltr">
                    <?php foreach ($configuration['history'] as $version): ?>
                        <option value="<?= optimizer_html($version['id']) ?>"><?= optimizer_html(gmdate('Y-m-d H:i:s', $version['at']) . ' UTC · ' . $version['reason'] . ' · ' . substr($version['id'], 0, 7)) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="optimizer-confirm"><input type="checkbox" name="confirmed" value="yes" required> <?= th('بازگردانی را تأیید می‌کنم') ?></label>
                <button type="submit" name="action" value="rollback"><?= th('بازگردانی نسخه') ?></button>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="optimizer-card" aria-labelledby="monitor-title">
        <h2 id="monitor-title"><?= th('تاریخچهٔ عملکرد و Worker') ?></h2>
        <?php foreach (['scheduler' => t('زمان‌بندی و Cron'), 'post_apply' => t('مقایسهٔ قبل و بعد'), 'sources' => t('نمونه‌ها به تفکیک مبدأ'), 'revisions' => t('خلاصهٔ نسخه‌ها'), 'samples' => t('نمونه‌های ثبت‌شده')] as $key => $label): ?>
            <details><summary><?= optimizer_html($label) ?></summary><pre dir="ltr"><?= escape_html(json_encode($monitor[$key] ?? 'UNKNOWN', JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
        <?php endforeach; ?>
        <form method="post" class="optimizer-inline">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <label class="optimizer-confirm"><input type="checkbox" name="confirmed" value="yes" required> <?= th('پاک‌کردن آمار پایش و آخرین پیشنهاد را تأیید می‌کنم') ?></label>
            <button type="submit" name="action" value="clear_metrics"><?= th('پاک‌کردن آمار پایش') ?></button>
        </form>
    </section>
    <?php endif; ?>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
