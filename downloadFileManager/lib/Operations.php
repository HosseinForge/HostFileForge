<?php
declare(strict_types=1);

/** A bounded synchronous operation. The private journal is also the recovery reservation. */
final class FileManagerOperations
{
    public const DIRECTORY_PUBLICATION_UNAVAILABLE = 'انتشار امن پوشه بدون بازنویسی در محیط اجرای این عملیات در دسترس نیست.';

    private const MAX_COPY_BYTES = 192 * 1048576;
    private const RESERVE_BYTES = 16 * 1048576;
    private const BLOCK = 262144;
    private int|float $deadline;
    private int|float $lockedAt = 0;
    private ?Closure $noReplace = null;
    private int $batchMembers = 0;
    private int $batchBytes = 0;

    public function __construct(private ProgressManager $progress, private ?Closure $fault = null, int $seconds = 10, private bool $batch = false)
    {
        $php = (int)ini_get('max_execution_time');
        $seconds = min(10, max(1, $seconds), $php > 0 ? max(1, $php - 2) : 10);
        $this->deadline = hrtime(true) + $seconds * 1e9;
    }

    public function run(string $action, string $source, ?string $destination, string $guard = '', string $csrf = '',
        ?string $reservationOwner = null, ?array $expectedSnapshot = null): array
    {
        if (!in_array($action, ['copy', 'move', 'rename', 'delete'], true) || $source === ''
            || ($action === 'delete') !== ($destination === null)) {
            throw new JobError('fm_invalid', 'عملیات یا مسیر مبدأ معتبر نیست.', 400);
        }
        $this->point('before_lock');
        $lock = LockManager::require('download-tree');
        $this->lockedAt = hrtime(true);
        $record = null;
        $private = null;
        try {
            $this->point('after_lock');
            if (FileManagerState::pending() !== null) {
                throw $this->needsRecovery();
            }
            FileOperationQueue::assertAvailableExcept($reservationOwner, ...($destination === null ? [$source] : [$source, $destination]));
            $history = $this->checkJobs($action, $source, $destination);
            $entry = managerEntry($source);
            if ($expectedSnapshot !== null && MediaFiles::snapshot($entry) !== $expectedSnapshot) {
                throw MediaFiles::changed();
            }
            if ($guard !== '' && !hash_equals(managerGuard($source, FileManagerState::identity($entry), $csrf), $guard)) {
                throw new JobError('fm_stale', 'فایل از زمان نمایش تغییر کرده است. صفحه را تازه‌سازی کنید.');
            }
            if ($destination !== null && FileManagerState::overlap($source, $destination)) {
                if ($source !== $destination && FileManagerState::fold($source) === FileManagerState::fold($destination)) {
                    throw new JobError('fm_case_only', 'تغییر صرفاً بزرگی و کوچکی حروف در این فایل‌سیستم انجام نمی‌شود. ابتدا نام موقت دیگری انتخاب کنید.', 422);
                }
                throw new JobError('fm_overlap', 'مقصد با مبدأ یا شاخهٔ زیرمجموعهٔ آن تداخل دارد.');
            }
            $directory = ($entry['mode'] & 0170000) === 0040000;
            if ($directory && $destination !== null) {
                $this->requireDirectoryPublication();
            }
            if (!$directory && $destination !== null && !valid_media_name(basename($destination))) {
                throw new JobError('fm_invalid_name', 'نام فایل مقصد معتبر نیست.', 400);
            }
            if (!$directory && !function_exists('link')) {
                throw new JobError('fm_capability', 'انتشار بدون بازنویسی به Hard Link نیاز دارد.', 503);
            }
            $private = FileManagerState::root();
            if ($this->batch && $destination !== null && (managerEntry(getParentRelativePath($destination))['mode'] & 0170000) !== 0040000) {
                throw new JobError('fm_parent', 'پوشهٔ مقصد تغییر کرده است.', 409);
            }
            $this->preflightVolume($action, $destination, $entry, $private);
            [$plan, $bytes] = $this->inventory($source, $entry, $action === 'copy');
            if ($this->batch) {
                if ($this->batchMembers + count($plan) > FileManagerState::MAX_ENTRIES
                    || ($action === 'copy' && $bytes > self::MAX_COPY_BYTES - $this->batchBytes)) {
                    throw new JobError('fm_batch_limit', 'بودجهٔ مشترک اعضا یا حجم کپی تمام شد.', 422);
                }
                $this->batchMembers += count($plan);
                if ($action === 'copy') {
                    $this->batchBytes += $bytes;
                }
            }
            if ($action === 'copy') {
                $free = @disk_free_space($private);
                if ($free === false || $free < $bytes + self::RESERVE_BYTES) {
                    throw new JobError('fm_space', 'فضای آزاد قابل تأیید برای کپی کافی نیست.', 507);
                }
            }
            $record = ['version' => 1, 'id' => bin2hex(random_bytes(16)), 'started_at' => time(), 'phase' => 'prepared',
                'source' => $source, 'destination' => $destination, 'action' => $action, 'plan' => $plan,
                'bytes' => $bytes, 'history' => $history, 'staged' => []];
            FileManagerState::write($record);
            $this->point('after_journal');
            if (in_array($action, ['copy', 'delete'], true)) {
                $this->makeWorkspace($record, $private);
            }
            if ($action === 'copy') {
                $this->stageCopy($record, $private);
            }
            if ($this->inventory($source, managerEntry($source), $action === 'copy')[0] !== $plan) {
                throw new JobError('fm_source_changed', 'اعضای مبدأ هنگام عملیات تغییر کردند.');
            }
            $this->checkTime();
            $record['phase'] = 'ready';
            FileManagerState::write($record);
            $this->publish($record, $private);
            return $this->finish($record, $private);
        } catch (Throwable $failure) {
            if ($record === null || $private === null) {
                throw $failure;
            }
            $reason = $failure instanceof JobError ? $failure->reason : 'fm_operation';
            if (in_array($record['phase'], ['prepared', 'staging'], true)) {
                try {
                    $this->cleanup($record, $private, true);
                    return $this->recordResult($record, 'failed', $reason, $failure instanceof JobError
                        ? $failure->getMessage() : 'عملیات فایل کامل نشد.');
                } catch (Throwable $cleanupFailure) {
                    $reason = 'fm_cleanup';
                }
            }
            if ($reason === 'fm_publish') {
                try {
                    return $this->finish($record, $private);
                } catch (Throwable $unresolved) {
                    // Keep the reservation when we cannot prove what changed.
                }
            }
            $result = $this->result($record, 'recovery_required', $reason, $failure instanceof JobError
                ? $failure->getMessage() : $this->needsRecovery()->getMessage(), $private);
            FileManagerState::auditOutcome($record, $result);
            return $result;
        } finally {
            LockManager::release($lock);
        }
    }

