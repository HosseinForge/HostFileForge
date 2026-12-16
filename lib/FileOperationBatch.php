<?php
declare(strict_types=1);

/** Reserves the entire selection. At most one child per batch is outstanding. */
final class FileOperationBatch
{
    public const MAX_ITEMS = 200;
    private const PAGE_SIZE = 20;
    private const STATES = ['pending', 'processing', 'completed', 'skipped', 'failed', 'recovery_required'];

    public static function submit(string $kind, array $items, string $target, string $csrf, string $requestId): array
    {
        $root = FileOperationStore::root(true);
        $id = substr(hash('sha256', 'batch:' . $requestId), 0, 32);
        $fingerprint = hash('sha256', serialize([$kind, $target, $items]));
        $existing = FileOperationStore::header($root, $id);
        if ($existing !== null) {
            if ($existing['fingerprint'] !== $fingerprint) {
                throw new JobError('fm_request_conflict', t('fm.batchReplayConflict'), 409);
            }
            return $existing;
        }
        if (FileManagerState::pending() !== null) {
            throw new JobError('fm_recovery_required', t('ابتدا ژورنال عملیات مستقیم را بررسی کنید.'), 409);
        }
        $targetEntry = $kind === 'trash' ? null : managerEntry($target);
        if ($targetEntry !== null && ($targetEntry['mode'] & 0170000) !== 0040000) {
            throw new JobError('fm_parent', t('مقصد باید پوشه باشد.'), 422);
        }
        $rows = $paths = [];
        foreach ($items as $item) {
            $source = $item['path'];
            $destination = $item['destination'];
            $entry = managerEntry($source);
            if (!hash_equals(managerGuard($source, FileManagerState::identity($entry), $csrf), $item['guard'])) {
                throw new JobError('fm_stale', t('مبدأ از زمان نمایش تغییر کرده است. صفحه را تازه‌سازی کنید.'), 409);
            }
            if ($destination !== null) {
                FileOperationRunner::targetParent($destination, ($entry['mode'] & 0170000) === 0040000, false);
            }
            $rows[] = ['source'=>$source, 'destination'=>$destination, 'snapshot'=>MediaFiles::snapshot($entry),
                'state'=>'pending', 'reason'=>null];
            $paths[] = $source;
            if ($destination !== null) {
                $paths[] = $destination;
            }
        }
        $keys = array_map(FileManagerState::fold(...), $paths);
        $selected = array_fill_keys($keys, true);
        if (count($selected) !== count($paths)) {
            throw new JobError('fm_overlap', t('fm.batchOverlap'), 409);
        }
        foreach ($keys as $path) {
            while (($path = getParentRelativePath($path)) !== '') {
                if (isset($selected[$path])) {
                    throw new JobError('fm_overlap', t('fm.batchOverlap'), 409);
                }
            }
        }
        FileOperationQueue::assertAvailable(...$paths);
        (new FileManagerOperations(new ProgressManager()))->checkJobs('copy', $paths[0], null, array_slice($paths, 1));
        FileOperationQueue::admitBatch($root);
        $now = time();
        $header = ['version'=>1, 'id'=>$id, 'type'=>'bulk', 'source'=>null, 'destination'=>null, 'trash_id'=>null,
            'fingerprint'=>$fingerprint, 'state'=>'queued', 'phase'=>'prepare', 'directory'=>false, 'created'=>$now,
            'updated'=>$now, 'attempts'=>0, 'total_bytes'=>null, 'total_files'=>count($rows), 'reason'=>null,
            'committed_bytes'=>0, 'verified_bytes'=>0, 'batch_kind'=>$kind];
        FileOperationStore::saveMedia($root, $id, ['kind'=>$kind, 'target'=>$target,
            'target_id'=>$targetEntry === null ? null : FileManagerState::identity($targetEntry),
            'cursor'=>0, 'rows'=>$rows]);
        self::save($root, $header);
        FileOperationQueue::audit($header, 'enqueued');
        return $header;
    }

