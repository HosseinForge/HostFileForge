<?php
declare(strict_types=1);

/** Durable, privately staged payloads. Publication and source removal belong to the job runner. */
final class FileOperationPayload
{
    public const MAX_ENTRIES = 4096;
    private const MAX_DEPTH = 32;
    private const INVENTORY_SECONDS = 4;
    private const DIRECTORY = 0040000;
    private const FILE = 0100000;
    private const MIB = 1048576;
    private const INITIAL_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public static function snapshot(string $source, bool $public): array
    {
        $entries = [];
        $bytes = 0;
        $files = 0;
        $source = self::normalized($source);
        self::inventory($source, '', $public, null, static function (string $relative, array $stat) use (&$entries, &$bytes, &$files): void {
            $identity = FileManagerState::identity($stat);
            if ($identity[2] === self::FILE) {
                if ($identity[3] > PHP_INT_MAX - $bytes) {
                    throw self::inventoryLimit();
                }
                $bytes += $identity[3];
                $files++;
            }
            $entries[] = ['path' => $relative, 'identity' => $identity, 'ctime' => $stat['ctime']];
        }, microtime(true) + self::INVENTORY_SECONDS);
        return ['public' => $public, 'entries' => $entries, 'bytes' => $bytes, 'files' => $files];
    }

    public static function assertSource(array $snapshot, string $source, bool $full = true): void
    {
        $source = self::normalized($source);
        $root = $snapshot['entries'][0] ?? null;
        if (!is_array($root) || !self::validSnapshotEntry($root) || $root['path'] !== '') {
            throw self::checkpointInvalid();
        }
        if (!$full || $root['identity'][2] === self::FILE) {
            self::sourceEntry($source, $root);
            return;
        }
        self::validateSnapshot($snapshot);
        $index = 0;
        try {
            self::inventory($source, '', $snapshot['public'], null, static function (string $relative, array $stat) use ($snapshot, &$index): void {
                $expected = $snapshot['entries'][$index++] ?? null;
                if ($expected === null || $expected['path'] !== $relative || !self::sameSource($stat, $expected)) {
                    throw self::sourceChanged();
                }
            }, microtime(true) + self::INVENTORY_SECONDS);
        } catch (JobError $failure) {
            if ($failure->reason === 'fo_inventory_limit') {
                throw $failure;
            }
            throw self::sourceChanged();
        }
        if ($index !== count($snapshot['entries'])) {
            throw self::sourceChanged();
        }
    }

    public static function validateSnapshot(array $snapshot): void
    {
        $entries = $snapshot['entries'] ?? null;
        if (!is_bool($snapshot['public'] ?? null) || !is_array($entries) || !array_is_list($entries)
            || $entries === [] || count($entries) > self::MAX_ENTRIES) {
            throw self::checkpointInvalid();
        }
        $paths = [];
        $bytes = 0;
        $files = 0;
        $device = $entries[0]['identity'][0] ?? null;
        foreach ($entries as $index => $item) {
            if (!is_array($item) || !self::validSnapshotEntry($item) || ($item['path'] === '') !== ($index === 0)
                || $item['identity'][0] !== $device) {
                throw self::checkpointInvalid();
            }
            $path = $item['path'];
            $key = FileManagerState::fold($path);
            if (isset($paths[$key])) {
                throw self::checkpointInvalid();
            }
            $kind = $item['identity'][2];
            if ($index > 0) {
                $components = explode('/', $path);
                $component = end($components);
                $parent = self::parent($path);
                if (strlen($path) > 1000 || count($components) > self::MAX_DEPTH || !valid_component($component)
                    || ($paths[FileManagerState::fold($parent)] ?? null) !== self::DIRECTORY
                    || ($kind === self::FILE && !valid_media_name($component))) {
                    throw self::checkpointInvalid();
                }
            }
            $paths[$key] = $kind;
            if ($kind === self::FILE) {
                $size = $item['identity'][3];
                if ($size > PHP_INT_MAX - $bytes) {
                    throw self::checkpointInvalid();
                }
                $bytes += $size;
                $files++;
            }
        }
        if (($snapshot['bytes'] ?? null) !== $bytes || ($snapshot['files'] ?? null) !== $files) {
            throw self::checkpointInvalid();
        }
    }

    private static function validSnapshotEntry(array $item): bool
    {
        $identity = $item['identity'] ?? null;
        return is_string($item['path'] ?? null) && self::integerList($identity, 5) && $identity[1] !== 0
            && in_array($identity[2], [self::FILE, self::DIRECTORY], true) && $identity[3] >= 0
            && is_int($item['ctime'] ?? null);
    }

