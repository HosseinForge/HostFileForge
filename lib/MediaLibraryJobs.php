<?php
declare(strict_types=1);

final class MediaLibraryJobs
{
    public const TYPES = ['media-rename', 'media-undo', 'media-hash', 'media-storage', 'media-duplicates',
        'media-zip', 'media-extract', 'media-export', 'media-history'];

    public static function enqueue(string $type, array $fields, string $csrf): array
    {
        $paths = [];
        $selection = $fields['paths'] ?? [];
        switch ($type) {
            case 'media-rename':
                $rules = is_array($fields['rules'] ?? null) ? $fields['rules'] : [];
                $rows = MediaRename::approved(MediaFiles::selection($selection), $rules, request_string($fields, 'approval'), $csrf);
                $task = ['rows' => $rows];
                $paths = [...array_column($rows, 'source'), ...array_column($rows, 'target')];
                break;
            case 'media-undo':
                $task = ['rows' => MediaRename::undo(request_string($fields, 'original'))];
                $paths = [...array_column($task['rows'], 'source'), ...array_column($task['rows'], 'target')];
                break;
            case 'media-zip':
                $target = request_string($fields, 'target');
                $sources = MediaFiles::selection($selection);
                foreach ($sources as $source) {
                    if (FileManagerState::overlap($source, $target)) {
                        throw new JobError('fm_overlap', 'مقصد ZIP باید خارج از پوشه‌های انتخاب‌شده باشد.', 422);
                    }
                    managerEntry($source);
                }
                $task = ['sources' => $sources, 'target' => $target, 'parent' => MediaArchive::target($target, false)];
                $paths = [...$sources, $target];
                break;
            case 'media-extract':
                $source = request_string($fields, 'source');
                $target = request_string($fields, 'target');
                $parent = MediaArchive::target($target, true);
                (new FileManagerOperations(new ProgressManager()))->requireDirectoryPublication($target);
                $archive = MediaArchive::inspect($source);
                $task = ['source' => $source, 'source_identity' => $archive['identity'], 'target' => $target, 'parent' => $parent];
                $paths = [$source, $target];
                break;
            case 'media-hash':
                $files = [];
                foreach (MediaFiles::selection($selection) as $path) {
                    $files[] = ['path' => $path, 'identity' => MediaFiles::snapshot(MediaFiles::regular($path))];
                }
                $expected = strtolower(request_string($fields, 'expected'));
                if ($expected !== '' && (count($files) !== 1 || !UploadStore::sha($expected))) {
                    throw new JobError('media_hash_expected', 'برای مقایسه، یک فایل و SHA-256 معتبر انتخاب کنید.', 422);
                }
                $task = ['files' => $files, 'expected' => $expected];
                break;
            case 'media-storage':
            case 'media-duplicates':
            case 'media-export':
                $roots = MediaFiles::selection($selection, true);
                $roots = array_values(array_filter($roots, static function (string $path) use ($roots): bool {
                    foreach ($roots as $other) {
                        if ($path !== $other && FileManagerState::within($other, $path)) {
                            return false;
                        }
                    }
                    return true;
                }));
                $task = ['roots' => $roots];
                break;
            case 'media-history':
                $task = [];
                break;
            default:
                throw new JobError('media_job', 'نوع عملیات کتابخانه معتبر نیست.', 422);
        }
        return FileOperationQueue::enqueueMedia($type, $task, $paths, request_string($fields, 'request'));
    }

