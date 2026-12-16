<?php
declare(strict_types=1);

function fullPathFromRelative(string $relative): string
{
    $relative = FileManagerState::relative($relative);
    return rtrim(str_replace('\\', '/', DOWNLOAD_DIR), '/') . ($relative === '' ? '' : '/' . $relative);
}

function safeRelativePathFromRequest(string $key, string $default = ''): string
{
    $source = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
    $value = $source[$key] ?? $default;
    if (!is_string($value)) {
        throw new JobError('invalid_path', 'مسیر نسبی فایل معتبر نیست.', 400);
    }
    return FileManagerState::relative($value);
}

function managerEntry(string $relative, bool $mayBeMissing = false, bool $allowLinkedLeaf = false): ?array
{
    FileManagerState::relative($relative);
    $current = fullPathFromRelative('');
    $root = FileManagerState::stat($current);
    if ($root === null || ($root['mode'] & 0170000) !== 0040000 || !managerCanonical($current)) {
        throw new JobError('fm_root', 'پوشهٔ اصلی دانلود در دسترس نیست.', 503);
    }
    if ($relative === '') {
        return $root;
    }
    $parts = explode('/', $relative);
    $last = count($parts) - 1;
    foreach ($parts as $index => $component) {
        $current .= '/' . $component;
        $entry = FileManagerState::stat($current);
        if ($entry === null && $index === $last && $mayBeMissing && !is_link($current)) {
            return null;
        }
        if ($entry === null) {
            throw new JobError('fm_missing', 'فایل یا پوشهٔ درخواستی پیدا نشد.', 404);
        }
        managerSafeEntry($current, $entry, $root['dev'], $index < $last, $allowLinkedLeaf && $index === $last);
    }
    return $entry;
}

function managerCanonical(string $path, bool $checkLink = true): bool
{
    clearstatcache(true, $path);
    $real = realpath($path);
    if ($real === false || ($checkLink && is_link($path))) {
        return false;
    }
    $normalized = str_replace('\\', '/', $real);
    return $normalized === $path || FileManagerState::fold($normalized) === FileManagerState::fold($path);
}

function managerSafeEntry(string $path, array $entry, int $device, bool $directoryOnly = false, bool $allowLinkedLeaf = false,
    bool $listingCandidate = false): void
{
    $kind = $entry['mode'] & 0170000;
    if ($device !== $entry['dev'] || $entry['ino'] === 0
        || ($kind !== 0040000 && ($directoryOnly || $kind !== 0100000 || $entry['size'] < 0
            || (!$allowLinkedLeaf && $entry['nlink'] !== 1) || !valid_media_name(basename($path))))
        // The listing's regular-file candidates have a fresh lstat mode check above.
        // Confirm the link status again for every displayed row and every traversed directory.
        || !managerCanonical($path, !$listingCandidate || $kind !== 0100000)) {
        throw new JobError('fm_protected', 'مسیر دارای فایل داخلی، پیوند، عضو ویژه یا فایل‌سیستم دیگری است.', 409);
    }
}

/** @param list<int>|null $expected @return resource */
function managerOpenFile(string $relative, ?array $expected = null)
{
    $planned = managerEntry($relative);
    $full = fullPathFromRelative($relative);
    if ($relative === '' || ($planned['mode'] & 0170000) !== 0100000
        || ($expected !== null && !FileManagerState::matches($planned, $expected)) || ($stream = @fopen($full, 'rb')) === false) {
        throw new JobError('fm_file_unavailable', 'فایل قابل دریافت نیست.', 404);
    }
    try {
        $identity = FileManagerState::identity($planned);
        $opened = fstat($stream);
        if ($opened === false || $opened['nlink'] !== 1 || !FileManagerState::matches($opened, $identity)
            || !FileManagerState::matches(managerEntry($relative), $identity)) {
            throw new JobError('fm_path_changed', 'مسیر فایل هنگام بازکردن تغییر کرد.', 409);
        }
        return $stream;
    } catch (Throwable $failure) {
        fclose($stream);
        throw $failure;
    }
}

function listDirectoryItems(string $path = ''): array
{
    require_once __DIR__ . '/Browse.php';
    $result = FileManagerBrowse::page($path, array_replace(FileManagerBrowse::options([]), ['limit' => 400]));
    $result['truncated'] = $result['truncated'] || $result['pages'] > 1;
    return $result;
}

function managerGuard(string $path, array $identity, string $csrf): string
{
    return hash_hmac('sha256', $path . "\0" . implode(':', $identity), $csrf);
}

function e(string $value): string
{
    return escape_html($value);
}

function formatBytes(int $bytes): string
{
    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    $index = 0;
    $size = (float)$bytes;
    while ($size >= 1024 && $index < count($units) - 1) {
        $size /= 1024;
        $index++;
    }
    return number_format($size, $index === 0 ? 0 : 2) . ' ' . $units[$index];
}

function buildQuery(array $params = []): string
{
    return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function getParentRelativePath(string $relative): string
{
    return str_contains($relative, '/') ? substr($relative, 0, (int)strrpos($relative, '/')) : '';
}
