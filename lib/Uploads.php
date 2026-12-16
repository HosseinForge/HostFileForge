<?php
declare(strict_types=1);

final class Uploads
{
    public const MIB = 1048576;

    public static function account(): string
    {
        return hash('sha256', "upload-account\0" . FILMBAZ['username']);
    }

    public static function limits(): array
    {
        $max = UploadStore::setting('upload_max_chunk_bytes', 8 * self::MIB, 65536, 16 * self::MIB);
        return [
            'max_bytes' => UploadStore::setting('upload_max_file_bytes', 64 * 1024 * self::MIB, 1, 1024 * 1024 * self::MIB),
            'chunk_bytes' => min(4 * self::MIB, $max), 'max_chunk_bytes' => $max,
            'buffer_bytes' => UploadStore::setting('upload_buffer_bytes', 256 * 1024, 16384, self::MIB),
            'max_sessions' => UploadStore::setting('upload_max_active_sessions', 12, 1, 32),
            'pending_bytes' => UploadStore::setting('upload_max_pending_bytes', 96 * 1024 * self::MIB, 1, 1024 * 1024 * self::MIB),
            'retention_seconds' => UploadStore::setting('upload_interrupted_retention_seconds', 0, 0, 90 * 86400),
            'parallel_files' => 1,
        ];
    }

    public static function begin(string $filename, string $folder, int $size, string $sha, string $request): array
    {
        $limits = self::limits();
        if (PHP_INT_SIZE !== 8 || !function_exists('link') || !function_exists('fsync')) {
            throw new JobError('upload_capability', 'این محیط از ثبت پایدار و انتشار امن فایل پشتیبانی نمی‌کند.', 503);
        }
        if (!valid_media_name($filename)) {
            throw new JobError('upload_filename', 'نام یا نوع فایل برای انتشار مجاز نیست.', 422);
        }
        if ($size <= 0 || $size > $limits['max_bytes'] || !UploadStore::sha($sha) || !preg_match('/\A[a-f0-9]{32}\z/D', $request)) {
            throw new JobError('upload_parameters', 'اندازه، هش یا شناسهٔ درخواست معتبر نیست.', 422);
        }
        $folder = FileManagerState::relative($folder);
        $destination = FileManagerState::relative($folder === '' ? $filename : $folder . '/' . $filename);
        self::runtime();
        $id = substr(hash_hmac('sha256', $request, self::account()), 0, 32);
        $tree = LockManager::require('download-tree');
        $lock = null;
        try {
            $lock = LockManager::require(self::key($id));
            $root = UploadStore::root(true);
            $old = UploadStore::read($root, $id);
            if ($old !== null) {
                self::checkOwner($old);
                if ($old['destination'] !== $destination || $old['size'] !== $size || $old['sha256'] !== $sha) {
                    throw new JobError('upload_request_reused', 'شناسهٔ درخواست با این فایل و مقصد مطابقت ندارد.');
                }
                if ($old['state'] === 'initializing') {
                    $old = self::createStage($root, $old);
                }
                return self::publicJob($old);
            }
            FileManagerState::reserveForDownloader($destination);
            (new FileManagerOperations(new ProgressManager()))->checkJobs('copy', $destination, null);
            $parent = self::destinationParent($folder);
            if (managerEntry($destination, true, true) !== null || FileOperationStore::exists(fullPathFromRelative($destination) . '.part')) {
                throw new JobError('upload_destination', 'مقصد اشغال شده است. نام یا پوشهٔ دیگری انتخاب کنید.');
            }
            $alternate = (FileManagerState::stat($root)['dev'] ?? null) !== $parent[0];
            if ($alternate && !is_string(FILMBAZ['upload_staging_dir'] ?? null)) {
                throw new JobError('upload_volume', 'آپلود به فضای خصوصی روی فایل‌سیستم مقصد نیاز دارد.', 422);
            }
            $stage = UploadStore::stage($root, $id, $alternate, true);
            $stageDev = FileManagerState::stat(dirname($stage))['dev'] ?? null;
            if ($stageDev !== $parent[0] || FileOperationStore::exists($stage)) {
                throw new JobError('upload_volume', 'فضای خصوصی و مقصد روی فایل‌سیستم سازگار نیستند.', 422);
            }
            self::capacity($root, $stage, $size, $limits);
            $now = time();
            $job = ['version' => 1, 'id' => $id, 'owner' => self::account(), 'filename' => $filename, 'destination' => $destination,
                'size' => $size, 'sha256' => $sha, 'offset' => 0, 'state' => 'initializing', 'alternate' => $alternate,
                'parent' => $parent, 'created' => $now, 'updated' => $now, 'verified' => 0, 'requests' => 0,
                'retries' => 0, 'replays' => 0, 'reason' => null];
            UploadStore::save($root, $job);
            return self::publicJob(self::createStage($root, $job));
        } finally {
            LockManager::release($lock);
            LockManager::release($tree);
        }
    }

