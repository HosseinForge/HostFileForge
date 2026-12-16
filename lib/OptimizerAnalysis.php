<?php
declare(strict_types=1);

final class OptimizerAnalysis
{
    private const MIB = 1048576;
    private const DAY = 86400;
    private const SOURCE_REPORT_LIMIT = 60;
    public const GOALS = ['balanced', 'speed', 'reliability', 'low-resource'];

    /**
     * The measurements remain independent. Synthesized rates and checkpoint
     * exposure are explicitly marked as model outputs.
     */
    public static function analyze(
        array $current,
        array $benchmark,
        array $monitor,
        string $goal = 'balanced',
        array $constraints = []
    ): array {
        if (!in_array($goal, self::GOALS, true)) {
            throw new InvalidArgumentException('Invalid optimization goal');
        }
        $now = time();
        $profiles = require dirname(__DIR__) . '/config.profiles.php';
        $rateGroups = self::sourceGroups($benchmark, $monitor, $now);
        $sources = [];
        $sourceMedians = $bodyMedians = $requestTimes = $firstByteTimes = $connectTimes = $dnsTimes = $tlsTimes = [];
        $sourceCount = $usableSamples = $boundedRangeSamples = 0;
        foreach ($rateGroups as $id => $group) {
            $summary = self::statistics($group['recent']);
            $confidence = self::confidence($summary);
            $usableSamples += $summary['count'];
            $sourceCount += (int)($summary['count'] >= 2);
            $boundedRangeSamples += $group['bounded_range_samples'];
            if ($confidence !== 'insufficient_data') {
                $sourceMedians[] = $summary['median'];
            }
            if ($group['body_recent'] !== []) {
                $bodyMedians[] = self::statistics($group['body_recent'])['median'];
            }
            array_push($requestTimes, ...$group['request_ms']);
            array_push($firstByteTimes, ...$group['ttfb_ms']);
            array_push($connectTimes, ...$group['connect_ms']);
            array_push($dnsTimes, ...$group['dns_ms']);
            array_push($tlsTimes, ...$group['tls_ms']);
            $historical = self::statistics($group['history']);
            $stable = $summary['count'] >= 3 && $summary['p25'] > 0
                && $summary['p75'] / $summary['p25'] < 1.5;
            $sources[$id] = [
                'sample_count' => $summary['count'],
                'active_samples' => $group['active_samples'],
                'passive_samples' => $group['passive_samples'],
                'last_at' => $group['last_at'],
                'expires_at' => $group['last_at'] + 7 * self::DAY,
                'confidence' => $confidence,
                'recent_speed_bps' => $summary,
                'historical_speed_bps' => $historical,
                'changed' => self::shifted($summary, $historical),
                'range_validated' => self::capability($group['range_yes'], $group['range_no']),
                'validator_observed' => self::capability($group['validator_yes'], $group['validator_no']),
                'network_errors' => $group['network_errors'],
                'timeouts' => $group['timeouts'],
                'stalls' => $group['stalls'],
                'http_429' => $group['http_429'],
                'redirected_requests' => $group['redirects'],
                'retry_steps' => $group['retry_steps'],
                'request_ms' => self::statistics($group['request_ms']),
                'connect_ms' => self::statistics($group['connect_ms']),
                'tls_ms' => self::statistics($group['tls_ms']),
                'continuous' => self::continuous($group, $summary, $current, $constraints),
                'segmented' => self::segmented($group, $summary, $current),
                'recommendation' => $group['range_no'] > 0
                    ? 'بودجهٔ انتقال پیوسته را بر اساس حجم و سرعت همین مبدأ بررسی کنید. قابلیت ادامه به Range و هویت معتبر نیاز دارد.'
                    : ($stable
                        ? 'عملکرد این مبدأ را با میانه و صدک‌های اخیر آن بسنجید.'
                        : 'برای تغییر تنظیمات این مبدأ، چند نمونهٔ پایدار دیگر ثبت کنید.'),
            ];
        }
        $fresh = ($benchmark['finished_at'] ?? 0) >= $now - 3 * self::DAY;
        $diskRows = $fresh ? ($benchmark['disk'] ?? []) : [];
        $disk = self::column($diskRows, 'write_bytes_per_second');
        $diskPayload = self::diskPayload($diskRows);
        $read = $fresh ? self::column($benchmark['disk'] ?? [], 'read_bytes_per_second') : self::statistics([]);
        $sync = $fresh ? self::column($benchmark['disk'] ?? [], 'sync_ms') : self::statistics([]);
        $checkpoints = $fresh ? self::column($benchmark['checkpoints'] ?? [], 'checkpoint_ms') : self::statistics([]);
        $metadata = $fresh ? self::column($benchmark['checkpoints'] ?? [], 'write_ms') : self::statistics([]);
        $hash = $fresh ? self::column($benchmark['cpu'] ?? [], 'bytes_per_second') : self::statistics([]);
        $network = self::statistics($sourceMedians);
        $bodyNetwork = self::statistics($bodyMedians);
        $request = self::statistics($requestTimes);
        $firstByte = self::statistics($firstByteTimes);
        $connect = self::statistics($connectTimes);
        $dns = self::statistics($dnsTimes);
        $tls = self::statistics($tlsTimes);
        $scheduler = $monitor['scheduler'] ?? [];
        $startup = self::statistics($scheduler['startup_ms'] ?? []);
        $idle = self::statistics($scheduler['idle_ms'] ?? []);
        $observedInterval = self::positive($scheduler['observed_interval_seconds'] ?? null);
        $cronSeconds = self::positive($constraints['expected_cron_seconds'] ?? $scheduler['configured_interval_seconds'] ?? null);
        $effectiveRate = $network['median'] === null || $disk['median'] === null
            ? null : min($network['median'], $disk['median']);
        $diskModel = $diskPayload['median'];
        $basis = [
            'rate' => $bodyNetwork['median'] === null || $diskModel === null
                ? null : min($bodyNetwork['median'], $diskModel),
            'request_s' => $request['count'] >= 2 ? $request['median'] / 1000 : null,
            'checkpoint_s' => min($checkpoints['count'], $sync['count']) >= 2
                ? ($checkpoints['median'] + $sync['median']) / 1000 : null,
        ];
        $confidence = self::overallConfidence($usableSamples, $sourceCount, $network, $disk, $request, $checkpoints);
        $compared = [];
        foreach ($profiles as $name => $values) {
            foreach (['max_retries', 'retry_base_seconds', 'retry_max_seconds', 'retry_after_max_seconds'] as $key) {
                if (isset($current[$key])) {
                    $values[$key] = $current[$key];
                }
            }
            $compared[$name] = [
                'values' => $values,
                'estimated' => self::model($values, $basis),
                'measured' => self::profileObservation($monitor['samples'] ?? [], $name, $now),
                'limitations' => self::profileLimits($values, $constraints, $cronSeconds),
            ];
        }
        $sizing = $sourceCount >= 2 && $confidence !== 'insufficient_data' && $basis['rate'] !== null && $basis['request_s'] !== null
            && $basis['checkpoint_s'] !== null && $boundedRangeSamples >= 2
            && !in_array(true, array_column($sources, 'changed'), true);
        $candidate = self::candidate($current, $basis, $constraints, $goal, $sizing, $cronSeconds);
        $parameters = self::parameterDetails($current, $candidate, $confidence, $connect, $checkpoints, $network, $cronSeconds);
        $bottlenecks = self::bottlenecks([
            'disk_write' => $disk, 'disk_read_cache_possible' => $read, 'network' => $network,
            'request' => $request, 'dns' => $dns, 'tls' => $tls, 'fsync' => $sync,
            'checkpoint' => $checkpoints, 'metadata' => $metadata, 'sha256' => $hash, 'startup' => $startup,
            'worker_idle' => $idle,
        ], $sources, $effectiveRate, $scheduler, $constraints, $cronSeconds, $observedInterval);
        $revision = $constraints['revision'] ?? null;
        $sourceCountInReport = count($sources);
        uasort($sources, static fn(array $a, array $b): int => [$b['last_at'], $b['sample_count']] <=> [$a['last_at'], $a['sample_count']]);
        $summarizedSources = array_slice($sources, 0, self::SOURCE_REPORT_LIMIT, true);
        return [
            'schema' => 1,
            'generated_at' => $now,
            'expires_at' => $now + 3 * self::DAY,
            'goal' => $goal,
            'configuration_revision' => self::sourceId($revision) ? $revision : null,
            'confidence' => $candidate !== null && $confidence === 'insufficient_data' ? 'low' : $confidence,
            'custom' => $candidate,
            'custom_estimated' => $candidate === null ? null : self::model(array_replace($current, $candidate), $basis),
            'parameters' => $parameters,
            'profiles' => $compared,
            'bottlenecks' => $bottlenecks,
            'sources' => $summarizedSources,
            'omitted_sources' => $sourceCountInReport - count($summarizedSources),
            'statistics' => [
                'network_source_medians_bps' => $network, 'network_sample_count' => $usableSamples,
                'network_body_source_medians_bps' => $bodyNetwork,
                'repeated_sources' => $sourceCount, 'network_validated_range_samples' => $boundedRangeSamples,
                'disk_write_bps' => $disk, 'disk_body_write_bps' => $diskPayload,
                'disk_read_bps_cache_possible' => $read, 'fsync_ms' => $sync,
                'checkpoint_ms' => $checkpoints, 'metadata_write_ms' => $metadata, 'sha256_bps' => $hash,
                'request_overhead_ms' => $request, 'ttfb_ms' => $firstByte,
                'connect_ms' => $connect, 'dns_ms' => $dns, 'tls_ms' => $tls,
            ],
            'validation' => [
                'post_apply' => $monitor['post_apply'] ?? ['status' => 'insufficient_data'],
                'unknown_limits' => ['account_cpu_quota', 'account_disk_quota', 'account_io_quota', 'entry_processes', 'proxy_wall_time'],
                'sizing_model_available' => $sizing,
                'controlled_concurrency' => 'unknown',
                'note' => 'برای تأیید نتیجه، دانلودهای هم‌اندازه با مبدأ، نوع انتقال و شرایط اجرای مشابه مقایسه شوند.',
            ],
        ];
    }

