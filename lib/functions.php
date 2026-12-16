<?php
declare(strict_types=1);

class JobError extends RuntimeException
{
    public function __construct(public string $reason, string $message, public int $httpStatus = 409)
    {
        parent::__construct($message);
    }
}

function json_response(array $data, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(PHP_SAPI === 'cli' ? $data : I18n::response($data),
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function request_string(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key]) ? $source[$key] : '';
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function valid_uid(string $uid): bool
{
    return preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $uid) === 1;
}

function parse_bytes(string $value): ?int
{
    if (!preg_match('/\A[0-9]+\z/D', $value)) {
        return null;
    }
    $value = ltrim($value, '0') ?: '0';
    $max = (string) PHP_INT_MAX;
    if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
        return null;
    }
    return (int)$value;
}

function valid_component(string $name): bool
{
    return strlen($name) <= 235
        && preg_match('/\A[\p{L}\p{M}\p{N}_()\[\] -][\p{L}\p{M}\p{N}._()\[\] +&,-]*\z/uD', $name) === 1
        && trim($name, ' .') === $name
        && !preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:[ .]|$)/iu', $name);
}

function valid_media_name(string $name): bool
{
    if (!valid_component($name)) {
        return false;
    }
    $segments = explode('.', strtolower($name));
    $extension = array_pop($segments);
    // Keep this deny rule in sync with FilesMatch in ops/download.htaccess.
    return in_array($extension, FILMBAZ['extensions'], true)
        && !preg_match('/(?i)(^\.|\.(?:part|php[0-9]*|pht(?:ml)?|phar|cgi|fcgi|shtml|inc|asp[x]?|jsp|pl|py|rb|html?|xhtml|svgz?|[cm]?js|wasm|xslt?|hta|exe|dll|bat|cmd|ps1|sh|com|msi|vbs)(?:\.|$))/', $name);
}

function safe_relative_dir(string $dir): string
{
    $dir = trim(str_replace('\\', '/', $dir));
    if (strlen($dir) > 1000) {
        throw new JobError('invalid_path', 'مسیر پوشه بیش از حد طولانی است.', 400);
    }
    if ($dir !== '') {
        foreach (explode('/', $dir) as $component) {
            if (!valid_component($component)) {
                throw new JobError('invalid_path', 'مسیر پوشه معتبر نیست.', 400);
            }
        }
    }
    return $dir;
}

function prepare_directory(string $path, int $mode): void
{
    StorageInitializer::prepare($path, $mode);
}

/** @return resource|false */
function open_private_file(string $path, string $mode)
{
    $previous = umask(0077);
    try {
        return @fopen($path, $mode);
    } finally {
        umask($previous);
    }
}

function build_file_url(string $dir, string $name): string
{
    $base = FILMBAZ['download_url'];
    if (!is_string($base) || !preg_match('~\A/(?!/)[A-Za-z0-9/_%.-]*\z~D', $base)) {
        throw new JobError('configuration', 'مسیر عمومی دانلود باید مسیر نسبی از ریشه سایت باشد.', 503);
    }
    return rtrim($base, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($dir . '/' . $name, '/'))));
}