    private static function capacity(string $root, string $stage, int $size, array $limits): void
    {
        $reserved = $active = 0;
        $jobs = UploadStore::all($root);
        foreach ($jobs as $job) {
            if (self::terminal($job)) {
                continue;
            }
            $active++;
            $reserved += $job['size'] - $job['offset'];
        }
        if ($active >= $limits['max_sessions'] || $reserved + $size > $limits['pending_bytes']) {
            throw new JobError('upload_capacity', 'ظرفیت صف آپلود پر است.', 429);
        }
        UploadTransfer::requireSpace($stage, $reserved + $size);
        if (count($jobs) >= UploadStore::MAX_RECORDS) {
            usort($jobs, static fn(array $a, array $b): int => $a['updated'] <=> $b['updated']);
            foreach ($jobs as $job) {
                if (self::terminal($job) && $job['updated'] < time() - 86400) {
                    $candidate = LockManager::acquire(self::key($job['id']));
                    if ($candidate !== null) {
                        try {
                            $fresh = UploadStore::read($root, $job['id']);
                            if ($fresh !== null && self::terminal($fresh) && $fresh['updated'] < time() - 86400) {
                                UploadStore::prune($root, $job['id']);
                                return;
                            }
                        } finally {
                            LockManager::release($candidate);
                        }
                    }
                }
            }
            throw new JobError('upload_history_capacity', 'ظرفیت تاریخچهٔ آپلود پر است.', 429);
        }
    }

    private static function createStage(string $root, array $job): array
    {
        $stage = UploadStore::stage($root, $job['id'], $job['alternate']);
        // An existing name without recorded ownership needs manual review.
        if (FileOperationStore::exists($stage) || ($handle = open_private_file($stage, 'x+b')) === false) {
            throw UploadStore::error();
        }
        try {
            $entry = fstat($handle);
            if ($entry === false || $entry['ino'] === 0 || $entry['dev'] !== $job['parent'][0] || !ProgressManager::syncFile($handle)) {
                throw UploadStore::error();
            }
            if (PHP_OS_FAMILY !== 'Windows'
                && (!FileManagerState::matches(FileManagerState::stat($stage), FileManagerState::identity($entry)) || !@chmod($stage, 0644))) {
                throw UploadStore::error();
            }
            $job['stage_owner'] = array_slice(FileManagerState::identity($entry), 0, 3);
            UploadStore::syncParent($stage);
            $job['state'] = 'waiting_for_source';
            UploadStore::save($root, $job);
            return $job;
        } finally {
            fclose($handle);
        }
    }

    public static function destinationParent(string $folder): array
    {
        $entry = managerEntry($folder);
        $identity = FileManagerState::identity($entry);
        if ($identity[2] !== 0040000 || $identity[1] === 0) {
            throw new JobError('upload_parent', 'پوشهٔ مقصد معتبر نیست.');
        }
        return array_slice($identity, 0, 3);
    }

    public static function assertAvailable(string ...$paths): void
    {
        $root = UploadStore::root();
        if ($root === null) {
            return;
        }
        foreach (UploadStore::all($root) as $job) {
            if (!self::terminal($job)) {
                foreach ($paths as $path) {
                    if (FileManagerState::overlap($path, $job['destination'])) {
                        throw new JobError('destination_busy', 'این مسیر با مقصد آپلود فعال تداخل دارد.');
                    }
                }
            }
        }
    }

    public static function status(?string $id = null): array
    {
        $root = UploadStore::root();
        if ($id !== null) {
            return self::publicJob(self::requireJob($root, $id));
        }
        $jobs = $root === null ? [] : array_values(array_filter(UploadStore::all($root),
            static fn(array $job): bool => hash_equals(self::account(), $job['owner'])));
        usort($jobs, static fn(array $a, array $b): int => $b['created'] <=> $a['created']);
        return ['jobs' => array_map(self::publicJob(...), $jobs), 'limits' => self::limits()];
    }

    /** @param resource $input */
    public static function receive(string $id, int $offset, int $length, string $sha, $input, ?Closure $fault = null): array
    {
        $max = self::limits()['max_chunk_bytes'];
        if ($offset < 0 || $length < 1 || $length > $max || !UploadStore::sha($sha)) {
            throw new JobError('upload_chunk', 'اندازه، نقطهٔ ادامه یا هش قطعه معتبر نیست.', $length > $max ? 413 : 400);
        }
        $root = UploadStore::root();
        $slot = LockManager::require('upload-ingress');
        $lock = null;
        try {
            $lock = LockManager::require(self::key($id));
            $job = self::requireJob($root, $id);
            return self::publicJob(UploadTransfer::receive($root, $job, $offset, $length, $sha, $input, $fault));
        } finally {
            LockManager::release($lock);
            LockManager::release($slot);
        }
    }

