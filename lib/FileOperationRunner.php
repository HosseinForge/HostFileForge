<?php
declare(strict_types=1);

/** Recovery state machine. Only publication and small metadata transactions take the tree lock. */
final class FileOperationRunner
{
    private array $job;
    private array $detail;
    private string $source;
    private ?string $target;
    private string $stage;
    private ?DirectoryPublication $directoryPublisher = null;
    private int|float $sliceStarted;
    private const RETRYABLE = ['fo_space', 'fo_quota', 'fo_write', 'fm_sync', 'fm_source_remove', 'fm_publish_io',
        'storage', 'metadata'];

    public function __construct(private string $root, private float $deadline, private ?Closure $fault = null)
    {
    }

    public function run(array $header): array
    {
        $this->sliceStarted = hrtime(true);
        $this->job = $header;
        $this->detail = [];
        try {
            $this->detail = FileOperationStore::detail($this->root, $header['id']);
        } catch (JobError $failure) {
            $this->job['state'] = 'recovery_required';
            $this->job['reason'] = $failure->reason;
            FileOperationQueue::remember($this->job, 'attempt_failed');
            $this->save();
            FileOperationQueue::audit($this->job, 'attempt_failed');
            return $this->job;
        }
        $this->source = $header['source'] === null ? $this->root . '/trash/' . $header['trash_id']
            : fullPathFromRelative($header['source']);
        $this->target = match ($header['type']) {
            'trash' => $this->root . '/trash/' . $header['id'],
            'purge' => null,
            default => fullPathFromRelative($header['destination']),
        };
        $this->stage = $this->root . '/staging/' . $header['id'];
        $this->job['started'] ??= time();
        $this->job['heartbeat'] = time();
        $this->job['slices'] = ($header['slices'] ?? 0) + 1;
        if ($header['attempts'] === 0 || in_array($header['state'], ['running', 'retry_wait'], true)
            || ($header['new_attempt'] ?? false)) {
            $this->job['attempts']++;
            if ($header['state'] === 'running') {
                FileOperationQueue::remember($this->job, 'recovered_lease');
            }
        }
        unset($this->job['new_attempt'], $this->job['retry_at']);
        $this->job['state'] = 'running';
        $this->save();
        try {
            if ($this->detail['copy_payload'] || ($this->detail['stream_merge']['needs_stage'] ?? false)) {
                $stageBase = FileOperationStore::staging($this->root, $this->detail['alternate_stage']);
                if ($stageBase === null || !FileManagerState::matches(self::named($stageBase), $this->detail['stage_base_identity'])) {
                    throw self::conflict('fm_stage_volume', 'هویت پوشهٔ موقت خصوصی با رکورد عملیات مطابقت ندارد.');
                }
                $this->stage = $stageBase . '/' . $this->job['id'];
            }
            // A slice either makes durable progress or yields. No background transfer runs under a tree lock.
            if (isset($this->detail['stream_merge']) && !isset($header['approved_merge'])
                && in_array($header['phase'], ['merge_scan','merge_plan','merge_approval'], true)
                && ($header['preview_expires'] ?? $header['created'] + DirectoryMergeWorkflow::PREPARE_TTL) <= time()) {
                $this->job['cancel_requested'] = true;
                $this->job['merge_expired'] = true;
                $this->save();
            }
            if ($this->job['cancel_requested'] ?? false) {
                if ($this->job['phase'] === 'merge') {
                    $this->merge()->step(true);
                } elseif (isset($this->detail['stream_merge'])) {
                    if ($this->job['phase'] !== 'merge_cleanup') {
                        $this->job['merge_cleanup_result'] = 'cancelled';
                        $this->phase('merge_cleanup');
                    }
                    $this->mergeCleanup();
                } else {
                    $this->cancel();
                }
            } else {
                $this->advance();
            }
            $this->applyControl();
            if ($this->job['state'] === 'running') {
                $this->job['state'] = 'queued';
                $this->job['reason'] = null;
                $this->job['failure_count'] = 0;
            }
        } catch (JobError $failure) {
            // Reload the durable facts after any failed write. A mutable local array can describe an uncommitted phase.
            $saved = FileOperationStore::header($this->root, $this->job['id']);
            if ($saved === null) {
                throw FileOperationStore::error();
            }
            $this->job = $saved;
            if ($failure->reason === 'busy' || $failure->reason === 'fm_slice') {
                $this->job['state'] = 'queued';
            } else {
                $retries = ($this->job['failure_count'] ?? 0) + 1;
                $this->job['failure_count'] = $retries;
                $this->job['reason'] = $failure->reason;
                $retry = in_array($failure->reason, self::RETRYABLE, true) && $retries < 4;
                $this->job['state'] = $retry ? 'retry_wait' : 'recovery_required';
                if ($retry) {
                    $this->job['retry_at'] = time() + 2 ** $retries;
                }
                $item = $this->job['current_file'] ?? $this->job['source'] ?? $this->job['trash_source'] ?? '';
                $this->job['failed_items'] = [['path' => $item, 'reason' => $failure->reason]];
                FileOperationQueue::remember($this->job, 'attempt_failed');
                FileOperationQueue::audit($this->job, 'attempt_failed');
            }
        }
        $this->save();
        if (FileOperationQueue::terminal($this->job)) {
            FileOperationQueue::audit($this->job, 'finished');
        }
        return $this->job;
    }

