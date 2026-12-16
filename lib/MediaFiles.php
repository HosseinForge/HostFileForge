<?php
declare(strict_types=1);

final class MediaFiles
{
    public const BUFFER = 262144;
    public const MAX_SELECTION = 100;
    private const BOOKMARKS = 'media-folders.json';
    private const PREVIEWS = [
        'mp4' => ['video/mp4'], 'webm' => ['video/webm'], 'ogv' => ['video/ogg', 'application/ogg'],
        'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'], 'mp3' => ['audio/mpeg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'], 'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'mkv' => ['video/x-matroska', 'video/webm'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
        'png' => ['image/png'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
    ];

    public static function selection(mixed $paths, bool $allowRoot = false): array
    {
        if (!is_array($paths) || !array_is_list($paths) || $paths === [] || count($paths) > self::MAX_SELECTION) {
            throw new JobError('media_selection', 'بین ۱ تا ۱۰۰ مسیر معتبر انتخاب کنید.', 422);
        }
        foreach ($paths as $path) {
            if (!is_string($path) || (FileManagerState::relative($path) === '' && !$allowRoot)) {
                throw new JobError('media_selection', 'مسیر انتخاب‌شده معتبر نیست.', 422);
            }
        }
        return array_values(array_unique($paths));
    }

    public static function regular(string $path, bool $allowLinked = false): array
    {
        $entry = managerEntry($path, false, $allowLinked);
        if (($entry['mode'] & 0170000) !== 0100000) {
            throw new JobError('media_file', 'این ابزار به یک فایل عادی نیاز دارد.', 422);
        }
        return $entry;
    }

    public static function directory(string $path): array
    {
        $entry = managerEntry($path);
        if (($entry['mode'] & 0170000) !== 0040000) {
            throw new JobError('media_folder', 'مسیر باید یک پوشهٔ معتبر باشد.', 422);
        }
        return $entry;
    }

    public static function snapshot(array $entry): array
    {
        return [...FileManagerState::identity($entry), $entry['ctime'], $entry['nlink']];
    }

    /** @param list<int> $identity */
    public static function confirm(string $path, array $identity): array
    {
        $actual = managerEntry($path, false, true);
        if (self::snapshot($actual) !== $identity) {
            throw self::changed();
        }
        return $actual;
    }

    public static function changed(): JobError
    {
        return new JobError('media_changed', 'مسیر یا محتوای فایل در زمان عملیات تغییر کرده است.', 409);
    }

    public static function path(string $parent, string $leaf): string
    {
        return FileManagerState::relative($parent === '' ? $leaf : $parent . '/' . $leaf);
    }

    public static function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    /** @param resource $stream */
    public static function previewMime(string $path, $stream): string
    {
        $extension = self::extension($path);
        if (!isset(self::PREVIEWS[$extension]) || !class_exists(finfo::class)) {
            throw new JobError('media_preview_type', 'پیش‌نمایش این نوع در دسترس نیست. از دریافت فایل استفاده کنید.', 415);
        }
        $sample = fread($stream, 16384);
        $mime = $sample === false ? false : (new finfo(FILEINFO_MIME_TYPE))->buffer($sample);
        if (!rewind($stream) || !in_array($mime, self::PREVIEWS[$extension], true)) {
            throw new JobError('media_preview_type', 'نوع واقعی فایل برای پیش‌نمایش قابل تأیید نیست.', 415);
        }
        return $mime;
    }

