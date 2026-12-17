<?php
declare(strict_types=1);

final class MediaInventory
{
    private const PER_SLICE = 768;
    private const MAX_ENTRIES = 100000;
    private const MAX_CANDIDATES = 3500;
    private const HASH_SLICE = 16777216;

    /** @return array{entries: int, candidates: int} */
    public static function limits(): array
    {
        return ['entries' => self::MAX_ENTRIES, 'candidates' => self::MAX_CANDIDATES];
    }

    public static function scan(array &$task, array &$job, float $deadline): bool
    {
        $task['result'] ??= ['files' => 0, 'folders' => 0, 'bytes' => 0, 'partial' => false, 'skipped' => 0,
            'largest_files' => [], 'largest_folders' => [], 'empty' => [], 'orphan_candidates' => [],
            'types' => [], 'examined' => 0, 'started' => time()];
        $task['stack'] ??= [];
        $task['root_index'] ??= 0;
        $result =& $task['result'];
        $stack =& $task['stack'];
        for ($count = 0; $count < self::PER_SLICE && microtime(true) < $deadline; $count++) {
            if ($stack === []) {
                if ($task['root_index'] >= count($task['roots'])) {
                    $result['finished'] = time();
                    return true;
                }
                $path = $task['roots'][$task['root_index']++];
                try {
                    $entry = managerEntry($path, false, true);
                } catch (JobError $failure) {
                    $result['partial'] = true;
                    $result['skipped']++;
                    continue;
                }
                $task['root_identities'][] = ['path' => $path, 'identity' => MediaFiles::snapshot($entry)];
                if (($entry['mode'] & 0170000) === 0100000) {
                    self::file($task, $job, $path, $entry);
                    continue;
                }
                $stack[] = self::frame($path, $entry);
            }
            $level = count($stack) - 1;
            $frame =& $stack[$level];
            $job['current_file'] = $frame['path'];
            try {
                MediaFiles::confirm($frame['path'], $frame['identity']);
            } catch (JobError $failure) {
                $result['partial'] = true;
                $result['skipped']++;
                array_pop($stack);
                unset($frame);
                continue;
            }
            $iterator = new DirectoryIterator(fullPathFromRelative($frame['path']));
            if ($frame['next'] > 0) {
                try {
                    $iterator->seek($frame['next']);
                } catch (OutOfBoundsException $failure) {
                    $iterator = null;
                }
            }
            while ($iterator !== null && $iterator->valid() && $count < self::PER_SLICE && microtime(true) < $deadline) {
                $frame['next']++;
                $count++;
                if ($iterator->isDot()) {
                    $iterator->next();
                    continue;
                }
                $frame['children']++;
                if (++$result['examined'] > self::MAX_ENTRIES) {
                    $result['partial'] = true;
                    $result['limit'] = 'entries';
                    $result['finished'] = time();
                    return true;
                }
                $leaf = $iterator->getFilename();
                $iterator->next();
                if (str_ends_with($leaf, '.part') && valid_media_name(substr($leaf, 0, -5))) {
                    self::partialCandidate($task, $frame['path'], $leaf);
                    continue;
                }
                if (!valid_component($leaf) || strlen($frame['path']) + strlen($leaf) + 1 > 1000) {
                    $result['skipped']++;
                    continue;
                }
                $path = MediaFiles::path($frame['path'], $leaf);
                $full = fullPathFromRelative($path);
                $entry = FileManagerState::stat($full);
                try {
                    if ($entry === null) {
                        throw MediaFiles::changed();
                    }
                    managerSafeEntry($full, $entry, $frame['identity'][0], allowLinkedLeaf: true);
                } catch (JobError $failure) {
                    $result['skipped']++;
                    continue;
                }
                if (($entry['mode'] & 0170000) === 0040000) {
                    if ($level >= 31) {
                        $result['partial'] = true;
                        $result['skipped']++;
                        continue;
                    }
                    $stack[] = self::frame($path, $entry);
                    continue 2;
                }
                self::file($task, $job, $path, $entry);
                $frame['bytes'] += $entry['size'];
            }
            if ($iterator === null || !$iterator->valid()) {
                $after = managerEntry($frame['path'], true);
                $result['partial'] = $result['partial'] || $after === null || MediaFiles::snapshot($after) !== $frame['identity'];
                $result['folders']++;
                if ($frame['children'] === 0 && $frame['path'] !== '' && count($result['empty']) < 50) {
                    $result['empty'][] = $frame['path'];
                }
                self::top($result['largest_folders'], $frame['path'], $frame['bytes']);
                $frameBytes = $frame['bytes'];
                array_pop($stack);
                if ($level > 0) {
                    $stack[$level - 1]['bytes'] += $frameBytes;
                }
            }
            unset($frame);
        }
        return false;
    }

