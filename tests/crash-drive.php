<?php
declare(strict_types=1);
namespace FilmBazCrash;

use DirectoryIterator;
use HashContext;
use HttpClient;
use JobError;
use JsonException;
use LockManager;
use Logger;
use Throwable;

// Hooks are scoped to this CLI process and can only run against the test launcher’s synthetic workspace.
if (PHP_SAPI !== 'cli' || $argc < 4 || !(getenv('FILMBAZ_CONFIG') ?: '')) {
    exit(2);
}
$testRoot = realpath(dirname((string)getenv('FILMBAZ_CONFIG')));
if ($testRoot === false || !preg_match('/\Afilmbaz-test-[a-zA-Z0-9_\-]+\z/D', basename($testRoot))) {
    exit(2);
}
require dirname(__DIR__) . '/bootstrap.php';
$normalized = str_replace('\\', '/', $testRoot);
if (str_replace('\\', '/', FILMBAZ['state_dir']) !== $normalized . '/state'
    || str_replace('\\', '/', FILMBAZ['download_dir']) !== $normalized . '/dl') {
    exit(2);
}

function reaches(string $point): void
{
    if ($_SERVER['argv'][1] !== $point) {
        return;
    }
    \file_put_contents($GLOBALS['testRoot'] . '/crash-marker', $point);
    // The test runner terminates this process before it can unwind the production call.
    for (;;) {
        usleep(100000);
    }
}

function temporaryPart($handle): bool
{
    $stream = stream_get_meta_data($handle);
    return str_ends_with($stream['uri'], '.part');
}

function fopen(string $path, string $mode)
{
    if ($_SERVER['argv'][1] === 'reject_publication_sync' && $mode === 'rb'
        && realpath($path) === realpath(FILMBAZ['download_dir'])) {
        return false;
    }
    if (str_ends_with($path, '.part') && $mode === 'x+b') {
        reaches('before_part');
        $handle = \fopen($path, $mode);
        reaches('after_part');
        return $handle;
    }
    return \fopen($path, $mode);
}

function fwrite($file, string $bytes)
{
    if (temporaryPart($file)) {
        reaches('before_fwrite');
        $written = \fwrite($file, $bytes);
        reaches('after_fwrite');
        return $written;
    }
    if ($_SERVER['argv'][1] === 'partial_json' && str_starts_with(basename(stream_get_meta_data($file)['uri']), 'tmp-')
        && str_starts_with($bytes, '{"version":')) {
        \fwrite($file, substr($bytes, 0, intdiv(strlen($bytes), 2)));
        reaches('partial_json');
    }
    return \fwrite($file, $bytes);
}

function fflush($file): bool
{
    $flushed = \fflush($file);
    if ($flushed && temporaryPart($file)) {
        reaches('after_flush');
    }
    return $flushed;
}

function fsync($file): bool
{
    $synced = \fsync($file);
    if ($synced && temporaryPart($file)) {
        reaches('after_fsync');
    }
    return $synced;
}

function rename(string $from, string $to): bool
{
    $job = null;
    if (str_starts_with(basename($to), 'job-')) {
        $job = json_decode((string)\file_get_contents($from), true);
        reaches('before_metadata_rename');
    }
    $renamed = \rename($from, $to);
    if ($renamed && $job !== null) {
        if ($job['status'] === 'queued' && $job['attempt'] === 0) {
            reaches('after_job_create');
        }
        if ($job['status'] === 'downloading' && $job['downloaded'] > 0) {
            reaches('after_checkpoint');
        }
        if ($job['status'] === 'retrying') {
            reaches('after_retry_state');
        }
        if ($job['status'] === 'completed') {
            reaches('after_completed');
        }
    }
    return $renamed;
}

function hash_update(HashContext $context, string $data): bool
{
    $result = \hash_update($context, $data);
    if ($result) {
        reaches('during_sha256');
    }
    return $result;
}

function link(string $part, string $final): bool
{
    reaches('before_link');
    $linked = \link($part, $final);
    if ($linked) {
        reaches('after_link');
    }
    return $linked;
}

function unlink(string $path): bool
{
    if (str_ends_with($path, '.part') && $_SERVER['argv'][1] === 'reject_partial_unlink') {
        return false;
    }
    $deleted = \unlink($path);
    if ($deleted && str_ends_with($path, '.part')) {
        reaches('after_partial_unlink');
    }
    if ($deleted && str_starts_with(basename($path), 'job-')) {
        reaches('after_job_unlink');
    }
    return $deleted;
}

foreach (['ProgressManager', 'Downloader'] as $name) {
    $code = file_get_contents(dirname(__DIR__) . '/lib/' . $name . '.php');
    if ($name === 'Downloader' && PHP_OS_FAMILY === 'Windows' && $argv[1] === 'reject_publication_sync') {
        // Exercise the non-Windows publication policy without altering Windows path and lock semantics.
        $code = str_replace("PHP_OS_FAMILY !== 'Windows' && !ProgressManager::syncDirectory(dirname(\$part))",
            '!ProgressManager::syncDirectory(dirname($part))', $code, $replacements);
        if ($replacements !== 1) {
            exit(2);
        }
    }
    $code = str_replace(
        'declare(strict_types=1);',
        'declare(strict_types=1); namespace FilmBazCrash;'
        . ' use \DirectoryIterator; use \HashContext; use \HttpClient; use \JobError;'
        . ' use \JsonException; use \LockManager; use \Logger; use \StorageInitializer; use \OptimizerMonitor; use \FileManagerState; use \Throwable;',
        $code
    );
    eval(substr($code, strlen('<?php')));
}

try {
    $downloader = new Downloader();
    $uid = $argv[3];
    reaches('before_create_dispatch');
    $result = match ($argv[2]) {
        'create' => $downloader->create($uid, $argv[4], '', $argv[5], ''),
        'step' => $downloader->step($uid),
        'pause' => $downloader->pause($uid),
        default => $downloader->change($uid, $argv[2]),
    };
} catch (JobError $e) {
    $result = ['error' => $e->reason, 'code' => $e->httpStatus];
}
echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
