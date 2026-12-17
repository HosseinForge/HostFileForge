<?php
declare(strict_types=1);

/** Bounded preview and approval for a recursive copy or move. */
final class DirectoryMergePlan
{
    public const POLICIES = ['abort', 'merge_overwrite', 'merge_skip', 'merge_newer', 'merge_keep_both'];
    public const DIRECTORY = 0040000;
    public const FILE = 0100000;
    public const STALE = 'پیش‌نمایش تعارض تغییر کرده است. پیش‌نمایش تازه را تأیید کنید.';

    public static function requirePolicy(string $kind, string $policy): void
    {
        if (!in_array($policy, self::POLICIES, true) || ($policy !== 'abort' && !in_array($kind, ['copy', 'move'], true))) {
            throw new JobError('fm_conflict_policy', 'سیاست تعارض برای این عملیات معتبر نیست.', 422);
        }
    }

    public static function build(string $source, string $target, string $kind, string $policy, array $snapshot): array
    {
        self::requirePolicy($kind, $policy);
        $root = managerEntry($target, true);
        if ($root === null || FileManagerState::overlap($source, $target)) {
            throw new JobError('fm_merge_target', 'ادغام به دو مسیر مجزا و موجود نیاز دارد.', 409);
        }
        $reserved = [];
        foreach ($snapshot['entries'] as $entry) {
            $reserved[FileManagerState::fold($entry['path'])] = true;
        }
        $rows = [];
        $index = [];
        $totals = ['files' => 0, 'directories' => 0, 'add' => 0, 'replace' => 0, 'skip' => 0, 'keep' => 0,
            'merge' => 0, 'mkdir' => 0, 'conflict' => 0, 'copy_bytes' => 0, 'metadata_bytes' => 0,
            'maximum_temporary_bytes' => 0];
        $deadline = microtime(true) + 4;
        foreach ($snapshot['entries'] as $entry) {
            if (microtime(true) >= $deadline) {
                throw new JobError('fo_inventory_limit', 'بودجهٔ زمانی بررسی پوشه تمام شد.', 422);
            }
            $path = $entry['path'];
            $directory = $entry['identity'][2] === self::DIRECTORY;
            $totals[$directory ? 'directories' : 'files']++;
            $parent = $path === '' ? null : $index[getParentRelativePath($path)];
            $above = $parent === null ? null : $rows[$parent];
            $existing = match ($above['action'] ?? null) {
                'mkdir', 'conflict' => null,
                default => $path === '' ? $root : managerEntry($target . '/' . $path, true),
            };
            $name = $path;
            $alternate = null;
            $action = self::action($entry['identity'], $existing, $above['action'] ?? null, $policy);
            if ($action === 'keep') {
                if ($path === '') {
                    $base = getParentRelativePath($target);
                    $candidate = self::keepBoth($base, basename($target), [], $deadline);
                    $alternate = $base === '' ? $candidate : $base . '/' . $candidate;
                } else {
                    $name = self::keepBoth($target, $path, $reserved, $deadline);
                    $reserved[FileManagerState::fold($name)] = true;
                }
            }
            $index[$path] = count($rows);
            $rows[] = ['target' => $name, 'parent' => $parent, 'action' => $action,
                'alternate' => $alternate, 'prior' => $existing === null ? null : self::stamp($existing)];
            $totals[$action]++;
            if (in_array($action, ['add', 'replace', 'keep'], true)) {
                $size = $entry['identity'][3];
                $totals[$kind === 'copy' ? 'copy_bytes' : 'metadata_bytes'] += $size;
                if ($kind === 'copy') {
                    $totals['maximum_temporary_bytes'] = max($totals['maximum_temporary_bytes'], $size);
                }
            }
        }
        return ['rows' => $rows, 'summary' => $totals];
    }

    public static function action(array $identity, ?array $existing, ?string $parentAction, string $policy): string
    {
        if ($parentAction === 'conflict' || ($existing !== null && ($existing['mode'] & 0170000) !== $identity[2])) {
            return 'conflict';
        }
        if ($identity[2] === self::DIRECTORY) {
            return $existing === null ? 'mkdir' : 'merge';
        }
        if ($existing === null) {
            return 'add';
        }
        return match ($policy) {
            'merge_overwrite' => 'replace',
            'merge_newer' => $existing['mtime'] > 0 && $identity[4] > $existing['mtime'] ? 'replace' : 'skip',
            'merge_skip' => 'skip',
            'merge_keep_both' => 'keep',
            default => 'conflict',
        };
    }

    public static function token(string $kind, string $source, string $target, string $policy,
        array $snapshot, array $plan, string $csrf): string
    {
        return hash_hmac('sha256', serialize([$kind, $source, $target, $policy, $snapshot, $plan]), $csrf);
    }

    public static function stamp(array $entry): array
    {
        return ['identity' => FileManagerState::identity($entry), 'ctime' => $entry['ctime'], 'nlink' => $entry['nlink']];
    }

    private static function keepBoth(string $target, string $path, array $reserved, float $deadline): string
    {
        $base = basename($path);
        $extension = strrchr($base, '.');
        if ($extension === false) {
            throw FileOperationStore::error();
        }
        $stem = substr($base, 0, -strlen($extension));
        $parent = getParentRelativePath($path);
        for ($serial = 1; $serial <= 1000 && microtime(true) < $deadline; $serial++) {
            $suffix = ' (' . $serial . ')' . $extension;
            $trimmed = substr($stem, 0, max(0, 180 - strlen($suffix)));
            while ($trimmed !== '' && preg_match('//u', $trimmed) !== 1) {
                $trimmed = substr($trimmed, 0, -1);
            }
            $candidate = rtrim($trimmed) . $suffix;
            $relative = $parent === '' ? $candidate : $parent . '/' . $candidate;
            if (valid_media_name($candidate) && !isset($reserved[FileManagerState::fold($relative)])
                && managerEntry($target === '' ? $relative : $target . '/' . $relative, true) === null) {
                return $relative;
            }
        }
        throw new JobError('fm_keep_both', 'نام آزاد برای نگهداری هر دو فایل پیدا نشد.', 409);
    }
}
