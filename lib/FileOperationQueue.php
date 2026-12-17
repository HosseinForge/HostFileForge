<?php
declare(strict_types=1);

/** Persistent File Manager entry points shared by web, Worker and other writers. */
final class FileOperationQueue
{
    private const TERMINAL = ['completed', 'partially_completed', 'failed', 'cancelled'];
    private const PUBLIC_METRICS = ['total_bytes', 'committed_bytes', 'processed_bytes', 'verified_bytes', 'reprocessed_bytes',
        'checkpoint_count', 'current_file', 'current_offset', 'total_files', 'processed_files', 'fsync_ms',
        'copy_ms', 'verify_ms', 'journal_ms', 'peak_memory_bytes', 'lock_ms', 'failure_count',
        'inventory_ms', 'validation_ms', 'publication_ms', 'metadata_bytes', 'processed_entries', 'remaining_entries',
        'merged_directories', 'replaced_files', 'skipped_files', 'renamed_conflicts', 'type_conflicts',
        'inventory_entries', 'validation_entries', 'total_entries', 'copy_manifest_bytes', 'copy_receipt_bytes', 'peak_slice_ms',
        'merge_planned', 'merge_manifest_bytes', 'merge_plan_bytes', 'merge_plan_ms', 'moved_files', 'copied_files'];

