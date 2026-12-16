<?php
declare(strict_types=1);

final class OptimizerConfig
{
    private const MIB = 1048576;
    private const HISTORY = 20;
    private const BOUNDS = [
        'chunk_bytes' => [self::MIB, 512 * self::MIB],
        'slice_seconds' => [1, 600],
        'continuous_seconds' => [1, 3600],
        'checkpoint_bytes' => [262144, 16 * self::MIB],
        'checkpoint_seconds' => [1, 60],
        'stall_seconds' => [1, 600],
        'connect_seconds' => [1, 60],
        'max_workers' => [1, 4],
        'worker_budget_seconds' => [1, 3600],
        'max_retries' => [0, 15],
        'retry_base_seconds' => [0, 300],
        'retry_max_seconds' => [0, 86400],
        'retry_after_max_seconds' => [1, 604800],
    ];
    private const COMBINATIONS = [
        ['checkpoint_bytes', 'chunk_bytes'], ['checkpoint_seconds', 'slice_seconds'],
        ['connect_seconds', 'slice_seconds'], ['connect_seconds', 'stall_seconds'],
        ['slice_seconds', 'continuous_seconds'], ['slice_seconds', 'worker_budget_seconds'],
        ['retry_base_seconds', 'retry_max_seconds'],
    ];

    /** @param array<string, mixed> $config @return array<string, mixed> */
    public static function performance(array $config): array
    {
        return array_intersect_key($config, self::BOUNDS);
    }

    /** @param array<string, mixed> $base @return list<string> */
    public static function manualKeys(array $base): array
    {
        if (($base['optimizer_override_manual'] ?? false) === true) {
            return [];
        }
        return array_values(array_intersect(array_keys(self::BOUNDS), $base['optimizer_explicit_keys'] ?? []));
    }

    /** @param array<string, mixed> $values @param array<string, mixed> $base @return array<string, int> */
    public static function validate(array $values, array $base): array
    {
        foreach ($values as $key => $value) {
            $bounds = self::BOUNDS[$key] ?? null;
            if ($bounds === null || !is_int($value) || $value < $bounds[0] || $value > $bounds[1]) {
                throw self::invalid();
            }
        }
        $effective = array_replace($base, $values);
        foreach (self::COMBINATIONS as [$smaller, $larger]) {
            if ((isset($values[$smaller]) || isset($values[$larger]))
                && (!is_int($effective[$smaller] ?? null) || !is_int($effective[$larger] ?? null)
                    || $effective[$smaller] > $effective[$larger])) {
                throw self::invalid();
            }
        }
        return $values;
    }

    /** @param array<string, mixed> $base @return array<string, mixed> */
    public static function load(array $base): array
    {
        $effective = $base;
        $status = 'default';
        if (($base['optimizer_runtime_enabled'] ?? true) !== true) {
            $status = 'disabled';
        } else {
            try {
                $root = StorageInitializer::optimizerPath($base);
                $journal = self::readJournal($root . '/config-history/runtime.json', $base);
                if ($journal !== null) {
                    $active = self::overlay($journal['versions'][0]['values'], $base);
                    $effective = array_replace($base, $active);
                    $status = $active === [] ? 'default' : 'active';
                }
            } catch (Throwable $failure) {
                $status = 'fallback';
            }
        }
        $performance = self::performance($effective);
        ksort($performance);
        $effective['optimizer_revision'] = substr(hash('sha256', serialize($performance)), 0, 24);
        $effective['optimizer_runtime_status'] = $status;
        return $effective;
    }

