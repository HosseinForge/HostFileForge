<?php
declare(strict_types=1);

/** Selects a no-replace primitive only after an effective probe on the destination. */
final class DirectoryPublication
{
    public const UNAVAILABLE = 'انتشار امن پوشه بدون بازنویسی در محیط اجرای این عملیات در دسترس نیست.';
    private ?Closure $ffi = null;
    private ?array $runtime = null;
    private array $volumes = [];
    private string $helper = '';
    private string $digest = '';

    public function __construct(private ?string $selectedMode = null)
    {
    }

    public function mode(): string
    {
        return ($this->selectedMode ?? FILMBAZ['directory_mode'] ?? 'standard') === 'standard' ? 'standard' : 'strict';
    }

    public function runtime(): array
    {
        if ($this->runtime !== null) {
            return $this->runtime;
        }
        $installed = extension_loaded('ffi');
        if (PHP_OS_FAMILY === 'Linux' && class_exists(FFI::class)) {
            try {
                $native = FFI::cdef('int renameat2(int, const char *, int, const char *, unsigned int);');
                if (is_callable([$native, 'renameat2'])) {
                    $this->ffi = static fn(string $from, string $to): int =>
                        $native->renameat2(-100, $from, -100, $to, 1); // @phpstan-ignore method.notFound (FFI binds the symbol declared by cdef.)
                }
            } catch (Throwable $failure) {
                // FFI access or the C library symbol is unavailable in this SAPI.
            }
        }
        $this->helper = is_string(FILMBAZ['directory_helper'] ?? null) ? FILMBAZ['directory_helper'] : '';
        $this->digest = is_string(FILMBAZ['directory_helper_sha256'] ?? null) ? FILMBAZ['directory_helper_sha256'] : '';
        return $this->runtime = [
            'sapi' => PHP_SAPI, 'context' => PHP_SAPI === 'cli' ? 'cli' : 'web', 'os' => PHP_OS_FAMILY,
            'ffi_installed' => $installed, 'ffi_usable' => $this->ffi !== null,
            'proc_open_available' => function_exists('proc_open'),
            'native_helper' => PHP_OS_FAMILY === 'Linux' ? DirectoryNativeProcess::trust($this->helper, $this->digest) : 'not_applicable',
            'mode' => $this->mode(), 'php_compatibility_available' => in_array(PHP_OS_FAMILY, ['Linux', 'Windows'], true)
                && function_exists('rename'),
            'incremental_directory_publication' => function_exists('mkdir') && function_exists('link'),
        ];
    }

    public function requireAt(string $parent): void
    {
        if ($this->probe($parent)['backend'] === null) {
            throw new JobError('fm_directory_noreplace', self::UNAVAILABLE, 422);
        }
    }

    /** Handles missing destination ancestors by probing the nearest existing canonical directory. */
    public function requireTarget(string $target): void
    {
        $parent = self::parent($target);
        while (FileManagerState::stat($parent) === null && $parent !== self::parent($parent)) {
            $parent = self::parent($parent);
        }
        $this->requireAt($parent);
    }