    public static function changedRoots(array $task): bool
    {
        foreach ($task['root_identities'] ?? [] as $root) {
            try {
                MediaFiles::confirm($root['path'], $root['identity']);
            } catch (JobError $failure) {
                return true;
            }
        }
        return false;
    }

    private static function frame(string $path, array $entry): array
    {
        return ['path' => $path, 'identity' => MediaFiles::snapshot($entry), 'next' => 0, 'bytes' => 0, 'children' => 0];
    }

    private static function file(array &$task, array &$job, string $path, array $entry): void
    {
        $result =& $task['result'];
        $size = $entry['size'];
        $result['files']++;
        $result['bytes'] += $size;
        $job['processed_files'] = $result['files'];
        $job['processed_bytes'] = $result['bytes'];
        self::top($result['largest_files'], $path, $size);
        $kind = match (MediaFiles::extension($path)) {
            'mkv' => 'mkv',
            'mp4' => 'mp4',
            'mp3', 'wav', 'flac', 'aac', 'm4a', 'ogg' => 'audio',
            'srt', 'vtt', 'ass', 'ssa' => 'subtitles',
            'zip', 'rar', '7z', 'gz', 'tar' => 'archives',
            'jpg', 'jpeg', 'png', 'gif', 'webp' => 'images',
            default => 'other',
        };
        $result['types'][$kind] = ($result['types'][$kind] ?? 0) + $size;
        if ($job['type'] === 'media-storage') {
            return;
        }
        if (count($task['files'] ?? []) >= self::MAX_CANDIDATES) {
            $result['partial'] = true;
            $result['limit'] = 'candidates';
            return;
        }
        if ($job['type'] !== 'media-export' || $entry['nlink'] === 1) {
            $task['files'][] = ['path' => $path, 'identity' => MediaFiles::snapshot($entry)];
        }
    }

    private static function top(array &$items, string $path, int $size): void
    {
        if (count($items) === 20 && $items[19]['bytes'] >= $size) {
            return;
        }
        $items[] = ['path' => $path, 'bytes' => $size];
        usort($items, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        $items = array_slice($items, 0, 20);
    }

    private static function partialCandidate(array &$task, string $parent, string $leaf): void
    {
        $result =& $task['result'];
        $partial = MediaFiles::path($parent, $leaf);
        $stat = FileManagerState::stat(fullPathFromRelative($partial));
        if ($stat === null || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            return;
        }
        $result['download_partial_bytes'] = ($result['download_partial_bytes'] ?? 0) + $stat['size'];
        if (count($result['orphan_candidates']) < 50) {
            $published = MediaFiles::path($parent, substr($leaf, 0, -5));
            $progress = new ProgressManager();
            $claim = $progress->readClaim($progress->destinationKey(fullPathFromRelative($published)));
            $result['orphan_candidates'][] = ['path' => $partial, 'bytes' => $stat['size'],
                'status' => $claim === null ? 'ownership_unverified' : 'claim_present'];
        }
    }

    public static function disk(string $root): array
    {
        $uploads = UploadStore::root();
        $pending = 0;
        if ($uploads !== null) {
            foreach (UploadStore::all($uploads) as $upload) {
                if (!Uploads::terminal($upload)) {
                    $pending += $upload['offset'];
                }
            }
        }
        $trash = 0;
        $staging = null;
        foreach (FileOperationStore::headers($root) + FileOperationStore::batchTrash($root) as $header) {
            if ($header['type'] === 'trash' && $header['state'] === 'completed' && !isset($header['consumed_by'])) {
                $trash += $header['total_bytes'] ?? 0;
            }
        }
        $free = @disk_free_space(DOWNLOAD_DIR);
        $total = @disk_total_space(DOWNLOAD_DIR);
        return ['volume_free' => $free === false ? null : $free, 'volume_total' => $total === false ? null : $total,
            'account_quota' => null, 'physical_bytes' => null, 'upload_committed_bytes' => $pending,
            'trash_recorded_bytes' => $trash, 'staging_physical_bytes' => $staging];
    }

    public static function hashStep(array $file, array &$cursor, float $deadline): ?string
    {
        $identity = $file['identity'];
        $path = $file['path'];
        MediaFiles::confirm($path, $identity);
        return self::hashStream($file, $cursor, $deadline, managerOpenFile($path, array_slice($identity, 0, 5)),
            static fn() => MediaFiles::confirm($path, $identity));
    }

    /** For merge-owned files under the already verified private staging directory. */
    public static function hashPrivateStep(string $path, array $identity, array &$cursor, float $deadline): ?string
    {
        $confirm = static function () use ($path, $identity): void {
            $entry = FileOperationRunner::named($path);
            if ($entry === null || MediaFiles::snapshot($entry) !== $identity || $entry['nlink'] !== 1) {
                throw MediaFiles::changed();
            }
        };
        $confirm();
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw MediaFiles::changed();
        }
        return self::hashStream(['path'=>$path,'identity'=>$identity], $cursor, $deadline, $stream, $confirm);
    }

