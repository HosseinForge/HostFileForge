<?php
declare(strict_types=1);

/** Resumable, read-only inventory for whole-directory renames. */
final class DirectoryMoveInventory
{
    private const MAX_ENTRIES = 200000;
    private const MAX_DEPTH = 32;
    private const SLICE_ENTRIES = 2048;
    private const EMPTY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public static function begin(string $source, array $identity, int $ctime): array
    {
        $stamp = self::inspect($source, $identity[0]);
        if ($stamp['identity'] !== $identity || $stamp['ctime'] !== $ctime || $identity[2] !== 0040000) {
            throw self::changed();
        }
        return [
            'stack' => [self::frame('', $stamp)],
            'digest' => self::append(self::EMPTY_HASH, ['', $stamp]),
            'entries' => 1, 'files' => 0, 'bytes' => 0, 'sample' => [''],
        ];
    }

    /** A slice only changes the supplied checkpoint. Callers persist it atomically. */
    public static function step(array &$scan, string $source, int $device, float $deadline,
        ?Closure $record = null, int $sliceEntries = self::SLICE_ENTRIES): bool
    {
        self::validate($scan);
        $handles = [];
        $seen = 0;
        try {
            while ($scan['stack'] !== [] && $seen < $sliceEntries && microtime(true) < $deadline) {
                $depth = count($scan['stack']) - 1;
                $frame = &$scan['stack'][$depth];
                $path = $frame['path'] === '' ? $source : $source . '/' . $frame['path'];
                if (!isset($handles[$depth])) {
                    if (self::inspect($path, $device) !== $frame['stamp']) {
                        throw self::changed();
                    }
                    $directory = @opendir($path);
                    if ($directory === false) {
                        throw self::changed();
                    }
                    $handles[$depth] = $directory;
                    $prefix = self::EMPTY_HASH;
                    for ($offset = 0; $offset < $frame['offset']; $offset++) {
                        if ($offset % 128 === 0 && microtime(true) >= $deadline) {
                            // PHP directory handles have no persistent seek cookie. A
                            // directory whose prefix cannot be replayed is unavailable.
                            throw new JobError('fo_inventory_limit', 'بازخوانی نشانگر فهرست‌برداری از بودجهٔ این گام گذشت.', 422);
                        }
                        $name = self::next($directory);
                        if ($name === false) {
                            throw self::changed();
                        }
                        $prefix = self::append($prefix, $name);
                    }
                    if ($prefix !== $frame['prefix']) {
                        throw self::changed();
                    }
                }
                $name = self::next($handles[$depth]);
                if ($name === false) {
                    if (self::inspect($path, $device) !== $frame['stamp']) {
                        throw self::changed();
                    }
                    closedir($handles[$depth]);
                    unset($handles[$depth], $frame);
                    array_pop($scan['stack']);
                    continue;
                }
                $relative = $frame['path'] === '' ? $name : $frame['path'] . '/' . $name;
                if ($depth >= self::MAX_DEPTH || strlen($relative) > 1000 || $scan['entries'] >= self::MAX_ENTRIES) {
                    throw new JobError('fo_inventory_limit', 'تعداد، عمق یا طول مسیر اعضای پوشه از حد عملیات بیشتر است.', 422);
                }
                $stamp = self::inspect($source . '/' . $relative, $device);
                $frame['offset']++;
                $frame['prefix'] = self::append($frame['prefix'], $name);
                unset($frame);
                $scan['digest'] = self::append($scan['digest'], [$relative, $stamp]);
                $scan['entries']++;
                $seen++;
                $record?->__invoke(['path'=>$relative] + $stamp);
                if (count($scan['sample']) < 8 && strlen($relative) <= 400) {
                    $scan['sample'][] = $relative;
                }
                if ($stamp['identity'][2] === 0040000) {
                    $scan['stack'][] = self::frame($relative, $stamp);
                } else {
                    $size = $stamp['identity'][3];
                    if ($size > PHP_INT_MAX - $scan['bytes']) {
                        throw new JobError('fo_inventory_limit', 'مجموع حجم اعضای پوشه از حد عملیات بیشتر است.', 422);
                    }
                    $scan['files']++;
                    $scan['bytes'] += $size;
                }
            }
            // Validate every open ancestor before accepting the next checkpoint.
            foreach ($scan['stack'] as $frame) {
                $path = $frame['path'] === '' ? $source : $source . '/' . $frame['path'];
                if (self::inspect($path, $device) !== $frame['stamp']) {
                    throw self::changed();
                }
            }
        } finally {
            foreach ($handles as $directory) {
                closedir($directory);
            }
        }
        return $scan['stack'] === [];
    }

    private static function frame(string $path, array $stamp): array
    {
        return ['path' => $path, 'stamp' => $stamp, 'offset' => 0, 'prefix' => self::EMPTY_HASH];
    }

    private static function inspect(string $path, int $device): array
    {
        $entry = FileManagerState::stat($path);
        if ($entry === null) {
            throw self::changed();
        }
        managerSafeEntry($path, $entry, $device);
        if (!valid_component(basename($path))) {
            throw self::changed();
        }
        return ['identity' => FileManagerState::identity($entry), 'ctime' => $entry['ctime']];
    }

    /** @param resource $directory */
    private static function next($directory): string|false
    {
        do {
            $name = readdir($directory);
        } while ($name === '.' || $name === '..');
        return $name;
    }

    private static function append(string $hash, mixed $record): string
    {
        return hash('sha256', $hash . serialize($record));
    }

    private static function validate(array $scan): void
    {
        if (!is_array($scan['stack'] ?? null) || !array_is_list($scan['stack']) || count($scan['stack']) > self::MAX_DEPTH + 1
            || !is_int($scan['entries'] ?? null) || $scan['entries'] < 1 || $scan['entries'] > self::MAX_ENTRIES
            || !is_int($scan['files'] ?? null) || $scan['files'] < 0 || $scan['files'] >= $scan['entries']
            || !is_int($scan['bytes'] ?? null) || $scan['bytes'] < 0
            || !is_array($scan['sample'] ?? null) || count($scan['sample']) > 8 || !self::isHash($scan['digest'] ?? null)) {
            throw FileOperationStore::error();
        }
        $parent = '';
        foreach ($scan['stack'] as $depth => $frame) {
            if (!is_array($frame) || !is_string($frame['path'] ?? null) || strlen($frame['path']) > 1000
                || ($depth === 0 ? $frame['path'] !== '' : (getParentRelativePath($frame['path']) !== $parent
                    || !valid_component(basename($frame['path']))))
                || !is_array($frame['stamp'] ?? null) || !is_int($frame['offset'] ?? null)
                || $frame['offset'] < 0 || $frame['offset'] >= $scan['entries'] || !self::isHash($frame['prefix'] ?? null)) {
                throw FileOperationStore::error();
            }
            $parent = $frame['path'];
        }
    }

    private static function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
    }

    private static function changed(): JobError
    {
        return new JobError('fm_source_changed', 'اعضای مبدأ هنگام عملیات تغییر کردند.', 409);
    }
}
