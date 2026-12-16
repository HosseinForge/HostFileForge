<?php
declare(strict_types=1);

final class LockManager
{
    public static function acquire(string $key, int $operation = LOCK_EX)
    {
        $path = FILMBAZ['state_dir'] . '/lock-' . hash('sha256', $key);
        clearstatcache(true, $path);
        $existing = @lstat($path);
        if (($existing !== false && ($existing['mode'] & 0170000) !== 0100000)
            || is_link($path) || ($handle = open_private_file($path, 'c+b')) === false) {
            throw new JobError('storage', 'فایل قفل قابل باز کردن نیست.', 500);
        }
        if (!@flock($handle, $operation | LOCK_NB, $wouldBlock)) {
            fclose($handle);
            if (!$wouldBlock) {
                throw new JobError('storage', 'قفل فایل در این فایل‌سیستم کار نمی‌کند.', 500);
            }
            return null;
        }
        clearstatcache(true, $path);
        $named = @lstat($path);
        $opened = @fstat($handle);
        if ($named === false || $opened === false || ($named['mode'] & 0170000) !== 0100000
            || ($opened['mode'] & 0170000) !== 0100000
            || $named['dev'] !== $opened['dev'] || $named['ino'] !== $opened['ino']) {
            fclose($handle);
            throw new JobError('storage', 'شناسه فایل قفل هنگام باز کردن تغییر کرده است.', 500);
        }
        return $handle;
    }

    public static function require(string $key, int $operation = LOCK_EX)
    {
        return self::acquire($key, $operation) ?? throw new JobError('busy', 'پردازش دیگری در حال کار است.');
    }

    public static function release($handle): void
    {
        if (is_resource($handle)) {
            fclose($handle);
        }
    }
}
