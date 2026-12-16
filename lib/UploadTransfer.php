<?php
declare(strict_types=1);

final class UploadTransfer
{
    /** @param resource $input */
    public static function receive(string $root, array $job, int $offset, int $length, string $sha, $input, ?Closure $fault): array
    {
        $started = hrtime(true);
        $current = $job['offset'];
        if ($offset > $current || $length > $job['size'] - $offset || ($offset < $current && $length > $current - $offset)) {
            throw new JobError('upload_offset', 'نقطهٔ ادامه با بایت‌های ثبت‌شده مطابقت ندارد.');
        }
        $replay = $offset < $current;
        if (!$replay && !in_array($job['state'], ['waiting_for_source', 'uploading', 'interrupted'], true)
            || ($replay && in_array($job['state'], ['initializing', 'cancelling', 'cancelled', 'failed', 'recovery_required'], true))) {
            throw new JobError('upload_transition', 'این آپلود در وضعیت دریافت قطعه نیست.');
        }
        if ($replay && in_array($job['state'], ['completed', 'published', 'finalizing'], true)) {
            if (($job['last_chunk'] ?? null) !== [$offset, $length, $sha]) {
                throw new JobError('upload_offset', 'آپلود وارد مرحلهٔ انتشار شده است.');
            }
            $actual = self::readBody($input, $length, null);
            if (!hash_equals($sha, $actual)) {
                throw self::hashError();
            }
            $job['replays']++;
            $job['received'] = ($job['received'] ?? $job['offset']) + $length;
            Uploads::save($root, $job);
            return $job;
        }
        $stage = UploadStore::stage($root, $job['id'], $job['alternate']);
        $stream = self::open($job, $stage, $replay ? 'rb' : 'r+b');
        try {
            $info = self::statHandle($stream);
            if ($info['size'] < $current || (!$replay && $info['size'] - $current > Uploads::limits()['max_chunk_bytes'])) {
                throw UploadStore::error();
            }
            if ($replay) {
                self::seek($stream, $offset);
                $stored = hash_init('sha256');
                if (hash_update_stream($stored, $stream, $length) !== $length
                    || !hash_equals(hash_final($stored), $sha)
                    || !hash_equals(self::readBody($input, $length, null), $sha)) {
                    throw self::hashError();
                }
                $job['replays']++;
                $job['received'] = ($job['received'] ?? $job['offset']) + $length;
                Uploads::save($root, $job);
                return $job;
            }
            self::requireSpace($stage, $length);
            if ($info['size'] !== $current && (!@ftruncate($stream, $current) || !ProgressManager::syncFile($stream))) {
                throw UploadStore::error();
            }
            self::seek($stream, $current);
            $job['state'] = 'uploading';
            $job['reason'] = null;
            Uploads::save($root, $job);
            $fault?->__invoke('before_body', $job);
            try {
                $actual = self::readBody($input, $length, $stream);
                if (!hash_equals($sha, $actual)) {
                    throw self::hashError();
                }
                $fault?->__invoke('after_write', $job);
                $syncStarted = hrtime(true);
                if (!@fflush($stream) || !ProgressManager::syncFile($stream)) {
                    throw UploadStore::error();
                }
                $job['fsync_ms'] = ($job['fsync_ms'] ?? 0) + (hrtime(true) - $syncStarted) / 1e6;
                $fault?->__invoke('after_sync', $job);
                $info = self::statHandle($stream);
                self::confirm($job, $stage, $info);
                if ($info['size'] !== $current + $length) {
                    throw UploadStore::error();
                }
            } catch (JobError $failure) {
                $job['reason'] = $failure->reason;
                $job['state'] = 'interrupted';
                $job['retries']++;
                Uploads::save($root, $job);
                throw $failure;
            }
            $job['last_chunk'] = [$offset, $length, $sha];
            $job['offset'] += $length;
            $job['received'] = ($job['received'] ?? $current) + $length;
            $job['requests']++;
            $job['write_ms'] = ($job['write_ms'] ?? 0) + (hrtime(true) - $started) / 1e6;
            $job['peak_php_bytes'] = memory_get_peak_usage(true);
            if ($job['offset'] === $job['size']) {
                $job['state'] = 'uploaded';
                $job['frozen'] = FileManagerState::identity($info);
                $job['frozen_ctime'] = $info['ctime'];
            }
            Uploads::save($root, $job);
            $fault?->__invoke('after_checkpoint', $job);
            return $job;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $input @param resource|null $stream */
    private static function readBody($input, int $length, $stream): string
    {
        $hash = hash_init('sha256');
        $buffer = Uploads::limits()['buffer_bytes'];
        for ($remaining = $length; $remaining > 0; $remaining -= strlen($data)) {
            $data = @fread($input, min($buffer, $remaining));
            if ($data === false || $data === '') {
                throw new JobError('upload_short_body', 'قطعه کامل دریافت نشد. نقطهٔ قبلی معتبر است.', 400);
            }
            if ($stream !== null && @fwrite($stream, $data) !== strlen($data)) {
                throw self::writeError();
            }
            hash_update($hash, $data);
        }
        if (@fread($input, 1) !== '') {
            throw new JobError('upload_long_body', 'اندازهٔ بدنه بیشتر از مقدار اعلام‌شده است.', 400);
        }
        return hash_final($hash);
    }

    public static function advance(string $root, array $job, float $deadline, ?Closure $fault): array
    {
        $previous = $job['state'];
        try {
            if (in_array($previous, ['uploaded', 'verifying', 'finalizing', 'published'], true)
                && !valid_media_name($job['filename'])) {
                throw new JobError('upload_filename', 'نام فایل با سیاست انتشار فعلی سازگار نیست. دادهٔ موقت حفظ شد.', 422);
            }
            return match ($previous) {
                'interrupted', 'cancelling' => self::cancel($root, $job),
                'uploaded', 'verifying' => self::verify($root, $job, $deadline),
                'finalizing', 'published' => self::publish($root, $job, $fault),
                default => $job,
            };
        } catch (JobError $failure) {
            $job = UploadStore::read($root, $job['id']) ?? $job;
            if ($failure->reason === 'busy') {
                return $job;
            }
            $job['reason'] = $failure->reason;
            $job['recover_from'] = $job['state'];
            $job['state'] = in_array($failure->reason, ['upload_integrity', 'upload_content'], true) ? 'failed' : 'recovery_required';
            Uploads::save($root, $job);
            return $job;
        }
    }

    private static function verify(string $root, array $job, float $deadline): array
    {
        $started = hrtime(true);
        $stage = UploadStore::stage($root, $job['id'], $job['alternate']);
        $stream = self::open($job, $stage, 'rb');
        try {
            self::frozen($job, self::statHandle($stream));
            if ($job['verified'] === 0) {
                self::checkContent($stream);
            }
            self::seek($stream, $job['verified']);
            $context = self::context($job);
            $buffer = Uploads::limits()['buffer_bytes'];
            $end = min($job['size'], $job['verified'] + 16 * Uploads::MIB);
            while ($job['verified'] < $end && microtime(true) < $deadline) {
                $data = fread($stream, min($buffer, $end - $job['verified']));
                if ($data === false || $data === '') {
                    throw UploadStore::error();
                }
                hash_update($context, $data);
                $job['verified'] += strlen($data);
            }
            self::frozen($job, self::statHandle($stream));
            self::confirm($job, $stage, self::statHandle($stream));
        } finally {
            fclose($stream);
        }
        $job['verify_ms'] = ($job['verify_ms'] ?? 0) + (hrtime(true) - $started) / 1e6;
        $job['peak_php_bytes'] = max($job['peak_php_bytes'] ?? 0, memory_get_peak_usage(true));
        if ($job['verified'] === $job['size']) {
            if (!hash_equals($job['sha256'], hash_final($context))) {
                throw self::hashError();
            }
            unset($job['hash_context'], $job['hash_mac']);
            $job['publication'] = $job['frozen'];
            $job['state'] = 'finalizing';
        } else {
            $job['hash_context'] = base64_encode(serialize($context));
            $job['hash_mac'] = self::mac($job);
            $job['state'] = 'verifying';
        }
        Uploads::save($root, $job);
        return $job;
    }

    private static function context(array $job): HashContext
    {
        if ($job['verified'] === 0) {
            return hash_init('sha256');
        }
        if (!is_string($job['hash_context'] ?? null) || strlen($job['hash_context']) > 4096
            || !is_string($job['hash_mac'] ?? null) || !hash_equals(self::mac($job), $job['hash_mac'])) {
            throw UploadStore::error();
        }
        $data = base64_decode($job['hash_context'], true);
        try {
            $result = $data === false ? null : @unserialize($data, ['allowed_classes' => [HashContext::class], 'max_depth' => 8]);
        } catch (Throwable $failure) {
            throw UploadStore::error();
        }
        if (!$result instanceof HashContext || ($result->__serialize()[0] ?? null) !== 'sha256') {
            throw UploadStore::error();
        }
        return $result;
    }

    private static function mac(array $job): string
    {
        return hash_hmac('sha256', $job['id'] . ':' . $job['verified'] . ':' . $job['hash_context'], FILMBAZ['password_hash']);
    }

    /** @param resource $stream */
    public static function checkContent($stream): void
    {
        $prefix = fread($stream, 8192);
        if ($prefix === false) {
            throw UploadStore::error();
        }
        $text = ltrim(preg_replace('/\A\xEF\xBB\xBF/', '', $prefix) ?? $prefix);
        if (str_starts_with($prefix, 'MZ') || str_starts_with($prefix, "\x7fELF") || str_starts_with($text, '#!')
            || preg_match('/<\?(?:php\b|=)|\A(?:<(!doctype\s+html|html\b|svg\b|script\b)|<\?xml[^>]*>\s*<svg\b)/is', $text)
            || (in_array(substr($prefix, 0, 4), ["\xfe\xed\xfa\xce", "\xce\xfa\xed\xfe", "\xfe\xed\xfa\xcf",
                "\xcf\xfa\xed\xfe", "\xca\xfe\xba\xbe"], true))) {
            throw new JobError('upload_content', 'محتوای فعال یا اجرایی برای انتشار مجاز نیست.', 422);
        }
    }

    private static function publish(string $root, array $job, ?Closure $fault): array
    {
        $started = hrtime(true);
        $tree = LockManager::require('download-tree');
        try {
            $destination = fullPathFromRelative($job['destination']);
            $folder = getParentRelativePath($job['destination']);
            $stage = UploadStore::stage($root, $job['id'], $job['alternate']);
            if (Uploads::destinationParent($folder) !== $job['parent']) {
                throw new JobError('upload_parent_changed', 'هویت پوشهٔ مقصد تغییر کرده است.');
            }
            $target = managerEntry($job['destination'], true, true);
            if ($job['state'] === 'finalizing' && $target === null) {
                $entry = FileManagerState::stat($stage);
                self::confirm($job, $stage, $entry);
                self::frozen($job, $entry);
                if (!@link($stage, $destination)) {
                    throw new JobError('upload_publication', 'انتشار بدون جایگزینی انجام نشد. مقصد را بررسی کنید.');
                }
                $fault?->__invoke('after_link', $job);
                $target = managerEntry($job['destination'], false, true);
            }
            if (!FileManagerState::matches($target, $job['publication']) || $target === null) {
                throw new JobError('upload_destination', 'مقصد با هویت ثبت‌شدهٔ فایل آپلود مطابقت ندارد.');
            }
            $entry = FileManagerState::stat($stage);
            if ($job['state'] === 'finalizing') {
                self::confirm($job, $stage, $entry, 2);
                UploadStore::syncParent($destination);
                $job['state'] = 'published';
                Uploads::save($root, $job);
            }
            if (FileOperationStore::exists($stage)) {
                self::confirm($job, $stage, $entry, 2);
                if (!@unlink($stage)) {
                    throw UploadStore::error();
                }
                $fault?->__invoke('after_stage_unlink', $job);
            }
            UploadStore::syncParent($stage);
            $job['state'] = 'completed';
            $job['publish_ms'] = (hrtime(true) - $started) / 1e6;
            Uploads::save($root, $job);
            return $job;
        } finally {
            LockManager::release($tree);
        }
    }

    public static function cancel(string $root, array $job): array
    {
        Uploads::runtime();
        if ($job['state'] !== 'cancelling') {
            $job['state'] = 'cancelling';
            Uploads::save($root, $job);
        }
        $stage = UploadStore::stage($root, $job['id'], $job['alternate']);
        if (FileOperationStore::exists($stage)) {
            self::confirm($job, $stage, FileManagerState::stat($stage));
            if (!@unlink($stage)) {
                throw UploadStore::error();
            }
        }
        UploadStore::syncParent($stage);
        unset($job['hash_context'], $job['hash_mac']);
        $job['state'] = 'cancelled';
        Uploads::save($root, $job);
        return $job;
    }

    private static function frozen(array $job, array $stat): void
    {
        if (!FileManagerState::matches($stat, $job['frozen'] ?? []) || $stat['ctime'] !== ($job['frozen_ctime'] ?? null) || $stat['nlink'] !== 1) {
            throw UploadStore::error();
        }
    }

    private static function confirm(array $job, string $path, ?array $stat, int $links = 1): void
    {
        $named = FileManagerState::stat($path);
        if ($stat === null || $named === null || !managerCanonical($path) || $stat['nlink'] !== $links || $named['nlink'] !== $links
            || array_slice(FileManagerState::identity($stat), 0, 3) !== ($job['stage_owner'] ?? null)
            || !FileManagerState::matches($named, FileManagerState::identity($stat))) {
            throw UploadStore::error();
        }
    }

    /** @return resource */
    private static function open(array $job, string $stage, string $mode)
    {
        Uploads::runtime();
        self::confirm($job, $stage, FileManagerState::stat($stage));
        $file = @fopen($stage, $mode);
        if ($file === false) {
            throw UploadStore::error();
        }
        try {
            self::confirm($job, $stage, self::statHandle($file));
            return $file;
        } catch (Throwable $failure) {
            fclose($file);
            throw $failure;
        }
    }

    /** @param resource $stream */
    private static function statHandle($stream): array
    {
        return fstat($stream) ?: throw UploadStore::error();
    }

    /** @param resource $stream */
    private static function seek($stream, int $offset): void
    {
        if (fseek($stream, $offset) !== 0) {
            throw UploadStore::error();
        }
    }

    public static function requireSpace(string $stage, int $needed): void
    {
        $free = @disk_free_space(dirname($stage));
        if ($free === false || $free < $needed + max(8 * Uploads::MIB, FILMBAZ['reserve_bytes'])) {
            throw self::writeError();
        }
    }

    private static function writeError(): JobError
    {
        return new JobError('upload_space', 'نوشتن قطعه انجام نشد. فضای آزاد Volume و سهمیهٔ حساب را بررسی کنید.', 507);
    }

    private static function hashError(): JobError
    {
        return new JobError('upload_integrity', 'SHA-256 داده‌ها مطابقت ندارد.', 422);
    }
}
