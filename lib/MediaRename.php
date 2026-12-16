<?php
declare(strict_types=1);

final class MediaRename
{
    public static function plan(array $paths, array $rules, string $csrf): array
    {
        $paths = MediaFiles::selection($paths);
        usort($paths, 'strnatcasecmp');
        $rows = [];
        $existing = array_fill_keys(array_map(self::fold(...), $paths), true);
        $targets = [];
        $lock = LockManager::require('download-tree', LOCK_SH);
        try {
            $operations = new FileManagerOperations(new ProgressManager());
            foreach ($paths as $index => $source) {
                try {
                    $stat = managerEntry($source);
                    $directory = ($stat['mode'] & 0170000) === 0040000;
                    $name = self::name(basename($source), $directory, $index, $rules);
                    $target = MediaFiles::path(getParentRelativePath($source), $name);
                    $reason = self::conflict($operations, $source, $target, $name, $directory, $paths, $existing);
                    $rows[] = ['source' => $source, 'target' => $target, 'identity' => MediaFiles::snapshot($stat), 'reason' => $reason];
                    $targets[self::fold($target)] = ($targets[self::fold($target)] ?? 0) + 1;
                } catch (JobError $failure) {
                    $rows[] = ['source' => $source, 'target' => null, 'reason' => $failure->reason];
                }
            }
        } finally {
            LockManager::release($lock);
        }
        foreach ($rows as &$row) {
            if ($row['target'] !== null && $targets[self::fold($row['target'])] > 1) {
                $row['reason'] = 'media_duplicate_name';
            }
        }
        unset($row);
        return ['rows' => $rows, 'approval' => hash_hmac('sha256', serialize($rows), $csrf)];
    }

    private static function conflict(FileManagerOperations $ops, string $source, string $target, string $name,
        bool $directory, array $paths, array $existing): ?string
    {
        if ($source === $target) {
            return 'unchanged';
        }
        if (!($directory ? valid_component($name) : valid_media_name($name))) {
            return 'fm_invalid_name';
        }
        if (self::fold($source) === self::fold($target)) {
            return 'fm_case_only';
        }
        if (isset($existing[self::fold($target)])) {
            return 'media_selected_destination';
        }
        foreach ($paths as $other) {
            if ($other !== $source && FileManagerState::overlap($source, $other)) {
                return 'fm_overlap';
            }
        }
        FileOperationQueue::assertAvailable($source, $target);
        $ops->checkJobs('copy', $source, $target);
        if (managerEntry($target, true) !== null) {
            return 'media_exists';
        }
        if ($directory) {
            $ops->requireDirectoryPublication($target);
        }
        return null;
    }

