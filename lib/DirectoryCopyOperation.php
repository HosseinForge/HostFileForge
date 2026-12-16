<?php
declare(strict_types=1);

/** Bounded manifest pages and one resumable leaf transfer for a staged directory copy. */
final class DirectoryCopyOperation
{
    private const PAGE_SIZE = 512;
    private const EMPTY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
    private array $state;

    public function __construct(private string $root, private string $id, private string $source, private string $stage,
        private float $deadline, array &$detail, private Closure $commit, private ?Closure $fault)
    {
        $detail['copy_stream'] ??= ['version'=>1,'pages'=>0,'inventory_hash'=>self::EMPTY_HASH,
            'page'=>0,'row'=>0,'receipts'=>[],'transfer_hash'=>self::EMPTY_HASH,'verify_page'=>0,'remove_page'=>0];
        $this->state = &$detail['copy_stream'];
        if (($this->state['version'] ?? null) !== 1) {
            throw FileOperationStore::error();
        }
        foreach (['pages','page','row','verify_page','remove_page'] as $cursor) {
            if (!is_int($this->state[$cursor] ?? null) || $this->state[$cursor] < 0 || $this->state[$cursor] > 200001) {
                throw FileOperationStore::error();
            }
        }
        if ($this->state['page'] > $this->state['pages'] || $this->state['verify_page'] > $this->state['pages']
            || $this->state['row'] > self::PAGE_SIZE || !is_array($this->state['receipts'] ?? null)
            || count($this->state['receipts']) !== $this->state['row']
            || !is_string($this->state['inventory_hash'] ?? null) || strlen($this->state['inventory_hash']) !== 64
            || !is_string($this->state['transfer_hash'] ?? null) || strlen($this->state['transfer_hash']) !== 64
            || (isset($this->state['verify_row']) && (!is_int($this->state['verify_row'])
                || $this->state['verify_row'] < 0 || $this->state['verify_row'] > self::PAGE_SIZE))) {
            throw FileOperationStore::error();
        }
    }

    public function inventory(array $identity, int $ctime, string $sourceRelative, string $destination): bool
    {
        $state = &$this->state;
        $scan = $state['inventory'] ?? DirectoryMoveInventory::begin($this->source, $identity, $ctime);
        $records = [];
        $complete = DirectoryMoveInventory::step($scan, $this->source, $identity[0], $this->deadline,
            static function (array $record) use (&$records, $sourceRelative, $destination): void {
                FileManagerState::relative($sourceRelative . '/' . $record['path']);
                FileManagerState::relative($destination . '/' . $record['path']);
                $records[] = $record;
            }, self::PAGE_SIZE);
        if ($records !== []) {
            FileOperationStore::copyPage($this->root, $this->id, 'inventory', $state['pages'], $records);
            $state['manifest_bytes'] = ($state['manifest_bytes'] ?? 0)
                + FileOperationStore::copyPageSize($this->root, $this->id, 'inventory', $state['pages']);
            $state['inventory_hash'] = self::chain($state['inventory_hash'], $records);
            $state['pages']++;
        }
        $this->point('before_copy_manifest_checkpoint');
        $state['inventory'] = $scan;
        $state['inventory_complete'] = $complete;
        ($this->commit)();
        $this->point('after_copy_manifest_checkpoint');
        return $complete;
    }