    private static function detail(string $root, string $id): array
    {
        $batch = FileOperationStore::mediaDetail($root, $id);
        if (!in_array($batch['kind'] ?? null, ['copy','move','trash'], true)
            || !is_string($batch['target'] ?? null) || FileManagerState::relative($batch['target']) !== $batch['target']
            || !array_key_exists('target_id', $batch) || !is_array($batch['rows'] ?? null) || !array_is_list($batch['rows'])
            || count($batch['rows']) < 1 || count($batch['rows']) > self::MAX_ITEMS
            || !is_int($batch['cursor'] ?? null) || $batch['cursor'] < 0 || $batch['cursor'] > count($batch['rows'])) {
            throw FileOperationStore::error();
        }
        foreach ($batch['rows'] as $row) {
            if (!is_string($row['source'] ?? null) || FileManagerState::relative($row['source']) === ''
                || !array_key_exists('destination', $row)
                || ($batch['kind'] === 'trash' ? $row['destination'] !== null :
                    (!is_string($row['destination']) || FileManagerState::relative($row['destination']) === ''
                        || getParentRelativePath($row['destination']) !== $batch['target']))
                || !in_array($row['state'] ?? null, self::STATES, true) || !is_array($row['snapshot'] ?? null)
                || (isset($row['child']) && (!is_string($row['child']) || FileOperationStore::id($row['child']) !== $row['child']))) {
                throw FileOperationStore::error();
            }
        }
        return $batch;
    }

    public static function reservedPaths(string $root, string $id): array
    {
        $paths = [];
        foreach (self::detail($root, $id)['rows'] as $row) {
            if (in_array($row['state'], ['pending','processing','recovery_required'], true)) {
                $paths[] = $row['source'];
                if ($row['destination'] !== null) {
                    $paths[] = $row['destination'];
                }
            }
        }
        return $paths;
    }