    /** A resumption uses the same durable queue, job lock and admission limits as Copy and Trash. */
    public static function run(string $root, array $job, float $deadline, ?Closure $fault): array
    {
        $job['started'] ??= time();
        $job['heartbeat'] = time();
        $job['slices'] = ($job['slices'] ?? 0) + 1;
        $job['attempts'] += (int)($job['attempts'] === 0 || $job['state'] === 'running' || ($job['new_attempt'] ?? false));
        $job['state'] = 'running';
        FileOperationStore::saveHeader($root, $job);
        $task = [];
        $id = $job['id'];
        $checkpoint = static function () use ($root, $id, &$job, &$task): void {
            $job['peak_memory_bytes'] = max($job['peak_memory_bytes'] ?? 0, memory_get_peak_usage(true));
            $job['updated'] = time();
            FileOperationStore::saveMedia($root, $id, $task);
            FileOperationStore::saveHeader($root, $job);
        };
        try {
            $task = FileOperationStore::mediaDetail($root, $id);
            $command = self::command($root, $job);
            if ($command === 'cancel' && !in_array($job['phase'], ['publishing', 'published'], true)) {
                if (in_array($job['type'], ['media-zip', 'media-extract'], true)) {
                    MediaArchive::cleanup($root, $task, $job);
                }
                $job['state'] = 'cancelled';
                $job['phase'] = 'done';
            } elseif ($command === 'pause') {
                $job['state'] = 'paused';
            } else {
                $finished = match ($job['type']) {
                    'media-rename', 'media-undo' => MediaRename::advance($task, $job, $checkpoint, $fault),
                    'media-hash' => self::hash($task, $job, $deadline),
                    'media-storage', 'media-duplicates', 'media-export' => self::inventory($root, $task, $job, $deadline),
                    'media-history' => self::history($root, $task, $job, $deadline),
                    'media-zip', 'media-extract' => MediaArchive::advance($root, $task, $job, $checkpoint, $deadline, $fault),
                };
                $job['state'] = $finished ? 'completed' : 'queued';
                if ($finished) {
                    if (isset($task['rows'])) {
                        $job['media_successful'] = count(array_column($task['rows'], 'published'));
                        $job['media_failed'] = count($task['rows']) - $job['media_successful'];
                    } elseif (isset($task['hashes'])) {
                        $job['media_failed'] = count(array_filter($task['hashes'], static fn(array $item): bool => $item['sha256'] === null));
                        $job['media_successful'] = count($task['hashes']) - $job['media_failed'];
                    }
                    if (($job['media_failed'] ?? 0) > 0) {
                        $job['state'] = $job['media_successful'] > 0 ? 'partially_completed' : 'failed';
                    }
                    $job['phase'] = 'done';
                }
            }
            $job['reason'] = null;
            unset($job['new_attempt'], $job['retry_at']);
            if (FileOperationQueue::terminal($job)) {
                $job['finished'] = time();
            }
            $checkpoint();
        } catch (Throwable $failure) {
            $job = FileOperationStore::header($root, $id) ?? $job;
            $reason = $failure instanceof JobError ? $failure->reason : 'media_storage';
            $job['reason'] = $reason;
            $job['state'] = $reason === 'busy' ? 'queued' : 'recovery_required';
            if (!in_array($job['phase'], ['publishing', 'published'], true) && self::inputFailure($reason)) {
                try {
                    if (in_array($job['type'], ['media-zip', 'media-extract'], true)) {
                        MediaArchive::cleanup($root, $task, $job);
                    }
                    $job['state'] = 'failed';
                    $job['finished'] = time();
                } catch (Throwable $cleanupFailure) {
                    $job['reason'] = 'media_cleanup';
                }
            }
            $job['updated'] = time();
            FileOperationQueue::remember($job, 'attempt_failed');
            FileOperationStore::saveHeader($root, $job);
        }
        if (FileOperationQueue::terminal($job)) {
            FileOperationQueue::audit($job, 'finished');
        }
        return $job;
    }

    private static function inputFailure(string $reason): bool
    {
        return in_array($reason, ['media_changed', 'invalid_path', 'fm_missing', 'fm_protected', 'media_zip_member',
            'media_zip_invalid', 'media_zip_count', 'media_zip_collision', 'media_zip_limit', 'media_zip_crc',
            'media_zip_budget', 'media_zip_size', 'media_zip_unsupported', 'upload_content', 'fm_directory_noreplace'], true);
    }

    private static function command(string $root, array &$job): ?string
    {
        $lock = LockManager::require(FileOperationQueue::jobLock($job['id'], true));
        try {
            $command = FileOperationStore::commandRequest($root, $job['id']);
            if ($command === 'cancel' || ($job['cancel_requested'] ?? false)) {
                $job['cancel_requested'] = true;
                FileOperationStore::saveHeader($root, $job);
                $command = 'cancel';
            }
            if ($command === 'pause') {
                $job['state'] = 'paused';
                FileOperationStore::saveHeader($root, $job);
            }
            if ($command !== null) {
                FileOperationStore::commandRequest($root, $job['id'], false);
            }
            return $command;
        } finally {
            LockManager::release($lock);
        }
    }

