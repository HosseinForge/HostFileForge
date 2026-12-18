<?php
declare(strict_types=1);

/** Private pages addressed by their position and covered by the signed preview. */
final class DirectoryMergeManifest
{
    public const PAGE_SIZE = 256;
    private int $page = -1;
    private array $rows = [];

    public function __construct(private string $root, private string $id, private array $seal)
    {
        if (($seal['version'] ?? null) !== 1 || !is_int($seal['entries'] ?? null) || $seal['entries'] < 1
            || $seal['entries'] > 200000 || !is_array($seal['pages'] ?? null) || !array_is_list($seal['pages'])
            || count($seal['pages']) !== (int)ceil($seal['entries'] / self::PAGE_SIZE)) {
            throw FileOperationStore::error();
        }
    }

    public function count(): int
    {
        return $this->seal['entries'];
    }

    public function get(int $index): array
    {
        if ($index < 0 || $index >= $this->count()) {
            throw FileOperationStore::error();
        }
        $page = intdiv($index, self::PAGE_SIZE);
        if ($page !== $this->page) {
            $rows = FileOperationStore::copyPage($this->root, $this->id, 'merge-plan', $page);
            $hash = $this->seal['pages'][$page];
            if ($rows === null || count($rows) !== min(self::PAGE_SIZE, $this->count() - $page * self::PAGE_SIZE)
                || !is_string($hash) || !hash_equals($hash, self::digestPage($rows))) {
                throw FileOperationStore::error();
            }
            $this->page = $page;
            $this->rows = $rows;
        }
        return $this->rows[$index % self::PAGE_SIZE];
    }

    public static function digestPage(array $rows): string
    {
        return hash('sha256', serialize($rows));
    }

    public static function authenticate(array $job, array $seal): string
    {
        return hash_hmac('sha256', serialize([
            'directory-merge-v1', $job['id'], $job['type'], $job['source'], $job['destination'], $job['conflict_policy'], $seal,
        ]), FILMBAZ['password_hash']);
    }
}

/** Builds and validates the sealed plan. Only DirectoryMergeExecution may change the public tree. */
final class DirectoryMergeWorkflow
{
    public const PREPARE_TTL = 3600;
    public const APPROVAL_TTL = 1800;
    private const SIZE = DirectoryMergeManifest::PAGE_SIZE;

    private array $state;
    private int $inventoryPage = -1;
    private array $inventoryRows = [];

    public function __construct(private string $root, private array $job, array &$detail, private float $deadline,
        private Closure $commit, private Closure $fault)
    {
        $this->state = &$detail['stream_merge'];
        if (($this->state['version'] ?? null) !== 1) {
            throw FileOperationStore::error();
        }
    }

    public function inventory(array $initial): bool
    {
        $source = fullPathFromRelative($this->job['source']);
        $root = managerEntry($this->job['source']);
        if (DirectoryMergePlan::stamp($root) !== $initial) {
            throw self::stale();
        }
        $scan = $this->state['scan'] ?? DirectoryMoveInventory::begin($source, $initial['identity'], $initial['ctime']);
        $rows = $this->state['inventory_buffer'] ?? [['path'=>'','identity'=>$initial['identity'],'ctime'=>$initial['ctime']]];
        $finished = DirectoryMoveInventory::step($scan, $source, $root['dev'], $this->deadline,
            function (array $entry) use (&$rows): void {
                $rows[] = $entry;
            }, self::SIZE - count($rows));
        if (count($rows) === self::SIZE || ($finished && $rows !== [])) {
            $page = $this->state['inventory_pages'] ?? 0;
            FileOperationStore::copyPage($this->root, $this->job['id'], 'merge-inventory', $page, $rows);
            ($this->fault)('large_merge_inventory_page');
            $this->state['inventory_pages'] = $page + 1;
            $this->state['inventory_hashes'][$page] = DirectoryMergeManifest::digestPage($rows);
            $this->state['manifest_bytes'] = ($this->state['manifest_bytes'] ?? 0)
                + FileOperationStore::copyPageSize($this->root, $this->job['id'], 'merge-inventory', $page);
            $rows = [];
        }
        $this->state['inventory_buffer'] = $rows;
        $this->state['scan'] = $scan;
        ($this->commit)();
        return $finished;
    }

