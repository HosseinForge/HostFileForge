<?php
declare(strict_types=1);

final class OptimizerMonitor
{
    private const RETENTION = 30 * 86400;
    private const FILE_LIMIT = 768 * 1024;
    private const SAMPLE_LIMIT = 240;
    private const FILE = '/metrics/activity.jsonl';
    private const LOCK = 'optimizer-monitor';

    private const NUMERIC = [
        'at', 'elapsed_ms', 'network_ms', 'requests', 'range_requests', 'payload_bytes', 'dns_ms', 'tcp_ms',
        'tls_ms', 'ttfb_ms', 'redirects', 'checkpoint_ms', 'checkpoint_count', 'fsync_count', 'fsync_ms',
        'metadata_ms', 'metadata_count', 'verification_ms', 'finalization_ms', 'replay_bytes', 'speed_bps',
        'bytes_written', 'downloaded', 'start_offset', 'total', 'http', 'curl_errno', 'attempt', 'retry_count',
        'queue_ms', 'between_steps_ms', 'retry_wait_ms', 'peak_memory', 'cpu_ms', 'budget_seconds', 'startup_ms',
        'scheduler_ms', 'step_ms', 'steps', 'contention', 'start_at_ms', 'end_at_ms', 'max_execution_seconds',
        'recorded_at_ms',
    ];
    private const LABELS = [
        'event', 'uid', 'instance', 'source_id', 'revision', 'execution', 'state', 'previous_state',
        'transfer_mode', 'reason', 'php', 'sapi', 'validator_type', 'profile',
    ];

    public static function enabled(): bool
    {
        return (FILMBAZ['optimizer_monitor'] ?? true) === true;
    }

    public static function cpuMs(): ?float
    {
        $value = function_exists('getrusage') ? @getrusage() : false;
        if (!is_array($value)
            || !isset($value['ru_utime.tv_sec'], $value['ru_utime.tv_usec'], $value['ru_stime.tv_sec'], $value['ru_stime.tv_usec'])) {
            return null;
        }
        return 1000.0 * ($value['ru_utime.tv_sec'] + $value['ru_stime.tv_sec'])
            + ($value['ru_utime.tv_usec'] + $value['ru_stime.tv_usec']) / 1000.0;
    }

    public static function control(array $job, string $previous): void
    {
        self::record('control', [
            'uid' => $job['uid'], 'instance' => $job['instance'] ?? null, 'state' => $job['status'],
            'previous_state' => $previous, 'reason' => $job['reason'], 'downloaded' => $job['downloaded'],
            'total' => $job['total'], 'transfer_mode' => $job['transfer_mode'] ?? null,
        ], $job['url']);
    }

    private static function matchedProfile(): ?string
    {
        static $profile = false;
        if ($profile !== false) {
            return $profile;
        }
        $profile = null;
        $effective = OptimizerConfig::performance(FILMBAZ);
        $retryKeys = ['max_retries', 'retry_base_seconds', 'retry_max_seconds', 'retry_after_max_seconds'];
        if (array_intersect($retryKeys, FILMBAZ_BASE['optimizer_explicit_keys']) !== []
            || array_intersect_key($effective, array_flip($retryKeys))
                !== array_intersect_key(OptimizerConfig::performance(FILMBAZ_BASE), array_flip($retryKeys))
            || (defined('FILMBAZ_WORKER_BUDGET') && FILMBAZ_WORKER_BUDGET !== $effective['worker_budget_seconds'])) {
            return null;
        }
        $profiles = require dirname(__DIR__) . '/config.profiles.php';
        foreach ($profiles as $name => $values) {
            if ($values == array_intersect_key($effective, $values)) {
                $profile = $name;
                break;
            }
        }
        return $profile;
    }