    private static function validateTransfer(array $job): void
    {
        if (!is_array($job['snapshot'] ?? null) || !is_array($job['transfer'] ?? null)) {
            throw self::checkpointInvalid();
        }
        self::validateSnapshot($job['snapshot']);
        $entries = $job['snapshot']['entries'];
        $transfer = $job['transfer'];
        $index = $transfer['index'] ?? null;
        $owned = $transfer['owned'] ?? null;
        $stamps = $transfer['stamps'] ?? null;
        if (!is_int($index) || $index < 0 || $index > count($entries) || !is_array($owned) || !array_is_list($owned)
            || count($owned) < $index || count($owned) > min(count($entries), $index + 1)
            || !is_array($stamps) || !array_is_list($stamps) || count($stamps) !== $index
            || (isset($transfer['creating']) && ($transfer['creating'] !== $index || isset($owned[$index]) || !isset($entries[$index])))
            || (isset($transfer['cleanup_index']) && (!is_int($transfer['cleanup_index']) || $transfer['cleanup_index'] < -1
                || $transfer['cleanup_index'] >= count($owned)))) {
            throw self::checkpointInvalid();
        }
        foreach ($owned as $member => $owner) {
            $identity = $entries[$member]['identity'];
            if (!self::integerList($owner, 3) || $owner[1] === 0 || $owner[2] !== $identity[2]
                || ($member < $index && !self::validStamp($stamps[$member], $identity))) {
                throw self::checkpointInvalid();
            }
        }
        $identity = $entries[$index]['identity'] ?? null;
        $initial = self::initialFile();
        if (!isset($owned[$index]) || $identity[2] === self::DIRECTORY) {
            foreach ($initial as $field => $value) {
                if (!array_key_exists($field, $transfer) || $transfer[$field] !== $value) {
                    throw self::checkpointInvalid();
                }
            }
            return;
        }
        $size = $identity[3];
        $offset = $transfer['offset'] ?? null;
        $verified = $transfer['verified_offset'] ?? null;
        $pending = $transfer['reprocess_remaining'] ?? null;
        $frozen = $transfer['frozen'] ?? null;
        if (!is_int($offset) || $offset < 0 || $offset > $size || ($offset !== $size && $offset % self::MIB !== 0)
            || !is_int($verified) || $verified < 0 || ($verified > 0 && $verified >= $size) || $verified % self::MIB !== 0
            || !is_int($pending) || $pending < 0 || $pending > $size - $offset
            || ($frozen !== null && ($offset !== $size || !self::validStamp($frozen, $identity)))
            || ($frozen === null && ($verified !== 0 || ($size !== 0 && $offset === $size)))
            || !self::validHash($transfer['hash'] ?? null, $offset)
            || !self::validHash($transfer['verified_hash'] ?? null, $verified)) {
            throw self::checkpointInvalid();
        }
    }

    private static function validStamp(mixed $value, array $identity): bool
    {
        return $identity[2] === self::DIRECTORY ? $value === null
            : self::integerList($value, 3) && $value[0] === $identity[3];
    }

