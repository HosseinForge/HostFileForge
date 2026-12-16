<?php
declare(strict_types=1);

final class ApplicationShell
{
    private const NAVIGATION = [
        'shell.workspace' => [
            'overview' => ['dashboard.php', 'shell.overview', 'overview'],
            'files' => ['downloadFileManager/downloadFileManager.php', 'مدیریت فایل', 'folder'],
            'downloads' => ['remote-downloader.php', 'shell.downloads', 'download'],
            'uploads' => ['downloadFileManager/uploads.php', 'مدیریت آپلودها', 'upload'],
            'operations' => ['downloadFileManager/operations.php', 'مرکز عملیات فایل', 'queue'],
            'trash' => ['downloadFileManager/operations.php?tab=trash', 'سطل زباله', 'trash'],
            'library' => ['downloadFileManager/library.php', 'کتابخانهٔ رسانه', 'media'],
        ],
        'shell.hosting' => [
            'optimizer' => ['optimizer.php', 'بهینه‌سازی هوشمند هاست', 'chart'],
            'diagnostics' => ['hosting-diagnostics.php', 'تشخیص هاست', 'shield'],
        ],
    ];

    public static function url(string $page): string
    {
        return escape_html(I18n::basePath() . $page);
    }

    public static function preferencesHead(): void
    {
        ?>
        <script src="<?= self::url('assets/js/preferences.js') ?>" data-install="<?= escape_html(I18n::basePath()) ?>"></script>
        <?php
    }

    public static function head(): void
    {
        ?>
        <link rel="stylesheet" href="<?= self::url('assets/css/design-tokens.css') ?>">
        <link rel="stylesheet" href="<?= self::url('assets/css/components.css') ?>">
        <link rel="stylesheet" href="<?= self::url('assets/css/application-shell.css') ?>">
        <script src="<?= self::url('assets/js/application-shell.js') ?>" defer></script>
        <?php
    }

    public static function start(string $active, ?int $activeJobs = null): void
    {
        ?>
        <a class="hff-skip" href="#hff-main"><?= th('shell.skip') ?></a>
        <div class="hff-shell" id="hff-shell">
            <header class="hff-top">
                <div class="hff-top-context">
                    <button class="hff-button hff-icon-button hff-mobile-menu" type="button" aria-expanded="false"
                        aria-controls="hff-sidebar" aria-label="<?= th('shell.navigation') ?>"><?= self::icon('menu') ?></button>
                    <a class="hff-home" href="<?= self::url('dashboard.php') ?>"><?= self::icon('overview') ?><?= th('shell.overview') ?></a>
                    <?php if ($active !== 'overview'): ?>
                        <span class="hff-section" aria-hidden="true"><?= self::icon('chevron') ?><?= th(self::activeTitle($active)) ?></span>
                    <?php endif; ?>
                </div>
                <div class="hff-top-tools">
                    <a class="hff-button hff-operation-link" href="<?= self::url('dashboard.php#activity') ?>">
                        <?= self::icon('queue') ?><span><?= th('shell.operation_status') ?></span>
                        <?php if ($activeJobs !== null): ?><strong><?= escape_html(I18n::number($activeJobs)) ?></strong><?php endif; ?>
                    </a>
                    <?php self::preferences(); ?>
                    <form class="hff-logout" method="post" action="<?= self::url('logout.php') ?>">
                        <input type="hidden" name="csrf" value="<?= escape_html(csrf_token()) ?>">
                        <button class="hff-button hff-icon-button" type="submit"
                            aria-label="<?= th('خروج') ?>" title="<?= th('خروج') ?>"><?= self::icon('exit') ?></button>
                    </form>
                </div>
            </header>
            <div class="hff-rail" id="hff-sidebar">
                <?php SiteBranding::header('dashboard.php'); ?>
                <nav aria-label="<?= th('shell.navigation') ?>" id="hff-navigation">
                    <?php foreach (self::NAVIGATION as $group => $items): ?>
                        <div class="hff-nav-group">
                            <p><?= th($group) ?></p>
                            <?php foreach ($items as $key => [$route, $title, $icon]): ?>
                                <a class="hff-nav-link" data-shell-route="<?= $key ?>" href="<?= self::url($route) ?>"
                                    title="<?= th($title) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>>
                                    <?= self::icon($icon) ?><span><?= th($title) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </nav>
                <button class="hff-button hff-rail-toggle" type="button" aria-controls="hff-navigation"
                    aria-expanded="true" aria-label="<?= th('shell.sidebar_size') ?>">
                    <?= self::icon('sidebar') ?><span><?= th('shell.sidebar_size') ?></span>
                </button>
            </div>
            <div class="hff-content<?= $active === 'overview' ? '' : ' hff-legacy' ?>" id="hff-main" tabindex="-1">
        <?php
    }