    public static function results(string $root, string $id, int $page): array
    {
        $batch = self::detail($root, $id);
        $counts = array_fill_keys(self::STATES, 0);
        $canRetry = ($batch['retry_prepared'] ?? false) === true;
        foreach ($batch['rows'] as $row) {
            $counts[$row['state']]++;
            $canRetry = $canRetry || ($row['state'] === 'failed' && !isset($row['child']));
        }
        $pages = (int)ceil(count($batch['rows']) / self::PAGE_SIZE);
        $page = max(1, min($page, $pages));
        $rows = array_slice($batch['rows'], ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        return ['counts'=>$counts, 'can_retry'=>$canRetry, 'page'=>$page, 'pages'=>$pages, 'kind'=>$batch['kind'], 'target'=>$batch['target'],
            'rows'=>array_map(static fn(array $row): array => array_diff_key($row, ['snapshot'=>true]), $rows)];
    }

    public static function run(string $root, array $job, float $deadline, ?Closure $fault): array
    {
        $id = $job['id'];
        $batch = self::detail($root, $id);
        unset($batch['retry_prepared']);
        $job['started'] ??= time();
        $job['attempts'] = max(1, $job['attempts']);
        $job['slices'] = ($job['slices'] ?? 0) + 1;
        $job['state'] = 'queued';
        unset($job['retry_at']);
        try {
            if (FileOperationStore::commandRequest($root, $id) === 'cancel') {
                $control = LockManager::require(FileOperationQueue::jobLock($id, true));
                try {
                    $job['cancel_requested'] = true;
                    self::save($root, $job);
                    FileOperationStore::commandRequest($root, $id, false);
                } finally {
                    LockManager::release($control);
                }
            }
            // Complete one retirement/dispatch at a time. A child can run in a later Worker invocation.
            $index = $batch['cursor'];
            if (isset($batch['rows'][$index]) && microtime(true) < $deadline) {
                $row = &$batch['rows'][$index];
                $request = 'batch:' . $id . ':' . $index;
                $childId = substr(hash('sha256', $request), 0, 32);
                $child = FileOperationStore::header($root, $childId);
                if ($child !== null && ($child['batch_parent'] ?? null) !== $id) {
                    throw FileOperationStore::error();
                }
                if ($child !== null && !FileOperationQueue::terminal($child)) {
                    $row['child'] = $childId;
                    $row['state'] = 'processing';
                    if (in_array($child['state'], ['recovery_required','paused'], true)) {
                        $job['state'] = 'recovery_required';
                        $row['state'] = 'recovery_required';
                        $row['reason'] = $child['reason'] ?? 'fm_batch_child';
                    } elseif (($child['retry_at'] ?? 0) > time()) {
                        self::wait($job, $child['retry_at']);
                    } else {
                        $childLock = FileOperationQueue::jobLock($childId);
                        $covered = $childLock === FileOperationQueue::jobLock($id);
                        // Queue job locks use bounded buckets. The parent can already hold this bucket.
                        $lock = $covered ? null : LockManager::acquire($childLock);
                        if ($covered || $lock !== null) {
                            try {
                                $fresh = FileOperationStore::header($root, $childId);
                                if ($fresh !== null && in_array($fresh['state'], ['queued','running','retry_wait'], true)) {
                                    (new FileOperationRunner($root, $deadline, $fault))->run($fresh);
                                }
                            } finally {
                                LockManager::release($lock);
                            }
                        }
                    }
                } elseif ($child !== null && !in_array($row['state'], ['completed','skipped','failed'], true)) {
                    $row['child'] = $childId;
                    $row['reason'] = $child['reason'];
                    $row['state'] = match ($child['state']) {
                        'completed' => 'completed', 'cancelled' => 'skipped', default => 'failed',
                    };
                    FileOperationStore::saveMedia($root, $id, $batch);
                    if ($fault !== null) {
                        $fault('batch-outcome-committed', $job);
                    }
                } elseif ($child !== null) {
                    // The durable outcome precedes retirement. A crash during retirement can repeat it.
                    $tree = LockManager::require('download-tree');
                    try {
                        if ($child['type'] === 'trash' && $child['state'] === 'completed') {
                            FileOperationStore::retainBatchTrash($root, $childId);
                        } else {
                            FileOperationStore::prune($root, $childId);
                        }
                    } finally {
                        LockManager::release($tree);
                    }
                    $batch['cursor']++;
                } elseif (in_array($row['state'], ['completed','skipped','failed'], true)) {
                    $batch['cursor']++;
                } elseif (isset($row['child'])) {
                    // An acknowledged but absent child is ambiguous. Never dispatch it again.
                    throw FileOperationStore::error();
                } elseif ($job['cancel_requested'] ?? false) {
                    foreach (array_keys($batch['rows']) as $remaining) {
                        if ($remaining >= $index && $batch['rows'][$remaining]['state'] === 'pending') {
                            $batch['rows'][$remaining]['state'] = 'skipped';
                        }
                    }
                    $batch['cursor'] = count($batch['rows']);
                } else {
                    try {
                        FileOperationQueue::enqueue($batch['kind'], $row['source'], $row['destination'],
                            requestId: $request, expectedSnapshot: $row['snapshot'], batchParent: $id,
                            expectedTarget: $batch['target_id']);
                        $row['child'] = $childId;
                        $row['state'] = 'processing';
                    } catch (JobError $failure) {
                        if (in_array($failure->reason, ['busy','fm_queue_full','fm_history_full','fm_batch_trash_full'], true)) {
                            self::wait($job, time() + 2);
                        } else {
                            $row['state'] = 'failed';
                            $row['reason'] = $failure->reason;
                            $batch['cursor']++;
                        }
                    }
                }
            }
            FileOperationStore::saveMedia($root, $id, $batch);
            $counts = array_count_values(array_column($batch['rows'], 'state'));
            $job['batch_completed'] = $counts['completed'] ?? 0;
            $job['batch_failed'] = $counts['failed'] ?? 0;
            $job['batch_skipped'] = $counts['skipped'] ?? 0;
            $job['processed_files'] = $job['batch_completed'] + $job['batch_failed'] + $job['batch_skipped'];
            if ($batch['cursor'] >= count($batch['rows'])) {
                $job['state'] = $job['batch_completed'] === count($batch['rows']) ? 'completed'
                    : ($job['batch_completed'] > 0 ? 'partially_completed' : (($job['cancel_requested'] ?? false) ? 'cancelled' : 'failed'));
                $job['phase'] = 'done';
                $job['finished'] = time();
            }
        } catch (JobError $failure) {
            if ($failure->reason === 'busy') {
                self::wait($job, time() + 2);
            } else {
                $job['state'] = 'recovery_required';
                $job['reason'] = $failure->reason;
            }
        }
        self::save($root, $job);
        return $job;
    }

    public static function control(string $root, array $job, string $command, array $headers): array
    {
        $terminal = FileOperationQueue::terminal($job);
        $batch = self::detail($root, $job['id']);
        $changed = $terminal && $command === 'retry';
        if ($changed) {
            $retryPaths = [];
            foreach ($batch['rows'] as &$row) {
                if (!isset($row['child']) && ($row['state'] === 'failed'
                    || (($batch['retry_prepared'] ?? false) && $row['state'] === 'pending'))) {
                    $row['state'] = 'pending';
                    $row['reason'] = null;
                    $retryPaths[] = $row['source'];
                    if ($row['destination'] !== null) {
                        $retryPaths[] = $row['destination'];
                    }
                }
            }
            unset($row);
            if ($retryPaths === []) {
                throw self::invalidCommand();
            }
            self::requireRunnerCapacity($headers);
            if (count(array_filter($headers, static fn(array $header): bool => !FileOperationQueue::terminal($header)))
                >= FileOperationStore::ACTIVE_LIMIT) {
                throw new JobError('fm_queue_full', t('صف عملیات فعال پر است.'), 429);
            }
            FileOperationQueue::assertAvailableExcept($job['id'], ...$retryPaths);
            $batch['cursor'] = 0;
            $batch['retry_prepared'] = true;
            FileOperationStore::saveMedia($root, $job['id'], $batch);
            unset($job['cancel_requested'], $job['finished']);
            $job['phase'] = 'prepare';
        } elseif ($terminal || !in_array($command, ['cancel','retry'], true)) {
            throw self::invalidCommand();
        }
        if ($command === 'cancel') {
            $job['cancel_requested'] = true;
        } elseif ($job['state'] === 'recovery_required') {
            $childId = $batch['rows'][$batch['cursor']]['child'] ?? null;
            $child = $childId === null ? null : FileOperationStore::header($root, $childId);
            if ($child !== null && in_array($child['state'], ['recovery_required','paused'], true)) {
                FileOperationQueue::control($childId, $child['state'] === 'paused' ? 'resume' : 'retry', $job['id']);
            }
        }
        $job['state'] = 'queued';
        $job['reason'] = null;
        unset($job['retry_at']);
        self::save($root, $job);
        FileOperationQueue::audit($job, $command);
        return $job;
    }

    public static function requireRunnerCapacity(array $headers): void
    {
        // At least one active slot must be available to a child when other jobs drain.
        $parents = array_filter($headers, static fn(array $header): bool =>
            $header['type'] === 'bulk' && !FileOperationQueue::terminal($header));
        if (count($parents) >= FileOperationStore::ACTIVE_LIMIT - 1) {
            throw new JobError('fm_queue_full', t('صف عملیات فعال پر است.'), 429);
        }
    }

    private static function invalidCommand(): JobError
    {
        return new JobError('fm_operation_transition', t('این فرمان در وضعیت فعلی مجاز نیست.'), 409);
    }

    private static function wait(array &$job, int $until): void
    {
        $job['state'] = 'retry_wait';
        $job['retry_at'] = $until;
    }

    private static function save(string $root, array &$job): void
    {
        $job['updated'] = time();
        FileOperationStore::saveHeader($root, $job);
    }
}