    private function advance(): void
    {
        $merge = null;
        while (microtime(true) < $this->deadline && $this->job['state'] === 'running') {
            if ($this->applyControl()) {
                return;
            }
            switch ($this->job['phase']) {
                case 'scan_move':
                    if (!isset($this->detail['move_inventory'])) {
                        $this->prepareDirectoryPublisher();
                    }
                    if (!$this->scanMove(false)) {
                        return;
                    }
                    break;
                case 'scan_copy':
                    $this->prepareDirectoryPublisher();
                    $this->assertStreamRoot();
                    $started = hrtime(true);
                    $complete = $this->copyStream()->inventory($this->detail['initial_identity'], $this->detail['initial_ctime'],
                        $this->job['source'], $this->job['destination']);
                    $this->timing('inventory_ms', $started);
                    $scan = $this->detail['copy_stream']['inventory'];
                    $this->job['inventory_entries'] = $scan['entries'];
                    if (!$complete) {
                        return;
                    }
                    $this->job['total_entries'] = $scan['entries'];
                    $this->job['total_files'] = $scan['files'];
                    $this->job['total_bytes'] = $scan['bytes'];
                    $this->phase('transfer_copy');
                    break;
                case 'transfer_copy':
                    $this->prepareDirectoryPublisher();
                    $this->assertStreamRoot();
                    if (!$this->copyStream()->transfer($this->detail)) {
                        return;
                    }
                    $this->phase('validate_copy');
                    break;
                case 'validate_copy':
                    $started = hrtime(true);
                    $complete = $this->copyStream()->verifyStage();
                    $this->timing('validation_ms', $started);
                    if (!$complete) {
                        return;
                    }
                    $this->phase('ready');
                    break;
                case 'merge_scan':
                    $this->confirmMergeRoots();
                    $started = hrtime(true);
                    $complete = $this->mergeWorkflow()->inventory([
                        'identity'=>$this->detail['initial_identity'], 'ctime'=>$this->detail['initial_ctime'], 'nlink'=>managerEntry($this->job['source'])['nlink'],
                    ]);
                    $this->timing('inventory_ms', $started);
                    $this->job['inventory_entries'] = $this->detail['stream_merge']['scan']['entries'];
                    if (!$complete) {
                        return;
                    }
                    $this->phase('merge_plan');
                    break;
                case 'merge_plan':
                    $this->confirmMergeRoots();
                    $started = hrtime(true);
                    $complete = $this->mergeWorkflow()->plan();
                    $this->timing('merge_plan_ms', $started);
                    if (!$complete) {
                        return;
                    }
                    $seal = $this->detail['stream_merge']['seal'];
                    $this->job['preview_expires'] = $seal['expires'];
                    $this->job['total_entries'] = $seal['entries'];
                    $this->job['total_files'] = $seal['summary']['files'];
                    $this->job['total_bytes'] = $seal['summary']['copy_bytes'] + $seal['summary']['metadata_bytes'];
                    if ($this->applyControl('merge_approval')) {
                        return;
                    }
                    break;
                case 'merge_approval':
                    $this->job['state'] = 'awaiting_approval';
                    return;
                case 'merge_validate':
                    $this->confirmMergeRoots();
                    $started = hrtime(true);
                    $complete = $this->mergeWorkflow()->validate();
                    $this->timing('validation_ms', $started);
                    if (!$complete) {
                        return;
                    }
                    $this->phase('merge');
                    break;
                case 'merge':
                    $merge ??= $this->merge();
                    if (!$merge->step()) {
                        return;
                    }
                    break;
                case 'merge_cleanup':
                    $this->mergeCleanup();
                    return;
                case 'prepare':
                case 'inventory':
                    $this->prepareDirectoryPublisher();
                    $this->inventory();
                    break;
                case 'transfer':
                    $this->prepareDirectoryPublisher();
                    if (!FileOperationPayload::step($this->detail, $this->source, $this->stage, $this->deadline,
                        $this->commitPayload(...), $this->fault)) {
                        return;
                    }
                    $this->phase('ready');
                    break;
                case 'ready':
                case 'publishing':
                    if (!$this->publish()) {
                        return;
                    }
                    break;
                case 'published':
                case 'removing_source':
                    $this->detachSource();
                    break;
                case 'history':
                    $this->history();
                    break;
                case 'cleanup':
                    $this->cleanup();
                    break;
                case 'purging':
                    $this->purge();
                    break;
                default:
                    throw FileOperationStore::error();
            }
        }
    }

    private function copyStream(): DirectoryCopyOperation
    {
        if (!($this->detail['stream_copy'] ?? false) || $this->job['type'] !== 'copy' || !$this->job['directory']) {
            throw FileOperationStore::error();
        }
        return new DirectoryCopyOperation($this->root, $this->job['id'], $this->source, $this->stage, $this->deadline,
            $this->detail, $this->saveDetail(...), function (string $point, ?array $state = null): void {
                $this->fault?->__invoke($point, $state ?? $this->job);
            });
    }

    private function mergeWorkflow(): DirectoryMergeWorkflow
    {
        if (!isset($this->detail['stream_merge']) || !($this->job['large_merge'] ?? false)) {
            throw FileOperationStore::error();
        }
        return new DirectoryMergeWorkflow($this->root, $this->job, $this->detail, $this->deadline, $this->saveDetail(...), $this->point(...));
    }

