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
define('DOWNLOAD_DIR', FILMBAZ['download_dir']);
require $runtime . '/downloadFileManager/lib/functions.php';
require $runtime . '/downloadFileManager/lib/Operations.php';

try {
    $action = $argv[2];
    $source = $argv[3] ?? '';
    $destination = $argv[4] ?? '';
    $at = $argv[5] ?? '';
    $effect = $argv[6] ?? '';
    $hits = 0;
    $operation = new FileManagerOperations(new ProgressManager(), static function (string $point) use ($at, $effect, $fixture, $source, $destination, &$hits): void {
        if ($point !== $at) {
            return;
        }
        if ($effect === 'second_permission' && ++$hits === 1) {
            return;
        }
        if ($effect === 'crash') {
            file_put_contents($fixture . '/fm-crash-marker', $point);
            for (;;) {
                usleep(25000);
            }
        }
        if ($effect === 'gate') {
            file_put_contents($fixture . '/fm-crash-marker', $point);
            $until = microtime(true) + 6;
            do {
                clearstatcache(true, $fixture . '/release-manager');
                if (is_file($fixture . '/release-manager')) {
                    return;
                }
                usleep(25000);
            } while (microtime(true) < $until);
            throw new JobError('fixture_sync', 'مهلت هماهنگی آزمون تمام شد.');
        }
        if ($effect === 'compete') {
            file_put_contents(fullPathFromRelative($destination), 'competing bytes');
        } elseif ($effect === 'modify') {
            file_put_contents(fullPathFromRelative($source), 'changed source', FILE_APPEND);
        } elseif ($effect === 'slow') {
            usleep(1200000);
        } else {
            $code = match ($effect) { 'quota' => 'fm_quota', 'space' => 'fm_space', 'permission', 'second_permission' => 'fm_permission', default => 'fixture_io' };
            throw new JobError($code, 'خطای کنترل‌شدهٔ آزمون');
        }
    }, $effect === 'slow' ? 1 : 10);
    if ($action === 'list') {
        $result = listDirectoryItems($source);
        $result['memory'] = memory_get_peak_usage(true);
    } elseif ($action === 'recover') {
        $result = $operation->recover($source);
    } elseif ($action === 'mkdir') {
        $result = $operation->createDirectory($source);
    } elseif ($action === 'status') {
        $result = FileManagerState::pending();
    } else {
        $result = $operation->run($action, $source, $destination === '' ? null : $destination);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (JobError $failure) {
    echo json_encode(['status' => 'rejected', 'reason' => $failure->reason], JSON_THROW_ON_ERROR), PHP_EOL;
}
