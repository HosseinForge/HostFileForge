<?php
declare(strict_types=1);

final class ProgressManager
{
    private const STATES = [
        'queued', 'retrying', 'downloading', 'verifying', 'finalizing', 'completed',
        'paused', 'cancelled', 'deleting_partial', 'deleted_partial',
    ];

    public function __construct(bool $initialize = true)
    {
        if ($initialize) {
            StorageInitializer::ensureRole('state');
        }
    }

    public function destination(string $dir, string $name, bool $create = false): string
    {
        if (!valid_media_name($name) || safe_relative_dir($dir) !== $dir) {
            throw new JobError('invalid_path', 'نام فایل یا پسوند آن مجاز نیست.', 400);
        }
        $root = FILMBAZ['download_dir'];
        if ($create) {
            $this->protectDownloads();
        }
        if (is_link($root) || ($path = realpath($root)) === false || !is_dir($path)) {
            throw new JobError('storage', 'پوشه دانلود در دسترس نیست.', 500);
        }
        if ($dir !== '') {
            foreach (explode('/', $dir) as $component) {
                $path .= DIRECTORY_SEPARATOR . $component;
                if ($create) {
                    prepare_directory($path, 0755);
                }
                if (is_link($path) || !is_dir($path) || !self::samePath((string)realpath($path), $path)) {
                    throw new JobError('storage', 'پوشه مقصد در دسترس نیست.', 409);
                }
            }
        }
        return $path . DIRECTORY_SEPARATOR . $name;
    }

    public function protectDownloads(): void
    {
        StorageInitializer::ensureRole('download');
    }

    private static function samePath(string $a, string $b): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    public function destinationKey(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        if (PHP_OS_FAMILY === 'Windows') {
            $normalized = function_exists('mb_strtolower') ? mb_strtolower($normalized, 'UTF-8') : strtolower($normalized);
        }
        return 'dest:' . hash('sha256', $normalized);
    }

    public function claimPath(string $key): string
    {
        if (preg_match('/\Adest:[a-f0-9]{64}\z/D', $key) !== 1) {
            throw new JobError('metadata', 'رکورد مالک مقصد معتبر نیست.', 500);
        }
        return FILMBAZ['state_dir'] . '/target-' . substr($key, 5) . '.json';
    }

    public function readClaim(string $key): ?array
    {
        $claim = $this->readJson($this->claimPath($key));
        if ($claim !== null && (!is_string($claim['uid'] ?? null) || !valid_uid($claim['uid']))) {
            throw new JobError('metadata', 'رکورد مالک مقصد معتبر نیست.', 500);
        }
        return $claim;
    }

    public function matchesClaim(array $job, ?array $claim): bool
    {
        return ($claim['uid'] ?? null) === $job['uid'] && ($claim['instance'] ?? null) === ($job['instance'] ?? null);
    }

    public static function publicationIdentity(array $stat): array
    {
        return [$stat['dev'], $stat['ino'], $stat['mtime'], $stat['size']];
    }

    public function size(string $path): ?int
    {
        return $this->fileInfo($path)['size'] ?? null;
    }

