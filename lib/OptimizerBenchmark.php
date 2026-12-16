<?php
declare(strict_types=1);

final class OptimizerBenchmark
{
    private const MIB = 1048576;
    private const BLOCK = 65536;
    private const DISK_RESERVE = 8 * self::MIB;
    // Reserve room for six HTTP exchanges, rejected headers and one receive callback.
    private const HTTP_RESERVE = 524288;
    private const RETENTION = 30 * 86400;
    private const HISTORY_LIMIT = 12;
    private const COOLDOWN_SECONDS = 5;
    private const FIXTURES = ['disk', 'link', 'checkpoint-stage', 'checkpoint'];

    public function __construct(private string $root)
    {
    }

    public static function limits(): array
    {
        return [
            'quick' => self::preset(32, 4, 12, false),
            'standard' => self::preset(128, 16, 25, true),
            'advanced' => self::preset(512, 64, 45, true),
        ];
    }

    private static function preset(int $traffic, int $disk, int $duration, bool $confirm): array
    {
        return [
            'traffic_bytes' => $traffic * self::MIB, 'disk_bytes' => $disk * self::MIB,
            'duration_seconds' => $duration, 'max_workers' => 1, 'requires_confirmation' => $confirm,
        ];
    }

    public function start(array $options): array
    {
        $client = new HttpClient();
        [$mode, $limits, $urls] = $this->parameters($options, $client);
        $guard = LockManager::require('optimizer-benchmark');
        try {
            $previous = $this->recover();
            if (in_array('cleanup_pending', $previous['warnings'] ?? [], true)) {
                throw new JobError('benchmark_cleanup', 'پاکسازی فایل‌های موقت آزمون قبلی کامل نشده است.', 503);
            }
            $rate = OptimizerStore::read($this->reportPath('rate'), 256);
            $lastActivity = $rate['finished_at'] ?? $rate['started_at'] ?? null;
            if (is_int($lastActivity) && abs(time() - $lastActivity) < self::COOLDOWN_SECONDS) {
                throw new JobError('benchmark_cooldown', 'چند ثانیه تا اجرای آزمون بعدی صبر کنید.', 429);
            }
            $started = microtime(true);
            $deadline = $started + $limits['duration_seconds'];
            $id = bin2hex(random_bytes(16));
            $run = [
                'schema_version' => 1, 'id' => $id, 'state' => 'running', 'mode' => $mode,
                'started_at' => time(), 'finished_at' => null, 'duration_seconds' => null, 'phase' => 'cpu',
                'limits' => $limits, 'traffic_bytes' => 0, 'http_header_bytes' => 0, 'http_request_bytes' => 0,
                'network_payload_bytes' => 0, 'disk_peak_bytes' => 0, 'disk_written_bytes' => 0,
                'disk' => [], 'disk_summary' => [], 'disk_coverage' => ['requested' => $limits['disk_bytes'] > 0,
                    'complete' => $limits['disk_bytes'] === 0, 'planned_samples' => 0, 'completed_samples' => 0],
                'cpu' => [], 'checkpoints' => [], 'network' => [], 'warnings' => [],
                'scope' => [
                    'traffic' => 'observed_http_requests_headers_and_body_across_hops',
                    'wire_overhead' => 'unknown_tls_transport_dns_and_socket_read_ahead',
                    'disk' => 'private_state_volume_test_fixtures',
                    'duration' => 'cooperative_cannot_preempt_blocking_php_dns_or_filesystem_calls',
                    'concurrency' => 'one_benchmark_at_a_time',
                    'source_attribution' => 'original_configured_origin_includes_redirect_and_origin_effects',
                ],
            ];
            $control = LockManager::require('optimizer-benchmark-control');
            try {
                if (!$this->removeFixture($this->reportPath('cancel'))) {
                    throw new JobError('benchmark_cleanup', 'نشان توقف آزمون قبلی پاک نشد.', 503);
                }
                OptimizerStore::write($this->reportPath('rate'), ['started_at' => $run['started_at']]);
                $this->save($run);
            } finally {
                LockManager::release($control);
            }
            $stopReason = null;
            $polledAt = 0.0;
            $stop = function () use ($id, $deadline, &$polledAt, &$stopReason): bool {
                if ($stopReason !== null) {
                    return true;
                }
                $now = microtime(true);
                if ($now >= $polledAt + 0.1) {
                    $polledAt = $now;
                    if ($this->cancelRequested($id)) {
                        $stopReason = 'cancelled';
                        return true;
                    }
                }
                if ($now >= $deadline) {
                    $stopReason = 'time_budget';
                }
                return $stopReason !== null;
            };
            $directory = $this->fixtureDirectory($id);
            $fixtureCreated = false;
            try {
                $run['cpu'] = $this->cpu($mode, $stop);
                if (!$stop() && $limits['disk_bytes'] > 0) {
                    $run['phase'] = 'disk';
                    $this->save($run);
                    StorageInitializer::inspectDirectory(dirname($directory));
                    if (!@mkdir($directory, 0700)) {
                        throw new JobError('benchmark_storage', 'فضای موقت آزمون قابل ایجاد نیست.', 503);
                    }
                    $fixtureCreated = true;
                    StorageInitializer::inspectDirectory($directory);
                    $diskDeadline = $urls === [] ? $deadline : $started + $limits['duration_seconds'] * 0.45;
                    $diskStop = static fn(): bool => $stop() || microtime(true) >= $diskDeadline;
                    $this->storage($run, $directory, $diskDeadline, $diskStop);
                    $run['disk_summary'] = self::diskSummary($run['disk']);
                    $run['disk_coverage'] = self::diskCoverage($run);
                    $this->save($run);
                }
                if (!$stop() && $urls !== []) {
                    $run['phase'] = 'network';
                    $this->save($run);
                    $this->network($run, $client, $urls, $deadline, $stop);
                }
            } catch (Throwable $failure) {
                $run['warnings'][] = $failure instanceof JobError ? $failure->reason : 'benchmark_runtime';
                $run['state'] = 'failed';
            } finally {
                if ($fixtureCreated && !$this->cleanup($id)) {
                    $run['warnings'][] = 'cleanup_pending';
                }
            }
            $stop();
            $control = LockManager::require('optimizer-benchmark-control');
            try {
                if ($stopReason === 'cancelled' || $this->cancelRequested($id)) {
                    $run['state'] = 'cancelled';
                } elseif ($stopReason === 'time_budget' || (microtime(true) >= $deadline - 0.05
                    && in_array('time_budget', array_column($run['network'], 'termination'), true))) {
                    $run['state'] = 'interrupted';
                    $run['warnings'][] = 'time_budget';
                } elseif ($run['state'] === 'running' && !$run['disk_coverage']['complete']) {
                    $run['state'] = 'interrupted';
                    $run['warnings'][] = 'disk_coverage_incomplete';
                } elseif ($run['state'] === 'running') {
                    $run['state'] = $run['cpu'] === [] && $run['disk'] === [] && $run['network'] === []
                        ? 'insufficient_data' : 'completed';
                }
                $run['finished_at'] = time();
                $run['duration_seconds'] = round(microtime(true) - $started, 6);
                if ($run['duration_seconds'] > $limits['duration_seconds'] + 0.1) {
                    $run['warnings'][] = 'cooperative_deadline_overrun';
                }
                $this->save($run);
            } finally {
                LockManager::release($control);
            }
            $this->archive($run);
            OptimizerStore::write($this->reportPath('rate'), ['started_at' => $run['started_at'], 'finished_at' => time()]);
            return $run;
        } finally {
            LockManager::release($guard);
        }
    }