    public static function information(string $path): array
    {
        $entry = self::regular($path);
        $extension = self::extension($path);
        $kind = $extension === 'mkv' || in_array($extension, ['mp4', 'webm', 'ogv'], true) ? 'video'
            : (in_array($extension, ['ogg', 'mp3', 'wav', 'm4a'], true) ? 'audio'
                : (isset(self::PREVIEWS[$extension]) ? 'image' : (self::isText($extension) ? 'text' : null)));
        preg_match('/\bS(\d{1,3})E(\d{1,4})\b/i', str_replace('_', '.', basename($path)), $episode);
        return ['name' => basename($path), 'path' => $path, 'bytes' => $entry['size'], 'modified' => $entry['mtime'],
            'extension' => $extension, 'kind' => $kind, 'health' => 'local_file_exists',
            'url' => build_file_url(getParentRelativePath($path), basename($path)), 'media_metadata' => null,
            'related_jobs' => self::related($path, $entry),
            'name_hint' => $episode === [] ? null : ['season' => (int)$episode[1], 'episode' => (int)$episode[2]]];
    }

    /** @return array{paths: list<string>, partial: bool} */
    public static function relatedSubtitles(string $path): array
    {
        self::regular($path);
        require_once dirname(__DIR__) . '/downloadFileManager/lib/Browse.php';
        $name = pathinfo(basename($path), PATHINFO_FILENAME);
        $listing = FileManagerBrowse::page(getParentRelativePath($path),
            FileManagerBrowse::options(['q' => $name, 'type' => 'subtitle', 'limit' => '25']));
        $paths = [];
        foreach ($listing['items'] as $item) {
            $stem = pathinfo($item['name'], PATHINFO_FILENAME);
            if ($item['relative'] !== $path && ($stem === $name || str_starts_with($stem, $name . '.'))) {
                $paths[] = $item['relative'];
            }
        }
        return ['paths' => $paths, 'partial' => $listing['truncated'] || $listing['pages'] > 1];
    }

    private static function related(string $path, array $entry): array
    {
        $progress = new ProgressManager();
        $claim = $progress->readClaim($progress->destinationKey(fullPathFromRelative($path)));
        $related = [];
        if (is_string($claim['uid'] ?? null) && valid_uid($claim['uid'])) {
            $job = $progress->read($claim['uid']);
            if ($job !== null && $job['status'] === 'completed' && $progress->matchesClaim($job, $claim)
                && ($job['publication_intent'] ?? null) === ProgressManager::publicationIdentity($entry)) {
                $related[] = ['type' => 'download', 'id' => $job['uid']];
            }
        }
        $root = UploadStore::root();
        if ($root !== null) {
            foreach (UploadStore::all($root) as $upload) {
                if ($upload['state'] === 'completed' && $upload['destination'] === $path
                    && FileManagerState::matches($entry, $upload['publication'] ?? [])) {
                    $related[] = ['type' => 'upload', 'id' => $upload['id']];
                }
            }
        }
        return $related;
    }

    private static function isText(string $extension): bool
    {
        return in_array($extension, ['srt', 'vtt', 'ass', 'ssa', 'txt', 'nfo'], true);
    }