    public static function enqueue(string $kind, ?string $source, ?string $destination, string $guard = '',
        string $csrf = '', ?string $trashId = null, ?string $requestId = null, bool $expiredOnly = false,
        ?array $expectedSnapshot = null, string $conflictPolicy = 'abort', string $previewToken = '',
        ?string $batchParent = null, ?array $expectedTarget = null, bool $streamDirectoryCopy = false): array
    {
        DirectoryMergePlan::requirePolicy($kind, $conflictPolicy);
        $fromPublic = in_array($kind, ['copy', 'move', 'trash'], true);
        $toPublic = in_array($kind, ['copy', 'move', 'restore'], true);
        if (!in_array($kind, ['copy', 'move', 'trash', 'restore', 'purge'], true)
            || $fromPublic !== ($source !== null) || ($kind !== 'restore' && $toPublic !== ($destination !== null))
            || (!$fromPublic) !== ($trashId !== null)) {
            throw new JobError('fm_invalid', 'نوع عملیات یا مسیر انتخابی معتبر نیست.', 400);
        }
        foreach ([$source, $destination] as $path) {
            if ($path !== null && FileManagerState::relative($path) === '') {
                throw new JobError('fm_invalid', 'ریشهٔ دانلود عضو قابل عملیات نیست.', 400);
            }
        }
        if ($requestId !== null && preg_match('/\A[a-zA-Z0-9._:-]{16,128}\z/D', $requestId) !== 1) {
            throw new JobError('fm_request_id', 'شناسهٔ درخواست معتبر نیست.', 400);
        }
        $request = [$kind, $source, $destination, $trashId];
        if ($conflictPolicy !== 'abort') {
            $request[] = $conflictPolicy;
        }
        $fingerprint = hash('sha256', serialize($request));
        $id = $requestId === null ? bin2hex(random_bytes(16)) : substr(hash('sha256', $requestId), 0, 32);
        self::runtime();
        $knownRoot = FileOperationStore::root();
        $existing = $knownRoot === null ? null : FileOperationStore::header($knownRoot, $id);
        if ($existing !== null) {
            return self::replay($existing, $fingerprint);
        }
        $approval = null;
        $inventoryMs = null;
        $streamRoot = null;
        if ($source !== null) {
            $entry = managerEntry($source);
            if ($guard !== '' && !hash_equals(managerGuard($source, FileManagerState::identity($entry), $csrf), $guard)) {
                throw new JobError('fm_stale', 'مبدأ از زمان نمایش تغییر کرده است. صفحه را تازه‌سازی کنید.', 409);
            }
            $sourceDirectory = ($entry['mode'] & 0170000) === 0040000;
            $mayStreamCopy = $sourceDirectory && $kind === 'copy' && $conflictPolicy === 'abort';
            if ($sourceDirectory && $conflictPolicy === 'abort' && ($kind === 'move' || ($mayStreamCopy && $streamDirectoryCopy))) {
                $streamRoot = [FileManagerState::identity($entry), $entry['ctime']];
            } elseif ($sourceDirectory || $conflictPolicy !== 'abort') {
                $started = hrtime(true);
                try {
                    $approval = FileOperationPayload::snapshot(fullPathFromRelative($source), true);
                } catch (JobError $failure) {
                    if (!$mayStreamCopy || $failure->reason !== 'fo_inventory_limit') {
                        throw $failure;
                    }
                    $streamRoot = [FileManagerState::identity($entry), $entry['ctime']];
                }
                $inventoryMs = round((hrtime(true) - $started) / 1e6, 3);
            }
        }
        $tree = LockManager::require('download-tree');
        try {
            $root = FileOperationStore::root(true);
            $existing = FileOperationStore::header($root, $id);
            if ($existing !== null) {
                return self::replay($existing, $fingerprint);
            }
            if (FileManagerState::pending() !== null) {
                throw new JobError('fm_recovery_required', 'ابتدا ژورنال عملیات مستقیم را بررسی کنید.', 409);
            }
            $headers = FileOperationStore::headers($root);
            $trash = $trashId === null ? null : self::requireTrash($root, $headers, $trashId);
            if ($batchParent !== null && ($headers[$batchParent]['type'] ?? null) !== 'bulk') {
                throw FileOperationStore::error();
            }
            if ($expiredOnly) {
                $days = FileOperationStore::retention($root);
                if ($kind !== 'purge' || $days === 0 || $trash['finished'] > time() - 86400 * $days) {
                    throw new JobError('fm_retention', 'این عضو مشمول سیاست پاک‌سازی خودکار نیست.', 409);
                }
            }
            if ($kind === 'restore' && $destination === null) {
                $destination = $trash['source'];
            }
            self::checkReservations($root, $batchParent === null ? $headers : array_diff_key($headers, [$batchParent=>true]),
                [$source, $destination], $trashId);
            Uploads::assertAvailable(...array_values(array_filter([$source, $destination], 'is_string')));
            if ($source !== null && $destination !== null && FileManagerState::overlap($source, $destination)) {
                throw new JobError('fm_overlap', 'مبدأ و مقصد روی یک شاخه تداخل دارند.', 409);
            }
            $entry = $fromPublic ? managerEntry($source) : FileOperationRunner::named($root . '/trash/' . $trashId);
            if ($entry === null || (!$fromPublic && !FileManagerState::matches($entry, $trash['published_identity']))) {
                throw new JobError('fm_trash_identity', 'هویت عضو سطل زباله قابل تأیید نیست.', 409);
            }
            $identity = FileManagerState::identity($entry);
            if ($streamRoot !== null && $streamRoot !== [$identity, $entry['ctime']]) {
                throw new JobError('fm_stale', 'پوشه در زمان تأیید عملیات تغییر کرد.', 409);
            }
            if ($expectedSnapshot !== null && MediaFiles::snapshot($entry) !== $expectedSnapshot) {
                throw MediaFiles::changed();
            }
            if ($guard !== '' && !hash_equals(managerGuard($source ?? '', $identity, $csrf), $guard)) {
                throw new JobError('fm_stale', 'مبدأ از زمان نمایش تغییر کرده است. صفحه را تازه‌سازی کنید.', 409);
            }
            if ($approval !== null && ($approval['entries'][0]['identity'] !== $identity
                || $approval['entries'][0]['ctime'] !== $entry['ctime'])) {
                throw new JobError('fm_stale', 'پوشه در زمان تأیید عملیات تغییر کرد.', 409);
            }
            $directory = $identity[2] === 0040000;
            $merge = null;
            if ($conflictPolicy !== 'abort') {
                if ($approval === null || $source === null || $destination === null) {
                    throw new JobError('fm_merge_target', 'ادغام به دو مسیر مجزا و موجود نیاز دارد.', 409);
                }
                $merge = DirectoryMergePlan::build($source, $destination, $kind, $conflictPolicy, $approval);
                $expected = DirectoryMergePlan::token($kind, $source, $destination, $conflictPolicy, $approval, $merge, $csrf);
                if (!hash_equals($expected, $previewToken)) {
                    throw new JobError('fm_merge_stale', DirectoryMergePlan::STALE, 409);
                }
            }
            $extra = $merge['rows'][0]['alternate'] ?? null;
            if ($extra !== null) {
                self::checkReservations($root, $headers, [$extra]);
                Uploads::assertAvailable($extra);
            }
            $targetParent = $destination !== null
                ? FileOperationRunner::targetParent($destination, $directory, false, $merge !== null)
                : FileOperationRunner::named($root . '/trash');
            if ($expectedTarget !== null && ($destination === null
                || !FileManagerState::matches(managerEntry(getParentRelativePath($destination)), $expectedTarget))) {
                throw new JobError('fm_parent_changed', t('fm.batchTargetChanged'), 409);
            }
            $cross = $entry['dev'] !== $targetParent['dev'];
            $transfer = $kind === 'copy' || ($cross && $kind !== 'purge');
            if ($cross && ($directory || $merge !== null)) {
                throw new JobError('fm_cross_volume', 'انتقال به فضای موقت خصوصی روی Volume مقصد نیاز دارد.', 422);
            }
            if ($directory && $kind !== 'purge' && $merge === null) {
                $publisher = new DirectoryPublication();
                if ($destination === null) {
                    $publisher->requireAt($root . '/trash');
                } else {
                    $publisher->requireTarget(fullPathFromRelative($destination));
                }
            }
            $stageBase = FileOperationStore::staging($root);
            $alternate = $transfer && FileOperationRunner::named($stageBase)['dev'] !== $targetParent['dev'];
            if ($alternate) {
                $stageBase = FileOperationStore::staging($root, true, true);
            }
            $stageEntry = $stageBase === null ? null : FileOperationRunner::named($stageBase);
            if ($transfer && ($stageEntry['dev'] ?? null) !== $targetParent['dev']) {
                throw new JobError('fm_cross_volume', 'انتقال به فضای موقت خصوصی روی Volume مقصد نیاز دارد.', 422);
            }
            if ((!$directory || $merge !== null) && $kind !== 'purge' && !function_exists('link')) {
                throw new JobError('fm_capability', 'انتشار بدون جایگزینی فایل در این محیط در دسترس نیست.', 422);
            }
            $history = [];
            if ($kind !== 'purge') {
                $history = (new FileManagerOperations(new ProgressManager()))->checkJobs($kind, $source ?? $destination,
                    $destination, $extra === null ? [] : [$extra]);
            }
            if ($kind === 'restore') {
                $history = FileOperationStore::detail($root, $trashId)['history'];
            }
            if ($batchParent !== null && $kind === 'trash') {
                $outstanding = count(array_filter($headers, static fn(array $header): bool =>
                    isset($header['batch_parent']) && $header['type'] === 'trash'));
                FileOperationStore::requireBatchTrashRoom($root, $outstanding);
            }
            self::makeRoom($root, $headers, $trashId !== null);
            $now = time();
            $header = ['version' => 1, 'id' => $id, 'type' => $kind, 'source' => $source, 'destination' => $destination,
                'trash_id' => $trashId, 'fingerprint' => $fingerprint, 'state' => 'queued', 'phase' => 'prepare',
                'directory' => $directory, 'created' => $now, 'updated' => $now, 'attempts' => 0,
                'total_bytes' => $directory ? null : $entry['size'], 'total_files' => $directory ? null : 1,
                'reason' => null, 'committed_bytes' => 0, 'verified_bytes' => 0];
            if ($batchParent !== null) {
                $header['batch_parent'] = $batchParent;
            }
            if ($trash !== null) {
                $header['trash_source'] = $trash['source'];
            }
            if ($expiredOnly) {
                $header['auto_purge'] = true;
            }
            $detail = ['version' => 1, 'id' => $id, 'initial_identity' => $identity, 'initial_ctime' => $entry['ctime'],
                'copy_payload' => $transfer, 'target_device' => $targetParent['dev'], 'history' => $history,
                'alternate_stage' => $alternate, 'stage_base_identity' => $stageEntry === null ? null : FileManagerState::identity($stageEntry)];
            if ($expectedTarget !== null) {
                $detail['batch_target'] = $expectedTarget;
            }
            if (isset($publisher)) {
                $detail['directory_mode'] = $publisher->mode();
            }
            if ($approval !== null) {
                $detail['snapshot'] = $approval;
                $header['inventory_ms'] = $inventoryMs;
            }
            if ($streamRoot !== null && $source !== null) {
                $header['phase'] = $kind === 'copy' ? 'scan_copy' : 'scan_move';
                $detail[$kind === 'copy' ? 'stream_copy' : 'stream_move'] = true;
                if ($inventoryMs !== null) {
                    $header['inventory_ms'] = $inventoryMs;
                }
                $detail['source_parent'] = FileManagerState::identity(managerEntry(getParentRelativePath($source)));
                $detail['target_parent'] = FileManagerState::identity($targetParent);
            }
            if ($merge !== null) {
                $header['phase'] = 'merge';
                $header['conflict_policy'] = $conflictPolicy;
                $header['total_bytes'] = $approval['bytes'];
                $header['total_files'] = $approval['files'];
                if ($extra !== null) {
                    $header['paths'] = [$source, $destination, $extra];
                }
                $detail['merge'] = $merge + ['root_parent' => FileManagerState::identity($targetParent)];
            }
            // Detail is inert until its header is durably published.
            FileOperationStore::saveDetail($root, $detail);
            FileOperationStore::saveHeader($root, $header);
            self::audit($header, 'enqueued');
            return self::publicJob($header);
        } finally {
            LockManager::release($tree);
        }
    }

