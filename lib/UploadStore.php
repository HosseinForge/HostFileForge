<?php
declare(strict_types=1);

final class UploadStore
{
    private const LIMIT = 16384;
    public const MAX_RECORDS = 100;

    public static function setting(string $key, int $default, int $min, int $max): int
    {
        $value = FILMBAZ[$key] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new JobError('upload_configuration', 'تنظیمات آپلود معتبر نیست.', 503);
        }
        return $value;
    }

    public static function root(bool $create = false): ?string
    {
        $path = rtrim(FILMBAZ['state_dir'], '/\\') . '/uploads';
        if (!$create && !FileOperationStore::exists($path)) {
            return null;
        }
        $path = StorageInitializer::privateApplicationPath(FILMBAZ, 'uploads');
        if ($create) {
            StorageInitializer::ensureRole('state');
        }
        self::privateDirectory($path, $create);
        return $path;
    }

    public static function stage(string $root, string $id, bool $alternate, bool $create = false): string
    {
        if ($alternate) {
            $config = array_replace(FILMBAZ, ['state_dir' => FILMBAZ['upload_staging_dir'] ?? null]);
            $root = StorageInitializer::privateApplicationPath($config, 'upload-stage');
            self::privateDirectory($root, $create);
        }
        return $root . '/' . FileOperationStore::id($id) . '.payload';
    }

    private static function privateDirectory(string $path, bool $create): void
    {
        if ($create) {
            StorageInitializer::prepare($path, 0700);
            self::syncParent($path);
        } else {
            StorageInitializer::inspectDirectory($path);
        }
        $stat = FileManagerState::stat($path);
        if ($stat === null || (PHP_OS_FAMILY !== 'Windows' && ($stat['mode'] & 0077) !== 0)) {
            throw self::error();
        }
    }

    public static function syncParent(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname($path))) {
            throw self::error();
        }
    }

    public static function all(string $root): array
    {
        $result = [];
        $seen = 0;
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (++$seen > 4 * self::MAX_RECORDS + 16) {
                throw self::error();
            }
            if (preg_match('/\A([a-f0-9]{32})\.upload\z/D', $entry->getFilename(), $match) === 1) {
                $job = self::read($root, $match[1]);
                if ($job !== null) {
                    $result[] = $job;
                }
            }
        }
        return $result;
    }

    public static function read(string $root, string $id): ?array
    {
        $path = $root . '/' . FileOperationStore::id($id) . '.upload';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $entry = self::privateFile($path);
            if ($entry === null) {
                return null;
            }
            $file = @fopen($path, 'rb');
            if ($file === false) {
                continue;
            }
            try {
                $stat = fstat($file);
                if ($stat === false || $stat['nlink'] !== 1 || !FileManagerState::matches($stat, FileManagerState::identity($entry))) {
                    continue;
                }
                $bytes = stream_get_contents($file, self::LIMIT + 1);
            } finally {
                fclose($file);
            }
            try {
                $job = is_string($bytes) && strlen($bytes) <= self::LIMIT ? json_decode($bytes, true, 16, JSON_THROW_ON_ERROR) : null;
            } catch (JsonException $error) {
                throw self::error();
            }
            if (!self::valid($job, $id)) {
                throw self::error();
            }
            return $job;
        }
        throw self::error();
    }

    private static function valid(mixed $job, string $id): bool
    {
        return is_array($job) && ($job['version'] ?? null) === 1 && ($job['id'] ?? null) === $id
            && is_string($job['destination'] ?? null) && FileManagerState::relative($job['destination']) !== ''
            // Policy may change while this record is retained. A disallowed name must not hide an owned reservation.
            && is_string($job['filename'] ?? null) && valid_component($job['filename'])
            && basename($job['destination']) === $job['filename']
            && is_int($job['size'] ?? null) && is_int($job['offset'] ?? null)
            && $job['offset'] >= 0 && $job['offset'] <= $job['size']
            && is_bool($job['alternate'] ?? null)
            && is_int($job['created'] ?? null) && is_int($job['updated'] ?? null)
            && self::sha($job['sha256'] ?? null) && self::sha($job['owner'] ?? null)
            && in_array($job['state'] ?? null, ['initializing', 'waiting_for_source', 'uploading', 'interrupted', 'paused',
                'uploaded', 'verifying', 'finalizing', 'published', 'completed', 'cancelling', 'cancelled',
                'failed', 'recovery_required'], true);
    }

    public static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    public static function save(string $root, array $job): void
    {
        $path = $root . '/' . FileOperationStore::id($job['id']) . '.upload';
        self::privateFile($path);
        $next = $path . '.next';
        if (self::privateFile($next) !== null && !@unlink($next)) {
            throw self::error();
        }
        $data = json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($data) > self::LIMIT) {
            throw self::error();
        }
        ProgressManager::atomicWrite($path, $data, temporaryName: basename($next), requireDirectorySync: PHP_OS_FAMILY !== 'Windows');
    }

    public static function prune(string $root, string $id): void
    {
        $path = $root . '/' . FileOperationStore::id($id) . '.upload';
        foreach ([$path . '.next', $path] as $entry) {
            if (self::privateFile($entry) !== null && !@unlink($entry)) {
                throw self::error();
            }
        }
        self::syncParent($path);
    }

    private static function privateFile(string $path): ?array
    {
        $entry = FileManagerState::stat($path);
        if (is_link($path) || ($entry !== null && (($entry['mode'] & 0170000) !== 0100000
            || $entry['ino'] === 0 || $entry['nlink'] !== 1
            || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)))) {
            throw self::error();
        }
        return $entry;
    }

    public static function error(): JobError
    {
        return new JobError('upload_storage', 'فضا یا رکورد خصوصی آپلود قابل تأیید نیست.', 503);
    }
}