    public static function record(string $event, array $fields, ?string $url = null): void
    {
        if (!self::enabled()) {
            return;
        }
        $lock = null;
        try {
            $root = OptimizerStore::root(['metrics']);
            $lock = LockManager::acquire(self::LOCK);
            if ($lock === null) {
                return; // A report, cleanup or another worker may hold the nonblocking metrics lock.
            }
            $record = self::sanitize([
                'at' => time(), 'recorded_at_ms' => (int)floor(microtime(true) * 1000),
                'event' => $event, 'revision' => FILMBAZ['optimizer_revision'] ?? 'manual', 'profile' => self::matchedProfile(),
                'source_id' => $url === null ? null : OptimizerStore::sourceId($url, $root),
            ] + $fields);
            $line = "\n" . json_encode($record, JSON_THROW_ON_ERROR) . "\n";
            $path = $root . self::FILE;
            $current = self::entry($path);
            $previous = self::entry($path . '.1');
            $cutoff = time() - self::RETENTION;
            if ($previous !== null && $previous['mtime'] < $cutoff) {
                @unlink($path . '.1');
            }
            if ($current !== null && ($current['size'] + strlen($line) > self::FILE_LIMIT || $current['mtime'] < $cutoff)) {
                if (!@rename($path, $path . '.1')) {
                    return;
                }
            }
            $file = self::open($path, 'ab');
            if (is_resource($file)) {
                try {
                    @fwrite($file, $line);
                } finally {
                    fclose($file);
                }
            }
        } catch (Throwable) {
            // Monitoring is best effort. A metrics/storage failure must not change any Download Job result.
        } finally {
            LockManager::release($lock);
        }
    }

    public static function clear(string $root): void
    {
        $lock = LockManager::require(self::LOCK);
        try {
            $path = $root . self::FILE;
            $entries = [$path => self::entry($path), $path . '.1' => self::entry($path . '.1')];
            foreach ($entries as $file => $entry) {
                if ($entry !== null && !@unlink($file)) {
                    throw new JobError('metrics_storage', 'حذف اطلاعات پایش کامل نشد.', 503);
                }
            }
        } finally {
            LockManager::release($lock);
        }
    }

    public static function summary(string $root): array
    {
        [$buckets, $available] = self::snapshot($root);
        $samples = $buckets['step'] ?? [];
        $controls = $buckets['control'] ?? [];
        $sources = $revisions = $jobs = [];
        foreach ($samples as $row) {
            if (isset($row['source_id'])) {
                self::group($sources[$row['source_id']], $row);
            }
            if (isset($row['revision'])) {
                self::group($revisions[$row['revision']], $row);
            }
        }
        $timeline = array_merge($samples, $controls);
        usort($timeline, static fn(array $a, array $b): int => ($a['recorded_at_ms'] ?? $a['at'] * 1000)
            <=> ($b['recorded_at_ms'] ?? $b['at'] * 1000));
        foreach ($timeline as $row) {
            if (isset($row['uid'])) {
                self::group($jobs[$row['instance'] ?? $row['uid']], $row);
            }
        }
        foreach ($sources as &$entry) {
            self::finishGroup($entry);
        }
        unset($entry);
        foreach ($revisions as &$entry) {
            self::finishGroup($entry);
        }
        unset($entry);
        foreach ($jobs as &$entry) {
            self::finishGroup($entry);
        }
        unset($entry);
        return [
            'enabled' => self::enabled(), 'available' => $available,
            'retention_days' => intdiv(self::RETENTION, 86400), 'max_bytes' => self::FILE_LIMIT * 2,
            'samples' => $samples, 'controls' => $controls, 'sources' => $sources,
            'revisions' => $revisions, 'jobs' => $jobs, 'scheduler' => self::scheduler($buckets['worker'] ?? []),
            'post_apply' => self::postApply($samples),
        ];
    }

    public static function schedulerSummary(string $root): array
    {
        [$buckets] = self::snapshot($root, ['worker']);
        return self::scheduler($buckets['worker'] ?? []);
    }

    /** @return array{at: int, scheduled: bool}|null Latest recorded worker event, without initializing storage or locks. */
    public static function observedWorker(): ?array
    {
        $root = StorageInitializer::optimizerPath(FILMBAZ);
        $metrics = $root . '/metrics';
        if (!FileOperationStore::exists($metrics)) {
            return null;
        }
        StorageInitializer::inspectDirectory($metrics);
        $latest = null;
        foreach ([$root . self::FILE . '.1', $root . self::FILE] as $path) {
            $entry = self::entry($path);
            if ($entry === null || $entry['size'] > self::FILE_LIMIT) {
                continue;
            }
            $file = self::open($path, 'rb');
            if ($file === false) {
                continue;
            }
            try {
                $offset = max(0, $entry['size'] - 65536);
                if (fseek($file, $offset) !== 0) {
                    continue;
                }
                $tail = stream_get_contents($file, 65536);
                if ($tail === false) {
                    continue;
                }
                $lines = explode("\n", $tail);
                if ($offset !== 0) {
                    array_shift($lines);
                }
                array_pop($lines); // Ignore a concurrent writer's incomplete record.
                foreach ($lines as $line) {
                    $row = json_decode($line, true, 4);
                    $at = $row['at'] ?? null;
                    $execution = $row['execution'] ?? null;
                    if (($row['event'] ?? null) === 'worker' && is_int($at) && $at <= time()
                        && $at >= time() - self::RETENTION && $at >= ($latest['at'] ?? 0)
                        && in_array($execution, ['cli', 'cron'], true)) {
                        $latest = ['at' => $at, 'scheduled' => $execution === 'cron'];
                    }
                }
            } finally {
                fclose($file);
            }
        }
        return $latest;
    }