    public function createDirectory(string $path): array
    {
        $parts = explode('/', FileManagerState::relative($path));
        if ($path === '' || count($parts) > 24) {
            throw new JobError('fm_mkdir', 'مسیر پوشه یا تعداد سطح‌ها معتبر نیست.', 422);
        }
        $lock = LockManager::require('download-tree');
        $created = [];
        $record = ['id'=>bin2hex(random_bytes(16)), 'action'=>'mkdir', 'source'=>'', 'destination'=>$path, 'started_at'=>time()];
        try {
            if (FileManagerState::pending() !== null) {
                throw $this->needsRecovery();
            }
            FileOperationQueue::assertAvailable($path);
            FileManagerState::root();
            $this->checkJobs('mkdir', $path, null);
            $current = '';
            foreach ($parts as $index => $part) {
                $this->checkTime();
                $parent = managerEntry($current);
                $current = $current === '' ? $part : $current . '/' . $part;
                $entry = managerEntry($current, true);
                if ($entry !== null) {
                    if ($index === count($parts) - 1 || ($entry['mode'] & 0170000) !== 0040000) {
                        throw new JobError('fm_exists', 'نام مقصد از قبل وجود دارد.');
                    }
                    continue;
                }
                $parentPath = getParentRelativePath($current);
                $full = fullPathFromRelative($current);
                if (!FileManagerState::matches(managerEntry($parentPath), FileManagerState::identity($parent)) || !@mkdir($full, 0755)) {
                    throw new JobError('fm_mkdir', 'ایجاد پوشه انجام نشد. دسترسی یا مقصد را بررسی کنید.', 409);
                }
                $created[] = $current;
                managerEntry($current);
                ProgressManager::syncDirectory(dirname($full));
            }
            $result = ['status'=>'success', 'message'=>'پوشه ایجاد شد.', 'created'=>$created];
        } catch (JobError $failure) {
            if ($created === []) {
                throw $failure;
            }
            $result = ['status'=>'partial', 'reason'=>$failure->reason, 'message'=>'ساخت همهٔ سطح‌ها انجام نشد. پوشه‌های ایجادشده حفظ شدند.', 'created'=>$created];
        } finally {
            if (isset($result)) {
                FileManagerState::auditOutcome($record, $result + ['finished_at'=>time()]);
            }
            LockManager::release($lock);
        }
        return $result + ['operation_id'=>$record['id']];
    }

