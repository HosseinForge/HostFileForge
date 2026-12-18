<?php
declare(strict_types=1);

final class StorageInitializer
{
    public const PRIVATE_POLICY = "Require all denied\n";

    // The managed policy installed by prior releases. Leave existing policy files untouched on upgrade.
    private const LEGACY_DOWNLOAD_POLICY = <<<'APACHE'
Options -Indexes -ExecCGI -MultiViews
AcceptPathInfo Off
SetHandler default-handler

<FilesMatch "(?i)(^\.|\.(?:part|php[0-9]*|pht(?:ml)?|phar|cgi|fcgi|shtml|inc|asp[x]?|jsp|pl|py|rb)(?:\.|$))">
    Require all denied
</FilesMatch>
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
</IfModule>
APACHE;

    private const PREVIOUS_DOWNLOAD_POLICY = <<<'APACHE'
Options -Indexes -ExecCGI -MultiViews
AcceptPathInfo Off
SetHandler default-handler

<FilesMatch "(?i)(^\.|\.(?:part|php[0-9]*|pht(?:ml)?|phar|cgi|fcgi|shtml|inc|asp[x]?|jsp|pl|py|rb|html?|xhtml|svgz?|[cm]?js|wasm|xslt?|hta|exe|dll|bat|cmd|ps1|sh|com|msi|vbs)(?:\.|$))">
    Require all denied
</FilesMatch>
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
</IfModule>
APACHE;

    private const PATHS = ['state' => 'state_dir', 'download' => 'download_dir', 'legacy' => 'legacy_meta_dir'];

    public static function ensure(): void
    {
        foreach (array_keys(self::PATHS) as $role) {
            self::ensureRole($role);
        }
    }

    public static function ensureRole(string $role): ?string
    {
        $path = self::configuredPath($role);
        if ($path === null) {
            return null;
        }
        $public = null;
        foreach (array_keys(self::PATHS) as $other) {
            try {
                $candidate = self::configuredPath($other);
            } catch (JobError $error) {
                continue; // An unrelated invalid path must not prevent login or diagnostics.
            }
            if ($other === 'download') {
                $public = $candidate;
            }
            if ($other !== $role && $candidate !== null
                && (self::contains($path, $candidate) || self::contains($candidate, $path))) {
                throw new JobError('storage_path', 'پوشه‌های دانلود، وضعیت و متادیتای قدیمی باید از هم جدا باشند.', 503);
            }
        }
        if ($role === 'download' && !is_bool(FILMBAZ['download_rules_external'])) {
            throw self::failure('storage_policy');
        }
        self::prepare($path, $role === 'download' ? 0755 : 0700, $public);
        $policy = $path . '/.htaccess';
        if ($role === 'download' && FILMBAZ['download_rules_external']) {
            self::policyEntry($policy);
            return $path;
        }
        $contents = $role === 'download' ? self::downloadPolicy() : self::PRIVATE_POLICY;
        $mode = $role === 'download' ? 0644 : 0600;
        self::ensurePolicy($path, $contents, $mode, $role === 'download');
        return $path;
    }

    public static function configuredPath(string $role): ?string
    {
        $value = FILMBAZ[self::PATHS[$role]];
        if ($role === 'legacy' && ($value === null || $value === '')) {
            return null;
        }
        if (!is_string($value)) {
            throw self::failure('storage_path');
        }
        $path = self::normalize($value);
        $app = str_replace('\\', '/', dirname(__DIR__));
        if (self::contains($path, $app)) {
            throw self::failure('storage_path');
        }
        foreach (['lib', 'ops', 'templates', 'assets', 'tests', 'downloadFileManager'] as $directory) {
            if (self::contains($app . '/' . $directory, $path)) {
                throw self::failure('storage_path');
            }
        }
        return $path;
    }

    /** @param array<string, mixed> $config */
    public static function optimizerPath(array $config): string
    {
        return self::privateApplicationPath($config, 'optimizer');
    }

