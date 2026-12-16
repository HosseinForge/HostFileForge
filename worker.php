<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$workerStarted = hrtime(true);
require __DIR__ . '/bootstrap.php';
$bootstrapMs = (hrtime(true) - $workerStarted) / 1e6;
$stepNs = 0;
$fileStepNs = 0;
$filePerformed = false;

$longOptions = ['uid:', 'steps:', 'budget:', 'adopt-uid:', 'sha256:', 'timings', 'scheduled', 'file-operations-only', 'operation:'];
$arguments = $argv ?? null;
$firstExtra = 0;
$options = getopt('', $longOptions, $firstExtra);
$validArguments = is_array($arguments) && array_is_list($arguments) && $arguments !== []
    && is_array($options) && $firstExtra === count($arguments)
    && worker_arguments_match($arguments, $longOptions, $options);
$options = is_array($options) ? $options : [];
$filesOnly = isset($options['file-operations-only']) || isset($options['operation']);
$limit = filter_var($options['steps'] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
$budget = filter_var($options['budget'] ?? FILMBAZ['worker_budget_seconds'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 86400]]);
if (!$validArguments || $limit === false || $budget === false
    || (isset($options['uid']) && !is_string($options['uid']))
    || (isset($options['operation']) && (!is_string($options['operation']) || preg_match('/\A[a-f0-9]{32}\z/D', $options['operation']) !== 1))
    || ($filesOnly && (isset($options['uid']) || isset($options['adopt-uid'])))
    || (isset($options['adopt-uid']) && !is_string($options['adopt-uid']))
    || (isset($options['sha256']) && !is_string($options['sha256']))) {
    fwrite(STDERR, ProjectIdentity::name() . "\nUsage: php worker.php [--budget=1..86400] [--steps=1..100] [--uid=JOB | --file-operations-only | --operation=ID] [--timings] [--scheduled] [--adopt-uid=OLD_JOB --sha256=EXPECTED_HEX]\n");
    exit(2);
}