    public function recover(string $operation): array
    {
        $lock = LockManager::require('download-tree');
        $this->lockedAt = hrtime(true);
        try {
            $record = FileManagerState::pending();
            if ($record === null || !hash_equals($record['id'], $operation)) {
                throw new JobError('fm_stale', 'رکورد بازیابی تغییر کرده است. صفحه را تازه‌سازی کنید.');
            }
            $private = FileManagerState::root();
            try {
                if (in_array($record['phase'], ['prepared', 'staging'], true)) {
                    $this->cleanup($record, $private, true);
                    return $this->recordResult($record, 'failed', 'fm_aborted', 'عملیات پیش از انتشار متوقف شد. فایل‌های مبدأ حفظ شدند.');
                }
                return $this->finish($record, $private);
            } catch (JobError $failure) {
                return $this->result($record, 'recovery_required', $failure->reason, $failure->getMessage(), $private);
            }
        } finally {
            LockManager::release($lock);
        }
    }

    private function preflightVolume(string $action, ?string $destination, array $entry, string $private): void
    {
        $privateDevice = FileManagerState::stat($private)['dev'] ?? null;
        $destinationDevice = $destination === null ? $privateDevice : $this->targetParent($destination, false)['dev'];
        if ($destinationDevice === null || $destinationDevice !== ($action === 'copy' ? $privateDevice : $entry['dev'])) {
            throw new JobError('fm_cross_volume', 'این عملیات به فضای خصوصی و مقصد روی فایل‌سیستم سازگار نیاز دارد.', 422);
        }
        if ($destination !== null && (FileManagerState::stat(fullPathFromRelative($destination)) !== null
                || is_link(fullPathFromRelative($destination)))) {
            throw new JobError('fm_exists', 'نام مقصد از قبل وجود دارد.');
        }
    }

    private function targetParent(string $destination, bool $create): array
    {
        $parent = getParentRelativePath($destination);
        $partial = '';
        $existing = managerEntry('');
        foreach ($parent === '' ? [] : explode('/', $parent) as $component) {
            $relative = $partial === '' ? $component : $partial . '/' . $component;
            $entry = managerEntry($relative, true);
            if ($entry === null) {
                if (!$create) {
                    break;
                }
                $this->checkTime();
                if (!@mkdir(fullPathFromRelative($relative), 0755)) {
                    throw new JobError('fm_parent', 'ساخت پوشهٔ مقصد امکان‌پذیر نیست.');
                }
                $entry = managerEntry($relative);
            }
            if (($entry['mode'] & 0170000) !== 0040000) {
                throw new JobError('fm_parent', 'مسیر مقصد شامل عضوی به‌جز پوشه است.');
            }
            $partial = $relative;
            $existing = $entry;
        }
        return $existing;
    }

    private function inventory(string $source, array $entry, bool $copy): array
    {
        $full = fullPathFromRelative($source);
        $plan = [];
        $bytes = 0;
        $this->walk($full, '', $entry, $entry['dev'], $plan, $bytes, $copy);
        return [$plan, $bytes];
    }

