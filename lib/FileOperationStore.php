<?php
declare(strict_types=1);

/** Private queue records. Small headers double as durable path reservations. */
final class FileOperationStore
{
    public const ACTIVE_LIMIT = 32;
    public const HISTORY_LIMIT = 160;
    private const RETAINED_BATCH_TRASH_LIMIT = 1000;
    private const DETAIL_LIMIT = 8388608;
    private const HEADER_LIMIT = 16384;

    public static function root(bool $create = false): ?string
    {
        $root = rtrim(FILMBAZ['state_dir'], '/\\') . '/file-manager/durable';
        if (!$create && !self::exists($root)) {
            return null;
        }
        $root = FileManagerState::root() . '/durable';
        $parts = ['', '/jobs', '/staging', '/trash'];
        if ($create && !self::exists($root)) {
            // Only writers holding download-tree initialize this private layout.
            $initializing = $root . '-initializing';
            foreach ($parts as $part) {
                StorageInitializer::prepare($initializing . $part, 0700);
                self::inspectPrivateDirectory($initializing . $part);
                if ($part !== '' && (new FilesystemIterator($initializing . $part, FilesystemIterator::SKIP_DOTS))->valid()) {
                    throw self::error();
                }
            }
            if ((PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory($initializing))
                || self::exists($root) || !@rename($initializing, $root)
                || (PHP_OS_FAMILY !== 'Windows' && (!ProgressManager::syncDirectory(dirname($root))
                    || !ProgressManager::syncDirectory(dirname($root, 2))))) {
                throw self::error();
            }
        }
        foreach ($parts as $part) {
            self::inspectPrivateDirectory($root . $part);
        }
        return $root;
    }