    public static function preview(string $kind, string $source, string $destination, string $policy, string $csrf,
        ?string $requestId = null, string $guard = '', bool $background = false): array
    {
        DirectoryMergePlan::requirePolicy($kind, $policy);
        self::runtime();
        $root = $requestId === null ? null : FileOperationStore::root();
        if ($background && $requestId === null) {
            throw new JobError('fm_request_id', t('شناسهٔ درخواست معتبر نیست.'), 400);
        }
        if ($requestId !== null && ($background || ($root !== null && FileOperationStore::header($root, self::mergeId($requestId)) !== null))) {
            return self::preparing(self::prepareMerge($kind, $source, $destination, $policy, $csrf, $requestId, $guard));
        }
        $tree = LockManager::require('download-tree');
        try {
            FileManagerState::relative($source);
            FileManagerState::relative($destination);
            self::assertAvailable($source, $destination);
            (new FileManagerOperations(new ProgressManager()))->checkJobs($kind, $source, $destination);
            $snapshot = FileOperationPayload::snapshot(fullPathFromRelative($source), true);
            $plan = DirectoryMergePlan::build($source, $destination, $kind, $policy, $snapshot);
            return ['preview_state' => 'ready', 'summary' => $plan['summary'], 'preview_token' =>
                DirectoryMergePlan::token($kind, $source, $destination, $policy, $snapshot, $plan, $csrf)];
        } catch (JobError $failure) {
            if ($failure->reason !== 'fo_inventory_limit') {
                throw $failure;
            }
            if ($requestId === null || $policy === 'abort') {
                return ['preview_state' => 'incomplete', 'reason' => $failure->reason,
                    'message' => t('پیش‌نمایش در محدودهٔ فعلی کامل نشد. هیچ مجوز جایگزینی صادر نشد.')];
            }
        } finally {
            LockManager::release($tree);
        }
        return self::preparing(self::prepareMerge($kind, $source, $destination, $policy, $csrf, $requestId, $guard));
    }

    private static function preparing(array $job): array
    {
        return ['preview_state'=>'preparing', 'operation_id'=>$job['id'], 'message'=>t('fm.mergePreparing')];
    }

