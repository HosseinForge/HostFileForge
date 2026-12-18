<?php
declare(strict_types=1);

final class Downloader
{
    private const RUNNING = ['downloading', 'verifying', 'finalizing'];
    private const ACTIVE = ['queued', 'retrying', 'downloading', 'verifying', 'finalizing'];

    private ProgressManager $progress;
    private HttpClient $http;

    public function __construct()
    {
        $this->progress = new ProgressManager();
        $this->http = new HttpClient();
    }

    public function create(string $uid, string $url, string $dir, string $file, string $sha256, bool $adopt = false): array
    {
        $url = $this->http->normalizeUrl($url);
        $dir = safe_relative_dir($dir);
        $sha256 = strtolower($sha256);
        if ($sha256 !== '' && !preg_match('/\A[a-f0-9]{64}\z/D', $sha256)) {
            throw new JobError('invalid_checksum', 'SHA-256 باید شامل ۶۴ رقم هگزادسیمال باشد.', 400);
        }
        build_file_url($dir, $file);
        $queue = LockManager::require('queue');
        $tree = $destination = null;
        try {
            if (($existing = $this->progress->read($uid)) !== null) {
                $originalUrlHash = $existing['creation_url_hash'] ?? hash('sha256', $existing['url']);
                if ($existing['file'] !== $file || $existing['dir'] !== $dir
                    || ($existing['url'] !== $url && $originalUrlHash !== hash('sha256', $url))
                    || $existing['sha256'] !== $sha256) {
                    throw new JobError('uid_conflict', 'شناسه برای دانلود دیگری استفاده شده است.');
                }
                return $this->publicJob($existing);
            }
            if (count($this->progress->ids()) >= FILMBAZ['max_jobs']) {
                throw new JobError('job_limit', 'ظرفیت صف پر است. یک دانلود قدیمی را از فهرست پاک کنید.', 429);
            }
            $tree = LockManager::require('download-tree', LOCK_SH);
            FileManagerState::reserveForDownloader($dir === '' ? $file : $dir . '/' . $file);
            $path = $this->progress->destination($dir, $file, true);
            $key = $this->progress->destinationKey($path);
            $destination = LockManager::require($key);
            $owner = $this->readClaim($key);
            if ($owner !== null && ($ownerJob = $this->progress->read($owner['uid'])) !== null
                && $this->matchesClaim($ownerJob, $owner) && $this->registeredKey($ownerJob) === $key
                && $ownerJob['status'] !== 'deleted_partial') {
                throw new JobError('destination_busy', 'این مقصد به دانلود دیگری اختصاص دارد.');
            }
            if ($this->progress->size($path) !== null) {
                throw new JobError('destination_exists', 'فایل مقصد از قبل وجود دارد.');
            }
            $legacySize = $this->progress->size($path . '.part');
            if ($legacySize !== null && !$adopt) {
                throw new JobError('legacy_partial', 'فایل ناقص بدون متادیتای معتبر حفظ شد. راهنمای مهاجرت را بررسی کنید.');
            }
            if ($adopt && ($legacySize === null || $legacySize <= 0 || $sha256 === '')) {
                throw new JobError('legacy_partial', 'پذیرش فایل قدیمی به فایل موجود و SHA-256 معتبر مبدأ نیاز دارد.');
            }
            $job = [
                'version' => 2, 'uid' => $uid, 'url' => $url, 'dir' => $dir, 'file' => $file,
                'instance' => bin2hex(random_bytes(16)), 'target_key' => $key, 'creation_url_hash' => hash('sha256', $url),
                'sha256' => $sha256, 'created_at' => time(), 'status' => 'queued', 'generation' => 1,
                'downloaded' => $adopt ? $legacySize : 0, 'total' => $adopt ? $legacySize : null,
                'identity' => null, 'attempt' => 0, 'failures' => 0,
                'next_attempt_at' => 0, 'verified' => $adopt, 'whole' => false,
                'heartbeat' => null, 'speed_bps' => 0, 'reason' => null, 'msg' => 'در صف انتقال',
            ];
            $this->progress->writeJson($this->claimPath($key), ['uid' => $uid, 'instance' => $job['instance']]);
            $this->progress->save($job);
            return $this->publicJob($job);
        } finally {
            LockManager::release($destination);
            LockManager::release($tree);
            LockManager::release($queue);
        }
    }

    public function adoptLegacy(string $uid, string $sha256): array
    {
        if (!preg_match('/\A[A-Za-z0-9]{1,80}\z/D', $uid)) {
            throw new JobError('invalid_uid', 'شناسه دانلود قدیمی نامعتبر است.', 400);
        }
        $legacyRoot = StorageInitializer::ensureRole('legacy');
        $legacy = $legacyRoot === null ? null : $this->progress->readJson($legacyRoot . '/meta_' . $uid . '.json');
        if ($legacy === null || !is_string($legacy['url'] ?? null)
            || !is_string($legacy['save_dir'] ?? null) || !is_string($legacy['file_name'] ?? null)) {
            throw new JobError('metadata', 'متادیتای قدیمی برای بازیابی قابل‌خواندن نیست.', 400);
        }
        return $this->create($uid, $legacy['url'], $legacy['save_dir'], $legacy['file_name'], $sha256, true);
    }

    public function get(string $uid): array
    {
        return $this->publicJob($this->requireJob($uid));
    }

    public function jobs(): array
    {
        $jobs = [];
        $corrupt = 0;
        foreach ($this->progress->ids() as $uid) {
            try {
                if (($job = $this->progress->read($uid)) !== null) {
                    $jobs[] = $this->publicJob($job);
                }
            } catch (JobError $e) {
                $corrupt++;
            }
        }
        usort($jobs, static fn(array $a, array $b) => $b['updated_at'] <=> $a['updated_at']);
        return ['jobs' => $jobs, 'unreadable_jobs' => $corrupt];
    }

    public function cancel(string $uid): array
    {
        return $this->requestStop($uid, 'cancel');
    }

    public function pause(string $uid): array
    {
        return $this->requestStop($uid, 'pause');
    }

