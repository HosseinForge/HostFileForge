<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 3 || !getenv('FILMBAZ_CONFIG')) {
    exit(2);
}
$runtime = $argv[1];
$fixture = realpath(dirname((string)getenv('FILMBAZ_CONFIG')));
if ($fixture === false || !str_starts_with(basename($fixture), 'filmbaz-test-')) {
    exit(2);
}
require $runtime . '/bootstrap.php';
$fixture = str_replace('\\', '/', $fixture);
if (FILMBAZ['download_dir'] !== $fixture . '/dl' || FILMBAZ['state_dir'] !== $fixture . '/state') {
    exit(2);
}
StorageInitializer::ensure();

function probeDirectoryPublication(string $fixture): array
{
    $publisher = new DirectoryPublication();
    $publisher->requireAt($fixture);
    $source = $fixture . '/publication-source';
    $target = $fixture . '/publication-target';
    mkdir($source);
    mkdir($target);
    file_put_contents($source . '/sentinel', 'source fixture');

    // An empty destination exposes accidental replacement by portable POSIX rename.
    $replaced = $publisher->publish($source, $target);
    $preserved = is_file($source . '/sentinel') && !file_exists($target . '/sentinel');
    $published = !$replaced && rmdir($target) && $publisher->publish($source, $target);
    return ['replaced' => $replaced, 'preserved' => $preserved, 'published' => $published,
        'content' => $published ? file_get_contents($target . '/sentinel') : null, 'source_exists' => is_dir($source)];
}

function fixtureBatch(string $kind, string $folder, string $target, string $request): array
{
    define('DOWNLOAD_DIR', StorageInitializer::ensureRole('download'));
    require_once dirname(__DIR__) . '/downloadFileManager/lib/functions.php';
    require_once dirname(__DIR__) . '/downloadFileManager/lib/Operations.php';
    $items = [];
    foreach (new FilesystemIterator(fullPathFromRelative($folder), FilesystemIterator::SKIP_DOTS) as $entry) {
        $leaf = $entry->getFilename();
        $path = $folder . '/' . $leaf;
        $actual = managerEntry($path);
        $items[] = ['path'=>$path, 'guard'=>managerGuard($path, FileManagerState::identity($actual), 'fixture'),
            'destination'=>$kind === 'trash' ? null : $target . '/' . $leaf];
    }
    usort($items, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    return FileOperationQueue::enqueueBatch($kind, $items, $target, 'fixture', $request);
}

function expireFixtureMerge(string $id): bool
{
    $root = FileOperationStore::root() ?? throw new RuntimeException('Fixture queue is missing.');
    $job = FileOperationStore::header($root, $id) ?? throw new RuntimeException('Fixture job is missing.');
    $detail = FileOperationStore::detail($root, $id);
    $detail['stream_merge']['seal']['expires'] = time() - 1;
    $detail['stream_merge']['seal_mac'] = DirectoryMergeManifest::authenticate($job, $detail['stream_merge']['seal']);
    $job['preview_expires'] = time() - 1;
    FileOperationStore::saveDetail($root, $detail);
    FileOperationStore::saveHeader($root, $job);
    return true;
}

try {
    $action = $argv[2];
    $seconds = (float)($argv[4] ?? 4);
    $id = ($argv[3] ?? '') ?: null;
    $fault = !in_array($action, ['step', 'run-to-fault'], true) || ($argv[5] ?? '') === '' ? null :
        static function (string $point, array $job = []) use ($argv, $fixture): void {
            $bytes = (int)($job['committed_bytes'] ?? $job['bytes'] ?? 0);
            if ($point !== $argv[5] || $bytes < (int)($argv[6] ?? 0)) {
                return;
            }
            $effect = $argv[7] ?? 'crash';
            if ($effect !== 'crash' && $effect !== 'race') {
                throw new JobError($effect, 'Injected fixture fault.');
            }
            $marker = $fixture . '/file-operation-crash';
            $temporary = $marker . '.tmp';
            $encoded = json_encode(['point' => $point, 'bytes' => $bytes, 'peak_php_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $encoded) !== strlen($encoded) || !rename($temporary, $marker)) {
                throw new RuntimeException('Unable to write the fixture marker.');
            }
            if ($effect === 'race') {
                $deadline = microtime(true) + 10;
                do {
                    if (is_file($marker . '.resume')) {
                        return;
                    }
                    usleep(10000);
                    clearstatcache(true, $marker . '.resume');
                } while (microtime(true) < $deadline);
                throw new RuntimeException('Fixture competitor failed to release the publication barrier.');
            }
            for (;;) {
                usleep(25000);
            }
        };
    $result = match ($action) {
        'enqueue' => FileOperationQueue::enqueue($argv[3], ($argv[4] ?? '') ?: null,
            ($argv[5] ?? '') ?: null, '', '', ($argv[6] ?? '') ?: null, ($argv[7] ?? '') ?: null),
        'stream-copy' => FileOperationQueue::enqueue('copy', $argv[3], $argv[4], streamDirectoryCopy: true),
        'enqueue-batch' => fixtureBatch($argv[3], $argv[4], $argv[5], $argv[6]),
        'batch-results' => FileOperationQueue::batchResults($argv[3], (int)$argv[4]),
        'large-merge-prepare' => FileOperationQueue::prepareMerge($argv[3], $argv[4], $argv[5], $argv[6], $argv[8] ?? 'fixture', $argv[7]),
        'large-merge-review' => FileOperationQueue::mergeReview($argv[3], $argv[5] ?? 'fixture', (int)($argv[4] ?? 1)),
        'large-merge-expire' => expireFixtureMerge($argv[3]),
        'large-merge-approve' => FileOperationQueue::approveMerge($argv[3], $argv[6] ?? 'fixture', $argv[4], ($argv[5] ?? '') === 'yes'),
        'merge-preview' => FileOperationQueue::preview($argv[3], $argv[4], $argv[5], $argv[6], 'fixture'),
        'merge-enqueue' => FileOperationQueue::enqueue($argv[3], $argv[4], $argv[5], csrf: 'fixture',
            conflictPolicy: $argv[6], previewToken: $argv[7]),
        'reserve-upload' => Uploads::begin($argv[3], $argv[4], 1, hash('sha256', 'x'), bin2hex(random_bytes(16))),
        'cancel-upload' => Uploads::control($argv[3], 'cancel'),
        'overview' => FileOperationQueue::overview(),
        'directory-publication' => probeDirectoryPublication($fixture),
        'control' => FileOperationQueue::control($argv[3], $argv[4]),
        'retention' => FileOperationQueue::setRetention((int)$argv[3]),
        'schedule-retention' => FileOperationQueue::scheduleRetention(),
        'eligible' => FileOperationQueue::eligibleTrash(),
        'step', 'run-batch', 'run-to-fault' => FileOperationQueue::step($id, microtime(true) + $seconds, $fault),
        default => throw new InvalidArgumentException('Driver command.'),
    };
    if ($action === 'run-to-fault' || $action === 'run-batch') {
        $slices = $action === 'run-batch' ? 12 : 1024;
        for ($round = 1; $round < $slices && in_array($result['state'] ?? null, ['queued', 'running'], true); $round++) {
            $result = FileOperationQueue::step($id, microtime(true) + $seconds, $fault);
        }
    }
    echo json_encode(['result' => $result, 'peak_php_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (JobError $failure) {
    echo json_encode(['error' => $failure->reason, 'peak_php_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR), PHP_EOL;
}
