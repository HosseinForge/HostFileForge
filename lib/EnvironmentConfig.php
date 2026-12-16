<?php
declare(strict_types=1);

final class EnvironmentConfig
{
    private const MAX_BYTES = 16384;
    private const HASH_VARIABLE = 'PASSWORD_HASH';
    private const KEYS = [
        'USERNAME' => 'username',
        self::HASH_VARIABLE => 'password_hash',
        'DOWNLOAD_DIR' => 'download_dir',
        'DOWNLOAD_URL' => 'download_url',
        'STATE_DIR' => 'state_dir',
        'LEGACY_META_DIR' => 'legacy_meta_dir',
        'REQUIRE_HTTPS' => 'require_https',
        'PROFILE' => 'profile',
        'DOCUMENT_ROOT' => 'optimizer_document_root',
        'SESSION_IDLE_SECONDS' => 'session_idle_seconds',
        'SITE_NAME' => 'site_name',
        'SITE_URL' => 'site_url',
        'SITE_LOGO_URL' => 'site_logo_url',
        'SITE_FAVICON_URL' => 'site_favicon_url',
        'DIRECTORY_HELPER' => 'directory_helper',
        'DIRECTORY_HELPER_SHA256' => 'directory_helper_sha256',
        'DIRECTORY_MODE' => 'directory_mode',
    ];

    public static function process(string $key): string|false
    {
        $preferred = getenv('HOSTFILEFORGE_' . $key);
        return $preferred === false ? getenv('FILMBAZ_' . $key) : $preferred;
    }

    public static function overrides(string $appRoot, string $configuredRoot): array
    {
        $process = [];
        foreach (self::KEYS as $variable => $key) {
            $value = self::process($variable);
            if ($value !== false) {
                $process[$variable] = $value;
            }
        }
        $roots = [$appRoot, $configuredRoot, $_SERVER['DOCUMENT_ROOT'] ?? '',
            $process['DOCUMENT_ROOT'] ?? ''];
        $path = self::process('ENV_FILE');
        $private = $path === false || $path === '' ? [] : self::read($path, $roots);
        $values = array_replace($private, $process);
        if ($path !== false && $path !== '' && !empty($values['DOCUMENT_ROOT'])) {
            self::privatePath($path, [$values['DOCUMENT_ROOT']]);
        }
        $result = [];
        foreach ($values as $variable => $value) {
            if (!str_starts_with($variable, 'SITE_')
                && (preg_match('/[\x00-\x1F\x7F]/', $value) || !preg_match('//u', $value))) {
                throw self::invalid();
            }
            $result[self::KEYS[$variable]] = match ($variable) {
                'REQUIRE_HTTPS' => match (strtolower($value)) {
                    'true', '1' => true,
                    'false', '0' => false,
                    default => throw self::invalid(),
                },
                'SESSION_IDLE_SECONDS' => preg_match('/\A[0-9]{2,5}\z/D', $value)
                    && (int)$value >= 60 && (int)$value <= 86400 ? (int)$value : throw self::invalid(),
                'LEGACY_META_DIR' => $value === 'null' || $value === '' ? null : self::absolute($value),
                'DIRECTORY_MODE' => in_array($value, ['standard', 'strict'], true) ? $value : throw self::invalid(),
                'STATE_DIR', 'DOWNLOAD_DIR', 'DOCUMENT_ROOT' => self::absolute($value),
                'DOWNLOAD_URL' => preg_match('~\A/(?!/)[A-Za-z0-9/_%.-]*\z~D', $value)
                    ? $value : throw self::invalid(),
                default => $value,
            };
        }
        return $result;
    }

    public static function validCredentials(mixed $username, mixed $hash): bool
    {
        return is_string($username) && $username !== '' && strlen($username) <= 128
            && trim($username) === $username && preg_match('//u', $username)
            && !preg_match('/[\x00-\x1f\x7f]/', $username)
            && is_string($hash) && strlen($hash) <= 255 && !preg_match('/[\x00-\x20\x7f]/', $hash)
            && (password_get_info($hash)['algo'] ?? null) !== null;
    }