    public function transfer(array &$detail): bool
    {
        $state = &$this->state;
        if (!($state['inventory_complete'] ?? false)) {
            throw FileOperationStore::error();
        }
        if (PHP_INT_SIZE !== 8 || !function_exists('fsync')) {
            throw new JobError('fo_runtime', 'کپی پایدار به PHP ۶۴ بیتی و fsync نیاز دارد.', 503);
        }
        $this->prepareStage();
        if ($state['page'] === $state['pages']) {
            if (!hash_equals($state['inventory_hash'], $state['transfer_hash'])) {
                throw FileOperationStore::error();
            }
            return true;
        }
        $records = $this->records($state['page']);
        if ($state['row'] > count($records)) {
            throw FileOperationStore::error();
        }
        for ($count = 0; $count < 64 && $state['row'] < count($records) && microtime(true) < $this->deadline; $count++) {
            $record = $records[$state['row']];
            if (self::small($record) || isset($state['light_end'])) {
                $this->smallGroup($detail, $records);
                break;
            }
            $relative = $record['path'];
            $from = $this->source . '/' . $relative;
            $to = $this->stage . '/' . $relative;
            $detail['current_file'] = $relative;
            $detail['current_offset'] = 0;
            $parent = self::entry(dirname($to), 0040000, $state['stage_identity'][0]);
            if ($record['identity'][2] === 0040000) {
                $source = self::entry($from, 0040000, $record['identity'][0]);
                if (FileManagerState::identity($source) !== $record['identity'] || $source['ctime'] !== $record['ctime']) {
                    throw new JobError('fm_source_changed', 'اعضای مبدأ هنگام عملیات تغییر کردند.', 409);
                }
                $this->intent($relative);
                // Only this locked operation creates names in its private staging root. An
                // interrupted mkdir can be adopted while the intended directory is still empty.
                $entry = $this->directory($to, $parent['dev']);
            } else {
                if (!$this->file($detail, $record, $from, $to)) {
                    return false;
                }
                $entry = self::entry($to, 0100000, $parent['dev']);
            }
            $state['receipts'][] = ['identity'=>FileManagerState::identity($entry), 'ctime'=>$entry['ctime']];
            $state['row']++;
            unset($state['leaf'], $state['intent']);
            $detail['current_offset'] = $record['identity'][2] === 0100000 ? $record['identity'][3] : 0;
            ($this->commit)();
        }
        if ($state['row'] === count($records)) {
            FileOperationStore::copyPage($this->root, $this->id, 'receipts', $state['page'], $state['receipts']);
            $this->point('before_copy_receipt_checkpoint');
            $state['receipt_bytes'] = ($state['receipt_bytes'] ?? 0)
                + FileOperationStore::copyPageSize($this->root, $this->id, 'receipts', $state['page']);
            $state['transfer_hash'] = self::chain($state['transfer_hash'], $records);
            $state['page']++;
            $state['row'] = 0;
            $state['receipts'] = [];
            ($this->commit)();
            $this->point('after_copy_receipt_checkpoint');
        }
        return $state['page'] === $state['pages'] && hash_equals($state['inventory_hash'], $state['transfer_hash']);
    }

    private static function small(array $record): bool
    {
        return $record['identity'][2] === 0100000 && $record['identity'][3] <= 65536;
    }

    private function smallGroup(array &$detail, array $records): void
    {
        $state = &$this->state;
        $first = $state['row'];
        if (!isset($state['light_end'])) {
            $end = $first;
            while ($end < min(count($records), $first + 64) && self::small($records[$end])) {
                $end++;
            }
            $state['light_end'] = $end;
            ($this->commit)();
        }
        $end = $state['light_end'];
        if (!is_int($end) || $end <= $first || $end > min(count($records), $first + 64)) {
            throw FileOperationStore::error();
        }
        $device = $state['stage_identity'][0];
        $parents = [];
        for (; $state['row'] < $end && microtime(true) < $this->deadline; $state['row']++) {
            $record = $records[$state['row']];
            if (!self::small($record)) {
                throw FileOperationStore::error();
            }
            $path = $record['path'];
            $to = $this->stage . '/' . $path;
            $parent = dirname($to);
            if (!isset($parents[$parent])) {
                self::entry($parent, 0040000, $device);
            }
            $started = hrtime(true);
            $bytes = FileOperationPayload::readSmallSource($this->source . '/' . $path, $record);
            if (!FileOperationStore::exists($to)) {
                $this->attachSmall($bytes, $to, $device);
            }
            $entry = self::verifySmall($to, $device, $bytes);
            $parents[$parent] = true;
            $state['receipts'][] = ['identity'=>FileManagerState::identity($entry), 'ctime'=>$entry['ctime']];
            $detail['current_file'] = $path;
            $detail['current_offset'] = strlen($bytes);
            $detail['processed_files'] = ($detail['processed_files'] ?? 0) + 1;
            foreach (['committed_bytes','processed_bytes','verified_bytes'] as $metric) {
                $detail[$metric] = ($detail[$metric] ?? 0) + strlen($bytes);
            }
            $detail['copy_ms'] = ($detail['copy_ms'] ?? 0) + (hrtime(true) - $started) / 1e6;
        }
        foreach (array_keys($parents) as $parent) {
            self::sync($parent);
        }
        if ($parents !== []) {
            self::sync(dirname($this->stage));
            $detail['checkpoint_count'] = ($detail['checkpoint_count'] ?? 0) + 1;
        }
        if ($state['row'] === $end) {
            unset($state['light_end']);
        }
        ($this->commit)();
    }