    private function confirmMergeRoots(): void
    {
        $state = $this->detail['stream_merge'] ?? throw FileOperationStore::error();
        if (!FileManagerState::matches(managerEntry(getParentRelativePath($this->job['source'])), $state['source_parent'])
            || !FileManagerState::matches(managerEntry(getParentRelativePath($this->job['destination'])), $state['parent'])
            || DirectoryMergePlan::stamp(managerEntry($this->job['destination'])) !== $state['target']) {
            throw DirectoryMergeWorkflow::stale();
        }
    }

    private function mergeCleanup(): void
    {
        $state = $this->detail['stream_merge'];
        $result = $this->job['merge_cleanup_result'] ?? FileOperationStore::mergeProgress(
            $this->root, $this->job['id'], $state['seal']['entries'] ?? 0)['result'] ?? null;
        if (!in_array($result, ['completed','partially_completed','cancelled'], true)
            || FileOperationStore::exists($this->stage) || FileOperationStore::exists($this->stage . '.merge-prior')) {
            throw FileOperationStore::error();
        }
        if (!$this->mergeWorkflow()->discard()) {
            return;
        }
        $this->job['state'] = $result;
        $this->job['finished'] = time();
        if ($this->job['merge_expired'] ?? false) {
            $this->job['reason'] = 'fm_merge_expired';
        }
        $this->phase('done');
    }

    private function merge(): DirectoryMergeExecution
    {
        $detail = $this->detail;
        $manifest = null;
        if (isset($detail['stream_merge'])) {
            $seal = DirectoryMergeWorkflow::seal($this->job, $detail['stream_merge'], true);
            $manifest = new DirectoryMergeManifest($this->root, $this->job['id'], $seal);
            $detail['merge'] = ['root_parent'=>$seal['parent']];
        } elseif (!isset($detail['merge'], $this->job['conflict_policy'])) {
            throw FileOperationStore::error();
        }
        $count = $manifest === null ? count($detail['merge']['rows']) : $manifest->count();
        $progress = FileOperationStore::mergeProgress($this->root, $this->job['id'], $count);
        return new DirectoryMergeExecution($this->job, $detail, $progress, $this->stage, $this->deadline,
            function (array $state) use ($manifest): void {
                $started = hrtime(true);
                FileOperationStore::saveMergeProgress($this->root, $this->job['id'], $state);
                $this->timing('journal_ms', $started);
                if ($manifest === null || $this->job['phase'] !== 'merge') {
                    $this->save();
                }
            }, $this->tree(...), $this->point(...), function (string $source, string $target): void {
                $path = $this->job['source'] . ($source === '' ? '' : '/' . $source);
                foreach ($this->detail['history'] as $reference) {
                    if ($reference['path'] === $path) {
                        $this->updateHistory(new ProgressManager(), $reference, $target);
                    }
                }
            }, $manifest);
    }

    private function prepareDirectoryPublisher(): void
    {
        if ($this->job['directory'] && $this->target !== null) {
            $this->directoryPublisher ??= new DirectoryPublication($this->detail['directory_mode'] ?? 'strict');
            $this->directoryPublisher->requireTarget($this->target);
        }
    }

    private function inventory(): void
    {
        if ($this->job['phase'] === 'prepare') {
            $this->phase('inventory');
        }
        $entry = $this->namedSource();
        if (!FileManagerState::matches($entry, $this->detail['initial_identity'])
            || $entry['ctime'] !== $this->detail['initial_ctime']) {
            throw self::conflict('fm_source_changed', 'هویت مبدأ پس از پذیرش عملیات تغییر کرده است.');
        }
        $snapshot = $this->detail['snapshot'] ?? null;
        $started = hrtime(true);
        if ($snapshot === null) {
            $snapshot = FileOperationPayload::snapshot($this->source, $this->job['source'] !== null);
            $this->timing('inventory_ms', $started);
        } else {
            FileOperationPayload::assertSource($snapshot, $this->source);
            $this->timing('validation_ms', $started);
        }
        $root = $snapshot['entries'][0];
        if ($root['identity'] !== $this->detail['initial_identity'] || $root['ctime'] !== $this->detail['initial_ctime']) {
            throw self::conflict('fm_source_changed', 'مبدأ در زمان تهیهٔ فهرست تغییر کرد.');
        }
        if ($this->job['trash_id'] !== null && $this->job['directory']) {
            $original = FileOperationStore::detail($this->root, $this->job['trash_id'])['snapshot']['entries'] ?? null;
            if (!is_array($original) || count($original) !== count($snapshot['entries'])) {
                throw self::conflict('fm_trash_identity', 'فهرست اعضای سطل زباله تغییر کرده است.');
            }
            foreach ($snapshot['entries'] as $index => $item) {
                if ($item['path'] !== $original[$index]['path'] || $item['identity'] !== $original[$index]['identity']
                    || ($index !== 0 && $item['ctime'] !== $original[$index]['ctime'])) {
                    throw self::conflict('fm_trash_identity', 'عضو ناشناخته یا تغییریافته در سطل زباله وجود دارد.');
                }
            }
        }
        $this->detail['snapshot'] = $snapshot;
        $this->saveDetail();
        $this->job['total_bytes'] = $snapshot['bytes'];
        $this->job['total_files'] = $snapshot['files'];
        if ($this->job['type'] === 'purge' && ($this->job['auto_purge'] ?? false)) {
            $this->tree(function (): void {
                $days = FileOperationStore::retention($this->root);
                $trash = FileOperationStore::header($this->root, $this->job['trash_id']);
                if ($trash === null) {
                    throw FileOperationStore::error();
                }
                if ($days === 0 || $trash['finished'] > time() - $days * 86400) {
                    $this->job['reason'] = 'fm_retention_revised';
                    $this->job['state'] = 'cancelled';
                    $this->job['finished'] = time();
                    $this->phase('done');
                } else {
                    $this->applyControl('purging');
                }
            });
            return;
        }
        if ($this->job['type'] === 'purge') {
            $this->applyControl('purging');
        } else {
            $this->phase($this->detail['copy_payload'] ? 'transfer' : 'ready');
        }
    }