    /** @param list<string> $roots */
    public static function privatePath(string $path, array $roots, bool $forCreation = false): string
    {
        self::absolute($path);
        $parent = realpath(dirname($path));
        if ($parent === false || is_link($path)) {
            throw self::invalid();
        }
        $canonical = $forCreation ? $parent . DIRECTORY_SEPARATOR . basename($path) : realpath($path);
        if ($canonical === false) {
            throw self::invalid();
        }
        $fold = static function (string $value): string {
            $value = rtrim(str_replace('\\', '/', $value), '/');
            return PHP_OS_FAMILY === 'Windows' ? strtolower($value) : $value;
        };
        $normalized = $fold($canonical);
        foreach ($roots as $root) {
            if ($root === '') {
                continue;
            }
            $real = realpath($root);
            if ($real === false) {
                throw self::invalid();
            }
            $public = $fold($real);
            if ($normalized === $public || str_starts_with($normalized, $public . '/')) {
                throw self::invalid();
            }
        }
        return $canonical;
    }

    private static function read(string $path, array $roots): array
    {
        $canonical = self::privatePath($path, $roots);
        $named = @stat($canonical);
        if (!self::privateFile($named)) {
            throw self::invalid();
        }
        $stream = @fopen($canonical, 'rb');
        if ($stream === false) {
            throw self::invalid();
        }
        try {
            $opened = fstat($stream);
            if (!self::privateFile($opened) || $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino']
                || is_link($canonical)) {
                throw self::invalid();
            }
            $data = stream_get_contents($stream, self::MAX_BYTES + 1);
            if ($data === false || strlen($data) > self::MAX_BYTES) {
                throw self::invalid();
            }
            return self::parse($data);
        } finally {
            fclose($stream);
        }
    }

    private static function privateFile(array|false $info): bool
    {
        return $info !== false && ($info['mode'] & 0170000) === 0100000
            && (PHP_OS_FAMILY === 'Windows' || ($info['mode'] & 0077) === 0);
    }

    public static function parse(string $data): array
    {
        $data = str_starts_with($data, "\xEF\xBB\xBF") ? substr($data, 3) : $data;
        if (strlen($data) > self::MAX_BYTES || !preg_match('//u', $data)
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $data)) {
            throw self::invalid();
        }
        $values = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $data)) as $line) {
            $line = trim($line, " \t");
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!preg_match('/\A([A-Z][A-Z0-9_]*)[ \t]*=[ \t]*(.*)\z/D', $line, $match)
                || !preg_match('/\A(?:HOSTFILEFORGE|FILMBAZ)_(.+)\z/D', $match[1], $alias)
                || !isset(self::KEYS[$alias[1]]) || isset($values[$match[1]])) {
                throw self::invalid();
            }
            $value = $match[2];
            if (str_starts_with($value, "'") || str_starts_with($value, '"')) {
                $quote = $value[0];
                $end = strpos($value, $quote, 1);
                if ($end === false || !preg_match('/\A(?:[ \t]+(?:#.*)?)?\z/D', substr($value, $end + 1))) {
                    throw self::invalid();
                }
                $value = substr($value, 1, $end - 1);
            } else {
                $value = rtrim(preg_replace('/(?:\A|[ \t]+)#.*\z/D', '', $value) ?? '', " \t");
                if (strpbrk($value, "\"'") !== false) {
                    throw self::invalid();
                }
            }
            if (str_contains($value, '<?') || str_contains($value, "\r")) {
                throw self::invalid();
            }
            $values[$match[1]] = $value;
        }
        $effective = [];
        foreach (self::KEYS as $key => $unused) {
            $value = $values['HOSTFILEFORGE_' . $key] ?? $values['FILMBAZ_' . $key] ?? null;
            if ($value !== null) {
                $effective[$key] = $value;
            }
        }
        return $effective;
    }

    private static function absolute(string $value): string
    {
        if (!preg_match('~\A(?:/(?!/)|[a-z]:[/\\\\])~iD', $value)
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw self::invalid();
        }
        return $value;
    }

    private static function invalid(): RuntimeException
    {
        return new RuntimeException('Invalid private environment configuration.');
    }
}