    private static function fold(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    private static function rule(array $rules, string $key): string
    {
        $value = request_string($rules, $key);
        if (strlen($value) > 235 || preg_match('/\A[^\p{C}]*\z/uD', $value) !== 1) {
            throw new JobError('media_rename_rule', 'مقدار یکی از قوانین نام‌گذاری معتبر نیست.', 422);
        }
        return $value;
    }

    private static function name(string $original, bool $directory, int $index, array $rules): string
    {
        $extension = $directory ? '' : pathinfo($original, PATHINFO_EXTENSION);
        $base = $extension === '' ? $original : substr($original, 0, -1 - strlen($extension));
        $replacement = self::rule($rules, 'base');
        $base = $replacement === '' ? $base : $replacement;
        $find = self::rule($rules, 'find');
        if ($find !== '') {
            $base = str_replace($find, self::rule($rules, 'replace'), $base);
        }
        $base = self::rule($rules, 'prefix') . $base . self::rule($rules, 'suffix');
        if ($rules['trim'] ?? false) {
            $base = trim((string)preg_replace('/\s+/u', ' ', $base));
        }
        if ($rules['dedupe'] ?? false) {
            $base = (string)preg_replace('/([._ -])\1+/u', '$1', $base);
        }
        $space = self::rule($rules, 'space');
        if ($space !== '') {
            $base = str_replace(' ', $space, $base);
        }
        $base = match ($rules['case'] ?? '') {
            'lower' => self::fold($base),
            'upper' => function_exists('mb_strtoupper') ? mb_strtoupper($base, 'UTF-8') : strtoupper($base),
            default => $base,
        };
        $start = min(99999, max(0, is_int($rules['start'] ?? null) ? $rules['start'] : 1));
        $step = min(1000, max(1, is_int($rules['step'] ?? null) ? $rules['step'] : 1));
        $width = min(8, max(1, is_int($rules['width'] ?? null) ? $rules['width'] : 2));
        $number = str_pad((string)($start + $step * $index), $width, '0', STR_PAD_LEFT);
        $template = self::rule($rules, 'template');
        if ($template === '') {
            return $base . (($rules['number'] ?? false) ? '.' . $number : '') . ($extension === '' ? '' : '.' . $extension);
        }
        preg_match('/(?:S(\d{1,3})E|Episode[ ._-]*)(\d{1,4})/i', $original, $hint);
        $season = str_pad((string)min(999, max(0, is_int($rules['season'] ?? null) ? $rules['season'] : (int)($hint[1] ?? 1))),
            2, '0', STR_PAD_LEFT);
        $episode = ($rules['number'] ?? false) ? $number : str_pad($hint[2] ?? $number, $width, '0', STR_PAD_LEFT);
        $name = strtr($template, ['{name}' => $base, '{season}' => $season, '{episode}' => $episode,
            '{quality}' => self::rule($rules, 'quality'), '{site}' => self::rule($rules, 'site'), '{extension}' => $extension]);
        if ($extension !== '' && !str_ends_with($name, '.' . $extension)) {
            $name .= '.' . $extension;
        }
        return $name;
    }

    public static function approved(array $paths, array $rules, string $approval, string $csrf): array
    {
        $plan = self::plan($paths, $rules, $csrf);
        if (!hash_equals($plan['approval'], $approval)) {
            throw new JobError('media_approval', 'پیش‌نمایش تغییر کرده است. آن را دوباره بررسی کنید.', 409);
        }
        $rows = array_values(array_filter($plan['rows'], static fn(array $row): bool => $row['reason'] !== 'unchanged'));
        if ($rows === [] || array_filter($rows, static fn(array $row): bool => $row['reason'] !== null) !== []) {
            throw new JobError('media_rename_conflict', 'موارد دارای تعارض را اصلاح یا از انتخاب خارج کنید.', 422);
        }
        return $rows;
    }

    public static function undo(string $original): array
    {
        $root = FileOperationStore::root();
        $header = $root === null ? null : FileOperationStore::header($root, $original);
        if ($header === null || !in_array($header['state'], ['completed', 'partially_completed'], true)
            || isset($header['conflict_policy']) || !in_array($header['type'], ['media-rename', 'move'], true)) {
            throw new JobError('media_undo', 'عملیات قابل بازگردانی پیدا نشد.', 422);
        }
        $rows = [];
        if ($header['type'] === 'move' && !$header['directory']) {
            $detail = FileOperationStore::detail($root, $original);
            $entry = MediaFiles::regular($header['destination']);
            if (!FileManagerState::matches($entry, $header['published_identity'] ?? [])
                || !is_int($detail['completed_ctime'] ?? null) || $entry['ctime'] !== $detail['completed_ctime']) {
                throw MediaFiles::changed();
            }
            $rows[] = ['source' => $header['destination'], 'target' => $header['source'], 'identity' => MediaFiles::snapshot($entry)];
        } elseif ($header['type'] === 'media-rename') {
            $task = FileOperationStore::mediaDetail($root, $original);
            foreach ($task['rows'] as $row) {
                if (isset($row['published']) && $row['published'][2] === 0100000) {
                    $rows[] = ['source' => $row['target'], 'target' => $row['source'], 'identity' => $row['published']];
                }
            }
        }
        if ($rows === []) {
            throw new JobError('media_undo', 'هویت یک فایل عادی قابل بازگردانی ثبت نشده است.', 422);
        }
        return $rows;
    }

    /** Advance at most one journaled rename, allowing the existing direct journal to recover that item. */
    public static function advance(array &$task, array &$job, Closure $checkpoint, ?Closure $fault): bool
    {
        $index = $task['index'] ?? 0;
        if ($index >= count($task['rows'])) {
            return true;
        }
        $row = $task['rows'][$index];
        $source = $row['source'];
        $target = $row['target'];
        $job['current_file'] = $source;
        $ops = new FileManagerOperations(new ProgressManager(), $fault, 3, true);
        if ($job['phase'] !== 'publishing' || ($task['publish_index'] ?? null) !== $index) {
            try {
                MediaFiles::confirm($source, $row['identity']);
                if (managerEntry($target, true) !== null) {
                    throw new JobError('media_exists', 'مقصد از قبل وجود دارد.', 409);
                }
            } catch (JobError $failure) {
                $task['rows'][$index]['reason'] = $failure->reason;
                $task['index'] = $index + 1;
                return false;
            }
            $task['publish_index'] = $index;
            $job['phase'] = 'publishing';
            $checkpoint();
        }
        $journal = FileManagerState::pending();
        if ($journal !== null) {
            if ($journal['source'] !== $source || $journal['destination'] !== $target || $journal['action'] !== 'rename') {
                throw new JobError('fm_recovery_required', 'ژورنال عملیات مستقیم به مورد دیگری تعلق دارد.', 409);
            }
            $result = $ops->recover($journal['id']);
        } elseif (managerEntry($source, true) === null) {
            $result = ['status' => 'success'];
        } else {
            $result = $ops->run('rename', $source, $target, reservationOwner: $job['id'], expectedSnapshot: $row['identity']);
        }
        if (($result['status'] ?? '') === 'recovery_required') {
            throw new JobError('fm_recovery_required', 'انتشار در انتظار بازیابی ژورنال است.', 409);
        }
        if (($result['status'] ?? '') === 'success') {
            $targetStat = managerEntry($target);
            if (!FileManagerState::matches($targetStat, array_slice($row['identity'], 0, 5))) {
                throw MediaFiles::changed();
            }
            $task['rows'][$index]['published'] = MediaFiles::snapshot($targetStat);
        } else {
            $task['rows'][$index]['reason'] = $result['reason'] ?? 'media_rename';
        }
        $task['index'] = $index + 1;
        unset($task['publish_index']);
        $job['total_files'] = count($task['rows']);
        $job['processed_files'] = $task['index'];
        $job['phase'] = 'transfer';
        return false;
    }
}
