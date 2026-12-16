<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

try {
    $job = new Downloader();
    $uid = $argv[2] ?? '';
    $data = match ($argv[1]) {
        'create' => $job->create($uid, $argv[3], '', $uid . '.mkv', $argv[4] ?? ''),
        'create_named' => $job->create($uid, $argv[3], $argv[4], $argv[5], ''),
        'step' => $job->step($uid),
        'status' => $job->get($uid),
        'list' => $job->jobs(),
        'cancel' => $job->cancel($uid),
        'filename' => ['filename' => $job->filename($argv[3])],
        'normalize' => ['url' => (new HttpClient())->normalizeUrl($argv[3])],
        default => $job->change($uid, $argv[1], $argv[3] ?? ''),
    };
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (JobError $e) {
    echo json_encode(['error' => $e->reason, 'code' => $e->httpStatus], JSON_THROW_ON_ERROR), PHP_EOL;
}