    public static function end(): void
    {
        echo '</div><div class="hff-footer">';
        SiteBranding::footer();
        echo '</div></div>';
    }

    public static function preferences(bool $density = true): void
    {
        ?>
        <details class="hff-preferences">
            <summary class="hff-button"><?= self::icon('settings') ?><span><?= th('shell.preferences') ?></span></summary>
            <div class="hff-preferences-panel">
                <label class="hff-field" data-hff-enhanced hidden>
                    <span><?= th('shell.theme') ?></span>
                    <select class="hff-control" data-hff-preference="theme">
                        <option value="system"><?= th('shell.system') ?></option>
                        <option value="light"><?= th('shell.light') ?></option>
                        <option value="dark"><?= th('shell.dark') ?></option>
                    </select>
                </label>
                <?php if ($density): ?>
                    <label class="hff-field" data-hff-enhanced hidden>
                        <span><?= th('shell.density') ?></span>
                        <select class="hff-control" data-hff-preference="density">
                            <option value="comfortable"><?= th('shell.comfortable') ?></option>
                            <option value="compact"><?= th('shell.compact') ?></option>
                        </select>
                    </label>
                <?php endif; ?>
                <div class="hff-language">
                    <span><?= th('shell.language') ?></span>
                    <?php I18n::selector(); ?>
                </div>
            </div>
        </details>
        <?php
    }

    private static function activeTitle(string $active): string
    {
        foreach (self::NAVIGATION as $items) {
            if (isset($items[$active])) {
                return $items[$active][1];
            }
        }
        return 'shell.overview';
    }

    public static function icon(string $name): string
    {
        // The small line icons are drawn for this console.
        $paths = [
            'overview' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            'folder' => '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
            'file' => '<path d="M6 3h8l4 4v14H6Z M14 3v5h4M9 12h6m-6 4h6"/>',
            'plus' => '<path d="M12 5v14M5 12h14"/>',
            'refresh' => '<path d="M20 5v5h-5m5 0a8 8 0 1 0 .1 5"/>',
            'dots' => '<circle cx="5" cy="12" r=".8"/><circle cx="12" cy="12" r=".8"/><circle cx="19" cy="12" r=".8"/>',
            'download' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/>',
            'upload' => '<path d="M12 16V4m-5 5 5-5 5 5M4 16v4h16v-4"/>',
            'queue' => '<path d="M9 6h12M9 12h12M9 18h12M3 6h1m-1 6h1m-1 6h1"/>',
            'trash' => '<path d="M4 6h16M9 6V3h6v3m3 0-1 15H7L6 6m4 4v7m4-7v7"/>',
            'media' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m10 9 5 3-5 3Z"/>',
            'chart' => '<path d="M4 3v17h16m-12-5 4-5 3 2 5-7"/>',
            'shield' => '<path d="m12 3 8 3v5c0 5-3 8-8 10-5-2-8-5-8-10V6zm-4 9 3 3 5-6"/>',
            'settings' => '<path d="M4 6h16M4 12h16M4 18h16M8 3v6m8 0v6m-6 0v6"/>',
            'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
            'chevron' => '<path d="m9 6 6 6-6 6"/>',
            'sidebar' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
            'exit' => '<path d="M11 4H4v16h7m3-12 4 4-4 4m-5-4h11"/>',
            'eye' => '<path d="M2 12s4-6 10-6 10 6 10 6-4 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.5"/>',
        ];
        return '<svg class="hff-icon' . (in_array($name, ['chevron', 'exit'], true) ? ' hff-directional' : '')
            . '" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65"'
            . ' stroke-linecap="round" stroke-linejoin="round">' . ($paths[$name] ?? '') . '</svg>';
    }
}