    private static function hash(array &$task, array &$job, float $deadline): bool
    {
        $index = $task['index'] ?? 0;
        $task['cursor'] ??= [];
        $job['total_files'] = count($task['files']);
        $job['total_bytes'] = array_sum(array_map(static fn(array $file): int => $file['identity'][3], $task['files']));
        $job['phase'] = 'transfer';
        if ($index >= $job['total_files']) {
            return true;
        }
        $file = $task['files'][$index];
        $job['current_file'] = $file['path'];
        $reason = null;
        try {
            $digest = MediaInventory::hashStep($file, $task['cursor'], $deadline);
            if ($digest === null) {
                $job['verified_bytes'] = ($job['committed_bytes'] ?? 0) + $task['cursor']['offset'];
                return false;
            }
        } catch (JobError $failure) {
            $reason = $failure->reason;
            $digest = null;
            $task['cursor'] = [];
        }
        $task['hashes'][] = ['path' => $file['path'], 'identity' => $file['identity'], 'sha256' => $digest, 'reason' => $reason,
            'matches' => $digest === null || $task['expected'] === '' ? null : hash_equals($task['expected'], $digest)];
        $job['committed_bytes'] += $digest === null ? 0 : $file['identity'][3];
        $job['verified_bytes'] = $job['committed_bytes'];
        $job['processed_files'] = $task['index'] = $index + 1;
        return $task['index'] === $job['total_files'];
    }

    private static function inventory(string $root, array &$task, array &$job, float $deadline): bool
    {
        if (!($task['scan_done'] ?? false)) {
            $job['phase'] = 'inventory';
            $task['scan_done'] = MediaInventory::scan($task, $job, $deadline);
            if (!$task['scan_done']) {
                return false;
            }
        }
        if ($job['type'] === 'media-storage') {
            $task['result']['disk'] = MediaInventory::disk($root);
            return true;
        }
        if ($job['type'] === 'media-export') {
            return true;
        }
        $job['phase'] = 'transfer';
        return self::duplicates($task, $job, $deadline);
    }

    private static function duplicates(array &$task, array &$job, float $deadline): bool
    {
        $files = $task['files'] ?? [];
        if (!isset($task['sizes'])) {
            $task['sizes'] = array_count_values(array_map(static fn(array $file): int => $file['identity'][3], $files));
            $task['similar'] = [];
            $task['aliases'] = [];
            foreach ($files as $index => $file) {
                $base = basename($file['path']);
                $normalized = function_exists('mb_strtolower') ? mb_strtolower($base, 'UTF-8') : strtolower($base);
                $task['similar'][$normalized][] = $index;
                if ($file['identity'][6] > 1) {
                    $task['aliases'][$file['identity'][0] . ':' . $file['identity'][1]][] = $index;
                }
            }
        }
        $task['index'] ??= 0;
        $task['cursor'] ??= [];
        if (!($task['fingerprinted'] ?? false)) {
            for ($n = 0; $n < 40 && $task['index'] < count($files) && microtime(true) < $deadline; $n++) {
                $index = $task['index']++;
                $file = $files[$index];
                $size = $file['identity'][3];
                if ($task['sizes'][$size] < 2 || $file['identity'][6] !== 1) {
                    continue;
                }
                try {
                    $fingerprint = MediaInventory::fingerprint($file);
                    $task['probable'][$size . ':' . $fingerprint][] = $index;
                } catch (JobError $failure) {
                    $task['result']['partial'] = true;
                }
            }
            if ($task['index'] < count($files)) {
                return false;
            }
            $task['fingerprinted'] = true;
            $task['hash_indices'] = [];
            foreach ($task['probable'] ?? [] as $group) {
                if (count($group) > 1) {
                    array_push($task['hash_indices'], ...$group);
                }
            }
            $task['index'] = 0;
        }
        if ($task['index'] >= count($task['hash_indices'])) {
            return true;
        }
        $index = $task['hash_indices'][$task['index']];
        $file = $files[$index];
        $job['current_file'] = $file['path'];
        try {
            $digest = MediaInventory::hashStep($file, $task['cursor'], $deadline);
            if ($digest === null) {
                return false;
            }
            $task['verified'][$file['identity'][3] . ':' . $digest][] = $index;
            $job['verified_bytes'] += $file['identity'][3];
        } catch (JobError $failure) {
            $task['result']['partial'] = true;
            $task['cursor'] = [];
        }
        $task['index']++;
        return false;
    }