    /** @param resource $in */
    private static function hashStream(array $file, array &$cursor, float $deadline, $in, Closure $confirm): ?string
    {
        $identity = $file['identity'];
        $offset = $cursor['offset'] ?? 0;
        try {
            $hash = self::hashContext($file, $cursor);
            $opened = fstat($in);
            if ($opened === false || MediaFiles::snapshot($opened) !== $identity || fseek($in, $offset) !== 0) {
                throw MediaFiles::changed();
            }
            $limit = min($identity[3], $offset + self::HASH_SLICE);
            while ($offset < $limit && microtime(true) < $deadline) {
                $data = fread($in, min(MediaFiles::BUFFER, $limit - $offset));
                if ($data === false || $data === '') {
                    throw MediaFiles::changed();
                }
                hash_update($hash, $data);
                $offset += strlen($data);
            }
            $stat = fstat($in);
            if ($stat === false || MediaFiles::snapshot($stat) !== $identity) {
                throw MediaFiles::changed();
            }
            $confirm();
        } finally {
            fclose($in);
        }
        if ($offset === $identity[3]) {
            $cursor = [];
            return hash_final($hash);
        }
        $cursor = ['offset' => $offset, 'context' => base64_encode(serialize($hash))];
        $cursor['mac'] = self::hashMac($file, $cursor);
        return null;
    }

    private static function hashMac(array $file, array $cursor): string
    {
        return hash_hmac('sha256', serialize([$file, $cursor['offset'], $cursor['context']]), FILMBAZ['password_hash']);
    }

    private static function hashContext(array $file, array $cursor): HashContext
    {
        if ($cursor === []) {
            return hash_init('sha256');
        }
        if (!is_int($cursor['offset'] ?? null) || $cursor['offset'] < 0 || $cursor['offset'] > $file['identity'][3]
            || !is_string($cursor['context'] ?? null) || strlen($cursor['context']) > 4096
            || !is_string($cursor['mac'] ?? null) || !hash_equals(self::hashMac($file, $cursor), $cursor['mac'])) {
            throw FileOperationStore::error();
        }
        $data = base64_decode($cursor['context'], true);
        $hash = $data === false ? null : @unserialize($data, ['allowed_classes' => [HashContext::class], 'max_depth' => 8]);
        if (!$hash instanceof HashContext || ($hash->__serialize()[0] ?? null) !== 'sha256') {
            throw FileOperationStore::error();
        }
        return $hash;
    }

    public static function fingerprint(array $file): string
    {
        $identity = $file['identity'];
        $path = $file['path'];
        $stream = managerOpenFile($path, array_slice($identity, 0, 5));
        try {
            $hash = hash_init('sha256');
            $span = min(65536, $identity[3]);
            foreach (array_unique([0, (int)floor(($identity[3] - $span) / 2), $identity[3] - $span]) as $offset) {
                $data = fseek($stream, $offset) === 0 ? stream_get_contents($stream, $span) : false;
                if ($data === false || strlen($data) !== $span) {
                    throw MediaFiles::changed();
                }
                hash_update($hash, $data);
            }
            MediaFiles::confirm($path, $identity);
            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
