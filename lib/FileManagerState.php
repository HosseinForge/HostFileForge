<?php
declare(strict_types=1);

/** Private transaction record shared by the File Manager and Downloader. */
final class FileManagerState
{
    public const MAX_ENTRIES = 600;
    private const LIMIT = 1048576;
    private const JOURNAL = 'file-manager-operation.json';
    private const NEXT = 'file-manager-operation.next';

    public static function root(): string
    {
        $root = StorageInitializer::privateApplicationPath(FILMBAZ, 'file-manager');
        StorageInitializer::ensureRole('state');
        StorageInitializer::prepare($root, 0700);
        $entry = self::stat($root);
        if ($entry === null || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)) {
            throw self::failure();
        }
        return $root;
    }

    public static function pending(): ?array
    {
        $path = rtrim(FILMBAZ['state_dir'], '/\\') . '/' . self::JOURNAL;
        if (self::stat($path) === null && !is_link($path)) {
            return null;
        }
        return self::read($path);
    }

    public static function reserveForDownloader(string $relative): void
    {
        $record = self::pending();
        if ($record !== null && (self::overlap($record['source'], $relative)
            || ($record['destination'] !== null && self::overlap($record['destination'], $relative)))) {
            throw new JobError('destination_busy', 'این مسیر به عملیات در انتظار بازیابی مدیریت فایل تعلق دارد.');
        }
        FileOperationQueue::assertAvailable($relative);
    }

    public static function orphanSummary(?array $current): array
    {
        $root = StorageInitializer::privateApplicationPath(FILMBAZ, 'file-manager');
        $count = 0;
        $examined = 0;
        if (self::stat($root) !== null || is_link($root)) {
            StorageInitializer::inspectDirectory($root);
            foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
                if (++$examined > 200) {
                    break;
                }
                if (preg_match('/\Astage-[a-f0-9]{32}\z/D', $entry->getFilename()) === 1
                    && $entry->getFilename() !== 'stage-' . ($current['id'] ?? '')) {
                    $count++;
                }
            }
        }
        return ['unowned_candidates' => $count, 'bounded' => $examined > 200,
            'unfinished_first_write' => $current === null && self::stat(dirname($root) . '/' . self::NEXT) !== null];
    }

    public static function relative(string $path): string
    {
        // Request data is already URL-decoded by PHP. Do not reinterpret it or silently trim it.
        if (strlen($path) > 1000 || $path !== str_replace('\\', '/', $path) || safe_relative_dir($path) !== $path) {
            throw new JobError('invalid_path', 'مسیر نسبی فایل معتبر نیست.', 400);
        }
        return $path;
    }

    public static function overlap(string $a, string $b): bool
    {
        return self::within($a, $b) || self::within($b, $a);
    }

    public static function within(string $parent, string $child): bool
    {
        $parent = self::fold($parent);
        $child = self::fold($child);
        return $parent === '' || $parent === $child || str_starts_with($child, $parent . '/');
    }

    public static function fold(string $value): string
    {
        return PHP_OS_FAMILY !== 'Windows' ? $value : (function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value));
    }

    public static function write(array $record): void
    {
        $path = rtrim(FILMBAZ['state_dir'], '/\\') . '/' . self::JOURNAL;
        self::assertPrivateFile($path);
        $data = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($data) > self::LIMIT) {
            throw new JobError('fm_limit', 'تعداد یا طول مسیرهای عملیات از حد ایمن بیشتر است.', 422);
        }
        self::discardNext(dirname($path), $record['id']);
        ProgressManager::atomicWrite($path, $data, temporaryName: self::NEXT);
    }

    public static function complete(ProgressManager $progress, array $record, array $result): void
    {
        self::auditOutcome($record, $result);
        $path = rtrim(FILMBAZ['state_dir'], '/\\') . '/' . self::JOURNAL;
        self::assertPrivateFile($path);
        self::discardNext(dirname($path), $record['id']);
        $progress->unlink($path);
    }

    private static function discardNext(string $directory, string $id): void
    {
        $path = $directory . '/' . self::NEXT;
        if (self::stat($path) === null && !is_link($path)) {
            return;
        }
        self::assertPrivateFile($path);
        $prefix = @file_get_contents($path, false, null, 0, 160);
        // A first write cannot publish filesystem changes without a prior durable journal.
        $unstarted = self::stat($directory . '/' . self::JOURNAL) === null
            && is_string($prefix) && preg_match('/\A\{"version":1,"id":"[a-f0-9]{32}","started_at":[0-9]+,"phase":"prepared"/', $prefix) === 1;
        $matches = is_string($prefix) && str_starts_with($prefix, '{"version":1,"id":"' . $id . '"');
        if ((!$matches && !$unstarted) || !@unlink($path)) {
            throw self::failure();
        }
    }

    /** @return array<string|int, int>|null */
    public static function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $value = @lstat($path);
        return $value === false ? null : $value;
    }

    /** @return list<int> */
    public static function identity(array $entry): array
    {
        return [$entry['dev'], $entry['ino'], $entry['mode'] & 0170000, $entry['size'], $entry['mtime']];
    }

    public static function matches(?array $entry, array $identity): bool
    {
        if ($entry === null || $entry['ino'] === 0 || count($identity) !== 5) {
            return false;
        }
        $actual = self::identity($entry);
        // A directory's time and size change as its own known children are removed.
        return $actual[2] === 0040000 ? array_slice($actual, 0, 3) === array_slice($identity, 0, 3) : $actual === $identity;
    }

    private static function assertPrivateFile(string $path): void
    {
        StorageInitializer::privateApplicationPath(FILMBAZ, 'file-manager');
        StorageInitializer::inspectDirectory(dirname($path));
        $entry = self::stat($path);
        if (is_link($path) || ($entry !== null && (($entry['mode'] & 0170000) !== 0100000 || $entry['nlink'] !== 1
            || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)))) {
            throw self::failure();
        }
    }

    private static function read(string $path): array
    {
        self::assertPrivateFile($path);
        $named = self::stat($path);
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw self::failure();
        }
        try {
            $opened = fstat($file);
            if ($named === null || $opened === false || $opened['size'] > self::LIMIT
                || !self::matches($opened, self::identity($named))) {
                throw self::failure();
            }
            $data = stream_get_contents($file, self::LIMIT + 1);
        } finally {
            fclose($file);
        }
        try {
            $record = is_string($data) && strlen($data) <= self::LIMIT ? json_decode($data, true, 16, JSON_THROW_ON_ERROR) : null;
            if (!is_array($record) || ($record['version'] ?? null) !== 1 || !is_string($record['id'] ?? null)
                || preg_match('/\A[a-f0-9]{32}\z/D', $record['id']) !== 1
                || !in_array($record['action'] ?? null, ['copy', 'move', 'rename', 'delete'], true)
                || !in_array($record['phase'] ?? null, ['prepared', 'staging', 'ready', 'committed'], true)
                || !is_int($record['started_at'] ?? null) || !is_int($record['bytes'] ?? null)
                || !isset($record['plan'][0]) || !array_is_list($record['plan']) || count($record['plan']) > self::MAX_ENTRIES
                || !is_array($record['history'] ?? null) || count($record['history']) > 120
                || !is_array($record['staged'] ?? null) || count($record['staged']) > count($record['plan'])
                || !array_key_exists('destination', $record) || ($record['action'] === 'delete') !== ($record['destination'] === null)
                || !is_string($record['source']) || self::relative($record['source']) === ''
                || ($record['destination'] !== null && (!is_string($record['destination']) || self::relative($record['destination']) === ''))) {
                throw self::failure();
            }
            foreach ($record['plan'] as $index => $item) {
                if (!is_array($item) || !is_string($item['path'] ?? null) || (self::relative($item['path']) === '') !== ($index === 0)
                    || !self::validIdentity($item['identity'] ?? null) || !is_int($item['ctime'] ?? null)) {
                    throw self::failure();
                }
            }
            foreach (['workspace', 'payload'] as $key) {
                if (isset($record[$key]) && !self::validIdentity($record[$key])) {
                    throw self::failure();
                }
            }
            $paths = [];
            foreach ($record['plan'] as $index => $item) {
                if (isset($paths[self::fold($item['path'])])
                    || ($index !== 0 && !isset($paths[self::fold(self::parent($item['path']))]))) {
                    throw self::failure();
                }
                $paths[self::fold($item['path'])] = true;
            }
            foreach ($record['staged'] as $index => $identity) {
                if (!is_int($index) || !isset($record['plan'][$index]) || !is_array($identity) || !array_is_list($identity)
                    || count($identity) !== 3 || count(array_filter($identity, 'is_int')) !== 3 || $identity[1] === 0
                    || $identity[2] !== $record['plan'][$index]['identity'][2]) {
                    throw self::failure();
                }
            }
            foreach ($record['history'] as $job) {
                if (!is_array($job) || !is_string($job['uid'] ?? null) || !valid_uid($job['uid'])
                    || (!is_string($job['instance'] ?? null) && ($job['instance'] ?? null) !== null)
                    || !is_string($job['path'] ?? null) || self::relative($job['path']) === '' || !self::within($record['source'], $job['path'])
                    || !is_array($job['identity'] ?? null) || !array_is_list($job['identity']) || count($job['identity']) !== 4
                    || count(array_filter($job['identity'], 'is_int')) !== 4) {
                    throw self::failure();
                }
            }
            return $record;
        } catch (Throwable $failure) {
            throw self::failure();
        }
    }

    private static function validIdentity(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === 5
            && count(array_filter($value, 'is_int')) === 5 && in_array($value[2], [0040000, 0100000], true);
    }

    private static function parent(string $path): string
    {
        return str_contains($path, '/') ? substr($path, 0, (int)strrpos($path, '/')) : '';
    }

    public static function auditOutcome(array $record, array $result): void
    {
        try {
            $path = self::root() . '/audit.log';
            self::assertPrivateFile($path);
            self::assertPrivateFile($path . '.1');
            if ((self::stat($path)['size'] ?? 0) >= 262144 && !@rename($path, $path . '.1')) {
                throw self::failure();
            }
            $file = open_private_file($path, 'ab');
            if ($file === false) {
                throw self::failure();
            }
            try {
                $fields = array_intersect_key($record, array_flip(['id', 'action', 'source', 'destination', 'started_at']));
                unset($result['quarantine']);
                $line = json_encode($fields + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
                if (@fwrite($file, $line) !== strlen($line)) {
                    throw self::failure();
                }
            } finally {
                fclose($file);
            }
        } catch (Throwable $failure) {
            error_log('HostFileForge file manager audit unavailable');
        }
    }

    private static function failure(): JobError
    {
        return new JobError('fm_journal', 'رکورد خصوصی مدیریت فایل قابل تأیید نیست. بازیابی به بررسی مدیر نیاز دارد.', 503);
    }
}