    private static function history(string $root, array &$task, array &$job, float $deadline): bool
    {
        $progress = new ProgressManager();
        $task['ids'] ??= self::historyIds();
        $task['index'] ??= 0;
        $job['phase'] = 'inventory';
        $job['total_files'] = count($task['ids']);
        for ($count = 0; $count < 40 && $task['index'] < count($task['ids']) && microtime(true) < $deadline; $count++) {
            $download = $progress->read($task['ids'][$task['index']++]);
            if ($download === null || $download['status'] !== 'completed') {
                continue;
            }
            $original = MediaFiles::path($download['dir'], $download['file']);
            $location = isset($download['managed_publication']) ? $download['managed_publication']['location'] : $download;
            $current = $location === null ? null : MediaFiles::path($location['dir'], $location['file']);
            $identity = $location['identity'] ?? $download['publication_intent'] ?? null;
            $task['history'][] = self::historyRow('download', $download['uid'], $original, $current, $identity,
                $location === null ? ($download['managed_publication']['operation'] ?? null) : null);
        }
        $job['processed_files'] = $task['index'];
        if ($task['index'] < count($task['ids'])) {
            return false;
        }
        if (!isset($task['uploads'])) {
            $uploadRoot = UploadStore::root();
            $task['uploads'] = $uploadRoot === null ? [] : array_values(array_map(
                static fn(array $upload): array => array_intersect_key($upload, array_flip(['id', 'created', 'destination', 'publication'])),
                array_filter(UploadStore::all($uploadRoot), static fn(array $upload): bool => $upload['state'] === 'completed')));
            $task['upload_index'] = 0;
        }
        if ($task['upload_index'] >= count($task['uploads'])) {
            return true;
        }
        $operations = self::reconciliation($root);
        for ($count = 0; $count < 12 && $task['upload_index'] < count($task['uploads']) && microtime(true) < $deadline; $count++) {
            $task['history'][] = self::uploadHistory($root, $task['uploads'][$task['upload_index']++], $operations);
        }
        return $task['upload_index'] >= count($task['uploads']);
    }

    private static function historyIds(): array
    {
        $files = new FilesystemIterator(FILMBAZ['state_dir'], FilesystemIterator::SKIP_DOTS);
        $ids = [];
        $examined = 0;
        foreach ($files as $file) {
            if (++$examined > 10000 || count($ids) >= 1000) {
                break;
            }
            if (preg_match('/\Ajob-([A-Za-z0-9_-]{1,80})\.json\z/D', $file->getFilename(), $match) === 1) {
                $ids[] = $match[1];
            }
        }
        return $ids;
    }

    private static function reconciliation(string $root): array
    {
        $headers = array_filter(FileOperationStore::headers($root), static fn(array $header): bool =>
            (in_array($header['state'], ['completed', 'partially_completed'], true)
                || ($header['state'] === 'cancelled' && isset($header['conflict_policy'])))
            && in_array($header['type'], ['move', 'trash', 'restore', 'purge', 'media-rename', 'media-undo'], true));
        uasort($headers, static fn(array $a, array $b): int => [$a['finished'], $a['created']] <=> [$b['finished'], $b['created']]);
        $operations = [];
        foreach ($headers as $header) {
            if (in_array($header['type'], ['media-rename', 'media-undo'], true)) {
                foreach (FileOperationStore::mediaDetail($root, $header['id'])['rows'] as $row) {
                    if (isset($row['published'])) {
                        $operations[] = ['type' => 'rename', 'id' => $header['id'], 'time' => $header['finished'],
                            'source' => $row['source'], 'target' => $row['target'], 'identity' => array_slice($row['identity'], 0, 5)];
                    }
                }
                continue;
            }
            $operationType = isset($header['conflict_policy']) ? 'merge_move' : $header['type'];
            $operations[] = ['type' => $operationType, 'id' => $header['id'], 'time' => $header['finished'],
                'source' => $header['source'], 'target' => $header['destination'], 'trash_id' => $header['trash_id'],
                'identity' => $header['published_identity'] ?? null, 'directory' => $header['directory']];
        }
        return $operations;
    }

