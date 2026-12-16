<?php
declare(strict_types=1);

// Run in a disposable, unprivileged Linux container. Its executable is owned
// by the image administrator and the whole image is mounted read-only.
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !is_readable('/app/helper.sha256')) {
    exit(2);
}

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

/** @return list<string> */
function arguments(string $source, string $target): array
{
    $args = [$source, $target];
    foreach ([$source, dirname($source), dirname($target)] as $path) {
        $entry = lstat($path);
        $args[] = sprintf('%u', $entry['dev']);
        $args[] = sprintf('%u', $entry['ino']);
    }
    return $args;
}

function complete(array $job): array
{
    for ($i = 0; $i < 10 && $job['state'] === 'queued'; $i++) {
        $job = FileOperationQueue::step($job['id'], microtime(true) + 10);
    }
    check($job['state'] === 'completed', 'Persistent operation failed: ' . json_encode($job));
    return $job;
}

$fixture = '/tmp/filmbaz-test-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700);
$helper = '/usr/local/bin/hff-directory';
$digest = trim(file_get_contents('/app/helper.sha256'));
$config = ['download_dir' => $fixture . '/download', 'state_dir' => $fixture . '/state', 'legacy_meta_dir' => null,
    'require_https' => false, 'directory_mode' => 'strict', 'directory_helper' => $helper, 'directory_helper_sha256' => $digest];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($config, true) . ';');
putenv('HOSTFILEFORGE_CONFIG=' . $fixture . '/config.php');
require '/app/bootstrap.php';
StorageInitializer::ensure();

$download = $config['download_dir'];
$publisher = new DirectoryPublication();
$capability = $publisher->probe($download);
check(!$publisher->runtime()['ffi_usable'], 'FFI must be unavailable');
if (($argv[1] ?? '') === 'proc-disabled') {
    check($publisher->runtime()['native_helper'] === 'execution_unavailable', 'disabled native execution');
    check(!$capability['atomic_directory_publication'], 'unavailable publication reported as available');
    mkdir($download . '/keep');
    try {
        FileOperationQueue::enqueue('move', 'keep', 'untouched');
        throw new RuntimeException('Unexpected job admission');
    } catch (JobError $failure) {
        check($failure->reason === 'fm_directory_noreplace', 'unexpected rejection');
    }
    check(is_dir($download . '/keep') && !file_exists($download . '/untouched'), 'source or target modified');
    echo json_encode(['proc_disabled' => $capability, 'source_intact' => true], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
check($capability['backend'] === 'linux_helper' && $capability['native_verified'], json_encode($capability));
check(DirectoryNativeProcess::trust($helper, str_repeat('0', 64)) === 'untrusted_executable', 'hash mismatch');
check(DirectoryNativeProcess::trust('/usr/local/bin/../bin/hff-directory', $digest) === 'untrusted_executable', 'noncanonical executable');
copy($helper, $fixture . '/untrusted');
chmod($fixture . '/untrusted', 0555);
check(DirectoryNativeProcess::trust($fixture . '/untrusted', $digest) === 'untrusted_executable', 'user-writable ancestor');
check(DirectoryNativeProcess::invoke(PHP_BINARY, ['-n', '-r', 'usleep(3000000);'], 0.05) === 'timeout', 'process timeout and reap');
check(DirectoryNativeProcess::invoke(PHP_BINARY, ['-n', '-r', 'exit(15);']) === 'uncertain', 'unexpected exit status');

$source = $download . '/پوشهٔ آزمایشی ; $(ignored)';
$target = $download . '/مقصد آزمایشی & [fixture]';
mkdir($source);
mkdir($target);
file_put_contents($source . '/fixture.mkv', 'small fixture');
$identity = lstat($source);
$destination = lstat($target);
check(!$publisher->publish($source, $target) && lstat($target)['ino'] === $destination['ino'], 'empty destination replaced');
rmdir($target);
symlink($source, $target);
check(!$publisher->publish($source, $target) && is_link($target), 'symlink destination replaced');
unlink($target);
file_put_contents($target, 'existing file');
check(!$publisher->publish($source, $target) && file_get_contents($target) === 'existing file', 'existing file replaced');
unlink($target);
symlink($source, $download . '/linked-source');
check(DirectoryNativeProcess::invoke($helper, arguments($download . '/linked-source', $target)) === 'rejected', 'symlink source');
symlink($download, $fixture . '/linked-parent');
check(DirectoryNativeProcess::invoke($helper, arguments($source, $fixture . '/linked-parent/target')) === 'rejected', 'symlink parent');
check(DirectoryNativeProcess::invoke($helper, arguments($source, $download . '/../target')) === 'rejected', 'parent traversal');
check(DirectoryNativeProcess::invoke($helper, arguments($source, '/other/target')) === 'cross_volume', 'cross-volume refusal');
$stale = arguments($source, $target);
$stale[3] = '0';
check(DirectoryNativeProcess::invoke($helper, $stale) === 'rejected', 'stale source identity');
check($publisher->publish($source, $target), 'Unicode and literal shell metacharacters');
check(lstat($target)['ino'] === $identity['ino'] && !is_dir($source), 'moved source identity');

$tree = $download . '/first';
mkdir($tree);
file_put_contents($tree . '/fixture.mkv', 'durable fixture');
complete(FileOperationQueue::enqueue('copy', 'first', 'second'));
$before = lstat($download . '/second/fixture.mkv');
$move = complete(FileOperationQueue::enqueue('move', 'second', 'third'));
$after = lstat($download . '/third/fixture.mkv');
check($move['committed_bytes'] === 0 && $after['ino'] === $before['ino']
    && $after['dev'] === $before['dev'], 'metadata-only payload identity');
$trash = complete(FileOperationQueue::enqueue('trash', 'third', null));
complete(FileOperationQueue::enqueue('restore', null, 'third', trashId: $trash['id']));
check(file_get_contents($download . '/third/fixture.mkv') === 'durable fixture', 'restored data');
echo json_encode(['capability' => $capability, 'move' => array_intersect_key($move, array_flip([
    'inventory_ms', 'validation_ms', 'publication_ms', 'committed_bytes', 'state',
])), 'inode_preserved' => true, 'peak_php_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR), PHP_EOL;