    private function scanMove(bool $validation): bool
    {
        if (($this->detail['stream_move'] ?? false) !== true || $this->job['type'] !== 'move'
            || !$this->job['directory'] || $this->detail['copy_payload']) {
            throw FileOperationStore::error();
        }
        $key = $validation ? 'move_validation' : 'move_inventory';
        $started = hrtime(true);
        $scan = $this->detail[$key] ?? DirectoryMoveInventory::begin(
            $this->source, $this->detail['initial_identity'], $this->detail['initial_ctime']);
        $this->assertStreamRoot();
        $complete = DirectoryMoveInventory::step($scan, $this->source, $this->detail['target_device'], $this->deadline);
        $this->timing($validation ? 'validation_ms' : 'inventory_ms', $started);
        $this->job[$validation ? 'validation_entries' : 'inventory_entries'] = $scan['entries'];
        if ($validation && $complete) {
            if ($scan['digest'] !== ($this->detail['move_inventory']['digest'] ?? null)
                || $scan['entries'] !== $this->detail['move_inventory']['entries']) {
                throw self::conflict('fm_source_changed', 'اعضای مبدأ هنگام عملیات تغییر کردند.');
            }
            // A completed validation only authorizes publication in this invocation.
            unset($this->detail[$key]);
        } else {
            $this->detail[$key] = $scan;
        }
        $this->point('before_move_scan_checkpoint');
        $this->saveDetail();
        if (!$validation && $complete) {
            $this->job['total_entries'] = $scan['entries'];
            $this->job['total_files'] = $scan['files'];
            $this->job['total_bytes'] = $scan['bytes'];
            $this->phase('ready');
        } else {
            $this->save();
        }
        $this->point('after_move_scan_checkpoint');
        return $complete;
    }

    private function assertStreamRoot(): void
    {
        $root = $this->namedSource();
        if ($root === null || FileManagerState::identity($root) !== $this->detail['initial_identity']
            || $root['ctime'] !== $this->detail['initial_ctime']
            || !FileManagerState::matches(managerEntry(getParentRelativePath($this->job['source'])), $this->detail['source_parent'])) {
            throw self::conflict('fm_source_changed', 'اعضای مبدأ هنگام عملیات تغییر کردند.');
        }
    }