    public function status(): array
    {
        $guard = LockManager::acquire('optimizer-benchmark');
        if ($guard === null) {
            return $this->latest();
        }
        try {
            return $this->recover();
        } finally {
            LockManager::release($guard);
        }
    }

    public function progress(): array
    {
        $run = $this->status();
        $running = ($run['state'] ?? null) === 'running';
        $started = $run['started_at'] ?? null;
        return [
            'state' => $run['state'] ?? 'idle', 'id' => $run['id'] ?? null,
            'phase' => $running ? ($run['phase'] ?? null) : null,
            'elapsed' => $running && is_int($started) ? max(0, time() - $started) : ($run['duration_seconds'] ?? null),
            'traffic' => $run['traffic_bytes'] ?? null, 'written' => $run['disk_written_bytes'] ?? null,
            'completed' => $run['disk_coverage']['completed_samples'] ?? null,
            'planned' => $run['disk_coverage']['planned_samples'] ?? null,
            'cancelling' => $running && isset($run['id']) && $this->cancelRequested($run['id']),
        ];
    }

    public function cancel(?string $expectedId = null): array
    {
        $guard = LockManager::acquire('optimizer-benchmark');
        if ($guard !== null) {
            try {
                return $this->recover();
            } finally {
                LockManager::release($guard);
            }
        }
        $control = LockManager::require('optimizer-benchmark-control');
        try {
            $run = $this->latest();
            if ($run['state'] === 'running') {
                if ($expectedId !== null && $expectedId !== $run['id']) {
                    throw new JobError('benchmark_changed', 'آزمون فعال تغییر کرده است. صفحه را تازه‌سازی کنید.');
                }
                if (!$this->cancelRequested($run['id'])) {
                    OptimizerStore::write($this->reportPath('cancel'), ['id' => $run['id']]);
                }
                return $run + ['cancellation_requested' => true];
            }
            return $run;
        } finally {
            LockManager::release($control);
        }
    }

    public function history(): array
    {
        return $this->recent($this->latest());
    }

    public function clear(): void
    {
        $guard = LockManager::require('optimizer-benchmark');
        try {
            $run = $this->recover();
            if (in_array('cleanup_pending', $run['warnings'] ?? [], true)) {
                throw new JobError('benchmark_cleanup', 'پاکسازی فایل‌های موقت آزمون کامل نشده است.', 503);
            }
            $control = LockManager::require('optimizer-benchmark-control');
            try {
                StorageInitializer::inspectDirectory($this->root . '/benchmarks');
                foreach (['history', 'latest', 'cancel'] as $name) {
                    if (!$this->removeFixture($this->reportPath($name))) {
                        throw new JobError('benchmark_cleanup', 'پاکسازی گزارش‌های آزمون کامل نشد.', 503);
                    }
                }
            } finally {
                LockManager::release($control);
            }
        } finally {
            LockManager::release($guard);
        }
    }

