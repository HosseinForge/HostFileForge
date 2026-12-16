<?php
declare(strict_types=1);

/** Publishes one approved member at a time under the queue's lease and tree lock. */
final class DirectoryMergeExecution
{
    private array $job;
    private array $state;
    private array $entries;
    private array $plan;

    public function __construct(array &$job, array $detail, array $progress, private string $stage, private float $deadline,
        private Closure $save, private Closure $locked, private Closure $fault, private Closure $history)
    {
        $this->job = &$job;
        $this->state = $progress;
        $this->plan = $detail['merge'];
        $this->entries = $detail['snapshot']['entries'];
        $this->job = array_replace($this->job, $this->state['metrics'] ?? []);
    }

    public function step(bool $cancel = false): bool
    {
        $index = $this->state['index'];
        if ($index >= count($this->entries)) {
            if (!$cancel && $this->job['type'] === 'move' && $this->prune()) {
                return true;
            }
            $this->finish($cancel);
            return false;
        }
        $entry = $this->entries[$index];
        $row = $this->plan['rows'][$index];
        $source = $this->source($index);
        $target = $this->target($index);
        $this->job['current_file'] = $entry['path'];
        if ($cancel) {
            ($this->locked)(fn() => $this->cancelMember($index, $source, $target));
            return false;
        }
        if (in_array($row['action'], ['skip', 'conflict'], true)) {
            $this->advance($row['action'], $entry);
        } elseif ($entry['identity'][2] === DirectoryMergePlan::DIRECTORY) {
            ($this->locked)(fn() => $this->directory($index, $source, $target, $row));
        } else {
            if (!isset($this->state['intent'])) {
                $this->confirmParents($index, $source, $target);
                $this->requireDestination($index, $target);
                $this->requireOriginal($index, $source);
                if ($this->job['type'] === 'copy') {
                    if (!$this->copy($index, $source)) {
                        return false;
                    }
                    $identity = FileOperationPayload::assertStage($this->state['copy'], $this->stage);
                } else {
                    $payload = FileOperationRunner::named($source);
                    if ($payload === null) {
                        throw self::changed();
                    }
                    $identity = FileManagerState::identity($payload);
                }
                $this->state['intent'] = ['identity' => $identity, 'phase' => 'publish'];
                $this->checkpoint();
                ($this->fault)('merge_after_replacement_intent');
            }
            ($this->locked)(fn() => $this->file($index, $source, $target));
        }
        return true;
    }

    private function source(int $index): string
    {
        $relative = $this->entries[$index]['path'];
        return fullPathFromRelative($this->job['source'] . ($relative === '' ? '' : '/' . $relative));
    }

    private function target(int $index): string
    {
        return fullPathFromRelative($this->relativeTarget($index));
    }

    private function relativeTarget(int $index): string
    {
        $row = $this->plan['rows'][$index];
        return $row['alternate'] ?? $this->job['destination'] . ($row['target'] === '' ? '' : '/' . $row['target']);
    }

    private function confirmParents(int $index, string $source, string $target): void
    {
        $parent = $this->plan['rows'][$index]['parent'];
        $to = str_replace('\\', '/', dirname($target));
        $expected = $parent === null ? $this->plan['root_parent'] : ($this->state['parents'][$parent] ?? []);
        if (!FileManagerState::matches(FileOperationRunner::named($to), $expected)) {
            throw self::changed();
        }
        if ($parent !== null && !FileManagerState::matches(
            FileOperationRunner::named(str_replace('\\', '/', dirname($source))), $this->entries[$parent]['identity'])) {
            throw self::changed();
        }
    }

    private function requireOriginal(int $index, string $source): array
    {
        $original = $this->entries[$index];
        $entry = FileOperationRunner::named($source);
        if ($entry === null || !FileManagerState::matches($entry, $original['identity'])
            || ($original['identity'][2] === DirectoryMergePlan::FILE
                && ($entry['ctime'] !== $original['ctime'] || $entry['nlink'] !== 1))) {
            throw self::changed();
        }
        return $entry;
    }

    private function requireDestination(int $index, string $target): void
    {
        $row = $this->plan['rows'][$index];
        $entry = FileOperationRunner::named($target);
        $found = $entry === null ? null : DirectoryMergePlan::stamp($entry);
        if ($row['action'] === 'keep') {
            $relative = $this->entries[$index]['path'];
            $original = managerEntry($this->job['destination'] . ($relative === '' ? '' : '/' . $relative), true);
            if ($found !== null || $original === null || DirectoryMergePlan::stamp($original) !== $row['prior']) {
                throw self::changed();
            }
            return;
        }
        if ($row['action'] === 'merge' ? !FileManagerState::matches($entry, $row['prior']['identity']) : $found !== $row['prior']) {
            throw self::changed();
        }
    }