    private function attachSmall(string $bytes, string $to, int $device): void
    {
        $scratch = $this->stage . '.small';
        if (FileOperationStore::exists($scratch)) {
            [$actual] = self::readSmallStage($scratch, $device);
            if (!str_starts_with($bytes, $actual)) {
                throw self::stageChanged();
            }
            self::remove($scratch, 0100000);
        }
        if ($bytes === '') {
            $this->point('before_copy_attach_leaf');
            // No data blocks need syncing. The group syncs the containing directory
            // before committing the receipt for the exclusive empty-file creation.
            $stream = self::createSmallFile($to);
            if ($stream === false) {
                throw new JobError('fo_write', 'ساخت فایل موقت کامل نشد.', 503);
            }
            fclose($stream);
            $this->point('after_copy_attach_leaf');
            return;
        }
        $stream = self::createSmallFile($scratch);
        if ($stream === false) {
            throw new JobError('fo_write', 'ساخت فایل موقت کامل نشد.', 503);
        }
        try {
            if (@fwrite($stream, $bytes) !== strlen($bytes)
                || !@fflush($stream) || !@fsync($stream)) {
                throw new JobError('fo_write', 'نوشتن فایل موقت کامل نشد.', 503);
            }
        } finally {
            fclose($stream);
        }
        $this->point('before_copy_attach_leaf');
        // This destination is within the operation's exclusively owned private stage.
        if (FileOperationStore::exists($to) || !@rename($scratch, $to)) {
            throw self::stageChanged();
        }
        $this->point('after_copy_attach_leaf');
    }

