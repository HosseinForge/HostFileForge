<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/EnvironmentConfig.php';

$configuredPath = EnvironmentConfig::process('CONFIG');
$explicit = $configuredPath !== false && $configuredPath !== '';
$localPath = $explicit ? $configuredPath : __DIR__ . '/config.local.php';
$local = [];
if ($explicit || is_file($localPath)) {
    if (!@is_file($localPath) || !@is_readable($localPath)) {
        throw new RuntimeException('Private configuration is unavailable.');
    }
    $local = require $localPath;
    if (!is_array($local)) {
        throw new RuntimeException('Private configuration must return an array.');
    }
}
$local = array_replace($local, EnvironmentConfig::overrides(__DIR__, is_string($local['optimizer_document_root'] ?? null)
    ? $local['optimizer_document_root'] : ''));
$base = dirname(__DIR__);
$profiles = require __DIR__ . '/config.profiles.php';
$profile = $local['profile'] ?? 'balanced';
if (!is_string($profile) || !isset($profiles[$profile])) {
    throw new RuntimeException('Invalid transfer profile.');
}

$config = array_replace([
    'username' => 'admin',
    'password_hash' => '',
    'download_dir' => $base . '/dl',
    'download_url' => '/dl',
    'state_dir' => $base . '/.filmbaz-state',
    'legacy_meta_dir' => $base . '/meta',
    'max_bytes' => 64 * 1024 * 1024 * 1024,
    'reserve_bytes' => 32 * 1024 * 1024,
    'max_retries' => 5,
    'retry_base_seconds' => 2,
    'retry_max_seconds' => 120,
    'retry_after_max_seconds' => 86400,
    'max_jobs' => 500,
    'session_idle_seconds' => 4 * 3600,
    'require_https' => true,
    'download_rules_external' => false,
    'optimizer_monitor' => true,
    'optimizer_runtime_enabled' => true,
    'optimizer_override_manual' => false,
    'optimizer_document_root' => '',
    'optimizer_cron_interval_seconds' => null,
    'optimizer_max_workers' => null,
    'optimizer_max_replay_bytes' => null,
    'source_ports' => [80, 443],
    // Exceptions must be exact origins whose hosts are IP literals.
    'private_origins' => [],
    'extensions' => [
        'mkv', 'mp4', 'm4v', 'avi', 'mov', 'wmv', 'webm', 'mpg', 'mpeg', 'ts', 'm2ts',
        'mp3', 'm4a', 'aac', 'flac', 'ogg', 'opus', 'wav', 'srt', 'ass', 'ssa', 'vtt',
        'zip', 'rar', '7z', 'gz', 'tar',
    ],
], $profiles[$profile], $local);
$config['profile'] = $profile;
$config['optimizer_explicit_keys'] = array_keys($local);
return $config;