    private function requestStop(string $uid, string $command): array
    {
        $job = $this->requireJob($uid);
        if (in_array($job['status'], self::ACTIVE, true)) {
            $this->progress->writeJson($this->controlPath($job, $command), [$command => true]);
            $tree = LockManager::acquire('download-tree', LOCK_SH);
            $lock = $observed = null;
            try {
                if ($tree === null) {
                    return ['status' => 'ok'];
                }
                $path = $this->progress->destination($job['dir'], $job['file']);
                $lock = LockManager::acquire($this->progress->destinationKey($path));
                $current = $lock === null ? null : $this->progress->read($uid);
                if ($current !== null && $this->sameJob($job, $current)
                    && $job['generation'] === $current['generation'] && in_array($current['status'], self::ACTIVE, true)
                    && !($current['status'] === 'finalizing' && $this->samePublishedFile($path . '.part', $path))) {
                    $current['next_attempt_at'] = 0;
                    $previous = $current['status'];
                    $this->setState($current, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
                    $observed = $current;
                }
            } finally {
                LockManager::release($lock);
                LockManager::release($tree);
                if ($observed !== null && isset($previous)) {
                    OptimizerMonitor::control($observed, $previous);
                }
            }
        }
        return ['status' => 'ok'];
    }

    public function change(string $uid, string $action, string $url = ''): array
    {
        if (!in_array($action, ['cleanup', 'delete_partial', 'resume'], true)) {
            throw new JobError('invalid_action', 'عملیات دانلود معتبر نیست.', 400);
        }
        $job = $this->requireJob($uid);
        $tree = LockManager::require('download-tree', LOCK_SH);
        $lock = $observed = null;
        try {
            $path = $this->progress->destination($job['dir'], $job['file']);
            $key = $this->progress->destinationKey($path);
            $lock = LockManager::require($key);
            $job = $this->requireLockedJob($job);
            $part = $path . '.part';
            $owns = $this->matchesClaim($job, $this->readClaim($key));
            if ($action === 'cleanup') {
                if ($job['status'] === 'completed' && $owns && $this->progress->size($part) !== null
                    && $this->samePublishedFile($part, $path)) {
                    $this->syncPublicationDirectory($part);
                    $this->progress->unlink($part);
                }
                if (!in_array($job['status'], ['completed', 'deleted_partial', 'paused', 'cancelled'], true)
                    || ($owns && $this->progress->size($part) !== null)) {
                    throw new JobError('cleanup_blocked', 'ابتدا پردازش را متوقف و فایل ناقص را تعیین تکلیف کنید.');
                }
                $this->clearControls($job);
                $this->progress->unlink($this->progress->jobPath($uid));
                if ($owns) {
                    $this->progress->unlink($this->claimPath($key));
                }
                return ['status' => 'ok'];
            }
            if (!$owns || $job['status'] === 'completed') {
                throw new JobError('job_closed', 'این دانلود پایان یافته است.');
            }
            if ($action === 'delete_partial') {
                if ($this->progress->size($path) !== null) {
                    throw new JobError('destination_exists', 'فایل نهایی وجود دارد. ابتدا وضعیت نهایی‌سازی را بررسی کنید.');
                }
                if (in_array($job['status'], ['queued', 'retrying'], true) && !$this->cancelled($job)) {
                    throw new JobError('busy', 'ابتدا دانلود را متوقف کنید.');
                }
                // Persist the intent before removing bytes. A surviving part can still be deleted again.
                $job['status'] = 'deleting_partial';
                $this->progress->save($job);
                $this->progress->unlink($part);
                $job['status'] = 'deleted_partial';
                $job['downloaded'] = 0;
                $job['total'] = $job['identity'] = null;
                $job['verified'] = false;
                $job['reason'] = null;
                unset($job['headers_approved'], $job['verified_file'], $job['publication_intent'], $job['digest_verified'],
                    $job['digest_verified_file'], $job['digest_offset'], $job['digest_file'], $job['digest_state'], $job['digest_mac']);
                $job['msg'] = 'فایل ناقص حذف شد.';
            } else {
                if ($job['status'] === 'deleted_partial' || $job['status'] === 'deleting_partial') {
                    throw new JobError('job_closed', 'برای شروع از ابتدا یک دانلود جدید بسازید.');
                }
                if ($job['status'] === 'finalizing' && !isset($job['publication_intent'])
                    && $this->samePublishedFile($part, $path) && ($partInfo = $this->progress->fileInfo($part)) !== null) {
                    $job['publication_intent'] = $this->fileFingerprint($partInfo, false);
                }
                if ($url !== '') {
                    $replacement = $this->http->normalizeUrl($url);
                    if ($replacement !== $job['url']) {
                        if ($job['verified']) {
                            throw new JobError('source_change_after_transfer', 'داده کامل است و فقط بررسی یا انتشار نیاز به تکرار دارد.');
                        }
                        $job['creation_url_hash'] ??= hash('sha256', $job['url']);
                        $job['replacement_requested'] = true;
                        $job['url'] = $replacement;
                        unset($job['range_style'], $job['transfer_mode'], $job['replacement_replay'], $job['replacement_open']);
                        if ($job['downloaded'] === 0) {
                            $job['whole'] = false;
                        }
                    }
                }
                if (in_array($job['status'], ['queued', 'retrying'], true) && !$this->cancelled($job) && $url === '') {
                    return $this->publicJob($job);
                }
                $oldGeneration = $job;
                $job['generation']++;
                $job['status'] = 'queued';
                $job['failures'] = $job['next_attempt_at'] = 0;
                $job['reason'] = null;
                $job['msg'] = 'در صف ادامه انتقال';
            }
            $this->progress->save($job);
            if (isset($oldGeneration)) {
                $this->clearControls($oldGeneration);
                $observed = $job;
            }
            return $this->publicJob($job);
        } finally {
            LockManager::release($lock);
            LockManager::release($tree);
            if ($observed !== null && isset($oldGeneration)) {
                OptimizerMonitor::control($observed, $oldGeneration['status']);
            }
        }
    }

    public function step(string $uid, ?float $workerDeadline = null): array
    {
        $job = $this->requireJob($uid);
        if (!in_array($job['status'], self::ACTIVE, true)
            || ($workerDeadline !== null && $workerDeadline <= microtime(true))) {
            return $this->publicJob($job);
        }
        $tree = LockManager::require('download-tree', LOCK_SH);
        $lock = $slot = $sample = $stopped = null;
        try {
            $this->progress->protectDownloads();
            $path = $this->progress->destination($job['dir'], $job['file']);
            $key = $this->progress->destinationKey($path);
            $lock = LockManager::require($key);
            $job = $this->requireLockedJob($job);
            if (!in_array($job['status'], self::ACTIVE, true)) {
                return $this->publicJob($job);
            }
            if (!$this->matchesClaim($job, $this->readClaim($key))) {
                throw new JobError('metadata', 'مالک مقصد مشخص نیست.', 500);
            }
            if (!$job['verified'] && $this->cancelled($job)) {
                $job['next_attempt_at'] = 0;
                $previous = $job['status'];
                $this->setState($job, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
                $stopped = $job;
                return $this->publicJob($job);
            }
            if ($job['next_attempt_at'] > time()) {
                return $this->publicJob($job);
            }
            for ($n = 0; $n < FILMBAZ['max_workers'] && $slot === null; $n++) {
                $slot = LockManager::acquire('worker:' . $n);
            }
            if ($slot === null) {
                throw new JobError('busy', 'همه جایگاه‌های انتقال مشغول‌اند.');
            }
            $started = microtime(true);
            $previousState = $job['status'];
            $monitoring = OptimizerMonitor::enabled();
            $cpuBefore = $monitoring ? OptimizerMonitor::cpuMs() : null;
            $startOffset = $job['downloaded'];
            $previousUpdate = $job['updated_at'] ?? null;
            $previousRetryAt = $job['next_attempt_at'];
            $job['worker'] = bin2hex(random_bytes(6));
            $job['attempt']++;
            $job['heartbeat'] = time();
            $job['lease_until'] = (int)ceil(min($workerDeadline ?? INF, $started + max(
                FILMBAZ['slice_seconds'], $job['verified'] ? 0 : FILMBAZ['continuous_seconds']
            )));
            $job['next_attempt_at'] = 0;
            $job['speed_bps'] = 0;
            $job['http_status'] = $job['curl_errno'] = 0;
            unset($job['range'], $job['disk_free']);
            Logger::log('worker_start', [
                'uid' => $uid, 'worker' => $job['worker'], 'offset' => $job['downloaded'], 'heartbeat' => $job['heartbeat'],
                'previous_state' => $previousState, 'lease' => 'flock',
            ]);
            try {
                if ($job['verified']) {
                    $this->publish($job, $path, $started, $workerDeadline);
                } else {
                    $this->transfer($job, $path, $started, $workerDeadline);
                }
            } catch (JobError $e) {
                if ($e->reason === 'dns') {
                    $job['curl_errno'] = CURLE_COULDNT_RESOLVE_HOST;
                    $this->retry($job, 'dns');
                } else {
                    $this->setState($job, 'paused', $e->getMessage(), $e->reason);
                }
            } catch (Throwable $e) {
                $this->setState($job, 'paused', 'خطای داخلی پردازش انتقال.', 'internal');
                error_log('HostFileForge transfer failed with ' . get_class($e));
            } finally {
                $fields = [
                    'uid' => $uid, 'worker' => $job['worker'], 'state' => $job['status'],
                    'previous_state' => $previousState, 'lease' => 'flock',
                    'transfer_mode' => $job['transfer_mode'] ?? null,
                    'integrity' => $this->integrity($job)['source_sha256'], 'publication' => $this->publicationState($job),
                    'lease_until' => $job['lease_until'],
                    'attempt' => $job['attempt'], 'retry_count' => $job['failures'],
                    'offset' => $job['offset'] ?? $job['downloaded'], 'downloaded' => $job['downloaded'],
                    'digest_offset' => $job['digest_offset'] ?? null,
                    'total' => $job['total'], 'http' => $job['http_status'], 'curl_errno' => $job['curl_errno'],
                    'curl_message' => curl_strerror($job['curl_errno']), 'reason' => $job['reason'],
                    'range' => $job['range'] ?? null, 'validator_type' => $job['identity']['kind'] ?? null,
                    'validator_hash' => isset($job['identity']['validator']) ? hash('sha256', $job['identity']['validator']) : null,
                    'heartbeat' => $job['heartbeat'], 'disk_free' => $job['disk_free'] ?? null,
                    'next_attempt_at' => $job['next_attempt_at'], 'elapsed_ms' => (int)((microtime(true) - $started) * 1000),
                    'speed_bps' => $job['speed_bps'], 'peak_memory' => memory_get_peak_usage(true),
                    'php' => PHP_VERSION, 'architecture' => PHP_INT_SIZE * 8, 'sapi' => PHP_SAPI,
                    'curl' => curl_version()['version'],
                ];
                Logger::log('transfer_step', $fields);
                if ($monitoring) {
                    $cpuAfter = $cpuBefore === null ? null : OptimizerMonitor::cpuMs();
                    $metrics = Logger::measured();
                    $bytes = max(0, $job['downloaded'] - $startOffset);
                    $networkMs = $metrics['network_ms'] ?? 0;
                    $sample = [
                        'uid' => $uid, 'instance' => $job['instance'] ?? null,
                        'state' => $fields['state'], 'previous_state' => $previousState,
                        'start_offset' => $startOffset, 'bytes_written' => $bytes,
                        'speed_bps' => $networkMs >= 1 && $bytes > 0 ? $bytes * 1000 / $networkMs : null,
                        'execution' => $workerDeadline !== null && defined('FILMBAZ_CRON') && FILMBAZ_CRON === true
                            ? 'cron' : (PHP_SAPI === 'cli' ? 'cli' : 'web'),
                        'queue_ms' => $job['attempt'] === 1 ? max(0, ($started - $job['created_at']) * 1000) : null,
                        'between_steps_ms' => $previousUpdate !== null && $job['attempt'] > 1
                            ? max(0, ($started - $previousUpdate) * 1000) : null,
                        'retry_wait_ms' => $previousRetryAt > 0 && $previousUpdate !== null
                            ? max(0, ($started - $previousUpdate) * 1000) : null,
                        'cpu_ms' => $cpuAfter !== null && $cpuBefore !== null ? max(0, $cpuAfter - $cpuBefore) : null,
                    ] + $metrics + array_intersect_key($fields, array_flip([
                        'transfer_mode', 'attempt', 'retry_count', 'downloaded', 'total', 'http', 'curl_errno',
                        'reason', 'validator_type', 'elapsed_ms', 'peak_memory',
                    ]));
                }
            }
            return $this->publicJob($job, false);
        } finally {
            LockManager::release($slot);
            LockManager::release($lock);
            LockManager::release($tree);
            if ($sample !== null) {
                OptimizerMonitor::record('step', $sample, $job['url']);
            }
            if ($stopped !== null && isset($previous)) {
                OptimizerMonitor::control($stopped, $previous);
            }
        }
    }

    public function filename(string $url): string
    {
        $url = $this->http->normalizeUrl($url);
        $name = '';
        $effective = $url;
        $deadline = microtime(true) + FILMBAZ['connect_seconds'];
        $headersOnly = static function (int $status, array $headers, string $effectiveUrl) use (&$name, &$effective): bool {
                $effective = $effectiveUrl;
                $disposition = HttpClient::single($headers, 'content-disposition') ?? '';
                if ($status >= 200 && $status < 300) {
                    if (preg_match("/filename\\*\\s*=\\s*UTF-8'[^']*'([^;]+)/i", $disposition, $match)) {
                        $candidate = rawurldecode(trim($match[1]));
                    } elseif (preg_match('/filename\s*=\s*(?:"([^"]+)"|([^;]+))/i', $disposition, $match)) {
                        $candidate = trim($match[1] !== '' ? $match[1] : $match[2]);
                    }
                    if (isset($candidate) && valid_media_name($candidate)) {
                        $name = $candidate;
                    }
                }
                return false; // Stop at the headers; never accept a response body.
            };
        $this->http->request($url, $deadline, $headersOnly, static fn() => false, static fn() => false, head: true);
        if ($name === '' && microtime(true) < $deadline) {
            $this->http->request($url, $deadline, $headersOnly, static fn() => false, static fn() => false, range: [0, 0]);
        }
        if ($name !== '') {
            return $name;
        }
        $fallback = rawurldecode(basename((string)parse_url($effective, PHP_URL_PATH)));
        return valid_media_name($fallback) ? $fallback : '';
    }

    private function transfer(array &$job, string $final, float $started, ?float $workerDeadline = null): void
    {
        $part = $final . '.part';
        if ($this->progress->size($final) !== null) {
            throw new JobError('destination_exists', 'فایل مقصد از قبل وجود دارد.');
        }
        $size = $this->progress->size($part);
        $offset = $job['offset'] = $job['downloaded'];
        if (($size ?? 0) < $offset || ($size !== null && $offset === 0 && $job['identity'] === null && $size > 0
                && !($job['headers_approved'] ?? false))) {
            throw new JobError('integrity', 'اندازه فایل ناقص با آخرین ثبت معتبر هم‌خوانی ندارد.');
        }
        if ($offset > 0 && $job['identity'] === null) {
            if ($this->allowReplay($job)) {
                $job['replacement_replay'] = true;
            } else {
                throw new JobError('no_validator', 'مبدأ شناسه معتبر برای ادامه انتقال ارائه نکرده است. فایل ناقص حفظ شد.');
            }
        }
        if ($offset > 0 && ($job['replacement_replay'] ?? false)) {
            if (!$this->allowReplay($job)) {
                throw new JobError('source_changed', 'ادامه با نشانی جایگزین به SHA-256 مورد اعتماد نیاز دارد.');
            }
            $this->replayReplacement($job, $final, $started, $workerDeadline);
            return;
        }
        $handle = null;
        $written = $offset;
        $lastData = $lastCheckpoint = microtime(true);
        $sliceDeadline = min($workerDeadline ?? INF, $started + FILMBAZ['slice_seconds']);
        $continuousDeadline = min($workerDeadline ?? INF, $started + max(FILMBAZ['slice_seconds'], FILMBAZ['continuous_seconds']));
        $abortReason = null;
        $decision = null;
        $segment = ['length' => null, 'partial' => false];
        $prefix = '';
        $pending = '';
        $sniffed = $offset !== 0;
        $style = $job['range_style'] ?? (($job['whole'] ?? false) ? 'whole' : 'bounded');
        if ($style === 'whole' && $offset > 0) {
            $style = 'open';
        }
        $deadline = $style === 'whole' ? $continuousDeadline : $sliceDeadline;
        $job['transfer_mode'] = match ($style) {
            'open' => 'open', 'whole' => 'continuous', default => 'segmented',
        };
        $chunk = FILMBAZ['chunk_bytes'];
        $requestedEnd = min(FILMBAZ['max_bytes'] - 1, $offset + $chunk - 1);
        $range = match ($style) {
            'whole' => null, 'open' => [$offset, null], default => [$offset, max($offset, $requestedEnd)],
        };
        $this->setState($job, 'downloading', 'در حال دریافت فایل');
        $abort = $this->transferAbort($job, $deadline, $lastData, $abortReason);
        $checkpoint = function () use (&$handle, &$job, &$written, &$lastCheckpoint, $offset, $started): void {
            $checkpointStarted = hrtime(true);
            Logger::metric('checkpoint_count', 1);
            try {
                if (!$this->syncTransferFile($handle)) {
                    throw new JobError('storage_flush', 'همگام‌سازی فایل با دیسک انجام نشد.');
                }
                $job['heartbeat'] = time();
                $job['downloaded'] = $written;
                $job['speed_bps'] = (int)(($written - $offset) / max(microtime(true) - $started, 0.001));
                $this->progress->save($job);
                $lastCheckpoint = microtime(true);
            } finally {
                Logger::metric('checkpoint_ms', (hrtime(true) - $checkpointStarted) / 1e6);
            }
        };
        $store = function ($file, string $data, ?int $segmentLength) use (
            &$written, &$job, &$lastCheckpoint, $checkpoint, $offset
        ): void {
            if (!is_resource($file)) {
                throw new JobError('invalid_response', 'بدنه پاسخ بدون پذیرش هدرها دریافت شد.');
            }
            $length = strlen($data);
            if ($length > FILMBAZ['max_bytes'] - $written
                || ($segmentLength !== null && $length > $segmentLength - ($written - $offset))) {
                throw new JobError('integrity', 'حجم پاسخ از اندازه مجاز بیشتر است.');
            }
            for ($position = 0; $position < $length; $position += $count) {
                $count = @fwrite($file, substr($data, $position));
                if ($count === false || $count === 0) {
                    if ($written > $job['downloaded']) {
                        $checkpoint();
                    }
                    throw new JobError('storage_write', 'نوشتن روی دیسک انجام نشد. فضا، سهمیه و مجوزها را بررسی کنید.');
                }
                $written += $count;
            }
            if ($written - $job['downloaded'] >= FILMBAZ['checkpoint_bytes']
                || microtime(true) - $lastCheckpoint >= FILMBAZ['checkpoint_seconds']) {
                $checkpoint();
            }
        };

        try {
            $result = $this->http->request($job['url'], $continuousDeadline,
                function (int $status, array $headers, string $url, string $version) use (
                    &$job, &$decision, &$handle, &$segment, &$lastData, &$deadline,
                    $continuousDeadline, $offset, $part, $size, $range, $abort
                ): bool {
                    $job['http_status'] = $status;
                    if ($abort()) {
                        return false;
                    }
                    $segment = $this->validateResponse($job, $status, $headers, $url, $version, $offset, $range)
                        + ['length' => null, 'partial' => false];
                    $decision = $segment['decision'];
                    if ($decision !== 'accept') {
                        return false;
                    }
                    $mode = $job['transfer_mode'];
                    if ($offset === 0 && ($status === 200 || $segment['identity'] === null)) {
                        $deadline = $continuousDeadline;
                        $job['transfer_mode'] = 'continuous';
                    }
                    $free = @disk_free_space(dirname($part));
                    $job['disk_free'] = $free === false ? null : (int)$free;
                    $needed = $segment['total'] === null ? 0 : $segment['total'] - $offset;
                    if ($free !== false && $free < $needed + FILMBAZ['reserve_bytes']) {
                        throw new JobError('storage_space', 'فضای آزاد مقصد برای ادامه انتقال کافی نیست.');
                    }
                    if (!($job['headers_approved'] ?? false) || $job['total'] !== $segment['total']
                        || $job['identity'] !== $segment['identity'] || $mode !== $job['transfer_mode']
                        || isset($job['replacement_requested']) || isset($job['replacement_replay'])
                        || isset($job['replacement_open'])) {
                        $job['total'] = $segment['total'];
                        $job['identity'] = $segment['identity'];
                        $job['headers_approved'] = true;
                        unset($job['replacement_requested'], $job['replacement_replay'], $job['replacement_open']);
                        $this->progress->save($job); // Commit a new representation before allowing any bytes onto disk.
                    }
                    $handle = $this->openPrivatePartial($part, $size === null);
                    if ($size === null) {
                        ProgressManager::syncDirectory(dirname($part));
                    }
                    if (fseek($handle, $offset, SEEK_SET) !== 0
                        || ($size !== null && $size !== $offset && !@ftruncate($handle, $offset))) {
                        throw new JobError('storage_open', 'باز کردن فایل ناقص در موقعیت ثبت‌شده ممکن نیست.');
                    }
                    $lastData = microtime(true);
                    return true;
                },
                function (string $data) use (&$lastData, &$prefix, &$pending, &$sniffed, &$handle, &$segment, $store, $abort): bool {
                    if ($abort()) {
                        return false;
                    }
                    $lastData = microtime(true);
                    if (!$sniffed) {
                        $prefix .= $data;
                        if (strlen($prefix) < 512) {
                            return true;
                        }
                        $this->checkPrefix($prefix);
                        $data = $prefix;
                        $prefix = '';
                        $sniffed = true;
                    }
                    $pending .= $data;
                    if (strlen($pending) >= 1024 * 1024) {
                        $store($handle, $pending, $segment['length']);
                        $pending = '';
                        $lastData = microtime(true);
                    }
                    return true;
                }, $abort, $range, $job['identity']);
            $job['http_status'] = $result['status'];
            $job['curl_errno'] = $result['errno'];
            if (is_resource($handle)) {
                if ($pending !== '') {
                    $store($handle, $pending, $segment['length']);
                }
                if ($prefix !== '' && ($result['errno'] === 0 || $abortReason === 'user_cancelled')) {
                    $this->checkPrefix($prefix);
                    $store($handle, $prefix, $segment['length']);
                }
                if ($written !== $job['downloaded'] || ($size !== null && $size !== $offset)) {
                    $checkpoint();
                }
                if (!fclose($handle)) {
                    throw new JobError('storage_close', 'بستن فایل ناقص ناموفق بود.');
                }
                $handle = null;
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($abortReason === 'user_cancelled' || $this->cancelled($job)) {
            $this->setState($job, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
            return;
        }
        if ($decision === 'whole' || $decision === 'open') {
            $job['range_style'] = $decision;
            $job['transfer_mode'] = $decision === 'whole' ? 'continuous' : 'open';
            $this->setState($job, 'queued', 'در صف انتقال با روش سازگار با مبدأ');
            return;
        }
        if ($decision === 'replay') {
            $job['replacement_replay'] = true;
            $job['transfer_mode'] = 'replaying';
            $this->setState($job, 'queued', 'در صف مقایسه کامل بخش ذخیره‌شده با مبدأ جایگزین');
            return;
        }
        if ($decision === 'complete' || ($decision === 'accept' && $result['errno'] === 0
            && ($segment['length'] === null || $written - $offset === $segment['length'])
            && ($job['total'] === null || $written === $job['total']))) {
            if ($written <= 0) {
                throw new JobError('integrity', 'مبدأ فایل خالی فرستاد.');
            }
            $job['total'] = $written;
            $job['verified'] = true; // Transport verified. Optional digest and publication happen next.
            $this->setState($job, 'verifying', 'در حال بررسی صحت فایل');
            $this->publish($job, $final, $started, $workerDeadline);
            return;
        }
        if ($decision === 'accept' && $segment['partial'] && $written > $offset && $result['errno'] === 0
            && $written - $offset === $segment['length']) {
            $job['failures'] = 0;
            $this->setState($job, 'queued', 'بخش دریافت شد. در صف بخش بعدی');
            return;
        }
        if ($job['transfer_mode'] === 'continuous'
            && ($abortReason === 'slice_limit'
                || ($result['errno'] === CURLE_OPERATION_TIMEDOUT && microtime(true) >= $deadline - 0.2))) {
            $budgetHint = $workerDeadline !== null && $workerDeadline <= $deadline
                ? ' بودجه Worker را با سقف واقعی هاست هماهنگ کنید.'
                : ' مهلت انتقال یکپارچه را با سقف واقعی هاست هماهنگ کنید.';
            throw new JobError('continuous_deadline', 'زمان دریافت پیوسته تمام شد. فایل ناقص حفظ شد. ادامه از همین بایت به پشتیبانی مبدأ نیاز دارد.' . $budgetHint);
        }
        if ($written > $offset && $job['identity'] === null) {
            throw new JobError('no_validator', 'انتقال پیوسته قطع شد و مبدأ شناسه معتبر برای ادامه ارائه نکرد. فایل ناقص حفظ شد.');
        }
        if ($written > $offset && ($abortReason === 'slice_limit'
                || ($result['errno'] === 28 && microtime(true) >= $deadline - 0.2 && $abortReason !== 'stall'))
            && $job['identity'] !== null && $segment['partial']) {
            $job['failures'] = 0;
            $this->setState($job, 'queued', 'در صف بخش بعدی');
            return;
        }
        $this->handleSourceFailure($job, $result, $decision, $abortReason);
    }

    private function handleSourceFailure(array &$job, array $result, ?string $decision, ?string $abortReason): void
    {
        if ($decision === 'http_error' && !in_array($result['status'], [408, 425, 429, 500, 502, 503, 504], true)) {
            $reason = match ($result['status']) {
                401 => 'source_authentication', 403, 410 => 'source_denied_or_expired', default => 'source_http',
            };
            throw new JobError($reason, 'مبدأ پاسخ HTTP ' . $result['status'] . ' داد.');
        }
        if (in_array($abortReason, ['stall', 'slice_limit'], true) || $decision === 'http_error'
            || in_array($result['errno'], [5, 6, 7, 16, 18, 28, 35, 52, 55, 56, 92, 95, 96], true)
            || ($result['errno'] === 0 && $decision === 'accept')) {
            $reason = $abortReason ?? ($decision === 'http_error' ? 'source_retry' : 'transient_network');
            $this->retry($job, $reason, HttpClient::single($result['headers'], 'retry-after'));
            return;
        }
        throw new JobError('protocol_or_network', 'ارتباط یا پاسخ مبدأ معتبر نبود.');
    }

    private function allowReplay(array $job): bool
    {
        return ($job['replacement_requested'] ?? false) === true && $job['sha256'] !== '';
    }

    /**
     * Compare the entire committed prefix in one complete response, then write its tail
     * tentatively. The existing checkpoint and identity remain authoritative until the
     * complete response passes SHA-256 and the tail is synced.
     */
    private function replayReplacement(array &$job, string $final, float $started, ?float $workerDeadline): void
    {
        $offset = $job['downloaded'];
        $part = $final . '.part';
        $deadline = min($workerDeadline ?? INF, $started + max(FILMBAZ['slice_seconds'], FILMBAZ['continuous_seconds']));
        $range = ($job['replacement_open'] ?? false) ? [0, null] : null;
        $lastData = $lastHeartbeat = microtime(true);
        $abortReason = $decision = null;
        $segment = ['length' => null, 'total' => null, 'identity' => null, 'partial' => false];
        $handle = null;
        $received = 0;
        $tentativeTail = $keepTail = false;
        $hash = hash_init('sha256');
        $job['transfer_mode'] = 'replaying';
        $this->setState($job, 'downloading', 'در حال مقایسه دادهٔ ذخیره‌شده با مبدأ جایگزین');
        $abort = $this->transferAbort($job, $deadline, $lastData, $abortReason);
        $compareAndWrite = function ($file, string $data, ?int $segmentLength) use (
            &$received, &$tentativeTail, &$lastData, &$lastHeartbeat, &$job, $offset, $hash, $abort
        ): bool {
            if ($abort()) {
                return false;
            }
            if (!is_resource($file)) {
                throw new JobError('invalid_response', 'بدنهٔ پاسخ جایگزین بدون تأیید هدر دریافت شد.');
            }
            $size = strlen($data);
            $limit = min(FILMBAZ['max_bytes'], $segmentLength ?? PHP_INT_MAX, $job['total'] ?? PHP_INT_MAX);
            if ($size > $limit - $received) {
                throw new JobError('source_changed', 'بدنهٔ مبدأ جایگزین از اندازهٔ مجاز فراتر رفت.');
            }
            $prefix = min($size, max(0, $offset - $received));
            if ($prefix > 0) {
                $matching = @fread($file, $prefix);
                if ($matching === false || strlen($matching) !== $prefix) {
                    throw new JobError('storage_read', 'خواندن بخش ذخیره‌شده برای مقایسه انجام نشد.');
                }
                if ($matching !== substr($data, 0, $prefix)) {
                    throw new JobError('source_changed', 'دادهٔ مبدأ جایگزین با بخش ذخیره‌شده یکسان نیست.');
                }
            }
            if ($prefix < $size) {
                if (!$tentativeTail && (!@ftruncate($file, $offset) || fseek($file, $offset, SEEK_SET) !== 0)) {
                    throw new JobError('storage_write', 'آماده‌سازی بخش انتهایی فایل ناقص انجام نشد.');
                }
                $tentativeTail = true;
                for ($position = $prefix; $position < $size; $position += $count) {
                    $count = @fwrite($file, substr($data, $position));
                    if ($count === false || $count === 0) {
                        throw new JobError('storage_write', 'نوشتن بخش انتهایی فایل انجام نشد.');
                    }
                }
            }
            hash_update($hash, $data);
            $received += $size;
            $lastData = microtime(true);
            if ($lastData - $lastHeartbeat >= FILMBAZ['checkpoint_seconds']) {
                $job['heartbeat'] = time();
                $this->progress->save($job);
                $lastHeartbeat = $lastData;
            }
            return true;
        };
        try {
            $result = $this->http->request($job['url'], $deadline,
                function (int $status, array $headers, string $url, string $version) use (
                    &$job, &$segment, &$decision, &$handle, &$lastData, $part, $offset, $range, $abort
                ): bool {
                    $job['http_status'] = $status;
                    if ($abort()) {
                        return false;
                    }
                    $segment = $this->validateResponse($job, $status, $headers, $url, $version, 0, $range)
                        + ['length' => null, 'total' => null, 'identity' => null, 'partial' => false];
                    $decision = $segment['decision'];
                    if ($decision !== 'accept') {
                        return false;
                    }
                    if (($segment['total'] !== null && $segment['total'] < $offset)
                        || ($job['total'] !== null && $segment['total'] !== null && $job['total'] !== $segment['total'])
                        || ($segment['partial'] && $segment['length'] !== $segment['total'])) {
                        throw new JobError('source_changed', 'مبدأ جایگزین یک پاسخ کامل با اندازهٔ سازگار ارائه نکرد.');
                    }
                    $free = @disk_free_space(dirname($part));
                    $job['disk_free'] = $free === false ? null : (int)$free;
                    $needed = max(0, ($segment['total'] ?? $job['total'] ?? $offset) - $offset);
                    if ($free !== false && $free < $needed + FILMBAZ['reserve_bytes']) {
                        throw new JobError('storage_space', 'فضای آزاد مقصد برای دریافت از نشانی جایگزین کافی نیست.');
                    }
                    $handle = $this->openPrivatePartial($part, false);
                    $lastData = microtime(true);
                    return true;
                },
                function (string $data) use (&$handle, &$segment, $compareAndWrite): bool {
                    return $compareAndWrite($handle, $data, $segment['length']);
                }, $abort, $range);
            $job['http_status'] = $result['status'];
            $job['curl_errno'] = $result['errno'];
            if ($abortReason === 'user_cancelled' || $this->cancelled($job)) {
                $this->setState($job, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
                return;
            }
            if ($range === null && $decision === 'http_error' && in_array($result['status'], [400, 405, 416, 501], true)) {
                $job['replacement_open'] = true;
                $this->setState($job, 'queued', 'در صف مقایسه با حالت سازگار مبدأ');
                return;
            }
            if ($decision === 'whole') {
                throw new JobError('source_changed', 'مبدأ جایگزین امکان مقایسه در یک پاسخ کامل را فراهم نکرد.');
            }
            if ($abortReason === 'slice_limit'
                || ($result['errno'] === CURLE_OPERATION_TIMEDOUT && microtime(true) >= $deadline - 0.2)) {
                throw new JobError('continuous_deadline', 'بودجه زمانی برای مقایسهٔ پیوستهٔ مبدأ جایگزین کافی نبود.');
            }
            if ($decision !== 'accept' || $result['errno'] !== 0 || !is_resource($handle)) {
                $this->handleSourceFailure($job, $result, $decision, $abortReason);
                return;
            }
            if ($received < $offset || ($segment['length'] !== null && $segment['length'] !== $received)
                || ($job['total'] !== null && $job['total'] !== $received)
                || !hash_equals($job['sha256'], hash_final($hash))) {
                throw new JobError('source_changed', 'اندازه یا SHA-256 مبدأ جایگزین با مقدار مورد اعتماد برابر نیست.');
            }
            if (!@ftruncate($handle, $received) || !$this->syncTransferFile($handle)) {
                throw new JobError('storage_flush', 'همگام‌سازی فایل دریافتی از مبدأ جایگزین انجام نشد.');
            }
            // A save failure can have an ambiguous outcome after an atomic replacement.
            // The extra tail is safe to retain because size and trusted digest now match.
            $keepTail = true;
            $job['downloaded'] = $job['total'] = $received;
            $job['identity'] = $segment['identity'];
            $job['verified'] = true;
            unset($job['replacement_requested'], $job['replacement_replay'], $job['replacement_open']);
            $this->setState($job, 'queued', 'در صف بررسی نهایی فایل بازیابی‌شده');
        } finally {
            Logger::metric('replay_bytes', min($received, $offset));
            if (is_resource($handle)) {
                $rollbackFailed = $tentativeTail && !$keepTail
                    && (!@fflush($handle) || !@ftruncate($handle, $offset) || !$this->syncTransferFile($handle));
                fclose($handle);
                if ($rollbackFailed) {
                    throw new JobError('storage_flush', 'بخش آزمایشی فایل جدا نشد. نقطهٔ ثبت‌شده حفظ شده است.');
                }
            }
        }
    }

    private function syncTransferFile($file): bool
    {
        if (!@fflush($file)) {
            return false;
        }
        return ProgressManager::syncFile($file);
    }

    /**
     * Return a writer only after validating the opened file and its current directory entry.
     * A linked part can already refer to the public file after an interrupted finalization.
     *
     * @return resource
     */
    private function openPrivatePartial(string $path, bool $create)
    {
        $file = @fopen($path, $create ? 'x+b' : 'r+b');
        if ($file === false) {
            throw new JobError('storage_open', 'باز کردن فایل ناقص ممکن نیست.');
        }
        $open = fstat($file);
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($open === false || $entry === false || ($entry['mode'] & 0170000) !== 0100000
            || $open['dev'] !== $entry['dev'] || $open['ino'] !== $entry['ino']
            || $open['nlink'] > 1 || $entry['nlink'] > 1) {
            fclose($file);
            throw new JobError('storage_open', 'فایل ناقص برای نوشتن ایمن نیست.');
        }
        return $file;
    }

    private function transferAbort(array &$job, float &$deadline, float &$lastData, ?string &$abortReason): \Closure
    {
        $lastCancelCheck = 0.0;
        return function () use (&$abortReason, &$lastData, &$lastCancelCheck, &$job, &$deadline): bool {
            $now = microtime(true);
            if ($now - $lastCancelCheck >= 0.2) {
                $lastCancelCheck = $now;
                if ($this->cancelled($job)) {
                    $abortReason = 'user_cancelled';
                }
            }
            if ($abortReason !== null) {
                return true;
            }
            if ($now >= $deadline) {
                $abortReason = 'slice_limit';
            } elseif ($now - $lastData >= FILMBAZ['stall_seconds']) {
                $abortReason = 'stall';
            }
            return $abortReason !== null;
        };
    }

    private function validateResponse(
        array &$job, int $status, array $headers, string $url, string $version, int $offset, ?array $range
    ): array {
        $identity = HttpClient::identity($headers, $url);
        $contentRange = HttpClient::single($headers, 'content-range');
        $same = $identity !== null && $identity === $job['identity'];
        if ($status === 416) {
            $unsatisfiedTotal = $contentRange !== null && preg_match('/\Abytes \*\/([0-9]+)\z/iD', $contentRange, $match)
                ? parse_bytes($match[1]) : null;
            if ($range !== null && $offset > 0 && $same && $job['total'] === $offset && $unsatisfiedTotal === $offset) {
                return ['decision' => 'complete'];
            }
            if ($range !== null && $offset === 0 && $unsatisfiedTotal !== 0) {
                return ['decision' => $range[1] !== null ? 'open' : 'whole'];
            }
            if ($range !== null && $range[1] !== null && $same && $unsatisfiedTotal !== null
                && $unsatisfiedTotal > $offset && ($job['total'] === null || $unsatisfiedTotal === $job['total'])) {
                return ['decision' => 'open'];
            }
            throw new JobError('invalid_range', 'محدوده در مبدأ قابل دریافت نیست یا هویت فایل تغییر کرده است.');
        }
        if ($range !== null && in_array($status, [400, 405, 501], true)
            && ($range[1] !== null || $offset === 0)) {
            return ['decision' => $range[1] !== null ? 'open' : 'whole'];
        }
        if ($status !== 200 && $status !== 206) {
            return ['decision' => 'http_error'];
        }
        if ($offset > 0 && $status === 200) {
            if ($this->allowReplay($job)) {
                return ['decision' => 'replay'];
            }
            throw new JobError($same ? 'range_ignored' : 'source_changed', 'ادامه امن با پاسخ کامل مبدأ ممکن نیست. فایل ناقص حفظ شد.');
        }
        $type = strtolower(trim(explode(';', HttpClient::single($headers, 'content-type') ?? '', 2)[0]));
        if (count($headers['content-type'] ?? []) > 1 || str_starts_with($type, 'multipart/')
            || in_array($type, ['text/html', 'application/xhtml+xml', 'application/json', 'text/json', 'text/xml', 'application/xml'], true)
            || str_ends_with($type, '+json') || str_ends_with($type, '+xml')) {
            throw new JobError('invalid_content', 'پاسخ مبدأ از نوع فایل مورد انتظار نیست.');
        }
        if (isset($headers['content-encoding']) && strtolower(HttpClient::single($headers, 'content-encoding') ?? '') !== 'identity') {
            throw new JobError('invalid_content', 'کدگذاری محتوای مبدأ برای انتقال بایتی معتبر نیست.');
        }
        $length = parse_bytes(HttpClient::single($headers, 'content-length') ?? '');
        $encoding = strtolower(HttpClient::single($headers, 'transfer-encoding') ?? '');
        if ((isset($headers['content-length']) && $length === null)
            || (isset($headers['transfer-encoding']) && ($encoding !== 'chunked' || $length !== null))) {
            throw new JobError('invalid_length', 'هدر طول یا چارچوب پاسخ مبدأ معتبر نیست.');
        }
        $total = $length;
        if ($status === 206) {
            if ($range === null || $contentRange === null || !preg_match('/\Abytes ([0-9]+)-([0-9]+)\/([0-9]+)\z/iD', $contentRange, $match)
                || parse_bytes($match[1]) !== $offset || ($end = parse_bytes($match[2])) === null
                || ($total = parse_bytes($match[3])) === null || $end < $offset || $end >= $total
                || ($range[1] !== null && $end > $range[1]) || ($length !== null && $length !== $end - $offset + 1)) {
                throw new JobError('invalid_range', 'هدر Content-Range با محدوده درخواستی هم‌خوانی ندارد.');
            }
            $job['range'] = [$offset, $end, $total];
            $length = $end - $offset + 1;
            if ($offset > 0 && (!$same || ($job['total'] !== null && $job['total'] !== $total))) {
                if (!$same && ($job['total'] === null || $job['total'] === $total) && $this->allowReplay($job)) {
                    return ['decision' => 'replay'];
                }
                throw new JobError('source_changed', 'هویت یا اندازه فایل مبدأ تغییر کرده است. فایل ناقص حفظ شد.');
            }
            if ($offset === 0 && $end + 1 < $total && $identity === null && $total <= FILMBAZ['max_bytes']) {
                return ['decision' => 'whole'];
            }
        } elseif (isset($headers['content-range'])) {
            throw new JobError('invalid_range', 'پاسخ کامل دارای هدر محدوده نامعتبر است.');
        }
        if ($total !== null && $total > FILMBAZ['max_bytes']) {
            throw new JobError('size_limit', 'حجم فایل از سقف تنظیم‌شده بیشتر است.');
        }
        if ($status === 200 && $length === null && $encoding !== 'chunked' && !in_array($version, ['2', '3'], true)
            && $job['sha256'] === '') {
            throw new JobError('unframed_body', 'مبدأ طول یا پایان قابل تشخیص ارائه نکرد. SHA-256 معتبر لازم است.');
        }
        return ['decision' => 'accept', 'length' => $length, 'total' => $total, 'identity' => $identity, 'partial' => $status === 206];
    }

    private function checkPrefix(string $prefix): void
    {
        if (str_starts_with($prefix, "\xef\xbb\xbf")) {
            $prefix = substr($prefix, 3);
        }
        if (preg_match('/\A\s*(?:<\??(?:!doctype|html|head|body|title|script|meta|\?xml)\b|\{\s*(?:"|\})|\[\s*(?:\{|\[|"|\]))/i', $prefix)) {
            throw new JobError('invalid_content', 'بدنه پاسخ شبیه صفحه خطا است.');
        }
    }

    private function retry(array &$job, string $reason, ?string $retryAfter = null): void
    {
        $job['failures']++;
        if ($job['failures'] > FILMBAZ['max_retries']) {
            $this->setState($job, 'paused', 'تلاش‌های خودکار پایان یافت. دانلود برای بازیابی حفظ شد.', $reason);
            return;
        }
        $max = FILMBAZ['retry_max_seconds'];
        $base = FILMBAZ['retry_base_seconds'];
        $nominal = min($max, $base * (2 ** min(20, $job['failures'] - 1)));
        $ceiling = min($max, $nominal + intdiv($nominal, 2));
        $delay = random_int(max(min($base, $max), intdiv($ceiling + 1, 2)), $ceiling);
        if ($retryAfter !== null) {
            $wait = parse_bytes($retryAfter);
            if ($wait === null) {
                if (preg_match('/\A[0-9]+\z/D', $retryAfter)) {
                    $wait = FILMBAZ['retry_after_max_seconds'] + 1;
                } elseif (($when = HttpClient::httpDate($retryAfter)) !== null) {
                    $wait = max(0, $when - time());
                }
            }
            if ($wait !== null) {
                if ($wait > FILMBAZ['retry_after_max_seconds']) {
                    $this->setState($job, 'paused', 'مبدأ مهلت طولانی برای تلاش مجدد تعیین کرد.', 'retry_after_limit');
                    return;
                }
                $delay = max($delay, $wait);
            }
        }
        $job['next_attempt_at'] = time() + min(PHP_INT_MAX - time() - 2, $delay);
        $this->setState($job, 'retrying', 'خطای موقت مبدأ یا شبکه. تلاش مجدد زمان‌بندی شد.', $reason);
    }

    private function publish(array &$job, string $final, float $started, ?float $workerDeadline = null): void
    {
        $part = $final . '.part';
        $info = $this->progress->fileInfo($part);
        if ($info === null || $info['size'] !== $job['total']) {
            throw new JobError('integrity', 'اندازه فایل ناقص برابر اندازه تأییدشده نیست.');
        }
        if (isset($job['verified_file']) && $job['verified_file'] !== $this->fileFingerprint($info, false)) {
            unset($job['digest_verified'], $job['digest_verified_file']);
            throw new JobError('integrity', 'هویت فایل پس از ثبت پایان انتقال تغییر کرده است. فایل حفظ شد.');
        }
        if (($published = $this->progress->fileInfo($final)) !== null) {
            $intent = $job['publication_intent'] ?? null;
            $legacyIntent = $intent === null && $job['status'] === 'finalizing';
            if (!$this->sameFileIdentity($info, $published)
                || (!$legacyIntent && $intent !== $this->fileFingerprint($info, false))) {
                throw new JobError('destination_exists', 'انتشار بدون جایگزینی فایل موجود ممکن نبود.');
            }
            $this->completePublication($job, $part);
            return;
        }
        if ($this->cancelled($job)) {
            $this->setState($job, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
            return;
        }
        if ($info['ino'] === 0 || $info['nlink'] !== 1) {
            throw new JobError('publish_identity', 'هویت مستقل فایل کامل برای انتشار قابل‌تأیید نیست. فایل حفظ شد.');
        }
        if (!function_exists('link')) {
            throw new JobError('publish_unavailable', 'تابع Hard Link در PHP غیرفعال است. فایل کامل برای انتشار حفظ شد.');
        }
        if ($job['sha256'] !== '' && (!($job['digest_verified'] ?? false)
                || ($job['digest_verified_file'] ?? null) !== $this->fileFingerprint($info))) {
            unset($job['digest_verified'], $job['digest_verified_file']);
            $this->setState($job, 'verifying', 'در حال بررسی SHA-256');
            $verificationStarted = microtime(true);
            try {
                $deadline = min($started + FILMBAZ['slice_seconds'], $workerDeadline ?? INF);
                if (!$this->verifyDigest($job, $part, $deadline)) {
                    return;
                }
            } finally {
                Logger::metric('verification_ms', (microtime(true) - $verificationStarted) * 1000);
            }
        }
        if ($this->cancelled($job)) {
            $this->setState($job, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
            return;
        }
        $fresh = $this->progress->fileInfo($part);
        if ($fresh === null || $this->fileFingerprint($fresh) !== $this->fileFingerprint($info) || $fresh['nlink'] !== 1) {
            throw new JobError('integrity', 'هویت فایل کامل پیش از انتشار تغییر کرده است.');
        }
        $finalizationStarted = microtime(true);
        try {
            // Persist an inode witness before the no-replace syscall. A restarted worker can reconcile that exact link.
            $job['publication_intent'] = $this->fileFingerprint($fresh, false);
            $this->setState($job, 'finalizing', 'در حال انتشار فایل');
            if ($this->cancelled($job)) {
                $this->setState($job, 'cancelled', 'انتقال متوقف شد.', 'user_cancelled');
                return;
            }
            $source = $this->progress->fileInfo($part);
            if ($source === null || !$this->sameFileIdentity($fresh, $source) || $source['nlink'] !== 1) {
                throw new JobError('integrity', 'فایل آمادهٔ انتشار پیش از ایجاد نام نهایی تغییر کرده است.');
            }
            if (!@link($part, $final)) {
                if ($this->progress->fileInfo($final) !== null) {
                    throw new JobError('destination_exists', 'فایل مقصد هم‌زمان ایجاد شد و حفظ شد.');
                }
                throw new JobError('publish', 'انتشار فایل ناموفق بود. فایل کامل برای تلاش مجدد حفظ شد.');
            }
            $published = $this->progress->fileInfo($final);
            if ($published === null || !$this->sameFileIdentity($fresh, $published)) {
                throw new JobError('publish_identity', 'تطابق فایل منتشرشده با فایل کامل قابل‌تأیید نیست.');
            }
            $this->completePublication($job, $part);
        } finally {
            Logger::metric('finalization_ms', (microtime(true) - $finalizationStarted) * 1000);
        }
    }

    private function completePublication(array &$job, string $part): void
    {
        // A recovered hard link must pass the same durability check as a newly created name.
        $this->syncPublicationDirectory($part);
        $job['speed_bps'] = 0;
        $job['next_attempt_at'] = 0;
        $this->setState($job, 'completed', 'دانلود با موفقیت انجام شد.');
        try {
            $this->progress->unlink($part);
        } catch (JobError $e) {
            Logger::log('published_part_cleanup_failed', ['uid' => $job['uid']]);
        }
    }

    private function syncPublicationDirectory(string $part): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname($part))) {
            throw new JobError('publication_sync', 'ثبت پایدار نام نهایی تأیید نشد. هر دو نام برای بازیابی حفظ شدند.', 503);
        }
    }

    private function samePublishedFile(string $part, string $final): bool
    {
        $a = $this->progress->fileInfo($part);
        $b = $this->progress->fileInfo($final);
        return $a !== null && $b !== null && $this->sameFileIdentity($a, $b);
    }

    private function sameFileIdentity(array $a, array $b): bool
    {
        return $a['ino'] !== 0 && $this->fileFingerprint($a, false) === $this->fileFingerprint($b, false);
    }

    private function fileFingerprint(array $stat, bool $includeChangeTime = true): array
    {
        $fingerprint = ProgressManager::publicationIdentity($stat);
        if ($includeChangeTime) {
            $fingerprint[] = $stat['ctime'];
        }
        return $fingerprint;
    }

    private function verifyDigest(array &$job, string $path, float $deadline): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new JobError('storage_read', 'فایل برای بررسی SHA-256 قابل خواندن نیست.');
        }
        try {
            $info = fstat($handle);
            if ($info === false || $info['size'] !== $job['total']) {
                throw new JobError('integrity', 'اندازه فایل هنگام بررسی SHA-256 تغییر کرده است.');
            }
            $identity = $this->fileFingerprint($info);
            $offset = $job['digest_offset'] ?? 0;
            $hash = null;
            if (is_int($offset) && $offset > 0 && $offset < $info['size'] && ($job['digest_file'] ?? null) === $identity
                && is_string($job['digest_state'] ?? null) && strlen($job['digest_state']) < 4096
                && is_string($job['digest_mac'] ?? null) && hash_equals($this->digestMac($job), $job['digest_mac'])) {
                $encoded = base64_decode($job['digest_state'], true);
                try {
                    $saved = $encoded === false ? null : @unserialize($encoded, ['allowed_classes' => [HashContext::class], 'max_depth' => 8]);
                    if ($saved instanceof HashContext && $saved->__serialize()[0] === 'sha256') {
                        $hash = $saved;
                    }
                } catch (Throwable $e) {
                    // A stored hash context can become unreadable after a runtime change.
                }
            }
            if ($hash === null) {
                $offset = 0;
                $hash = hash_init('sha256');
            }
            if (fseek($handle, $offset) !== 0) {
                throw new JobError('storage_read', 'رفتن به موقعیت بررسی SHA-256 ممکن نیست.');
            }
            $block = 1024 * 1024;
            $limit = min($info['size'], $offset + FILMBAZ['chunk_bytes']);
            stream_set_chunk_size($handle, $block);
            $lastCheck = 0.0;
            $cancelled = false;
            while ($offset < $limit && microtime(true) < $deadline) {
                if (microtime(true) - $lastCheck > 0.5) {
                    if ($this->cancelled($job)) {
                        $cancelled = true;
                        break;
                    }
                    $lastCheck = microtime(true);
                }
                $buffer = @fread($handle, min($block, $limit - $offset));
                if ($buffer === false || $buffer === '') {
                    throw new JobError('storage_read', 'خواندن فایل برای بررسی SHA-256 نیمه‌کاره ماند.');
                }
                $offset += strlen($buffer);
                hash_update($hash, $buffer);
            }
            $finalInfo = fstat($handle);
            if ($finalInfo === false || $this->fileFingerprint($finalInfo) !== $identity) {
                unset($job['digest_offset'], $job['digest_file'], $job['digest_state'], $job['digest_mac']);
                throw new JobError('integrity', 'فایل هنگام بررسی SHA-256 تغییر کرده است.');
            }
            $job['heartbeat'] = time();
            if ($offset < $info['size']) {
                $job['digest_offset'] = $offset;
                $job['digest_file'] = $identity;
                $job['digest_state'] = base64_encode(serialize($hash));
                $job['digest_mac'] = $this->digestMac($job);
                $this->setState($job, $cancelled ? 'cancelled' : 'queued',
                    $cancelled ? 'بررسی فایل متوقف شد.' : 'در صف ادامه بررسی SHA-256',
                    $cancelled ? 'user_cancelled' : null);
                return false;
            }
            unset($job['digest_offset'], $job['digest_file'], $job['digest_state'], $job['digest_mac']);
            if (!hash_equals($job['sha256'], hash_final($hash))) {
                throw new JobError('checksum', 'SHA-256 فایل با مقدار مبدأ هم‌خوانی ندارد.');
            }
            $job['digest_verified'] = true;
            $job['digest_verified_file'] = $identity;
            return true;
        } finally {
            fclose($handle);
        }
    }

    private function digestMac(array $job): string
    {
        return hash_hmac('sha256', serialize([$job['uid'], $job['instance'] ?? null, $job['sha256'],
            $job['digest_offset'], $job['digest_file'], $job['digest_state']]), FILMBAZ['password_hash']);
    }

    private function requireJob(string $uid): array
    {
        return $this->progress->read($uid) ?? throw new JobError('job_missing', 'دانلود پیدا نشد.', 404);
    }

    private function requireLockedJob(array $snapshot): array
    {
        $job = $this->requireJob($snapshot['uid']);
        if (!$this->sameJob($snapshot, $job)) {
            throw new JobError('job_replaced', 'در این فاصله دانلود جدیدی برای این شناسه ثبت شده است.');
        }
        return $job;
    }

    private function sameJob(array $before, array $now): bool
    {
        return ($before['instance'] ?? null) === ($now['instance'] ?? null)
            && $before['dir'] === $now['dir'] && $before['file'] === $now['file'];
    }

    private function registeredKey(array $job): string
    {
        return $job['target_key'] ?? $this->progress->destinationKey($this->progress->destination($job['dir'], $job['file']));
    }

    private function claimPath(string $key): string
    {
        return $this->progress->claimPath($key);
    }

    private function readClaim(string $key): ?array
    {
        return $this->progress->readClaim($key);
    }

    private function matchesClaim(array $job, ?array $claim): bool
    {
        return $this->progress->matchesClaim($job, $claim);
    }

    private function controlPath(array $job, string $command): string
    {
        $instance = isset($job['instance']) ? '-' . $job['instance'] : '';
        return FILMBAZ['state_dir'] . '/' . $command . '-' . $job['uid'] . $instance . '-' . $job['generation'] . '.json';
    }

    private function clearControls(array $oldJob): void
    {
        foreach (['cancel', 'pause'] as $command) {
            try {
                $this->progress->unlink($this->controlPath($oldJob, $command));
            } catch (JobError $e) {
                Logger::log('stale_control_cleanup_failed', ['uid' => $oldJob['uid'], 'generation' => $oldJob['generation']]);
            }
        }
    }

    private function hasControl(array $job, string $command): bool
    {
        $path = $this->controlPath($job, $command);
        clearstatcache(true, $path);
        return is_file($path) && !is_link($path);
    }

    private function cancelled(array $job): bool
    {
        return $this->hasControl($job, 'cancel') || $this->hasControl($job, 'pause');
    }

    private function setState(array &$job, string $state, string $message, ?string $reason = null): void
    {
        if ($state === 'cancelled' && $this->hasControl($job, 'pause') && !$this->hasControl($job, 'cancel')) {
            $state = 'paused';
            $message = 'انتقال با درخواست کاربر مکث شد.';
            $reason = 'user_paused';
        }
        if ($job['verified'] && !isset($job['verified_file']) && in_array($state, ['verifying', 'queued', 'finalizing'], true)) {
            $part = $this->progress->destination($job['dir'], $job['file']) . '.part';
            $candidate = $this->progress->fileInfo($part);
            if ($candidate === null || $candidate['size'] !== $job['total']) {
                throw new JobError('integrity', 'فایل کامل هنگام ثبت پایان انتقال در دسترس نیست.');
            }
            $job['verified_file'] = $this->fileFingerprint($candidate, false);
        }
        $job['status'] = $state;
        $job['msg'] = $message;
        $job['reason'] = $reason;
        $durablePublication = PHP_OS_FAMILY !== 'Windows' && in_array($state, ['finalizing', 'completed'], true);
        $this->progress->save($job, $durablePublication);
    }

    private function integrity(array $job): array
    {
        if ($job['sha256'] === '') {
            $checksum = 'unavailable';
        } elseif ($job['reason'] === 'checksum') {
            $checksum = 'mismatch';
        } else {
            $checksum = !empty($job['digest_verified']) ? 'verified' : 'pending';
        }
        return [
            'protocol_completed' => $job['verified'] && !empty($job['headers_approved']),
            'size_verified' => $job['verified'] && $job['total'] === $job['downloaded'] && $job['reason'] !== 'integrity',
            'source_validator' => $job['identity']['kind'] ?? null,
            'source_sha256' => $checksum,
            'verification_failed' => in_array($job['reason'], ['integrity', 'checksum', 'publish_identity'], true),
        ];
    }

    private function publicationState(array $job): string
    {
        return match (true) {
            $job['status'] === 'completed' => 'published',
            isset($job['publication_intent']) => 'prepared',
            $job['verified'] => 'pending',
            default => 'not_ready',
        };
    }

    private function publishedUrl(array $job): ?string
    {
        try {
            if (isset($job['managed_publication'])) {
                $location = $job['managed_publication']['location'] ?? null;
                if (!is_array($location) || !is_string($location['dir'] ?? null) || !is_string($location['file'] ?? null)) {
                    return null;
                }
                $moved = $this->progress->fileInfo($this->progress->destination($location['dir'], $location['file']));
                return $moved !== null && $this->fileFingerprint($moved, false) === ($location['identity'] ?? null)
                    ? build_file_url($location['dir'], $location['file']) : null;
            }
            $path = $this->progress->destination($job['dir'], $job['file']);
            $key = $this->progress->destinationKey($path);
            $final = $this->progress->fileInfo($path);
            if ($final === null || !$this->matchesClaim($job, $this->readClaim($key))
                || (isset($job['publication_intent']) && $job['publication_intent'] !== $this->fileFingerprint($final, false))) {
                return null;
            }
            return build_file_url($job['dir'], $job['file']);
        } catch (JobError $e) {
            return null;
        }
    }

    private function publicJob(array $job, bool $checkWorker = true): array
    {
        $status = $job['status'];
        $active = false;
        $message = $job['msg'];
        $reason = $job['reason'];
        if ($checkWorker && in_array($status, self::RUNNING, true)) {
            try {
                $path = $this->progress->destination($job['dir'], $job['file']);
                $lock = LockManager::acquire($this->progress->destinationKey($path));
                $active = $lock === null;
                LockManager::release($lock);
            } catch (JobError $e) {
                $active = false;
            }
            if (!$active) {
                $status = 'interrupted';
                $message = 'پردازش قبلی پایان یافته است. وضعیت ذخیره‌شده قابل بازیابی است.';
                $reason = 'worker_terminated';
            } elseif ($status === 'downloading' && time() - $job['heartbeat'] > FILMBAZ['slice_seconds'] + 10) {
                $status = 'stalled';
                $message = 'پردازش فعال است ولی ثبت پیشرفت متوقف شده است.';
                $reason = 'stale_heartbeat';
            }
        }
        $total = $job['total'];
        $bytes = $job['downloaded'];
        $speed = $active || $status === 'queued' ? $job['speed_bps'] : 0;
        $resumable = in_array($status, ['paused', 'cancelled', 'interrupted'], true);
        $mode = $job['transfer_mode'] ?? null;
        if (!in_array($mode, ['segmented', 'open', 'continuous', 'replaying'], true)) {
            $mode = null;
        }
        $continuous = !$job['verified'] && in_array($mode, ['continuous', 'replaying'], true);
        $url = $status === 'completed' ? $this->publishedUrl($job) : null;
        if ($status === 'completed' && $url === null) {
            $message = 'دانلود پایان یافته است. فایل در مقصد ثبت‌شده در دسترس نیست.';
            $reason = 'publication_missing';
        }
        return [
            'uid' => $job['uid'], 'status' => $status, 'msg' => $message, 'reason' => $reason,
            'file' => $job['file'], 'dir' => $job['dir'], 'downloaded' => $bytes, 'total' => $total,
            'published_file' => $url === null ? null : ($job['managed_publication']['location']['file'] ?? $job['file']),
            'published_dir' => $url === null ? null : ($job['managed_publication']['location']['dir'] ?? $job['dir']),
            'publication_available' => $status === 'completed' ? $url !== null : null,
            'checked_bytes' => $job['digest_offset'] ?? null,
            'percent' => $status === 'completed' ? 100 : ($total ? min(99, (int)floor(100 * $bytes / $total)) : null),
            'speed_bps' => $speed, 'eta_seconds' => $speed > 0 && $total !== null ? max(0, (int)(($total - $bytes) / $speed)) : null,
            'attempt' => $job['attempt'], 'retry_count' => $job['failures'], 'max_attempts' => FILMBAZ['max_retries'],
            'next_attempt_at' => $job['next_attempt_at'], 'updated_at' => $job['updated_at'],
            'created_at' => $job['created_at'] ?? null,
            'heartbeat' => $job['heartbeat'], 'worker_active' => $active, 'cancelled' => $status === 'cancelled',
            'lease_until' => $active ? ($job['lease_until'] ?? null) : null,
            'can_resume' => $resumable, 'can_replace_url' => $resumable && !$job['verified'],
            'can_pause' => in_array($job['status'], self::ACTIVE, true),
            'can_cancel' => in_array($job['status'], self::ACTIVE, true),
            'transfer_mode' => $mode, 'continuous_required' => $continuous,
            'step_budget_seconds' => $job['verified'] ? FILMBAZ['slice_seconds']
                : max(FILMBAZ['slice_seconds'], FILMBAZ['continuous_seconds']),
            'integrity' => $this->integrity($job), 'publication' => $this->publicationState($job),
            'can_delete_partial' => in_array($status, ['paused', 'cancelled', 'interrupted', 'deleting_partial'], true),
            'can_cleanup' => in_array($status, ['completed', 'deleted_partial'], true),
            'file_url' => $url,
        ];
    }
}