    private static function uploadHistory(string $root, array $upload, array $operations): array
    {
        $original = $upload['destination'];
        $path = $original;
        $identity = $upload['publication'] ?? null;
        $trash = null;
        $suffix = '';
        $event = null;
        foreach ($operations as $operation) {
            if ($identity === null || $operation['time'] < $upload['created']) {
                continue;
            }
            if ($trash !== null && ($operation['trash_id'] ?? null) === $trash) {
                if ($operation['type'] === 'restore' && $operation['target'] !== null) {
                    $path = $operation['target'] . $suffix;
                    $trash = null;
                    $event = 'restored';
                } elseif ($operation['type'] === 'purge') {
                    $event = 'permanently_removed';
                }
                continue;
            }
            if ($path === null || !is_string($operation['source'])
                || !FileManagerState::within($operation['source'], $path)) {
                continue;
            }
            $candidateSuffix = substr($path, strlen($operation['source']));
            if ($operation['type'] === 'merge_move') {
                $published = self::mergedUploadLocation($root, $operation, ltrim($candidateSuffix, '/'), $identity);
                if ($published !== null) {
                    $path = $published;
                    $event = 'moved';
                }
            } elseif ($operation['type'] === 'trash') {
                if ($candidateSuffix === '' && $operation['identity'] === $identity) {
                    $trash = $operation['id'];
                    $suffix = $candidateSuffix;
                    $path = null;
                    $event = 'in_trash';
                }
            } elseif (in_array($operation['type'], ['rename', 'move'], true) && is_string($operation['target'])
                && ($candidateSuffix !== '' || $operation['identity'] === $identity)) {
                $path = $operation['target'] . $candidateSuffix;
                $event = $operation['type'] === 'rename' ? 'renamed' : 'moved';
            }
        }
        $row = self::historyRow('upload', $upload['id'], $original, $path, $identity, $trash);
        $row['history_event'] = $row['state'] === 'local_path_changed' || $row['state'] === 'local_file_exists' || $trash !== null
            ? $event : null;
        return $row;
    }

    private static function mergedUploadLocation(string $root, array $operation, string $suffix, array $identity): ?string
    {
        $detail = FileOperationStore::detail($root, $operation['id']);
        $plan = $detail['merge'];
        $progress = FileOperationStore::mergeProgress($root, $operation['id'], count($plan['rows']));
        foreach ($detail['snapshot']['entries'] as $index => $entry) {
            if ($index >= $progress['index']) {
                break;
            }
            $row = $plan['rows'][$index];
            if ($entry['path'] === $suffix && $entry['identity'] === $identity
                && in_array($row['action'], ['add', 'replace', 'keep'], true)) {
                return $row['alternate'] ?? $operation['target'] . ($row['target'] === '' ? '' : '/' . $row['target']);
            }
        }
        return null;
    }

    private static function historyRow(string $type, string $id, string $original, ?string $current, ?array $identity,
        ?string $operation = null): array
    {
        $status = 'unknown';
        if ($current !== null) {
            try {
                $entry = managerEntry($current, true);
                if ($entry === null) {
                    $status = 'local_file_missing';
                } elseif ($identity !== null) {
                    $matches = count($identity) === 5 ? FileManagerState::matches($entry, $identity)
                        : ProgressManager::publicationIdentity($entry) === $identity;
                    $status = !$matches ? 'identity_changed' : ($current === $original ? 'local_file_exists' : 'local_path_changed');
                }
            } catch (JobError $failure) {
                $status = 'unknown';
            }
        }
        return ['type' => $type, 'id' => $id, 'original' => $original, 'current' => $current,
            'state' => $status, 'operation' => $operation, 'public_http' => 'unverified'];
    }

    private static function undoAvailable(string $id): bool
    {
        try {
            foreach (MediaRename::undo($id) as $row) {
                try {
                    MediaFiles::confirm($row['source'], $row['identity']);
                    if (managerEntry($row['target'], true) === null) {
                        return true;
                    }
                } catch (JobError $failure) {
                    // A changed or occupied row cannot be replayed. Other rows may still qualify.
                }
            }
        } catch (JobError $failure) {
            return false;
        }
        return false;
    }