    /** @return resource|false */
    private static function createSmallFile(string $path)
    {
        $mask = umask(0022);
        try {
            return @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
    }

    private static function readSmallStage(string $path, int $device): array
    {
        $entry = self::entry($path, 0100000, $device);
        if ($entry['size'] < 0 || $entry['size'] > 65536) {
            throw self::stageChanged();
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw self::stageChanged();
        }
        try {
            $identity = FileManagerState::identity($entry);
            $opened = fstat($stream);
            $bytes = stream_get_contents($stream, $entry['size'] + 1);
            if (
                !FileManagerState::matches($opened === false ? null : $opened, $identity)
                || !is_string($bytes) || strlen($bytes) !== $entry['size']
                || !FileManagerState::matches(self::entry($path, 0100000, $device), $identity)
            ) {
                throw self::stageChanged();
            }
            return [$bytes, $entry];
        } finally {
            fclose($stream);
        }
    }

    private static function verifySmall(string $path, int $device, string $source): array
    {
        if ($source === '') {
            $entry = self::entry($path, 0100000, $device);
            if ($entry['size'] !== 0) {
                throw self::stageChanged();
            }
            return $entry;
        }
        [$bytes, $entry] = self::readSmallStage($path, $device);
        if (!hash_equals(hash('sha256', $source), hash('sha256', $bytes))) {
            throw self::stageChanged();
        }
        return $entry;
    }

    private function file(array &$detail, array $record, string $from, string $to): bool
    {
        $this->intent($record['path']);
        $state = &$this->state;
        $size = $record['identity'][3];
        $scratch = $this->stage . '.leaf';
        $leaf = $state['leaf'] ?? ['id'=>$this->id,
            'snapshot'=>['public'=>true,'entries'=>[['path'=>''] + $record],'bytes'=>$size,'files'=>1]];
        if (($leaf['snapshot']['entries'][0] ?? null) !== ['path'=>''] + $record) {
            throw FileOperationStore::error();
        }
        $commitLeaf = function (array $new) use (&$detail): void {
            $this->state['leaf'] = $new;
            $detail['current_offset'] = $new['current_offset'] ?? 0;
            ($this->commit)();
        };
        if (FileOperationStore::exists($to)) {
            if (FileOperationStore::exists($scratch) || ($leaf['transfer']['index'] ?? null) !== 1) {
                throw self::stageChanged();
            }
            FileOperationPayload::assertAttachedStage($leaf, $to);
        } else {
            if (!FileOperationPayload::step($leaf, $from, $scratch, $this->deadline, $commitLeaf, $this->fault)) {
                return false;
            }
            FileOperationPayload::assertStage($leaf, $scratch);
            $this->point('before_copy_attach_leaf');
            if (FileOperationStore::exists($to) || !@rename($scratch, $to)) {
                throw self::stageChanged();
            }
            self::sync(dirname($to));
            self::sync(dirname($scratch));
            FileOperationPayload::assertAttachedStage($leaf, $to);
            $this->point('after_copy_attach_leaf');
        }
        foreach (['committed_bytes','processed_bytes','verified_bytes','reprocessed_bytes','checkpoint_count',
            'copy_ms','verify_ms','fsync_ms'] as $metric) {
            $detail[$metric] = ($detail[$metric] ?? 0) + ($leaf[$metric] ?? 0);
        }
        $detail['processed_files'] = ($detail['processed_files'] ?? 0) + 1;
        return true;
    }

    public function verifyStage(): bool
    {
        $state = &$this->state;
        $stage = $this->requireStage();
        while ($state['verify_page'] < $state['pages'] && microtime(true) < $this->deadline) {
            $index = $state['verify_page'];
            $records = $this->records($index);
            $receipts = $this->receipts($index, count($records));
            $start = $state['verify_row'] ?? 0;
            for ($row = $start; $row < count($records) && microtime(true) < $this->deadline; $row++) {
                $entry = self::entry($this->stage . '/' . $records[$row]['path'], $records[$row]['identity'][2], $stage['dev']);
                self::confirmReceipt($entry, $receipts[$row]);
            }
            if ($row < count($records)) {
                $state['verify_row'] = $row;
                ($this->commit)();
                return false;
            }
            $state['verify_page']++;
            unset($state['verify_row']);
            ($this->commit)();
        }
        if ($state['verify_page'] < $state['pages'] || microtime(true) >= $this->deadline) {
            return false;
        }
        $scan = $state['stage_scan'] ?? DirectoryMoveInventory::begin($this->stage, FileManagerState::identity($stage), $stage['ctime']);
        $complete = DirectoryMoveInventory::step($scan, $this->stage, $stage['dev'], $this->deadline);
        if ($complete && ($scan['entries'] !== $state['inventory']['entries'] || $scan['bytes'] !== $state['inventory']['bytes'])) {
            throw self::stageChanged();
        }
        $state['stage_scan'] = $scan;
        ($this->commit)();
        return $complete;
    }

    public function validateSource(array $identity, int $ctime): bool
    {
        $state = &$this->state;
        $scan = $state['validation'] ?? DirectoryMoveInventory::begin($this->source, $identity, $ctime);
        $complete = DirectoryMoveInventory::step($scan, $this->source, $identity[0], $this->deadline);
        if ($complete && ($scan['digest'] !== $state['inventory']['digest'] || $scan['entries'] !== $state['inventory']['entries'])) {
            throw new JobError('fm_source_changed', 'اعضای مبدأ هنگام عملیات تغییر کردند.', 409);
        }
        $state['validation_entries'] = $scan['entries'];
        if ($complete) {
            unset($state['validation']);
        } else {
            $state['validation'] = $scan;
        }
        ($this->commit)();
        return $complete;
    }

    public function requireStage(): array
    {
        $owner = $this->state['stage_identity'] ?? null;
        if (!is_array($owner)) {
            throw self::stageChanged();
        }
        $entry = self::entry($this->stage, 0040000, $owner[0]);
        if (!FileManagerState::matches($entry, $owner)) {
            throw self::stageChanged();
        }
        return $entry;
    }

    public function discard(): bool
    {
        $state = &$this->state;
        if (!FileOperationStore::exists($this->stage)) {
            if (FileOperationStore::exists($this->stage . '.leaf') || FileOperationStore::exists($this->stage . '.small')
                || (isset($state['stage_identity']) && ($state['discard_page'] ?? 0) >= 0)) {
                throw self::stageChanged();
            }
            return $this->discardPages();
        }
        if (!isset($state['stage_identity'])) {
            // A crash between mkdir and ownership commit can only leave an empty root.
            $this->prepareStage();
        }
        $root = $this->requireStage();
        if (isset($state['light_end'])) {
            $records = $this->records($state['page']);
            $scratch = $this->stage . '.small';
            for ($row = $state['row']; $row < $state['light_end']; $row++) {
                if (microtime(true) >= $this->deadline) {
                    ($this->commit)();
                    return false;
                }
                $record = $records[$row] ?? throw FileOperationStore::error();
                if (!self::small($record)) {
                    throw FileOperationStore::error();
                }
                $relative = $record['path'];
                $to = $this->stage . '/' . $relative;
                if (!FileOperationStore::exists($to)) {
                    if (FileOperationStore::exists($scratch)) {
                        $bytes = FileOperationPayload::readSmallSource($this->source . '/' . $relative, $record);
                        [$pending] = self::readSmallStage($scratch, $root['dev']);
                        if (!str_starts_with($bytes, $pending)) {
                            throw self::stageChanged();
                        }
                        self::remove($scratch, 0100000);
                    }
                    break;
                }
                // Validate and account for a name attached before the group's receipt commit.
                $bytes = FileOperationPayload::readSmallSource($this->source . '/' . $relative, $record);
                $entry = self::verifySmall($to, $root['dev'], $bytes);
                $state['receipts'][] = ['identity'=>FileManagerState::identity($entry), 'ctime'=>$entry['ctime']];
                $state['row']++;
            }
            if (FileOperationStore::exists($scratch)) {
                throw self::stageChanged();
            }
            unset($state['light_end']);
            ($this->commit)();
        }
        if (isset($state['intent'])) {
            $records = $this->records($state['page']);
            $record = $records[$state['row']] ?? throw FileOperationStore::error();
            if ($record['path'] !== $state['intent']) {
                throw FileOperationStore::error();
            }
            $to = $this->stage . '/' . $record['path'];
            $scratch = $this->stage . '.leaf';
            if (FileOperationStore::exists($scratch)) {
                $leaf = $state['leaf'] ?? throw self::stageChanged();
                if (!FileOperationPayload::cleanup($leaf, $scratch, $this->deadline, function (array $new): void {
                    $this->state['leaf'] = $new;
                    ($this->commit)();
                }, $this->fault)) {
                    return false;
                }
            }
            if (FileOperationStore::exists($to)) {
                if ($record['identity'][2] === 0040000) {
                    $this->directory($to, $root['dev']);
                } else {
                    FileOperationPayload::assertAttachedStage($state['leaf'] ?? [], $to);
                }
                self::remove($to, $record['identity'][2]);
            }
            unset($state['leaf'], $state['intent']);
            ($this->commit)();
        }
        $page = $state['discard_page'] ?? $state['page'];
        $row = $state['discard_row'] ?? ($state['row'] - 1);
        for ($count = 0; $page >= 0 && $count < 64 && microtime(true) < $this->deadline;) {
            if ($page < $state['page']) {
                $records = $this->records($page);
                $receipts = $this->receipts($page, count($records));
            } elseif ($row >= 0) {
                $records = $this->records($page);
                $receipts = $state['receipts'];
            } else {
                $records = $receipts = [];
            }
            for (; $row >= 0 && $count < 64 && microtime(true) < $this->deadline; $row--, $count++) {
                if (!isset($records[$row], $receipts[$row])) {
                    throw FileOperationStore::error();
                }
                $path = $this->stage . '/' . $records[$row]['path'];
                if (FileOperationStore::exists($path)) {
                    $kind = $records[$row]['identity'][2];
                    self::confirmReceipt(self::entry($path, $kind, $root['dev']), $receipts[$row]);
                    self::remove($path, $kind);
                    $this->point('after_copy_cleanup_member');
                }
            }
            if ($row < 0 && --$page >= 0) {
                $row = count($this->records($page)) - 1;
            }
        }
        $state['discard_page'] = $page;
        $state['discard_row'] = $row;
        ($this->commit)();
        if ($page >= 0) {
            return false;
        }
        self::remove($this->stage, 0040000);
        return $this->discardPages();
    }

    public function discardPages(): bool
    {
        $state = &$this->state;
        // The extra index can hold a manifest page whose scan checkpoint was interrupted.
        for ($count = 0; $state['remove_page'] <= $state['pages'] && $count < 16
            && microtime(true) < $this->deadline; $count++) {
            foreach (['inventory','receipts'] as $kind) {
                FileOperationStore::deleteCopyPage($this->root, $this->id, $kind, $state['remove_page']);
            }
            $state['remove_page']++;
        }
        ($this->commit)();
        if ($state['remove_page'] <= $state['pages']) {
            return false;
        }
        FileOperationStore::finishCopyPages($this->root, $this->id);
        return true;
    }

    private function prepareStage(): void
    {
        if (!isset($this->state['stage_identity'])) {
            if (!($this->state['stage_intent'] ?? false)) {
                if (FileOperationStore::exists($this->stage)) {
                    throw self::stageChanged();
                }
                $this->state['stage_intent'] = true;
                ($this->commit)();
            }
            $parent = self::entry(dirname($this->stage), 0040000);
            $entry = $this->directory($this->stage, $parent['dev']);
            $this->state['stage_identity'] = FileManagerState::identity($entry);
            unset($this->state['stage_intent']);
            ($this->commit)();
        }
        $this->requireStage();
    }

    private function intent(string $path): void
    {
        $intent = $this->state['intent'] ?? null;
        if ($intent === null) {
            if (FileOperationStore::exists($this->stage . '/' . $path) || FileOperationStore::exists($this->stage . '.leaf')) {
                throw self::stageChanged();
            }
            $this->state['intent'] = $path;
            ($this->commit)();
        } elseif ($intent !== $path) {
            throw FileOperationStore::error();
        }
    }

    private static function directory(string $path, int $device): array
    {
        if (!FileOperationStore::exists($path)) {
            $mask = umask(0022);
            try {
                if (!@mkdir($path, 0755)) {
                    throw new JobError('fo_write', 'ساخت پوشهٔ موقت کامل نشد.', 503);
                }
            } finally {
                umask($mask);
            }
            self::sync(dirname($path));
        }
        $entry = self::entry($path, 0040000, $device);
        if ((new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS))->valid()) {
            throw self::stageChanged();
        }
        return $entry;
    }