    /** @param array<string, mixed> $config */
    public static function privateApplicationPath(array $config, string $child): string
    {
        if (!in_array($child, ['optimizer', 'file-manager', 'uploads', 'upload-stage'], true)) {
            throw self::failure('storage_path');
        }
        $state = $config['state_dir'] ?? null;
        if (!is_string($state)) {
            throw self::failure('storage_path');
        }
        $state = self::normalize($state);
        $boundaries = [str_replace('\\', '/', dirname(__DIR__))];
        foreach ([$config['optimizer_document_root'] ?? '', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $boundary) {
            if ($boundary === '') {
                continue;
            }
            if (!is_string($boundary)) {
                throw self::failure('storage_path');
            }
            $boundaries[] = self::normalize($boundary);
            $real = realpath($boundary);
            if ($real !== false) {
                $boundaries[] = self::normalize($real);
            }
        }
        foreach ($boundaries as $boundary) {
            if (self::contains($boundary, $state) || self::contains($state, $boundary)) {
                throw new JobError($child === 'optimizer' ? 'optimizer_private' : 'private_storage',
                    'پوشهٔ خصوصی وضعیت باید خارج از ریشهٔ وب باشد.', 503);
            }
        }
        foreach (['download_dir', 'legacy_meta_dir'] as $key) {
            $other = $config[$key] ?? null;
            if (is_string($other) && $other !== '') {
                $other = self::normalize($other);
                if (self::contains($state, $other) || self::contains($other, $state)) {
                    throw self::failure('storage_path');
                }
            }
        }
        return $state . '/' . $child;
    }

    public static function inspectDirectory(string $value): void
    {
        $path = self::normalize($value);
        $root = PHP_OS_FAMILY === 'Windows' ? substr($path, 0, 3) : '/';
        $current = self::accessibleRoot($root, $path);
        $components = $path === $current ? [] : explode('/', substr($path, strlen(rtrim($current, '/')) + 1));
        foreach ($components as $component) {
            $current = rtrim($current, '/') . '/' . $component;
            self::directory($current);
        }
    }

    public static function prepare(string $value, int $mode, ?string $public = null): void
    {
        $path = self::normalize($value);
        $root = PHP_OS_FAMILY === 'Windows' ? substr($path, 0, 3) : '/';
        $start = self::accessibleRoot($root, $path);
        $current = $start;
        $components = $path === $start ? [] : explode('/', substr($path, strlen(rtrim($start, '/')) + 1));
        foreach ($components as $component) {
            $next = rtrim($current, '/') . '/' . $component;
            clearstatcache(true, $next);
            if (@lstat($next) === false && !is_link($next)) {
                // Create below an existing account/volume branch, never a new top-level system directory.
                if ($current === $root) {
                    throw self::failure('storage_path');
                }
                $parent = self::directory($current);
                $permissions = $public !== null && self::contains($next, $public) ? 0755 : $mode;
                $warning = '';
                $created = self::capture(static fn() => mkdir($next, $permissions), $warning);
                clearstatcache(true, $next);
                if (!$created && @lstat($next) === false && !is_link($next)) {
                    throw self::fromWarning($warning, 'storage_create');
                }
                self::confirmDirectory($current, $parent);
            }
            self::directory($next);
            $current = $next;
        }
        $leaf = self::directory($path);
        if (PHP_OS_FAMILY !== 'Windows' && ($leaf['mode'] & 0022) !== 0) {
            throw self::failure('storage_permissions_unsafe');
        }
        if (!is_readable($path) || !is_writable($path) || (PHP_OS_FAMILY !== 'Windows' && !is_executable($path))) {
            throw self::failure('storage_permission');
        }
    }

    private static function normalize(string $value): string
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $path = rtrim($windows ? str_replace('\\', '/', $value) : $value, '/');
        $prefix = $windows ? '~\A[A-Za-z]:/~' : '~\A/(?!/)~';
        if (strlen($path) > 4000 || !preg_match($prefix, $path) || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)) {
            throw self::failure('storage_path');
        }
        $parts = explode('/', substr($path, $windows ? 3 : 1));
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..'
                || ($windows && (preg_match('/[:<>"|?*]|[ .]\z/', $part)
                    || preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:[ .]|$)/iu', $part)))) {
                throw self::failure('storage_path');
            }
        }
        if (count($parts) < 2 || in_array(strtolower($parts[0]), $windows
            ? ['windows', 'program files', 'program files (x86)', 'system volume information', '$recycle.bin']
            : ['etc', 'proc', 'sys', 'dev', 'usr', 'bin', 'sbin', 'lib', 'lib64', 'boot', 'run', 'root'], true)) {
            throw self::failure('storage_path');
        }
        if (!$windows && preg_match('~\A/var/(?:run|lock|log|spool)(?:/|\z)~', $path)) {
            throw self::failure('storage_path');
        }
        return $path;
    }

    private static function accessibleRoot(string $root, string $path): string
    {
        $restriction = (string)ini_get('open_basedir');
        if ($restriction === '') {
            return $root;
        }
        $start = null;
        foreach (explode(PATH_SEPARATOR, $restriction) as $base) {
            if ($base === '') {
                continue;
            }
            $base = str_replace('\\', '/', $base);
            if (!preg_match('~\A(?:[A-Za-z]:)?/~', $base)) {
                $base = rtrim(str_replace('\\', '/', (string)getcwd()), '/') . '/' . $base;
            }
            $base = rtrim(preg_replace('~/\.(?=/|\z)~', '', $base) ?? $base, '/') ?: '/';
            if (PHP_OS_FAMILY === 'Windows' && preg_match('/\A[A-Za-z]:\z/', $base)) {
                $base .= '/';
            }
            if (self::contains($base, $path) && ($start === null || strlen($base) < strlen($start))) {
                $start = $base;
            }
        }
        if ($start === null) {
            throw self::failure('storage_open_basedir');
        }
        self::directory($start); // realpath also checks the inaccessible ancestor chain of the allowed root.
        return $start;
    }

    private static function directory(string $path): array
    {
        clearstatcache(true, $path);
        $warning = '';
        $stat = self::capture(static fn() => lstat($path), $warning);
        if (is_link($path) || ($stat !== false && ($stat['mode'] & 0170000) === 0120000)) {
            throw self::failure('storage_symlink');
        }
        if ($stat === false) {
            throw self::fromWarning($warning, 'storage_create');
        }
        $resolved = @realpath($path);
        if ($resolved === false) {
            throw self::failure('storage_permission');
        }
        if (!self::samePath(str_replace('\\', '/', $resolved), $path)) {
            throw self::failure('storage_symlink');
        }
        if (($stat['mode'] & 0170000) !== 0040000) {
            throw self::failure('storage_not_directory');
        }
        // Sticky shared roots such as /tmp prevent other users from replacing owned entries.
        if (PHP_OS_FAMILY !== 'Windows' && ($stat['mode'] & 0022) !== 0 && ($stat['mode'] & 01000) === 0) {
            throw self::failure('storage_permissions_unsafe');
        }
        return $stat;
    }

    private static function confirmDirectory(string $path, array $original): void
    {
        $current = self::directory($path);
        if ($current['dev'] !== $original['dev'] || $current['ino'] !== $original['ino']) {
            throw self::failure('storage_path_changed');
        }
    }

    private static function downloadPolicy(): string
    {
        $template = @file_get_contents(dirname(__DIR__) . '/ops/download.htaccess', false, null, 0, 16385);
        if ($template === false || $template === '' || strlen($template) > 16384) {
            throw self::failure('storage_policy');
        }
        return $template;
    }

    private static function policyEntry(string $path): array|false
    {
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if (is_link($path)) {
            throw self::failure('storage_symlink');
        }
        if ($entry !== false && (($entry['mode'] & 0170000) !== 0100000
            || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0022) !== 0))) {
            throw self::failure('storage_policy_conflict');
        }
        return $entry;
    }

    private static function ensurePolicy(string $root, string $contents, int $mode, bool $download): void
    {
        $path = $root . '/.htaccess';
        $parent = self::directory($root);
        if (self::policyEntry($path) === false) {
            $tmp = $root . '/.filmbaz-policy-' . bin2hex(random_bytes(16)) . '.part';
            $warning = '';
            $handle = self::capture(static fn() => fopen($tmp, 'xb'), $warning);
            if ($handle === false) {
                throw self::fromWarning($warning, 'storage_policy');
            }
            $owned = fstat($handle);
            try {
                if (PHP_OS_FAMILY !== 'Windows' && !@chmod($tmp, $mode)) {
                    throw self::failure('storage_permission');
                }
                $synced = self::capture(static fn() => fwrite($handle, $contents) === strlen($contents)
                    && fflush($handle) && fsync($handle), $warning);
                if (!$synced) {
                    throw self::fromWarning($warning, 'storage_policy');
                }
                self::confirmDirectory($root, $parent);
                $tempEntry = self::policyEntry($tmp);
                if ($tempEntry === false || $owned === false || $tempEntry['dev'] !== $owned['dev'] || $tempEntry['ino'] !== $owned['ino']) {
                    throw self::failure('storage_path_changed');
                }
                $published = function_exists('link') && self::capture(static fn() => link($tmp, $path), $warning);
                if (!$published && self::policyEntry($path) === false) {
                    throw self::fromWarning($warning, 'storage_policy_atomic');
                }
            } finally {
                fclose($handle);
                self::confirmDirectory($root, $parent);
                $current = self::policyEntry($tmp);
                if ($current !== false && $owned !== false && $current['dev'] === $owned['dev'] && $current['ino'] === $owned['ino']) {
                    @unlink($tmp);
                }
                ProgressManager::syncDirectory($root);
            }
        }
        self::confirmDirectory($root, $parent);
        $entry = self::policyEntry($path);
        $installed = false;
        $reader = $entry === false ? false : @fopen($path, 'rb');
        if ($reader !== false) {
            try {
                $opened = fstat($reader);
                $named = self::policyEntry($path);
                if ($opened !== false && $named !== false && $opened['size'] <= 16384
                    && $opened['ino'] === $named['ino'] && $opened['dev'] === $named['dev']) {
                    $installed = stream_get_contents($reader, 16385);
                }
            } finally {
                fclose($reader);
            }
        }
        if ($installed === false || (!self::policyMatches($installed, $contents)
                && !($download && self::legacyDownloadPolicyMatches($installed)))) {
            throw self::failure('storage_policy_conflict');
        }
    }

    public static function legacyDownloadPolicyMatches(string $actual): bool
    {
        return self::policyMatches($actual, self::PREVIOUS_DOWNLOAD_POLICY)
            || self::policyMatches($actual, self::LEGACY_DOWNLOAD_POLICY);
    }

    public static function policyMatches(string $actual, string $expected): bool
    {
        $actual = str_replace("\r\n", "\n", $actual);
        if (strlen($actual) > 16384 || preg_match('/[\x00-\x08\x0b-\x1f\x7f]|\\\\[ \t]*(?:\n|\z)/', $actual)) {
            return false;
        }
        $rules = static fn(string $text): array => array_values(array_filter(
            array_map(static fn(string $line): string => trim($line, " \t\r"), explode("\n", $text)),
            static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#')
        ));
        return $rules($actual) === $rules($expected);
    }

    private static function capture(callable $operation, string &$warning): mixed
    {
        $warning = '';
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        }, E_WARNING);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function fromWarning(string $warning, string $fallback): JobError
    {
        $warning = strtolower($warning);
        $reason = match (true) {
            str_contains($warning, 'open_basedir') => 'storage_open_basedir',
            str_contains($warning, 'quota') => 'storage_quota',
            str_contains($warning, 'no space'), str_contains($warning, 'not enough space'), str_contains($warning, 'disk full') => 'storage_disk_full',
            str_contains($warning, 'read-only'), str_contains($warning, 'write protected') => 'storage_read_only',
            str_contains($warning, 'not a directory') => 'storage_not_directory',
            str_contains($warning, 'permission denied'), str_contains($warning, 'access is denied'),
            str_contains($warning, 'operation not permitted') => 'storage_permission',
            default => $fallback,
        };
        return self::failure($reason);
    }

    private static function failure(string $reason): JobError
    {
        $message = match ($reason) {
            'storage_path' => 'مسیر تنظیم‌شده برای ذخیره‌سازی معتبر یا مجاز نیست.',
            'storage_symlink' => 'مسیر ذخیره‌سازی یا فایل سیاست به پیوند نمادین هدایت می‌شود.',
            'storage_path_changed' => 'مسیر ذخیره‌سازی هنگام آماده‌سازی تغییر کرد. دوباره تلاش کنید.',
            'storage_not_directory' => 'یکی از اجزای مسیر ذخیره‌سازی پوشه نیست.',
            'storage_open_basedir' => 'محدودیت open_basedir اجازه دسترسی به مسیر ذخیره‌سازی را نمی‌دهد.',
            'storage_permission' => 'PHP مجوز لازم برای خواندن، نوشتن یا ایجاد مسیر ذخیره‌سازی ندارد.',
            'storage_permissions_unsafe' => 'یکی از پوشه‌های مسیر برای کاربران دیگر قابل نوشتن است. مجوز آن را در هاست بررسی کنید.',
            'storage_disk_full' => 'فضای دیسک برای آماده‌سازی ذخیره‌سازی کافی نیست.',
            'storage_quota' => 'سهمیه حساب برای آماده‌سازی ذخیره‌سازی کافی نیست.',
            'storage_read_only' => 'فایل‌سیستم ذخیره‌سازی فقط‌خواندنی است.',
            'storage_policy_conflict' => 'فایل سیاست موجود با حفاظت لازم سازگار نیست. قواعد را طبق راهنمای نصب بررسی کنید.',
            'storage_policy_atomic' => 'ایجاد اتمیک فایل سیاست به Hard Link یا نصب قبلی سیاست معتبر نیاز دارد.',
            'storage_policy' => 'خواندن یا نوشتن فایل سیاست ذخیره‌سازی ممکن نیست.',
            default => 'ایجاد پوشه ذخیره‌سازی ناموفق بود. مسیر و مجوز هاست را بررسی کنید.',
        };
        return new JobError($reason, $message, 503);
    }

    private static function samePath(string $a, string $b): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    private static function contains(string $parent, string $child): bool
    {
        $prefix = rtrim($parent, '/') . '/';
        return self::samePath($parent, $child) || self::samePath($prefix, substr($child, 0, strlen($prefix)));
    }
}