    public static function result(string $id, int $page = 1): array
    {
        $job = FileOperationQueue::status($id);
        $root = FileOperationStore::root();
        if (!in_array($job['type'], self::TYPES, true) || $root === null) {
            throw new JobError('media_job', 'نتیجهٔ کتابخانه پیدا نشد.', 404);
        }
        $task = FileOperationStore::mediaDetail($root, $id);
        $summary = $task['result'] ?? [];
        $summary['complete'] = $job['state'] === 'completed';
        if ($job['type'] === 'media-hash') {
            $summary['expected'] = ($task['expected'] ?? '') ?: null;
        }
        if (in_array($job['type'], ['media-storage', 'media-duplicates', 'media-export'], true)) {
            $summary['root_changed_since_scan'] = MediaInventory::changedRoots($task);
        }
        $rows = match ($job['type']) {
            'media-rename', 'media-undo' => array_map(static fn(array $row): array => [
                'source' => $row['source'], 'target' => $row['target'], 'reason' => $row['reason'] ?? null,
                'completed' => isset($row['published'])], $task['rows']),
            'media-hash' => self::checkedHashes($task['hashes'] ?? []),
            'media-duplicates' => self::duplicateResults($task),
            'media-history' => $task['history'] ?? [],
            'media-export' => self::links($task, true),
            default => [],
        };
        $page = max(1, min(200, $page));
        return ['job' => $job, 'summary' => $summary, 'rows' => array_slice($rows, ($page - 1) * 50, 50),
            'page' => $page, 'pages' => max(1, (int)ceil(count($rows) / 50)),
            'undo_available' => $job['type'] === 'media-rename'
                && in_array($job['state'], ['completed', 'partially_completed'], true) && self::undoAvailable($id)];
    }

    private static function checkedHashes(array $rows): array
    {
        return array_map(static function (array $row): array {
            if ($row['sha256'] !== null) {
                try {
                    MediaFiles::confirm($row['path'], $row['identity']);
                } catch (JobError $failure) {
                    $row['sha256'] = null;
                    $row['matches'] = null;
                    $row['reason'] = 'media_changed';
                }
            }
            unset($row['identity']);
            return $row;
        }, $rows);
    }

    private static function duplicateResults(array $task): array
    {
        $files = $task['files'] ?? [];
        $rows = [];
        foreach (['verified' => 'verified_duplicate', 'probable' => 'probable_duplicate', 'aliases' => 'hard_link_alias',
            'similar' => 'similar_name'] as $key => $type) {
            foreach ($task[$key] ?? [] as $group => $indices) {
                if (count($indices) < 2) {
                    continue;
                }
                $paths = [];
                foreach ($indices as $index) {
                    $file = $files[$index];
                    try {
                        MediaFiles::confirm($file['path'], $file['identity']);
                        $paths[] = $file['path'];
                    } catch (JobError $failure) {
                        // Changed files cannot retain a previous verification classification.
                    }
                }
                if ($key === 'verified' && count($paths) !== count($indices)) {
                    $rows[] = ['type' => 'identity_changed', 'paths' => $paths, 'bytes' => null,
                        'sha256' => null, 'potential_logical_bytes' => null];
                } elseif (count($paths) > 1) {
                    $size = $files[$indices[0]]['identity'][3];
                    $rows[] = ['type' => $type, 'paths' => $paths, 'bytes' => $size,
                        'sha256' => $key === 'verified' ? explode(':', $group, 2)[1] : null,
                        'potential_logical_bytes' => $key === 'verified' ? (count($paths) - 1) * $size : null];
                }
            }
        }
        $bySize = [];
        foreach ($files as $file) {
            $bySize[$file['identity'][3]][] = $file['path'];
        }
        foreach ($bySize as $size => $paths) {
            if (count($paths) > 1) {
                $rows[] = ['type' => 'same_size', 'paths' => $paths, 'bytes' => $size];
            }
        }
        return $rows;
    }

    private static function links(array $task, bool $live): array
    {
        $rows = [];
        foreach ($task['files'] ?? [] as $file) {
            $path = $file['path'];
            if ($live) {
                try {
                    MediaFiles::confirm($path, $file['identity']);
                } catch (JobError $failure) {
                    continue;
                }
            }
            $rows[] = ['name' => basename($path), 'path' => $path, 'bytes' => $file['identity'][3],
                'url' => build_file_url(getParentRelativePath($path), basename($path)), 'public_http' => 'unverified'];
        }
        return $rows;
    }

