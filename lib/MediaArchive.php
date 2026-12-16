<?php
declare(strict_types=1);

final class MediaArchive
{
    private const MIB = 1048576;
    private const MAX_RATIO = 100;
    private const MAX_DEPTH = 12;
    private const SIZE_LIMITS = [
        'members' => [400, 800],
        'entry_bytes' => [64 * self::MIB, 128 * self::MIB],
        'total_bytes' => [192 * self::MIB, 512 * self::MIB],
    ];


    public static function supported(): bool
    {
        return PHP_INT_SIZE === 8 && class_exists(ZipArchive::class)
            && method_exists(ZipArchive::class, 'getStreamIndex') && method_exists(ZipArchive::class, 'registerCancelCallback');
    }

    public static function limits(): array
    {
        $limits = [];
        foreach (self::SIZE_LIMITS as $key => [$default, $maximum]) {
            $setting = 'archive_max_' . $key;
            $value = array_key_exists($setting, FILMBAZ) ? FILMBAZ[$setting] : $default;
            if (!is_int($value) || $value < 1 || $value > $maximum) {
                throw new JobError('media_zip_config', 'مقدار یکی از سقف‌های ZIP معتبر نیست.', 422);
            }
            $limits[$key] = $value;
        }
        return $limits;
    }

    public static function limitView(): array
    {
        return ['effective' => self::limits(),
            'maximum' => array_map(static fn(array $bounds): int => $bounds[1], self::SIZE_LIMITS),
            'ratio' => self::MAX_RATIO, 'depth' => self::MAX_DEPTH];
    }

    private static function supportedZip(): void
    {
        if (!self::supported()) {
            throw new JobError('media_zip_unsupported', 'عملیات ZIP در این نسخهٔ PHP یا libzip در دسترس نیست.', 422);
        }
    }

    public static function target(string $path, bool $directory): array
    {
        self::supportedZip();
        FileManagerState::relative($path);
        if ($path === '' || (!$directory && (!valid_media_name(basename($path)) || MediaFiles::extension($path) !== 'zip'))) {
            throw new JobError('media_zip_target', 'نام مقصد ZIP یا پوشهٔ تازه معتبر نیست.', 422);
        }
        $parent = MediaFiles::directory(getParentRelativePath($path));
        if (managerEntry($path, true) !== null) {
            throw new JobError('media_exists', 'مقصد از قبل وجود دارد.', 409);
        }
        return array_slice(FileManagerState::identity($parent), 0, 3);
    }

    public static function inspect(string $path): array
    {
        self::supportedZip();
        $entry = MediaFiles::regular($path);
        if (MediaFiles::extension($path) !== 'zip' || $entry['size'] > self::limits()['total_bytes'] + self::MIB) {
            throw new JobError('media_zip_size', 'اندازه یا نوع فایل ZIP در محدودهٔ مجاز نیست.', 422);
        }
        $identity = MediaFiles::snapshot($entry);
        $zip = self::open(fullPathFromRelative($path));
        try {
            $members = self::members($zip);
            MediaFiles::confirm($path, $identity);
            return ['identity' => $identity, 'members' => $members, 'bytes' => array_sum(array_column($members, 'size')),
                'compressed_bytes' => array_sum(array_column($members, 'compressed'))];
        } finally {
            $zip->close();
        }
    }

