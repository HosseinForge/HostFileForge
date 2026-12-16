<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
touch_session();
session_write_close();

$lock = null;
$stream = null;
try {
    if (PHP_INT_SIZE < 8) {
        throw new JobError('fm_runtime', t('دریافت فایل به PHP ۶۴ بیتی نیاز دارد.'), 503);
    }
    $file = safeRelativePathFromRequest('file');
    $lock = LockManager::require('download-tree', LOCK_SH);
    $stream = managerOpenFile($file);
    $entry = fstat($stream);
    if ($entry === false) {
        throw new JobError('fm_file_unavailable', t('فایل قابل دریافت نیست.'), 404);
    }
    LockManager::release($lock);
    $lock = null;
    $inline = request_string($_GET, 'preview') === '1';
    $mime = $inline ? MediaFiles::previewMime($file, $stream) : 'application/octet-stream';
    $size = $entry['size'];
    $modified = min(time(), $entry['mtime']);
    $httpDate = gmdate('D, d M Y H:i:s', $modified) . ' GMT';
    $etag = 'W/"' . hash('sha256', implode(':', [...FileManagerState::identity($entry), $entry['ctime']])) . '"';
    $range = null;
    if ($method === 'GET') {
        $ifRange = request_string($_SERVER, 'HTTP_IF_RANGE');
        // The metadata ETag is weak. Only a mature exact date on an unchanged file is used for If-Range.
        if ($ifRange === '' || ($modified <= time() - 60 && $entry['ctime'] <= $modified && hash_equals($httpDate, $ifRange))) {
            $range = managerByteRange(request_string($_SERVER, 'HTTP_RANGE'), $size);
        }
    }
    header('Accept-Ranges: bytes');
    header('Last-Modified: ' . $httpDate);
    header('ETag: ' . $etag);
    header('Cache-Control: private, no-store, no-transform');
    if ($range === false) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        header('Content-Length: 0');
        return;
    }
    $start = $range[0] ?? 0;
    $length = $range === null ? $size : $range[1] - $start + 1;
    if ($start !== 0 && fseek($stream, $start, SEEK_SET) !== 0) {
        throw new JobError('fm_seek', t('رفتن به موقعیت درخواستی فایل امکان‌پذیر نیست.'), 503);
    }
    if ($range !== null) {
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $range[1] . '/' . $size);
    }
    $filename = basename($file);
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename=\"download\"; filename*=UTF-8''" . rawurlencode($filename));
    header('Content-Length: ' . $length);
    if ($method === 'GET') {
        while ($length > 0 && !connection_aborted()) {
            $buffer = @fread($stream, min(262144, $length));
            if ($buffer === false || $buffer === '') {
                error_log('HostFileForge download stream ended before its announced length');
                break;
            }
            echo $buffer;
            $length -= strlen($buffer);
            flush();
        }
    }
} catch (Throwable $failure) {
    if (!headers_sent()) {
        http_response_code($failure instanceof JobError ? $failure->httpStatus : 503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $failure instanceof JobError ? t($failure->getMessage()) : t('دریافت فایل کامل نشد.');
    }
} finally {
    if (is_resource($stream)) {
        fclose($stream);
    }
    LockManager::release($lock);
}

/** @return array{int,int}|false|null A normalized interval, unsatisfiable, or an ignored range. */
function managerByteRange(string $header, int $size): array|false|null
{
    // Unknown units and multi-range are served as a complete representation.
    if (!str_starts_with(strtolower($header), 'bytes=') || str_contains($header, ',')) {
        return null;
    }
    if (strlen($header) > 160 || !preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/iD', $header, $range)
        || ($range[1] === '' && $range[2] === '') || $size === 0) {
        return false;
    }
    if ($range[1] === '') {
        $suffix = parse_bytes($range[2]) ?? PHP_INT_MAX;
        return $suffix === 0 ? false : [max(0, $size - $suffix), $size - 1];
    }
    $start = parse_bytes($range[1]);
    $last = $range[2] === '' ? $size - 1 : (parse_bytes($range[2]) ?? PHP_INT_MAX);
    return $start === null || $start >= $size || $last < $start ? false : [$start, min($last, $size - 1)];
}