    public function plan(): bool
    {
        if ($this->state['scan']['stack'] !== []) {
            throw FileOperationStore::error();
        }
        $total = $this->state['scan']['entries'];
        $index = $this->state['planned'] ?? 0;
        $rows = $this->state['plan_buffer'] ?? [];
        $ancestors = $this->state['ancestors'] ?? [];
        $summary = $this->state['summary'] ?? array_fill_keys([
            'files','directories','add','replace','skip','keep','merge','mkdir','conflict',
            'copy_bytes','metadata_bytes','maximum_temporary_bytes',
        ], 0);
        for ($count = 0; $count < self::SIZE && $index < $total && microtime(true) < $this->deadline; $count++) {
            $entry = $this->inventoryEntry($index);
            $path = $entry['path'];
            $source = $this->path('source', $path);
            $target = $this->path('destination', $path);
            $directory = $entry['identity'][2] === DirectoryMergePlan::DIRECTORY;
            $parentPath = getParentRelativePath($path);
            while ($ancestors !== [] && end($ancestors)['path'] !== $parentPath) {
                array_pop($ancestors);
            }
            $parent = $path === '' ? null : (end($ancestors) ?: throw FileOperationStore::error());
            $prior = in_array($parent['action'] ?? null, ['mkdir','conflict'], true) ? null : managerEntry($target, true);
            if ($index === 0 && ($prior === null || DirectoryMergePlan::stamp($prior) !== $this->state['target'])) {
                throw self::stale();
            }
            $original = managerEntry($source);
            if (FileManagerState::identity($original) !== $entry['identity'] || $original['ctime'] !== $entry['ctime']) {
                throw self::stale();
            }
            $action = DirectoryMergePlan::action($entry['identity'], $prior, $parent['action'] ?? null, $this->job['conflict_policy']);
            $name = $action === 'keep' ? $this->keepBoth($path, $index) : $path;
            $checks = $this->state['plan_check'] ?? [];
            $basis = [$index, $prior === null ? null : DirectoryMergePlan::stamp($prior), $name];
            if (isset($checks['basis']) && $checks['basis'] !== $basis) {
                throw self::stale();
            }
            $checks['basis'] = $basis;
            if (!$this->hashes($checks, $directory ? null : ['path'=>$source, 'identity'=>MediaFiles::snapshot($original)],
                $prior !== null && ($prior['mode'] & 0170000) === DirectoryMergePlan::FILE
                    ? ['path'=>$target, 'identity'=>MediaFiles::snapshot($prior)] : null)) {
                $this->state['plan_check'] = $checks;
                break;
            }
            unset($this->state['plan_check']);
            $rows[] = [
                'entry'=>$entry,
                'row'=>['target'=>$name,'parent'=>$parent['index'] ?? null,'action'=>$action,
                    'alternate'=>null,'prior'=>$basis[1]],
                'source_hash'=>$checks['source'] ?? null, 'target_hash'=>$checks['target'] ?? null,
                'implicit_target'=>in_array($parent['action'] ?? null, ['mkdir','conflict'], true),
            ];
            $summary[$action]++;
            $summary[$directory ? 'directories' : 'files']++;
            if ($directory) {
                $ancestors[] = ['path'=>$path,'index'=>$index,'action'=>$action];
            } elseif (in_array($action, ['add','replace','keep'], true)) {
                $copy = $this->job['type'] === 'copy';
                $summary[$copy ? 'copy_bytes' : 'metadata_bytes'] += $entry['identity'][3];
                if ($copy) {
                    $summary['maximum_temporary_bytes'] = max($summary['maximum_temporary_bytes'], $entry['identity'][3]);
                }
            }
            $index++;
            if (count($rows) === self::SIZE || $index === $total) {
                $page = intdiv($index - 1, self::SIZE);
                FileOperationStore::copyPage($this->root, $this->job['id'], 'merge-plan', $page, $rows);
                ($this->fault)('large_merge_plan_page');
                $this->state['plan_pages'][$page] = DirectoryMergeManifest::digestPage($rows);
                $this->state['plan_bytes'] = ($this->state['plan_bytes'] ?? 0)
                    + FileOperationStore::copyPageSize($this->root, $this->job['id'], 'merge-plan', $page);
                $rows = [];
            }
        }
        $this->state['planned'] = $index;
        $this->state['plan_buffer'] = $rows;
        $this->state['ancestors'] = $ancestors;
        $this->state['summary'] = $summary;
        if ($index === $total && !isset($this->state['seal'])) {
            $this->state['seal'] = ['version'=>1,'entries'=>$total,'pages'=>$this->state['plan_pages'],
                'source_digest'=>$this->state['scan']['digest'],'parent'=>$this->state['parent'],
                'summary'=>$summary,'expires'=>time() + self::APPROVAL_TTL];
            $this->state['seal_mac'] = DirectoryMergeManifest::authenticate($this->job, $this->state['seal']);
            unset($this->state['plan_buffer'], $this->state['ancestors'], $this->state['plan_pages']);
        }
        ($this->commit)();
        if (isset($this->state['plan_check']['cursor'])) {
            ($this->fault)('large_merge_plan_hash_checkpoint');
        }
        return $index === $total;
    }