    public static function trashDuplicates(string $id, array $fields): array
    {
        $job = FileOperationQueue::status($id);
        $root = FileOperationStore::root();
        $hash = request_string($fields, 'sha256');
        $request = request_string($fields, 'request');
        if ($root === null || $job['type'] !== 'media-duplicates' || $job['state'] !== 'completed'
            || !UploadStore::sha($hash) || !preg_match('/\A[a-f0-9]{32}\z/D', $request)
            || ($fields['confirmed'] ?? null) !== true) {
            throw new JobError('media_trash', 'تأیید و نتیجهٔ معتبر فایل‌های تکراری لازم است.', 422);
        }
        $paths = MediaFiles::selection($fields['paths'] ?? null);
        $keep = request_string($fields, 'keep');
        $task = FileOperationStore::mediaDetail($root, $id);
        if (!empty($task['result']['partial']) || MediaInventory::changedRoots($task)) {
            throw MediaFiles::changed();
        }
        $known = [];
        foreach ($task['verified'] ?? [] as $group => $indices) {
            if (str_ends_with($group, ':' . $hash)) {
                foreach ($indices as $index) {
                    $file = $task['files'][$index];
                    $known[$file['path']] = $file['identity'];
                }
            }
        }
        if (!isset($known[$keep]) || in_array($keep, $paths, true)
            || array_diff($paths, array_keys($known)) !== []) {
            throw new JobError('media_trash', 'یک نسخهٔ تأییدشده برای نگه‌داری مشخص کنید.', 422);
        }
        MediaFiles::confirm($keep, $known[$keep]);
        $items = [];
        foreach ($paths as $path) {
            try {
                $accepted = FileOperationQueue::enqueue('trash', $path, null,
                    requestId: $request . ':' . substr(hash('sha256', $path), 0, 20), expectedSnapshot: $known[$path]);
                $items[] = ['path' => $path, 'job' => $accepted['id']];
            } catch (JobError $failure) {
                $items[] = ['path' => $path, 'reason' => $failure->reason];
            }
        }
        return ['rows' => $items];
    }

    public static function export(string $id, string $format): void
    {
        $job = FileOperationQueue::status($id);
        $root = FileOperationStore::root();
        if ($root === null || $job['state'] !== 'completed' || !in_array($job['type'], ['media-export', 'media-hash'], true)) {
            throw new JobError('media_export', 'گزارش آمادهٔ دریافت نیست.', 409);
        }
        $task = FileOperationStore::mediaDetail($root, $id);
        $types = ['txt' => 'text/plain', 'csv' => 'text/csv', 'json' => 'application/json', 'md' => 'text/markdown', 'html' => 'text/html'];
        if (!isset($types[$format])) {
            throw new JobError('media_export', 'قالب گزارش معتبر نیست.', 422);
        }
        $rows = $job['type'] === 'media-hash' ? self::checkedHashes($task['hashes'] ?? []) : self::links($task, true);
        header('Content-Type: ' . $types[$format] . '; charset=UTF-8');
        header('Content-Disposition: attachment; filename="hostfileforge-' . $id . '.' . $format . '"');
        header("Content-Security-Policy: sandbox; default-src 'none'");
        header('Cache-Control: no-store');
        if ($format === 'json') {
            echo json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        if ($format === 'html') {
            echo '<!doctype html><meta charset="utf-8"><title>HostFileForge</title><ul>';
        }
        $out = $format === 'csv' ? fopen('php://output', 'wb') : null;
        if (is_resource($out)) {
            fputcsv($out, ['path', 'bytes', 'url', 'sha256'], ',', '"', '');
        }
        foreach ($rows as $row) {
            $path = $row['path'];
            $value = $row['url'] ?? $row['sha256'] ?? '';
            if (is_resource($out)) {
                fputcsv($out, [self::csv($path), $row['bytes'] ?? '', self::csv($row['url'] ?? ''), $row['sha256'] ?? ''], ',', '"', '');
            } elseif ($format === 'html') {
                echo '<li>' . escape_html($path . '  ' . $value) . '</li>';
            } elseif ($format === 'md') {
                echo '- `' . $path . '` — `' . $value . "`\n";
            } else {
                echo $path . "\t" . $value . "\n";
            }
        }
        if (is_resource($out)) {
            fclose($out);
        }
        if ($format === 'html') {
            echo '</ul>';
        }
    }

    private static function csv(string $value): string
    {
        return preg_match('/\A\s*[=+@-]|\A[\t\r\n]/u', $value) ? "'" . $value : $value;
    }
}