    private function directory(int $index, string $source, string $target, array $row): void
    {
        $this->confirmParents($index, $source, $target);
        $this->requireOriginal($index, $source);
        $this->requireDestination($index, $target);
        if ($row['action'] === 'mkdir') {
            // After a crash before recording the new inode a present name is ambiguous.
            ($this->fault)('merge_before_mkdir');
            $this->confirmParents($index, $source, $target);
            if (!@mkdir($target, 0755)) {
                throw self::changed();
            }
            ($this->fault)('merge_after_mkdir');
            self::syncParent($target);
        }
        $entry = FileOperationRunner::named($target);
        if ($entry === null || ($entry['mode'] & 0170000) !== DirectoryMergePlan::DIRECTORY
            || ($row['prior'] !== null && !FileManagerState::matches($entry, $row['prior']['identity']))) {
            throw self::changed();
        }
        $this->state['parents'][$index] = FileManagerState::identity($entry);
        $this->advance($row['action'], $this->entries[$index]);
    }

    private function copy(int $index, string $source): bool
    {
        $entry = $this->entries[$index];
        $this->state['copy'] ??= ['id' => $this->job['id'], 'snapshot' => [
            'public' => true, 'entries' => [array_replace($entry, ['path' => ''])],
            'bytes' => $entry['identity'][3], 'files' => 1,
        ]];
        $copy = $this->state['copy'];
        return FileOperationPayload::step($copy, $source, $this->stage, $this->deadline,
            $this->commitCopy(...), fn(string $point) => ($this->fault)($point));
    }

    private function commitCopy(array $copy): void
    {
        $this->state['copy'] = $copy;
        foreach (['committed_bytes', 'verified_bytes', 'reprocessed_bytes', 'copy_ms', 'verify_ms', 'fsync_ms'] as $metric) {
            $this->job[$metric] = ($this->state['committed'][$metric] ?? 0) + ($copy[$metric] ?? 0);
        }
        $this->checkpoint();
    }

    private function file(int $index, string $source, string $target): void
    {
        $this->confirmParents($index, $source, $target);
        $intent = $this->state['intent'];
        $identity = $intent['identity'];
        $move = $this->job['type'] === 'move';
        $payload = $move ? $source : $this->stage;
        if (!FileManagerState::matches(FileOperationRunner::named($target), $identity)) {
            if ($intent['phase'] !== 'publish') {
                throw self::changed();
            }
            $this->installFile($index, $source, $payload, $target, $identity);
            ($this->fault)('merge_after_publish');
        }
        $this->confirmParents($index, $source, $target);
        $published = FileOperationRunner::named($target);
        $staged = FileOperationRunner::named($payload);
        if ($published === null || !FileManagerState::matches($published, $identity)
            || ($staged === null ? $intent['phase'] !== 'detach' || $published['nlink'] !== 1
                : !FileManagerState::matches($staged, $identity) || $published['nlink'] !== 2)) {
            throw self::changed();
        }
        self::syncParent($target);
        if ($intent['phase'] !== 'detach') {
            $this->state['intent']['phase'] = 'detach';
            $this->checkpoint();
        }
        if ($move) {
            if ($staged !== null) {
                ($this->fault)('merge_before_source_removal');
                $this->confirmParents($index, $source, $target);
                if (!FileManagerState::matches(FileOperationRunner::named($target), $identity)
                    || !FileManagerState::matches(FileOperationRunner::named($source), $identity)
                    || !@unlink($source)) {
                    throw self::changed();
                }
                ($this->fault)('merge_after_source_removal');
            }
            self::syncParent($source);
            ($this->history)($this->entries[$index]['path'], $this->relativeTarget($index));
        } elseif (!$this->cleanupCopy()) {
            return;
        }
        $this->advance($this->plan['rows'][$index]['action'], $this->entries[$index]);
    }

    private function installFile(int $index, string $source, string $payload, string $target, array $identity): void
    {
        $replace = $this->plan['rows'][$index]['action'] === 'replace';
        $pending = $replace ? $this->temporary($target, $index) : $target;
        if (!FileOperationStore::exists($pending)) {
            ($this->fault)('merge_before_publish');
            $this->confirmParents($index, $source, $target);
            $this->requireDestination($index, $target);
            $this->requireOriginal($index, $source);
            if ($this->job['type'] === 'copy' && FileOperationPayload::assertStage($this->state['copy'], $payload) !== $identity) {
                throw self::changed();
            }
            if (!FileManagerState::matches(FileOperationRunner::named($payload), $identity) || !@link($payload, $pending)) {
                throw self::changed();
            }
        }
        if ($replace) {
            ($this->fault)('merge_before_replace');
            $this->confirmParents($index, $source, $target);
            $this->requireDestination($index, $target);
            if ($this->job['type'] === 'copy') {
                $this->requireOriginal($index, $source);
                FileOperationPayload::assertStage($this->state['copy'], $payload, true);
            }
            $link = FileOperationRunner::named($pending);
            if ($link === null || $link['nlink'] !== 2 || !FileManagerState::matches($link, $identity)
                || !FileManagerState::matches(FileOperationRunner::named($payload), $identity)
                || !@rename($pending, $target)) {
                throw self::changed();
            }
        }
    }