    private function records(int $index): array
    {
        $rows = FileOperationStore::copyPage($this->root, $this->id, 'inventory', $index);
        if ($rows === null || $rows === [] || count($rows) > self::PAGE_SIZE) {
            throw FileOperationStore::error();
        }
        foreach ($rows as $record) {
            if (!is_array($record) || !is_string($record['path'] ?? null) || FileManagerState::relative($record['path']) === ''
                || !is_array($record['identity'] ?? null) || !array_is_list($record['identity']) || count($record['identity']) !== 5
                || count(array_filter($record['identity'], 'is_int')) !== 5 || !in_array($record['identity'][2], [0040000,0100000], true)
                || !is_int($record['ctime'] ?? null)) {
                throw FileOperationStore::error();
            }
        }
        return $rows;
    }

    private function receipts(int $index, int $count): array
    {
        $rows = FileOperationStore::copyPage($this->root, $this->id, 'receipts', $index);
        if ($rows === null || count($rows) !== $count) {
            throw FileOperationStore::error();
        }
        return $rows;
    }

    private static function entry(string $path, int $kind, ?int $device = null): array
    {
        $entry = FileOperationRunner::named($path);
        if ($entry === null || ($entry['mode'] & 0170000) !== $kind || ($device !== null && $entry['dev'] !== $device)
            || ($kind === 0100000 && $entry['nlink'] !== 1)) {
            throw self::stageChanged();
        }
        return $entry;
    }

    private static function confirmReceipt(array $entry, array $receipt): void
    {
        $expected = $receipt['identity'] ?? [];
        if (!FileManagerState::matches($entry, $expected)
            || ($expected[2] === 0100000 && $entry['ctime'] !== ($receipt['ctime'] ?? null))) {
            throw self::stageChanged();
        }
    }

    private static function remove(string $path, int $kind): void
    {
        if (!($kind === 0040000 ? @rmdir($path) : @unlink($path))) {
            throw self::stageChanged();
        }
        self::sync(dirname($path));
    }

    private static function sync(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory($path)) {
            throw new JobError('fm_sync', 'ثبت پایدار دادهٔ موقت کامل نشد.', 503);
        }
    }

    private static function chain(string $previous, array $records): string
    {
        return hash('sha256', $previous . serialize($records));
    }

    private function point(string $name): void
    {
        $this->fault?->__invoke($name);
    }

    private static function stageChanged(): JobError
    {
        return new JobError('fo_stage_changed', 'مالکیت یا صحت دادهٔ موقت پوشه قابل تأیید نیست.', 409);
    }
}