/** Verify options that getopt can otherwise silently skip. */
function worker_arguments_match(array $arguments, array $longOptions, array $options): bool
{
    $matched = [];
    for ($index = 1; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--' && $index === count($arguments) - 1) {
            break;
        }
        if (!is_string($argument) || !str_starts_with($argument, '--')) {
            return false;
        }
        $parts = explode('=', substr($argument, 2), 2);
        $name = $parts[0];
        if (isset($matched[$name])) {
            return false;
        }
        if (in_array($name . ':', $longOptions, true)) {
            $value = $parts[1] ?? $arguments[++$index] ?? null;
            if (!is_string($value) || $value === '' || ($options[$name] ?? null) !== $value) {
                return false;
            }
        } elseif (count($parts) !== 1 || !in_array($name, $longOptions, true) || ($options[$name] ?? null) !== false) {
            return false;
        }
        $matched[$name] = true;
    }
    return count($matched) === count($options);
}
$scheduler = null;
define('FILMBAZ_CRON', isset($options['scheduled']));
define('FILMBAZ_WORKER_BUDGET', $budget);
$workerResult = 'failed';
$contention = $stepCount = 0;
if (OptimizerMonitor::enabled()) {
    $startAtMs = (int)round(($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) * 1000);
    register_shutdown_function(static function () use (
        &$workerResult, &$contention, &$stepCount, &$stepNs, &$scheduler, &$fileStepNs, &$filePerformed,
        $filesOnly, $budget, $bootstrapMs, $startAtMs, $workerStarted
    ): void {
        LockManager::release($scheduler);
        if ($filesOnly || ($filePerformed && $stepCount === 0)) {
            return;
        }
        $wallMs = (hrtime(true) - $workerStarted - $fileStepNs) / 1e6;
        OptimizerMonitor::record('worker', [
            'execution' => FILMBAZ_CRON ? 'cron' : 'cli', 'state' => $workerResult, 'php' => PHP_VERSION,
            'sapi' => PHP_SAPI, 'max_execution_seconds' => (int)ini_get('max_execution_time'),
            'start_at_ms' => $startAtMs, 'end_at_ms' => (int)round(microtime(true) * 1000),
            'elapsed_ms' => $wallMs, 'startup_ms' => $bootstrapMs, 'step_ms' => $stepNs / 1e6,
            'budget_seconds' => $budget, 'steps' => $stepCount, 'contention' => $contention,
            'scheduler_ms' => max(0, $wallMs - $bootstrapMs - $stepNs / 1e6),
            'peak_memory' => memory_get_peak_usage(true), 'cpu_ms' => OptimizerMonitor::cpuMs(),
        ]);
    });
}
try {
    if (!$filesOnly) {
        require_transfer_runtime();
    }
    StorageInitializer::ensure();
    $downloader = $filesOnly ? null : new Downloader();
    $scheduler = LockManager::acquire('cli-scheduler');
    if ($scheduler === null) {
        $workerResult = 'overlap';
        exit(0);
    }
    $deadline = microtime(true) + $budget;
    if (isset($options['adopt-uid'])) {
        $downloader->adoptLegacy($options['adopt-uid'], $options['sha256'] ?? '');
        $options['uid'] = $options['adopt-uid'];
    }
    $failed = $performed = false;
    $filesEligible = !isset($options['uid']);
    if ($filesEligible && isset($options['scheduled'])) {
        $startFiles = hrtime(true);
        try {
            FileOperationQueue::scheduleRetention();
        } catch (JobError $failure) {
            fwrite(STDERR, 'File operation retention failed with ' . $failure->reason . PHP_EOL);
            $failed = true;
        } finally {
            $fileStepNs += hrtime(true) - $startFiles;
        }
    }
    for ($round = 0; $round < $limit && microtime(true) < $deadline; $round++) {
        $jobs = $downloader === null ? [] : (isset($options['uid']) ? [$downloader->get($options['uid'])] : $downloader->jobs()['jobs']);
        $jobs = array_filter($jobs, static fn(array $job): bool =>
            in_array($job['status'], ['queued', 'retrying', 'interrupted'], true) && $job['next_attempt_at'] <= time());
        usort($jobs, static fn(array $a, array $b) => [$a['updated_at'], $a['attempt'], $a['uid']]
            <=> [$b['updated_at'], $b['attempt'], $b['uid']]);
        $dispatchAt = microtime(true);
        $localWindow = $jobs === [] ? $deadline : $dispatchAt + max(0, $deadline - $dispatchAt) / 2;
        $uploadWindow = $filesEligible ? $dispatchAt + ($localWindow - $dispatchAt) / 2 : $localWindow;
        $work = false;
        if (!$filesOnly && !isset($options['uid']) && $dispatchAt < $uploadWindow) {
            $startUpload = hrtime(true);
            try {
                $upload = Uploads::step(deadline: min($uploadWindow, microtime(true) + 1));
                if ($upload !== null) {
                    echo json_encode(['kind' => 'upload'] + $upload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
                    $filePerformed = $work = true;
                }
            } catch (Throwable $failure) {
                fwrite(STDERR, 'Upload Worker could not read or update private state.' . PHP_EOL);
                $failed = true;
            } finally {
                $fileStepNs += hrtime(true) - $startUpload;
            }
        }
        if ($filesEligible && microtime(true) < $localWindow) {
            $startFiles = hrtime(true);
            try {
                $localDeadline = min($localWindow, microtime(true) + ($filesOnly ? 4 : min(2, max(0.25, $budget / 5))));
                $operation = FileOperationQueue::step($options['operation'] ?? null, $localDeadline);
                if ($operation !== null) {
                    echo json_encode(['kind' => 'file_operation'] + $operation, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
                    $filePerformed = $work = true;
                }
            } catch (JobError $failure) {
                fwrite(STDERR, 'File operation Worker failed with ' . $failure->reason . PHP_EOL);
                $filesEligible = false;
                $failed = true;
            } catch (Throwable $failure) {
                fwrite(STDERR, "File operation Worker failed. Review private diagnostics.\n");
                $filesEligible = false;
                $failed = true;
            } finally {
                $fileStepNs += hrtime(true) - $startFiles;
            }
        }
        foreach ($jobs as $job) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if ($performed && ($job['continuous_required'] ?? false)
                && $deadline - microtime(true) < min($job['step_budget_seconds'], $budget * 0.8)) {
                continue;
            }
            try {
                $stepStarted = hrtime(true);
                try {
                    $result = $downloader->step($job['uid'], $deadline);
                } finally {
                    $stepNs += hrtime(true) - $stepStarted;
                }
                echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
                $changed = $result['attempt'] > $job['attempt'] || $result['status'] !== $job['status'];
                $stepCount += (int)$changed;
                $work = $work || $changed;
                $performed = $performed || $changed;
            } catch (JobError $e) {
                if ($e->reason !== 'busy') {
                    fwrite(STDERR, 'Worker job failed with ' . $e->reason . PHP_EOL);
                    $failed = true;
                } else {
                    $contention++;
                }
            }
        }
        if (!$work) {
            break;
        }
    }
    if ($failed) {
        exit(1);
    }
    $workerResult = microtime(true) >= $deadline ? 'budget' : ($performed || $filePerformed ? 'completed' : 'idle');
} catch (JobError $e) {
    fwrite(STDERR, '[' . $e->reason . '] ' . $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "Worker failed. Check the configuration and private diagnostics.\n");
    exit(1);
} finally {
    LockManager::release($scheduler);
    if (isset($options['timings'])) {
        $stepMs = $stepNs / 1e6;
        fwrite(STDERR, 'FILMBAZ_TIMINGS ' . json_encode([
            'bootstrap_ms' => $bootstrapMs,
            'worker_step_ms' => $stepMs,
            'file_operation_step_ms' => $fileStepNs / 1e6,
            'scheduler_ms' => max(0, (hrtime(true) - $workerStarted - $fileStepNs) / 1e6 - $bootstrapMs - $stepMs),
        ], JSON_THROW_ON_ERROR) . PHP_EOL);
    }
}