    private static function snapshot(string $root, array $events = ['step', 'control', 'worker']): array
    {
        $buckets = [];
        $lock = LockManager::acquire(self::LOCK, LOCK_SH);
        if ($lock !== null) {
            try {
                $path = $root . self::FILE;
                $cutoff = time() - self::RETENTION;
                foreach ([$path . '.1', $path] as $file) {
                    self::read($file, $cutoff, $events, $buckets);
                }
            } finally {
                LockManager::release($lock);
            }
        }
        foreach ($buckets as $type => $rows) {
            $buckets[$type] = array_slice($rows, -self::SAMPLE_LIMIT);
        }
        return [$buckets, $lock !== null];
    }

    private static function entry(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return null;
        }
        if (($stat['mode'] & 0170000) !== 0100000 || is_link($path) || $stat['nlink'] !== 1
            || (PHP_OS_FAMILY !== 'Windows' && ($stat['mode'] & 0077) !== 0)) {
            throw new JobError('metrics_storage', 'مسیر داده‌های پایش معتبر نیست.', 503);
        }
        return $stat;
    }

    /** @return resource|false */
    private static function open(string $path, string $mode)
    {
        self::entry($path);
        $file = open_private_file($path, $mode);
        if ($file === false) {
            return false;
        }
        try {
            $named = self::entry($path);
            $opened = fstat($file);
            if ($named !== null && $opened !== false && $named['dev'] === $opened['dev'] && $named['ino'] === $opened['ino']) {
                return $file;
            }
        } catch (Throwable $failure) {
            fclose($file);
            throw $failure;
        }
        fclose($file);
        return false;
    }

    private static function read(string $path, int $cutoff, array $events, array &$buckets): void
    {
        $entry = self::entry($path);
        if ($entry === null || $entry['size'] > self::FILE_LIMIT || $entry['mtime'] < $cutoff) {
            return;
        }
        $file = self::open($path, 'rb');
        if ($file === false) {
            return;
        }
        $bytes = 0;
        try {
            while ($bytes < self::FILE_LIMIT && ($line = fgets($file, 2048)) !== false) {
                $bytes += strlen($line);
                $row = json_decode($line, true, 4);
                if (!is_array($row) || !is_int($row['at'] ?? null) || $row['at'] < $cutoff
                    || $row['at'] > time() || !in_array($row['event'] ?? null, $events, true)) {
                    continue;
                }
                $event = $row['event'];
                $buckets[$event][] = self::sanitize($row);
                if (count($buckets[$event]) >= 2 * self::SAMPLE_LIMIT) {
                    $buckets[$event] = array_slice($buckets[$event], -self::SAMPLE_LIMIT);
                }
            }
        } finally {
            fclose($file);
        }
    }

    private static function sanitize(array $fields): array
    {
        $safe = [];
        foreach (self::NUMERIC as $key) {
            $value = $fields[$key] ?? null;
            if ((is_int($value) || is_float($value)) && is_finite($value) && $value >= 0) {
                $safe[$key] = is_float($value) ? round($value, 3) : $value;
            }
        }
        foreach (self::LABELS as $key) {
            $value = $fields[$key] ?? null;
            if (is_string($value) && preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/D', $value) === 1) {
                $safe[$key] = $value;
            }
        }
        return $safe;
    }

    private static function group(?array &$entry, array $row): void
    {
        $atMs = $row['recorded_at_ms'] ?? $row['at'] * 1000;
        $entry ??= [
            'sample_count' => 0, 'speeds_bps' => [], 'retry_samples' => 0, 'error_samples' => 0,
            'range_samples' => 0, 'request_samples' => 0, 'stall_samples' => 0, 'timeout_samples' => 0,
            'first_at' => $row['at'], 'last_at' => $row['at'], 'first_at_ms' => $atMs, 'last_at_ms' => $atMs,
        ];
        $entry['first_at'] = min($entry['first_at'], $row['at']);
        $entry['first_at_ms'] = min($entry['first_at_ms'], $atMs);
        if ($atMs >= $entry['last_at_ms']) {
            $entry['last_at'] = $row['at'];
            $entry['last_at_ms'] = $atMs;
            $entry['last_state'] = $row['state'] ?? null;
            $entry['last_reason'] = $row['reason'] ?? null;
            $entry['downloaded'] = $row['downloaded'] ?? null;
            $entry['total'] = $row['total'] ?? null;
            $entry['uid'] = $row['uid'] ?? null;
        }
        if ($row['event'] !== 'step') {
            return;
        }
        $entry['sample_count']++;
        if (($row['speed_bps'] ?? 0) > 0) {
            $entry['speeds_bps'][] = $row['speed_bps'];
            if (isset($row['instance']) || isset($row['uid'])) {
                $entry['speed_jobs'][$row['instance'] ?? $row['uid']] = true;
            }
        }
        if (($row['requests'] ?? 0) > 0) {
            $entry['request_samples']++;
            $entry['range_samples'] += (int)(($row['http'] ?? 0) === 206 && ($row['bytes_written'] ?? 0) > 0);
        }
        $entry['retry_samples'] += (int)(($row['state'] ?? '') === 'retrying');
        $entry['stall_samples'] += (int)(($row['reason'] ?? '') === 'stall');
        $entry['timeout_samples'] += (int)(($row['curl_errno'] ?? 0) === 28 && isset($row['reason']));
        $error = isset($row['reason']) && !in_array($row['reason'], ['user_cancelled', 'user_paused'], true);
        $entry['error_samples'] += (int)$error;
        foreach (['elapsed_ms', 'bytes_written', 'payload_bytes', 'queue_ms', 'between_steps_ms', 'network_ms', 'retry_wait_ms',
            'checkpoint_ms', 'checkpoint_count', 'fsync_ms', 'fsync_count', 'metadata_ms', 'requests', 'range_requests',
            'dns_ms', 'tcp_ms', 'tls_ms', 'ttfb_ms', 'redirects', 'replay_bytes',
            'verification_ms', 'finalization_ms', 'cpu_ms'] as $field) {
            if (isset($row[$field])) {
                $entry[$field] = ($entry[$field] ?? 0) + $row[$field];
            }
        }
        if (isset($row['peak_memory'])) {
            $entry['peak_memory'] = max($entry['peak_memory'] ?? 0, $row['peak_memory']);
        }
    }

    private static function finishGroup(array &$entry): void
    {
        $entry['speed_job_count'] = count($entry['speed_jobs'] ?? []);
        unset($entry['speed_jobs']);
        $entry['retry_rate'] = $entry['sample_count'] > 0 ? $entry['retry_samples'] / $entry['sample_count'] : null;
        $entry['error_rate'] = $entry['sample_count'] > 0 ? $entry['error_samples'] / $entry['sample_count'] : null;
        $entry['range_rate'] = $entry['request_samples'] > 0 ? $entry['range_samples'] / $entry['request_samples'] : null;
        if ($entry['speeds_bps'] !== []) {
            $entry['median_speed_bps'] = self::median($entry['speeds_bps']);
            $entry['minimum_speed_bps'] = min($entry['speeds_bps']);
            $entry['maximum_speed_bps'] = max($entry['speeds_bps']);
            $entry['mean_speed_bps'] = array_sum($entry['speeds_bps']) / count($entry['speeds_bps']);
        }
        $elapsed = $entry['elapsed_ms'] ?? 0;
        if ($elapsed > 0 && ($entry['bytes_written'] ?? 0) > 0) {
            $entry['effective_speed_bps'] = $entry['bytes_written'] * 1000
                / ($elapsed + ($entry['between_steps_ms'] ?? 0) + ($entry['queue_ms'] ?? 0));
        }
    }

    private static function scheduler(array $rows): array
    {
        $interval = FILMBAZ['optimizer_cron_interval_seconds'] ?? null;
        $interval = is_int($interval) && $interval >= 1 && $interval <= 86400 ? $interval : null;
        $scheduled = array_values(array_filter($rows, static fn(array $row): bool => ($row['execution'] ?? '') === 'cron'
            && isset($row['start_at_ms'], $row['end_at_ms'])));
        usort($scheduled, static fn(array $a, array $b): int => $a['start_at_ms'] <=> $b['start_at_ms']);
        $spacing = $idle = [];
        $estimatedMisses = 0;
        $previousStart = $previousEnd = null;
        foreach ($scheduled as $row) {
            if ($previousStart !== null) {
                $gap = ($row['start_at_ms'] - $previousStart) / 1000;
                $spacing[] = $gap;
                if ($interval !== null && $gap > 1.5 * $interval) {
                    $estimatedMisses += max(1, (int)round($gap / $interval) - 1);
                }
            }
            if ($previousEnd !== null) {
                $idle[] = max(0, $row['start_at_ms'] - $previousEnd);
            }
            $previousStart = $row['start_at_ms'];
            $previousEnd = max($previousEnd ?? 0, $row['end_at_ms']);
        }
        $latest = $rows === [] ? [] : $rows[array_key_last($rows)];
        return [
            'status' => $scheduled !== [] ? 'OBSERVED' : 'UNKNOWN',
            'configured_interval_seconds' => $interval, 'starts' => count($rows), 'scheduled_starts' => count($scheduled),
            'observed_interval_seconds' => self::median($spacing),
            'late_interval_count' => $interval === null ? null
                : count(array_filter($spacing, static fn(float $gap): bool => $gap > 1.5 * $interval)),
            'possible_missed_executions' => $interval === null || $spacing === [] ? null : $estimatedMisses,
            'overlap_count' => count(array_filter($rows, static fn(array $row): bool => ($row['state'] ?? null) === 'overlap')),
            'contention_count' => array_sum(array_column($rows, 'contention')),
            'startup_ms' => array_column($rows, 'startup_ms'), 'idle_ms' => $idle,
            'scheduler_overhead_ms' => array_column($rows, 'scheduler_ms'),
            'wall_ms' => array_column($rows, 'elapsed_ms'), 'budget_seconds' => array_column($rows, 'budget_seconds'),
            'version' => $latest['php'] ?? null, 'max_execution_seconds' => $latest['max_execution_seconds'] ?? null,
            'last_at' => $latest['at'] ?? null, 'samples' => $rows,
        ];
    }

    private static function postApply(array $samples): array
    {
        $revision = FILMBAZ['optimizer_revision'] ?? 'manual';
        $groups = [];
        foreach ($samples as $row) {
            if (!isset($row['source_id'], $row['transfer_mode'], $row['total'], $row['revision']) || $row['total'] < 1
                || !in_array($row['execution'] ?? '', ['cli', 'cron', 'web'], true)) {
                continue;
            }
            $scope = implode(':', [
                $row['source_id'], $row['transfer_mode'], $row['execution'], (int)floor(log($row['total'], 2)),
            ]);
            self::group($groups[$scope][$row['revision']], $row);
        }
        $matches = [];
        foreach ($groups as $scope => $variants) {
            $current = $variants[$revision] ?? null;
            if ($current === null) {
                continue;
            }
            foreach ($variants as $previous => $entry) {
                if ($previous === $revision || $entry['last_at_ms'] >= $current['first_at_ms']
                    || count($entry['speed_jobs'] ?? []) < 3 || count($current['speed_jobs'] ?? []) < 3) {
                    continue;
                }
                $after = $current;
                self::finishGroup($entry);
                self::finishGroup($after);
                $delta = $after['median_speed_bps'] / $entry['median_speed_bps'] - 1;
                $matches[] = [
                    'cohort' => $scope, 'previous_revision' => $previous, 'before' => $entry, 'after' => $after,
                    'speed_change_fraction' => $delta,
                    'review_rollback' => $delta <= -0.25 || $after['error_rate'] - $entry['error_rate'] >= 0.25,
                ];
            }
        }
        return [
            'status' => $matches === [] ? 'INSUFFICIENT DATA' : 'OBSERVED',
            'revision' => $revision, 'cohorts' => array_slice($matches, 0, 20),
        ];
    }

    private static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $mid = intdiv(count($values), 2);
        return count($values) % 2 === 0 ? ($values[$mid - 1] + $values[$mid]) / 2 : (float)$values[$mid];
    }
}