    private function parameters(array $options, HttpClient $client): array
    {
        if (array_diff(array_keys($options), ['mode', 'urls', 'traffic_bytes', 'disk_bytes', 'duration_seconds', 'max_workers', 'confirmed']) !== []
            || (array_key_exists('confirmed', $options) && !is_bool($options['confirmed']))) {
            throw new JobError('benchmark_parameters', 'پارامترهای آزمون معتبر نیستند.', 400);
        }
        $mode = $options['mode'] ?? 'quick';
        $presets = self::limits();
        if (!is_string($mode) || !isset($presets[$mode])) {
            throw new JobError('benchmark_mode', 'نوع آزمون معتبر نیست.', 400);
        }
        $limits = $presets[$mode];
        if ($limits['requires_confirmation'] && ($options['confirmed'] ?? null) !== true) {
            throw new JobError('benchmark_confirmation', 'برای اجرای این آزمون، مصرف منابع را تأیید کنید.', 400);
        }
        foreach (['traffic_bytes' => self::MIB, 'disk_bytes' => 262144, 'duration_seconds' => 1, 'max_workers' => 1] as $key => $min) {
            if (!array_key_exists($key, $options)) {
                continue;
            }
            $value = $options[$key];
            $value = is_string($value) && strlen($value) <= 10 ? parse_bytes($value) : $value;
            $canDisable = in_array($key, ['traffic_bytes', 'disk_bytes'], true) && $value === 0;
            if (!is_int($value) || (!$canDisable && $value < $min) || $value > $limits[$key]) {
                throw new JobError('benchmark_limit', 'مقدار یکی از سقف‌های آزمون معتبر نیست.', 400);
            }
            $limits[$key] = $value;
        }
        $configuredPhpTime = (int)ini_get('max_execution_time');
        if ($configuredPhpTime > 0) {
            $limits['duration_seconds'] = min($limits['duration_seconds'], max(1, $configuredPhpTime - 3));
        }
        $urls = $options['urls'] ?? [];
        if (!is_array($urls) || !array_is_list($urls) || count($urls) > 3) {
            throw new JobError('benchmark_urls', 'حداکثر سه نشانی مستقیم مجاز است.', 400);
        }
        $normalized = [];
        foreach ($urls as $url) {
            if (!is_string($url) || strlen($url) > 4096) {
                throw new JobError('benchmark_urls', 'نشانی آزمون معتبر نیست.', 400);
            }
            $normalized[] = $client->normalizeUrl(trim($url));
        }
        if ($normalized === [] || $limits['traffic_bytes'] === 0) {
            $limits['traffic_bytes'] = 0;
            $normalized = [];
        } elseif (!extension_loaded('curl') || PHP_INT_SIZE < 8) {
            throw new JobError('benchmark_runtime', 'آزمون شبکه به PHP ۶۴ بیتی و افزونه cURL نیاز دارد.', 503);
        }
        return [$mode, $limits, array_values(array_unique($normalized))];
    }

    private function cpu(string $mode, callable $stop): array
    {
        $size = ['quick' => self::MIB, 'standard' => 4 * self::MIB, 'advanced' => 16 * self::MIB][$mode];
        $buffer = random_bytes(self::BLOCK);
        $samples = [];
        for ($sample = 0; $sample < 3 && !$stop(); $sample++) {
            $scheduleStarted = hrtime(true);
            usleep(2000);
            $delay = max(0, self::ms($scheduleStarted) - 2);
            $cpuBefore = self::cpuMillis();
            $wallStarted = hrtime(true);
            $hash = hash_init('sha256');
            $bytes = 0;
            while ($bytes < $size && !$stop()) {
                hash_update($hash, $buffer);
                $bytes += self::BLOCK;
            }
            hash_final($hash, true);
            $wall = self::ms($wallStarted);
            $cpuAfter = self::cpuMillis();
            if ($bytes > 0) {
                $samples[] = [
                    'bytes' => $bytes, 'target_bytes' => $size, 'wall_ms' => $wall,
                    'cpu_ms' => $cpuBefore === null || $cpuAfter === null ? null : max(0, $cpuAfter - $cpuBefore),
                    'bytes_per_second' => self::rate($bytes, $wall), 'request_memory_peak_bytes' => memory_get_peak_usage(true),
                    'scheduling_delay_ms' => $delay, 'input' => 'memory',
                ];
            }
        }
        return $samples;
    }

    private static function cpuMillis(): ?float
    {
        if (!function_exists('getrusage')) {
            return null;
        }
        $cpu = getrusage();
        if ($cpu === false || !isset($cpu['ru_utime.tv_sec'], $cpu['ru_utime.tv_usec'], $cpu['ru_stime.tv_sec'], $cpu['ru_stime.tv_usec'])) {
            return null;
        }
        return ($cpu['ru_utime.tv_sec'] + $cpu['ru_stime.tv_sec']) * 1000
            + ($cpu['ru_utime.tv_usec'] + $cpu['ru_stime.tv_usec']) / 1000;
    }