    public static function control(string $id, string $command, string $sha = ''): array
    {
        $root = UploadStore::root();
        $lock = LockManager::require(self::key($id));
        try {
            $job = self::requireJob($root, $id);
            $state = match ($command) {
                'pause' => in_array($job['state'], ['waiting_for_source', 'uploading', 'interrupted', 'paused'], true) ? 'paused' : null,
                'resume' => in_array($job['state'], ['waiting_for_source', 'uploading', 'interrupted', 'paused'], true)
                    && hash_equals($job['sha256'], $sha) ? 'uploading' : null,
                'retry' => $job['state'] === 'recovery_required' && isset($job['recover_from']) ? $job['recover_from'] : null,
                'cancel' => in_array($job['state'], ['initializing', 'waiting_for_source', 'uploading', 'interrupted',
                    'paused', 'uploaded', 'verifying', 'failed', 'cancelling'], true) ? 'cancelling' : null,
                default => null,
            };
            if ($state === null) {
                throw new JobError($command === 'resume' ? 'upload_source' : 'upload_transition',
                    $command === 'resume' ? 'SHA-256 فایل انتخاب‌شده یا وضعیت آپلود مطابقت ندارد.' : 'این فرمان در وضعیت فعلی مجاز نیست.');
            }
            $job['state'] = $state;
            $job['reason'] = null;
            $job['retries'] += (int)($command === 'retry');
            self::save($root, $job);
            if ($state === 'cancelling') {
                $job = UploadTransfer::cancel($root, $job);
            }
            return self::publicJob($job);
        } finally {
            LockManager::release($lock);
        }
    }

    public static function step(?string $id = null, ?float $deadline = null, ?Closure $fault = null): ?array
    {
        $deadline ??= microtime(true) + 4;
        $root = UploadStore::root();
        if ($root === null || microtime(true) >= $deadline) {
            return null;
        }
        $slot = LockManager::acquire('upload-finalizer');
        if ($slot === null) {
            return null;
        }
        try {
            $jobs = $id === null ? UploadStore::all($root) : [self::requireJob($root, $id)];
            usort($jobs, static fn(array $a, array $b): int => [$a['updated'], $a['verified'], $a['id']]
                <=> [$b['updated'], $b['verified'], $b['id']]);
            $owner = self::account();
            foreach ($jobs as $job) {
                if (microtime(true) >= $deadline) {
                    return null;
                }
                if (!hash_equals($owner, $job['owner']) || !self::ready($job)) {
                    continue;
                }
                $lock = LockManager::acquire(self::key($job['id']));
                if ($lock === null) {
                    continue;
                }
                try {
                    $job = self::requireJob($root, $job['id']);
                    if (!self::ready($job)) {
                        continue;
                    }
                    self::runtime();
                    if (microtime(true) >= $deadline) {
                        return null;
                    }
                    $next = UploadTransfer::advance($root, $job, $deadline, $fault);
                    // A publication waiting for the tree must not mask a runnable upload.
                    if ($next !== $job || $id !== null) {
                        return self::publicJob($next);
                    }
                } finally {
                    LockManager::release($lock);
                }
            }
            return null;
        } finally {
            LockManager::release($slot);
        }
    }

    private static function ready(array $job): bool
    {
        $retention = self::limits()['retention_seconds'];
        return in_array($job['state'], ['uploaded', 'verifying', 'finalizing', 'published', 'cancelling'], true)
            || ($job['state'] === 'interrupted' && $retention > 0 && $job['updated'] < time() - $retention);
    }

    public static function save(string $root, array &$job): void
    {
        $job['updated'] = time();
        UploadStore::save($root, $job);
    }

    public static function runtime(): void
    {
        if (!defined('DOWNLOAD_DIR')) {
            define('DOWNLOAD_DIR', StorageInitializer::ensureRole('download'));
        }
        require_once dirname(__DIR__) . '/downloadFileManager/lib/functions.php';
        require_once dirname(__DIR__) . '/downloadFileManager/lib/Operations.php';
    }

    private static function key(string $id): string
    {
        return 'upload-job-' . substr(FileOperationStore::id($id), 0, 2);
    }

    private static function requireJob(?string $root, string $id): array
    {
        FileOperationStore::id($id);
        $job = $root === null ? null : UploadStore::read($root, $id);
        if ($job === null) {
            throw new JobError('upload_missing', 'آپلود پیدا نشد.', 404);
        }
        self::checkOwner($job);
        return $job;
    }

    private static function checkOwner(array $job): void
    {
        if (!hash_equals(self::account(), $job['owner'])) {
            throw new JobError('upload_missing', 'آپلود پیدا نشد.', 404);
        }
    }

    public static function terminal(array $job): bool
    {
        return in_array($job['state'], ['completed', 'cancelled'], true);
    }

    private static function publicJob(array $job): array
    {
        $view = array_intersect_key($job, array_flip(['id', 'filename', 'destination', 'size', 'sha256', 'offset', 'state',
            'created', 'updated', 'verified', 'requests', 'retries', 'replays', 'reason', 'received', 'write_ms',
            'fsync_ms', 'verify_ms', 'publish_ms', 'peak_php_bytes']));
        if ($job['state'] === 'completed') {
            self::runtime();
            try {
                $entry = managerEntry($job['destination'], true);
                if (isset($job['publication']) && FileManagerState::matches($entry, $job['publication'])) {
                    $view['url'] = build_file_url(getParentRelativePath($job['destination']), $job['filename']);
                }
            } catch (JobError $failure) {
                // Later file operations may have removed or relocated this publication.
            }
        }
        return $view;
    }
}