    private static function mergeId(string $requestId): string
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $requestId) !== 1) {
            throw new JobError('fm_request_id', t('شناسهٔ درخواست معتبر نیست.'), 400);
        }
        return substr(hash('sha256', 'large-merge:' . $requestId), 0, 32);
    }

    public static function prepareMerge(string $kind, string $source, string $destination, string $policy,
        string $csrf, string $requestId, string $guard = ''): array
    {
        DirectoryMergePlan::requirePolicy($kind, $policy);
        if (!in_array($kind, ['copy','move'], true) || $csrf === '' || $policy === 'abort'
            || FileManagerState::relative($source) === '' || FileManagerState::relative($destination) === ''
            || FileManagerState::overlap($source, $destination)) {
            throw new JobError('fm_merge_target', t('ادغام به دو مسیر مجزا و موجود نیاز دارد.'), 409);
        }
        $id = self::mergeId($requestId);
        $owner = hash_hmac('sha256', 'large-merge-owner:' . $id, $csrf);
        $fingerprint = hash('sha256', serialize(['large-merge-v1',$kind,$source,$destination,$policy]));
        self::runtime();
        $tree = LockManager::require('download-tree');
        try {
            $root = FileOperationStore::root(true);
            $found = FileOperationStore::header($root, $id);
            if ($found !== null) {
                $detail = FileOperationStore::detail($root, $id);
                if (($detail['stream_merge']['owner'] ?? null) !== $owner) {
                    throw DirectoryMergeWorkflow::stale();
                }
                return self::replay($found, $fingerprint);
            }
            if (FileManagerState::pending() !== null) {
                throw new JobError('fm_recovery_required', t('ابتدا ژورنال عملیات مستقیم را بررسی کنید.'), 409);
            }
            $headers = FileOperationStore::headers($root);
            self::checkReservations($root, $headers, [$source,$destination]);
            Uploads::assertAvailable($source,$destination);
            $from = managerEntry($source);
            $to = managerEntry($destination);
            $identity = FileManagerState::identity($from);
            if ($guard !== '' && !hash_equals(managerGuard($source, $identity, $csrf), $guard)) {
                throw DirectoryMergeWorkflow::stale();
            }
            if ($identity[2] !== DirectoryMergePlan::DIRECTORY || ($to['mode'] & 0170000) !== DirectoryMergePlan::DIRECTORY
                || $from['dev'] !== $to['dev'] || !function_exists('link')) {
                throw new JobError('fm_merge_target', t('fm.mergeFoldersOnly'), 422);
            }
            if (PHP_INT_SIZE !== 8 || ($kind === 'copy' && !function_exists('fsync'))) {
                throw new JobError('fo_runtime', t('کپی پایدار به PHP ۶۴ بیتی و fsync نیاز دارد.'), 503);
            }
            $parent = FileOperationRunner::targetParent($destination, true, false, true);
            $needsStage = $kind === 'copy' || in_array($policy, ['merge_overwrite','merge_newer'], true);
            $stage = $needsStage ? FileOperationRunner::named(FileOperationStore::staging($root)) : null;
            $alternate = $stage !== null && $stage['dev'] !== $to['dev'];
            if ($alternate) {
                $stage = FileOperationRunner::named(FileOperationStore::staging($root, true, true));
            }
            if ($needsStage && ($stage['dev'] ?? null) !== $to['dev']) {
                throw new JobError('fm_cross_volume', t('انتقال به فضای موقت خصوصی روی Volume مقصد نیاز دارد.'), 422);
            }
            $history = (new FileManagerOperations(new ProgressManager()))->checkJobs($kind, $source, $destination);
            self::makeRoom($root, $headers, false);
            $now = time();
            $header = ['version'=>1,'id'=>$id,'type'=>$kind,'source'=>$source,'destination'=>$destination,
                'trash_id'=>null,'fingerprint'=>$fingerprint,'state'=>'queued','phase'=>'merge_scan',
                'directory'=>true,'created'=>$now,'updated'=>$now,'attempts'=>0,'total_bytes'=>null,'total_files'=>null,
                'reason'=>null,'committed_bytes'=>0,'verified_bytes'=>0,'conflict_policy'=>$policy,'large_merge'=>true];
            $detail = ['version'=>1,'id'=>$id,'initial_identity'=>$identity,'initial_ctime'=>$from['ctime'],
                'copy_payload'=>$kind === 'copy','target_device'=>$to['dev'],'history'=>$history,
                'alternate_stage'=>$alternate,'stage_base_identity'=>$stage === null ? null : FileManagerState::identity($stage),
                'stream_merge'=>['version'=>1,'owner'=>$owner,'target'=>DirectoryMergePlan::stamp($to),'needs_stage'=>$needsStage,
                    'parent'=>FileManagerState::identity($parent),'source_parent'=>FileManagerState::identity(managerEntry(getParentRelativePath($source)))]];
            FileOperationStore::saveDetail($root, $detail);
            FileOperationStore::saveHeader($root, $header);
            self::audit($header, 'enqueued');
            return self::publicJob($header);
        } finally {
            LockManager::release($tree);
        }
    }

    public static function mergeReview(string $id, string $csrf, int $page = 1): array
    {
        $root = FileOperationStore::root();
        $job = $root === null ? null : FileOperationStore::header($root, $id);
        if ($job === null || $job['phase'] !== 'merge_approval' || $job['state'] !== 'awaiting_approval') {
            throw DirectoryMergeWorkflow::stale();
        }
        $state = FileOperationStore::detail($root, $id)['stream_merge'];
        $seal = self::reviewSeal($job, $state, $csrf);
        $manifest = new DirectoryMergeManifest($root, $id, $seal);
        $pages = (int)ceil($manifest->count() / 20);
        $page = min($pages, max(1, $page));
        $rows = [];
        for ($index = ($page - 1) * 20; $index < min($manifest->count(), $page * 20); $index++) {
            $record = $manifest->get($index);
            $rows[] = ['source'=>$record['entry']['path'],'target'=>$record['row']['target'],'action'=>$record['row']['action']];
        }
        return ['summary'=>$seal['summary'],'token'=>$seal['summary']['conflict'] === 0 ? self::approvalToken($job, $state, $csrf) : null,
            'page'=>$page,'pages'=>$pages,'rows'=>$rows,'expires'=>$seal['expires']];
    }

    public static function approveMerge(string $id, string $csrf, string $token, bool $replace): array
    {
        self::runtime();
        $lock = LockManager::require(self::jobLock($id));
        try {
            $root = FileOperationStore::root();
            $job = $root === null ? null : FileOperationStore::header($root, $id);
            if ($job === null || !($job['large_merge'] ?? false)) {
                throw DirectoryMergeWorkflow::stale();
            }
            $detail = FileOperationStore::detail($root, $id);
            $state = $detail['stream_merge'];
            $seal = self::reviewSeal($job, $state, $csrf, isset($job['approved_merge']));
            if (!hash_equals(self::approvalToken($job, $state, $csrf), $token)
                || ($seal['summary']['replace'] > 0 && !$replace) || $seal['summary']['conflict'] > 0) {
                throw DirectoryMergeWorkflow::stale();
            }
            if (isset($job['approved_merge'])) {
                return self::publicJob($job);
            }
            if ($job['phase'] !== 'merge_approval' || $job['state'] !== 'awaiting_approval'
                || FileOperationStore::commandRequest($root, $id) !== null) {
                throw DirectoryMergeWorkflow::stale();
            }
            $tree = LockManager::require('download-tree');
            try {
                $from = managerEntry($job['source']);
                $to = managerEntry($job['destination']);
                if (FileManagerState::identity($from) !== $detail['initial_identity'] || $from['ctime'] !== $detail['initial_ctime']
                    || DirectoryMergePlan::stamp($to) !== $state['target']) {
                    throw DirectoryMergeWorkflow::stale();
                }
                self::assertAvailableExcept($id,$job['source'],$job['destination']);
                $job['approved_merge'] = $state['seal_mac'];
                $job['state'] = 'queued';
                $job['phase'] = 'merge_validate';
                $job['updated'] = time();
                self::remember($job, 'merge_approved');
                FileOperationStore::saveHeader($root, $job);
                self::audit($job, 'merge_approved');
                return self::publicJob($job);
            } finally {
                LockManager::release($tree);
            }
        } finally {
            LockManager::release($lock);
        }
    }

    private static function approvalToken(array $job, array $state, string $csrf): string
    {
        return hash_hmac('sha256', 'large-merge-approval:' . $job['id'] . ':' . $state['seal_mac'], $csrf);
    }

    private static function reviewSeal(array $job, array $state, string $csrf, bool $approved = false): array
    {
        if ($csrf === '' || !hash_equals($state['owner'], hash_hmac('sha256', 'large-merge-owner:' . $job['id'], $csrf))) {
            throw DirectoryMergeWorkflow::stale();
        }
        $seal = DirectoryMergeWorkflow::seal($job, $state, $approved);
        if ($seal['expires'] <= time()) {
            throw DirectoryMergeWorkflow::stale();
        }
        return $seal;
    }

    private static function replay(array $existing, string $fingerprint): array
    {
        if (!hash_equals($existing['fingerprint'], $fingerprint)) {
            throw new JobError('fm_request_reused', 'شناسهٔ درخواست قبلاً برای ورودی دیگری ثبت شده است.', 409);
        }
        return self::publicJob($existing);
    }

    public static function enqueueBatch(string $kind, array $items, string $target, string $csrf, string $requestId): array
    {
        if (!in_array($kind, ['copy','move','trash'], true) || !preg_match('/\A[a-f0-9]{32}\z/D', $requestId)
            || $items === [] || count($items) > FileOperationBatch::MAX_ITEMS) {
            throw new JobError('fm_batch', t('نوع عملیات گروهی معتبر نیست.'), 422);
        }
        self::runtime();
        $tree = LockManager::require('download-tree');
        try {
            return self::publicJob(FileOperationBatch::submit($kind, $items, $target, $csrf, $requestId));
        } finally {
            LockManager::release($tree);
        }
    }

    /** Called under download-tree immediately before publishing a parent header. */
    public static function admitBatch(string $root): void
    {
        $headers = FileOperationStore::headers($root);
        FileOperationBatch::requireRunnerCapacity($headers);
        self::makeRoom($root, $headers, false);
    }

    public static function batchResults(string $id, int $page): array
    {
        self::runtime();
        $root = FileOperationStore::root();
        $header = $root === null ? null : FileOperationStore::header($root, $id);
        if ($header === null || $header['type'] !== 'bulk') {
            throw new JobError('fm_operation_missing', t('عملیات پیدا نشد.'), 404);
        }
        return FileOperationBatch::results($root, $id, $page);
    }

    public static function enqueueMedia(string $kind, array $task, array $paths, string $requestId): array
    {
        if (!in_array($kind, MediaLibraryJobs::TYPES, true) || !preg_match('/\A[a-f0-9]{32}\z/D', $requestId)
            || count($paths) > 200 || strlen(json_encode($paths, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 12000) {
            throw new JobError('media_limit', 'تعداد یا طول مسیرهای عملیات از حد مجاز بیشتر است.', 422);
        }
        self::runtime();
        $fingerprint = hash('sha256', serialize([$kind, $task, $paths]));
        $id = substr(hash('sha256', 'media:' . $requestId), 0, 32);
        $tree = LockManager::require('download-tree');
        try {
            $root = FileOperationStore::root(true);
            $existing = FileOperationStore::header($root, $id);
            if ($existing !== null) {
                return self::replay($existing, $fingerprint);
            }
            $headers = FileOperationStore::headers($root);
            if ($paths !== [] && FileManagerState::pending() !== null) {
                throw new JobError('fm_recovery_required', 'ابتدا عملیات مستقیم در انتظار بازیابی را بررسی کنید.', 409);
            }
            self::checkReservations($root, $headers, $paths);
            Uploads::assertAvailable(...$paths);
            if ($paths !== []) {
                $operations = new FileManagerOperations(new ProgressManager());
                $operations->checkJobs('copy', $paths[0], null, array_slice($paths, 1));
            }
            self::makeRoom($root, $headers, false);
            $now = time();
            $header = ['version' => 1, 'id' => $id, 'type' => $kind, 'source' => null, 'destination' => null,
                'paths' => $paths, 'trash_id' => null, 'fingerprint' => $fingerprint, 'state' => 'queued',
                'phase' => 'prepare', 'directory' => false, 'created' => $now, 'updated' => $now, 'attempts' => 0,
                'total_bytes' => null, 'total_files' => null, 'reason' => null, 'committed_bytes' => 0, 'verified_bytes' => 0];
            FileOperationStore::saveMedia($root, $id, $task);
            FileOperationStore::saveHeader($root, $header);
            self::audit($header, 'enqueued');
            return self::publicJob($header);
        } finally {
            LockManager::release($tree);
        }
    }

    public static function status(string $id): array
    {
        FileOperationStore::id($id);
        $root = FileOperationStore::root();
        $header = $root === null ? null : FileOperationStore::header($root, $id);
        if ($header === null) {
            throw new JobError('fm_operation_missing', 'عملیات پیدا نشد.', 404);
        }
        return self::publicJob($header);
    }

    /** Call under the shared or exclusive download-tree lock before an application writes a path. */
    public static function assertAvailable(string ...$paths): void
    {
        self::assertAvailableExcept(null, ...$paths);
    }

    public static function assertAvailableExcept(?string $owner, string ...$paths): void
    {
        Uploads::assertAvailable(...$paths);
        $root = FileOperationStore::root();
        if ($root !== null) {
            $headers = FileOperationStore::headers($root);
            if ($owner !== null) {
                unset($headers[$owner]);
            }
            self::checkReservations($root, $headers, $paths);
        }
    }

    private static function checkReservations(string $root, array $headers, array $paths, ?string $trashId = null): void
    {
        foreach ($headers as $header) {
            if (self::terminal($header)) {
                continue;
            }
            if ($trashId !== null && $header['trash_id'] === $trashId) {
                throw new JobError('fm_trash_busy', 'این عضو سطل زباله به عملیات فعالی اختصاص دارد.', 409);
            }
            if ($header['type'] === 'bulk') {
                self::runtime();
            }
            $reservedPaths = $header['type'] === 'bulk' ? FileOperationBatch::reservedPaths($root, $header['id'])
                : ($header['paths'] ?? [$header['source'], $header['destination']]);
            foreach ($reservedPaths as $reserved) {
                foreach ($paths as $path) {
                    if ($path !== null && $reserved !== null && FileManagerState::overlap($path, $reserved)) {
                        throw new JobError('destination_busy', 'مسیر با رزرو یک عملیات فایل تداخل دارد.', 409);
                    }
                }
            }
        }
    }

    private static function makeRoom(string $root, array $headers, bool $consumesTrash): void
    {
        $active = 0;
        $prunable = [];
        $emergency = [];
        $inUse = [];
        foreach ($headers as $header) {
            if (!self::terminal($header) && $header['trash_id'] !== null) {
                $inUse[$header['trash_id']] = true;
            }
        }
        foreach ($headers as $header) {
            if (!self::terminal($header)) {
                $active++;
            } elseif (!isset($header['batch_parent']) && !isset($inUse[$header['id']])
                && ($header['type'] !== 'trash' || $header['state'] !== 'completed' || isset($header['consumed_by']))
                && $header['updated'] < time() - 86400) {
                $prunable[] = $header;
            } elseif ($consumesTrash && $header['state'] === 'completed' && in_array($header['type'], ['restore', 'purge'], true)) {
                $emergency[] = $header;
            }
        }
        if ($active >= FileOperationStore::ACTIVE_LIMIT) {
            throw new JobError('fm_queue_full', 'صف عملیات فعال پر است.', 429);
        }
        if (count($headers) < FileOperationStore::HISTORY_LIMIT - ($consumesTrash ? 0 : 8)) {
            return;
        }
        $prunable = $prunable === [] ? $emergency : $prunable;
        usort($prunable, static fn(array $a, array $b): int => $a['updated'] <=> $b['updated']);
        // Leave an emergency slot for restoring/purging a full Trash.
        if ($prunable === []) {
            throw new JobError('fm_history_full', 'ظرفیت تاریخچهٔ خصوصی پر است. گزارش و ظرفیت ذخیره‌سازی را بررسی کنید.', 429);
        }
        FileOperationStore::prune($root, $prunable[0]['id']);
    }

    private static function requireTrash(string $root, array $headers, string $id): array
    {
        $trash = $headers[FileOperationStore::id($id)] ?? FileOperationStore::header($root, $id);
        if ($trash === null || $trash['type'] !== 'trash' || $trash['state'] !== 'completed'
            || isset($trash['consumed_by']) || !isset($trash['published_identity'])) {
            throw new JobError('fm_trash_missing', 'عضو قابل دسترس سطل زباله پیدا نشد.', 404);
        }
        return $trash;
    }

    public static function overview(bool $includeTrash = true, bool $includeCommands = false): array
    {
        $root = FileOperationStore::root();
        if ($root === null) {
            return ['jobs' => [], 'trash' => [], 'retention_days' => 0, 'worker_busy' => false];
        }
        require_once dirname(__DIR__) . '/downloadFileManager/lib/functions.php';
        $headers = FileOperationStore::headers($root);
        $days = FileOperationStore::retention($root);
        $busy = [];
        if ($includeTrash) {
            foreach ($headers as $header) {
                if (!self::terminal($header) && $header['trash_id'] !== null) {
                    $busy[$header['trash_id']] = true;
                }
            }
        }
        $trash = [];
        foreach ($includeTrash ? ($headers + FileOperationStore::batchTrash($root)) : [] as $h) {
            if ($h['type'] !== 'trash' || $h['state'] !== 'completed' || isset($h['consumed_by'])) {
                continue;
            }
            try {
                $valid = FileManagerState::matches(FileOperationRunner::named($root . '/trash/' . $h['id']), $h['published_identity']);
            } catch (JobError $error) {
                $valid = false;
            }
            $trash[] = ['id' => $h['id'], 'source' => $h['source'], 'size' => $h['total_bytes'],
                'deleted_at' => self::iso($h['finished']), 'directory' => $h['directory'],
                'busy' => isset($busy[$h['id']]), 'integrity_status' => $valid ? 'verified_identity' : 'review',
                'eligible' => $valid && !isset($busy[$h['id']]) && $days > 0 && $h['finished'] <= time() - 86400 * $days];
        }
        usort($headers, static fn(array $a, array $b): int => [$b['created'], $b['id']] <=> [$a['created'], $a['id']]);
        usort($trash, static fn(array $a, array $b): int => [$b['deleted_at'], $b['id']] <=> [$a['deleted_at'], $a['id']]);
        $slot = LockManager::acquire('file-operation-runner');
        $workerBusy = $slot === null;
        LockManager::release($slot);
        $jobs = array_map(static function (array $header) use ($root, $includeCommands): array {
            $job = self::publicJob($header);
            if ($includeCommands && in_array($job['state'], ['queued','running','retry_wait'], true)) {
                try {
                    $job['pending_command'] = FileOperationStore::commandRequest($root, $job['id']);
                } catch (JobError $failure) {
                    $job['pending_command'] = 'unknown';
                }
            }
            return $job;
        }, $headers);
        return ['jobs' => $jobs, 'trash' => $trash,
            'retention_days' => $days, 'worker_busy' => $workerBusy];
    }

    public static function setRetention(int $days): void
    {
        if ($days < 0 || $days > 365) {
            throw new JobError('fm_retention', 'بازهٔ نگهداری از صفر تا ۳۶۵ روز است.', 400);
        }
        $tree = LockManager::require('download-tree');
        try {
            FileOperationStore::retention(FileOperationStore::root(true), $days);
        } finally {
            LockManager::release($tree);
        }
    }

    public static function eligibleTrash(): array
    {
        return array_values(array_filter(self::overview()['trash'], static fn(array $item): bool => $item['eligible']));
    }

    public static function scheduleRetention(): void
    {
        $root = FileOperationStore::root();
        if ($root === null || FileOperationStore::retention($root) === 0) {
            return;
        }
        $overview = self::overview();
        $dismissed = [];
        foreach ($overview['jobs'] as $job) {
            if (($job['auto_purge'] ?? false) && $job['state'] === 'cancelled' && $job['reason'] !== 'fm_retention_revised') {
                $dismissed[$job['trash_id']] = true;
            }
        }
        $eligible = array_filter($overview['trash'], static fn(array $item): bool => $item['eligible'] && !isset($dismissed[$item['id']]));
        foreach (array_slice($eligible, 0, 2) as $item) {
            try {
                self::enqueue('purge', null, null, trashId: $item['id'], expiredOnly: true);
            } catch (JobError $failure) {
                if (!in_array($failure->reason, ['busy', 'fm_retention', 'fm_trash_busy', 'fm_trash_missing',
                    'fm_queue_full', 'fm_history_full'], true)) {
                    throw $failure;
                }
            }
        }
    }

    public static function control(string $id, string $command, ?string $heldParent = null): array
    {
        FileOperationStore::id($id);
        $covered = $heldParent !== null && self::jobLock($heldParent) === self::jobLock($id);
        $lock = $covered ? null : LockManager::acquire(self::jobLock($id));
        if (!$covered && $lock === null && in_array($command, ['pause', 'cancel'], true)) {
            $control = LockManager::require(self::jobLock($id, true));
            try {
                $root = FileOperationStore::root();
                $h = $root === null ? null : FileOperationStore::header($root, $id);
                if ($h === null || !in_array($h['state'], ['queued', 'running', 'retry_wait'], true)
                    || ($h['type'] === 'bulk' && $command === 'pause')) {
                    throw new JobError('fm_operation_transition', 'این فرمان در وضعیت فعلی مجاز نیست.', 409);
                }
                if ($command === 'cancel' && !in_array($h['phase'], ['prepare', 'inventory', 'scan_move', 'scan_copy', 'transfer_copy', 'validate_copy', 'transfer', 'ready', 'merge',
                    'merge_scan', 'merge_plan', 'merge_approval', 'merge_validate'], true)) {
                    throw new JobError('fm_cancel_committed', 'انتشار یا حذف آغاز شده است. وضعیت را با بازیابی همان عملیات بررسی کنید.', 409);
                }
                $accepted = FileOperationStore::commandRequest($root, $id, $command);
                self::audit($h, $accepted . '_requested');
                return array_replace(self::publicJob($h), [$accepted . '_requested' => true]);
            } finally {
                LockManager::release($control);
            }
        }
        if (!$covered && $lock === null) {
            throw new JobError('busy', 'گام فعال را پس از ثبت نقطهٔ ادامه دوباره بررسی کنید.', 409);
        }
        try {
            $root = FileOperationStore::root();
            $h = $root === null ? null : FileOperationStore::header($root, $id);
            if ($h === null || ($covered && ($h['batch_parent'] ?? null) !== $heldParent)) {
                throw new JobError('fm_operation_missing', 'عملیات پیدا نشد.', 404);
            }
            if ($h['type'] === 'bulk') {
                self::runtime();
                $tree = LockManager::require('download-tree');
                try {
                    return self::publicJob(FileOperationBatch::control($root, $h, $command, FileOperationStore::headers($root)));
                } finally {
                    LockManager::release($tree);
                }
            }
            $state = match ($command) {
                'pause' => in_array($h['state'], ['queued', 'running', 'retry_wait', 'paused'], true) ? 'paused' : null,
                'resume' => in_array($h['state'], ['paused', 'queued'], true) ? 'queued' : null,
                'retry' => in_array($h['state'], ['retry_wait', 'recovery_required', 'queued'], true) ? 'queued' : null,
                'cancel' => !self::terminal($h) ? 'queued' : ($h['state'] === 'cancelled' ? 'cancelled' : null),
                default => null,
            };
            if ($state === null) {
                throw new JobError('fm_operation_transition', 'این فرمان در وضعیت فعلی مجاز نیست.', 409);
            }
            if ($command === 'cancel' && !self::terminal($h) && in_array($h['type'], MediaLibraryJobs::TYPES, true)) {
                if (in_array($h['phase'], ['publishing', 'published', 'history'], true)) {
                    throw new JobError('fm_cancel_committed', 'انتشار آغاز شده است. عملیات را بازیابی کنید.', 409);
                }
                $h['cancel_requested'] = true;
            } elseif ($command === 'cancel' && !self::terminal($h)) {
                if (!in_array($h['phase'], ['prepare', 'inventory', 'scan_move', 'scan_copy', 'transfer_copy', 'validate_copy', 'transfer', 'ready', 'merge',
                    'merge_scan', 'merge_plan', 'merge_approval', 'merge_validate'], true)
                    && !($h['cancel_requested'] ?? false)) {
                    if ($h['phase'] !== 'publishing') {
                        throw new JobError('fm_cancel_committed', 'انتشار یا حذف آغاز شده است. وضعیت واقعی را از مسیر بازیابی تکمیل کنید.', 409);
                    }
                    self::runtime();
                    FileOperationRunner::cancelUnpublished($root, $h);
                }
                $h['cancel_requested'] = true;
                if (in_array($h['phase'], ['prepare', 'inventory', 'scan_move'], true)) {
                    $h['phase'] = 'done';
                    $h['finished'] = time();
                    $state = 'cancelled';
                }
            }
            if ($command === 'retry') {
                $h['failure_count'] = 0;
                $h['new_attempt'] = true;
            }
            $h['state'] = $state;
            $h['updated'] = time();
            $h['reason'] = null;
            self::remember($h, $command);
            unset($h['retry_at']);
            $control = LockManager::require(self::jobLock($id, true));
            try {
                FileOperationStore::saveHeader($root, $h);
                FileOperationStore::commandRequest($root, $id, false);
            } finally {
                LockManager::release($control);
            }
            self::audit($h, $command);
            return self::publicJob($h);
        } finally {
            LockManager::release($lock);
        }
    }

    public static function step(?string $id = null, ?float $deadline = null, ?Closure $fault = null): ?array
    {
        if ($id !== null) {
            FileOperationStore::id($id);
        }
        $deadline = min($deadline ?? (microtime(true) + 4), microtime(true) + 4);
        $root = FileOperationStore::root();
        if ($root === null || microtime(true) >= $deadline) {
            return null;
        }
        $slot = LockManager::acquire('file-operation-runner');
        if ($slot === null) {
            return null;
        }
        try {
            $headers = $id === null ? FileOperationStore::headers($root) : [FileOperationStore::header($root, $id)];
            $headers = array_filter($headers, self::runnable(...));
            uasort($headers, static fn(array $a, array $b): int => [$a['updated'], $a['slices'] ?? 0, $a['id']]
                <=> [$b['updated'], $b['slices'] ?? 0, $b['id']]);
            foreach ($headers as $candidate) {
                if (microtime(true) >= $deadline) {
                    return null;
                }
                $lock = LockManager::acquire(self::jobLock($candidate['id']));
                if ($lock === null) {
                    continue;
                }
                try {
                    $header = FileOperationStore::header($root, $candidate['id']);
                    if (self::runnable($header) && microtime(true) < $deadline) {
                        self::runtime();
                        if (microtime(true) >= $deadline) {
                            return null;
                        }
                        if ($header['type'] === 'bulk') {
                            return self::publicJob(FileOperationBatch::run($root, $header, $deadline, $fault));
                        }
                        if (in_array($header['type'], MediaLibraryJobs::TYPES, true)) {
                            return self::publicJob(MediaLibraryJobs::run($root, $header, $deadline, $fault));
                        }
                        return self::publicJob((new FileOperationRunner($root, $deadline, $fault))->run($header));
                    }
                } finally {
                    LockManager::release($lock);
                }
            }
            return null;
        } finally {
            LockManager::release($slot);
        }
    }

    public static function terminal(array $h): bool
    {
        return in_array($h['state'], self::TERMINAL, true);
    }

    private static function runnable(?array $header): bool
    {
        return $header !== null && ((in_array($header['state'], ['queued', 'running', 'retry_wait'], true)
            && ($header['retry_at'] ?? 0) <= time()) || ($header['state'] === 'awaiting_approval'
                && ($header['preview_expires'] ?? PHP_INT_MAX) <= time()));
    }

    private static function publicJob(array $h): array
    {
        $public = array_intersect_key($h, array_flip(array_merge(self::PUBLIC_METRICS, ['id', 'type', 'source',
            'destination', 'state', 'phase', 'reason', 'attempts', 'trash_id', 'trash_source', 'directory', 'cancel_requested',
            'recovery_history', 'successful_items', 'failed_items', 'auto_purge', 'conflict_policy', 'batch_kind', 'large_merge', 'preview_expires'])));
        foreach (['created', 'updated', 'started', 'finished', 'heartbeat', 'retry_at'] as $name) {
            $public[$name === 'retry_at' ? $name : $name . '_at'] = self::iso($h[$name] ?? null);
        }
        $public['bytes'] = $h['state'] === 'completed' ? $h['total_bytes'] : ($h['committed_bytes'] ?? 0);
        $public['successful_files'] = $h['batch_completed'] ?? $h['media_successful'] ?? ($h['state'] === 'completed' ? $h['total_files'] : null);
        $public['failed_files'] = $h['batch_failed'] ?? $h['media_failed'] ?? null;
        $public['publication_exists'] = isset($h['published_identity']);
        return $public;
    }

    private static function iso(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('c', $timestamp);
    }

    public static function jobLock(string $id, bool $control = false): string
    {
        return ($control ? 'file-operation-control-' : 'file-operation-job-') . substr(FileOperationStore::id($id), 0, 2);
    }

    public static function audit(array $h, string $event): void
    {
        FileManagerState::auditOutcome(['id' => $h['id'], 'action' => $h['type'], 'source' => $h['source'],
            'destination' => $h['destination'], 'started_at' => $h['created']],
            ['event' => $event, 'status' => $h['state'], 'phase' => $h['phase'], 'reason' => $h['reason'],
                'attempts' => $h['attempts'], 'updated_at' => $h['updated']]);
    }

    public static function remember(array &$h, string $action): void
    {
        $entries = $h['recovery_history'] ?? [];
        $entries[] = ['at' => self::iso(time()), 'action' => $action, 'state' => $h['state'],
            'phase' => $h['phase'], 'reason' => $h['reason']];
        $h['recovery_history'] = array_slice($entries, -12);
    }

    private static function runtime(): void
    {
        if (!defined('DOWNLOAD_DIR')) {
            define('DOWNLOAD_DIR', StorageInitializer::ensureRole('download'));
        }
        require_once dirname(__DIR__) . '/downloadFileManager/lib/functions.php';
        require_once dirname(__DIR__) . '/downloadFileManager/lib/Operations.php';
    }
}