    private function storage(array &$run, string $directory, float $deadline, callable $stop): void
    {
        $free = @disk_free_space($directory);
        $run['volume_free_bytes'] = $free === false ? null : ($free <= PHP_INT_MAX ? (int)$free : $free);
        if ($free === false || $free < self::DISK_RESERVE + 262144) {
            $run['warnings'][] = 'disk_space_insufficient_or_unknown';
            return;
        }
        $planned = array_values(array_filter(
            [262144, self::MIB, 4 * self::MIB, 8 * self::MIB, 16 * self::MIB, 32 * self::MIB, 64 * self::MIB],
            static fn(int $size): bool => $size <= $run['limits']['disk_bytes']
        ));
        $repetitions = $run['mode'] === 'advanced' ? 3 : 2;
        $run['disk_coverage']['planned_samples'] = count($planned) * $repetitions;
        $sizes = array_values(array_filter($planned, static fn(int $size): bool => $size <= $free - self::DISK_RESERVE));
        if ($stop()) {
            return;
        }
        for ($i = 0; $i < 3 && !$stop(); $i++) {
            try {
                $run['checkpoints'][] = $this->checkpoint($directory, $run);
            } catch (JobError $failure) {
                $run['warnings'][] = $failure->reason;
                break;
            }
        }
        if (!$this->removeFixture($directory . '/checkpoint') || !$this->removeFixture($directory . '/checkpoint-stage')) {
            $run['warnings'][] = 'disk_delete';
            return;
        }
        $costMs = [];
        for ($round = 0; $round < $repetitions && !$stop(); $round++) {
            $previous = null;
            foreach ($sizes as $size) {
                $estimate = $costMs[$size] ?? ($previous === null ? 0.0 : $costMs[$previous] * ($size / $previous));
                if ($stop() || microtime(true) + ($estimate * 1.15 + 150) / 1000 >= $deadline) {
                    $run['warnings'][] = 'disk_time_budget';
                    break;
                }
                try {
                    $began = hrtime(true);
                    $sample = $this->disk($directory, $size, $run, $stop);
                    $costMs[$size] = $sample['operation_ms'] = self::ms($began);
                    $run['disk'][] = $sample;
                    $previous = $size;
                } catch (JobError $failure) {
                    $run['disk'][] = ['target_bytes' => $size, 'error' => $failure->reason];
                    return;
                }
            }
        }
        $run['warnings'] = array_values(array_unique($run['warnings']));
    }

    private static function diskSampleComplete(array $sample): bool
    {
        return !isset($sample['error']) && $sample['read_bytes'] === $sample['target_bytes'] && $sample['sync_ms'] !== null;
    }

    private static function diskCoverage(array $run): array
    {
        $coverage = $run['disk_coverage'];
        $coverage['completed_samples'] = count(array_filter($run['disk'], self::diskSampleComplete(...)));
        $coverage['complete'] = $coverage['planned_samples'] > 0
            && $coverage['completed_samples'] === $coverage['planned_samples'] && count($run['checkpoints']) === 3;
        return $coverage;
    }