    public static function statistics(array $values): array
    {
        $values = array_values(array_filter($values, static fn($value): bool =>
            (is_float($value) || is_int($value)) && is_finite($value) && $value >= 0));
        sort($values, SORT_NUMERIC);
        $count = count($values);
        if ($count === 0) {
            return array_fill_keys(['min', 'max', 'median', 'mean', 'p10', 'p25', 'p75', 'p90', 'variance', 'stddev', 'iqr', 'outliers'], null)
                + ['count' => 0];
        }
        $mean = array_sum($values) / $count;
        $variance = array_sum(array_map(static fn($v): float => ($v - $mean) ** 2, $values)) / $count;
        $p25 = self::percentile($values, .25);
        $p75 = self::percentile($values, .75);
        $iqr = $p75 - $p25;
        return [
            'count' => $count, 'min' => $values[0], 'max' => $values[$count - 1], 'mean' => $mean,
            'p10' => self::percentile($values, .1), 'p25' => $p25, 'median' => self::percentile($values, .5),
            'p75' => $p75, 'p90' => self::percentile($values, .9), 'iqr' => $iqr,
            'variance' => $variance, 'stddev' => sqrt($variance),
            'outliers' => count(array_filter($values, static fn($v): bool => $v < $p25 - 1.5 * $iqr || $v > $p75 + 1.5 * $iqr)),
        ];
    }

    private static function percentile(array $ordered, float $percentile): float
    {
        $rank = (count($ordered) - 1) * $percentile;
        $low = (int)floor($rank);
        return $ordered[$low] + ($ordered[(int)ceil($rank)] - $ordered[$low]) * ($rank - $low);
    }