    public function validate(): bool
    {
        $seal = self::seal($this->job, $this->state, true);
        $source = fullPathFromRelative($this->job['source']);
        $original = $this->state['scan']['entries'];
        if (!($this->state['source_valid'] ?? false)) {
            $stamp = $this->inventoryEntry(0);
            $scan = $this->state['validation_scan'] ?? DirectoryMoveInventory::begin($source, $stamp['identity'], $stamp['ctime']);
            $finished = DirectoryMoveInventory::step($scan, $source, $stamp['identity'][0], $this->deadline);
            if ($finished && ($scan['digest'] !== $seal['source_digest'] || $scan['entries'] !== $original)) {
                throw self::stale();
            }
            $this->state['validation_scan'] = $scan;
            $this->state['source_valid'] = $finished;
            ($this->commit)();
            if (!$finished) {
                return false;
            }
        }
        $manifest = new DirectoryMergeManifest($this->root, $this->job['id'], $seal);
        $index = $this->state['validated'] ?? 0;
        for ($count = 0; $count < self::SIZE && $index < $manifest->count() && microtime(true) < $this->deadline; $count++) {
            $record = $manifest->get($index);
            $entry = $record['entry'];
            $path = $entry['path'];
            $sourceName = $this->path('source', $path);
            $targetName = $this->path('destination', $path);
            $src = managerEntry($sourceName);
            if (FileManagerState::identity($src) !== $entry['identity'] || $src['ctime'] !== $entry['ctime']) {
                throw self::stale();
            }
            $target = $record['implicit_target'] ? null : managerEntry($targetName, true);
            $received = $target === null ? null : DirectoryMergePlan::stamp($target);
            if ($received !== $record['row']['prior'] || ($record['row']['action'] === 'keep'
                && ($this->namedAlternateTaken($record['row']['target'])))) {
                throw self::stale();
            }
            $checks = $this->state['validation_check'] ?? [];
            if (!$this->hashes($checks,
                $record['source_hash'] === null ? null : ['path'=>$sourceName, 'identity'=>MediaFiles::snapshot($src)],
                $record['target_hash'] === null || $target === null ? null : ['path'=>$targetName, 'identity'=>MediaFiles::snapshot($target)])) {
                $this->state['validation_check'] = $checks;
                break;
            }
            foreach (['source','target'] as $side) {
                if (($checks[$side] ?? null) !== $record[$side . '_hash']) {
                    throw self::stale();
                }
            }
            unset($this->state['validation_check']);
            $index++;
        }
        $this->state['validated'] = $index;
        ($this->commit)();
        if (isset($this->state['validation_check']['cursor'])) {
            ($this->fault)('large_merge_validation_hash_checkpoint');
        }
        return $index === $manifest->count();
    }

