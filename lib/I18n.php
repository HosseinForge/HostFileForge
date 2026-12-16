<?php
declare(strict_types=1);

final class I18n
{
    private const DEFAULT = 'en';
    private const LANGUAGES = ['en' => ['English', 'ltr'], 'fa' => ['فارسی', 'rtl']];
    private const ROOT_PAGES = ['login.php', 'dashboard.php', 'remote-downloader.php', 'hosting-diagnostics.php', 'optimizer.php'];
    private const MANAGER_PAGES = ['downloadFileManager.php', 'operations.php', 'uploads.php', 'library.php'];

    public static function valid(string $locale): bool
    {
        return isset(self::LANGUAGES[$locale]);
    }

    public static function locale(): string
    {
        $cookie = PHP_SAPI === 'cli' ? null : ($_COOKIE[self::cookieName()] ?? null);
        return is_string($cookie) && self::valid($cookie) ? $cookie : self::DEFAULT;
    }

    public static function direction(): string
    {
        return self::LANGUAGES[self::locale()][1];
    }

    public static function catalog(string $locale): array
    {
        static $catalogs = [];
        return $catalogs[$locale] ??= match ($locale) {
            'fa' => require dirname(__DIR__) . '/locales/fa.php',
            default => require dirname(__DIR__) . '/locales/en.php',
        };
    }

    public static function translate(string $key, array $parameters = [], ?string $locale = null): string
    {
        $catalog = self::catalog($locale ?? self::locale());
        $text = $catalog[$key] ?? self::catalog(self::DEFAULT)[$key] ?? $key;
        $values = [];
        foreach ($parameters as $name => $value) {
            $values['{' . $name . '}'] = (string)$value;
        }
        return strtr($text, $values);
    }

    public static function number(int|float $value, int $decimals = 0): string
    {
        $persian = self::locale() === 'fa';
        $formatted = number_format($value, $decimals, $persian ? '٫' : '.', $persian ? '٬' : ',');
        return $persian ? strtr($formatted, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
            '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']) : $formatted;
    }

    public static function dateTime(int $timestamp): string
    {
        return self::locale() === 'fa' ? gmdate('Y/m/d H:i:s', $timestamp) : gmdate('Y-m-d H:i:s', $timestamp);
    }

    public static function analysis(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::analysis(...), $value);
        }
        return is_string($value) ? self::translate($value) : $value;
    }

    public static function message(string $value): string
    {
        if (preg_match('/\Aمبدأ پاسخ HTTP ([0-9]{3}) داد\.\z/uD', $value, $match)) {
            return self::translate('download.origin_status', ['status' => $match[1]]);
        }
        return self::translate($value);
    }

    public static function response(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = self::response($value);
            } elseif (is_string($value) && in_array($key, ['msg', 'message'], true)) {
                $payload[$key] = self::message($value);
            }
        }
        return $payload;
    }

    private static function scriptName(): string
    {
        $name = $_SERVER['SCRIPT_NAME'] ?? '';
        return preg_match('#\A/[A-Za-z0-9._~%/-]+\z#D', $name) && !str_contains($name, '//') ? $name : '';
    }

    public static function basePath(): string
    {
        $script = self::scriptName();
        $base = dirname($script);
        if (str_ends_with($base, '/downloadFileManager')) {
            $base = dirname($base);
        }
        return $base === '.' || $base === '/' || $base === '\\' ? '/' : rtrim($base, '/') . '/';
    }

    private static function cookieName(): string
    {
        $base = self::basePath();
        return 'filmbaz_locale' . ($base === '/' ? '' : '_' . substr(hash('sha256', $base), 0, 12));
    }

    public static function setPreference(string $locale): bool
    {
        return self::valid($locale) && setcookie(self::cookieName(), $locale, [
            'expires' => time() + 365 * 86400,
            'path' => self::basePath(),
            'secure' => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function returnLocation(string $page, string $query = ''): string
    {
        $allowed = in_array($page, self::ROOT_PAGES, true)
            || (str_starts_with($page, 'downloadFileManager/')
                && in_array(substr($page, strlen('downloadFileManager/')), self::MANAGER_PAGES, true));
        if (!$allowed) {
            $page = 'login.php';
        }
        // The query is already URL-encoded by the server-generated form.
        $validQuery = strlen($query) <= 1500 && preg_match('~\A[A-Za-z0-9%._=&+\x2D]*\z~D', $query);
        return self::basePath() . $page . ($allowed && $validQuery && $query !== '' ? '?' . $query : '');
    }

    public static function selector(): void
    {
        $base = self::basePath();
        $page = substr(self::scriptName(), strlen($base));
        $query = http_build_query($_GET, '', '&', PHP_QUERY_RFC3986);
        ?>
        <form class="locale-selector" method="post" action="<?= escape_html($base . 'locale.php') ?>"
            aria-label="<?= th('locale.selector') ?>">
            <input type="hidden" name="csrf" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="page" value="<?= escape_html($page) ?>">
            <input type="hidden" name="query" value="<?= escape_html($query) ?>">
            <?php foreach (self::LANGUAGES as $code => [$name, $direction]): ?>
                <button type="submit" name="locale" value="<?= $code ?>" lang="<?= $code ?>" dir="<?= $direction ?>"
                    aria-pressed="<?= self::locale() === $code ? 'true' : 'false' ?>"><?= escape_html($name) ?></button>
            <?php endforeach; ?>
        </form>
        <?php
    }

    public static function assets(): void
    {
        $base = escape_html(self::basePath());
        SiteBranding::head();
        $keys = require dirname(__DIR__) . '/locales/javascript.php';
        $catalog = array_intersect_key(self::catalog(self::locale()) + self::catalog(self::DEFAULT), array_fill_keys($keys, true));
        $json = json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
            | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        echo '<link rel="stylesheet" href="' . $base . 'assets/css/i18n.css">' . "\n";
        echo '<script id="filmbaz-translations" type="application/json">' . $json . '</script>' . "\n";
        echo '<script src="' . $base . 'assets/js/i18n.js"></script>' . "\n";
    }
}

function t(string $key, array $parameters = []): string
{
    return I18n::translate($key, $parameters);
}

function th(string $key, array $parameters = []): string
{
    return escape_html(t($key, $parameters));
}
