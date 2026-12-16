<?php
declare(strict_types=1);

final class OptimizerStore
{
    private const ROLES = ['benchmarks', 'metrics', 'reports', 'recommendations', 'config-history', 'temp'];
    private static ?string $root = null;
    /** @var array<string, true> */
    private static array $ready = [];
    private static ?string $sourceKey = null;

    /** @param list<string> $roles */
    public static function root(array $roles = self::ROLES): string
    {
        if (self::$root === null) {
            $root = StorageInitializer::optimizerPath(FILMBAZ);
            StorageInitializer::ensureRole('state');
            StorageInitializer::prepare($root, 0700);
            self::requirePrivateDirectory($root);
            self::$root = $root;
        }
        foreach ($roles as $role) {
            if (!in_array($role, self::ROLES, true)) {
                throw self::storageError();
            }
            if (!isset(self::$ready[$role])) {
                $directory = self::$root . '/' . $role;
                StorageInitializer::prepare($directory, 0700);
                self::requirePrivateDirectory($directory);
                self::$ready[$role] = true;
            }
        }
        return self::$root;
    }

    /** @param array<string, mixed>|null $config @return array<string|int, mixed>|null */
    public static function read(string $path, int $limit = 1048576, ?array $config = null): ?array
    {
        $limit = min($limit, 1048576);
        $data = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            clearstatcache(true, $path);
            $entry = @lstat($path);
            if ($entry === false && !is_link($path)) {
                return null;
            }
            self::assertPath($path, $config);
            if ($entry === false || $entry['size'] > $limit) {
                throw self::storageError();
            }
            $file = @fopen($path, 'rb');
            if ($file === false) {
                continue;
            }
            try {
                $actual = fstat($file);
                if ($actual === false || $actual['dev'] !== $entry['dev'] || $actual['ino'] !== $entry['ino']) {
                    continue;
                }
                $data = stream_get_contents($file, $limit + 1);
                break;
            } finally {
                fclose($file);
            }
        }
        try {
            $value = is_string($data) && strlen($data) <= $limit ? json_decode($data, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $error) {
            $value = null;
        }
        if (!is_array($value)) {
            throw self::storageError();
        }
        return $value;
    }

    /** @param array<string|int, mixed> $data */
    public static function write(string $path, array $data): void
    {
        self::assertPath($path);
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 1048576) {
            throw self::storageError();
        }
        // Every named target is protected by its owning subsystem lock.
        // Reap only stale files from this target's exclusive atomic-write namespace.
        $prefix = 'tmp-opt-' . substr(hash('sha256', basename($path)), 0, 16) . '-';
        foreach (new FilesystemIterator(dirname($path), FilesystemIterator::SKIP_DOTS) as $entry) {
            if (preg_match('/\A' . $prefix . '[a-f0-9]{32}\z/D', $entry->getFilename()) === 1
                && !$entry->isLink() && $entry->isFile() && $entry->getMTime() < time() - 86400) {
                @unlink($entry->getPathname());
            }
        }
        ProgressManager::atomicWrite($path, $json, $prefix);
    }

    public static function sourceId(string $url, ?string $root = null): ?string
    {
        try {
            $parts = parse_url($url);
            $scheme = strtolower($parts['scheme'] ?? '');
            $host = strtolower($parts['host'] ?? '');
            if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
                return null;
            }
            if (self::$sourceKey === null) {
                $root ??= self::root(['metrics']);
                $path = $root . '/metrics/source-key.json';
                $key = self::read($path, 256);
                if ($key === null) {
                    $lock = LockManager::acquire('optimizer-source-key');
                    if ($lock === null) {
                        return null;
                    }
                    try {
                        $key = self::read($path, 256);
                        if ($key === null) {
                            $key = ['key' => bin2hex(random_bytes(32))];
                            self::write($path, $key);
                        }
                    } finally {
                        LockManager::release($lock);
                    }
                }
                if (!is_string($key['key'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $key['key']) !== 1) {
                    return null;
                }
                self::$sourceKey = hex2bin($key['key']) ?: null;
            }
            $origin = $scheme . '://' . $host . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            return self::$sourceKey === null ? null : substr(hash_hmac('sha256', $origin, self::$sourceKey), 0, 32);
        } catch (Throwable $failure) {
            return null;
        }
    }

    /** @param array<string, mixed>|null $config */
    private static function assertPath(string $path, ?array $config = null): void
    {
        $root = $config === null && self::$root !== null
            ? self::$root : StorageInitializer::optimizerPath($config ?? FILMBAZ);
        if (!str_starts_with($path, $root . '/')
            || preg_match('~\A([a-z-]+)/[a-z0-9][a-z0-9.-]{1,95}\z~D', substr($path, strlen($root) + 1), $match) !== 1
            || !in_array($match[1], self::ROLES, true)) {
            throw self::storageError();
        }
        StorageInitializer::inspectDirectory(dirname($path));
        self::requirePrivateDirectory($root);
        self::requirePrivateDirectory(dirname($path));
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if (is_link($path) || ($entry !== false && (($entry['mode'] & 0170000) !== 0100000
            || (PHP_OS_FAMILY !== 'Windows' && (($entry['mode'] & 0077) !== 0 || $entry['nlink'] !== 1))))) {
            throw self::storageError();
        }
    }

    private static function requirePrivateDirectory(string $path): void
    {
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($entry === false || ($entry['mode'] & 0170000) !== 0040000 || is_link($path)
            || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)) {
            throw self::storageError();
        }
    }

    private static function storageError(): JobError
    {
        return new JobError('optimizer_storage', 'فضای ذخیره‌سازی خصوصی بهینه‌ساز در دسترس نیست یا داده معتبر نیست.', 503);
    }
}
