<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';

if (!isLoggedIn()) {
    json_response(['reason' => 'authentication', 'message' => t('برای استفاده از کتابخانه وارد شوید.')], 401);
}
$method = request_string($_SERVER, 'REQUEST_METHOD');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    json_response(['reason' => 'method'], 405);
}
if ($method === 'POST' && !csrf_valid()) {
    json_response(['reason' => 'csrf', 'message' => t('نشانهٔ امنیتی درخواست معتبر نیست.')], 403);
}
$csrf = csrf_token();
if ($method === 'POST') {
    touch_session();
}
session_write_close();
header('Cache-Control: no-store');

try {
    define('DOWNLOAD_DIR', StorageInitializer::ensureRole('download'));
    require_once __DIR__ . '/lib/functions.php';
    require_once __DIR__ . '/lib/Operations.php';
    $action = request_string($_GET, 'action');
    $path = request_string($_GET, 'path');
    $id = request_string($_GET, 'id');
    if ($method === 'GET') {
        if ($action === 'export') {
            MediaLibraryJobs::export($id, request_string($_GET, 'format'));
            exit;
        }
        json_response(match ($action) {
            'browse' => media_browse($path, request_string($_GET, 'page')),
            'info' => MediaFiles::information($path),
            'related-subtitles' => MediaFiles::relatedSubtitles($path),
            'text' => MediaFiles::text($path),
            'archive' => MediaArchive::inspect($path),
            'folders' => MediaFiles::folders(),
            'result' => MediaLibraryJobs::result($id, (int)request_string($_GET, 'page')),
            default => throw new JobError('media_action', t('درخواست کتابخانه معتبر نیست.'), 400),
        });
    }
    $type = strtolower(trim(explode(';', request_string($_SERVER, 'CONTENT_TYPE'), 2)[0]));
    $length = parse_bytes(request_string($_SERVER, 'CONTENT_LENGTH'));
    if ($type !== 'application/json' || $length === null || $length === 0 || $length > 131072) {
        throw new JobError('media_request', t('قالب یا اندازهٔ درخواست معتبر نیست.'), ($length ?? 0) > 131072 ? 413 : 400);
    }
    $body = file_get_contents('php://input', false, null, 0, $length + 1);
    $fields = is_string($body) && strlen($body) === $length ? json_decode($body, true, 12, JSON_THROW_ON_ERROR) : null;
    if (!is_array($fields) || !is_string($body) || !str_starts_with(ltrim($body), '{')) {
        throw new JobError('media_request', t('ساختار درخواست معتبر نیست.'), 400);
    }
    json_response(match ($action) {
        'plan' => MediaRename::plan(MediaFiles::selection($fields['paths'] ?? null), is_array($fields['rules'] ?? null) ? $fields['rules'] : [], $csrf),
        'enqueue' => MediaLibraryJobs::enqueue(request_string($fields, 'type'), $fields, $csrf),
        'control' => FileOperationQueue::control($id, request_string($fields, 'command')),
        'advance' => FileOperationQueue::step(FileOperationStore::id($id), microtime(true) + 2.5) ?? FileOperationQueue::status($id),
        'trash-duplicates' => MediaLibraryJobs::trashDuplicates($id, $fields),
        'folders' => MediaFiles::folders(request_string($fields, 'command'), request_string($fields, 'path'),
            request_string($fields, 'title'), is_int($fields['position'] ?? null) ? $fields['position'] : 0),
        default => throw new JobError('media_action', t('درخواست کتابخانه معتبر نیست.'), 400),
    });
} catch (JsonException $error) {
    json_response(['reason' => 'media_request', 'message' => t('ساختار JSON معتبر نیست.')], 400);
} catch (JobError $error) {
    json_response(['reason' => $error->reason, 'message' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $failure) {
    error_log('HostFileForge media library request could not be completed.');
    json_response(['reason' => 'media_storage', 'message' => t('درخواست کتابخانه کامل نشد.')], 503);
}

/** Reuse the File Manager's validated single-folder listing without exposing file identities. */
function media_browse(string $path, string $page): array
{
    require_once __DIR__ . '/lib/Browse.php';
    $listing = FileManagerBrowse::page($path, FileManagerBrowse::options(['limit' => '25', 'page' => $page]));
    $listing['items'] = array_map(static fn(array $item): array =>
        array_intersect_key($item, array_flip(['relative', 'name', 'is_dir', 'size'])), $listing['items']);
    return $listing;
}