    private function temporary(string $target, int $index): string
    {
        return str_replace('\\', '/', dirname($target)) . '/.hff-replace-' . $this->job['id'] . '-' . $index;
    }

    private function cleanupCopy(): bool
    {
        $copy = $this->state['copy'] ?? [];
        return FileOperationPayload::cleanup($copy, $this->stage, $this->deadline, $this->commitCopy(...));
    }

    private function cancelMember(int $index, string $source, string $target): void
    {
        $action = $this->plan['rows'][$index]['action'];
        if (isset($this->state['intent'])) {
            $this->confirmParents($index, $source, $target);
            $identity = $this->state['intent']['identity'];
            if (FileManagerState::matches(FileOperationRunner::named($target), $identity)) {
                $this->file($index, $source, $target);
                return;
            }
            if ($this->state['intent']['phase'] !== 'publish') {
                throw self::changed();
            }
            if ($action === 'replace') {
                $temporary = $this->temporary($target, $index);
                $entry = FileOperationRunner::named($temporary);
                if ($entry !== null) {
                    if (!FileManagerState::matches($entry, $identity) || !@unlink($temporary)) {
                        throw self::changed();
                    }
                    self::syncParent($temporary);
                }
            }
        }
        if ($this->cleanupCopy()) {
            $this->finish(true);
        }
    }

    private function prune(): bool
    {
        $index = $this->state['prune'] ?? count($this->entries) - 1;
        if ($index < 0) {
            return false;
        }
        if ($this->entries[$index]['identity'][2] === DirectoryMergePlan::DIRECTORY
            && isset($this->state['parents'][$index])) {
            ($this->locked)(function () use ($index): void {
                $path = $this->source($index);
                $entry = FileOperationRunner::named($path);
                if ($entry !== null) {
                    if (!FileManagerState::matches($entry, $this->entries[$index]['identity'])) {
                        throw self::changed();
                    }
                    if (!(new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS))->valid()) {
                        $this->state['pruning'] = $index;
                        $this->checkpoint();
                        if (!FileManagerState::matches(FileOperationRunner::named($path), $this->entries[$index]['identity'])
                            || !@rmdir($path)) {
                            throw self::changed();
                        }
                        self::syncParent($path);
                    }
                } elseif (($this->state['pruning'] ?? null) !== $index) {
                    throw self::changed();
                } else {
                    self::syncParent($path);
                }
            });
        }
        $this->state['prune'] = $index - 1;
        unset($this->state['pruning']);
        $this->checkpoint();
        return true;
    }

    private function advance(string $action, array $entry): void
    {
        if (isset($this->state['copy'])) {
            $this->state['committed'] = array_intersect_key($this->job, array_flip([
                'committed_bytes', 'verified_bytes', 'reprocessed_bytes', 'copy_ms', 'verify_ms', 'fsync_ms',
            ]));
        }
        $metric = match ($action) {
            'merge' => 'merged_directories', 'replace' => 'replaced_files', 'skip' => 'skipped_files',
            'keep' => 'renamed_conflicts', 'conflict' => 'type_conflicts', default => null,
        };
        if ($metric !== null) {
            $this->job[$metric] = ($this->job[$metric] ?? 0) + 1;
        }
        if ($this->job['type'] === 'move' && in_array($action, ['add', 'replace', 'keep'], true)) {
            $this->job['metadata_bytes'] = ($this->job['metadata_bytes'] ?? 0) + $entry['identity'][3];
        }
        unset($this->state['copy'], $this->state['intent']);
        $this->job['processed_entries'] = ++$this->state['index'];
        $this->job['remaining_entries'] = count($this->entries) - $this->state['index'];
        $this->state['metrics'] = array_intersect_key($this->job, array_flip([
            'processed_entries', 'remaining_entries', 'merged_directories', 'replaced_files', 'skipped_files',
            'renamed_conflicts', 'type_conflicts', 'metadata_bytes', 'committed_bytes', 'verified_bytes',
            'reprocessed_bytes', 'copy_ms', 'verify_ms', 'fsync_ms',
        ]));
        $this->checkpoint();
    }

    private function finish(bool $cancel): void
    {
        $this->job['state'] = $cancel ? 'cancelled'
            : ((($this->job['type_conflicts'] ?? 0) + ($this->job['skipped_files'] ?? 0)) > 0 ? 'partially_completed' : 'completed');
        $this->job['finished'] = time();
        $this->job['phase'] = 'done';
        $this->checkpoint();
    }

    private function checkpoint(): void
    {
        ($this->save)($this->state);
    }

    private static function syncParent(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname($path))) {
            throw new JobError('fm_sync', 'ثبت پایدار تغییر مسیر قابل تأیید نیست.', 409);
        }
    }

    private static function changed(): JobError
    {
        return new JobError('fm_merge_changed', 'مسیر یا هویت یکی از اعضای ادغام تغییر کرده و به بررسی نیاز دارد.', 409);
    }
}