    public function fileInfo(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return null;
        }
        if (($stat['mode'] & 0170000) !== 0100000 || is_link($path)) {
            throw new JobError('storage', 'نوع فایل در مسیر مقصد مجاز نیست.');
        }
        if ($stat['size'] < 0) {
            throw new JobError('storage', 'اندازه فایل قابل خواندن نیست.', 500);
        }
        return $stat;
    }

    public function read(string $uid): ?array
    {
        $job = $this->readJson($this->jobPath($uid));
        if ($job === null) {
            return null;
        }
        $identity = $job['identity'] ?? null;
        $storedUid = $job['uid'] ?? null;
        if (PHP_OS_FAMILY === 'Windows' && is_string($storedUid) && $storedUid !== $uid && strcasecmp($storedUid, $uid) === 0) {
            throw new JobError('uid_conflict', 'شناسه با قالب ثبت‌شده مطابقت ندارد.');
        }
        if (($job['version'] ?? null) !== 2 || ($job['uid'] ?? null) !== $uid
            || !is_string($job['url'] ?? null) || !is_string($job['dir'] ?? null)
            || !is_string($job['file'] ?? null) || !is_int($job['downloaded'] ?? null)
            || $job['downloaded'] < 0 || !is_int($job['generation'] ?? null) || $job['generation'] < 1
            || !in_array($job['status'] ?? null, self::STATES, true) || !is_string($job['sha256'] ?? null)
            || !is_int($job['next_attempt_at'] ?? null) || !is_int($job['updated_at'] ?? null)
            || !is_int($job['attempt'] ?? null) || !is_int($job['failures'] ?? null)
            || !is_string($job['msg'] ?? null) || !is_bool($job['verified'] ?? null)
            || !is_int($job['speed_bps'] ?? null) || !array_key_exists('reason', $job)
            || ($job['reason'] !== null && !is_string($job['reason']))
            || !array_key_exists('heartbeat', $job) || ($job['heartbeat'] !== null && !is_int($job['heartbeat']))
            || !array_key_exists('total', $job) || !array_key_exists('identity', $job)
            || ($job['total'] !== null && (!is_int($job['total']) || $job['total'] < $job['downloaded']))
            || ($job['verified'] && ($job['total'] !== $job['downloaded'] || $job['downloaded'] <= 0))
            || (isset($job['instance']) && (!is_string($job['instance']) || !preg_match('/\A[a-f0-9]{32}\z/D', $job['instance'])))
            || (isset($job['target_key']) && (!is_string($job['target_key']) || !preg_match('/\Adest:[a-f0-9]{64}\z/D', $job['target_key'])))
            || (array_key_exists('managed_publication', $job) && !self::validManagedPublication($job['managed_publication']))
            || ($identity !== null && (!is_array($identity) || !is_string($identity['validator'] ?? null)
                || !is_string($identity['resource'] ?? null) || !in_array($identity['kind'] ?? null, ['etag', 'last-modified'], true)))) {
            throw new JobError('metadata', 'متادیتای دانلود نامعتبر است.', 500);
        }
        return $job;
    }

    private static function validManagedPublication(mixed $value): bool
    {
        if (!is_array($value) || count($value) !== 2 || !is_string($value['operation'] ?? null)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $value['operation']) || !array_key_exists('location', $value)) {
            return false;
        }
        $location = $value['location'];
        return $location === null || (is_array($location) && is_string($location['dir'] ?? null)
            && is_string($location['file'] ?? null) && is_array($location['identity'] ?? null)
            && array_is_list($location['identity']) && count($location['identity']) === 4
            && count(array_filter($location['identity'], 'is_int')) === 4);
    }

    public function save(array &$job, bool $requireDirectorySync = false): void
    {
        $job['updated_at'] = time();
        $this->writeJson($this->jobPath($job['uid']), $job, $requireDirectorySync);
    }

    public function ids(): array
    {
        $ids = [];
        foreach (new DirectoryIterator(FILMBAZ['state_dir']) as $entry) {
            if (preg_match('/\Ajob-([A-Za-z0-9_-]{1,80})\.json\z/D', $entry->getFilename(), $match)) {
                $ids[] = $match[1];
            }
        }
        return $ids;
    }

    public function readJson(string $path): ?array
    {
        clearstatcache(true, $path);
        $type = @lstat($path);
        if (is_link($path) || ($type !== false && ($type['mode'] & 0170000) !== 0100000)) {
            throw new JobError('metadata', 'مسیر متادیتا معتبر نیست.', 500);
        }
        if ($type === false) {
            return null;
        }
        $contents = @file_get_contents($path, false, null, 0, 32769);
        try {
            $json = is_string($contents) && strlen($contents) <= 32768
                ? json_decode($contents, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $e) {
            $json = null;
        }
        if (!is_array($json)) {
            throw new JobError('metadata', 'خواندن متادیتا ناموفق بود.', 500);
        }
        return $json;
    }

    public function writeJson(string $path, array $value, bool $requireDirectorySync = false): void
    {
        self::atomicWrite($path, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            requireDirectorySync: $requireDirectorySync);
    }

    public function unlink(string $path): void
    {
        clearstatcache(true, $path);
        if ($this->fileInfo($path) !== null) {
            if (!@unlink($path)) {
                throw new JobError('storage', 'حذف فایل انجام نشد.', 500);
            }
            self::syncDirectory(dirname($path));
        }
    }

    public static function syncDirectory(string $path): bool
    {
        // PHP on Windows does not open directory handles through fopen.
        if (PHP_OS_FAMILY === 'Windows' || ($handle = @fopen($path, 'rb')) === false) {
            return false;
        }
        try {
            Logger::metric('directory_sync_count', 1);
            return self::syncFile($handle);
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    public static function syncFile($handle): bool
    {
        $started = hrtime(true);
        try {
            return @fsync($handle);
        } finally {
            Logger::metric('fsync_count', 1);
            Logger::metric('fsync_ms', (hrtime(true) - $started) / 1e6);
        }
    }

    public function jobPath(string $uid): string
    {
        if (!valid_uid($uid)) {
            throw new JobError('invalid_uid', 'شناسه دانلود نامعتبر است.', 400);
        }
        return FILMBAZ['state_dir'] . '/job-' . $uid . '.json';
    }

    public static function atomicWrite(string $path, string $contents, string $temporaryPrefix = 'tmp-', ?string $temporaryName = null,
        bool $requireDirectorySync = false): void
    {
        $started = microtime(true);
        Logger::metric('metadata_count', 1);
        $tmp = dirname($path) . '/' . ($temporaryName ?? $temporaryPrefix . bin2hex(random_bytes(16)));
        $handle = open_private_file($tmp, 'xb');
        if ($handle === false) {
            throw new JobError('metadata', 'ایجاد فایل متادیتا ناموفق بود.', 500);
        }
        try {
            if ((PHP_OS_FAMILY !== 'Windows' && !@chmod($tmp, 0600))
                || @fwrite($handle, $contents) !== strlen($contents) || !@fflush($handle)) {
                throw new JobError('metadata', 'ذخیره متادیتا ناموفق بود.', 500);
            }
            if (!self::syncFile($handle)) {
                throw new JobError('metadata', 'ذخیره متادیتا ناموفق بود.', 500);
            }
            if (!fclose($handle)) {
                throw new JobError('metadata', 'بستن فایل متادیتا ناموفق بود.', 500);
            }
            if (!@rename($tmp, $path)) {
                throw new JobError('metadata', 'ثبت متادیتا ناموفق بود.', 500);
            }
            if (!self::syncDirectory(dirname($path)) && $requireDirectorySync) {
                throw new JobError('metadata', 'ثبت پایدار پوشهٔ متادیتا ناموفق بود.', 500);
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($tmp) && !@unlink($tmp)) {
                error_log('HostFileForge temporary metadata cleanup failed');
            }
            Logger::metric('metadata_ms', (microtime(true) - $started) * 1000);
        }
    }
}
