<?php
declare(strict_types=1);

final class FileManagerBrowse
{
    private const SIZE = [25, 50, 100, 200];
    private const TYPES = [
        'video' => ['mkv','mp4','m4v','avi','mov','wmv','webm','mpg','mpeg','ts','m2ts'],
        'audio' => ['mp3','m4a','aac','flac','ogg','opus','wav'], 'subtitle' => ['srt','ass','ssa','vtt'],
        'archive' => ['zip','rar','7z','gz','tar'], 'image' => ['jpg','jpeg','png','gif','webp','avif','bmp'],
    ];

    public static function options(array $query): array
    {
        $options = [];
        foreach (['q','match','scope','type','ext','min','max','after','before','sort','order','limit','page'] as $name) {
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

    public static function page(string $path, array $options): array
    {
        $start = hrtime(true);
        $root = managerEntry($path);
        $stack = [[$path, 0]];
        $visited = $directories = 0;
        $limits = [];
        $rows = [];
        $needle = self::lower($options['q']);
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
                    if ($visited >= 12000 || count($rows) >= 12000 || hrtime(true) - $start >= 5e9) {
                        $limits['budget'] = true;
                        break 2;
                    }
                    $visited++;
                    $relative = $folder === '' ? $name : $folder . '/' . $name;
                    if (strlen($relative) > 1000 || !valid_component($name)) {
                        continue;
                    }
                    $candidate = $full . '/' . $name;
                    $stat = FileManagerState::stat($candidate);
                    if ($stat === null) {
                        $limits['changed'] = true;
                        continue;
                    }
                    try {
                        managerSafeEntry($candidate, $stat, $root['dev']);
                    } catch (JobError $failure) {
                        continue;
                    }
                    $dir = ($stat['mode'] & 0170000) === 0040000;
                    if ($dir && $options['scope'] === 'tree') {
                        if ($depth < 8 && count($stack) < 512) {
                            $stack[] = [$relative, $depth + 1];
                        } else {
                            $limits['directories'] = true;
                        }
                    }
                    $ext = $dir ? '' : strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    if (!self::matches($options, $needle, $name, $ext, $dir, $stat, $after, $before)) {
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
                || $afterScan['mtime'] !== $entry['mtime']) {
                $limits['changed'] = true;
            }
        }
        usort($rows, static function (array $a, array $b) use ($options): int {
            $sort = match ($options['sort']) {
                'size', 'mtime' => $a[$options['sort']] <=> $b[$options['sort']],
                'type' => strcmp($a['extension'], $b['extension']), default => strnatcasecmp($a['name'], $b['name']),
            };
            return ((int)$b['is_dir'] <=> (int)$a['is_dir']) ?: ($sort * ($options['order'] === 'desc' ? -1 : 1))
                ?: strnatcasecmp($a['relative'], $b['relative']) ?: strcmp($a['relative'], $b['relative']);
        });
        $total = count($rows);
        $pages = max(1, (int)ceil($total / $options['limit']));
        $page = min($pages, $options['page']);
        return ['items'=>array_slice($rows, ($page - 1) * $options['limit'], $options['limit']), 'page'=>$page,
            'pages'=>$pages, 'total'=>$total, 'visited'=>$visited, 'truncated'=>$limits !== [], 'limits'=>array_keys($limits)];
    }

    private static function matches(array $options, string $needle, string $name, string $ext, bool $dir, array $stat, int|false|null $after, int|false|null $before): bool
    {
        if ($needle !== '' && !match ($options['match']) {
            'exact' => self::lower($name) === $needle, 'extension' => $ext !== '' && $ext === ltrim($needle, '.'),
            default => str_contains(self::lower($name), $needle),
        }) {
            return false;
        }
        $type = $options['type'];
        return match ($type) {
            'all' => true, 'file' => !$dir, 'folder' => $dir, default => in_array($ext, self::TYPES[$type], true),
        } && ($options['ext'] === '' || $ext === strtolower($options['ext']))
            && ($options['min'] === null || (!$dir && $stat['size'] >= $options['min']))
            && ($options['max'] === null || (!$dir && $stat['size'] <= $options['max']))
            && ($after === null || $stat['mtime'] >= $after) && ($before === null || $stat['mtime'] < $before);
    }

    private static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