    private static function open(string $path): ZipArchive
    {
        $entries = self::centralDirectoryCount($path);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new JobError('media_zip_invalid', 'ساختار ZIP قابل تأیید نیست.', 422);
        }
        if ($zip->numFiles !== $entries) {
            $zip->close();
            throw new JobError('media_zip_invalid', 'تعداد واقعی اعضای ZIP با فهرست ثبت‌شده برابر نیست.', 422);
        }
        return $zip;
    }

    /** Bound libzip's input before it allocates the central directory. */
    private static function centralDirectoryCount(string $path): int
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new JobError('media_zip_invalid', 'ZIP قابل خواندن نیست.', 422);
        }
        try {
            $stat = fstat($stream);
            $size = $stat['size'] ?? 0;
            $start = max(0, $size - 65557);
            $tail = fseek($stream, $start) === 0 ? stream_get_contents($stream, 65557) : false;
        } finally {
            fclose($stream);
        }
        if (!is_string($tail)) {
            throw new JobError('media_zip_invalid', 'فهرست ZIP قابل خواندن نیست.', 422);
        }
        $positions = [];
        for ($offset = 0; ($next = strpos($tail, "PK\x05\x06", $offset)) !== false; $offset = $next + 4) {
            $positions[] = $next;
        }
        $limit = self::limits()['members'];
        foreach (array_reverse($positions) as $position) {
            $end = strlen($tail) - $position;
            $info = $end < 22 ? false : unpack('vdisk/vstart_disk/vlocal/vtotal/Vbytes/Voffset/vcomment', $tail, $position + 4);
            if ($info !== false && $end === 22 + $info['comment']) {
                if ($info['disk'] !== 0 || $info['start_disk'] !== 0 || $info['local'] !== $info['total']
                    || $info['total'] < 1 || $info['total'] > $limit || $info['bytes'] > self::MIB
                    || $info['offset'] + $info['bytes'] !== $start + $position) {
                    throw new JobError('media_zip_count', 'فهرست ZIP از سقف اعضا، حجم یا قالب پشتیبانی‌شده خارج است.', 422);
                }
                return $info['total'];
            }
        }
        throw new JobError('media_zip_invalid', 'پایان فهرست ZIP معتبر نیست.', 422);
    }

    private static function fold(string $name): string
    {
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    public static function memberName(string $name, bool $directory): string
    {
        $name = $directory ? substr($name, 0, -1) : $name;
        if ($name === '' || substr_count($name, '/') >= self::MAX_DEPTH || strlen($name) > 800
            || FileManagerState::relative($name) !== $name
            || (!$directory && (!valid_media_name(basename($name))
                || in_array(MediaFiles::extension($name), ['zip', 'rar', '7z', 'tar', 'gz'], true)))) {
            throw new JobError('media_zip_member', 'ZIP دارای مسیر یا نوع فایل غیرمجاز است.', 422);
        }
        return $name;
    }

    private static function members(ZipArchive $zip): array
    {
        $limits = self::limits();
        if ($zip->numFiles < 1 || $zip->numFiles > $limits['members']) {
            throw new JobError('media_zip_count', 'تعداد اعضای ZIP خارج از محدودهٔ مجاز است.', 422);
        }
        $nodes = [];
        $members = [];
        $bytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false || !$zip->getExternalAttributesIndex($index, $system, $attributes)) {
                throw new JobError('media_zip_invalid', 'اطلاعات یکی از اعضای ZIP ناقص است.', 422);
            }
            $directory = str_ends_with($stat['name'], '/');
            $path = self::memberName($stat['name'], $directory);
            $kind = $system === ZipArchive::OPSYS_UNIX ? ($attributes >> 16) & 0170000 : 0;
            $size = $stat['size'];
            $compressed = $stat['comp_size'];
            if (($kind !== 0 && $kind !== ($directory ? 0040000 : 0100000))
                || ($directory && $size !== 0) || $size < 0 || $compressed < 0 || $size > $limits['entry_bytes']
                || $size > max(1, $compressed) * self::MAX_RATIO || $size > $limits['total_bytes'] - $bytes
                || ($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE
                || !in_array($stat['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
                throw new JobError('media_zip_limit', 'ZIP دارای نوع عضو ویژه، رمزگذاری یا اندازه و نسبت غیرمجاز است.', 422);
            }
            self::register($nodes, $path, $directory, true);
            $bytes += $size;
            $members[] = ['path' => $path, 'directory' => $directory, 'size' => $size, 'compressed' => $compressed, 'crc' => $stat['crc']];
        }
        return $members;
    }

    private static function register(array &$nodes, string $path, bool $directory, bool $explicit): void
    {
        $key = self::fold($path);
        $node = $nodes[$key] ?? null;
        if ($node !== null && ($path !== $node['path'] || !$directory || !$node['directory']
            || ($explicit && $node['explicit']))) {
            throw new JobError('media_zip_collision', 'نام‌های تکراری یا مسیرهای متعارض در ZIP وجود دارند.', 422);
        }
        $nodes[$key] = ['path' => $path, 'directory' => $directory, 'explicit' => $explicit || ($node['explicit'] ?? false)];
        $parent = getParentRelativePath($path);
        if ($parent !== '') {
            self::register($nodes, $parent, true, false);
        }
    }

    public static function advance(string $root, array &$task, array &$job, Closure $checkpoint,
        float $deadline, ?Closure $fault): bool
    {
        self::supportedZip();
        $directory = $job['type'] === 'media-extract';
        $workspace = self::workspace($root, $task, $job, $checkpoint);
        $payload = $workspace . ($directory ? '/tree' : '/archive.zip');
        if (in_array($job['phase'], ['publishing', 'published'], true)) {
            self::publish($task, $job, $payload, $directory, $checkpoint, $fault);
            self::cleanup($root, $task, $job);
            return true;
        }
        if (microtime(true) >= $deadline) {
            return false;
        }
        if ($directory) {
            if (!self::extract($task, $job, $payload, $deadline, $checkpoint)) {
                return false;
            }
        } else {
            self::create($task, $job, $payload, $deadline);
        }
        $entry = FileManagerState::stat($payload);
        if ($entry === null || !managerCanonical($payload)) {
            throw FileOperationStore::error();
        }
        UploadStore::syncParent($payload);
        $task['publication'] = FileManagerState::identity($entry);
        $job['phase'] = 'publishing';
        $checkpoint();
        return false;
    }

    private static function workspace(string $root, array &$task, array &$job, Closure $checkpoint): string
    {
        $stage = FileOperationStore::staging($root);
        $stat = $stage === null ? null : FileManagerState::stat($stage);
        if (($stat['dev'] ?? null) !== $task['parent'][0]) {
            $stage = FileOperationStore::staging($root, true, true);
        }
        if ($stage === null || (FileManagerState::stat($stage)['dev'] ?? null) !== $task['parent'][0]) {
            throw new JobError('fm_cross_volume', 'روی Volume مقصد به فضای موقت خصوصی نیاز است.', 422);
        }
        $workspace = $stage . '/media-' . $job['id'];
        $stat = FileManagerState::stat($workspace);
        if (!isset($task['workspace'])) {
            self::requireSpace($stage, 0);
            if ($stat !== null || !@mkdir($workspace, 0700)) {
                throw FileOperationStore::error();
            }
            $stat = FileManagerState::stat($workspace);
            UploadStore::syncParent($workspace);
            if ($stat === null) {
                throw FileOperationStore::error();
            }
            $task['workspace'] = ['path' => $workspace, 'identity' => FileManagerState::identity($stat)];
            $job['phase'] = 'transfer';
            $checkpoint();
        } elseif ($stat === null && $job['phase'] === 'published') {
            return $workspace;
        } elseif ($workspace !== $task['workspace']['path'] || !FileManagerState::matches($stat, $task['workspace']['identity'])
            || !managerCanonical($workspace)) {
            throw FileOperationStore::error();
        }
        return $workspace;
    }

    private static function create(array &$task, array &$job, string $payload, float $deadline): void
    {
        $files = [];
        $nodes = [];
        $bytes = 0;
        $limits = self::limits();
        foreach ($task['sources'] as $source) {
            self::collect($source, basename($source), $files, $nodes, $bytes, $deadline, $limits);
        }
        if ($files === []) {
            throw new JobError('media_zip_empty', 'عضوی برای ساخت ZIP وجود ندارد.', 422);
        }
        self::requireSpace(dirname($payload), $bytes + self::MIB);
        if (FileOperationStore::exists($payload)) {
            self::remove($payload);
        }
        $archive = new ZipArchive();
        if ($archive->open($payload, ZipArchive::CREATE | ZipArchive::EXCL) !== true
            || !$archive->registerCancelCallback(static fn(): int => (int)(microtime(true) >= $deadline))) {
            throw new JobError('media_zip_write', 'ایجاد ZIP خصوصی ممکن نشد.', 507);
        }
        foreach ($files as $item) {
            $full = fullPathFromRelative($item['source']);
            $ok = $item['directory'] ? $archive->addEmptyDir($item['path']) : $archive->addFile($full, $item['path']);
            if (!$ok || (!$item['directory'] && !$archive->setCompressionName($item['path'], ZipArchive::CM_STORE))) {
                $archive->unchangeAll();
                @$archive->close();
                throw new JobError('media_zip_write', 'ثبت عضو ZIP ممکن نشد.', 507);
            }
        }
        if (!@$archive->close()) {
            $archive->unchangeAll();
            @$archive->close();
            throw new JobError('media_zip_budget', 'نوشتن ZIP در بودجهٔ این گام کامل نشد. مجموعهٔ کوچک‌تری انتخاب کنید.', 422);
        }
        foreach ($files as $item) {
            MediaFiles::confirm($item['source'], $item['identity']);
        }
        $check = self::open($payload);
        try {
            if ($check->numFiles !== count($files)) {
                throw new JobError('media_zip_invalid', 'فهرست ZIP با ورودی مطابقت ندارد.', 422);
            }
        } finally {
            $check->close();
        }
        self::syncFile($payload);
        $job['total_files'] = $job['processed_files'] = count($files);
        $job['total_bytes'] = $job['committed_bytes'] = $bytes;
        $task['result'] = ['entries' => count($files), 'bytes' => $bytes, 'target' => $task['target']];
    }

    /** @param-out int $bytes The total never exceeds the configured bound. */
    private static function collect(string $source, string $name, array &$files, array &$nodes, int &$bytes, float $deadline,
        array $limits): void
    {
        if (count($files) >= $limits['members'] || microtime(true) >= $deadline) {
            throw new JobError('media_zip_count', 'تعداد اعضا یا زمان گردآوری ZIP بیش از بودجه است.', 422);
        }
        $stat = managerEntry($source);
        $directory = ($stat['mode'] & 0170000) === 0040000;
        self::memberName($directory ? $name . '/' : $name, $directory);
        self::register($nodes, $name, $directory, true);
        $total = $directory ? $bytes : self::checkedTotal($bytes, $stat['size'], $limits['entry_bytes'], $limits['total_bytes']);
        $files[] = ['source' => $source, 'path' => $name, 'directory' => $directory, 'identity' => MediaFiles::snapshot($stat)];
        if (!$directory) {
            $bytes = $total;
            return;
        }
        foreach (new FilesystemIterator(fullPathFromRelative($source), FilesystemIterator::SKIP_DOTS) as $entry) {
            $leaf = $entry->getFilename();
            self::collect(MediaFiles::path($source, $leaf), $name . '/' . $leaf, $files, $nodes, $bytes, $deadline, $limits);
        }
    }

    private static function checkedTotal(int $bytes, mixed $size, int $entryLimit, int $totalLimit): int
    {
        if ($bytes >= 0 && $bytes <= $totalLimit && is_int($size) && $size >= 0
            && $size <= $entryLimit && $size <= $totalLimit - $bytes) {
            $total = $bytes + $size;
            if (is_int($total)) {
                return $total;
            }
        }
        throw new JobError('media_zip_size', 'حجم عضو یا مجموع فایل‌ها از سقف ZIP بیشتر است.', 422);
    }

    private static function extract(array &$task, array &$job, string $payload, float $deadline, Closure $checkpoint): bool
    {
        $ops = new FileManagerOperations(new ProgressManager());
        $ops->requireDirectoryPublication($task['target']);
        $source = $task['source'];
        MediaFiles::confirm($source, $task['source_identity']);
        self::directory($payload);
        $zip = self::open(fullPathFromRelative($source));
        try {
            if (!isset($task['members'])) {
                $task['members'] = self::members($zip);
                $task['index'] = 0;
                $task['bytes'] = 0;
                $checkpoint();
            }
            $members = $task['members'];
            $job['total_files'] = count($members);
            $job['total_bytes'] = array_sum(array_column($members, 'size'));
            self::requireSpace(dirname($payload), max(0, $job['total_bytes'] - $task['bytes']));
            for ($n = 0; $n < 20 && $task['index'] < count($members) && microtime(true) < $deadline; $n++) {
                $index = $task['index'];
                $member = $members[$index];
                $path = $payload . '/' . $member['path'];
                self::makeParents($payload, $member['directory'] ? $member['path'] : getParentRelativePath($member['path']));
                if (!$member['directory']) {
                    try {
                        self::extractFile($zip, $index, $path, $member, $deadline);
                    } catch (JobError $failure) {
                        if ($failure->reason !== 'media_zip_budget') {
                            throw $failure;
                        }
                        // A slice that already committed another member is not a full attempt for this member.
                        $task['member_attempts'] = ($task['member_attempts'] ?? 0) + (int)($n === 0);
                        if ($task['member_attempts'] >= 3) {
                            throw $failure;
                        }
                        $checkpoint();
                        return false;
                    }
                    $stat = FileManagerState::stat($path);
                    if ($stat === null) {
                        throw FileOperationStore::error();
                    }
                    $task['verified'][$index] = MediaFiles::snapshot($stat);
                }
                MediaFiles::confirm($source, $task['source_identity']);
                $task['bytes'] += $member['size'];
                unset($task['member_attempts']);
                $task['index']++;
                $job['committed_bytes'] = $task['bytes'];
                $job['processed_files'] = $task['index'];
                $checkpoint();
            }
        } finally {
            $zip->close();
        }
        $task['result'] = ['entries' => $task['index'], 'bytes' => $task['bytes'], 'target' => $task['target']];
        return $task['index'] === count($task['members']);
    }

    private static function confirmExtracted(array $task, string $payload): void
    {
        $expected = [];
        foreach ($task['members'] as $index => $member) {
            $path = $member['path'];
            $expected[$path] = $member['directory'] ? null : $task['verified'][$index];
            for ($parent = getParentRelativePath($path); $parent !== ''; $parent = getParentRelativePath($parent)) {
                $expected[$parent] = null;
            }
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($payload, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $item) {
            $full = str_replace('\\', '/', $item->getPathname());
            $relative = substr($full, strlen($payload) + 1);
            $stat = FileManagerState::stat($full);
            if (!array_key_exists($relative, $expected) || $stat === null || !managerCanonical($full)
                || ($expected[$relative] === null ? ($stat['mode'] & 0170000) !== 0040000
                    : MediaFiles::snapshot($stat) !== $expected[$relative])) {
                throw MediaFiles::changed();
            }
            unset($expected[$relative]);
        }
        if ($expected !== []) {
            throw MediaFiles::changed();
        }
    }

    private static function makeParents(string $base, string $relative): void
    {
        $path = $base;
        foreach ($relative === '' ? [] : explode('/', $relative) as $component) {
            $path .= '/' . $component;
            self::directory($path);
        }
    }

    private static function directory(string $path): void
    {
        if (!FileOperationStore::exists($path) && !@mkdir($path, 0755)) {
            throw FileOperationStore::error();
        }
        $directory = FileManagerState::stat($path);
        if ($directory === null || ($directory['mode'] & 0170000) !== 0040000 || !managerCanonical($path)) {
            throw FileOperationStore::error();
        }
        UploadStore::syncParent($path);
    }

    private static function extractFile(ZipArchive $zip, int $index, string $path, array $member, float $deadline): void
    {
        if (FileOperationStore::exists($path)) {
            self::remove($path);
        }
        $input = $zip->getStreamIndex($index);
        if ($input === false) {
            throw new JobError('media_zip_crc', 'خواندن عضو ZIP ممکن نشد.', 422);
        }
        $output = open_private_file($path, 'x+b');
        if ($output === false) {
            fclose($input);
            throw FileOperationStore::error();
        }
        $size = 0;
        $hash = hash_init('crc32b');
        try {
            while (!feof($input)) {
                if (microtime(true) >= $deadline) {
                    throw new JobError('media_zip_budget', 'استخراج این عضو در بودجهٔ یک گام کامل نشد.', 422);
                }
                $data = @fread($input, min(MediaFiles::BUFFER, $member['size'] - $size + 1));
                if ($data === false || ($data === '' && !feof($input))) {
                    throw new JobError('media_zip_crc', 'جریان عضو ZIP معیوب است.', 422);
                }
                $size += strlen($data);
                if ($size > $member['size']) {
                    throw new JobError('media_zip_limit', 'حجم استخراج‌شده بیشتر از مقدار اعلام‌شده است.', 422);
                }
                if ($data !== '' && fwrite($output, $data) !== strlen($data)) {
                    throw new JobError('media_zip_write', 'نوشتن کامل عضو ZIP ممکن نشد.', 507);
                }
                hash_update($hash, $data);
            }
            if ($size !== $member['size'] || hash_final($hash) !== sprintf('%08x', $member['crc'])) {
                throw new JobError('media_zip_crc', 'طول یا CRC عضو ZIP برابر نیست.', 422);
            }
            if (!rewind($output)) {
                throw FileOperationStore::error();
            }
            UploadTransfer::checkContent($output);
            if (!fflush($output) || !@chmod($path, 0644) || !fsync($output)) {
                throw FileOperationStore::error();
            }
        } finally {
            fclose($input);
            fclose($output);
        }
        UploadStore::syncParent($path);
    }

    private static function syncFile(string $path): void
    {
        $stream = @fopen($path, 'r+b');
        if ($stream === false) {
            throw FileOperationStore::error();
        }
        try {
            if (!fsync($stream) || !@chmod($path, 0644)) {
                throw FileOperationStore::error();
            }
        } finally {
            fclose($stream);
        }
    }

    private static function requireSpace(string $directory, int|float $bytes): void
    {
        $free = @disk_free_space($directory);
        if ($free === false || $free < $bytes + 16 * self::MIB) {
            throw new JobError('media_zip_space', 'فضای موقت برای دادهٔ باقی‌مانده کافی نیست.', 507);
        }
    }

    private static function publish(array &$task, array &$job, string $payload, bool $directory,
        Closure $checkpoint, ?Closure $fault): void
    {
        $lock = LockManager::require('download-tree');
        try {
            $relative = $task['target'];
            $target = fullPathFromRelative($relative);
            $parent = MediaFiles::directory(getParentRelativePath($relative));
            $entry = managerEntry($relative, true, true);
            if (array_slice(FileManagerState::identity($parent), 0, 3) !== $task['parent']) {
                throw MediaFiles::changed();
            }
            if ($entry === null && $job['phase'] === 'publishing') {
                if (!FileManagerState::matches(FileManagerState::stat($payload), $task['publication']) || !managerCanonical($payload)) {
                    throw MediaFiles::changed();
                }
                $ops = new FileManagerOperations(new ProgressManager());
                if ($directory) {
                    $ops->requireDirectoryPublication($relative);
                    self::confirmExtracted($task, $payload);
                }
                $published = $directory ? $ops->publishDirectory($payload, $target) : @link($payload, $target);
                if (!$published) {
                    throw new JobError('media_zip_publication', 'انتشار بدون جایگزینی انجام نشد.', 409);
                }
                $fault?->__invoke('media_archive_after_publication', $job);
                $entry = managerEntry($relative, false, true);
            }
            if (!FileManagerState::matches($entry, $task['publication'])) {
                throw MediaFiles::changed();
            }
            UploadStore::syncParent($target);
            $job['published_identity'] = $task['publication'];
            $job['phase'] = 'published';
            $checkpoint();
        } finally {
            LockManager::release($lock);
        }
    }

    public static function cleanup(string $root, array $task, array $job): void
    {
        if (!isset($task['workspace'])) {
            return;
        }
        $path = $task['workspace']['path'];
        $parent = dirname($path);
        if (($parent !== FileOperationStore::staging($root) && $parent !== FileOperationStore::staging($root, true))
            || basename($path) !== 'media-' . $job['id']) {
            throw FileOperationStore::error();
        }
        $entry = FileManagerState::stat($path);
        if ($entry === null) {
            return;
        }
        if (!FileManagerState::matches($entry, $task['workspace']['identity'])) {
            throw FileOperationStore::error();
        }
        self::remove($path, $job['phase'] === 'published' ? ($task['publication'] ?? null) : null);
        UploadStore::syncParent($path);
    }

    private static function remove(string $path, ?array $publishedFile = null): void
    {
        $entry = FileManagerState::stat($path);
        if ($entry === null || !managerCanonical($path)) {
            throw FileOperationStore::error();
        }
        $type = $entry['mode'] & 0170000;
        if ($type === 0040000) {
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $child) {
                self::remove(str_replace('\\', '/', $child->getPathname()), $publishedFile);
            }
            if (@rmdir($path)) {
                return;
            }
        } elseif ($type === 0100000 && ($entry['nlink'] === 1
            || ($entry['nlink'] === 2 && $publishedFile !== null && FileManagerState::matches($entry, $publishedFile))) && @unlink($path)) {
            return;
        }
        throw FileOperationStore::error();
    }
}
