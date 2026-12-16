<?php
declare(strict_types=1);

/** Transport for the optional, operator-installed Linux publication helper. */
final class DirectoryNativeProcess
{
    public const TIMEOUT_SECONDS = 1.0;

    public static function trust(string $path, string $digest): string
    {
        if ($path === '' && $digest === '') {
            return 'not_configured';
        }
        if (!function_exists('proc_open') || !function_exists('proc_get_status')
            || !function_exists('proc_terminate') || !function_exists('proc_close')) {
            return 'execution_unavailable';
        }
        if (!function_exists('posix_geteuid') || !function_exists('posix_getuid')
            || posix_geteuid() === 0 || posix_getuid() !== posix_geteuid() || PHP_INT_SIZE !== 8
            || !str_starts_with($path, '/') || str_contains($path, "\0")
            || preg_match('/\A[0-9a-f]{64}\z/D', $digest) !== 1) {
            return 'untrusted_executable';
        }
        clearstatcache(true);
        if (@realpath($path) !== $path || !@is_executable($path)) {
            return 'untrusted_executable';
        }
        $entry = FileManagerState::stat($path);
        if ($entry === null || ($entry['mode'] & 0176000) !== 0100000
            || $entry['size'] <= 0 || $entry['size'] > 2097152) {
            return 'untrusted_executable';
        }
        $current = $path;
        do {
            $entry = FileManagerState::stat($current);
            if ($entry === null || $entry['uid'] !== 0 || ($entry['mode'] & 0022) !== 0 || @is_writable($current)
                || ($current !== $path && ($entry['mode'] & 0170000) !== 0040000)) {
                return 'untrusted_executable';
            }
            if ($current === '/') {
                break;
            }
            $current = dirname($current);
        } while (true);
        $actual = @hash_file('sha256', $path);
        return is_string($actual) && hash_equals($digest, $actual) ? 'verified_executable' : 'untrusted_executable';
    }

    /** @param list<string> $arguments Controlled protocol arguments. The caller verifies the executable. */
    public static function invoke(string $path, array $arguments, float $seconds = self::TIMEOUT_SECONDS): string
    {
        $deadline = hrtime(true) + $seconds * 1e9;
        if ($seconds <= 0) {
            return 'timeout';
        }
        $descriptors = [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']];
        try {
            $process = @proc_open([$path, ...$arguments], $descriptors, $pipes, '/', ['LC_ALL' => 'C']);
        } catch (Throwable $failure) {
            return 'execution_unavailable';
        }
        if (!is_resource($process)) {
            return 'execution_unavailable';
        }
        try {
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    // PHP 8.1 and 8.2 can consume the exit status here, before proc_close().
                    return match ($status['exitcode']) {
                        0 => 'published',
                        10 => 'conflict',
                        11 => 'unsupported',
                        12 => 'rejected',
                        13 => 'cross_volume',
                        126, 127 => 'execution_unavailable',
                        default => 'uncertain',
                    };
                }
                if (hrtime(true) >= $deadline) {
                    @proc_terminate($process, 9);
                    return 'timeout';
                }
                usleep(2000);
            } while (true);
        } finally {
            // Reap before a recovery attempt is allowed to inspect or reuse the names.
            proc_close($process);
        }
    }
}