    /** @return array<string, mixed> */
    public static function view(string $root): array
    {
        [$journal, $state] = self::snapshot($root);
        $values = $journal['versions'][0]['values'] ?? [];
        return [
            'schema' => 1, 'profile' => FILMBAZ_BASE['profile'], 'configured' => self::performance(FILMBAZ_BASE),
            'effective' => self::performance(FILMBAZ), 'revision' => FILMBAZ['optimizer_revision'],
            'status' => FILMBAZ['optimizer_runtime_status'], 'history_status' => $state,
            'enabled' => FILMBAZ_BASE['optimizer_runtime_enabled'] === true,
            'manual_keys' => self::manualKeys(FILMBAZ_BASE), 'bounds' => self::BOUNDS,
            'runtime_values' => $state === 'primary' ? $values : [],
            'generation' => self::generation($journal, $state), 'history' => $journal['versions'] ?? [],
        ];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    public static function proposedEffective(array $values): array
    {
        return array_replace(self::performance(FILMBAZ_BASE), self::overlay($values, FILMBAZ_BASE));
    }

    /** @param array<string, mixed> $values */
    public static function apply(string $root, string $expected, array $values, string $reason): void
    {
        if (!in_array($reason, ['recommendation', 'profile', 'default'], true)) {
            throw self::invalid();
        }
        self::change($root, $expected, $values, $reason);
    }

    public static function rollback(string $root, string $expected, string $version): void
    {
        if (preg_match('/\A[a-f0-9]{24}\z/D', $version) !== 1) {
            throw self::invalid();
        }
        self::change($root, $expected, [], 'rollback', $version);
    }

    /** @param array<string, mixed> $values */
    private static function change(string $root, string $expected, array $values, string $reason, ?string $target = null): void
    {
        if (FILMBAZ_BASE['optimizer_runtime_enabled'] !== true) {
            throw new JobError('optimizer_config_disabled', 'تغییر تنظیمات از پنل در تنظیمات خصوصی غیرفعال است.', 403);
        }
        $lock = LockManager::require('optimizer-config');
        try {
            [$journal, $state] = self::snapshot($root);
            if (!hash_equals(self::generation($journal, $state), $expected)) {
                throw new JobError('optimizer_stale', 'تنظیمات در درخواست دیگری تغییر کرده‌اند. صفحه را تازه‌سازی کنید.');
            }
            if ($target !== null) {
                $values = null;
                foreach ($journal['versions'] ?? [] as $version) {
                    if ($version['id'] === $target) {
                        $values = $version['values'];
                        break;
                    }
                }
                if ($values === null) {
                    throw self::invalid();
                }
            }
            $values = self::overlay($values, FILMBAZ_BASE);
            $previous = $journal['versions'] ?? [self::version([], 'default')];
            if ($journal === null || $state === 'primary') {
                OptimizerStore::write($root . '/config-history/backup.json', ['schema' => 1, 'versions' => $previous]);
            }
            $versions = array_slice([self::version($values, $reason), ...$previous], 0, self::HISTORY);
            OptimizerStore::write($root . '/config-history/runtime.json', ['schema' => 1, 'versions' => $versions]);
        } finally {
            LockManager::release($lock);
        }
    }

    /** @param array<string, mixed> $values @param array<string, mixed> $base @return array<string, int> */
    private static function overlay(array $values, array $base): array
    {
        foreach ($values as $key => $value) {
            $bounds = self::BOUNDS[$key] ?? null;
            if ($bounds === null || !is_int($value) || $value < $bounds[0] || $value > $bounds[1]) {
                throw self::invalid();
            }
        }
        foreach (self::manualKeys($base) as $key) {
            unset($values[$key]);
        }
        $active = self::validate($values, $base);
        $ceiling = $base['optimizer_max_workers'] ?? null;
        if (isset($active['max_workers']) && is_int($ceiling) && $active['max_workers'] > $ceiling) {
            throw self::invalid();
        }
        $replay = $base['optimizer_max_replay_bytes'] ?? null;
        if (isset($active['checkpoint_bytes']) && is_int($replay) && $active['checkpoint_bytes'] > $replay) {
            throw self::invalid();
        }
        return $active;
    }

    /** @return array{?array<string, mixed>, string} */
    private static function snapshot(string $root): array
    {
        try {
            $journal = self::readJournal($root . '/config-history/runtime.json');
            if ($journal !== null) {
                return [$journal, 'primary'];
            }
        } catch (Throwable $failure) {
            $state = 'invalid';
        }
        try {
            $backup = self::readJournal($root . '/config-history/backup.json');
            if ($backup !== null) {
                return [$backup, 'backup'];
            }
        } catch (Throwable $failure) {
            $state = 'invalid';
        }
        return [null, $state ?? 'empty'];
    }

    /** @param array<string, mixed>|null $config @return array<string, mixed>|null */
    private static function readJournal(string $path, ?array $config = null): ?array
    {
        $journal = OptimizerStore::read($path, 32768, $config);
        if ($journal === null) {
            return null;
        }
        $versions = $journal['versions'] ?? null;
        if (count($journal) !== 2 || ($journal['schema'] ?? null) !== 1 || !is_array($versions)
            || !array_is_list($versions) || count($versions) < 1 || count($versions) > self::HISTORY) {
            throw self::invalid();
        }
        $seen = [];
        foreach ($versions as $version) {
            if (!is_array($version) || count($version) !== 4 || !is_string($version['id'] ?? null)
                || preg_match('/\A[a-f0-9]{24}\z/D', $version['id']) !== 1 || isset($seen[$version['id']])
                || !is_int($version['at'] ?? null) || $version['at'] < 1 || !is_array($version['values'] ?? null)
                || !in_array($version['reason'] ?? null, ['recommendation', 'profile', 'default', 'rollback'], true)) {
                throw self::invalid();
            }
            foreach ($version['values'] as $name => $value) {
                $bounds = self::BOUNDS[$name] ?? null;
                if ($bounds === null || !is_int($value) || $value < $bounds[0] || $value > $bounds[1]) {
                    throw self::invalid();
                }
            }
            $seen[$version['id']] = true;
        }
        return $journal;
    }

    /** @param array<string, mixed>|null $journal */
    private static function generation(?array $journal, string $state): string
    {
        return hash('sha256', serialize([
            $state, $journal['versions'][0]['id'] ?? null, self::performance(FILMBAZ_BASE), self::manualKeys(FILMBAZ_BASE),
            FILMBAZ_BASE['optimizer_runtime_enabled'], FILMBAZ_BASE['optimizer_max_workers'], FILMBAZ_BASE['optimizer_max_replay_bytes'],
        ]));
    }

    /** @param array<string, int> $values @return array{id: string, at: int, reason: string, values: array<string, int>} */
    private static function version(array $values, string $reason): array
    {
        return ['id' => bin2hex(random_bytes(12)), 'at' => time(), 'reason' => $reason, 'values' => $values];
    }

    private static function invalid(): JobError
    {
        return new JobError('optimizer_config', 'مقادیر عملکردی یا نسخهٔ تنظیمات معتبر نیستند.', 422);
    }
}
