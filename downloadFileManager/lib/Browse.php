<?php
declare(strict_types=1);

final class FileManagerBrowse
{
    private const SCAN_LIMIT = 12000;
    private const MAX_CURSOR_OFFSET = 200000;
    private const SIZE = [25, 50, 100, 200];
    private const TYPES = [
        'video' => ['mkv','mp4','m4v','avi','mov','wmv','webm','mpg','mpeg','ts','m2ts'],
        'audio' => ['mp3','m4a','aac','flac','ogg','opus','wav'], 'subtitle' => ['srt','ass','ssa','vtt'],
        'archive' => ['zip','rar','7z','gz','tar'], 'image' => ['jpg','jpeg','png','gif','webp','avif','bmp'],
    ];

    public static function options(array $query): array
    {
        $options = [];
        foreach (['q','match','scope','type','ext','min','max','after','before','sort','order','limit','page','scan'] as $name) {
            if (isset($query[$name]) && (!is_string($query[$name]) || strlen($query[$name]) > 200 || preg_match('//u', $query[$name]) !== 1)) {
                throw new JobError('fm_query', 'گزینهٔ مشاهده معتبر نیست.', 400);
            }
            $options[$name] = trim($query[$name] ?? '');
        }
        foreach (['match'=>['contains','exact','extension'], 'scope'=>['folder','tree'],
            'type'=>['all','file','folder', ...array_keys(self::TYPES)], 'sort'=>['name','size','mtime','type'], 'order'=>['asc','desc']] as $name => $values) {
            $options[$name] = $options[$name] === '' ? $values[0] : $options[$name];
            if (!in_array($options[$name], $values, true)) {
                throw new JobError('fm_query', 'گزینهٔ مرتب‌سازی یا فیلتر معتبر نیست.', 400);
            }
        }
        foreach (['min','max','limit','page'] as $name) {
            $value = $options[$name] === '' ? null : parse_bytes($options[$name]);
            if ($options[$name] !== '' && $value === null) {
                throw new JobError('fm_query', 'مقدار عددی فیلتر معتبر نیست.', 400);
            }
            $options[$name] = $value;
        }
        $options['limit'] ??= 50;
        $options['page'] ??= 1;
        if (!in_array($options['limit'], self::SIZE, true) || $options['page'] < 1 || $options['page'] > 500
            || ($options['min'] !== null && $options['max'] !== null && $options['min'] > $options['max'])
            || ($options['ext'] !== '' && !preg_match('/\A[a-z0-9]{1,16}\z/iD', $options['ext']))) {
            throw new JobError('fm_query', 'اندازهٔ صفحه یا محدودهٔ فیلتر معتبر نیست.', 400);
        }
        foreach (['after','before'] as $name) {
            $date = $options[$name];
            if ($date !== '' && (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]))) {
                throw new JobError('fm_query', 'تاریخ فیلتر معتبر نیست.', 400);
            }
        }
        if ($options['after'] !== '' && $options['before'] !== '' && $options['after'] > $options['before']) {
            throw new JobError('fm_query', 'ابتدای بازهٔ تاریخ بعد از پایان است.', 400);
        }
        return $options;
    }

    public static function page(string $path, array $options, string $cursorKey = ''): array
    {
        $start = hrtime(true);
        $root = managerEntry($path);
        $cursor = $options['scan'] ?? '';
        $offset = 0;
        $expectedPrefix = '';
        if ($cursor !== '') {
            if ($cursorKey === '' || $options['scope'] !== 'folder'
                || preg_match('/\A([1-9][0-9]{0,5})\.([a-f0-9]{64})\.([a-f0-9]{64})\z/D', $cursor, $parts) !== 1) {
                throw self::staleScan();
            }
            $offset = (int)$parts[1];
            $expectedPrefix = $parts[2];
            if ($offset > self::MAX_CURSOR_OFFSET
                || !hash_equals(self::cursor($path, $root, $options, $offset, $expectedPrefix, $cursorKey), $cursor)) {
                throw self::staleScan();
            }
        }
        // A cursor authenticates the enumerated prefix for this directory and filter.
        // Rechecking it also catches reordered entries within a filesystem timestamp tick.
        $prefix = $cursorKey !== '' && $options['scope'] === 'folder' ? hash_init('sha256') : null;
        $skipped = 0;
        $stack = [[$path, 0]];
        $visited = $directories = 0;
        $limits = [];
        $rows = [];
        $needle = self::lower($options['q']);
        $suffix = strtolower($options['ext']);
        $tree = $options['scope'] === 'tree';
        $nameMatch = $options['match'];
        $extensionQuery = $needle !== '' && $nameMatch === 'extension';
        $extensionNeedle = $extensionQuery ? ltrim($needle, '.') : '';
        $outOfBudget = false;
        $after = $options['after'] === '' ? null : strtotime($options['after']);
        $before = $options['before'] === '' ? null : strtotime($options['before'] . ' +1 day');
        while ($stack !== []) {
            if (++$directories > 512) {
                $limits['directories'] = true;
                break;
            }
            [$folder, $depth] = array_pop($stack);
            $full = fullPathFromRelative($folder);
            try {
                $entry = $depth === 0 ? $root : managerEntry($folder);
            } catch (JobError $failure) {
                if ($depth === 0) {
                    throw $failure;
                }
                $limits['unreadable'] = true;
                continue;
            }
            $handle = ($entry['mode'] & 0170000) === 0040000 ? @opendir($full) : false;
            if ($handle === false) {
                if ($depth === 0) {
                    throw new JobError('fm_unreadable', 'خواندن این پوشه امکان‌پذیر نیست.', 403);
                }
                $limits['unreadable'] = true;
                continue;
            }
            try {
                while (($name = readdir($handle)) !== false) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    if ($skipped < $offset) {
                        if ($prefix === null || hrtime(true) - $start >= 5e9) {
                            throw self::staleScan();
                        }
                        hash_update($prefix, $name . "\0");
                        if (++$skipped === $offset && !hash_equals($expectedPrefix, hash_final(hash_copy($prefix)))) {
                            throw self::staleScan();
                        }
                        continue;
                    }
                    if ($visited >= self::SCAN_LIMIT || hrtime(true) - $start >= 5e9) {
                        $limits['budget'] = true;
                        $outOfBudget = true;
                        break;
                    }
                    $visited++;
                    if ($prefix !== null) {
                        hash_update($prefix, $name . "\0");
                    }
                    $relative = $folder === '' ? $name : $folder . '/' . $name;
                    if (strlen($relative) > 1000 || !valid_component($name)) {
                        continue;
                    }
                    // Name-only filters can reject a row before touching its metadata. A tree search
                    // must still inspect traversable directories even when their own names do not match.
                    $nameMatches = $needle === '' || $extensionQuery || ($nameMatch === 'exact'
                        ? self::lower($name) === $needle
                        : str_contains(self::lower($name), $needle));
                    if (!$tree && !$nameMatches) {
                        continue;
                    }
                    $candidate = $full . '/' . $name;
                    $stat = FileManagerState::stat($candidate);
                    if ($stat === null) {
                        $limits['changed'] = true;
                        continue;
                    }
                    $dir = ($stat['mode'] & 0170000) === 0040000;
                    $ext = $dir ? '' : strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    $matches = $nameMatches && (!$extensionQuery || ($ext !== '' && $ext === $extensionNeedle))
                        && self::matches($options, $suffix, $ext, $dir, $stat, $after, $before);
                    $traverse = $dir && $tree;
                    if (!$matches && !$traverse) {
                        continue;
                    }
                    try {
                        managerSafeEntry($candidate, $stat, $root['dev'], listingCandidate: true);
                    } catch (JobError $failure) {
                        continue;
                    }
                    if ($traverse) {
                        if ($depth < 8 && count($stack) < 512) {
                            $stack[] = [$relative, $depth + 1];
                        } else {
                            $limits['directories'] = true;
                        }
                    }
                    if (!$matches) {
                        continue;
                    }
                    $rows[] = ['name'=>$name, 'relative'=>$relative, 'is_dir'=>$dir, 'extension'=>$ext,
                        'size'=>$dir ? 0 : $stat['size'], 'mtime'=>$stat['mtime'], 'identity'=>FileManagerState::identity($stat)];
                }
            } finally {
                closedir($handle);
            }
            $afterScan = FileManagerState::stat($full);
            if (!managerCanonical($full) || !FileManagerState::matches($afterScan, FileManagerState::identity($entry))
                || self::directoryStamp($afterScan) !== self::directoryStamp($entry)) {
                $limits['changed'] = true;
            }
            if ($outOfBudget) {
                break;
            }
        }
        if ($skipped !== $offset || ($offset > 0 && isset($limits['changed']))) {
            throw self::staleScan();
        }
        $sortColumn = $options['sort'];
        $direction = $options['order'] === 'desc' ? -1 : 1;
        usort($rows, static function (array $a, array $b) use ($sortColumn, $direction): int {
            $sort = match ($sortColumn) {
                'size', 'mtime' => $a[$sortColumn] <=> $b[$sortColumn],
                'type' => strcmp($a['extension'], $b['extension']), default => strnatcasecmp($a['name'], $b['name']),
            };
            return ((int)$b['is_dir'] <=> (int)$a['is_dir']) ?: ($sort * $direction)
                ?: strnatcasecmp($a['relative'], $b['relative']) ?: strcmp($a['relative'], $b['relative']);
        });
        $total = count($rows);
        $pages = max(1, (int)ceil($total / $options['limit']));
        $page = min($pages, $options['page']);
        $items = [];
        foreach (array_slice($rows, ($page - 1) * $options['limit'], $options['limit']) as $row) {
            $candidate = fullPathFromRelative($row['relative']);
            $fresh = FileManagerState::stat($candidate);
            if ($fresh === null || FileManagerState::identity($fresh) !== $row['identity']) {
                $limits['changed'] = true;
                continue;
            }
            try {
                managerSafeEntry($candidate, $fresh, $root['dev']);
                $items[] = $row;
            } catch (JobError $failure) {
                $limits['changed'] = true;
            }
        }
        if ($offset > 0 && isset($limits['changed'])) {
            throw self::staleScan();
        }
        $result = ['items'=>$items, 'page'=>$page,
            'pages'=>$pages, 'total'=>$total, 'visited'=>$visited, 'truncated'=>$limits !== [], 'limits'=>array_keys($limits)];
        if ($prefix !== null && ($offset > 0 || $outOfBudget)) {
            $examined = $offset + $visited;
            $result['scan_offset'] = $offset;
            $result['scan_next'] = $outOfBudget && $visited > 0 && !isset($limits['changed']) && $examined <= self::MAX_CURSOR_OFFSET
                ? self::cursor($path, $root, $options, $examined, hash_final($prefix), $cursorKey) : null;
        }
        return $result;
    }

    private static function cursor(string $path, array $entry, array $options, int $offset, string $prefix, string $key): string
    {
        $filter = array_diff_key($options, array_fill_keys(['sort', 'order', 'page', 'limit', 'scan'], true));
        $body = $offset . '.' . $prefix;
        return $body . '.' . hash_hmac('sha256', serialize([$path, self::directoryStamp($entry), $filter, $body]), $key);
    }

    private static function directoryStamp(array $entry): array
    {
        return [...FileManagerState::identity($entry), $entry['ctime']];
    }

    private static function staleScan(): JobError
    {
        return new JobError('fm_scan_stale', t('fm.scanStale'), 409);
    }

    private static function matches(array $options, string $suffix, string $ext, bool $dir, array $stat, int|false|null $after, int|false|null $before): bool
    {
        $type = $options['type'];
        return match ($type) {
            'all' => true, 'file' => !$dir, 'folder' => $dir, default => in_array($ext, self::TYPES[$type], true),
        } && ($suffix === '' || $ext === $suffix)
            && ($options['min'] === null || (!$dir && $stat['size'] >= $options['min']))
            && ($options['max'] === null || (!$dir && $stat['size'] <= $options['max']))
            && ($after === null || $stat['mtime'] >= $after) && ($before === null || $stat['mtime'] < $before);
    }

    private static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
