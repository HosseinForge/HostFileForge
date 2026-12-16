<?php
declare(strict_types=1);
namespace FilmBazFault;

use DirectoryIterator;
use JobError;
use JsonException;
use HttpClient;
use LockManager;
use Logger;
use Throwable;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !getenv('FILMBAZ_CONFIG')) {
    exit(2);
}
require dirname(__DIR__) . '/bootstrap.php';

function fopen(string $path, string $mode)
{
    if ($_SERVER['argv'][1] === 'permission' && str_ends_with($path, '.part')) {
        return false;
    }
    return \fopen($path, $mode);
}

function fwrite($file, string $bytes)
{
    static $writes = 0;
    if ($_SERVER['argv'][1] === 'write' && str_ends_with(stream_get_meta_data($file)['uri'], '.part')) {
        return $writes++ === 0 ? \fwrite($file, substr($bytes, 0, 128)) : false;
    }
    return \fwrite($file, $bytes);
}

function fflush($file): bool
{
    if ($_SERVER['argv'][1] === 'flush' && str_ends_with(stream_get_meta_data($file)['uri'], '.part')) {
        return false;
    }
    return \fflush($file);
}

function rename(string $from, string $to): bool
{
    static $writes = 0;
    if ($_SERVER['argv'][1] === 'metadata' && str_starts_with(basename($to), 'job-') && ++$writes === 3) {
        return false;
    }
    return \rename($from, $to);
}

function link(string $part, string $final): bool
{
    return $_SERVER['argv'][1] !== 'publish' && \link($part, $final);
}

// Evaluate the checked-out classes in this CLI fixture's namespace to replace specific I/O calls.
foreach (['ProgressManager', 'Downloader'] as $name) {
    $code = file_get_contents(dirname(__DIR__) . '/lib/' . $name . '.php');
    $code = str_replace(
        'declare(strict_types=1);',
        'declare(strict_types=1); namespace FilmBazFault;'
        . ' use \DirectoryIterator; use \JobError; use \JsonException; use \HttpClient;'
        . ' use \LockManager; use \Logger; use \StorageInitializer; use \OptimizerMonitor; use \FileManagerState; use \Throwable; use \HashContext;',
        $code
    );
    eval(substr($code, strlen('<?php')));
}
echo json_encode((new Downloader())->step($argv[2]), JSON_THROW_ON_ERROR), PHP_EOL;
