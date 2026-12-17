<?php
declare(strict_types=1);

final class FileManagerBatch
{
    public const MAX_ITEMS = 8;

    public static function run(string $action, string $items, string $target, string $csrf,
        bool $queued = false, string $requestId = '', string $policy = 'abort', bool $preview = false, bool $durable = false, bool $backgroundPreview = false): array
    {
        $action = substr($action, 5);
        if (!in_array($action, ['copy','move','delete'], true)) {
            throw new JobError('fm_batch', t('نوع عملیات گروهی معتبر نیست.'), 400);
        }
        DirectoryMergePlan::requirePolicy($action, $policy);
        if ($durable && ($policy !== 'abort' || $preview)) {
            throw new JobError('fm_conflict_policy', t('fm.batchNoReplace'), 422);
        }
        $queued = $queued || $action === 'delete' || $policy !== 'abort';
        try {
            $sources = json_decode($items, true, 5, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            $sources = null;
        }
        if (!is_array($sources) || !array_is_list($sources) || $sources === [] || count($sources) > ($durable ? FileOperationBatch::MAX_ITEMS : self::MAX_ITEMS)) {
            throw new JobError('fm_batch', t($durable ? 'fm.batchLimit' : 'هر عملیات گروهی حداکثر هشت مورد دارد.'), 422);
        }
        if (!$durable && $action !== 'delete') {
            $parent = managerEntry($target);
            if (($parent['mode'] & 0170000) !== 0040000) {
                throw new JobError('fm_parent', t('مقصد باید پوشه باشد.'), 422);
            }
        }
        $plan = $destinations = [];
        foreach ($sources as $item) {
            if (!is_array($item) || !is_string($item['path'] ?? null) || !is_string($item['guard'] ?? null)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $item['guard']) || FileManagerState::relative($item['path']) === ''
                || (array_key_exists('name', $item) && !is_string($item['name']))) {
                throw new JobError('fm_batch_item', t('انتخاب نامعتبر یا منقضی است.'), 400);
            }
            $path = $item['path'];
            foreach ($durable ? [] : $plan as $old) {
                if (FileManagerState::overlap($old['path'], $path)) {
                    throw new JobError('fm_overlap', t('مورد تکراری یا پوشهٔ والد و فرزند هم‌زمان انتخاب شده است.'), 409);
                }
            }
            $destination = $action === 'delete' ? null : managerDestination($target, $item['name'] ?? basename($path));
            if ($destination !== null) {
                $key = FileManagerState::fold($destination);
                if (isset($destinations[$key])) {
                    throw new JobError('fm_batch_destination', t('چند مورد نام مقصد یکسان دارند. انتخاب‌ها را جدا کنید.'), 409);
                }
                $destinations[$key] = true;
            }
            $token = $item['preview_token'] ?? '';
            if (!is_string($token) || ($durable && $token !== '') || ($token !== '' && preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1)) {
                throw new JobError('fm_merge_stale', DirectoryMergePlan::STALE, 409);
            }
            $plan[] = ['path'=>$path, 'guard'=>$item['guard'], 'destination'=>$destination, 'preview_token'=>$token];
        }
        if ($durable) {
            $job = FileOperationQueue::enqueueBatch($action === 'delete' ? 'trash' : $action, $plan,
                $action === 'delete' ? '' : $target, $csrf, $requestId);
            return ['status'=>'queued', 'operation_id'=>$job['id'], 'total'=>count($plan),
                'message'=>t('تمام موارد در صف ثبت شدند.')];
        }
        if ($preview) {
            if ($backgroundPreview && count($plan) !== 1) {
                throw new JobError('fm_batch', t('fm.mergeSingleReview'), 422);
            }
            if ($action === 'delete') {
                throw new JobError('fm_conflict_policy', 'سیاست تعارض برای این عملیات معتبر نیست.', 422);
            }
            $previews = [];
            foreach ($plan as $item) {
                $row = ['source' => $item['path'], 'destination' => $item['destination']];
                try {
                    $destination = $item['destination'];
                    if ($destination !== null && managerEntry($destination, true) !== null) {
                        $row += FileOperationQueue::preview($action, $item['path'], $destination, $policy, $csrf,
                            count($plan) === 1 ? $requestId : null, $item['guard'], $backgroundPreview);
                    }
                } catch (JobError $failure) {
                    $row += ['reason' => $failure->reason, 'message' => t($failure->getMessage())];
                }
                $previews[] = $row;
            }
            return ['status' => 'preview', 'previews' => $previews, 'message' => t('پیش‌نمایش تعارض')];
        }
        $operations = !$queued ? new FileManagerOperations(new ProgressManager(), batch: true) : null;
        $counts = array_fill_keys(['success','queued','failed','rejected','conflict','busy','recovery_required','not_run'], 0);
        $results = [];
        $stopped = false;
        foreach ($plan as $index => $item) {
            $row = ['status'=>'not_run', 'message'=>t('پس از توقف دسته اجرا نشد.')];
            if (!$stopped) {
                try {
                    if ($queued) {
                        $itemRequest = $requestId === '' ? null : substr(hash('sha256', $requestId . ':' . $index), 0, 32);
                        $job = FileOperationQueue::enqueue($action === 'delete' ? 'trash' : $action, $item['path'],
                            $item['destination'], $item['guard'], $csrf, requestId: $itemRequest,
                            conflictPolicy: $item['preview_token'] !== '' ? $policy : 'abort', previewToken: $item['preview_token']);
                        $row = ['status'=>'queued', 'operation_id'=>$job['id'], 'message'=>t('در صف ثبت شد.')];
                    } else {
                        $row = $operations->run($action, $item['path'], $item['destination'], $item['guard'], $csrf);
                    }
                } catch (JobError $error) {
                    $status = match ($error->reason) {
                        'busy' => 'busy', 'fm_stale','fm_exists','fm_job_conflict','fm_overlap','fm_reserved' => 'conflict',
                        'fm_recovery','fm_journal','fm_recovery_required' => 'recovery_required', default => 'rejected',
                    };
                    $row = ['status'=>$status, 'reason'=>$error->reason, 'message'=>$error->getMessage()];
                    if ($error->reason === 'fm_exists' && $item['destination'] !== null) {
                        try {
                            $entry = managerEntry($item['destination']);
                            $folder = ($entry['mode'] & 0170000) === 0040000;
                            $row['occupant'] = ['size'=>$folder ? null : formatBytes($entry['size']), 'mtime'=>date(DATE_ATOM,$entry['mtime'])];
                        } catch (JobError $unavailable) {
                            // An unmanageable or changed destination remains protected.
                        }
                    }
                }
                $stopped = !$queued && (in_array($row['status'], ['recovery_required','busy'], true)
                    || in_array($row['reason'] ?? '', ['fm_time_limit','fm_batch_limit'], true));
            }
            $counts[$row['status']]++;
            $results[] = $row + ['source'=>$item['path'], 'destination'=>$item['destination']];
        }
        $accepted = $counts[$queued ? 'queued' : 'success'];
        $all = $accepted === count($plan);
        return ['status'=>$all ? ($queued ? 'queued' : 'success') : ($accepted > 0 ? 'partial' : 'failed'), 'counts'=>$counts,
            'total'=>count($plan), 'results'=>$results, 'recovery_required'=>$counts['recovery_required'] > 0,
            'message'=>$all ? ($queued ? t('تمام موارد در صف ثبت شدند.') : t('تمام موارد انجام شدند.'))
                : t('نتیجهٔ هر مورد را بررسی کنید.')];
    }
}
