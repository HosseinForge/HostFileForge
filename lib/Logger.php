<?php
declare(strict_types=1);

final class Logger
{
    private const METRICS = [
        'network_ms', 'checkpoint_ms', 'checkpoint_count', 'fsync_count', 'fsync_ms', 'metadata_ms', 'metadata_count',
        'verification_ms', 'finalization_ms', 'replay_bytes', 'requests', 'directory_sync_count',
    ];
    private const PERFORMANCE_METRICS = [
        'payload_bytes', 'range_requests', 'dns_ms', 'tcp_ms', 'tls_ms', 'ttfb_ms', 'redirects',
    ];

    private static array $metrics = [];

    public static function metric(string $field, int|float $value): void
    {
        if ((in_array($field, self::METRICS, true)
                || (in_array($field, self::PERFORMANCE_METRICS, true) && OptimizerMonitor::enabled()))
            && is_finite($value) && $value >= 0) {
            self::$metrics[$field] = (self::$metrics[$field] ?? 0) + $value;
        }
    }

    public static function measured(): array
    {
        return self::$metrics;
    }

    public static function log(string $event, array $fields): void
    {
        if ($event === 'worker_start') {
            self::$metrics = [];
        }
        if ($event === 'transfer_step') {
            $fields += self::$metrics + array_fill_keys(self::METRICS, 0);
        }
        if (preg_match('/\A[a-z_]{1,48}\z/D', $event) !== 1) {
            return;
        }
        $lock = null;
        try {
            $lock = LockManager::acquire('transfer-log');
            if ($lock === null) {
                return;
            }
            $path = FILMBAZ['state_dir'] . '/transfer.log';
            clearstatcache(true, $path);
            $entry = @lstat($path);
            if (($entry !== false && ($entry['mode'] & 0170000) !== 0100000) || is_link($path) || is_link($path . '.1')) {
                return;
            }
            if (is_file($path) && filesize($path) >= 2 * 1024 * 1024 && !@rename($path, $path . '.1')) {
                return;
            }
            $record = ['at' => gmdate(DATE_ATOM), 'event' => $event] + self::publicFields($fields);
            $line = json_encode($record, JSON_THROW_ON_ERROR) . "\n";
            $file = open_private_file($path, 'ab');
            if ($file === false) {
                error_log('HostFileForge transfer log write failed');
                return;
            }
            try {
                if (@fwrite($file, $line) !== strlen($line)) {
                    error_log('HostFileForge transfer log write failed');
                }
            } finally {
                fclose($file);
            }
        } catch (Throwable $e) {
            error_log('HostFileForge transfer logger failed');
        } finally {
            LockManager::release($lock);
        }
    }

    private static function publicFields(array $fields): array
    {
        $safe = [];
        foreach (array_merge(self::METRICS, [
            'attempt', 'retry_count', 'offset', 'downloaded', 'checkpoint_offset', 'actual_size', 'digest_offset',
            'total', 'http', 'curl_errno', 'heartbeat', 'disk_free', 'next_attempt_at', 'elapsed_ms', 'speed_bps',
            'memory', 'peak_memory', 'architecture', 'bytes_written', 'lease_until',
        ]) as $field) {
            $value = $fields[$field] ?? null;
            if (is_int($value) || (is_float($value) && is_finite($value))) {
                $safe[$field] = $value;
            }
        }
        foreach ([
            'uid', 'worker', 'state', 'previous_state', 'transfer_mode', 'reason', 'retry_decision', 'resume_decision',
            'validator_type', 'validator_hash', 'php', 'sapi', 'curl', 'finalization', 'publication', 'integrity', 'lease',
        ] as $field) {
            $value = $fields[$field] ?? null;
            if (is_string($value) && preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/D', $value) === 1) {
                $safe[$field] = $value;
            }
        }
        if (isset($safe['curl_errno']) && function_exists('curl_strerror')) {
            $safe['curl_message'] = curl_strerror($safe['curl_errno']);
        }
        $range = $fields['range'] ?? null;
        if (is_array($range) && array_is_list($range) && count($range) === 3 && count(array_filter($range, 'is_int')) === 3) {
            $safe['range'] = $range;
        }
        return $safe;
    }
}