    private function publish(): bool
    {
        $planned = $this->detail['publication_identity'] ?? null;
        $payload = $this->detail['copy_payload'] ? $this->stage : $this->source;
        $target = $this->target;
        if ($target === null) {
            throw FileOperationStore::error();
        }
        $observed = FileManagerState::stat($target);
        $alreadyPublished = $this->job['phase'] === 'publishing' && $planned !== null
            && FileManagerState::matches($observed, $planned);
        $copyStream = $this->detail['stream_copy'] ?? false;
        $streamed = ($this->detail['stream_move'] ?? false) || $copyStream;
        $directoryPublisher = null;
        if (!$alreadyPublished) {
            $started = hrtime(true);
            if ($copyStream) {
                $this->assertStreamRoot();
                $engine = $this->copyStream();
                $engine->requireStage();
                $validated = $engine->validateSource($this->detail['initial_identity'], $this->detail['initial_ctime']);
                $this->job['validation_entries'] = $this->detail['copy_stream']['validation_entries'];
                $this->timing('validation_ms', $started);
                if (!$validated) {
                    return false;
                }
            } elseif ($streamed) {
                if (!$this->scanMove(true)) {
                    return false;
                }
            } else {
                FileOperationPayload::assertSource($this->detail['snapshot'], $this->source);
            }
            $this->prepareDirectoryPublisher();
            $directoryPublisher = $this->directoryPublisher;
            if ($this->detail['copy_payload'] && !$copyStream) {
                FileOperationPayload::assertStage($this->detail, $this->stage);
            }
            $entry = self::named($payload);
            if ($entry === null || ($planned !== null && !FileManagerState::matches($entry, $planned))) {
                throw self::conflict('fm_payload_changed', 'هویت دادهٔ آمادهٔ انتشار تغییر کرده است.');
            }
            if (!$streamed) {
                $this->timing('validation_ms', $started);
            }
            if ($this->job['phase'] === 'ready') {
                $planned = FileManagerState::identity($entry);
                $this->detail['publication_identity'] = $planned;
                $this->saveDetail();
                if ($this->applyControl('publishing')) {
                    return false;
                }
            }
        }
        if ($planned === null) {
            throw FileOperationStore::error();
        }
        $this->tree(function () use ($planned, $payload, $target, $directoryPublisher, $streamed): void {
            $this->confirmBatchParent();
            if ($streamed && !FileOperationStore::exists($target) && !FileManagerState::matches(
                self::targetParent($this->job['destination'], true, false), $this->detail['target_parent'])) {
                throw self::conflict('fm_target_volume', 'هویت والد مقصد تغییر کرده است.');
            }
            $parent = $this->job['destination'] !== null
                ? self::targetParent($this->job['destination'], $this->job['directory'], true, true)
                : self::named(dirname($target));
            if ($parent === null || $parent['dev'] !== $this->detail['target_device']) {
                throw self::conflict('fm_target_volume', 'Volume والد مقصد تغییر کرده است.');
            }
            $published = self::named($target);
            if ($published === null) {
                self::confirm($payload, $planned);
                $this->assertPublicSource();
                $this->confirmSourceRoot($streamed);
                $this->point('before_publish');
                $this->confirmBatchParent();
                self::confirm($payload, $planned);
                $this->assertPublicSource();
                $this->confirmSourceRoot($streamed);
                if ($streamed && !FileManagerState::matches(
                    self::named(str_replace('\\', '/', dirname($target))), FileManagerState::identity($parent))) {
                    throw self::conflict('fm_target_volume', 'هویت والد مقصد تغییر کرده است.');
                }
                $started = hrtime(true);
                $ok = $this->job['directory']
                    ? $directoryPublisher !== null
                        && $directoryPublisher->publish($payload, $target, $this->deadline - microtime(true))
                    : @link($payload, $target);
                $this->timing('publication_ms', $started);
                if (!$ok) {
                    if (FileOperationStore::exists($target)) {
                        throw self::conflict('fm_exists', 'مقصد عملیات از قبل وجود دارد.');
                    }
                    throw self::conflict('fm_publish_io', 'انتشار امن مقصد انجام نشد.');
                }
                $this->point('after_publish');
                $published = self::confirm($target, $planned);
            } else {
                self::confirm($target, $planned);
                if ($this->job['directory'] ? FileOperationStore::exists($payload)
                    : ($published['nlink'] !== 2 || !FileManagerState::matches(self::named($payload), $planned))) {
                    throw self::conflict('fm_publication_ambiguous', 'وضعیت پیوندهای انتشار به بررسی مدیر نیاز دارد.');
                }
            }
            self::syncParents($payload, $target);
            $this->job['published_identity'] = FileManagerState::identity($published);
            $this->phase('published');
        });
        return true;
    }

    private function confirmBatchParent(): void
    {
        if (isset($this->detail['batch_target']) && !FileManagerState::matches(
            managerEntry(getParentRelativePath($this->job['destination'])), $this->detail['batch_target'])) {
            throw self::conflict('fm_parent_changed', t('fm.batchTargetChanged'));
        }
    }

    private function confirmSourceRoot(bool $streamed): void
    {
        if ($streamed) {
            $this->assertStreamRoot();
        } else {
            FileOperationPayload::assertSource($this->detail['snapshot'], $this->source, false);
        }
    }

    private function detachSource(): void
    {
        if ($this->job['type'] === 'copy') {
            $this->phase('history');
            return;
        }
        if ($this->job['phase'] === 'published') {
            $this->phase('removing_source');
        }
        $this->tree(function (): void {
            $published = $this->confirmPublication();
            $source = $this->namedSource();
            if ($source !== null) {
                if ($this->job['directory']) {
                    throw self::conflict('fm_source_changed', 'پس از انتقال پوشه، مسیر مبدأ دوباره اشغال شده است.');
                }
                $expectedLinks = $this->detail['copy_payload'] ? 1 : 2;
                $original = $this->detail['snapshot']['entries'][0];
                self::confirmDetach($source, $original, $published, $expectedLinks);
                $this->point('before_source_removal');
                $this->confirmPublication();
                self::confirmDetach($this->namedSource(), $original, $published, $expectedLinks);
                if (!@unlink($this->source)) {
                    throw self::conflict('fm_source_remove', 'مبدأ حذف نشد. مقصد منتشرشده حفظ شد.');
                }
                $this->point('after_source_removal');
            }
            self::syncParents($this->source, $this->target);
            $this->phase('history');
        });
    }

    private static function confirmDetach(?array $source, array $original, array $published, int $expectedLinks): void
    {
        if ($source === null || !FileManagerState::matches($source, $original['identity']) || $source['nlink'] !== $expectedLinks
            || ($expectedLinks === 1 && $source['ctime'] !== $original['ctime'])
            || ($expectedLinks === 2 && $source['ino'] !== $published['ino'])) {
            throw self::conflict('fm_source_changed', 'هویت مبدأ پس از انتشار تغییر کرده است. داده‌های موجود حفظ شدند.');
        }
    }

    private function history(): void
    {
        $this->tree(function (): void {
            $this->confirmPublication();
            $references = $this->detail['history'];
            $index = $this->job['history_index'] ?? 0;
            $progress = new ProgressManager();
            $end = min(count($references), $index + 8);
            while ($index < $end) {
                $this->updateHistory($progress, $references[$index++]);
                $this->point('after_history_update');
            }
            $this->job['history_index'] = $index;
            if ($index >= count($references)) {
                if ($this->job['type'] === 'restore') {
                    $this->consumeTrash();
                }
                $this->phase('cleanup');
            } else {
                $this->save();
            }
        });
    }