    private function walk(string $full, string $relative, array $entry, int $device, array &$plan, int &$bytes, bool $copy): void
    {
        $this->checkTime();
        if (count($plan) >= FileManagerState::MAX_ENTRIES || strlen($relative) > 1000 || substr_count($relative, '/') >= 32) {
            throw new JobError('fm_limit', 'تعداد اعضا یا عمق پوشه از حد عملیات وب بیشتر است.', 422);
        }
        managerSafeEntry($full, $entry, $device);
        $id = FileManagerState::identity($entry);
        $plan[] = ['path' => $relative, 'identity' => $id, 'ctime' => $entry['ctime']];
        if ($id[2] === 0100000) {
            if ($id[3] > PHP_INT_MAX - $bytes) {
                throw new JobError('fm_limit', 'مجموع حجم فایل‌ها از محدودهٔ ایمن خارج است.', 422);
            }
            $bytes += $id[3];
            if ($copy && $bytes > self::MAX_COPY_BYTES) {
                throw new JobError('fm_copy_limit', 'حجم کپی از سقف ۱۹۲ MiB عملیات وب بیشتر است.', 413);
            }
            return;
        }
        $handle = @opendir($full);
        if ($handle === false) {
            throw new JobError('fm_unreadable', 'خواندن یکی از پوشه‌ها امکان‌پذیر نیست.', 403);
        }
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (!valid_component($name)) {
                    throw new JobError('fm_protected', 'پوشه عضو محافظت‌شده دارد. فایل‌های مجاز را جدا مدیریت کنید.');
                }
                $child = $full . '/' . $name;
                $current = FileManagerState::stat($child);
                if ($current === null) {
                    throw new JobError('fm_source_changed', 'یک عضو مبدأ هنگام بررسی تغییر کرد.');
                }
                $this->walk($child, $relative === '' ? $name : $relative . '/' . $name, $current, $device, $plan, $bytes, $copy);
            }
        } finally {
            closedir($handle);
        }
        if (!FileManagerState::matches(FileManagerState::stat($full), $id)) {
            throw new JobError('fm_source_changed', 'هویت پوشه هنگام بررسی تغییر کرد.');
        }
    }

    private function makeWorkspace(array &$record, string $private): void
    {
        $path = $this->workspace($record, $private);
        if (!@mkdir($path, 0700) || ($entry = FileManagerState::stat($path)) === null || !managerCanonical($path)) {
            throw new JobError('fm_stage', 'فضای موقت خصوصی قابل ایجاد نیست.', 507);
        }
        $record['workspace'] = FileManagerState::identity($entry);
        $record['phase'] = 'staging';
        FileManagerState::write($record);
        $this->point('after_workspace');
    }

    private function stageCopy(array &$record, string $private): void
    {
        if (!function_exists('fsync') || !function_exists('link')) {
            throw new JobError('fm_capability', 'کپی ایمن به fsync و Hard Link نیاز دارد.', 503);
        }
        $payload = $this->workspace($record, $private) . '/payload';
        foreach ($record['plan'] as $index => $item) {
            $this->checkTime();
            $suffix = $item['path'] === '' ? '' : '/' . $item['path'];
            if ($item['identity'][2] === 0040000) {
                if (!@mkdir($payload . $suffix, 0755)) {
                    throw new JobError('fm_stage', 'ساخت پوشهٔ موقت مقدور نیست.', 507);
                }
                $this->rememberStage($record, $index, FileManagerState::stat($payload . $suffix));
                continue;
            }
            $this->copyFile($record, $index, $record['source'] . $suffix, $payload . $suffix, $item);
        }
        $entry = FileManagerState::stat($payload);
        if ($entry === null) {
            throw new JobError('fm_stage', 'فایل موقت کپی کامل نیست.', 507);
        }
        $record['payload'] = FileManagerState::identity($entry);
        foreach (array_reverse($record['plan']) as $row) {
            if ($row['identity'][2] === 0040000) {
                $this->checkTime();
                ProgressManager::syncDirectory($payload . ($row['path'] === '' ? '' : '/' . $row['path']));
            }
        }
        ProgressManager::syncDirectory(dirname($payload));
    }

    private function rememberStage(array &$record, int $index, ?array $entry): void
    {
        if ($entry === null || $entry['ino'] === 0 || $entry['dev'] !== $record['workspace'][0]) {
            throw new JobError('fm_stage', 'هویت فایل موقت قابل تأیید نیست.', 503);
        }
        $record['staged'][$index] = array_slice(FileManagerState::identity($entry), 0, 3);
        FileManagerState::write($record);
    }

    private function copyFile(array &$record, int $index, string $source, string $destination, array $item): void
    {
        $in = managerOpenFile($source, $item['identity']);
        $out = false;
        $warning = '';
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        }, E_WARNING);
        try {
            $out = open_private_file($destination, 'x+b');
            if ($out === false) {
                throw $this->writeProblem($warning);
            }
            $opened = fstat($out);
            $this->rememberStage($record, $index, $opened === false ? null : $opened);
            $this->point('after_temporary');
            $remaining = $item['identity'][3];
            while ($remaining > 0) {
                $this->checkTime();
                $this->point('during_copy');
                $block = @fread($in, min(self::BLOCK, $remaining));
                if ($block === false || $block === '') {
                    throw new JobError('fm_read', 'خواندن فایل مبدأ کامل نشد.', 409);
                }
                if (@fwrite($out, $block) !== strlen($block)) {
                    throw $this->writeProblem($warning);
                }
                $remaining -= strlen($block);
            }
            $this->point('after_copy');
            $this->point('before_fsync');
            if ((PHP_OS_FAMILY !== 'Windows' && !@chmod($destination, 0644)) || !@fflush($out) || !@fsync($out)) {
                throw $this->writeProblem($warning);
            }
            $this->point('after_fsync');
            $after = fstat($in);
            if ($after === false || $after['ctime'] !== $item['ctime'] || !FileManagerState::matches($after, $item['identity'])
                || !FileManagerState::matches(managerEntry($source), $item['identity'])) {
                throw new JobError('fm_source_changed', 'هویت یا اندازهٔ فایل مبدأ تغییر کرد.');
            }
        } finally {
            restore_error_handler();
            fclose($in);
            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    private function writeProblem(string $warning): JobError
    {
        return match (true) {
            (bool)preg_match('/quota|edquot|errno=122/i', $warning) => new JobError('fm_quota', 'سهمیهٔ فضای حساب هنگام نوشتن تمام شد.', 507),
            (bool)preg_match('/no space|disk full|enospc|errno=28/i', $warning) => new JobError('fm_space', 'فضای نوشتن هنگام کپی تمام شد.', 507),
            (bool)preg_match('/permission denied|access is denied|errno=13/i', $warning) => new JobError('fm_permission', 'دسترسی لازم برای نوشتن فایل داده نشد.', 403),
            default => new JobError('fm_write', 'نوشتن یا تثبیت فایل کامل نشد. دسترسی، فضای آزاد و سهمیه را بررسی کنید.', 507),
        };
    }

    private function publish(array $record, string $private): void
    {
        $source = fullPathFromRelative($record['source']);
        $from = $record['action'] === 'copy' ? $this->workspace($record, $private) . '/payload' : $source;
        $identity = $record['payload'] ?? $record['plan'][0]['identity'];
        if (!FileManagerState::matches(FileManagerState::stat($from), $identity) || !managerCanonical($from)) {
            throw new JobError('fm_source_changed', 'هویت مبدأ انتشار تغییر کرد.');
        }
        $this->point('before_destination');
        if ($record['destination'] === null) {
            $to = $this->workspace($record, $private) . '/payload';
            $this->point('before_publish');
            $this->assertWorkspace($record, dirname($to));
            $this->checkPublicationSource($from, $identity);
            $ok = FileManagerState::stat($to) === null && !is_link($to)
                && ($identity[2] === 0040000 ? @rename($from, $to) : @link($from, $to));
        } else {
            $parent = getParentRelativePath($record['destination']);
            $parents = $this->targetParent($record['destination'], true);
            $to = fullPathFromRelative($record['destination']);
            $this->point('before_publish');
            if ($record['action'] === 'copy') {
                $this->checkStagedTree($record, $from);
            }
            if (!FileManagerState::matches(managerEntry($parent), FileManagerState::identity($parents))) {
                throw new JobError('fm_parent_changed', 'پوشهٔ مقصد هنگام انتشار تغییر کرد.');
            }
            $this->checkPublicationSource($from, $identity);
            $ok = FileManagerState::stat($to) === null && !is_link($to) && ($identity[2] === 0040000
                ? $this->publishDirectory($from, $to) : @link($from, $to));
        }
        if (!$ok) {
            throw new JobError('fm_publish', 'انتشار یا جداسازی کامل نشد. نتیجه را از بخش بازیابی بررسی کنید.');
        }
        $this->point('after_publish');
        ProgressManager::syncDirectory(dirname($from));
        ProgressManager::syncDirectory(dirname($to));
    }

    private function checkPublicationSource(string $path, array $identity): void
    {
        $this->checkTime();
        if (!FileManagerState::matches(FileManagerState::stat($path), $identity) || !managerCanonical($path)) {
            throw new JobError('fm_source_changed', 'هویت مبدأ انتشار تغییر کرد.');
        }
    }

    private function checkStagedTree(array $record, string $payload): void
    {
        $expected = array_fill_keys(array_column($record['plan'], 'path'), true);
        foreach ($record['plan'] as $index => $item) {
            $this->checkTime();
            $suffix = $item['path'] === '' ? '' : '/' . $item['path'];
            $path = $payload . $suffix;
            $entry = FileManagerState::stat($path);
            if ($entry === null || !managerCanonical($path)
                || array_slice(FileManagerState::identity($entry), 0, 3) !== ($record['staged'][$index] ?? null)) {
                throw new JobError('fm_stage_changed', 'هویت یکی از اعضای موقت تغییر کرد.');
            }
            if ($item['identity'][2] === 0100000) {
                if ($entry['size'] !== $item['identity'][3] || $entry['nlink'] !== 1) {
                    throw new JobError('fm_stage_changed', 'اندازه یا مالکیت یکی از فایل‌های موقت تغییر کرد.');
                }
                continue;
            }
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $child) {
                $name = $suffix === '' ? $child->getFilename() : substr($suffix, 1) . '/' . $child->getFilename();
                if (!isset($expected[$name])) {
                    throw new JobError('fm_stage_changed', 'عضوی خارج از برنامه در فضای موقت پیدا شد.');
                }
            }
        }
    }

    private function finish(array $record, string $private): array
    {
        $copy = $record['action'] === 'copy';
        $delete = $record['action'] === 'delete';
        $source = $this->recordEntry($record['source']);
        $sourceIdentity = $record['plan'][0]['identity'];
        $workspace = $this->workspace($record, $private);
        if ($delete) {
            $payload = $workspace . '/payload';
            $target = FileManagerState::stat($payload);
            $done = ($target !== null && managerCanonical($payload) && FileManagerState::matches($target, $sourceIdentity))
                || ($target === null && $record['phase'] === 'committed');
        } else {
            $target = $this->recordEntry($record['destination']);
            $done = FileManagerState::matches($target, $copy ? ($record['payload'] ?? []) : $sourceIdentity);
        }
        if (!$done) {
            if ($record['phase'] === 'ready' && FileManagerState::matches($source, $sourceIdentity) && (!$delete || $target === null)) {
                $this->cleanup($record, $private, true);
                return $this->recordResult($record, 'failed', 'fm_unpublished', 'مقصد این عملیات منتشر نشد. فایل مبدأ دست‌نخورده باقی ماند.');
            }
            throw $this->needsRecovery();
        }
        if (!$copy && $source !== null) {
            if ($sourceIdentity[2] !== 0100000 || !FileManagerState::matches($source, $sourceIdentity)
                || $source['nlink'] !== 2 || ($target['nlink'] ?? null) !== 2) {
                throw $this->needsRecovery();
            }
            $this->point('before_unlink');
            $file = fullPathFromRelative($record['source']);
            $namedTarget = $delete ? FileManagerState::stat($payload) : $this->recordEntry($record['destination']);
            if (!FileManagerState::matches($namedTarget, $sourceIdentity)
                || !FileManagerState::matches($this->recordEntry($record['source']), $sourceIdentity) || !@unlink($file)) {
                throw new JobError('fm_unlink', 'نسخهٔ دوم ایجاد شده و فایل مبدأ هنوز باقی است. حذف مبدأ نیازمند بازیابی است.');
            }
            $this->point('after_unlink');
            ProgressManager::syncDirectory(dirname($file));
        }
        if ($record['phase'] !== 'committed') {
            $record['phase'] = 'committed';
            FileManagerState::write($record);
        }
        $this->point('before_metadata');
        $this->updateHistory($record);
        $this->point('after_metadata');
        $this->cleanup($record, $private, false);
        return $this->recordResult($record, 'success', null, match ($record['action']) {
            'copy' => 'کپی با موفقیت انجام شد.', 'move' => 'انتقال با موفقیت انجام شد.',
            'rename' => 'تغییر نام با موفقیت انجام شد.', default => 'حذف با موفقیت انجام شد.',
        });
    }

    private function recordEntry(string $path): ?array
    {
        try {
            return managerEntry($path, true, true);
        } catch (JobError $failure) {
            if ($failure->reason === 'fm_missing') {
                return null;
            }
            throw $failure;
        }
    }

    private function cleanup(array $record, string $private, bool $aborted): void
    {
        $directory = $this->workspace($record, $private);
        if (FileManagerState::stat($directory) === null && !is_link($directory)) {
            return;
        }
        $this->assertWorkspace($record, $directory);
        $payload = $directory . '/payload';
        $this->point('before_cleanup');
        foreach (array_reverse($record['plan'], true) as $index => $item) {
            $this->checkTime();
            $path = $payload . ($item['path'] === '' ? '' : '/' . $item['path']);
            $entry = FileManagerState::stat($path);
            if ($entry === null && !is_link($path)) {
                continue;
            }
            $directoryEntry = $item['identity'][2] === 0040000;
            if ($entry === null || !managerCanonical($path) || $entry['dev'] !== $record['workspace'][0]
                || ($entry['mode'] & 0170000) !== $item['identity'][2]
                || ($record['action'] === 'delete' && ($aborted || !FileManagerState::matches($entry, $item['identity'])))
                || ($record['action'] === 'copy' && (array_slice(FileManagerState::identity($entry), 0, 3) !== ($record['staged'][$index] ?? null)
                    || (!$directoryEntry && $entry['nlink'] > ($aborted ? 1 : 2))))) {
                throw new JobError('fm_cleanup', 'مالکیت یکی از فایل‌های باقی‌مانده قابل تأیید نیست. آن فایل حفظ شد.');
            }
            $this->point('during_cleanup');
            $named = FileManagerState::stat($path);
            if ($named === null || array_slice(FileManagerState::identity($named), 0, 3) !== array_slice(FileManagerState::identity($entry), 0, 3)) {
                throw $this->needsRecovery();
            }
            if (!($directoryEntry ? @rmdir($path) : @unlink($path))) {
                throw new JobError('fm_cleanup', 'پاک‌سازی بخشی از عملیات انجام نشد. بازیابی را تکرار کنید.');
            }
        }
        if (!@rmdir($directory)) {
            throw new JobError('fm_cleanup', 'پوشهٔ موقت هنوز عضو دارد. دادهٔ ناشناس حفظ شد.');
        }
        ProgressManager::syncDirectory($private);
    }

    public function checkJobs(string $action, string $source, ?string $destination, array $additionalPaths = []): array
    {
        $history = [];
        $paths = $destination === null ? [$source, ...$additionalPaths] : [$source, $destination, ...$additionalPaths];
        foreach ($this->progress->ids() as $uid) {
            $this->checkTime();
            $job = $this->progress->read($uid);
            if ($job === null || $job['status'] === 'deleted_partial') {
                continue;
            }
            $published = $job['status'] === 'completed';
            $location = isset($job['managed_publication']) ? ($job['managed_publication']['location'] ?? null) : $job;
            if ($location === null) {
                continue;
            }
            $jobPath = $location['dir'] === '' ? $location['file'] : $location['dir'] . '/' . $location['file'];
            if (!$published) {
                foreach ($paths as $path) {
                    if (FileManagerState::overlap($path, $jobPath)) {
                        throw new JobError('fm_job_conflict', 'این مسیر به یک دانلود ناتمام یا قابل بازیابی اختصاص دارد.');
                    }
                }
            }
            if (!$published || $action === 'copy' || !FileManagerState::within($source, $jobPath)) {
                continue;
            }
            $existing = $this->recordEntry($jobPath);
            if ($existing === null) {
                continue;
            }
            if ($location === $job) {
                $key = $this->progress->destinationKey(fullPathFromRelative($jobPath));
                if (!$this->progress->matchesClaim($job, $this->progress->readClaim($key))) {
                    continue;
                }
            }
            $expected = isset($job['managed_publication']) ? $location['identity'] : ($job['publication_intent'] ?? null);
            $current = ProgressManager::publicationIdentity($existing);
            if ($expected !== null && $expected !== $current) {
                continue;
            }
            if (count($history) >= 120) {
                throw new JobError('fm_history_limit', 'تعداد رکوردهای دانلود این عملیات از حد ایمن بیشتر است.', 422);
            }
            $history[] = ['uid' => $uid, 'instance' => $job['instance'] ?? null, 'path' => $jobPath, 'identity' => $current];
        }
        return $history;
    }

    private function updateHistory(array $record): void
    {
        foreach ($record['history'] as $reference) {
            $job = $this->progress->read($reference['uid']);
            if ($job === null || $job['status'] !== 'completed' || ($job['instance'] ?? null) !== $reference['instance']) {
                continue;
            }
            $location = null;
            if ($record['destination'] !== null) {
                $tail = array_slice(explode('/', $reference['path']), substr_count($record['source'], '/') + 1);
                $path = $tail === [] ? $record['destination'] : $record['destination'] . '/' . implode('/', $tail);
                $entry = $this->recordEntry($path);
                if ($entry === null || ProgressManager::publicationIdentity($entry) !== $reference['identity']) {
                    throw $this->needsRecovery();
                }
                $location = ['dir' => getParentRelativePath($path), 'file' => basename($path), 'identity' => $reference['identity']];
            }
            if (($job['managed_publication']['operation'] ?? null) !== $record['id']) {
                $job['managed_publication'] = ['operation' => $record['id'], 'location' => $location];
                $this->progress->writeJson($this->progress->jobPath($job['uid']), $job);
            }
            $oldKey = $this->progress->destinationKey(fullPathFromRelative($reference['path']));
            if ($this->progress->matchesClaim($job, $this->progress->readClaim($oldKey))) {
                $this->progress->unlink($this->progress->claimPath($oldKey));
            }
        }
    }

    public function requireDirectoryPublication(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || $this->noReplace !== null) {
            return;
        }
        if (PHP_OS_FAMILY === 'Linux' && class_exists(FFI::class)) {
            try {
                // PHP's portable rename can replace an existing empty directory on POSIX.
                $native = FFI::cdef('int renameat2(int, const char *, int, const char *, unsigned int);');
                $rename = [$native, 'renameat2'];
                if (is_callable($rename)) {
                    $this->noReplace = static fn(
                        int $oldFd,
                        string $source,
                        int $newFd,
                        string $target,
                        int $flags
                    ): int => $native->renameat2($oldFd, $source, $newFd, $target, $flags); // @phpstan-ignore method.notFound (FFI binds the C symbol declared by cdef.)
                    return;
                }
            } catch (Throwable $failure) {
                // This SAPI may restrict FFI, or the runtime may lack renameat2.
            }
        }
        throw new JobError('fm_directory_noreplace', self::DIRECTORY_PUBLICATION_UNAVAILABLE, 422);
    }

    public function publishDirectory(string $source, string $target): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return @rename($source, $target);
        }
        return $this->noReplace !== null && ($this->noReplace)(-100, $source, -100, $target, 1) === 0;
    }

    private function workspace(array $record, string $private): string
    {
        return $private . '/stage-' . $record['id'];
    }

    private function assertWorkspace(array $record, string $path): void
    {
        if (!isset($record['workspace']) || !managerCanonical($path)
            || !FileManagerState::matches(FileManagerState::stat($path), $record['workspace'])) {
            throw $this->needsRecovery();
        }
    }

    private function recordResult(array $record, string $status, ?string $reason, string $message): array
    {
        $result = $this->result($record, $status, $reason, $message);
        FileManagerState::complete($this->progress, $record, $result);
        return $result;
    }

    private function result(array $record, string $status, ?string $reason, string $message, ?string $private = null): array
    {
        $files = count(array_filter($record['plan'], static fn(array $item): bool => $item['identity'][2] === 0100000));
        return ['operation_id' => $record['id'], 'action' => $record['action'], 'source' => $record['source'],
            'destination' => $record['destination'], 'status' => $status, 'reason' => $reason, 'message' => $message,
            'started_at' => $record['started_at'], 'finished_at' => time(), 'planned_members' => count($record['plan']),
            'planned_files' => $files, 'planned_bytes' => $record['bytes'], 'files_succeeded' => $status === 'success' ? $files : null,
            'lock_through_result_ms' => round((hrtime(true) - $this->lockedAt) / 1e6, 3), 'php_peak_bytes' => memory_get_peak_usage(true),
            'quarantine' => $private !== null && $record['action'] === 'delete' ? $this->quarantineSummary($record, $private) : null,
            'recovery_required' => $status === 'recovery_required'];
    }

    private function quarantineSummary(array $record, string $private): ?array
    {
        $workspace = $this->workspace($record, $private);
        try {
            $this->assertWorkspace($record, $workspace);
        } catch (JobError $failure) {
            return null;
        }
        $payload = $workspace . '/payload';
        if (!FileManagerState::matches(FileManagerState::stat($payload), $record['plan'][0]['identity']) || !managerCanonical($payload)) {
            return null;
        }
        $result = ['remaining_files' => [], 'removed_files' => [], 'unverified_files' => [], 'summary_truncated' => false];
        $summaryDeadline = hrtime(true) + 2e8;
        foreach ($record['plan'] as $item) {
            if (hrtime(true) >= $summaryDeadline) {
                $result['summary_truncated'] = true;
                break;
            }
            if ($item['identity'][2] !== 0100000) {
                continue;
            }
            $path = $payload . ($item['path'] === '' ? '' : '/' . $item['path']);
            $entry = FileManagerState::stat($path);
            $category = $entry === null && !is_link($path) ? 'removed_files' : (FileManagerState::matches($entry, $item['identity'])
                && managerCanonical($path) ? 'remaining_files' : 'unverified_files');
            $result[$category][] = $item['path'] === '' ? basename($record['source']) : $item['path'];
        }
        return $result;
    }

    private function checkTime(): void
    {
        if (hrtime(true) >= $this->deadline) {
            throw new JobError('fm_time_limit', 'عملیات به سقف زمانی پردازش رسید. وضعیت بازیابی را بررسی کنید.', 503);
        }
    }

    private function point(string $name): void
    {
        if ($this->fault !== null) {
            ($this->fault)($name);
        }
    }

    private function needsRecovery(): JobError
    {
        return new JobError('fm_recovery', 'عملیات ناتمام است و ممکن است مسیر عمومی تغییر کرده باشد. وضعیت و بازیابی را در مدیریت فایل بررسی کنید.');
    }
}
