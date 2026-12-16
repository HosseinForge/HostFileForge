<?php
declare(strict_types=1);

final class SiteBranding
{
    public const LOGO = 'assets/brand/hostfileforge.svg';
    public const ICON = 'assets/brand/favicon.svg';

    /** @return array{name: string, url: ?string, logo: ?string, favicon: ?string} */
    public static function resolve(array $configuration): array
    {
        $name = $configuration['site_name'] ?? null;
        if (!is_string($name) || strlen($name) > 480 || !preg_match('//u', $name)
            || preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name)) {
            $name = '';
        }
        $name = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $name) ?? '';
        $name = preg_match('/\A.{1,120}\z/uD', $name) ? $name : ProjectIdentity::name();
        return [
            'name' => $name,
            'url' => self::https($configuration['site_url'] ?? null),
            'logo' => self::image($configuration['site_logo_url'] ?? null),
            'favicon' => self::image($configuration['site_favicon_url'] ?? null),
        ];
    }

    private static function https(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 1024
            || !preg_match('#\Ahttps://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?(?:/[A-Za-z0-9._~/-]*)?\z#iD', $value)
            || str_contains($value, '\\')) {
            return null;
        }
        $path = parse_url($value, PHP_URL_PATH);
        return is_string($path) && !self::safePath($path) ? null : $value;
    }

    private static function safePath(string $path): bool
    {
        return !str_contains($path, '//') && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path);
    }

    private static function image(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 1024 || !preg_match('/\.(?:png|jpe?g|webp|gif|ico)\z/iD', $value)) {
            return null;
        }
        $https = self::https($value);
        if ($https !== null) {
            return $https;
        }
        if (!preg_match('~\Aassets/site-branding/(?:[A-Za-z0-9][A-Za-z0-9_-]*/)*[A-Za-z0-9][A-Za-z0-9_-]*\.[A-Za-z]+\z~D', $value)
            || !self::safePath($value)) {
            return null;
        }
        $app = dirname(__DIR__);
        $path = $app . '/' . $value;
        $actual = realpath($path);
        if ($actual === false || str_replace('\\', '/', $actual) !== str_replace('\\', '/', $path)
            || !is_file($actual) || !is_readable($actual)) {
            return null;
        }
        $size = filesize($actual);
        $info = $size !== false && $size <= 2 * 1024 * 1024 ? @getimagesize($actual) : false;
        $expected = match (strtolower(pathinfo($value, PATHINFO_EXTENSION))) {
            'png' => IMAGETYPE_PNG, 'jpg', 'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP,
            'gif' => IMAGETYPE_GIF, 'ico' => IMAGETYPE_ICO,
            default => 0,
        };
        return $info !== false && $info[2] === $expected ? $value : null;
    }

    private static function get(): array
    {
        static $branding = null;
        return $branding ??= self::resolve(FILMBAZ);
    }

    private static function asset(string $path): string
    {
        return str_starts_with($path, 'https://') ? $path : I18n::basePath() . $path;
    }

    public static function title(string $section): string
    {
        return escape_html(self::get()['name'] . ' — ' . $section);
    }

    public static function imagePolicy(): string
    {
        $branding = self::get();
        $origins = [];
        foreach ([$branding['logo'], $branding['favicon']] as $url) {
            if ($url !== null && str_starts_with($url, 'https://')) {
                $origins[] = 'https://' . strtolower((string)parse_url($url, PHP_URL_HOST));
            }
        }
        return "img-src 'self'" . ($origins === [] ? '' : ' ' . implode(' ', array_unique($origins)));
    }

    public static function head(): void
    {
        $favicon = self::get()['favicon'];
        $default = escape_html(self::asset(self::ICON));
        $custom = $favicon === null ? '' : ' data-icon="' . escape_html(self::asset($favicon)) . '"';
        echo '<link id="site-icon" rel="icon" href="' . $default . '"' . $custom . '>';
        echo '<script src="' . escape_html(self::asset('assets/js/site-branding.js')) . '" defer></script>';
    }

    public static function header(?string $fallbackPage = null): void
    {
        $branding = self::get();
        $default = escape_html(self::asset(self::LOGO));
        $logo = $branding['logo'] === null ? $default : escape_html(self::asset($branding['logo']));
        $label = '<img alt="" width="32" height="32" referrerpolicy="no-referrer" src="' . $logo
            . '" data-default-logo="' . $default . '"><bdi>' . escape_html($branding['name']) . '</bdi>';
        echo '<div class="site-brand">';
        $url = $branding['url'] ?? ($fallbackPage === null ? null : I18n::basePath() . $fallbackPage);
        echo $url === null ? $label : '<a href="' . escape_html($url) . '" rel="noreferrer">' . $label . '</a>';
        echo '</div>';
    }

    public static function footer(): void
    {
        $project = ProjectIdentity::metadata();
        echo '<footer class="project-credit">' . th('branding.powered_by', ['project' => $project['name']])
            . ' <bdi>' . escape_html($project['version']) . '</bdi></footer>';
    }
}
