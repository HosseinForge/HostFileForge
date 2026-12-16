<?php
declare(strict_types=1);

final class HttpClient
{
    public function normalizeUrl(string $url): string
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new JobError('invalid_url', 'آدرس URL معتبر نیست.', 400);
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $ip = trim($host, '[]');
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
            || (!filter_var($ip, FILTER_VALIDATE_IP)
                && (!str_contains($host, '.') || !preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*\z/D', $host)))) {
            throw new JobError('invalid_url', 'مقصد URL مجاز نیست.', 400);
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $origin = $scheme . '://' . $host . ':' . $port;
        if (!in_array($port, FILMBAZ['source_ports'], true) && !$this->privateOriginAllowed($origin, $ip)) {
            throw new JobError('invalid_url', 'درگاه مقصد مجاز نیست.', 400);
        }
        return $origin . (($parts['path'] ?? '') ?: '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    public function request(
        string $url,
        float $deadline,
        callable $beforeBody,
        callable $write,
        callable $abort,
        ?array $range = null,
        ?array $identity = null,
        bool $head = false,
        ?callable $observe = null
    ): array {
        $url = $this->normalizeUrl($url);
        $trackPerformance = $observe !== null || (class_exists(OptimizerMonitor::class, false) && OptimizerMonitor::enabled());
        for ($hop = 0; $hop <= 5; $hop++) {
            if ($abort()) {
                return ['errno' => 42, 'status' => 0, 'headers' => [], 'redirect' => false];
            }
            [$resolve, $approvedAddresses, $dnsMs] = $this->resolve($url, $trackPerformance);
            $remaining = (int)(($deadline - microtime(true)) * 1000);
            if ($remaining <= 0) {
                return ['errno' => 28, 'status' => 0, 'headers' => [], 'redirect' => false];
            }
            $status = 0;
            $version = '';
            $headers = [];
            $redirect = false;
            $accepted = false;
            $headerBytes = 0;
            $payloadBytes = 0;
            $finalHeaders = false;
            $requestHeaders = ['Accept-Encoding: identity', 'Accept: */*'];
            if ($range !== null) {
                $requestHeaders[] = 'Range: bytes=' . $range[0] . '-' . ($range[1] ?? '');
                if ($identity !== null && hash_equals($identity['resource'], hash('sha256', $url))) {
                    $requestHeaders[] = 'If-Range: ' . $identity['validator'];
                }
            }
            $curl = curl_init($url);
            if ($curl === false) {
                throw new JobError('configuration', 'ایجاد اتصال cURL ممکن نیست.', 503);
            }
            $protocolOptions = defined('CURLOPT_PROTOCOLS_STR')
                ? [constant('CURLOPT_PROTOCOLS_STR') => 'http,https']
                : [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
            $observerOptions = $observe !== null ? [CURLOPT_BUFFERSIZE => 16384] : [];
            $ok = curl_setopt_array($curl, $protocolOptions + $observerOptions + [
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => $resolve,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PATH_AS_IS => true,
                CURLOPT_HTTP_CONTENT_DECODING => false,
                CURLOPT_TIMEOUT_MS => $remaining,
                CURLOPT_CONNECTTIMEOUT_MS => min($remaining, FILMBAZ['connect_seconds'] * 1000),
                CURLOPT_NOSIGNAL => true,
                CURLOPT_NOBODY => $head,
                // Keep the transfer client identifier for origins that vary responses by User-Agent.
                CURLOPT_USERAGENT => 'FilmBazPro/2.0',
                CURLOPT_HTTPHEADER => $requestHeaders,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static fn() => $abort() ? 1 : 0,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (
                    &$status, &$version, &$headers, &$redirect, &$accepted, &$headerBytes, &$finalHeaders,
                    $beforeBody, $url, $approvedAddresses
                ): int {
                    $length = strlen($line);
                    $headerBytes += $length;
                    if ($headerBytes > 32768) {
                        return 0;
                    }
                    if ($finalHeaders) {
                        return $length; // Trailers cannot replace response headers.
                    }
                    $line = rtrim($line, "\r\n");
                    if (preg_match('~\AHTTP/(1\.[01]|2|3) ([0-9]{3})(?: |$)~D', $line, $match)) {
                        $version = $match[1];
                        $status = (int)$match[2];
                        $headers = [];
                    } elseif ($line === '' && $status >= 200) {
                        $peer = curl_getinfo($handle, CURLINFO_PRIMARY_IP);
                        $binaryPeer = is_string($peer) && $peer !== '' ? @inet_pton($peer) : false;
                        if ($binaryPeer === false || !in_array($binaryPeer, $approvedAddresses, true)) {
                            throw new JobError('blocked_destination', 'نشانی اتصال با مقصد اعتبارسنجی‌شده برابر نیست.', 400);
                        }
                        $finalHeaders = true;
                        $redirect = in_array($status, [301, 302, 303, 307, 308], true);
                        $accepted = !$redirect && $beforeBody($status, $headers, $url, $version);
                        return $accepted ? $length : 0;
                    } elseif (preg_match('/\A([A-Za-z0-9!#$%&\x27*+.^_`|~-]+):([^\x00-\x08\x0a-\x1f\x7f]*)\z/D', $line, $match)) {
                        $headers[strtolower($match[1])][] = trim($match[2], " \t");
                    } elseif ($line !== '') {
                        return 0;
                    }
                    return $length;
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$accepted, &$payloadBytes, $trackPerformance, $write): int {
                    $length = strlen($data);
                    if ($trackPerformance) {
                        $payloadBytes += $length;
                    }
                    return $accepted && $write($data) ? $length : 0;
                },
            ]);
            if (!$ok) {
                throw new JobError('configuration', 'تنظیمات اتصال cURL قابل اعمال نیست.', 503);
            }
            $networkStarted = hrtime(true);
            if ($observe === null) {
                Logger::metric('requests', 1);
                if ($trackPerformance && $range !== null) {
                    Logger::metric('range_requests', 1);
                }
            }
            try {
                curl_exec($curl);
            } finally {
                if ($observe === null) {
                    Logger::metric('network_ms', (hrtime(true) - $networkStarted) / 1e6);
                    if ($trackPerformance) {
                        Logger::metric('payload_bytes', $payloadBytes);
                    }
                }
            }
            $errno = curl_errno($curl);
            if ($observe !== null) {
                $info = curl_getinfo($curl);
                $observe(self::timing($curl, $dnsMs) + [
                    'status' => $status,
                    'errno' => $errno,
                    'redirect' => $redirect,
                    'total_ms' => (hrtime(true) - $networkStarted) / 1e6 + ($dnsMs ?? 0),
                    'header_bytes' => max($headerBytes, (int)($info['header_size'] ?? 0)),
                    'request_bytes' => (int)($info['request_size'] ?? 0),
                    'payload_bytes' => max($payloadBytes, (int)($info['size_download'] ?? 0)),
                ]);
            } elseif ($trackPerformance) {
                foreach (self::timing($curl, $dnsMs) as $field => $value) {
                    if ($value !== null) {
                        Logger::metric($field, $value);
                    }
                }
                if ($redirect) {
                    Logger::metric('redirects', 1);
                }
            }
            unset($curl);
            if (!$redirect) {
                return compact('errno', 'status', 'headers', 'accepted');
            }
            $location = self::single($headers, 'location');
            if ($location === null || $location === '') {
                throw new JobError('redirect', 'پاسخ تغییر مسیر معتبر نیست.');
            }
            $next = $this->normalizeUrl($this->redirectUrl($url, $location));
            if (str_starts_with($url, 'https:') && !str_starts_with($next, 'https:')) {
                throw new JobError('redirect', 'تغییر مسیر از HTTPS به HTTP مجاز نیست.');
            }
            $url = $next;
        }
        throw new JobError('redirect', 'تعداد تغییر مسیر بیش از حد مجاز است.');
    }

    /** @return array{dns_ms: ?float, tcp_ms: ?float, tls_ms: ?float, ttfb_ms: ?float} */
    private static function timing(\CurlHandle $curl, ?float $dnsMs): array
    {
        $lookup = (float)curl_getinfo($curl, CURLINFO_NAMELOOKUP_TIME);
        $connected = (float)curl_getinfo($curl, CURLINFO_CONNECT_TIME);
        $firstByte = (float)curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME);
        $handshake = defined('CURLINFO_APPCONNECT_TIME')
            ? (float)curl_getinfo($curl, constant('CURLINFO_APPCONNECT_TIME')) : 0.0;
        return [
            'dns_ms' => $dnsMs,
            'tcp_ms' => $connected > 0 ? max(0.0, ($connected - $lookup) * 1000) : null,
            'tls_ms' => $handshake > 0 ? max(0.0, ($handshake - $connected) * 1000) : null,
            'ttfb_ms' => $firstByte > 0 ? $firstByte * 1000 : null,
        ];
    }

    public static function single(array $headers, string $field): ?string
    {
        $values = $headers[$field] ?? [];
        return count($values) === 1 ? $values[0] : null;
    }

    public static function identity(array $headers, string $url): ?array
    {
        $etag = self::single($headers, 'etag');
        if ($etag !== null && preg_match('/\A"[\x21\x23-\x7e]{0,512}"\z/D', $etag)) {
            return ['resource' => hash('sha256', $url), 'kind' => 'etag', 'validator' => $etag];
        }
        $modified = self::single($headers, 'last-modified');
        $date = self::single($headers, 'date');
        if (!isset($headers['etag']) && $modified !== null && $date !== null
            && ($last = self::httpDate($modified)) !== null
            && ($sent = self::httpDate($date)) !== null && $sent - $last >= 60) {
            return ['resource' => hash('sha256', $url), 'kind' => 'last-modified', 'validator' => $modified];
        }
        return null;
    }

    public static function httpDate(string $value): ?int
    {
        $time = strtotime($value);
        return $time !== false && gmdate('D, d M Y H:i:s', $time) . ' GMT' === $value ? $time : null;
    }

    private function privateOriginAllowed(string $origin, string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false && in_array($origin, FILMBAZ['private_origins'], true);
    }

    /** @return array{list<string>, list<string|false>, ?float} Rule, peer addresses, and DNS lookup duration. */
    private function resolve(string $url, bool $measure): array
    {
        $parts = parse_url($url);
        $host = trim($parts['host'], '[]');
        $port = $parts['port'];
        $origin = $parts['scheme'] . '://' . $parts['host'] . ':' . $port;
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!$this->privateOriginAllowed($origin, $host) && !$this->isPublic($host)) {
                throw new JobError('blocked_destination', 'اتصال به این مقصد مجاز نیست.', 400);
            }
            return [[], [inet_pton($host)], null];
        }
        $dnsStarted = $measure ? hrtime(true) : null;
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $dnsMs = $dnsStarted === null ? null : (hrtime(true) - $dnsStarted) / 1e6;
        $ips = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip === null) {
                continue;
            }
            if (!$this->isPublic($ip)) {
                throw new JobError('blocked_destination', 'اتصال به این مقصد مجاز نیست.', 400);
            }
            $ips[$ip] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }
        if ($ips === []) {
            throw new JobError('dns', 'پیدا کردن آدرس سرور مبدأ ناموفق بود.', 502);
        }
        if (curl_version()['version_number'] < 0x073b00) {
            $ips = array_slice($ips, 0, 1, true); // libcurl 7.59 added comma-separated addresses.
        }
        return [
            [$host . ':' . $port . ':' . implode(',', $ips)],
            array_map('inet_pton', array_keys($ips)),
            $dnsMs,
        ];
    }

    private function isPublic(string $ip): bool
    {
        $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE
            : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) {
            return false;
        }
        $binary = inet_pton($ip);
        $first = ord($binary[0]);
        $second = ord($binary[1]);
        if (strlen($binary) === 16) {
            return ($first & 0xE0) === 0x20 && $first !== 0x3f && $first !== 0x5f
                && !str_starts_with($binary, "\x20\x02")
                && !str_starts_with($binary, "\x20\x01\x00")
                && !str_starts_with($binary, "\x20\x01\x0d\xb8");
        }
        return $first !== 0 && $first < 224 && !($first === 100 && $second >= 64 && $second <= 127)
            && !($first === 198 && in_array($second, [18, 19], true))
            && !in_array(substr($binary, 0, 3), ["\xc0\x00\x00", "\xc0\x00\x02", "\xc0\x58\x63", "\xc6\x33\x64", "\xcb\x00\x71"], true);
    }

    private function redirectUrl(string $url, string $location): string
    {
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $location)) {
            return $location;
        }
        $parts = parse_url($url);
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . ':' . $parts['port'];
        $relative = explode('#', $location, 2)[0];
        if ($relative === '') {
            return $url;
        }
        if ($relative[0] === '?') {
            return $origin . $parts['path'] . $relative;
        }
        [$path, $query] = array_pad(explode('?', $relative, 2), 2, null);
        if ($path[0] !== '/') {
            $path = substr($parts['path'], 0, strrpos($parts['path'], '/') + 1) . $path;
        }
        $pieces = [];
        foreach (explode('/', substr($path, 1)) as $piece) {
            if ($piece === '..') {
                array_pop($pieces);
            } elseif ($piece !== '.') {
                $pieces[] = $piece;
            }
        }
        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $pieces[] = '';
        }
        return $origin . '/' . implode('/', $pieces) . ($query !== null ? '?' . $query : '');
    }
}