    private static function integerList(mixed $value, int $count): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === $count && count(array_filter($value, 'is_int')) === $count;
    }

    private static function validHash(mixed $value, int $offset): bool
    {
        return is_string($value) && ($offset === 0 ? $value === self::INITIAL_HASH : preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1);
    }

    /** A true return means the private payload is complete and verified. */
    public static function step(array &$job, string $source, string $stage, float $deadline, callable $commit, ?Closure $fault = null): bool
    {
        if (PHP_INT_SIZE !== 8 || !function_exists('fsync')) {
            throw new JobError('fo_runtime', 'کپی پایدار به PHP ۶۴ بیتی و fsync نیاز دارد.', 503);
        }
        $source = self::normalized($source);
        $stage = self::normalized($stage);
        self::privateParent($stage);
        $job['transfer'] ??= ['index' => 0, 'owned' => [], 'stamps' => []] + self::initialFile();
        self::validateTransfer($job);
        $entries = $job['snapshot']['entries'];
        $transfer = &$job['transfer'];
        self::assertSource($job['snapshot'], $source, false);

        $budget = self::setting('file_copy_checkpoint_bytes', 64 * self::MIB, self::MIB, 64 * self::MIB);
        $buffer = self::setting('file_copy_buffer_bytes', 256 * 1024, 4096, self::MIB);
        $deadline = min($deadline, microtime(true) + self::setting('file_copy_checkpoint_seconds', 4, 1, 30));
        $parents = self::indices($entries);
        for ($count = 0; $count < 64 && $transfer['index'] < count($entries) && microtime(true) < $deadline; $count++) {
            $index = $transfer['index'];
            $item = $entries[$index];
            $from = self::member($source, $item['path']);
            $to = self::member($stage, $item['path']);
            $directory = $item['identity'][2] === self::DIRECTORY;
            $job['current_file'] = $item['path'] === '' ? basename($source) : $item['path'];
            $job['current_offset'] = $transfer['offset'];
            self::sourceEntry($from, $item);
            self::assertParents($stage, $item['path'], $parents, $transfer['owned']);
            if (!isset($transfer['owned'][$index])) {
                self::create($job, $to, $index, $directory, $commit, $fault);
            }
            if ($directory) {
                self::stageEntry($to, $transfer['owned'][$index]);
                self::finishMember($job, null, $commit);
                continue;
            }

            $size = $item['identity'][3];
            if ($transfer['frozen'] === null) {
                self::copy($job, $item, $from, $to, $budget, $buffer, $deadline, $commit, $fault);
                if ($transfer['frozen'] === null || $size >= $budget || microtime(true) >= $deadline) {
                    return false;
                }
            }
            self::verify($job, $item, $from, $to, $budget, $buffer, $deadline, $commit, $fault);
            if ($transfer['index'] === $index || $size >= $budget) {
                break;
            }
            $budget -= $size;
        }
        return $transfer['index'] === count($entries);
    }

    /** Recheck a verified payload and return its complete root identity. */
    public static function assertStage(array $job, string $stage, bool $allowLinked = false): array
    {
        self::validateTransfer($job);
        $stage = self::normalized($stage);
        $transfer = $job['transfer'];
        $entries = $job['snapshot']['entries'];
        if ($transfer['index'] !== count($entries)) {
            throw self::checkpointInvalid();
        }
        $expected = self::indices($entries);
        $deadline = microtime(true) + self::INVENTORY_SECONDS;
        $root = null;
        foreach ($entries as $index => $item) {
            self::checkInventoryTime($deadline);
            $path = self::member($stage, $item['path']);
            $stat = self::stageEntry($path, $transfer['owned'][$index], $allowLinked);
            $root ??= FileManagerState::identity($stat);
            if ($item['identity'][2] === self::FILE) {
                self::assertStamp($stat, $transfer['stamps'][$index], $allowLinked && $stat['nlink'] === 2);
                continue;
            }
            $children = self::directoryNames($path, $deadline, self::MAX_ENTRIES);
            foreach ($children as $name) {
                $relative = $item['path'] === '' ? $name : $item['path'] . '/' . $name;
                if (!isset($expected[$relative])) {
                    throw self::stageChanged();
                }
            }
            self::stageEntry($path, $transfer['owned'][$index]);
        }
        return $root;
    }

    public static function readSmallSource(string $path, array $expected): string
    {
        $size = $expected['identity'][3];
        if ($size < 0 || $size > 65536) {
            throw self::checkpointInvalid();
        }
        $input = self::openSource($path, $expected);
        try {
            $bytes = stream_get_contents($input, $size + 1);
            if (!is_string($bytes) || strlen($bytes) !== $size) {
                throw self::sourceChanged();
            }
            self::confirmSource($input, $path, $expected);
            return $bytes;
        } finally {
            fclose($input);
        }
    }

    /** A verified single file moved from private scratch into the private directory payload. */
    public static function assertAttachedStage(array $job, string $path): void
    {
        self::validateTransfer($job);
        if (count($job['snapshot']['entries']) !== 1 || $job['transfer']['index'] !== 1
            || $job['snapshot']['entries'][0]['identity'][2] !== self::FILE) {
            throw self::checkpointInvalid();
        }
        $entry = self::stageEntry($path, $job['transfer']['owned'][0]);
        // A same-volume rename can update ctime while preserving the inode and content.
        self::assertStamp($entry, $job['transfer']['stamps'][0], true);
    }

    /** Remove recorded staged names only, leaving any unknown contents untouched for recovery. */
    public static function cleanup(array &$job, string $stage, float $deadline, callable $commit, ?Closure $fault = null): bool
    {
        $stage = self::normalized($stage);
        if (!self::present($stage)) {
            return true;
        }
        if (!isset($job['transfer'], $job['snapshot'])) {
            throw self::stageChanged();
        }
        self::validateTransfer($job);
        self::privateParent($stage);
        $owned = $job['transfer']['owned'];
        $entries = $job['snapshot']['entries'];
        $creating = $job['transfer']['creating'] ?? null;
        if (!isset($owned[0]) || ($creating !== null && self::present(self::member($stage, $entries[$creating]['path'])))) {
            throw self::stageChanged();
        }
        self::stageEntry($stage, $owned[0], true);
        $parents = self::indices($entries);
        $index = $job['transfer']['cleanup_index'] ?? count($owned) - 1;
        $start = $index;
        for ($count = 0; $index >= 0 && $count < 64 && microtime(true) < $deadline; $index--, $count++) {
            $relative = $entries[$index]['path'];
            $path = self::member($stage, $relative);
            if (!self::present($path)) {
                continue;
            }
            self::assertParents($stage, $relative, $parents, $owned);
            self::stageEntry($path, $owned[$index], true);
            $fault?->__invoke('during_stage_cleanup', $job);
            self::stageEntry($path, $owned[$index], true);
            if (!($owned[$index][2] === self::DIRECTORY ? @rmdir($path) : @unlink($path))) {
                throw self::stageChanged();
            }
            ProgressManager::syncDirectory(dirname($path));
            $fault?->__invoke('after_stage_cleanup_unlink', $job);
        }
        if ($start !== $index) {
            $job['transfer']['cleanup_index'] = $index;
            $commit($job);
        }
        return $index < 0;
    }

    private static function initialFile(): array
    {
        return ['offset' => 0, 'hash' => self::INITIAL_HASH, 'frozen' => null, 'verified_offset' => 0,
            'verified_hash' => self::INITIAL_HASH, 'reprocess_remaining' => 0];
    }

    private static function finishMember(array &$job, ?array $stamp, callable $commit): void
    {
        $transfer = &$job['transfer'];
        $transfer['stamps'][$transfer['index']++] = $stamp;
        $transfer = array_replace($transfer, self::initialFile());
        if (isset($job['snapshot']['entries'][$transfer['index']])) {
            $transfer['creating'] = $transfer['index'];
        }
        if ($stamp !== null) {
            $job['processed_files'] = ($job['processed_files'] ?? 0) + 1;
        }
        $commit($job);
    }

    private static function create(array &$job, string $path, int $index, bool $directory, callable $commit, ?Closure $fault): void
    {
        if (self::present($path)) {
            throw self::stageChanged();
        }
        $parent = dirname($path);
        $parentEntry = FileManagerState::stat($parent);
        if ($parentEntry === null || !self::canonical($parent) || ($parentEntry['mode'] & 0170000) !== self::DIRECTORY) {
            throw self::stageChanged();
        }
        if (($job['transfer']['creating'] ?? null) !== $index) {
            $job['transfer']['creating'] = $index;
            $commit($job);
        }
        $fault?->__invoke('before_payload_create', $job);
        $warning = '';
        self::stageEntry($parent, self::owner($parentEntry));
        // The entire payload lives under a private workspace until publication.
        $mask = umask(0022);
        try {
            $created = self::io(static fn() => $directory ? mkdir($path, 0755) : fopen($path, 'x+b'), $warning);
        } finally {
            umask($mask);
        }
        if ($created === false) {
            throw self::writeError($warning);
        }
        if ($directory) {
            $entry = FileManagerState::stat($path);
        } else {
            try {
                $entry = fstat($created);
                self::sync($job, $created);
            } finally {
                fclose($created);
            }
        }
        if (!$entry || $entry['ino'] === 0 || $entry['dev'] !== $parentEntry['dev']
            || ($entry['mode'] & 0170000) !== ($directory ? self::DIRECTORY : self::FILE)) {
            throw self::stageChanged();
        }
        $owner = self::owner($entry);
        self::stageEntry($parent, self::owner($parentEntry));
        self::stageEntry($path, $owner);
        ProgressManager::syncDirectory($parent);
        $fault?->__invoke('after_payload_create_before_record', $job);
        $job['transfer']['owned'][$index] = $owner;
        unset($job['transfer']['creating']);
        $commit($job);
        $fault?->__invoke('after_payload_created', $job);
    }

    private static function copy(array &$job, array $item, string $source, string $stage, int $budget, int $buffer,
        float $deadline, callable $commit, ?Closure $fault): void
    {
        $transfer = &$job['transfer'];
        $owner = $transfer['owned'][$transfer['index']];
        $size = $item['identity'][3];
        $offset = $transfer['offset'];
        $hash = $transfer['hash'];
        $started = hrtime(true);
        $in = self::openSource($source, $item);
        try {
            $out = self::openStage($stage, $owner, 'r+b');
            try {
                self::trimUncommitted($job, $out, $offset, $size, $commit);
                self::seek($in, $offset);
                self::seek($out, $offset);
                $written = 0;
                $capacity = intdiv($budget, self::MIB) * self::MIB;
                if ($capacity > 0) {
                    $capacity -= $offset % $capacity;
                }
                if ($offset < $size && $capacity > 0) {
                    $remaining = $job['snapshot']['bytes'] - ($job['committed_bytes'] ?? 0);
                    $reserve = max(16 * self::MIB, FILMBAZ['reserve_bytes']);
                    $free = @disk_free_space(dirname($stage));
                    if ($free === false || $free - $reserve < $remaining) {
                        throw new JobError('fo_space', 'فضای آزاد Volume برای ادامهٔ امن کپی کافی نیست.', 507);
                    }
                }
                while ($offset < $size && $written < $capacity && microtime(true) < $deadline) {
                    $length = min(self::MIB, $size - $offset);
                    $block = hash_init('sha256');
                    for ($remaining = $length; $remaining > 0; $remaining -= strlen($data)) {
                        $data = self::read($in, min($remaining, $buffer));
                        hash_update($block, $data);
                        $warning = '';
                        if (self::io(static fn() => fwrite($out, $data), $warning) !== strlen($data)) {
                            throw self::writeError($warning);
                        }
                    }
                    $hash = self::chain($hash, hash_final($block, true));
                    $offset += $length;
                    $written += $length;
                    $fault?->__invoke('during_copy', $job);
                }
                if ($written === 0 && $offset !== $size) {
                    return;
                }
                $fault?->__invoke('before_payload_sync', $job);
                self::sync($job, $out);
                $fault?->__invoke('after_payload_sync', $job);
                self::confirmSource($in, $source, $item);
            } finally {
                fclose($out);
            }
        } finally {
            fclose($in);
        }

        $named = self::stageEntry($stage, $owner);
        if ($named['size'] !== $offset) {
            throw self::checkpointInvalid();
        }
        $fault?->__invoke('before_checkpoint', $job);
        $transfer['offset'] = $job['current_offset'] = $offset;
        $transfer['hash'] = $hash;
        $redo = min($transfer['reprocess_remaining'], $written);
        $transfer['reprocess_remaining'] -= $redo;
        $job['reprocessed_bytes'] = ($job['reprocessed_bytes'] ?? 0) + $redo;
        $job['committed_bytes'] = ($job['committed_bytes'] ?? 0) + $written;
        $job['processed_bytes'] = ($job['processed_bytes'] ?? 0) + $written;
        $job['checkpoint_count'] = ($job['checkpoint_count'] ?? 0) + 1;
        self::addTiming($job, 'copy_ms', $started);
        if ($offset === $size) {
            $transfer['frozen'] = self::stamp($named);
        }
        $commit($job);
        $fault?->__invoke('after_checkpoint', $job);
    }

    private static function verify(array &$job, array $item, string $source, string $stage, int $budget, int $buffer,
        float $deadline, callable $commit, ?Closure $fault): void
    {
        $started = hrtime(true);
        $transfer = &$job['transfer'];
        $owner = $transfer['owned'][$transfer['index']];
        $size = $item['identity'][3];
        $offset = $transfer['verified_offset'];
        $verified = 0;
        $hash = $transfer['verified_hash'];
        $fault?->__invoke('before_verify', $job);
        $in = self::openSource($source, $item);
        try {
            $out = self::openStage($stage, $owner, 'rb');
            try {
                self::assertStamp(self::descriptor($out), $transfer['frozen']);
                self::seek($in, $offset);
                self::seek($out, $offset);
                $capacity = intdiv($budget, self::MIB) * self::MIB;
                $now = microtime(true);
                $sourceDeadline = $now + max(0, $deadline - $now) / 2;
                $end = $offset + min($capacity, $size - $offset);
                $digests = [];
                // Read a contiguous span from each descriptor to reduce seeks on a shared volume.
                for ($cursor = $offset; $cursor < $end && microtime(true) < $sourceDeadline;) {
                    $length = min(self::MIB, $size - $cursor);
                    $digests[] = self::blockHash($in, $length, $buffer);
                    $cursor += $length;
                }
                foreach ($digests as $sourceDigest) {
                    if ($verified > 0 && microtime(true) >= $deadline) {
                        break;
                    }
                    $length = min(self::MIB, $size - $offset);
                    $stageDigest = self::blockHash($out, $length, $buffer);
                    if (!hash_equals($sourceDigest, $stageDigest)) {
                        throw self::verificationFailed();
                    }
                    $hash = self::chain($hash, $sourceDigest);
                    $offset += $length;
                    $verified += $length;
                }
                self::confirmSource($in, $source, $item);
                self::assertStamp(self::descriptor($out), $transfer['frozen']);
                self::assertStamp(self::stageEntry($stage, $owner), $transfer['frozen']);
            } finally {
                fclose($out);
            }
        } finally {
            fclose($in);
        }
        if ($verified === 0 && $offset !== $size) {
            return;
        }
        $job['verified_bytes'] = ($job['verified_bytes'] ?? 0) + $verified;
        self::addTiming($job, 'verify_ms', $started);
        if ($offset === $size) {
            if (!hash_equals($transfer['hash'], $hash)) {
                throw self::verificationFailed();
            }
            self::finishMember($job, $transfer['frozen'], $commit);
        } else {
            $transfer['verified_offset'] = $offset;
            $transfer['verified_hash'] = $hash;
            $commit($job);
        }
        $fault?->__invoke('after_verify', $job);
    }

    /** @param resource $stream */
    private static function trimUncommitted(array &$job, $stream, int $offset, int $size, callable $commit): void
    {
        $actual = self::descriptor($stream)['size'];
        if ($actual < $offset || $actual > $size || $actual - $offset > 64 * self::MIB) {
            throw self::checkpointInvalid();
        }
        if ($actual === $offset) {
            return;
        }
        $transfer = &$job['transfer'];
        if ($actual - $offset > $transfer['reprocess_remaining']) {
            $transfer['reprocess_remaining'] = $actual - $offset;
            $commit($job);
        }
        if (!@ftruncate($stream, $offset)) {
            throw self::writeError('');
        }
        self::sync($job, $stream);
    }

    private static function inventory(string $root, string $relative, bool $public, ?int $device, callable $visit,
        float $deadline, int &$seen = 0, int $depth = 0): void
    {
        self::checkInventoryTime($deadline);
        if (++$seen > self::MAX_ENTRIES || $depth > self::MAX_DEPTH || strlen($relative) > 1000) {
            throw self::inventoryLimit();
        }
        $path = self::member($root, $relative);
        $entry = FileManagerState::stat($path);
        $kind = $entry === null ? 0 : $entry['mode'] & 0170000;
        if ($entry === null || $entry['ino'] === 0 || !self::canonical($path) || ($device !== null && $entry['dev'] !== $device)
            || !in_array($kind, [self::FILE, self::DIRECTORY], true) || (($public || $relative !== '') && !valid_component(basename($path)))
            || ($kind === self::FILE && ($entry['size'] < 0 || $entry['nlink'] !== 1
                || (($public || $relative !== '') && !valid_media_name(basename($path)))))) {
            throw new JobError('fo_protected', 'مسیر دارای عضو محافظت‌شده، پیوند یا فایل‌سیستم دیگری است.', 409);
        }
        $visit($relative, $entry);
        if ($kind === self::DIRECTORY) {
            $names = self::directoryNames($path, $deadline, self::MAX_ENTRIES - $seen);
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                self::inventory($root, $relative === '' ? $name : $relative . '/' . $name, $public, $entry['dev'], $visit,
                    $deadline, $seen, $depth + 1);
            }
            self::sourceEntry($path, ['identity' => FileManagerState::identity($entry), 'ctime' => $entry['ctime']]);
        }
    }

    private static function directoryNames(string $path, float $deadline, int $limit): array
    {
        $directory = @opendir($path);
        if ($directory === false) {
            throw new JobError('fo_read', 'خواندن فهرست پوشه کامل نشد.', 403);
        }
        $names = [];
        try {
            while (($name = readdir($directory)) !== false) {
                self::checkInventoryTime($deadline);
                if ($name !== '.' && $name !== '..') {
                    if (count($names) >= $limit) {
                        throw self::inventoryLimit();
                    }
                    $names[] = $name;
                }
            }
        } finally {
            closedir($directory);
        }
        return $names;
    }

    private static function sourceEntry(string $path, array $expected): array
    {
        $entry = FileManagerState::stat($path);
        if ($entry === null || !self::sameSource($entry, $expected) || !self::canonical($path)) {
            throw self::sourceChanged();
        }
        return $entry;
    }

    private static function sameSource(array $entry, array $expected): bool
    {
        $identity = FileManagerState::identity($entry);
        return $entry['ino'] !== 0 && $identity === $expected['identity'] && $entry['ctime'] === $expected['ctime']
            && ($identity[2] === self::DIRECTORY || $entry['nlink'] === 1);
    }

    /** @return resource */
    private static function openSource(string $path, array $expected)
    {
        self::sourceEntry($path, $expected);
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new JobError('fo_read', 'خواندن فایل مبدأ کامل نشد.', 403);
        }
        try {
            self::confirmSource($stream, $path, $expected);
            return $stream;
        } catch (Throwable $failure) {
            fclose($stream);
            throw $failure;
        }
    }

    /** @param resource $stream */
    private static function confirmSource($stream, string $path, array $expected): void
    {
        $opened = fstat($stream);
        if ($opened === false || !self::sameSource($opened, $expected)) {
            throw self::sourceChanged();
        }
        self::sourceEntry($path, $expected);
    }

    /** @return resource */
    private static function openStage(string $path, array $owner, string $mode)
    {
        self::stageEntry($path, $owner);
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            throw self::writeError('permission denied');
        }
        try {
            $opened = self::descriptor($stream);
            if (self::owner($opened) !== $owner || $opened['nlink'] !== 1) {
                throw self::stageChanged();
            }
            self::stageEntry($path, $owner);
            return $stream;
        } catch (Throwable $failure) {
            fclose($stream);
            throw $failure;
        }
    }

    private static function assertParents(string $root, string $relative, array $indices, array $owned): void
    {
        if ($relative === '') {
            return;
        }
        $parents = [];
        do {
            $relative = self::parent($relative);
            $parents[] = $relative;
        } while ($relative !== '');
        foreach (array_reverse($parents) as $parent) {
            $owner = $owned[$indices[$parent]] ?? null;
            if ($owner === null || $owner[2] !== self::DIRECTORY) {
                throw self::stageChanged();
            }
            self::stageEntry(self::member($root, $parent), $owner);
        }
    }

    private static function privateParent(string $stage): void
    {
        $parent = dirname($stage);
        $entry = FileManagerState::stat($parent);
        if ($entry === null || $entry['ino'] === 0 || ($entry['mode'] & 0170000) !== self::DIRECTORY || !self::canonical($parent)
            || (PHP_OS_FAMILY !== 'Windows' && ($entry['mode'] & 0077) !== 0)) {
            throw self::stageChanged();
        }
    }

    private static function stageEntry(string $path, array $owner, bool $allowLinked = false): array
    {
        $entry = FileManagerState::stat($path);
        if ($entry === null || $entry['ino'] === 0 || self::owner($entry) !== $owner || !self::canonical($path)
            || ($owner[2] === self::FILE && $entry['nlink'] !== 1 && (!$allowLinked || $entry['nlink'] !== 2))) {
            throw self::stageChanged();
        }
        return $entry;
    }

    private static function owner(array $entry): array
    {
        return [$entry['dev'], $entry['ino'], $entry['mode'] & 0170000];
    }

    private static function assertStamp(array $entry, array $expected, bool $allowLinkCtime = false): void
    {
        $actual = self::stamp($entry);
        if ($allowLinkCtime) {
            $actual[2] = $expected[2];
        }
        if ($actual !== $expected) {
            throw self::verificationFailed();
        }
    }

    private static function stamp(array $entry): array
    {
        return [$entry['size'], $entry['mtime'], $entry['ctime']];
    }

    private static function indices(array $entries): array
    {
        return array_flip(array_column($entries, 'path'));
    }

    private static function normalized(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    private static function canonical(string $path): bool
    {
        clearstatcache(true, $path);
        $real = @realpath($path);
        return $real !== false && !is_link($path) && FileManagerState::fold(self::normalized($real)) === FileManagerState::fold($path);
    }

    private static function present(string $path): bool
    {
        return FileManagerState::stat($path) !== null || is_link($path);
    }

    private static function member(string $root, string $relative): string
    {
        return $relative === '' ? $root : $root . '/' . $relative;
    }

    private static function parent(string $relative): string
    {
        $separator = strrpos($relative, '/');
        return $separator === false ? '' : substr($relative, 0, $separator);
    }

    /** @param resource $stream */
    private static function descriptor($stream): array
    {
        $stat = fstat($stream);
        if ($stat === false) {
            throw self::stageChanged();
        }
        return $stat;
    }

    /** @param resource $stream */
    private static function seek($stream, int $offset): void
    {
        if ($offset < 0 || @fseek($stream, $offset, SEEK_SET) !== 0 || ftell($stream) !== $offset) {
            throw self::checkpointInvalid();
        }
    }

    /** @param resource $stream */
    private static function read($stream, int $length): string
    {
        $block = @fread($stream, $length);
        if (!is_string($block) || $block === '') {
            throw new JobError('fo_read', 'خواندن فایل برای کپی یا بررسی محتوا کامل نشد.', 409);
        }
        return $block;
    }

    /** @param resource $stream */
    private static function blockHash($stream, int $length, int $buffer): string
    {
        $hash = hash_init('sha256');
        for ($remaining = $length; $remaining > 0; $remaining -= strlen($data)) {
            $data = self::read($stream, min($remaining, $buffer));
            hash_update($hash, $data);
        }
        return hash_final($hash, true);
    }

    // A stable digest chain across fixed-size blocks, not the standard SHA-256 of the entire file.
    private static function chain(string $previous, string $blockHash): string
    {
        $raw = hex2bin($previous);
        if ($raw === false || strlen($raw) !== 32) {
            throw self::checkpointInvalid();
        }
        return hash('sha256', $raw . $blockHash);
    }

    /** @param resource $stream */
    private static function sync(array &$job, $stream): void
    {
        $warning = '';
        $started = hrtime(true);
        if (!self::io(static fn() => fflush($stream) && ProgressManager::syncFile($stream), $warning)) {
            throw self::writeError($warning);
        }
        self::addTiming($job, 'fsync_ms', $started);
        $job['fsync_count'] = ($job['fsync_count'] ?? 0) + 1;
    }

    private static function addTiming(array &$job, string $metric, int $started): void
    {
        $job[$metric] = ($job[$metric] ?? 0) + (hrtime(true) - $started) / 1e6;
        $job['peak_memory_bytes'] = max($job['peak_memory_bytes'] ?? 0, memory_get_peak_usage(true));
    }

    private static function io(callable $operation, string &$warning): mixed
    {
        set_error_handler(static function (int $number, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        }, E_WARNING);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function setting(string $key, int $fallback, int $minimum, int $maximum): int
    {
        $value = FILMBAZ[$key] ?? $fallback;
        return is_int($value) && $value >= $minimum && $value <= $maximum ? $value : $fallback;
    }

    private static function checkInventoryTime(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw self::inventoryLimit();
        }
    }

    private static function inventoryLimit(): JobError
    {
        return new JobError('fo_inventory_limit', 'تعداد، عمق، طول مسیر یا زمان بررسی پوشه از حد عملیات پایدار بیشتر است.', 422);
    }

    private static function checkpointInvalid(): JobError
    {
        return new JobError('fo_corrupt_checkpoint', 'اندازه یا نقطهٔ ادامهٔ فایل موقت معتبر نیست.', 409);
    }

    private static function sourceChanged(): JobError
    {
        return new JobError('fo_source_changed', 'هویت، اندازه یا اعضای مبدأ در طول عملیات تغییر کرد.', 409);
    }

    private static function stageChanged(): JobError
    {
        return new JobError('fo_stage_ownership', 'هویت اعضای فضای خصوصی عملیات قابل تأیید نیست.', 409);
    }

    private static function verificationFailed(): JobError
    {
        return new JobError('fo_verification', 'تطابق محتوای فایل مبدأ با فایل موقت تأیید نشد.', 409);
    }

    private static function writeError(string $warning): JobError
    {
        return match (true) {
            preg_match('/quota|edquot|errno=122/i', $warning) === 1 => new JobError('fo_quota', 'سهمیهٔ فضای حساب هنگام نوشتن تمام شد.', 507),
            preg_match('/no space|disk full|enospc|errno=28/i', $warning) === 1 => new JobError('fo_space', 'فضای دیسک هنگام نوشتن تمام شد.', 507),
            preg_match('/permission denied|access is denied|errno=13/i', $warning) === 1 => new JobError('fo_permission', 'دسترسی لازم برای نوشتن فایل داده نشد.', 403),
            default => new JobError('fo_write', 'نوشتن یا تثبیت فایل موقت کامل نشد.', 507),
        };
    }
}