    public static function text(string $path): array
    {
        $entry = self::regular($path);
        $extension = self::extension($path);
        if (!self::isText($extension)) {
            throw new JobError('media_preview_type', 'فقط متن ساده و زیرنویس مجاز پیش‌نمایش دارند.', 415);
        }
        $stream = managerOpenFile($path, FileManagerState::identity($entry));
        try {
            $raw = stream_get_contents($stream, self::BUFFER + 1);
        } finally {
            fclose($stream);
        }
        if ($raw === false) {
            throw self::changed();
        }
        $truncated = strlen($raw) > self::BUFFER;
        $raw = substr($raw, 0, self::BUFFER);
        $encoding = 'UTF-8';
        foreach (["\xEF\xBB\xBF" => 'UTF-8', "\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $bom => $name) {
            if (str_starts_with($raw, $bom)) {
                $raw = substr($raw, strlen($bom));
                $encoding = $name;
                break;
            }
        }
        if ($encoding !== 'UTF-8' && function_exists('iconv')) {
            $raw = @iconv($encoding, 'UTF-8', $raw);
        }
        if (is_string($raw) && $truncated) {
            for ($cut = 0; $cut < 3 && !preg_match('//u', $raw); $cut++) {
                $raw = substr($raw, 0, -1);
            }
        }
        if (!is_string($raw) || str_contains($raw, "\0") || preg_match('//u', $raw) !== 1) {
            throw new JobError('media_encoding', 'کدگذاری متن قابل تأیید نیست. فایل UTF-8 یا UTF-16 با BOM انتخاب کنید.', 422);
        }
        $lines = preg_split('/\r\n|\n|\r/', $raw, 2001);
        if ($lines === false) {
            throw self::changed();
        }
        $truncated = $truncated || count($lines) > 2000;
        $display = implode("\n", array_slice($lines, 0, 2000));
        $cues = match ($extension) {
            'srt', 'vtt' => preg_match_all('/^\s*(?:\d{1,2}:)?\d{2}:\d{2}[.,]\d{3}\s+-->/m', $display),
            'ass', 'ssa' => preg_match_all('/^Dialogue:/mi', $display),
            default => null,
        };
        return ['text' => $display, 'encoding' => $encoding, 'cues' => $cues, 'truncated' => $truncated];
    }

    public static function folders(?string $command = null, string $path = '', string $title = '', int $position = 0): array
    {
        $lock = LockManager::require('media-folders');
        try {
            $file = FileManagerState::root() . '/' . self::BOOKMARKS;
            $entry = FileManagerState::stat($file);
            $data = ['version' => 1, 'user' => Uploads::account(), 'bookmarks' => [], 'recent' => []];
            if ($entry !== null) {
                if (($entry['mode'] & 0170000) !== 0100000 || $entry['nlink'] !== 1 || $entry['size'] > 131072) {
                    throw FileOperationStore::error();
                }
                $raw = @file_get_contents($file, false, null, 0, 131073);
                $stored = $raw === false ? null : json_decode($raw, true, 12);
                if (($stored['version'] ?? null) !== 1 || !is_array($stored['bookmarks'] ?? null) || !is_array($stored['recent'] ?? null)) {
                    throw FileOperationStore::error();
                }
                if ($stored['user'] === $data['user']) {
                    $data = $stored;
                }
            }
            if ($command !== null) {
                self::editFolders($data, $command, $path, $title, $position);
                ProgressManager::atomicWrite($file, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }
            unset($data['user'], $data['version']);
            foreach (['bookmarks', 'recent'] as $list) {
                foreach ($data[$list] as &$item) {
                    try {
                        self::directory($item['path']);
                        $item['available'] = true;
                    } catch (JobError $failure) {
                        $item['available'] = false;
                    }
                }
                unset($item);
            }
            return $data;
        } finally {
            LockManager::release($lock);
        }
    }

    private static function editFolders(array &$data, string $command, string $path, string $title, int $position): void
    {
        FileManagerState::relative($path);
        if ($command === 'clear') {
            $data['recent'] = [];
            return;
        }
        if ($command === 'visit') {
            self::directory($path);
            $items = array_filter($data['recent'], static fn(array $item): bool => $item['path'] !== $path);
            $data['recent'] = array_slice([['path' => $path], ...$items], 0, 20);
            return;
        }
        $items = array_values(array_filter($data['bookmarks'], static fn(array $item): bool => $item['path'] !== $path));
        if ($command === 'save') {
            self::directory($path);
            if (strlen($title) > 180 || !preg_match('/\A[^\p{C}]*\z/uD', $title) || count($items) >= 50) {
                throw new JobError('media_bookmark', 'عنوان یا تعداد نشانک‌های پوشه معتبر نیست.', 422);
            }
            array_splice($items, min(max(0, $position), count($items)), 0,
                [['path' => $path, 'title' => $title === '' ? ($path === '' ? 'ریشهٔ دانلود' : basename($path)) : $title]]);
        } elseif ($command !== 'delete') {
            throw new JobError('media_bookmark', 'فرمان نشانک معتبر نیست.', 422);
        }
        $data['bookmarks'] = $items;
    }
}
