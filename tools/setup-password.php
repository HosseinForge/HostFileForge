<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/lib/EnvironmentConfig.php';

try {
    $args = getopt('', ['username:', 'env-file:', 'document-root:']);
    $username = $args['username'] ?? 'admin';
    $target = $args['env-file'] ?? null;
    $root = $args['document-root'] ?? null;
    if (!is_string($username) || !preg_match('/\A[A-Za-z0-9._-]{1,128}\z/D', $username)
        || ($target !== null && (!is_string($target) || !is_string($root) || $root === ''))) {
        throw new RuntimeException('Use --username=NAME and optionally --env-file=ABSOLUTE_PATH --document-root=ABSOLUTE_PATH.');
    }
    if (stream_isatty(STDIN)) {
        throw new RuntimeException('Pipe two copies of the password from a hidden prompt. See the installation guide.');
    }
    $first = fgets(STDIN, 1027);
    $second = fgets(STDIN, 1027);
    $password = is_string($first) ? preg_replace('/\r?\n\z/D', '', $first) : null;
    $confirmation = is_string($second) ? preg_replace('/\r?\n\z/D', '', $second) : null;
    $argon = defined('PASSWORD_ARGON2ID');
    $limit = $argon ? 1024 : 72;
    if (!is_string($password) || !is_string($confirmation) || strlen($password) < 12
        || strlen($password) > $limit || preg_match('/[\x00\r\n]/', $password)
        || !hash_equals($password, $confirmation)) {
        throw new RuntimeException('Passwords must match and be 12 to ' . $limit . ' bytes long.');
    }
    $hash = $argon
        ? password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1])
        : password_hash($password, PASSWORD_DEFAULT);
    unset($first, $second, $password, $confirmation);
    $credentials = 'HOSTFILEFORGE_USERNAME=' . $username . "\nHOSTFILEFORGE_PASSWORD_HASH='" . $hash . "'\n";

    if ($target === null) {
        fwrite(STDOUT, $credentials);
        exit;
    }
    $path = EnvironmentConfig::privatePath($target, [dirname(__DIR__), $root], true);
    $previous = umask(0077);
    try {
        $stream = @fopen($path, 'xb');
    } finally {
        umask($previous);
    }
    if ($stream === false) {
        throw new RuntimeException('The private file could not be created exclusively.');
    }
    try {
        if (fwrite($stream, $credentials) !== strlen($credentials) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('The private file could not be written. Inspect it offline before retrying.');
        }
    } finally {
        fclose($stream);
    }
    fwrite(STDOUT, "Private environment file created.\n");
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