    public function probe(string $parent): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $parent = str_replace('\\', '/', $parent);
        }
        $runtime = $this->runtime();
        $entry = self::directory($parent);
        $result = ['backend' => null, 'atomic_directory_publication' => false, 'directory_fsync' => null,
            'native_verified' => false, 'reason' => 'probe_parent_invalid', 'backends' => [],
            'metadata_only_move' => false, 'external_writer_exclusion' => 'not_provided'];
        if ($entry === null) {
            return $result;
        }
        $key = $parent . ':' . $entry['dev'] . ':' . $entry['ino'];
        if (isset($this->volumes[$key])) {
            return $this->volumes[$key];
        }
        $choices = match (PHP_OS_FAMILY) {
            'Windows' => ['windows' => true],
            'Linux' => $this->mode() === 'standard' ? ['php_standard' => $runtime['php_compatibility_available']]
                : ['linux_ffi' => $runtime['ffi_usable'], 'linux_helper' => $runtime['native_helper'] === 'verified_executable'],
            default => [],
        };
        $result['reason'] = 'no_verified_backend';
        foreach ($choices as $backend => $available) {
            if (!$available) {
                $result['backends'][$backend] = 'unavailable';
                continue;
            }
            [$reason, $sync] = $this->probeBackend($parent, $backend);
            $result['backends'][$backend] = $reason;
            if ($reason === 'supported') {
                $result['backend'] ??= $backend;
                $result['atomic_directory_publication'] = $backend !== 'php_standard';
                $result['metadata_only_move'] = true;
                $result['directory_fsync'] = $sync;
                $result['native_verified'] = $result['native_verified'] || $backend === 'linux_helper';
                $result['reason'] = 'supported';
            } elseif ($result['backend'] === null) {
                $result['reason'] = $reason;
            }
        }
        return $this->volumes[$key] = $result;
    }

    /** False includes an uncertain result. Callers must reconcile their existing journal before retry. */
    public function publish(string $source, string $target, ?float $remaining = null): bool
    {
        $started = microtime(true);
        $parent = self::parent($target);
        $backend = $this->probe($parent)['backend'];
        if ($remaining !== null) {
            $remaining -= microtime(true) - $started;
            if ($remaining <= 0) {
                return false;
            }
        }
        return is_string($backend) && $this->rename($backend, $source, $target, $remaining) === 'published';
    }

    private function probeBackend(string $parent, string $backend): array
    {
        $scope = rtrim($parent, '/') . '/.hff-directory-' . bin2hex(random_bytes(12));
        if (!@mkdir($scope, 0700)) {
            return ['probe_create_failed', null];
        }
        $scopeEntry = self::directory($scope);
        if ($scopeEntry === null) {
            return ['probe_parent_invalid', null];
        }
        $from = $scope . '/source';
        $to = $scope . '/destination';
        $source = $destination = null;
        try {
            if (!@mkdir($from, 0700) || ($source = self::directory($from)) === null
                || !@mkdir($to, 0700) || ($destination = self::directory($to)) === null) {
                return ['probe_create_failed', null];
            }
            $outcome = $this->rename($backend, $from, $to);
            if (!self::matches($from, $source) || !self::matches($to, $destination)) {
                return ['overwrite_or_identity_changed', null];
            }
            if ($outcome !== 'conflict') {
                return [$outcome, null];
            }
            if (!@rmdir($to)) {
                return ['probe_conflict', null];
            }
            $outcome = $this->rename($backend, $from, $to);
            return $outcome === 'published' && self::matches($to, $source)
                ? ['supported', function_exists('fsync') && ProgressManager::syncDirectory($scope)] : [$outcome, null];
        } finally {
            if (self::matches($scope, $scopeEntry)) {
                if ($source !== null && self::matches($from, $source)) {
                    @rmdir($from);
                }
                if (($destination !== null && self::matches($to, $destination))
                    || ($source !== null && self::matches($to, $source))) {
                    @rmdir($to);
                }
                @rmdir($scope);
            }
        }
    }

    private function rename(string $backend, string $source, string $target, ?float $remaining = null): string
    {
        $entry = self::directory($source);
        $oldParent = self::directory(self::parent($source));
        $newParent = self::directory(self::parent($target));
        if ($entry === null || $oldParent === null || $newParent === null || $source === $target) {
            return 'rejected';
        }
        if ($entry['dev'] !== $oldParent['dev'] || $entry['dev'] !== $newParent['dev']) {
            return 'cross_volume';
        }
        if ($backend === 'linux_helper') {
            if (DirectoryNativeProcess::trust($this->helper, $this->digest) !== 'verified_executable') {
                return 'execution_unavailable';
            }
            $arguments = [$source, $target, ...self::ids($entry), ...self::ids($oldParent), ...self::ids($newParent)];
            $outcome = DirectoryNativeProcess::invoke($this->helper, $arguments,
                min(DirectoryNativeProcess::TIMEOUT_SECONDS, $remaining ?? DirectoryNativeProcess::TIMEOUT_SECONDS));
        } else {
            try {
                // Linux PHP may replace an empty directory created by an external writer
                // after this check. Strict mode is required for kernel no-replace semantics.
                if ($backend === 'php_standard' && FileOperationStore::exists($target)) {
                    return 'conflict';
                }
                $ok = in_array($backend, ['windows', 'php_standard'], true) ? @rename($source, $target)
                    : $this->ffi !== null && ($this->ffi)($source, $target) === 0;
            } catch (Throwable $failure) {
                return 'uncertain';
            }
            $outcome = $ok ? 'published' : (FileManagerState::stat($target) !== null ? 'conflict' : 'unsupported');
        }
        if ($outcome === 'published' && (!self::matches($target, $entry)
            || !self::matches(self::parent($target), $newParent)
            || !self::matches(self::parent($source), $oldParent) || FileManagerState::stat($source) !== null)) {
            return 'uncertain';
        }
        return $outcome;
    }

    private static function parent(string $path): string
    {
        return str_replace('\\', '/', dirname($path));
    }

    private static function directory(string $path): ?array
    {
        $entry = FileManagerState::stat($path);
        $canonical = @realpath($path);
        if ($entry === null || ($entry['mode'] & 0170000) !== 0040000 || $canonical === false
            || FileManagerState::fold(str_replace('\\', '/', $canonical)) !== FileManagerState::fold($path)) {
            return null;
        }
        return $entry;
    }

    private static function matches(string $path, array $entry): bool
    {
        return FileManagerState::matches(self::directory($path), FileManagerState::identity($entry));
    }

    /** @return list<string> */
    private static function ids(array $entry): array
    {
        return [sprintf('%u', $entry['dev']), sprintf('%u', $entry['ino'])];
    }
}
