<?php
declare(strict_types=1);

/** Project bounded existing records into dashboard values without executing work. */
final class DashboardSnapshot
{
    private const DOWNLOAD_ENTRIES = 768;
    private const DOWNLOAD_RECORDS = 96;
    private const RECENT_LIMIT = 8;
    private const ACTIVE = ['queued', 'running', 'retry_wait'];
    private const ATTENTION = ['failed', 'partially_completed', 'recovery_required'];

    public static function read(): array
    {
        $sources = $recent = [];
        $totals = ['active' => 0, 'paused' => 0, 'attention' => 0];
        $complete = true;
        foreach (['downloads' => self::downloads(...), 'uploads' => self::uploads(...), 'operations' => self::operations(...)] as $key => $load) {
            try {
                [$rows, $coverage] = $load();
            } catch (RuntimeException $error) {
                $rows = [];
                $coverage = 'unavailable';
            }
            $counts = ['active' => 0, 'paused' => 0, 'attention' => 0];
            foreach ($rows as $row) {
                if (in_array($row['state'], self::ACTIVE, true)) {
                    $counts['active']++;
                } elseif ($row['state'] === 'paused') {
                    $counts['paused']++;
                } elseif (in_array($row['state'], self::ATTENTION, true)) {
                    $counts['attention']++;
                }
                $recent[] = $row;
            }
            foreach ($counts as $counter => $value) {
                $totals[$counter] += $value;
            }
            $complete = $complete && $coverage === 'complete';
            $sources[$key] = ['coverage' => $coverage] + $counts;
        }
        usort($recent, static fn(array $a, array $b): int => [$b['at'], $b['route'], $b['name']] <=> [$a['at'], $a['route'], $a['name']]);
        try {
            $worker = OptimizerMonitor::observedWorker();
        } catch (RuntimeException $error) {
            $worker = null;
        }
        return [
            'sources' => $sources, 'totals' => $totals, 'complete' => $complete,
            'recent' => array_slice($recent, 0, self::RECENT_LIMIT), 'captured' => time(),
            'worker' => $worker, 'free_bytes' => self::storage(),
            'mode' => (new DirectoryPublication())->mode(), 'php' => PHP_VERSION,
        ];
    }

    private static function downloads(): array
    {
        $root = StorageInitializer::configuredPath('state');
        if ($root === null) {
            return [[], 'unavailable'];
        }
        StorageInitializer::inspectDirectory($root);
        $manager = new ProgressManager(initialize: false);
        $rows = [];
        $coverage = 'complete';
        $entries = $records = 0;
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (++$entries > self::DOWNLOAD_ENTRIES) {
                $coverage = 'partial';
                break;
            }
            if (!preg_match('/\Ajob-([A-Za-z0-9_-]{1,80})\.json\z/D', $entry->getFilename(), $match)) {
                continue;
            }
            if (++$records > self::DOWNLOAD_RECORDS) {
                $coverage = 'partial';
                break;
            }
            try {
                $job = $manager->read($match[1]);
            } catch (JobError $error) {
                $coverage = 'partial';
                continue;
            }
            if ($job === null) {
                $coverage = 'partial';
                continue;
            }
            $state = match ($job['status']) {
                'retrying' => 'retry_wait',
                'downloading', 'verifying', 'finalizing', 'deleting_partial' => 'running',
                'deleted_partial' => 'cancelled',
                default => $job['status'],
            };
            $rows[] = self::row('download', $state, $job['file'], $job['updated_at'], 'remote-downloader.php');
        }
        return [$rows, $coverage];
    }

    private static function uploads(): array
    {
        $root = UploadStore::root();
        $rows = [];
        $account = Uploads::account();
        foreach ($root === null ? [] : UploadStore::all($root) as $job) {
            if (!hash_equals($account, $job['owner'])) {
                continue;
            }
            $state = match ($job['state']) {
                'initializing', 'uploaded' => 'queued',
                'waiting_for_source', 'interrupted' => 'paused',
                'uploading', 'verifying', 'finalizing', 'published', 'cancelling' => 'running',
                default => $job['state'],
            };
            $rows[] = self::row('upload', $state, $job['filename'], $job['updated'], 'downloadFileManager/uploads.php');
        }
        return [$rows, 'complete'];
    }

    private static function operations(): array
    {
        $rows = [];
        foreach (FileOperationStore::existingHeaders() as $job) {
            $kind = match (true) {
                $job['type'] === 'move' && ($job['phase'] === 'scan_move' || ($job['metadata_bytes'] ?? 0) > 0) => 'metadata_move',
                isset($job['conflict_policy']) && $job['conflict_policy'] !== 'abort' => 'merge',
                $job['type'] === 'media-hash' => 'hash',
                in_array($job['type'], ['media-zip', 'media-extract'], true) => 'archive',
                in_array($job['type'], MediaLibraryJobs::TYPES, true) => 'media',
                default => $job['type'],
            };
            $rows[] = self::row($kind, $job['state'], $job['destination'] ?? $job['source'] ?? '', $job['updated'],
                'downloadFileManager/operations.php?job=' . $job['id']);
        }
        return [$rows, 'complete'];
    }

    /** @return array{kind: string, state: string, name: string, at: int, route: string} */
    private static function row(string $kind, string $state, string $name, int $at, string $route): array
    {
        $name = basename(str_replace('\\', '/', $name));
        return ['kind' => $kind, 'state' => $state, 'name' => valid_component($name) ? $name : '', 'at' => $at, 'route' => $route];
    }

    private static function storage(): ?float
    {
        try {
            $path = StorageInitializer::configuredPath('download');
            if ($path !== null) {
                StorageInitializer::inspectDirectory($path);
                $bytes = @disk_free_space($path);
                if ($bytes !== false && is_finite($bytes) && $bytes >= 0) {
                    return $bytes;
                }
            }
        } catch (JobError $error) {
            return null;
        }
        return null;
    }
}
