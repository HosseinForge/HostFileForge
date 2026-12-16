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
    if (is_int($value) || is_float($value)) {
        return escape_html(I18n::number($value, is_float($value) ? 3 : 0));
    }
    if (is_bool($value)) {
        return th($value ? 'بله' : 'خیر');
    }
    if (is_scalar($value) && !is_bool($value)) {
        return escape_html((string)$value);
    }
    return escape_html(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
}

/**
 * @param array<string, string> $columns
 * @param list<array<string, mixed>> $rows
 */
function optimizer_measurements(string $title, array $columns, array $rows): void
{
    if ($rows === []) {
        return;
    }
    ?>
    <details open>
        <summary><?= th($title) ?></summary>
        <div class="hff-tool-table" tabindex="0" role="region" aria-label="<?= th($title) ?>">
            <table>
                <thead><tr><?php foreach ($columns as $label): ?><th scope="col"><?= th($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($rows as $sample): ?>
                    <tr><?php foreach (array_keys($columns) as $key): ?><td><bdi dir="auto"><?= optimizer_html($sample[$key] ?? null) ?></bdi></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
    <?php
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
    <link rel="stylesheet" href="assets/css/optimizer.css">
    <script defer src="assets/js/optimizer.js"></script>
    <?php ApplicationShell::head(); ?>
    <link rel="stylesheet" href="assets/css/tool-workspace.css">
</head>
<body class="localized-page hff-page">
<?php ApplicationShell::start('optimizer'); ?>
<main class="container diagnostics optimizer hff-tool-page">
    <header class="optimizer-header hff-lead">
        <div><h1><?= th('بهینه‌سازی هوشمند هاست') ?></h1>
            <p class="hff-muted"><?= th('optimizer.intro') ?></p></div>
        <nav aria-label="<?= th('مسیرهای پنل') ?>">
            <?php if (isset($benchmarkLimits)): ?>
                <a href="?format=json"><?= th('خروجی JSON') ?></a>
                <a href="?format=txt"><?= th('خروجی TXT') ?></a>
                <a href="?format=md"><?= th('خروجی Markdown') ?></a>
            <?php endif; ?>
        </nav>
    </header>
    <p role="status" id="optimizer-message" <?= $notice === '' && $error === '' ? 'hidden' : '' ?>><?= escape_html($error ?: $notice) ?></p>
    <?php if (isset($benchmarkLimits, $latest, $monitor, $configuration)): ?>
    <?php $sections = ['benchmark' => 'آزمون عملکرد', 'measurements' => 'اندازه‌گیری‌های آزمون', 'profiles' => 'optimizer.profiles',
        'recommendations' => 'تحلیل و پیشنهاد تنظیمات', 'configuration' => 'تنظیمات مؤثر و تاریخچه', 'worker' => 'host.worker']; ?>
    <nav class="hff-tool-nav" aria-label="<?= th('مسیرهای پنل') ?>">
        <?php foreach ($sections as $sectionId => $sectionLabel): ?><a href="#optimizer-<?= $sectionId ?>"><?= th($sectionLabel) ?></a><?php endforeach; ?>
    </nav>
    <div class="optimizer-grid hff-tool-split">
        <section class="optimizer-card hff-panel hff-tool-panel" aria-labelledby="host-title">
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
            <p><a class="hff-button" href="hosting-diagnostics.php"><?= th('تشخیص هاست') ?></a></p>
        </section>
        <section class="optimizer-card hff-panel hff-tool-panel" id="optimizer-benchmark" aria-labelledby="test-title">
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
                <dl class="hff-tool-metrics" aria-label="<?= th('optimizer.budget') ?>" id="benchmark-budget">
                    <div><dt><?= th('شبکه، MiB') ?></dt><dd data-budget="traffic"><bdi><?= optimizer_html((int)($benchmarkLimits['quick']['traffic_bytes'] / 1048576)) ?></bdi></dd></div>
                    <div><dt><?= th('دیسک، MiB') ?></dt><dd data-budget="disk"><bdi><?= optimizer_html((int)($benchmarkLimits['quick']['disk_bytes'] / 1048576)) ?></bdi></dd></div>
                    <div><dt><?= th('زمان، ثانیه') ?></dt><dd data-budget="duration"><bdi><?= optimizer_html($benchmarkLimits['quick']['duration_seconds']) ?></bdi></dd></div>
                </dl>
                <p class="hff-muted"><?= th('optimizer.workload') ?></p>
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
                <label class="optimizer-confirm hff-check"><input type="checkbox" name="confirmed" value="yes"> <?= th('مصرف منابع آزمون استاندارد یا پیشرفته را تأیید می‌کنم') ?></label>
                <button type="submit"><?= th('شروع آزمون') ?></button>
            </form>
            <form method="post" id="benchmark-cancel" data-state="<?= optimizer_html($latest['state'] ?? 'idle') ?>" data-id="<?= optimizer_html($latest['id'] ?? '') ?>">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <input type="hidden" name="action" value="benchmark_cancel">
                <input type="hidden" name="benchmark_id" value="<?= optimizer_html($latest['id'] ?? '') ?>">
                <button type="submit"><?= th('درخواست توقف آزمون') ?></button>
                <span id="benchmark-state" role="status"><?= optimizer_html($states[$latest['state'] ?? 'idle'] ?? $latest['state']) ?></span>
            </form>
            <dl class="hff-tool-metrics" aria-label="<?= th('optimizer.live') ?>" id="benchmark-live" <?= ($latest['state'] ?? '') === 'running' ? '' : 'hidden' ?>>
                <?php foreach (['phase' => 'optimizer.phase', 'elapsed' => 'optimizer.elapsed', 'traffic' => 'دادهٔ دریافت‌شده، بایت',
                    'written' => 'optimizer.written', 'completed' => 'optimizer.samplesComplete', 'planned' => 'optimizer.samplesPlanned'] as $name => $label): ?>
                    <div><dt><?= th($label) ?></dt><dd><bdi data-live="<?= $name ?>"><?= th('common.unknown') ?></bdi></dd></div>
                <?php endforeach; ?>
            </dl>
        </section>
    </div>

    <section class="optimizer-card hff-panel hff-tool-panel" id="optimizer-measurements" aria-labelledby="results-title">
        <h2 id="results-title"><?= th('اندازه‌گیری‌های آزمون') ?></h2>
        <?php if (($latest['state'] ?? 'idle') === 'idle'): ?>
            <p><?= th('با اجرای آزمون، اندازه‌گیری CPU و دیسک و در صورت ورود پیوند، اندازه‌گیری شبکه اینجا نمایش داده می‌شود.') ?></p>
        <?php else: ?>
            <?php if (in_array($latest['state'], ['interrupted', 'cancelled', 'failed'], true)
                && (!empty($latest['disk']) || !empty($latest['network']) || !empty($latest['cpu']))): ?>
                <p class="hff-notice hff-warning"><?= th('optimizer.partial') ?></p>
            <?php endif; ?>
            <dl class="hff-tool-metrics">
                <div><dt><?= th('optimizer.selectedMode') ?></dt><dd><?= optimizer_html($labels[$latest['mode'] ?? ''] ?? null) ?></dd></div>
                <div><dt><?= th('host.generated') ?></dt><dd><bdi dir="ltr"><?= isset($latest['started_at'])
                    ? escape_html(I18n::dateTime($latest['started_at']) . ' UTC') : th('common.unknown') ?></bdi></dd></div>
                <div><dt><?= th('optimizer.samplesComplete') ?></dt><dd><?= optimizer_html($latest['disk_coverage']['completed_samples'] ?? null) ?></dd></div>
                <div><dt><?= th('optimizer.samplesPlanned') ?></dt><dd><?= optimizer_html($latest['disk_coverage']['planned_samples'] ?? null) ?></dd></div>
                <div><dt><?= th('optimizer.written') ?></dt><dd><?= optimizer_html($latest['disk_written_bytes'] ?? null) ?></dd></div>
                <div><dt><?= th('optimizer.sources') ?></dt><dd><?= optimizer_html(count(array_unique(array_column($latest['network'] ?? [], 'source_id')))) ?></dd></div>
            </dl>
            <dl class="optimizer-summary">
                <dt><?= th('وضعیت') ?></dt><dd><?= optimizer_html($states[$latest['state']] ?? $latest['state']) ?></dd>
                <dt><?= th('دادهٔ دریافت‌شده، بایت') ?></dt><dd dir="ltr"><?= optimizer_html($latest['traffic_bytes'] ?? null) ?></dd>
                <dt><?= th('اوج حجم فایل موقت، بایت') ?></dt><dd dir="ltr"><?= optimizer_html($latest['disk_peak_bytes'] ?? null) ?></dd>
                <dt><?= th('مدت، ثانیه') ?></dt><dd dir="ltr"><?= optimizer_html($latest['duration_seconds'] ?? null) ?></dd>
            </dl>
            <?php
            $networkRows = array_map(static fn(array $sample): array => [
                'source' => isset($sample['source_id']) ? substr($sample['source_id'], 0, 10) : null,
                'status' => $sample['status'] ?? null, 'range' => $sample['range'] ?? null, 'quality' => $sample['quality'] ?? null,
                'rate' => $sample['bytes_per_second'] ?? null, 'ttfb' => $sample['timings']['ttfb_ms'] ?? null,
                'termination' => $sample['termination'] ?? null,
            ], $latest['network'] ?? []);
            $diskRows = array_map(static fn(array $sample): array => [
                'target_bytes' => $sample['target_bytes'], 'samples' => $sample['samples'],
                'incomplete' => $sample['incomplete'] + $sample['errors'], 'rate' => $sample['write_bytes_per_second']['mean'],
                'sync' => $sample['sync_ms']['mean'],
            ], $latest['disk_summary'] ?? []);
            optimizer_measurements('optimizer.measuredNetwork', ['source' => 'مبدأ', 'status' => 'وضعیت', 'quality' => 'optimizer.sampleQuality',
                'range' => 'optimizer.range', 'rate' => 'optimizer.throughput', 'ttfb' => 'optimizer.ttfb', 'termination' => 'optimizer.termination'], $networkRows);
            optimizer_measurements('optimizer.measuredDisk', ['target_bytes' => 'optimizer.sampleSize', 'samples' => 'optimizer.samples',
                'incomplete' => 'optimizer.partial', 'rate' => 'optimizer.throughput', 'sync' => 'optimizer.fsync'], $diskRows);
            optimizer_measurements('CPU و هش', ['bytes' => 'بایت', 'target_bytes' => 'optimizer.sampleSize', 'wall_ms' => 'زمان اجرا (ms)',
                'cpu_ms' => 'زمان CPU پردازه PHP', 'bytes_per_second' => 'optimizer.throughput'], $latest['cpu'] ?? []);
            optimizer_measurements('Checkpoint', ['metadata_bytes' => 'بایت', 'sync_ms' => 'optimizer.fsync',
                'checkpoint_ms' => 'زمان اجرا (ms)'], $latest['checkpoints'] ?? []);
            ?>
            <details><summary><?= th('optimizer.reportDetails') ?></summary>
                <pre dir="ltr"><?= escape_html(json_encode(['latest' => $latest, 'history' => $benchmarkHistory], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre>
            </details>
            <form method="post" class="optimizer-inline">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <label class="optimizer-confirm hff-check"><input type="checkbox" name="confirmed" value="yes" required> <?= th('پاک‌کردن تاریخچهٔ آزمون و آخرین پیشنهاد را تأیید می‌کنم') ?></label>
                <button type="submit" name="action" value="clear_benchmarks"><?= th('پاک‌کردن تاریخچهٔ آزمون') ?></button>
            </form>
        <?php endif; ?>
    </section>

    <section class="optimizer-card hff-panel hff-tool-panel" id="optimizer-profiles" aria-labelledby="profile-compare-title">
        <h2 id="profile-compare-title"><?= th('optimizer.profiles') ?></h2>
        <p><?= th('optimizer.currentProfile') ?> · <bdi dir="ltr"><?= optimizer_html($configuration['profile']) ?></bdi></p>
        <p class="hff-muted"><?= th('optimizer.modelNote') ?></p>
        <div class="hff-tool-table" tabindex="0" role="region" aria-label="<?= th('optimizer.profiles') ?>">
            <table>
                <thead><tr><th scope="col"><?= th('پارامتر') ?></th>
                    <?php foreach (array_keys($profiles) as $profileName): ?><th scope="col"><bdi dir="ltr"><?= optimizer_html($profileName) ?></bdi></th><?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php foreach (array_keys($profiles['shared']) as $parameter): ?>
                    <tr><th scope="row"><?= optimizer_html($labels[$parameter] ?? $parameter) ?></th>
                        <?php foreach ($profiles as $parameters): ?><td><bdi><?= optimizer_html($parameters[$parameter] ?? null) ?></bdi></td><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                <?php foreach (['modeled' => ['estimated', 'single_segmented_transfer_bps'], 'observed' => ['measured', 'speed_bps']] as $type => [$group, $field]): ?>
                    <tr><th scope="row"><?= th('optimizer.' . $type) ?> · <?= th('optimizer.throughput') ?></th>
                        <?php foreach (array_keys($profiles) as $profileName): ?>
                            <?php $value = $recommendation['profiles'][$profileName][$group][$field] ?? null; ?>
                            <td><bdi><?= $value === null ? th('optimizer.insufficient_data') : optimizer_html(is_array($value) ? ($value['median'] ?? null) : $value) ?></bdi></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="optimizer-card hff-panel hff-tool-panel" id="optimizer-recommendations" aria-labelledby="analysis-title">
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
            <p class="hff-muted"><?= th('optimizer.recommendationContext') ?></p>
            <dl class="hff-tool-metrics">
                <div><dt><?= th('optimizer.samples') ?></dt><dd><?= optimizer_html($recommendation['statistics']['network_sample_count'] ?? null) ?></dd></div>
                <div><dt><?= th('optimizer.sources') ?></dt><dd><?= optimizer_html($recommendation['statistics']['repeated_sources'] ?? null) ?></dd></div>
                <div><dt><?= th('host.generated') ?></dt><dd><bdi dir="ltr"><?= isset($recommendation['generated_at'])
                    ? escape_html(I18n::dateTime($recommendation['generated_at']) . ' UTC') : th('common.unknown') ?></bdi></dd></div>
            </dl>
            <p><?= th('اطمینان پیشنهاد') ?> <strong dir="ltr"><?= optimizer_html($recommendation['confidence'] ?? null) ?></strong>
                <?php if (!$eligible): ?> <?= th('· تحلیل به‌روزرسانی لازم دارد.') ?><?php endif; ?></p>
            <div class="hff-tool-table" tabindex="0" role="region" aria-label="<?= th('تحلیل و پیشنهاد تنظیمات') ?>"><table>
                <thead><tr><th><?= th('پارامتر') ?></th><th><?= th('مؤثر') ?></th><th><?= th('پیشنهاد') ?></th><th><?= th('دلیل و اعتبارسنجی') ?></th><th><?= th('اطمینان') ?></th></tr></thead>
                <tbody>
                <?php foreach (($recommendation['parameters'] ?? []) as $name => $details): ?>
                    <tr><th><?= optimizer_html($labels[$name] ?? $name) ?></th><td dir="ltr"><?= optimizer_html($details['current'] ?? null) ?></td>
                        <td dir="ltr"><?= optimizer_html($details['recommended'] ?? null) ?></td>
                        <td><?= optimizer_html(I18n::analysis($details['reason'] ?? null)) ?>
                            <details><summary><?= th('شواهد، مزیت و ریسک') ?></summary>
                                <ul><?php foreach (['benefit', 'risk', 'validation'] as $key): ?>
                                    <?php if (isset($details[$key])): ?><li><?= optimizer_html(I18n::analysis($details[$key])) ?></li><?php endif; ?>
                                <?php endforeach; ?></ul>
                                <pre dir="ltr"><?= optimizer_html(I18n::analysis($details['evidence'] ?? null)) ?></pre>
                            </details></td>
                        <td dir="ltr"><?= optimizer_html($details['confidence'] ?? null) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <details>
                <summary><?= th('گلوگاه‌ها و عدم قطعیت') ?></summary>
                <div class="hff-tool-table" tabindex="0" role="region" aria-label="<?= th('گلوگاه‌ها و عدم قطعیت') ?>">
                    <table>
                        <thead><tr><th scope="col"><?= th('معیار') ?></th><th scope="col"><?= th('وضعیت') ?></th>
                            <th scope="col"><?= th('optimizer.confidence') ?></th><th scope="col"><?= th('اقدام پیشنهادی') ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($recommendation['bottlenecks'] ?? [] as $signal => $finding): ?>
                            <tr><th scope="row"><bdi dir="ltr"><?= optimizer_html(str_replace('_', ' ', $signal)) ?></bdi></th>
                                <td><span class="hff-pill"><?= th('optimizer.signal.' . $finding['status']) ?></span></td>
                                <td><?= optimizer_html($finding['confidence']) ?></td>
                                <td><?= optimizer_html(I18n::analysis($finding['action'] ?? null)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
            <?php foreach (['profiles' => t('مقایسهٔ تخمینی پروفایل‌ها'), 'sources' => t('تحلیل مبدأها'), 'validation' => t('اعتبارسنجی عملکرد')] as $key => $label): ?>
                <details><summary><?= optimizer_html($label) ?></summary><pre dir="ltr"><?= escape_html(json_encode(I18n::analysis($recommendation[$key] ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
            <?php endforeach; ?>
            <?php if (!empty($recommendation['custom'])): ?>
                <details><summary><?= th('کد Profile پیشنهادی برای پیکربندی خصوصی') ?></summary><pre dir="ltr"><?= escape_html(var_export($recommendation['custom'], true)) ?></pre></details>
            <?php endif; ?>
        <?php else: ?>
            <p><strong><?= th('optimizer.insufficient_data') ?></strong> <?= th('· برای شروع تحلیل، آزمون یا نمونه‌های دانلود عادی را بررسی کنید.') ?></p>
        <?php endif; ?>
    </section>

    <section class="optimizer-card hff-panel hff-tool-panel" id="optimizer-configuration" aria-labelledby="config-title">
        <h2 id="config-title"><?= th('تنظیمات مؤثر و تاریخچه') ?></h2>
        <p><?= th('هر درخواست وب و هر اجرای CLI تنظیمات ابتدای اجرای خود را حفظ می‌کند. گام بعدی دانلود تنظیمات جدید را می‌خواند.') ?></p>
        <?php if (!$configuration['enabled']): ?><p><?= th('تغییر تنظیمات در پنل از پیکربندی خصوصی غیرفعال است.') ?></p><?php endif; ?>
        <?php if ($configuration['status'] === 'fallback' || $configuration['history_status'] === 'backup'): ?>
            <p><?= th('خواندن نسخهٔ اصلی موفق نبود. تنظیمات پایه برای اجرا و نسخه‌های معتبر پشتیبان برای بازیابی در دسترس‌اند.') ?></p>
        <?php endif; ?>
        <p><?= th('optimizer.revision') ?> · <bdi dir="ltr"><code><?= optimizer_html($configuration['revision']) ?></code></bdi></p>
        <div class="hff-tool-table" tabindex="0" role="region" aria-label="<?= th('تنظیمات مؤثر و تاریخچه') ?>"><table id="effective-config">
            <thead><tr><th scope="col"><?= th('پارامتر') ?></th><th scope="col"><?= th('optimizer.factory') ?></th>
                <th scope="col"><?= th('optimizer.configured') ?></th><th scope="col"><?= th('optimizer.runtime') ?></th>
                <th scope="col"><?= th('مؤثر') ?></th><th scope="col"><?= th('optimizer.manualLocked') ?></th></tr></thead>
            <tbody>
            <?php foreach ($configuration['effective'] as $name => $value): ?>
                <tr data-parameter="<?= escape_html($name) ?>"><th scope="row"><?= optimizer_html($labels[$name] ?? $name) ?></th>
                    <td><bdi><?= optimizer_html($profiles[$configuration['profile']][$name] ?? null) ?></bdi></td>
                    <td><bdi><?= optimizer_html($configuration['configured'][$name] ?? null) ?></bdi></td>
                    <td><bdi><?= optimizer_html($configuration['runtime_values'][$name] ?? null) ?></bdi></td>
                    <td data-effective="<?= escape_html((string)$value) ?>"><bdi><?= optimizer_html($value) ?></bdi></td>
                    <td><?= in_array($name, $configuration['manual_keys'], true) ? th('بله') : '—' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($configuration['enabled']): ?>
        <form method="post" class="optimizer-inline" data-review-configuration>
            <input type="hidden" name="review_required" value="yes">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <input type="hidden" name="generation" value="<?= optimizer_html($configuration['generation']) ?>">
            <input type="hidden" name="proposal" value="<?= optimizer_html($cached['id'] ?? '') ?>">
            <label for="profile"><?= th('پروفایل کارخانه') ?></label>
            <select id="profile" name="profile" dir="ltr">
                <?php foreach (array_keys($profiles) as $profile): ?><option><?= optimizer_html($profile) ?></option><?php endforeach; ?>
            </select>
            <?php foreach (['apply', 'apply_profile', 'default'] as $operation): ?>
                <button type="submit" name="action" value="<?= optimizer_html($operation) ?>" <?= $operation === 'apply' && (!$eligible || empty($recommendation['custom'])) ? 'disabled' : '' ?>><?= optimizer_html($labels[$operation]) ?></button>
            <?php endforeach; ?>
        </form>
        <?php endif; ?>
        <?php if ($configuration['history'] !== []): ?>
            <details><summary><?= th('تاریخچهٔ تغییرات تنظیمات') ?></summary><pre dir="ltr"><?= escape_html(json_encode($configuration['history'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) ?></pre></details>
            <?php if ($configuration['enabled']): ?>
            <form method="post" class="optimizer-inline" data-review-configuration>
            <input type="hidden" name="review_required" value="yes">
                <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
                <input type="hidden" name="generation" value="<?= optimizer_html($configuration['generation']) ?>">
                <label for="version"><?= th('نسخه برای بازگردانی') ?></label>
                <select name="version" id="version" dir="ltr">
                    <?php foreach ($configuration['history'] as $version): ?>
                        <option value="<?= optimizer_html($version['id']) ?>"><?= optimizer_html(gmdate('Y-m-d H:i:s', $version['at']) . ' UTC · ' . $version['reason'] . ' · ' . substr($version['id'], 0, 7)) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" name="action" value="rollback"><?= th('بازگردانی نسخه') ?></button>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="optimizer-card hff-panel hff-tool-panel" id="optimizer-worker" aria-labelledby="monitor-title">
        <h2 id="monitor-title"><?= th('تاریخچهٔ عملکرد و Worker') ?></h2>
        <?php $scheduler = $monitor['scheduler'] ?? []; ?>
        <dl class="hff-tool-metrics">
            <?php foreach (['configured_interval_seconds' => 'host.workerConfigured', 'observed_interval_seconds' => 'host.workerObserved',
                'overlap_count' => 'host.workerOverlap', 'contention_count' => 'host.workerContention',
                'possible_missed_executions' => 'host.workerMisses'] as $key => $label): ?>
                <div><dt><?= th($label) ?></dt><dd><?= optimizer_html($scheduler[$key] ?? null) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <p class="hff-muted"><?= th('host.workerEvidence') ?></p>
        <?php foreach (['scheduler' => t('زمان‌بندی و Cron'), 'post_apply' => t('مقایسهٔ قبل و بعد'), 'sources' => t('نمونه‌ها به تفکیک مبدأ'), 'revisions' => t('خلاصهٔ نسخه‌ها'), 'samples' => t('نمونه‌های ثبت‌شده')] as $key => $label): ?>
            <details><summary><?= optimizer_html($label) ?></summary><pre dir="ltr"><?= escape_html(json_encode($monitor[$key] ?? 'UNKNOWN', JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></pre></details>
        <?php endforeach; ?>
        <form method="post" class="optimizer-inline">
            <input type="hidden" name="csrf" value="<?= escape_html($csrf) ?>">
            <label class="optimizer-confirm hff-check"><input type="checkbox" name="confirmed" value="yes" required> <?= th('پاک‌کردن آمار پایش و آخرین پیشنهاد را تأیید می‌کنم') ?></label>
            <button type="submit" name="action" value="clear_metrics"><?= th('پاک‌کردن آمار پایش') ?></button>
        </form>
    </section>
    <dialog id="optimizer-review" aria-labelledby="optimizer-review-title">
        <h2 id="optimizer-review-title" tabindex="-1" autofocus><?= th('optimizer.reviewTitle') ?></h2>
        <p id="optimizer-review-status" role="status"><?= th('optimizer.reviewValid') ?></p>
        <p class="hff-muted"><?= th('optimizer.changesContext') ?></p>
        <div class="hff-tool-table" tabindex="0" role="region" aria-label="<?= th('optimizer.reviewTitle') ?>">
            <table>
                <thead><tr><th scope="col"><?= th('پارامتر') ?></th><th scope="col"><?= th('مؤثر') ?></th>
                    <th scope="col"><?= th('optimizer.proposed') ?></th><th scope="col"><?= th('optimizer.changed') ?></th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
        <form method="dialog" class="hff-tool-actions">
            <button type="submit"><?= th('tools.close') ?></button>
            <button type="button" class="hff-button hff-primary" id="optimizer-confirm-review"><?= th('optimizer.applyConfirmed') ?></button>
        </form>
    </dialog>
    <?php endif; ?>
</main>
<?php ApplicationShell::end(); ?>
</body>
</html>