    private function updateHistory(ProgressManager $progress, array $reference, ?string $resolved = null): void
    {
        $download = $progress->read($reference['uid']);
        if ($download === null || $download['status'] !== 'completed' || ($download['instance'] ?? null) !== $reference['instance']) {
            return;
        }
        $lastOperation = $download['managed_publication']['operation'] ?? null;
        if ($this->job['type'] === 'restore' && !in_array($lastOperation, [$this->job['trash_id'], $this->job['id']], true)) {
            return;
        }
        $location = null;
        if ($this->job['destination'] !== null) {
            $original = $this->job['source'] ?? FileOperationStore::header($this->root, $this->job['trash_id'])['source'];
            $tail = array_slice(explode('/', $reference['path']), substr_count($original, '/') + 1);
            $path = $resolved ?? ($this->job['destination'] . ($tail === [] ? '' : '/' . implode('/', $tail)));
            $current = ProgressManager::publicationIdentity(managerEntry($path, false, true));
            if (!$this->detail['copy_payload'] && $current !== $reference['identity']) {
                throw self::conflict('fm_history_identity', 'فایل مقصد با سابقهٔ دانلود مطابقت ندارد.');
            }
            $location = ['dir' => getParentRelativePath($path), 'file' => basename($path), 'identity' => $current];
        }
        if ($lastOperation !== $this->job['id']) {
            $download['managed_publication'] = ['operation' => $this->job['id'], 'location' => $location];
            $progress->writeJson($progress->jobPath($download['uid']), $download);
        }
        if ($this->job['source'] !== null) {
            $key = $progress->destinationKey(fullPathFromRelative($reference['path']));
            if ($progress->matchesClaim($download, $progress->readClaim($key))) {
                $progress->unlink($progress->claimPath($key));
            }
        }
    }

    private function cleanup(): void
    {
        if ($this->detail['stream_copy'] ?? false) {
            $this->confirmPublication();
            if (!$this->copyStream()->discardPages()) {
                return;
            }
        }
        $this->tree(function (): void {
            $this->confirmPublication();
            if ($this->detail['copy_payload'] && FileOperationStore::exists($this->stage)) {
                $stage = self::confirm($this->stage, $this->detail['publication_identity']);
                if ($this->job['directory'] || $stage['nlink'] !== 2 || !@unlink($this->stage)) {
                    throw self::conflict('fm_cleanup', 'مالکیت یا پاک‌سازی دادهٔ موقت قابل تأیید نیست.');
                }
                self::syncParents($this->stage);
            }
            $this->job['processed_files'] = $this->job['total_files'];
            if ($this->detail['stream_move'] ?? false) {
                $this->job['metadata_bytes'] = $this->job['total_bytes'];
                $this->job['processed_entries'] = $this->job['total_entries'];
                $this->job['remaining_entries'] = 0;
            }
            if ($this->job['type'] === 'move' && !$this->job['directory']) {
                $this->detail['completed_ctime'] = $this->confirmPublication()['ctime'];
                $this->saveDetail();
            }
            $this->sampleItems();
            $this->job['state'] = 'completed';
            $this->job['finished'] = time();
            $this->phase('done');
        });
    }

    private function cancel(): void
    {
        if ($this->job['phase'] !== 'cleanup') {
            $this->phase('cleanup');
        }
        $clean = ($this->detail['stream_copy'] ?? false) ? $this->copyStream()->discard()
            : (!$this->detail['copy_payload'] || FileOperationPayload::cleanup($this->detail, $this->stage,
                $this->deadline, $this->commitPayload(...), $this->fault));
        if ($clean) {
            $this->job['state'] = 'cancelled';
            $this->job['finished'] = time();
            $this->phase('done');
        }
    }

    public static function cancelUnpublished(string $root, array $header): void
    {
        $tree = LockManager::require('download-tree');
        try {
            $detail = FileOperationStore::detail($root, $header['id']);
            $target = $header['destination'] !== null ? fullPathFromRelative($header['destination'])
                : $root . '/trash/' . $header['id'];
            $source = $header['source'] !== null ? managerEntry($header['source'], true, true)
                : self::named($root . '/trash/' . $header['trash_id']);
            $published = FileManagerState::stat($target);
            if (!isset($detail['publication_identity']) || FileManagerState::matches($published, $detail['publication_identity'])
                || !FileManagerState::matches($source, $detail['initial_identity'])
                || (!$header['directory'] && $source['nlink'] !== 1)) {
                throw self::conflict('fm_cancel_committed', 'انتشار ممکن است انجام شده باشد. وضعیت را با بازیابی همان عملیات بررسی کنید.');
            }
        } finally {
            LockManager::release($tree);
        }
    }