    private static function inspectPrivateDirectory(string $path): void
    {
        StorageInitializer::inspectDirectory($path);
        $entry = FileManagerState::stat($path);
        if ($entry === null || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)) {
            throw self::error();
        }
    }

    public static function exists(string $path): bool
    {
        return FileManagerState::stat($path) !== null || is_link($path);
    }

    public static function id(string $id): string
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
            throw new JobError('fm_operation_id', 'شناسهٔ عملیات معتبر نیست.', 400);
        }
        return $id;
    }

    public static function headers(string $root): array
    {
        $headers = [];
        $examined = 0;
        foreach (new FilesystemIterator($root . '/jobs', FilesystemIterator::SKIP_DOTS) as $entry) {
            if (++$examined > 6 * self::HISTORY_LIMIT + 32) {
                throw self::error();
            }
            if (preg_match('/\A([a-f0-9]{32})\.job\z/D', $entry->getFilename(), $matches) === 1) {
                $header = self::header($root, $matches[1]);
                if ($header !== null) {
                    $headers[$matches[1]] = $header;
                }
            }
        }
        if (count($headers) > self::HISTORY_LIMIT) {
            throw self::error();
        }
        return $headers;
    }

    public static function existingHeaders(): array
    {
        $parent = StorageInitializer::privateApplicationPath(FILMBAZ, 'file-manager');
        $root = $parent . '/durable';
        if (!self::exists($root)) {
            return [];
        }
        foreach ([$parent, $root, $root . '/jobs'] as $directory) {
            self::inspectPrivateDirectory($directory);
        }
        return self::headers($root);
    }

    public static function header(string $root, string $id): ?array
    {
        $id = self::id($id);
        $header = self::read($root . '/jobs/' . $id . '.job', self::HEADER_LIMIT);
        if ($header === null && self::retainedPath($root, $id, 'job') !== null) {
            $header = self::read($root . '/batch-trash/' . $id . '.job', self::HEADER_LIMIT);
        }
        if ($header === null) {
            return null;
        }
        if (($header['version'] ?? null) !== 1 || ($header['id'] ?? null) !== $id
            || !in_array($header['type'] ?? null, [...['copy', 'move', 'trash', 'restore', 'purge', 'bulk'], ...MediaLibraryJobs::TYPES], true)
            || !in_array($header['state'] ?? null, ['queued', 'running', 'paused', 'retry_wait', 'recovery_required', 'awaiting_approval',
                'completed', 'partially_completed', 'failed', 'cancelled'], true)
            || !in_array($header['phase'] ?? null, ['prepare', 'inventory', 'transfer', 'ready', 'publishing',
                'published', 'removing_source', 'history', 'cleanup', 'purging', 'merge', 'scan_move', 'scan_copy', 'transfer_copy', 'validate_copy',
                'merge_scan', 'merge_plan', 'merge_approval', 'merge_validate', 'merge_cleanup', 'done'], true)
            || (isset($header['conflict_policy']) && (!in_array($header['conflict_policy'], DirectoryMergePlan::POLICIES, true)
                || !in_array($header['type'], ['copy', 'move'], true)))
            || (isset($header['batch_parent']) && (!is_string($header['batch_parent'])
                || self::id($header['batch_parent']) !== $header['batch_parent']
                || !in_array($header['type'], ['copy','move','trash'], true)))
            || ($header['type'] === 'bulk' && !in_array($header['batch_kind'] ?? null, ['copy','move','trash'], true))
            || !isset($header['created'], $header['updated'], $header['attempts'], $header['fingerprint'])
            || !array_key_exists('source', $header) || !array_key_exists('destination', $header)
            || !array_key_exists('trash_id', $header)) {
            throw self::error();
        }
        foreach (['source', 'destination'] as $key) {
            $value = $header[$key];
            if ($value !== null && (!is_string($value) || FileManagerState::relative($value) === '')) {
                throw self::error();
            }
        }
        $hasSource = in_array($header['type'], ['copy', 'move', 'trash'], true);
        $hasDestination = in_array($header['type'], ['copy', 'move', 'restore'], true);
        if ($hasSource !== is_string($header['source']) || $hasDestination !== is_string($header['destination'])
            || (in_array($header['type'], ['restore', 'purge'], true)
                ? (!is_string($header['trash_id']) || self::id($header['trash_id']) !== $header['trash_id'])
                : $header['trash_id'] !== null)) {
            throw self::error();
        }
        if (in_array($header['type'], MediaLibraryJobs::TYPES, true)) {
            if (!is_array($header['paths'] ?? null) || !array_is_list($header['paths']) || count($header['paths']) > 200) {
                throw self::error();
            }
            foreach ($header['paths'] as $path) {
                if (!is_string($path) || FileManagerState::relative($path) === '') {
                    throw self::error();
                }
            }
        } elseif (isset($header['paths']) && (!isset($header['conflict_policy']) || !is_array($header['paths']) || !array_is_list($header['paths'])
            || count($header['paths']) !== 3 || $header['paths'][0] !== $header['source']
            || $header['paths'][1] !== $header['destination'] || !is_string($header['paths'][2])
            || FileManagerState::relative($header['paths'][2]) === '')) {
            throw self::error();
        }
        if (!is_int($header['created']) || !is_int($header['updated']) || !is_int($header['attempts'])
            || !is_bool($header['directory'] ?? null) || !is_string($header['fingerprint'])
            || (isset($header['finished']) && !is_int($header['finished']))
            || ($header['type'] === 'trash' && $header['state'] === 'completed'
                && (!isset($header['finished']) || !self::identityList($header['published_identity'] ?? null, 5)))) {
            throw self::error();
        }
        return $header;
    }

    public static function detail(string $root, string $id): array
    {
        $id = self::id($id);
        $detail = self::read($root . '/jobs/' . $id . '.data', self::DETAIL_LIMIT);
        if ($detail === null && self::retainedPath($root, $id, 'data') !== null) {
            $detail = self::read($root . '/batch-trash/' . $id . '.data', self::DETAIL_LIMIT);
        }
        if (($detail['version'] ?? null) !== 1 || ($detail['id'] ?? null) !== $id
            || !self::identityList($detail['initial_identity'] ?? null, 5) || !is_int($detail['initial_ctime'] ?? null)
            || !is_bool($detail['copy_payload'] ?? null) || !is_bool($detail['alternate_stage'] ?? null)
            || (isset($detail['stream_move']) && ($detail['stream_move'] !== true || $detail['copy_payload']
                || !self::identityList($detail['source_parent'] ?? null, 5)
                || !self::identityList($detail['target_parent'] ?? null, 5)
                || (isset($detail['move_inventory']) && !is_array($detail['move_inventory']))
                || (isset($detail['move_validation']) && !is_array($detail['move_validation']))))
            || (isset($detail['stream_copy']) && ($detail['stream_copy'] !== true || !$detail['copy_payload']
                || !self::identityList($detail['source_parent'] ?? null, 5)
                || !self::identityList($detail['target_parent'] ?? null, 5)
                || (isset($detail['copy_stream']) && !is_array($detail['copy_stream']))))
            || (isset($detail['stream_merge']) && (!is_array($detail['stream_merge'])
                || ($detail['stream_merge']['version'] ?? null) !== 1
                || !is_string($detail['stream_merge']['owner'] ?? null)
                || !self::identityList($detail['stream_merge']['parent'] ?? null, 5)
                || !self::identityList($detail['stream_merge']['source_parent'] ?? null, 5)
                || !is_array($detail['stream_merge']['target'] ?? null)))
            || (isset($detail['batch_target']) && !self::identityList($detail['batch_target'], 5))
            || !is_int($detail['target_device'] ?? null) || !is_array($detail['history'] ?? null)
            || (isset($detail['directory_mode']) && !in_array($detail['directory_mode'], ['standard', 'strict'], true))
            || !array_is_list($detail['history']) || count($detail['history']) > 120
            || ($detail['copy_payload'] && !self::identityList($detail['stage_base_identity'] ?? null, 5))
            || (isset($detail['publication_identity']) && !self::identityList($detail['publication_identity'], 5))
            || (isset($detail['snapshot']) && !is_array($detail['snapshot']))) {
            throw self::error();
        }
        foreach ($detail['history'] as $reference) {
            if (!is_array($reference) || !is_string($reference['uid'] ?? null) || !valid_uid($reference['uid'])
                || !is_string($reference['path'] ?? null) || FileManagerState::relative($reference['path']) === ''
                || !array_key_exists('instance', $reference) || ($reference['instance'] !== null && !is_string($reference['instance']))
                || !self::identityList($reference['identity'] ?? null, 4)) {
                throw self::error();
            }
        }
        if (isset($detail['merge'])) {
            $merge = $detail['merge'];
            if (!is_array($merge) || !is_array($detail['snapshot'] ?? null)
                || !is_array($merge['rows'] ?? null) || !array_is_list($merge['rows'])
                || !self::identityList($merge['root_parent'] ?? null, 5)) {
                throw self::error();
            }
            FileOperationPayload::validateSnapshot($detail['snapshot']);
            if (count($merge['rows']) !== count($detail['snapshot']['entries'])) {
                throw self::error();
            }
            foreach ($merge['rows'] as $index => $row) {
                if (!is_array($row) || !is_string($row['target'] ?? null)
                    || FileManagerState::relative($row['target']) !== $row['target']
                    || !in_array($row['action'] ?? null, ['merge', 'mkdir', 'add', 'skip', 'keep', 'replace', 'conflict'], true)
                    || !array_key_exists('parent', $row)
                    || ($index === 0 ? $row['parent'] !== null
                        : (!is_int($row['parent']) || $row['parent'] < 0 || $row['parent'] >= $index))
                    || (isset($row['alternate']) && ($index !== 0 || $row['action'] !== 'keep' || !is_string($row['alternate'])
                        || FileManagerState::relative($row['alternate']) === ''))
                    || (isset($row['prior']) && (!is_array($row['prior'])
                        || !self::identityList($row['prior']['identity'] ?? null, 5)
                        || !is_int($row['prior']['ctime'] ?? null) || !is_int($row['prior']['nlink'] ?? null)))) {
                    throw self::error();
                }
            }
        }
        return $detail;
    }

    private static function identityList(mixed $identity, int $length): bool
    {
        return is_array($identity) && array_is_list($identity) && count($identity) === $length
            && count(array_filter($identity, 'is_int')) === $length;
    }

    public static function saveHeader(string $root, array $header): void
    {
        $id = self::id($header['id']);
        $path = isset($header['batch_parent']) && $header['type'] === 'trash'
            ? self::retainedPath($root, $id, 'job') : null;
        self::write($path ?? $root . '/jobs/' . $id . '.job', $header, self::HEADER_LIMIT);
    }

    public static function saveDetail(string $root, array $detail): void
    {
        self::write($root . '/jobs/' . self::id($detail['id']) . '.data', $detail, self::DETAIL_LIMIT);
    }

    public static function mergeProgress(string $root, string $id, int $count): array
    {
        $progress = self::read($root . '/jobs/' . self::id($id) . '.merge', self::DETAIL_LIMIT);
        if ($progress === null) {
            return ['index' => 0, 'parents' => [], 'committed' => []];
        }
        if (($progress['version'] ?? null) !== 1 || ($progress['id'] ?? null) !== $id
            || !is_int($progress['index'] ?? null) || $progress['index'] < 0 || $progress['index'] > $count
            || !is_array($progress['parents'] ?? null) || !is_array($progress['committed'] ?? null)
            || (isset($progress['intent']) && (!self::identityList($progress['intent']['identity'] ?? null, 5)
                || !in_array($progress['intent']['phase'] ?? null, ['publish', 'verify_prior', 'detach'], true)))) {
            throw self::error();
        }
        return $progress;
    }

    public static function saveMergeProgress(string $root, string $id, array $progress): void
    {
        self::write($root . '/jobs/' . self::id($id) . '.merge', ['version' => 1, 'id' => $id] + $progress, self::DETAIL_LIMIT);
    }

    public static function mediaDetail(string $root, string $id): array
    {
        $detail = self::read($root . '/jobs/' . self::id($id) . '.data', self::DETAIL_LIMIT);
        if (($detail['version'] ?? null) !== 1 || ($detail['id'] ?? null) !== $id || !is_array($detail['task'] ?? null)) {
            throw self::error();
        }
        return $detail['task'];
    }

    public static function saveMedia(string $root, string $id, array $task): void
    {
        self::saveDetail($root, ['version' => 1, 'id' => $id, 'task' => $task]);
    }

    public static function prune(string $root, string $id): void
    {
        self::id($id);
        // A terminal header survives a crash after detail removal and can be pruned again.
        foreach (['command.next', 'command', 'merge.next', 'merge', 'data.next', 'data', 'job.next', 'job'] as $suffix) {
            $path = $root . '/jobs/' . $id . '.' . $suffix;
            if (self::file($path) !== null && !@unlink($path)) {
                throw self::error();
            }
        }
        ProgressManager::syncDirectory($root . '/jobs');
    }

    public static function copyPage(string $root, string $id, string $kind, int $index, ?array $records = null): ?array
    {
        $path = self::copyPagePath($root, $id, $kind, $index, $records !== null);
        if ($path === null) {
            return null;
        }
        if ($records !== null) {
            self::write($path, ['version'=>1,'id'=>$id,'index'=>$index,'kind'=>$kind,'rows'=>$records], 1048576);
            return $records;
        }
        $page = self::read($path, 1048576);
        if (($page['version'] ?? null) !== 1 || ($page['id'] ?? null) !== $id || ($page['index'] ?? null) !== $index
            || ($page['kind'] ?? null) !== $kind || !is_array($page['rows'] ?? null) || !array_is_list($page['rows'])) {
            throw self::error();
        }
        return $page['rows'];
    }

    public static function copyPageSize(string $root, string $id, string $kind, int $index): int
    {
        $path = self::copyPagePath($root, $id, $kind, $index, false);
        $stat = $path === null ? null : self::file($path);
        if ($stat === null) {
            throw self::error();
        }
        return $stat['size'];
    }

    public static function deleteCopyPage(string $root, string $id, string $kind, int $index): void
    {
        $path = self::copyPagePath($root, $id, $kind, $index, false);
        if ($path === null) {
            return;
        }
        foreach ([$path . '.next', $path] as $entry) {
            if (self::file($entry) !== null && !@unlink($entry)) {
                throw self::error();
            }
        }
        if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname($path))) {
            throw self::error();
        }
    }

    public static function finishCopyPages(string $root, string $id): void
    {
        $directory = $root . '/copy-pages/' . self::id($id);
        if (!self::exists($directory)) {
            return;
        }
        self::inspectPrivateDirectory(dirname($directory));
        self::inspectPrivateDirectory($directory);
        if (!@rmdir($directory) || (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname($directory)))) {
            throw self::error();
        }
    }

    private static function copyPagePath(string $root, string $id, string $kind, int $index, bool $create): ?string
    {
        $directory = $root . '/copy-pages/' . self::id($id);
        if (!in_array($kind, ['inventory','receipts','merge-inventory','merge-plan'], true) || $index < 0 || $index > 200000) {
            throw self::error();
        }
        foreach ([dirname($directory), $directory] as $parent) {
            if (!self::exists($parent)) {
                if (!$create) {
                    return null;
                }
                StorageInitializer::prepare($parent, 0700);
                if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname($parent))) {
                    throw self::error();
                }
            }
            self::inspectPrivateDirectory($parent);
        }
        return $directory . '/' . $kind . '-' . $index . '.json';
    }

    private static function retainedPath(string $root, string $id, string $suffix): ?string
    {
        $path = $root . '/batch-trash/' . self::id($id) . '.' . $suffix;
        if (!self::exists(dirname($path))) {
            return null;
        }
        self::inspectPrivateDirectory(dirname($path));
        return self::file($path) === null ? null : $path;
    }

    /** Retained Trash is outside the runnable queue and remains addressable by its original ID. */
    public static function batchTrash(string $root): array
    {
        $directory = $root . '/batch-trash';
        if (!self::exists($directory)) {
            return [];
        }
        self::inspectPrivateDirectory($directory);
        $trash = [];
        $examined = 0;
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (++$examined > 3 * self::RETAINED_BATCH_TRASH_LIMIT + 32) {
                throw self::error();
            }
            if (preg_match('/\A([a-f0-9]{32})\.job\z/D', $entry->getFilename(), $matches) === 1) {
                $header = self::read($entry->getPathname(), self::HEADER_LIMIT);
                if ($header === null) {
                    continue;
                }
                if (($header['type'] ?? null) !== 'trash' || ($header['state'] ?? null) !== 'completed'
                    || !isset($header['batch_parent']) || ($header['id'] ?? null) !== $matches[1]) {
                    throw self::error();
                }
                $trash[$matches[1]] = $header;
            }
        }
        return $trash;
    }

    public static function requireBatchTrashRoom(string $root, int $outstanding): void
    {
        $directory = $root . '/batch-trash';
        if (!self::exists($directory)) {
            return;
        }
        self::inspectPrivateDirectory($directory);
        $count = $examined = 0;
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (++$examined > 3 * self::RETAINED_BATCH_TRASH_LIMIT + 32) {
                throw self::error();
            }
            if (preg_match('/\A[a-f0-9]{32}\.job\z/D', $entry->getFilename()) === 1) {
                $count++;
            }
        }
        if ($count + $outstanding < self::RETAINED_BATCH_TRASH_LIMIT) {
            return;
        }
        foreach (self::batchTrash($root) as $id => $header) {
            $consumer = isset($header['consumed_by']) ? self::header($root, $header['consumed_by']) : null;
            if (isset($header['consumed_by']) && ($consumer === null || FileOperationQueue::terminal($consumer))) {
                foreach (['job.next','data','job'] as $suffix) {
                    $path = self::retainedPath($root, $id, $suffix);
                    if ($path !== null && !@unlink($path)) {
                        throw self::error();
                    }
                }
                return;
            }
        }
        throw new JobError('fm_batch_trash_full', t('fm.batchTrashFull'), 429);
    }

    public static function retainBatchTrash(string $root, string $id): void
    {
        $id = self::id($id);
        $directory = $root . '/batch-trash';
        StorageInitializer::prepare($directory, 0700);
        self::inspectPrivateDirectory($directory);
        // Detail moves first. Readers may resolve it from either location until the header moves.
        foreach (['data','job'] as $suffix) {
            $source = $root . '/jobs/' . $id . '.' . $suffix;
            $target = $directory . '/' . $id . '.' . $suffix;
            $existing = self::file($target);
            if ($existing === null) {
                if (self::file($source) === null || !@rename($source, $target)
                    || (PHP_OS_FAMILY !== 'Windows'
                        && (!ProgressManager::syncDirectory($directory) || !ProgressManager::syncDirectory(dirname($source))))) {
                    throw self::error();
                }
            } elseif (self::file($source) !== null) {
                throw self::error();
            }
        }
    }

    public static function retention(string $root, ?int $days = null): int
    {
        $path = $root . '/retention.json';
        if ($days !== null) {
            self::write($path, ['version' => 1, 'days' => $days], self::HEADER_LIMIT);
            return $days;
        }
        $settings = self::read($path, self::HEADER_LIMIT);
        if ($settings === null) {
            return 0;
        }
        if (($settings['version'] ?? null) !== 1 || !is_int($settings['days'] ?? null)
            || $settings['days'] < 0 || $settings['days'] > 365) {
            throw self::error();
        }
        return $settings['days'];
    }

    public static function staging(string $root, bool $alternate = false, bool $create = false): ?string
    {
        if (!$alternate) {
            return $root . '/staging';
        }
        $profile = FILMBAZ;
        $profile['state_dir'] = $profile['file_operation_staging_dir'] ?? null;
        if ($profile['state_dir'] === null) {
            return null;
        }
        $directory = StorageInitializer::privateApplicationPath($profile, 'file-manager') . '/durable-stage';
        if ($create) {
            StorageInitializer::prepare($directory, 0700);
        }
        StorageInitializer::inspectDirectory($directory);
        $entry = FileManagerState::stat($directory);
        if ($entry === null || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)) {
            throw self::error();
        }
        return $directory;
    }

    public static function commandRequest(string $root, string $id, string|false|null $write = null): ?string
    {
        $path = $root . '/jobs/' . self::id($id) . '.command';
        $value = self::read($path, self::HEADER_LIMIT);
        if ($value !== null && (($value['id'] ?? null) !== $id || ($value['version'] ?? null) !== 1
            || !in_array($value['command'] ?? null, ['pause', 'cancel'], true))) {
            throw self::error();
        }
        $current = $value['command'] ?? null;
        if (is_string($write) && $current !== 'cancel') {
            self::write($path, ['version' => 1, 'id' => $id, 'command' => $write], self::HEADER_LIMIT);
            return $write;
        }
        if ($current !== null && $write === false && !@unlink($path)) {
            throw self::error();
        }
        return $current;
    }

    private static function file(string $path): ?array
    {
        $entry = FileManagerState::stat($path);
        if (is_link($path) || ($entry !== null && (($entry['mode'] & 0170000) !== 0100000
            || $entry['ino'] === 0 || $entry['nlink'] !== 1
            || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)))) {
            throw self::error();
        }
        return $entry;
    }

    private static function read(string $path, int $limit): ?array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $entry = self::file($path);
            if ($entry === null) {
                return null;
            }
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }
            try {
                $opened = fstat($handle);
                if ($opened === false || $opened['nlink'] !== 1
                    || !FileManagerState::matches($opened, FileManagerState::identity($entry))) {
                    continue;
                }
                if ($opened['size'] > $limit) {
                    throw self::error();
                }
                $bytes = stream_get_contents($handle, $limit + 1);
            } finally {
                fclose($handle);
            }
            try {
                $value = is_string($bytes) && strlen($bytes) <= $limit
                    ? json_decode($bytes, true, 32, JSON_THROW_ON_ERROR) : null;
                if (is_array($value)) {
                    return $value;
                }
            } catch (JsonException $error) {
                throw self::error();
            }
            break;
        }
        throw self::error();
    }

    private static function write(string $path, array $value, int $limit): void
    {
        self::file($path);
        $bytes = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($bytes) > $limit) {
            throw new JobError('fm_manifest_limit', 'رکورد عملیات از سقف مجاز بزرگ‌تر است.', 422);
        }
        $next = $path . '.next';
        // The deterministic temporary name belongs to the same locked record.
        if (self::file($next) !== null && !@unlink($next)) {
            throw self::error();
        }
        ProgressManager::atomicWrite($path, $bytes, temporaryName: basename($next), requireDirectorySync: PHP_OS_FAMILY !== 'Windows');
    }

    public static function error(): JobError
    {
        return new JobError('fm_queue_storage', 'رکورد خصوصی صف قابل تأیید نیست. بررسی مدیر لازم است.', 503);
    }
}