    private static function diskSummary(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['target_bytes']][] = $row;
        }
        $summary = [];
        foreach ($groups as $size => $samples) {
            $entry = [
                'target_bytes' => $size, 'samples' => count($samples),
                'errors' => count(array_filter($samples, static fn(array $sample): bool => isset($sample['error']))),
                'incomplete' => count(array_filter(
                    $samples, static fn(array $sample): bool => !isset($sample['error']) && $sample['read_bytes'] !== $size
                )),
            ];
            $eligible = array_filter($samples, self::diskSampleComplete(...));
            foreach (['write_bytes_per_second', 'read_bytes_per_second', 'flush_ms', 'sync_ms'] as $metric) {
                $observed = array_filter(array_column($eligible, $metric), 'is_numeric');
                $mean = $observed === [] ? null : array_sum($observed) / count($observed);
                $entry[$metric] = [
                    'samples' => count($observed), 'mean' => $mean,
                    'sample_variance' => count($observed) < 2 ? null : array_sum(array_map(
                        static fn(float $value): float => ($value - $mean) ** 2, $observed
                    )) / (count($observed) - 1),
                ];
            }
            $summary[] = $entry;
        }
        return $summary;
    }

    private function disk(string $directory, int $size, array &$run, callable $stop): array
    {
        $path = $directory . '/disk';
        $createdAt = hrtime(true);
        $file = open_private_file($path, 'x+b');
        $creation = self::ms($createdAt);
        if ($file === false) {
            throw new JobError('disk_create', 'فایل نمونه ایجاد نشد.', 503);
        }
        $bytes = $read = 0;
        $writeMs = $readMs = 0.0;
        $flushMs = $syncMs = $linkMs = null;
        $linkSupported = null;
        try {
            while ($bytes < $size && !$stop()) {
                $block = random_bytes(min(self::BLOCK, $size - $bytes));
                $began = hrtime(true);
                $written = @fwrite($file, $block);
                $writeMs += self::ms($began);
                if ($written !== false) {
                    $bytes += $written;
                    $run['disk_written_bytes'] += $written;
                    $run['disk_peak_bytes'] = max($run['disk_peak_bytes'], $bytes);
                }
                if ($written !== strlen($block)) {
                    throw new JobError('disk_write', 'نوشتن نمونه کامل نشد.', 503);
                }
            }
            if ($bytes === $size && !$stop()) {
                $began = hrtime(true);
                $flushed = @fflush($file);
                $flushMs = self::ms($began);
                if (!$flushed) {
                    throw new JobError('disk_flush', 'تخلیه بافر نمونه انجام نشد.', 503);
                }
                $began = hrtime(true);
                $synced = function_exists('fsync') && @fsync($file);
                $syncMs = $synced ? self::ms($began) : null;
                if (!rewind($file)) {
                    throw new JobError('disk_rewind', 'خواندن مجدد نمونه ممکن نیست.', 503);
                }
                $began = hrtime(true);
                while ($read < $bytes && !$stop()) {
                    $block = @fread($file, min(self::BLOCK, $bytes - $read));
                    if ($block === false || $block === '') {
                        throw new JobError('disk_read', 'خواندن نمونه کامل نشد.', 503);
                    }
                    $read += strlen($block);
                }
                $readMs = self::ms($began);
                if (!$stop() && function_exists('link')) {
                    $began = hrtime(true);
                    $linkSupported = @link($path, $directory . '/link');
                    $linkMs = $linkSupported ? self::ms($began) : null;
                }
            }
        } finally {
            fclose($file);
            $this->removeFixture($directory . '/link');
            $began = hrtime(true);
            $deleted = $this->removeFixture($path);
            $deleteMs = $deleted ? self::ms($began) : null;
        }
        if (!$deleted) {
            throw new JobError('disk_delete', 'پاکسازی فایل نمونه کامل نشد.', 503);
        }
        return [
            'target_bytes' => $size, 'bytes' => $bytes, 'read_bytes' => $read,
            'write_ms' => $writeMs, 'read_ms' => $readMs, 'flush_ms' => $flushMs, 'sync_ms' => $syncMs,
            'write_bytes_per_second' => $bytes === $size && $syncMs !== null
                ? self::rate($bytes, $writeMs + $flushMs + $syncMs) : null,
            'read_bytes_per_second' => $read === $size ? self::rate($read, $readMs) : null,
            'read_cache' => 'possible', 'created_ms' => $creation, 'delete_ms' => $deleteMs,
            'hard_link' => $linkSupported, 'hard_link_ms' => $linkMs,
        ];
    }

    private function checkpoint(string $directory, array &$run): array
    {
        $started = hrtime(true);
        $lock = LockManager::require('optimizer-benchmark-checkpoint');
        $lockMs = self::ms($started);
        $stage = $directory . '/checkpoint-stage';
        $target = $directory . '/checkpoint';
        $handle = null;
        try {
            $began = hrtime(true);
            $contents = json_encode([
                'offset' => 8388608, 'state' => 'sample', 'updated_at' => time(),
                'state_data' => str_repeat('p', 4096),
            ], JSON_THROW_ON_ERROR);
            $encodeMs = self::ms($began);
            $began = hrtime(true);
            $handle = open_private_file($stage, 'xb');
            if ($handle === false) {
                throw new JobError('checkpoint_create', 'فایل نمونهٔ Checkpoint ایجاد نشد.', 503);
            }
            $written = @fwrite($handle, $contents);
            if (is_int($written)) {
                $run['disk_written_bytes'] += $written;
                clearstatcache(true, $target);
                $oldBytes = @filesize($target);
                $run['disk_peak_bytes'] = max($run['disk_peak_bytes'], $written + ($oldBytes ?: 0));
            }
            if ($written !== strlen($contents) || !@fflush($handle)) {
                throw new JobError('checkpoint_write', 'ثبت نمونهٔ Checkpoint کامل نشد.', 503);
            }
            $writeMs = self::ms($began);
            $began = hrtime(true);
            if (!function_exists('fsync') || !@fsync($handle)) {
                throw new JobError('checkpoint_sync', 'همگام‌سازی نمونهٔ Checkpoint کامل نشد.', 503);
            }
            $syncMs = self::ms($began);
            fclose($handle);
            $began = hrtime(true);
            if (!@rename($stage, $target)) {
                throw new JobError('checkpoint_rename', 'انتشار نمونهٔ Checkpoint انجام نشد.', 503);
            }
            $renameMs = self::ms($began);
            $began = hrtime(true);
            $dirSynced = ProgressManager::syncDirectory($directory);
            $directorySyncMs = $dirSynced ? self::ms($began) : null;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            $this->removeFixture($stage);
            $began = hrtime(true);
            LockManager::release($lock);
            $releaseMs = self::ms($began);
        }
        return [
            'encoding_ms' => $encodeMs, 'write_ms' => $writeMs, 'sync_ms' => $syncMs, 'rename_ms' => $renameMs,
            'directory_sync_ms' => $directorySyncMs, 'checkpoint_ms' => self::ms($started),
            'lock_acquire_ms' => $lockMs, 'lock_release_ms' => $releaseMs, 'metadata_bytes' => strlen($contents),
        ];
    }

    private function network(array &$run, HttpClient $client, array $urls, float $deadline, callable $stop): void
    {
        $samples = match ($run['mode']) {
            'quick' => [8, 16],
            'standard' => [8, 16, 32, 64],
            default => [8, 16, 32, 64, 64, 64],
        };
        foreach ($urls as $index => $url) {
            $remainingSources = count($urls) - $index;
            $sourceBudget = (int)(($run['limits']['traffic_bytes'] - $run['traffic_bytes']) / $remainingSources);
            $sourceCeiling = $run['traffic_bytes'] + $sourceBudget;
            $now = microtime(true);
            $sourceDeadline = $now + max(0, $deadline - $now) / $remainingSources;
            $sourceId = OptimizerStore::sourceId($url, $this->root);
            if ($sourceBudget < self::HTTP_RESERVE + 262144) {
                $run['warnings'][] = 'traffic_budget_too_small_for_selected_sources';
                break;
            }
            $offset = 0;
            foreach ($samples as $mib) {
                if ($stop() || microtime(true) >= $sourceDeadline) {
                    break;
                }
                $available = $sourceCeiling - $run['traffic_bytes'] - self::HTTP_RESERVE;
                if ($available < 262144 || ($offset > 0 && $available < $mib * self::MIB)) {
                    break;
                }
                $size = min($available, $mib * self::MIB);
                // Use a single bounded body sample when the server ignores Range.
                $range = [$offset, $offset + $size - 1];
                $row = $this->sample($client, $url, $sourceId, $sourceDeadline, $range, $size, $stop);
                $this->addNetwork($run, $row);
                if ($offset === 0 && in_array($row['status'], [400, 405, 416, 501], true)
                    && $sourceCeiling - $run['traffic_bytes'] > self::HTTP_RESERVE + 262144 && !$stop()
                    && microtime(true) < $sourceDeadline) {
                    $available = $sourceCeiling - $run['traffic_bytes'] - self::HTTP_RESERVE;
                    $this->addNetwork($run, $this->sample(
                        $client, $url, $sourceId, $sourceDeadline, null, min($size, $available), $stop
                    ));
                    break;
                }
                if ($row['quality'] !== 'measured_range' || !is_int($row['total_source_bytes'])) {
                    break;
                }
                $offset += $row['bytes'];
                if ($offset >= $row['total_source_bytes']) {
                    break; // An already read small file does not need another request.
                }
            }
        }
    }

    private function addNetwork(array &$run, array $row): void
    {
        $run['network'][] = $row;
        $run['network_payload_bytes'] += $row['payload_bytes'];
        $run['http_header_bytes'] += $row['header_bytes'];
        $run['http_request_bytes'] += $row['request_bytes'];
        $run['traffic_bytes'] = $run['network_payload_bytes'] + $run['http_header_bytes'] + $run['http_request_bytes'];
        if ($run['traffic_bytes'] > $run['limits']['traffic_bytes']) {
            $run['warnings'][] = 'observed_traffic_limit_exceeded';
            $this->save($run);
            throw new JobError('benchmark_traffic_budget', 'آزمون پس از رسیدن به سقف شبکه متوقف شد.', 503);
        }
        $this->save($run);
    }

    private function sample(
        HttpClient $client, string $url, ?string $sourceId, float $deadline, ?array $range, int $cap, callable $stop
    ): array {
        $hops = [];
        $bytes = $stalls = 0;
        $firstData = $lastData = $longestGap = null;
        $firstLength = 0;
        $state = ['status' => 0, 'mode' => $range === null ? 'continuous' : 'range', 'range_header_valid' => null,
            'total_source_bytes' => null, 'length' => null, 'validator' => null, 'error' => null];
        $budgetStop = false;
        $started = hrtime(true);
        try {
            $response = $client->request(
                $url,
                $deadline,
                static function (int $status, array $headers, string $effectiveUrl) use (&$state, $range): bool {
                    $state = self::networkHeaders($status, $headers, $effectiveUrl, $range);
                    return $state['error'] === null;
                },
                static function (string $data) use (
                    &$bytes, &$stalls, &$firstData, &$firstLength, &$lastData, &$longestGap, &$budgetStop, &$state, $cap
                ): bool {
                    $now = hrtime(true);
                    $length = strlen($data);
                    if ($lastData !== null) {
                        $gap = ($now - $lastData) / 1e6;
                        $longestGap = max($longestGap ?? 0, $gap);
                        $stalls += (int)($gap >= 2000);
                    } else {
                        $firstData = $now;
                        $firstLength = $length;
                    }
                    $lastData = $now;
                    $expected = $state['length'] ?? $cap;
                    if ($bytes + $length > $expected && ($state['mode'] === 'range' || $expected < $cap)) {
                        $state['error'] = 'invalid_length';
                        return false;
                    }
                    $bytes += min($length, $cap - $bytes);
                    if ($state['mode'] === 'continuous' && $bytes === $cap && ($state['length'] ?? PHP_INT_MAX) > $cap) {
                        $budgetStop = true;
                        return false;
                    }
                    return true;
                },
                static fn(): bool => $stop() || microtime(true) >= $deadline,
                range: $range,
                observe: static function (array $hop) use (&$hops): void {
                    $hops[] = $hop;
                }
            );
            $errno = $response['errno'];
        } catch (JobError $failure) {
            $state['error'] = $failure->reason;
            $errno = null;
        }
        $duration = self::ms($started);
        $timeStop = ($errno === 28 || $errno === 42) && microtime(true) >= $deadline - 0.05;
        $error = $state['error'];
        $termination = 'response_complete';
        if ($error !== null) {
            $termination = 'rejected';
        } elseif ($budgetStop) {
            $termination = 'payload_budget';
        } elseif ($timeStop) {
            $termination = 'time_budget';
        } elseif ($errno === 42 && $stop()) {
            $termination = 'cancelled';
        } elseif ($errno !== 0) {
            $error = $errno === 28 ? 'network_timeout' : 'network_error';
            $termination = 'network_failure';
        } elseif ($state['length'] !== null && $state['length'] !== $bytes) {
            $error = 'invalid_length';
            $termination = 'rejected';
        }
        $quality = 'unavailable';
        if ($error === null && $bytes > 0) {
            $quality = match (true) {
                $termination === 'time_budget' => 'partial_time_budget',
                $termination === 'cancelled' => 'unavailable',
                $state['mode'] === 'range' => 'measured_range',
                default => 'limited_continuous',
            };
        }
        $lastHop = $hops[array_key_last($hops)] ?? [];
        $dns = array_filter(array_column($hops, 'dns_ms'), static fn(mixed $value): bool => $value !== null);
        $redirects = array_filter($hops, static fn(array $hop): bool => $hop['redirect']);
        $bodyMs = $firstData === null || $lastData === null ? 0.0 : ($lastData - $firstData) / 1e6;
        return [
            'source_id' => $sourceId, 'mode' => $state['mode'], 'status' => $state['status'], 'error' => $error,
            'curl_errno' => in_array($termination, ['payload_budget', 'time_budget', 'cancelled'], true) ? null : $errno,
            'requested_range' => $range, 'range_header_valid' => $state['range_header_valid'], 'quality' => $quality,
            'range' => $quality === 'measured_range' ? true : ($state['status'] === 200 ? false : null),
            'validator' => $state['validator'], 'total_source_bytes' => $state['total_source_bytes'],
            'resumable' => $quality === 'measured_range' ? $state['validator'] !== null : ($state['status'] === 200 ? false : null),
            'termination' => $termination, 'rate_limited' => $state['status'] === 429, 'bytes' => $bytes,
            'bytes_per_second' => $quality === 'unavailable' ? null : self::rate($bytes, $duration),
            'body_bytes_per_second' => $quality !== 'unavailable' && $bodyMs >= 1 ? self::rate(max(0, $bytes - $firstLength), $bodyMs) : null,
            'payload_bytes' => array_sum(array_column($hops, 'payload_bytes')),
            'header_bytes' => array_sum(array_column($hops, 'header_bytes')),
            'request_bytes' => array_sum(array_column($hops, 'request_bytes')),
            'stall_events' => $stalls, 'longest_body_gap_ms' => $longestGap,
            'connection_reuse' => 'unknown_new_handle_per_request', 'hops' => $hops,
            'timings' => [
                'resolve_ms' => $dns === [] ? null : array_sum($dns),
                'tcp_ms' => $lastHop['tcp_ms'] ?? null, 'tls_ms' => $lastHop['tls_ms'] ?? null,
                'ttfb_ms' => $lastHop['ttfb_ms'] ?? null, 'total_ms' => $duration,
                'redirect_ms' => array_sum(array_column($redirects, 'total_ms')), 'requests' => count($hops),
            ],
        ];
    }

    private static function networkHeaders(int $status, array $headers, string $effectiveUrl, ?array $range): array
    {
        $state = [
            'status' => $status, 'mode' => $status === 206 ? 'range' : 'continuous', 'range_header_valid' => null,
            'total_source_bytes' => null, 'length' => null, 'validator' => HttpClient::identity($headers, $effectiveUrl)['kind'] ?? null,
            'error' => null,
        ];
        if ($status !== 200 && $status !== 206) {
            return array_replace($state, ['error' => 'http_error']);
        }
        $type = strtolower(trim(explode(';', HttpClient::single($headers, 'content-type') ?? '', 2)[0]));
        if (count($headers['content-type'] ?? []) > 1 || str_starts_with($type, 'multipart/')
            || in_array($type, ['text/html', 'application/xhtml+xml', 'application/json', 'text/json', 'text/xml', 'application/xml'], true)
            || str_ends_with($type, '+json') || str_ends_with($type, '+xml')
            || (isset($headers['content-encoding']) && strtolower(HttpClient::single($headers, 'content-encoding') ?? '') !== 'identity')) {
            return array_replace($state, ['error' => 'invalid_content']);
        }
        $length = parse_bytes(HttpClient::single($headers, 'content-length') ?? '');
        $encoding = strtolower(HttpClient::single($headers, 'transfer-encoding') ?? '');
        if ((isset($headers['content-length']) && $length === null)
            || (isset($headers['transfer-encoding']) && ($encoding !== 'chunked' || $length !== null))) {
            return array_replace($state, ['error' => 'invalid_length']);
        }
        if ($status === 206) {
            $header = HttpClient::single($headers, 'content-range') ?? '';
            if ($range === null || !preg_match('/\Abytes ([0-9]+)-([0-9]+)\/([0-9]+)\z/iD', $header, $match)
                || parse_bytes($match[1]) !== $range[0] || ($end = parse_bytes($match[2])) === null
                || ($total = parse_bytes($match[3])) === null || $end < $range[0] || $end >= $total || $end > $range[1]
                || ($length !== null && $length !== $end - $range[0] + 1)) {
                return array_replace($state, ['error' => 'invalid_range', 'range_header_valid' => false]);
            }
            return array_replace($state, ['length' => $end - $range[0] + 1, 'total_source_bytes' => $total, 'range_header_valid' => true]);
        }
        return array_replace($state, [
            'length' => $length, 'total_source_bytes' => $length,
            'error' => isset($headers['content-range']) ? 'invalid_range' : null,
        ]);
    }

    private function recover(): array
    {
        $run = $this->latest();
        if ($run['state'] === 'running') {
            $run['state'] = $this->cancelRequested($run['id']) ? 'cancelled' : 'interrupted';
            $run['finished_at'] = time();
            $run['warnings'][] = 'worker_interrupted';
            if (!$this->cleanup($run['id'])) {
                $run['warnings'][] = 'cleanup_pending';
            }
            $this->save($run);
            $this->archive($run);
        } elseif (in_array('cleanup_pending', $run['warnings'] ?? [], true) && $this->cleanup($run['id'])) {
            $run['warnings'] = array_values(array_diff($run['warnings'], ['cleanup_pending']));
            $this->save($run);
            $this->archive($run);
        }
        return $run;
    }

    private function latest(): array
    {
        $run = OptimizerStore::read($this->reportPath('latest'), 131072);
        return self::validReport($run) ? $run : ['state' => 'idle'];
    }

    private static function validReport(?array $run): bool
    {
        return ($run['schema_version'] ?? null) === 1 && is_string($run['id'] ?? null)
            && preg_match('/\A[a-f0-9]{32}\z/D', $run['id']) === 1 && is_int($run['started_at'] ?? null)
            && in_array($run['state'] ?? null, ['running', 'cancelled', 'interrupted', 'failed', 'completed', 'insufficient_data'], true)
            && is_array($run['warnings'] ?? null);
    }

    private function cancelRequested(string $id): bool
    {
        return (OptimizerStore::read($this->reportPath('cancel'), 1024)['id'] ?? null) === $id;
    }

    private function archive(array $run): void
    {
        OptimizerStore::write($this->reportPath('history'), ['runs' => $this->recent($run)]);
    }

    private function recent(array $run): array
    {
        $archive = OptimizerStore::read($this->reportPath('history'))['runs'] ?? [];
        $candidates = [$run, ...(is_array($archive) ? array_slice($archive, 0, self::HISTORY_LIMIT) : [])];
        $recent = [];
        foreach ($candidates as $candidate) {
            if (is_array($candidate) && self::validReport($candidate) && $candidate['state'] !== 'running'
                && $candidate['started_at'] >= time() - self::RETENTION) {
                $recent[$candidate['id']] ??= $candidate;
            }
        }
        return array_slice(array_values($recent), 0, self::HISTORY_LIMIT);
    }

    private function save(array $run): void
    {
        OptimizerStore::write($this->reportPath('latest'), $run);
    }

    private function reportPath(string $file): string
    {
        return $this->root . '/benchmarks/' . $file . '.json';
    }

    private function fixtureDirectory(string $id): string
    {
        return $this->root . '/temp/benchmark-' . $id;
    }

    private function cleanup(string $id): bool
    {
        $directory = $this->fixtureDirectory($id);
        clearstatcache(true, $directory);
        $entry = @lstat($directory);
        if ($entry === false) {
            return !is_link($directory);
        }
        if (($entry['mode'] & 0170000) !== 0040000 || is_link($directory)) {
            return false;
        }
        $real = realpath($directory);
        if ($real === false) {
            return false;
        }
        $real = str_replace('\\', '/', $real);
        if (PHP_OS_FAMILY === 'Windows' ? strcasecmp($real, $directory) !== 0 : $real !== $directory) {
            return false;
        }
        foreach (self::FIXTURES as $name) {
            $this->removeFixture($directory . '/' . $name);
        }
        return @rmdir($directory);
    }

    private function removeFixture(string $path): bool
    {
        clearstatcache(true, $path);
        $entry = @lstat($path);
        return !is_link($path) && ($entry === false || (($entry['mode'] & 0170000) === 0100000 && @unlink($path)));
    }

    private static function ms(int|float $started): float
    {
        return (hrtime(true) - $started) / 1e6;
    }

    private static function rate(int $bytes, float $ms): ?float
    {
        return $bytes > 0 && $ms > 0 ? $bytes * 1000 / $ms : null;
    }
}