    private function purge(): void
    {
        FileOperationPayload::validateSnapshot($this->detail['snapshot']);
        $plan = $this->detail['snapshot']['entries'];
        $index = $this->job['purge_index'] ?? (count($plan) - 1);
        $end = max(-1, $index - 32);
        while ($index > $end && microtime(true) < $this->deadline) {
            $item = $plan[$index];
            $path = $this->source . ($item['path'] === '' ? '' : '/' . FileManagerState::relative($item['path']));
            $root = self::named($this->source);
            if ($root !== null && !FileManagerState::matches($root, $plan[0]['identity'])) {
                throw self::conflict('fm_trash_identity', 'هویت ریشهٔ عضو سطل زباله تغییر کرده است.');
            }
            $entry = self::named($path);
            if ($entry !== null) {
                $directory = $item['identity'][2] === 0040000;
                if (!FileManagerState::matches($entry, $item['identity'])
                    || (!$directory && ($entry['nlink'] !== 1 || $entry['ctime'] !== $item['ctime']))
                    || !($directory ? @rmdir($path) : @unlink($path))) {
                    throw self::conflict('fm_purge_member', 'پاک‌سازی عضو سطل زباله به بررسی مدیر نیاز دارد.');
                }
                $this->point('after_purge_unlink');
                self::syncParents($path);
            } elseif (managerCanonical(dirname($path))) {
                self::syncParents($path);
            }
            if ($item['identity'][2] === 0100000) {
                $this->job['processed_files'] = ($this->job['processed_files'] ?? 0) + 1;
            }
            $index--;
        }
        $this->job['purge_index'] = $index;
        $this->save();
        if ($index < 0) {
            $this->tree(function (): void {
                if (FileOperationStore::exists($this->source)) {
                    throw self::conflict('fm_purge_member', 'داده باقیمانده در سطل زباله حفظ شد.');
                }
                $this->consumeTrash();
                $this->job['processed_files'] = $this->job['total_files'];
                $this->sampleItems();
                $this->job['state'] = 'completed';
                $this->job['finished'] = time();
                $this->phase('done');
            });
        }
    }

    private function consumeTrash(): void
    {
        $trash = FileOperationStore::header($this->root, $this->job['trash_id']);
        if ($trash === null || $trash['type'] !== 'trash' || $trash['state'] !== 'completed'
            || (isset($trash['consumed_by']) && $trash['consumed_by'] !== $this->job['id'])) {
            throw FileOperationStore::error();
        }
        if (!isset($trash['consumed_by'])) {
            $trash['consumed_by'] = $this->job['id'];
            $trash['updated'] = time();
            FileOperationStore::saveHeader($this->root, $trash);
        }
    }

    private function sampleItems(): void
    {
        $sample = [];
        $paths = $this->detail['move_inventory']['sample'] ?? $this->detail['copy_stream']['inventory']['sample']
            ?? array_column(array_slice($this->detail['snapshot']['entries'], 0, 8), 'path');
        foreach ($paths as $path) {
            $name = $path !== '' ? $path
                : ($this->job['source'] ?? $this->job['trash_source'] ?? $this->job['destination'] ?? '');
            if (strlen($name) <= 400) {
                $sample[] = $name;
            }
        }
        $this->job['successful_items'] = $sample;
        unset($this->job['failed_items']);
    }

    private function confirmPublication(): array
    {
        if ($this->job['destination'] !== null) {
            managerEntry($this->job['destination'], false, true);
        }
        $entry = self::confirm($this->target, $this->job['published_identity']);
        if (!$this->job['directory'] && !in_array($entry['nlink'], [1, 2], true)) {
            throw self::conflict('fm_publication_ambiguous', 'تعداد پیوندهای مقصد قابل تأیید نیست.');
        }
        return $entry;
    }

    private function assertPublicSource(): void
    {
        if ($this->job['source'] !== null) {
            managerEntry($this->job['source'], false, true);
        }
    }

    private function namedSource(): ?array
    {
        return $this->job['source'] !== null
            ? managerEntry($this->job['source'], true, true)
            : self::named($this->source);
    }

    public static function named(string $path): ?array
    {
        $entry = FileManagerState::stat($path);
        if ($entry === null && !is_link($path)) {
            return null;
        }
        if ($entry === null || $entry['ino'] === 0 || !managerCanonical($path)
            || !in_array($entry['mode'] & 0170000, [0100000, 0040000], true)) {
            throw self::conflict('fm_path_changed', 'هویت مسیر عملیات قابل تأیید نیست.');
        }
        return $entry;
    }

    private static function confirm(string $path, array $identity): array
    {
        $entry = self::named($path);
        if ($entry === null || !FileManagerState::matches($entry, $identity)) {
            throw self::conflict('fm_publication_identity', 'هویت مقصد یا دادهٔ انتشار با ژورنال مطابقت ندارد.');
        }
        return $entry;
    }

    public static function targetParent(string $destination, bool $directory, bool $create, bool $allowPresent = false): array
    {
        $parent = getParentRelativePath($destination);
        if (substr_count($destination, '/') >= 24 || (!$directory && !valid_media_name(basename($destination)))) {
            throw self::conflict('fm_invalid_name', 'نام یا عمق مسیر مقصد معتبر نیست.');
        }
        $entry = managerEntry('');
        $current = '';
        foreach ($parent === '' ? [] : explode('/', $parent) as $component) {
            $next = $current === '' ? $component : $current . '/' . $component;
            $child = managerEntry($next, true);
            if ($child === null && !$create) {
                return $entry;
            }
            if ($child === null) {
                $full = fullPathFromRelative($next);
                if (!@mkdir($full, 0755)) {
                    throw self::conflict('fm_parent', 'ساخت والد مقصد انجام نشد.');
                }
                $child = managerEntry($next);
                self::syncParents($full);
            }
            if (($child['mode'] & 0170000) !== 0040000) {
                throw self::conflict('fm_parent', 'والد مقصد یک پوشهٔ معتبر نیست.');
            }
            $entry = $child;
            $current = $next;
        }
        if (managerEntry($destination, true, $allowPresent) !== null && !$allowPresent) {
            throw self::conflict('fm_exists', 'مقصد از قبل وجود دارد.');
        }
        return $entry;
    }