    public function discard(): bool
    {
        $index = $this->state['discard'] ?? 0;
        $pages = max($this->state['inventory_pages'] ?? 0,
            count($this->state['seal']['pages'] ?? $this->state['plan_pages'] ?? []));
        for ($n = 0; $n < 16 && $index <= $pages && microtime(true) < $this->deadline; $n++, $index++) {
            FileOperationStore::deleteCopyPage($this->root, $this->job['id'], 'merge-inventory', $index);
            FileOperationStore::deleteCopyPage($this->root, $this->job['id'], 'merge-plan', $index);
        }
        $this->state['discard'] = $index;
        ($this->commit)();
        if ($index <= $pages) {
            return false;
        }
        FileOperationStore::finishCopyPages($this->root, $this->job['id']);
        return true;
    }

    public static function seal(array $job, array $state, bool $approved): array
    {
        $seal = $state['seal'] ?? null;
        $mac = $state['seal_mac'] ?? null;
        if (!is_array($seal) || !is_string($mac) || !hash_equals($mac, DirectoryMergeManifest::authenticate($job, $seal))
            || ($approved && ($job['approved_merge'] ?? null) !== $mac)) {
            throw FileOperationStore::error();
        }
        return $seal;
    }

    public static function stale(): JobError
    {
        return new JobError('fm_merge_stale', DirectoryMergePlan::STALE, 409);
    }

    private function path(string $side, string $path): string
    {
        return $this->job[$side] . ($path === '' ? '' : '/' . $path);
    }

    private function inventoryEntry(int $index): array
    {
        $page = intdiv($index, self::SIZE);
        if ($this->inventoryPage !== $page) {
            $this->inventoryRows = FileOperationStore::copyPage($this->root, $this->job['id'], 'merge-inventory', $page)
                ?? throw FileOperationStore::error();
            $hash = $this->state['inventory_hashes'][$page] ?? null;
            if (!is_string($hash) || !hash_equals($hash, DirectoryMergeManifest::digestPage($this->inventoryRows))) {
                throw FileOperationStore::error();
            }
            $this->inventoryPage = $page;
        }
        return $this->inventoryRows[$index % self::SIZE] ?? throw FileOperationStore::error();
    }

    private function keepBoth(string $path, int $index): string
    {
        $base = basename($path);
        $extension = strrchr($base, '.');
        if ($extension === false) {
            throw FileOperationStore::error();
        }
        $parent = getParentRelativePath($path);
        $stem = substr($base, 0, -strlen($extension));
        // The ordinal is part of the final suffix so different planned rows cannot reserve the same alternate.
        for ($serial = 1; $serial <= 100; $serial++) {
            $suffix = ' (merge-' . $index . '-' . $serial . ')' . $extension;
            $prefix = substr($stem, 0, max(0, 180 - strlen($suffix)));
            while ($prefix !== '' && preg_match('//u', $prefix) !== 1) {
                $prefix = substr($prefix, 0, -1);
            }
            $leaf = rtrim($prefix) . $suffix;
            $relative = $parent === '' ? $leaf : $parent . '/' . $leaf;
            if (valid_media_name($leaf) && !$this->namedAlternateTaken($relative)) {
                return $relative;
            }
        }
        throw new JobError('fm_keep_both', t('نام آزاد برای نگهداری هر دو فایل پیدا نشد.'), 409);
    }

    private function namedAlternateTaken(string $path): bool
    {
        return managerEntry($this->path('source', $path), true) !== null
            || managerEntry($this->path('destination', $path), true) !== null;
    }

    private function hashes(array &$checks, ?array $source, ?array $target): bool
    {
        foreach (['source'=>$source, 'target'=>$target] as $side => $file) {
            if ($file === null || isset($checks[$side])) {
                continue;
            }
            $checks['cursor'] ??= [];
            $value = MediaInventory::hashStep($file, $checks['cursor'], $this->deadline);
            if ($value === null) {
                return false;
            }
            $checks[$side] = $value;
            unset($checks['cursor']);
        }
        return true;
    }
}