    private static function confidence(array $stats): string
    {
        if ($stats['count'] < 2) {
            return 'insufficient_data';
        }
        $variation = $stats['median'] > 0 ? $stats['iqr'] / $stats['median'] : INF;
        if ($stats['count'] >= 12 && $variation <= .25) {
            return 'high';
        }
        return $stats['count'] >= 5 && $variation <= .5 ? 'medium' : 'low';
    }

    private static function overallConfidence(int $samples, int $sources, array $network, array $disk, array $request, array $checkpoints): string
    {
        if ($samples < 3 || $network['median'] === null || min($disk['count'], $request['count'], $checkpoints['count']) < 2) {
            return 'insufficient_data';
        }
        $spread = $network['median'] > 0 ? $network['iqr'] / $network['median'] : INF;
        if ($samples >= 18 && $sources >= 3 && $disk['count'] >= 6 && $request['count'] >= 6 && $spread <= .25) {
            return 'high';
        }
        return $samples >= 6 && $sources >= 2 && $spread <= .6 ? 'medium' : 'low';
    }

    private static function shifted(array $a, array $b): bool
    {
        return $a['count'] >= 5 && $b['count'] >= 5 && $b['median'] > 0
            && abs($a['median'] / $b['median'] - 1) >= .35
            && ($a['p75'] < $b['p25'] || $a['p25'] > $b['p75']);
    }

    private static function column(array $rows, string $key): array
    {
        return self::statistics(array_column($rows, $key));
    }

    private static function diskPayload(array $rows): array
    {
        $rates = [];
        foreach ($rows as $row) {
            $size = self::positive($row['bytes'] ?? null);
            $write = self::positive($row['write_ms'] ?? null);
            if ($size !== null && $size === (float)($row['target_bytes'] ?? 0) && $write !== null
                && !isset($row['error'])) {
                $rates[] = $size * 1000 / $write;
            }
        }
        return self::statistics($rates);
    }

    private static function positive(mixed $value): ?float
    {
        return (is_float($value) || is_int($value)) && is_finite($value) && $value > 0 ? (float)$value : null;
    }

    private static function capability(int $yes, int $no): string
    {
        return match (true) {
            $yes > 0 && $no > 0 => 'mixed',
            $yes > 0 => 'observed',
            $no > 0 => 'unavailable',
            default => 'unknown',
        };
    }

    private static function emptySource(): array
    {
        return [
            'recent' => [], 'history' => [], 'body_recent' => [], 'recent_jobs' => [], 'historical_jobs' => [],
            'request_ms' => [], 'ttfb_ms' => [], 'connect_ms' => [], 'dns_ms' => [], 'tls_ms' => [],
            'active_samples' => 0, 'passive_samples' => 0, 'bounded_range_samples' => 0,
            'range_yes' => 0, 'range_no' => 0, 'validator_yes' => 0, 'validator_no' => 0,
            'last_at' => 0, 'network_errors' => 0, 'timeouts' => 0, 'http_429' => 0,
            'stalls' => 0, 'redirects' => 0, 'retry_steps' => 0, 'continuous_sizes' => [],
        ];
    }