    private function tree(Closure $operation): void
    {
        if (microtime(true) >= $this->deadline) {
            throw new JobError('fm_slice', 'بودجهٔ این گام پایان یافت.', 503);
        }
        $lock = LockManager::require('download-tree');
        $started = hrtime(true);
        try {
            $operation();
        } finally {
            LockManager::release($lock);
            $this->job['lock_ms'] = round(($this->job['lock_ms'] ?? 0) + (hrtime(true) - $started) / 1e6, 3);
        }
    }

    private function point(string $name): void
    {
        if ($this->fault !== null) {
            ($this->fault)($name, $this->job);
        }
    }

    private function commitPayload(array $detail): void
    {
        if ($detail['id'] !== $this->job['id']) {
            throw FileOperationStore::error();
        }
        $this->detail = $detail;
        $this->saveDetail();
        $this->save();
    }

    private function applyControl(?string $next = null): bool
    {
        if ($this->job['state'] !== 'running'
            || ($next === null && FileOperationStore::commandRequest($this->root, $this->job['id']) === null)) {
            return false;
        }
        $key = FileOperationQueue::jobLock($this->job['id'], true);
        $lock = $next === null ? LockManager::acquire($key) : LockManager::require($key);
        if ($lock === null) {
            return false;
        }
        try {
            $command = FileOperationStore::commandRequest($this->root, $this->job['id']);
            if ($command === null) {
                if ($next !== null) {
                    $this->phase($next);
                }
                return false;
            }
            if ($command === 'cancel') {
                $this->job['cancel_requested'] = true;
                $this->job['state'] = 'queued';
            } else {
                $this->job['state'] = 'paused';
            }
            $this->job['reason'] = null;
            FileOperationQueue::remember($this->job, $command . '_at_checkpoint');
            $this->save();
            FileOperationStore::commandRequest($this->root, $this->job['id'], false);
            FileOperationQueue::audit($this->job, $command . '_at_checkpoint');
            return true;
        } finally {
            LockManager::release($lock);
        }
    }

    private function phase(string $phase): void
    {
        $this->job['phase'] = $phase;
        $this->save();
    }

    private function saveDetail(): void
    {
        $started = hrtime(true);
        FileOperationStore::saveDetail($this->root, $this->detail);
        $this->job['journal_ms'] = round(($this->job['journal_ms'] ?? 0) + (hrtime(true) - $started) / 1e6, 3);
    }

    private function timing(string $field, int|float $started): void
    {
        $this->job[$field] = round(($this->job[$field] ?? 0) + (hrtime(true) - $started) / 1e6, 3);
    }

    private function save(): void
    {
        if (isset($this->detail['stream_merge'])) {
            $stream = $this->detail['stream_merge'];
            $this->job['merge_planned'] = $stream['planned'] ?? 0;
            $this->job['merge_manifest_bytes'] = $stream['manifest_bytes'] ?? 0;
            $this->job['merge_plan_bytes'] = $stream['plan_bytes'] ?? 0;
            $this->job['validation_entries'] = $stream['validated'] ?? 0;
            $this->job['peak_memory_bytes'] = max($this->job['peak_memory_bytes'] ?? 0, memory_get_peak_usage(true));
            $this->job['peak_slice_ms'] = max($this->job['peak_slice_ms'] ?? 0, round((hrtime(true) - $this->sliceStarted) / 1e6, 3));
        }
        if ($this->detail['stream_copy'] ?? false) {
            $stream = $this->detail['copy_stream'] ?? [];
            $this->job['copy_manifest_bytes'] = $stream['manifest_bytes'] ?? 0;
            $this->job['copy_receipt_bytes'] = $stream['receipt_bytes'] ?? 0;
            $this->job['peak_slice_ms'] = max($this->job['peak_slice_ms'] ?? 0, round((hrtime(true) - $this->sliceStarted) / 1e6, 3));
            $this->detail['peak_memory_bytes'] = max($this->job['peak_memory_bytes'] ?? 0, memory_get_peak_usage(true));
        }
        foreach (['committed_bytes', 'processed_bytes', 'verified_bytes', 'reprocessed_bytes', 'checkpoint_count',
            'current_file', 'current_offset', 'processed_files', 'copy_ms', 'verify_ms', 'fsync_ms', 'peak_memory_bytes'] as $key) {
            if (isset($this->detail[$key])) {
                $this->job[$key] = $this->detail[$key];
            }
        }
        $this->job['updated'] = time();
        FileOperationStore::saveHeader($this->root, $this->job);
    }

    private static function syncParents(string ...$paths): void
    {
        foreach (array_unique(array_map(dirname(...), $paths)) as $path) {
            if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory($path)) {
                throw self::conflict('fm_sync', 'ثبت پایدار تغییر مسیر قابل تأیید نیست.');
            }
        }
    }

    private static function conflict(string $reason, string $message): JobError
    {
        return new JobError($reason, $message, 409);
    }
}