    private static function sourceId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-f0-9]{16,64}\z/D', $id) === 1;
    }

    private static function sourceGroups(array $benchmark, array $monitor, int $now): array
    {
        $groups = [];
        $finished = $benchmark['finished_at'] ?? 0;
        if ($finished >= $now - 3 * self::DAY) {
            foreach ($benchmark['network'] ?? [] as $row) {
                $id = $row['source_id'] ?? null;
                if (!self::sourceId($id)) {
                    continue;
                }
                $groups[$id] ??= self::emptySource();
                $group = &$groups[$id];
                $group['last_at'] = max($group['last_at'], $finished);
                $group['range_yes'] += (int)(($row['range'] ?? null) === true);
                $group['range_no'] += (int)(($row['range'] ?? null) === false);
                $group['http_429'] += (int)(($row['status'] ?? null) === 429);
                $group['timeouts'] += (int)(($row['error'] ?? null) === 'network_timeout');
                $group['network_errors'] += (int)(($row['termination'] ?? null) === 'network_failure');
                $group['stalls'] += (int)($row['stall_events'] ?? 0);
                if (in_array($row['status'] ?? null, [200, 206], true) && empty($row['error'])) {
                    $group[isset($row['validator']) ? 'validator_yes' : 'validator_no']++;
                }
                if (($row['range'] ?? null) === false) {
                    $group['continuous_sizes'][] = $row['total_source_bytes'] ?? null;
                }
                $timings = $row['timings'] ?? [];
                $lastHop = ($row['hops'] ?? []) === [] ? [] : $row['hops'][array_key_last($row['hops'])];
                $timings['final_dns_ms'] = $lastHop['dns_ms'] ?? $timings['resolve_ms'] ?? null;
                $group['redirects'] += (int)(($timings['requests'] ?? 0) > 1);
                if (in_array($row['quality'] ?? null, ['measured_range', 'limited_continuous'], true)
                    && ($row['bytes'] ?? 0) >= 262144 && ($speed = self::positive($row['bytes_per_second'] ?? null)) !== null) {
                    $group['recent'][] = $speed;
                    $group['active_samples']++;
                    $group['bounded_range_samples'] += (int)(($row['range'] ?? null) === true);
                    $bodyRate = self::positive($row['body_bytes_per_second'] ?? null);
                    if ($bodyRate !== null && ($row['range'] ?? null) === true) {
                        $group['body_recent'][] = $bodyRate;
                    }
                    self::addTimings($group, $timings);
                }
                unset($group);
            }
        }
        foreach ($monitor['samples'] ?? [] as $row) {
            $id = $row['source_id'] ?? null;
            $at = $row['at'] ?? 0;
            if (!self::sourceId($id) || !is_int($at) || $at < $now - 30 * self::DAY || $at > $now) {
                continue;
            }
            $groups[$id] ??= self::emptySource();
            $group = &$groups[$id];
            $group['last_at'] = max($group['last_at'], $at);
            $recent = $at >= $now - 7 * self::DAY;
            if ($recent) {
                $mode = $row['transfer_mode'] ?? null;
                $group['range_yes'] += (int)(in_array($mode, ['segmented', 'open'], true) && ($row['http'] ?? null) === 206);
                $group['range_no'] += (int)($mode === 'continuous' && ($row['http'] ?? null) === 200);
                if ($mode === 'continuous') {
                    $group['continuous_sizes'][] = $row['total'] ?? $row['total_bytes'] ?? null;
                }
                $group['validator_yes'] += (int)isset($row['validator_type']);
                $group['timeouts'] += (int)(($row['curl_errno'] ?? null) === 28 || ($row['reason'] ?? null) === 'timeout');
                $group['http_429'] += (int)(($row['http'] ?? null) === 429);
                $group['stalls'] += (int)(($row['reason'] ?? null) === 'stall');
                $group['retry_steps'] += (int)(($row['state'] ?? null) === 'retrying');
            }
            $uid = $row['instance'] ?? $row['uid'] ?? null;
            if (is_string($uid) && ($row['bytes_written'] ?? 0) >= 262144
                && !in_array($row['state'] ?? null, ['retrying', 'failed', 'cancelled'], true)
                && ($speed = self::positive($row['speed_bps'] ?? null)) !== null) {
                $cohort = $recent ? 'recent_jobs' : 'historical_jobs';
                $group[$cohort][$uid][] = $speed;
                if ($recent) {
                    $singleRequest = ($row['requests'] ?? null) === 1;
                    $bodyMs = ($row['network_ms'] ?? 0) - ($row['ttfb_ms'] ?? 0);
                    if ($singleRequest && ($row['ttfb_ms'] ?? 0) > 0 && $bodyMs > 0
                        && ($row['transfer_mode'] ?? null) === 'segmented' && ($row['http'] ?? null) === 206) {
                        $group['body_recent'][] = $row['bytes_written'] / ($bodyMs / 1000);
                        $group['bounded_range_samples']++;
                    }
                    self::addTimings($group, $row['timings'] ?? $row);
                }
            }
            unset($group);
        }
        foreach ($groups as &$group) {
            foreach (['recent_jobs' => 'recent', 'historical_jobs' => 'history'] as $jobs => $samples) {
                foreach ($group[$jobs] as $speeds) {
                    $group[$samples][] = self::statistics($speeds)['median'];
                }
            }
            $group['passive_samples'] = count($group['recent_jobs']);
        }
        unset($group);
        return $groups;
    }

    private static function addTimings(array &$group, array $timings): void
    {
        $dns = self::positive($timings['resolve_ms'] ?? $timings['dns_ms'] ?? null);
        $tcp = self::positive($timings['tcp_ms'] ?? null);
        $tls = self::positive($timings['tls_ms'] ?? null);
        $firstByte = self::positive($timings['ttfb_ms'] ?? null);
        $finalDns = self::positive($timings['final_dns_ms'] ?? null) ?? $dns;
        $redirect = self::positive($timings['redirect_ms'] ?? null);
        foreach ([
            'dns_ms' => $dns, 'tls_ms' => $tls, 'ttfb_ms' => $firstByte,
            'request_ms' => $firstByte === null ? null : $firstByte + ($finalDns ?? 0) + ($redirect ?? 0),
            'connect_ms' => $tcp === null ? null : $tcp + ($tls ?? 0) + ($dns ?? 0),
        ] as $key => $value) {
            if ($value !== null) {
                $group[$key][] = $value;
            }
        }
    }

    private static function model(array $values, array $basis): array
    {
        $rate = self::positive($basis['rate']);
        $request = self::positive($basis['request_s']);
        $checkpoint = self::positive($basis['checkpoint_s']);
        $slice = self::positive($values['slice_seconds'] ?? null);
        $chunk = self::positive($values['chunk_bytes'] ?? null);
        $checkpointBytes = self::positive($values['checkpoint_bytes'] ?? null);
        $checkpointSeconds = self::positive($values['checkpoint_seconds'] ?? null);
        $effectiveChunk = $rate !== null && $request !== null && $slice > $request && $chunk !== null
            ? min($chunk, $rate * ($slice - $request)) : null;
        $checkpointWindow = $rate !== null && $checkpointBytes !== null && $checkpointSeconds !== null
            ? min($checkpointBytes, $rate * $checkpointSeconds) : null;
        $effectiveCheckpoint = $effectiveChunk !== null && $checkpointWindow !== null
            ? min($effectiveChunk, $checkpointWindow) : null;
        $requestPerGib = $effectiveChunk !== null ? (self::MIB * 1024) / $effectiveChunk : null;
        $checkpointPerGib = $effectiveCheckpoint !== null ? (self::MIB * 1024) / $effectiveCheckpoint : null;
        $costPerByte = $effectiveChunk !== null && $effectiveCheckpoint !== null && $checkpoint !== null
            ? (1 / $rate) + $request / $effectiveChunk + $checkpoint / $effectiveCheckpoint : null;
        return [
            'single_segmented_transfer_bps' => $costPerByte !== null ? 1 / $costPerByte : null,
            'effective_chunk_bytes' => $effectiveChunk,
            'request_ms_per_gib' => $requestPerGib !== null ? $requestPerGib * $request * 1000 : null,
            'checkpoint_ms_per_gib' => $checkpointPerGib !== null && $checkpoint !== null ? $checkpointPerGib * $checkpoint * 1000 : null,
            'checkpoint_operations_per_gib' => $checkpointPerGib,
            'requests_per_gib' => $requestPerGib,
            'nominal_checkpoint_window_bytes' => $checkpointBytes,
            'modeled_checkpoint_window_bytes' => $checkpointWindow,
            'worker_idle_ms' => null, 'cpu_utilization' => null, 'peak_memory_bytes' => null,
        ];
    }

    private static function profileObservation(array $rows, string $profile, int $now): array
    {
        $speeds = $memory = $active = [];
        $steps = $errors = $retries = 0;
        foreach ($rows as $row) {
            if (($row['profile'] ?? null) !== $profile || ($row['at'] ?? 0) < $now - 7 * self::DAY) {
                continue;
            }
            $steps++;
            $retries += (int)(($row['state'] ?? null) === 'retrying');
            $errors += (int)(in_array($row['state'] ?? null, ['failed', 'paused', 'retrying'], true));
            $speeds[] = self::positive($row['speed_bps'] ?? null);
            $memory[] = self::positive($row['peak_memory'] ?? null);
            $active[] = self::positive($row['network_ms'] ?? null);
        }
        return [
            'steps' => $steps, 'speed_bps' => self::statistics($speeds),
            'peak_memory_bytes' => self::statistics($memory), 'network_ms' => self::statistics($active),
            'observed_retry_step_rate' => $steps > 0 ? $retries / $steps : null,
            'observed_error_step_rate' => $steps > 0 ? $errors / $steps : null,
        ];
    }

    private static function profileLimits(array $values, array $constraints, ?float $cronSeconds): array
    {
        $limits = ['throughput_model_for_one_segmented_job', 'real_host_limits_unknown'];
        $execution = self::webCeiling($constraints);
        if ($execution !== null && $values['slice_seconds'] > $execution) {
            $limits[] = 'web_execution_safety_margin';
        }
        if ($cronSeconds !== null && $values['worker_budget_seconds'] >= $cronSeconds) {
            $limits[] = 'cli_budget_exceeds_cron_interval';
        }
        if ($values['max_workers'] > 1 && $values['max_workers'] > ($constraints['max_workers'] ?? 1)) {
            $limits[] = 'concurrency_capacity_unverified';
        }
        return $limits;
    }

    private static function webCeiling(array $constraints): ?int
    {
        $bound = self::positive($constraints['php_execution_seconds'] ?? null);
        $wall = self::positive($constraints['web_wall_seconds'] ?? null);
        if ($wall !== null) {
            $bound = $bound === null ? $wall : min($wall, $bound);
        }
        return $bound === null ? null : max(1, (int)floor(min($bound - 2, $bound * .8)));
    }

    private static function candidate(
        array $current,
        array $basis,
        array $constraints,
        string $goal,
        bool $sizing,
        ?float $cronSeconds
    ): ?array {
        $manual = $constraints['manual_keys'] ?? [];
        $changes = [];
        $explicitCap = self::positive($constraints['max_replay_bytes'] ?? null);
        $cap = min(16 * self::MIB, max(self::MIB / 4, $explicitCap ?? 8 * self::MIB));
        $sliceCeiling = self::webCeiling($constraints);
        if ($sliceCeiling !== null && ($current['slice_seconds'] ?? 0) > $sliceCeiling
            && $sliceCeiling >= max($current['connect_seconds'] ?? 1, $current['checkpoint_seconds'] ?? 1)) {
            $changes['slice_seconds'] = $sliceCeiling;
        }
        if ($cronSeconds !== null && ($current['worker_budget_seconds'] ?? 0) >= $cronSeconds) {
            $changes['worker_budget_seconds'] = max($changes['slice_seconds'] ?? $current['slice_seconds'], (int)floor($cronSeconds * .85));
        }
        $workerCap = max(1, min(4, (int)($constraints['max_workers'] ?? $current['max_workers'] ?? 1)));
        if ($goal === 'low-resource') {
            $workerCap = 1;
        }
        if (($current['max_workers'] ?? 1) > $workerCap) {
            $changes['max_workers'] = $workerCap;
        }
        $checkpoint = $current['checkpoint_bytes'] ?? null;
        if ($checkpoint !== null && $explicitCap !== null && $checkpoint > $cap) {
            $changes['checkpoint_bytes'] = (int)$cap;
        }
        if ($checkpoint !== null && $checkpoint >= 8 * self::MIB && $basis['checkpoint_s'] !== null
            && $basis['checkpoint_s'] <= .004 && (!$sizing || $goal === 'reliability')) {
            $changes['checkpoint_bytes'] = (int)min($cap, 4 * self::MIB, $current['chunk_bytes']);
        }
        $changes = array_diff_key($changes, array_fill_keys($manual, true));

        if ($sizing) {
            $base = array_replace($current, $changes);
            $sizes = self::rankSizing(
                $base, $basis, $goal, $manual, (int)$cap, $sliceCeiling,
                $explicitCap !== null && $basis['checkpoint_s'] >= .015
            );
            $changes = array_replace($changes, $sizes);
        }
        $changes = array_filter($changes, static fn($value, $key): bool => $value !== ($current[$key] ?? null), ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return null;
        }
        try {
            return OptimizerConfig::validate($changes, $current);
        } catch (JobError) {
            return null;
        }
    }

    private static function rankSizing(
        array $base,
        array $basis,
        string $goal,
        array $manual,
        int $cap,
        ?int $ceiling,
        bool $recoveryIncreaseAllowed
    ): array
    {
        $slice = $base['slice_seconds'];
        $limit = min($ceiling ?? $slice, $base['worker_budget_seconds'], $base['continuous_seconds'], 600);
        $sliceCandidates = self::choices(
            'slice_seconds', $manual, $slice,
            array_values(array_filter([10, 15, 20, 30, 45, 60, $limit], static fn($x): bool =>
                $x >= $base['connect_seconds'] && $x <= $limit))
        );
        $chunks = self::choices('chunk_bytes', $manual, $base['chunk_bytes'],
            array_map(static fn($v): int => $v * self::MIB, [16, 32, 64, 128, 256, 512]));
        $checkpointCeiling = $recoveryIncreaseAllowed ? $cap : min($cap, $base['checkpoint_bytes']);
        $checkpoints = self::choices('checkpoint_bytes', $manual, $base['checkpoint_bytes'],
            array_values(array_filter([self::MIB, 2 * self::MIB, 4 * self::MIB, 8 * self::MIB, 16 * self::MIB],
                static fn($v): bool => $v <= $checkpointCeiling)));
        $times = self::choices('checkpoint_seconds', $manual, $base['checkpoint_seconds'],
            array_values(array_filter([1, 2, 3, 5], static fn($v): bool => $v <= $base['checkpoint_seconds'])));
        $weights = match ($goal) {
            'speed' => [.85, .08, .02, .05],
            'reliability' => [.35, .50, .10, .05],
            'low-resource' => [.40, .15, .20, .25],
            default => [.60, .25, .08, .07],
        };
        $best = [];
        $bestScore = -INF;
        foreach ($sliceCandidates as $step) {
            foreach ($chunks as $chunk) {
                // Skip larger allocations when the modeled step cannot use the extra request range.
                if ($chunk !== $base['chunk_bytes'] && $chunk > max(16 * self::MIB, 2 * $basis['rate'] * $step)) {
                    continue;
                }
                foreach ($checkpoints as $checkpoint) {
                    if ($checkpoint > $chunk || ($checkpoint > $cap && $checkpoint !== $base['checkpoint_bytes'])) {
                        continue;
                    }
                    foreach ($times as $time) {
                        if ($time > $step) {
                            continue;
                        }
                        $values = [
                            'slice_seconds' => $step, 'chunk_bytes' => $chunk,
                            'checkpoint_bytes' => $checkpoint, 'checkpoint_seconds' => $time,
                        ];
                        $estimate = self::model($values, $basis);
                        if ($estimate['single_segmented_transfer_bps'] === null) {
                            continue;
                        }
                        $normalized = [
                            $estimate['single_segmented_transfer_bps'] / $basis['rate'],
                            1 - min(1, $checkpoint / $cap),
                            1 - min(1, $step / max(30, $limit)),
                            1 - min(1, $estimate['checkpoint_operations_per_gib'] / 1024),
                        ];
                        $score = 0.0;
                        foreach ($weights as $index => $weight) {
                            $score += $weight * $normalized[$index];
                        }
                        // Differences under one percentage point do not justify adding a changed parameter.
                        $score -= .01 * count(array_diff_assoc($values, $base));
                        if ($score > $bestScore) {
                            $bestScore = $score;
                            $best = $values;
                        }
                    }
                }
            }
        }
        return array_diff_assoc($best, $base);
    }

    private static function choices(string $key, array $manual, int $current, array $options): array
    {
        return in_array($key, $manual, true) ? [$current] : array_values(array_unique([$current, ...$options]));
    }

    private static function parameterDetails(
        array $current,
        ?array $candidate,
        string $confidence,
        array $connect,
        array $checkpoint,
        array $network,
        ?float $cron
    ): array {
        $descriptions = [
            'chunk_bytes' => ['اندازهٔ درخواست Range در مدل به نرخ بدنه و زمان Step وابسته است.', 'سربار کمتر درخواست Range وقتی بودجهٔ زمانی اجازه دهد.', 'تفاوت شرایط مبدأ یا پایان بودجهٔ Step می‌تواند منفعت را کم کند.'],
            'slice_seconds' => ['بودجهٔ Step با هزینهٔ درخواست و حاشیهٔ زمانی PHP سنجیده شد.', 'توازن بین زمان اجرای Step و هزینهٔ درخواست.', 'سقف مستقل وب‌سرور و پراکسی نیاز به بررسی دارد.'],
            'continuous_seconds' => ['بودجهٔ پیوسته به حجم فایل و سقف واقعی اجرای میزبان وابسته است.', 'برای مبدأ پیوسته می‌توان زمان مورد نیاز را جداگانه بررسی کرد.', 'قطع مبدأ فاقد Range ممکن است به شروع دوباره منجر شود.'],
            'checkpoint_bytes' => ['هزینهٔ Checkpoint و سقف قرارگیری داده در معرض دریافت دوباره بررسی شد.', 'Checkpoint کوچک‌تر محدودهٔ بازیابی پس از Crash را کاهش می‌دهد.', 'فاصلهٔ کمتر میان Checkpointها می‌تواند سربار fsync و متادیتا را افزایش دهد.'],
            'checkpoint_seconds' => ['Checkpoint با رسیدن به حد زمانی یا حجمی انجام می‌شود.', 'تنظیم فاصلهٔ زمانی می‌تواند دادهٔ ثبت‌نشدهٔ هر Step را محدود کند.', 'زمان کوتاه‌تر می‌تواند تعداد عملیات ذخیرهٔ Checkpoint را افزایش دهد.'],
            'stall_seconds' => ['تغییر زمان انتظار به نمونه‌های نماینده از توقف واقعی شبکه نیاز دارد.', 'مهلت فعلی در پیشنهاد حفظ شده است.', 'توقف طولانی و تأخیر مبدأ باید جداگانه سنجیده شوند.'],
            'connect_seconds' => ['برای تعیین مهلت انتظار اتصال، نمونه‌های نماینده از اتصال‌های کند لازم است.', 'مهلت فعلی در پیشنهاد حفظ شده است.', 'تأخیر DNS سیستم ممکن است بیرون از زمان cURL باشد.'],
            'max_workers' => ['ظرفیت هم‌زمانی حساب تأیید نشده است. کاهش در هدف کم‌مصرف یا با سقف مشخص پیشنهاد می‌شود.', 'کاهش مصرف هم‌زمان حافظه، CPU و I/O.', 'سرعت مجموع Jobهای صف ممکن است تغییر کند.'],
            'worker_budget_seconds' => ['بودجه با فاصلهٔ اعلام‌شدهٔ Cron و زمان Step بررسی شد.', 'حاشیهٔ زمانی برای اجرای نوبت بعدی Worker.', 'گزینهٔ صریح --budget و محدودیت میزبان بر اجرای CLI اثر دارند.'],
            'max_retries' => ['تغییر سیاست تلاش مجدد به فراوانی خطا و شرایط مبدأ نیاز دارد.', 'سیاست فعلی در پیشنهاد حفظ شده است.', 'خطاهای یک مبدأ به‌تنهایی معیار تغییر عمومی نیستند.'],
            'retry_base_seconds' => ['فاصلهٔ آغاز تلاش دوباره حفظ شده است.', 'رفتار موجود بازیابی ادامه پیدا می‌کند.', 'فشار هم‌زمان روی مبدأ نیاز به پایش دارد.'],
            'retry_max_seconds' => ['سقف وقفهٔ تلاش دوباره حفظ شده است.', 'رفتار موجود بازیابی ادامه پیدا می‌کند.', 'مدت عدم دسترسی مبدأ متغیر است.'],
            'retry_after_max_seconds' => ['سقف مهلت اعلام‌شده از سوی مبدأ حفظ شده است.', 'رفتار موجود برای پاسخ‌های محدودیت نرخ ادامه پیدا می‌کند.', 'محدودیت مبدأ با چند نمونهٔ کوتاه تعیین نمی‌شود.'],
        ];
        $evidence = [
            'chunk_bytes' => ['network_bps_median' => $network['median']],
            'checkpoint_bytes' => ['checkpoint_median_ms' => $checkpoint['median']],
            'checkpoint_seconds' => ['checkpoint_median_ms' => $checkpoint['median']],
            'connect_seconds' => ['connect_median_ms' => $connect['median']],
            'worker_budget_seconds' => ['declared_cron_seconds' => $cron],
        ];
        $details = [];
        foreach ($descriptions as $key => [$reason, $benefit, $risk]) {
            if (!array_key_exists($key, $current)) {
                continue;
            }
            $changed = isset($candidate[$key]);
            if ($key === 'checkpoint_bytes' && $changed && $candidate[$key] > $current[$key]) {
                $benefit = 'Checkpoint بزرگ‌تر می‌تواند تعداد عملیات fsync و ذخیرهٔ متادیتا را کم کند.';
                $risk = 'در صورت Crash، امکان نیاز به دریافت دوبارهٔ دادهٔ بیشتری تا حدود آستانهٔ Checkpoint وجود دارد.';
            }
            $parameterConfidence = match ($key) {
                'chunk_bytes' => $changed ? $confidence : self::confidence($network),
                'checkpoint_bytes', 'checkpoint_seconds' => $changed && $confidence !== 'insufficient_data'
                    ? $confidence : self::confidence($checkpoint),
                'connect_seconds' => self::confidence($connect),
                'worker_budget_seconds' => $cron !== null ? 'low' : 'insufficient_data',
                'slice_seconds', 'max_workers' => $changed ? 'low' : 'insufficient_data',
                default => 'insufficient_data',
            };
            $details[$key] = [
                'current' => $current[$key], 'recommended' => $candidate[$key] ?? $current[$key],
                'reason' => $reason, 'evidence' => $evidence[$key] ?? [],
                'benefit' => $benefit, 'risk' => $risk,
                'confidence' => $changed && $parameterConfidence === 'insufficient_data' ? 'low' : $parameterConfidence,
                'validation' => 'نتیجه با دانلود معمولی قابل مقایسه در همان محیط دوباره سنجیده شود.',
            ];
        }
        return $details;
    }

    private static function continuous(array $group, array $rate, array $current, array $constraints): array
    {
        $size = self::statistics($group['continuous_sizes'])['median'];
        $lower = self::positive($rate['p25']);
        $estimated = $group['range_no'] > 0 && $lower !== null && $size > 0 && $rate['count'] >= 2 ? $size / $lower : null;
        $web = self::webCeiling($constraints);
        $budget = $current['continuous_seconds'] ?? null;
        return [
            'known_file_size_median_bytes' => $size,
            'estimated_body_seconds' => $estimated,
            'configured_continuous_seconds' => $budget,
            'cli_effective_maximum_seconds' => isset($current['worker_budget_seconds'], $budget)
                ? min($current['worker_budget_seconds'], $budget) : null,
            'web_safety_ceiling_seconds' => $web,
            'estimated_exceeds_configured_budget' => $estimated !== null && $budget !== null ? $estimated > $budget : null,
        ];
    }

    private static function segmented(array $group, array $rate, array $current): array
    {
        $step = self::positive($current['slice_seconds'] ?? null);
        $request = self::statistics($group['request_ms'])['p75'];
        $eligible = $group['bounded_range_samples'] >= 2 && $group['validator_yes'] > 0
            && $group['range_no'] === 0 && $step !== null && $request !== null && $step > $request / 1000
            && $rate['count'] >= 3;
        $possible = $eligible ? $rate['p25'] * ($step - $request / 1000) : null;
        return [
            'modeled_bytes_in_current_step' => $possible,
            'candidate_chunk_bytes' => $possible >= 16 * self::MIB
                ? (int)min(512, 16 * floor($possible / (16 * self::MIB))) * self::MIB : null,
            'validation' => 'پیشنهاد مخصوص این مبدأ است و تنها برای Range و شناسهٔ معتبر در دانلود بعدی بررسی می‌شود.',
        ];
    }

    private static function bottlenecks(
        array $metrics,
        array $sources,
        ?float $effectiveRate,
        array $scheduler,
        array $constraints,
        ?float $cron,
        ?float $observedInterval
    ): array {
        $preferred = [];
        $disk = self::positive($metrics['disk_write']['median']);
        $network = self::positive($metrics['network']['median']);
        if ($network !== null && $disk !== null && $metrics['disk_write']['count'] >= 2) {
            $ratio = $network / $disk;
            if ($ratio < .67) {
                $preferred['network'] = 'observed_candidate';
            }
            if ($ratio > 1.5) {
                $preferred['disk_write'] = 'observed_candidate';
            }
        }
        $timingCandidates = ['request' => 300, 'dns' => 100, 'tls' => 150, 'fsync' => 10,
            'checkpoint' => 15, 'metadata' => 10, 'startup' => 150, 'worker_idle' => 500];
        foreach ($timingCandidates as $name => $threshold) {
            if ($metrics[$name]['count'] >= 2 && $metrics[$name]['median'] >= $threshold) {
                $preferred[$name] = 'observed_candidate';
            }
        }
        $actions = [
            'disk_write' => 'نرخ نوشتن پایدار را با حجم و زمان مشابه و در مسیر واقعی مقصد دوباره بسنجید.',
            'network' => 'چند مبدأ مجاز را جداگانه بسنجید تا اثر مسیر و ظرفیت مبدأ مشخص‌تر شود.',
            'disk_read_cache_possible' => 'اثر Cache سیستم‌عامل را هنگام تفسیر سرعت خواندن لحاظ کنید.',
            'request' => 'در مبدأ دارای Range معتبر، هزینهٔ درخواست‌های کوتاه را با اندازهٔ قطعه مقایسه کنید.',
            'dns' => 'فاصلهٔ زیاد مراحل اتصال را در نمونه‌های چند مبدأ مقایسه کنید.',
            'tls' => 'زمان TLS را در نمونه‌های HTTPS مقایسه کنید.',
            'fsync' => 'فاصلهٔ Checkpoint را با در نظر گرفتن سقف دریافت دوباره بررسی کنید.',
            'checkpoint' => 'هم هزینهٔ نوشتن و هم فاصلهٔ زمانی و حجمی Checkpoint را بررسی کنید.',
            'metadata' => 'زمان ثبت متادیتا را روی فضای خصوصی در ساعات مختلف بررسی کنید.',
            'sha256' => 'زمان صحت‌سنجی فایل بزرگ را جدا از زمان دریافت آن بسنجید.',
            'startup' => 'زمان آماده‌سازی CLI را با مدت Step و فاصلهٔ Cron مقایسه کنید.',
            'worker_idle' => 'زمان بدون پیشرفت، صف و فاصلهٔ واقعی اجراها را بررسی کنید.',
        ];
        $result = [];
        foreach ($metrics as $name => $stats) {
            $known = $stats['count'] > 0;
            $status = $preferred[$name] ?? ($known ? 'measured_signal' : 'unknown');
            $estimate = match ($name) {
                'disk_write', 'network' => $effectiveRate === null ? null : ['modeled_ceiling_bps' => $effectiveRate],
                default => null,
            };
            $result[$name] = self::finding($status, self::confidence($stats), $stats, $stats['median'], $estimate, $actions[$name]);
        }
        $rateLimited = count(array_filter($sources, static fn(array $source): bool => $source['http_429'] > 0));
        $retrySteps = array_sum(array_column($sources, 'retry_steps'));
        $result['source_rate_limiting'] = self::finding($rateLimited > 0 ? 'observed_candidate' : 'unknown',
            $rateLimited > 0 ? 'low' : 'insufficient_data', ['sources_with_429' => $rateLimited], null, null,
            'پاسخ‌های ۴۲۹ را جداگانه برای هر مبدأ و در چند نوبت بررسی کنید.');
        $result['retry_overhead'] = self::finding($retrySteps > 0 ? 'measured_signal' : 'unknown',
            $retrySteps > 0 ? 'low' : 'insufficient_data', ['retry_steps' => $retrySteps], null, null,
            'مدت و فراوانی تلاش مجدد را در دانلودهای هم‌شرایط مقایسه کنید.');
        $schedulerState = $observedInterval === null ? 'unknown' : 'measured_signal';
        if ($observedInterval !== null && $cron !== null && $observedInterval > $cron * 1.2) {
            $schedulerState = 'observed_candidate';
        }
        $result['cron_scheduling'] = self::finding($schedulerState,
            ($scheduler['starts'] ?? 0) >= 5 ? 'medium' : 'insufficient_data',
            ['configured_seconds' => $cron, 'observed_seconds' => $observedInterval, 'starts' => $scheduler['starts'] ?? 0,
                'overlaps' => $scheduler['overlap_count'] ?? null], $observedInterval, null,
            'فاصلهٔ اجراها و تعداد اجراهای هم‌پوشان را با تنظیم Cron مقایسه کنید.');
        $execution = self::webCeiling($constraints);
        $result['php_execution'] = self::finding($execution === null ? 'unknown' : 'measured_signal',
            $execution === null ? 'insufficient_data' : 'low',
            ['php_configured_seconds' => $constraints['php_execution_seconds'] ?? null],
            null, ['conservative_slice_ceiling_seconds' => $execution],
            'مهلت واقعی درخواست وب را در استیجینگ به‌طور مستقل بررسی کنید.');
        foreach (['concurrent_worker_capacity', 'account_cpu_quota', 'account_io_limits', 'account_disk_quota', 'reverse_proxy_wall_time'] as $limit) {
            $result[$limit] = self::finding('unknown', 'insufficient_data', [], null, null,
                'سقف عملی حساب را از گزارش میزبان یا نمونه‌های کنترل‌شدهٔ محیط مقصد بررسی کنید.');
        }
        return $result;
    }

    private static function finding(
        string $status,
        string $confidence,
        array $evidence,
        mixed $measured,
        mixed $estimated,
        string $action
    ): array {
        return [
            'status' => $status, 'confidence' => $confidence, 'evidence' => $evidence,
            'measured_impact' => $measured, 'estimated_impact' => $estimated, 'action' => $action,
            'uncertainty' => 'اندازه‌گیری کوتاه برای اثبات علت یا سقف بلندمدت حساب کافی نیست.',
        ];
    }
}
