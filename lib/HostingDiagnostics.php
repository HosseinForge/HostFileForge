<?php
declare(strict_types=1);

final class HostingDiagnostics
{
    public function collect(bool $active, bool $timedIo = false, ?array $scheduler = null): array
    {
        $rows = [];
        $add = static function (string $id, string $label, string $status, string $detail, string $action = '') use (&$rows): void {
            $rows[] = compact('id', 'label', 'status', 'detail', 'action');
        };
        $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        $add('php', t('نسخه PHP'), PHP_VERSION_ID >= 80100 ? 'PASS' : 'FAIL', $phpVersion, t('از ساخت دارای پشتیبانی امنیتی میزبان استفاده کنید.'));
        $add('architecture', t('اندازه Integer'), PHP_INT_SIZE >= 8 ? 'PASS' : 'FAIL', (8 * PHP_INT_SIZE) . ' bit',
            t('برای انتقال، PHP ۶۴ بیتی را برای وب و Worker انتخاب کنید.'));
        $add('sapi', t('PHP SAPI و سیستم‌عامل'), 'PASS', PHP_SAPI . ' / ' . PHP_OS_FAMILY);

        foreach (['curl', 'hash', 'json', 'session', 'openssl', 'mbstring'] as $name) {
            $enabled = extension_loaded($name);
            $optional = in_array($name, ['openssl', 'mbstring'], true);
            $add('ext_' . $name, t('افزونه ') . $name, $enabled ? 'PASS' : ($optional ? 'WARNING' : 'FAIL'),
                $enabled ? t('بارگذاری شده است.') : t('در این SAPI در دسترس نیست.'));
        }
        $curl = function_exists('curl_version') ? curl_version() : null;
        $curlVersion = is_array($curl) && is_string($curl['version'] ?? null)
            && preg_match('/\A[0-9]+\.[0-9]+(?:\.[0-9]+)?\z/D', $curl['version']) ? $curl['version'] : null;
        $tls = is_array($curl) && defined('CURL_VERSION_SSL') && (((int)($curl['features'] ?? 0)) & CURL_VERSION_SSL) !== 0;
        $add('libcurl', t('libcurl و پشتیبانی TLS'), $curlVersion && $tls ? 'PASS' : 'FAIL',
            ($curlVersion ?? t('نامشخص')) . ($tls ? t(' / TLS در ساخت موجود است.') : t(' / TLS تأیید نشد.')),
            t('پشتیبانی ساخت جایگزین آزمون گواهی و اتصال از هاست نیست.'));
        $functions = ['curl_init', 'dns_get_record', 'disk_free_space', 'fflush', 'flock', 'fopen', 'fseek', 'fsync',
            'fwrite', 'hash_init', 'ignore_user_abort', 'link', 'rename', 'session_start'];
        $missing = array_values(array_filter($functions, static fn(string $name): bool => !function_exists($name)));
        $requiredMissing = array_diff($missing, ['link']);
        $add('functions', t('توابع مرتبط برنامه'), $requiredMissing !== [] ? 'FAIL' : ($missing !== [] ? 'WARNING' : 'PASS'),
            $missing === [] ? t('توابع بررسی‌شده موجودند.') : t('در دسترس نیستند: ') . implode(t('، '), $missing),
            t('فهرست محدودیت‌ها و امکان جایگزین انتشار را با میزبان بررسی کنید.'));
        $disabledSetting = (string)ini_get('disable_functions');
        $disabled = array_values(array_filter(array_map('trim', explode(',', substr($disabledSetting, 0, 4096))),
            static fn(string $name): bool => preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,80}\z/D', $name) === 1));
        $add('disable_functions', 'disable_functions', $disabledSetting !== '' ? 'WARNING' : 'PASS',
            $disabledSetting === '' ? t('مقدار محدودکننده مشاهده نشد.')
                : (implode(t('، '), array_slice($disabled, 0, 25)) ?: t('محدودیت تنظیم شده است.')));
        $add('open_basedir', 'open_basedir', ini_get('open_basedir') ? 'WARNING' : 'PASS',
            ini_get('open_basedir') ? t('فعال است؛ مسیرها در گزارش درج نمی‌شوند.') : t('محدودیت تنظیم نشده است.'),
            t('دسترسی SAPI وب و CLI به مسیرهای مجاز برنامه را جداگانه بررسی کنید.'));

        foreach (['max_execution_time', 'hard_timeout', 'max_input_time', 'memory_limit', 'upload_max_filesize',
            'post_max_size', 'max_file_uploads', 'max_input_vars'] as $directive) {
            $value = ini_get($directive);
            $safe = is_string($value) && preg_match('/\A-?[0-9]{1,9}[KMG]?\z/iD', trim($value));
            $add('ini_' . $directive, $directive, $safe ? 'PASS' : 'UNKNOWN',
                $safe ? trim($value) : t('مقدار قابل گزارش نیست.'), t('مهلت یا سقف مؤثر را در میزبان بررسی کنید.'));
        }
        try {
            $uploadLimits = Uploads::limits();
            $root = UploadStore::root();
            $activeUploads = 0;
            if ($root !== null) {
                foreach (UploadStore::all($root) as $upload) {
                    $activeUploads += (int)!Uploads::terminal($upload);
                }
            }
            $add('browser_upload', t('آپلود مرورگر'), 'PASS',
                t('PUT خام / سقف فایل ') . $uploadLimits['max_bytes'] . t(' B / سقف قطعه ') . $uploadLimits['max_chunk_bytes']
                . t(' B / نشست فعال ') . $activeUploads, t('سقف مؤثر درخواست را با وب‌سرور و پراکسی بررسی کنید.'));
        } catch (Throwable $failure) {
            $add('browser_upload', t('آپلود مرورگر'), 'WARNING', t('پیکربندی یا فضای خصوصی آپلود قابل تأیید نیست.'));
        }
        $uploadTemp = ini_get('upload_tmp_dir') ?: sys_get_temp_dir();
        $zip = MediaArchive::supported();
        $zipVersion = $zip && defined('ZipArchive::LIBZIP_VERSION') ? ZipArchive::LIBZIP_VERSION : null;
        $add('media_zip', t('ابزار ZIP کتابخانه'), $zip ? 'PASS' : 'WARNING',
            $zip ? t('ZipArchive و جریان عضو موجودند. libzip: ') . ($zipVersion ?? t('نامشخص')) . t(' · عملکرد در آزمون فعال سنجیده می‌شود.')
                : t('ZipArchive یا توابع لازم libzip در دسترس نیستند.'));
        $add('media_zip64', t('ZIP64 در کتابخانه'), 'UNSUPPORTED', t('قالب ZIP64 در عملیات این نسخه فعال نیست.'));
        try {
            $archiveLimits = MediaArchive::limits();
            $add('media_zip_limits', t('سقف‌های پذیرش ZIP'), 'PASS',
                $archiveLimits['members'] . t(' عضو / ') . $archiveLimits['entry_bytes'] . t(' B هر عضو / ') . $archiveLimits['total_bytes'] . t(' B مجموع'));
        } catch (JobError $failure) {
            $add('media_zip_limits', t('سقف‌های پذیرش ZIP'), 'UNSUPPORTED', t($failure->getMessage()));
        }
        $add('media_inspection', t('مشخصات و پیش‌نمایش رسانه'), class_exists(finfo::class) ? 'PASS' : 'WARNING',
            t('نوع پیش‌نمایش با Fileinfo سنجیده می‌شود. کدک، وضوح و مدت از فرادادهٔ نامعلوم حدس زده نمی‌شوند.'));
        $add('upload_tmp', t('فضای موقت multipart در PHP'), @is_writable($uploadTemp) ? 'PASS' : 'WARNING',
            t('آزمون قابلیت نوشتن بدون نمایش مسیر. آپلود HostFileForge بدنهٔ خام PUT دارد.'));
        $executionLimit = (int)ini_get('max_execution_time');
        $boundedSeconds = is_int(FILMBAZ['slice_seconds'] ?? null) ? FILMBAZ['slice_seconds'] : null;
        $continuousSeconds = is_int(FILMBAZ['continuous_seconds'] ?? null) ? FILMBAZ['continuous_seconds'] : null;
        $overLimit = $executionLimit > 0 && max($boundedSeconds ?? 0, $continuousSeconds ?? 0) >= $executionLimit;
        $add('budget', t('بودجه زمانی برنامه'), $overLimit ? 'WARNING' : 'PASS',
            'Step ' . ($boundedSeconds ?? '?') . ' s / Continuous ' . ($continuousSeconds ?? '?')
                . ' s / CLI ' . (int)FILMBAZ['worker_budget_seconds'] . ' s',
            t('بودجه را با PHP، پراکسی و محدودیت میزبان تطبیق دهید و انتقال پیوسته را جداگانه آزمایش کنید.'));
        $add('host_limits', t('سقف مؤثر درخواست، LVE، I/O و سهمیه کاربر'), 'UNKNOWN',
            t('مقادیر وب‌سرور و سهمیه کاربر از تنظیمات PHP یا فضای آزاد Volume به دست نمی‌آیند.'),
            t('مقادیر PHP-FPM یا LSAPI، CloudLinux و Reverse Proxy را از میزبان بگیرید.'));
        $runtimeLimits = array_fill_keys([
            'web_wall_clock', 'litespeed', 'lsapi', 'fpm', 'reverse_proxy', 'cloudlinux_lve', 'cpu_quota',
            'physical_memory_quota', 'io_quota', 'entry_processes', 'disk_quota', 'concurrent_worker_capacity',
        ], 'UNKNOWN');
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        $load = is_array($load) && count($load) === 3 ? $load : null;
        $add('system_load', t('بار سیستم در ۱، ۵ و ۱۵ دقیقه'), $load !== null ? 'PASS' : 'UNKNOWN',
            $load === null ? t('در این محیط اندازه‌گیری نشد.') : implode(' / ', $load),
            t('این مقادیر بار قابل مشاهدهٔ سیستم را نشان می‌دهند. سهمیه حساب را از میزبان بگیرید.'));
        $cpuMs = OptimizerMonitor::cpuMs();
        $add('process_cpu_time', t('زمان CPU پردازه PHP'), $cpuMs !== null ? 'PASS' : 'UNKNOWN',
            $cpuMs === null ? t('در این محیط اندازه‌گیری نشد.') : round($cpuMs, 2) . ' ms',
            t('زمان تجمعی پردازه است و ممکن است شامل درخواست‌های قبلی همان پردازه باشد.'));

        $web = PHP_SAPI !== 'cli';
        $add('https', t('HTTPS پنل'), !$web ? 'NOT TESTED' : (is_https() ? 'PASS' : 'FAIL'),
            !$web ? t('در SAPI خط فرمان درخواست وب وجود ندارد.') : (is_https() ? t('درخواست امن توسط PHP تشخیص داده شد.') : t('درخواست امن تشخیص داده نشد.')),
            t('مسیر عمومی پنل و تنظیمات TLS termination را با مرورگر بررسی کنید.'));
        $cookie = $web ? session_get_cookie_params() : [];
        $secureSession = ($cookie['secure'] ?? false)
            && ($cookie['httponly'] ?? false)
            && ($cookie['samesite'] ?? '') === 'Lax'
            && (int)ini_get('session.use_strict_mode') === 1
            && (int)ini_get('session.use_only_cookies') === 1;
        $add('session', t('کوکی و تنظیمات نشست'), !$web ? 'NOT TESTED' : ($secureSession ? 'PASS' : 'WARNING'),
            !$web ? t('در SAPI وب با ورود مجدد بررسی شود.')
                : ($secureSession ? t('Secure، HttpOnly، SameSite و strict فعال‌اند.') : t('همه گزینه‌های امنیتی نشست در این درخواست تأیید نشدند.')));
        $add('session_expiry', t('زمان بی‌فعالیتی نشست'), 'PASS', (string)FILMBAZ['session_idle_seconds'] . ' s',
            t('Polling و Step خودکار زمان فعالیت کاربر را تمدید نمی‌کنند.'));
        if ($scheduler === null) {
            $scheduler = [];
            try {
                $scheduler = OptimizerMonitor::schedulerSummary(OptimizerStore::root(['metrics']));
            } catch (Throwable) {
                // Hosting diagnostics must remain available when optimizer storage is unsupported.
            }
        }
        $cliVersion = $web ? ($scheduler['version'] ?? null) : PHP_VERSION;
        $add('cli', 'PHP CLI', $cliVersion === null ? 'UNKNOWN' : 'PASS',
            $cliVersion === null ? t('اجرای CLI هنوز در پایش مشاهده نشده است.') : $cliVersion,
            t('نسخه و تنظیمات PHP CLI را از Cron یا Terminal حساب آزمایش کنید.'));
        $observed = $scheduler['scheduled_starts'] ?? 0;
        $add('cron', t('زمان‌بند Cron'), $observed > 0 ? 'OBSERVED' : 'UNKNOWN',
            $observed > 0 ? $observed . t(' اجرای علامت‌گذاری‌شده در داده‌های پایش موجود است.')
                : t('اجرای علامت‌گذاری‌شده در داده‌های پایش موجود نیست.'),
            t('در فرمان Cron از --scheduled استفاده کنید. وضعیت و زمان‌بندی را در cPanel بررسی کنید.'));
        $workerBudget = (int)FILMBAZ['worker_budget_seconds'];
        $add('cli_continuous_budget', t('بودجه مؤثر انتقال پیوسته در CLI'),
            $continuousSeconds !== null && $workerBudget < $continuousSeconds ? 'WARNING' : 'PASS',
            (string)min($workerBudget, max($boundedSeconds ?? 0, $continuousSeconds ?? 0)) . t(' s از ابتدای اجرای Worker'),
            t('برای انتقال بدون Range، بودجه Cron و مهلت پیوسته را با زمان کل دریافت و محدودیت میزبان هماهنگ کنید.'));
        try {
            build_file_url('', 'health-probe.mkv');
            $add('public_download_url', t('مسیر عمومی دانلود'), 'UNKNOWN', t('قالب مسیر نسبی معتبر است. URL در گزارش درج نمی‌شود.'),
                t('فایل آزمایشی مجاز را از مرورگر بیرون از نشست باز کنید تا مسیر وب‌سرور و قواعد دسترسی تأیید شوند.'));
        } catch (JobError $failure) {
            $add('public_download_url', t('مسیر عمومی دانلود'), 'FAIL', t('مسیر عمومی تنظیم‌شده قالب معتبر ندارد.'));
        }

        $roots = ['state' => FILMBAZ['state_dir'], 'download' => FILMBAZ['download_dir'], 'legacy' => FILMBAZ['legacy_meta_dir']];
        foreach ($roots as $role => $path) {
            $scope = match ($role) { 'state' => t('وضعیت'), 'legacy' => t('متادیتای قدیمی'), default => t('دانلود') };
            $initialized = null;
            try {
                $initialized = StorageInitializer::ensureRole($role);
                $add($role . '_initialization', t('آماده‌سازی خودکار / ') . $scope,
                    $initialized === null ? 'NOT TESTED' : 'PASS',
                    $initialized === null ? t('مسیر اختیاری تنظیم نشده است.') : t('پوشهٔ تنظیم‌شده آماده است.'));
            } catch (JobError $error) {
                $add($role . '_initialization', t('آماده‌سازی خودکار / ') . $scope, 'FAIL',
                    '[' . $error->reason . '] ' . t($error->getMessage()));
            }
            if ($role === 'legacy' && ($path === null || $path === '')) {
                continue;
            }
            $root = is_string($path) && !@is_link($path) ? @realpath($path) : false;
            $usable = $root !== false && @is_dir($root) && @is_writable($root) && @is_readable($root);
            $mode = $usable && PHP_OS_FAMILY !== 'Windows' ? @fileperms($root) : false;
            $modeText = $mode === false ? '' : ' / mode ' . sprintf('%04o', $mode & 0777);
            $broadPrivateMode = $role !== 'download' && $mode !== false && ($mode & 0077) !== 0;
            $add($role . '_dir', t('دسترسی پوشه ') . $scope, !$usable ? 'FAIL' : ($broadPrivateMode ? 'WARNING' : 'PASS'),
                $usable ? t('خواندن و نوشتن برای SAPI فعلی ممکن است.') . $modeText
                    : t('پوشه موجود، مستقیم و قابل نوشتن تأیید نشد.'),
                t('مسیر و مجوز سرویس وب و Worker را بدون عمومی‌کردن پوشه وضعیت بررسی کنید.'));
            $free = $usable && function_exists('disk_free_space') ? @disk_free_space($root) : false;
            $add($role . '_free', t('فضای آزاد Volume ') . $scope, is_float($free) ? 'PASS' : 'UNKNOWN',
                is_float($free) ? (string)floor($free / 1048576) . ' MiB' : t('فضای آزاد خوانده نشد.'),
                t('این مقدار سهمیه واقعی حساب را نشان نمی‌دهد.'));
            if ($role === 'legacy') {
                $legacyPolicy = $root !== false && $this->matchesPolicy($root . '/.htaccess', StorageInitializer::PRIVATE_POLICY);
                $add('legacy_policy_file', t('سیاست پوشه متادیتای قدیمی'), $legacyPolicy ? 'PASS' : 'WARNING',
                    $legacyPolicy ? t('سیاست محلی منع دسترسی موجود است.') : t('سیاست محلی منع دسترسی تأیید نشد.'));
            } elseif ($active && $usable && $initialized !== null) {
                foreach ($this->probeFilesystem($root, $timedIo, $role === 'state') as $probe) {
                    $add($role . '_' . $probe['id'], $probe['label'] . ' / ' . $scope, $probe['status'], $probe['detail']);
                }
            } else {
                $add($role . '_probe', t('عملیات آزمایشی فایل / ') . $scope, 'NOT TESTED',
                    $active ? t('پوشه قابل استفاده برای آزمون نبود.') : t('آزمون فعال به درخواست صریح نیاز دارد.'));
            }
        }
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $state = is_string($roots['state']) ? @realpath($roots['state']) : false;
        $doc = is_string($docRoot) && $docRoot !== '' ? @realpath($docRoot) : false;
        $downloads = is_string($roots['download']) ? @realpath($roots['download']) : false;
        $exposedTree = $state !== false && (($doc !== false && $this->contains($doc, $state))
            || ($downloads !== false && $this->contains($downloads, $state)));
        $add('private_layout', t('مکان فیزیکی وضعیت و لاگ'), $exposedTree ? 'WARNING' : ($state !== false && $doc !== false ? 'PASS' : 'UNKNOWN'),
            $exposedTree ? t('پوشه خصوصی در شاخه‌ای است که به‌طور معمول می‌تواند از وب ارائه شود.')
                : ($state !== false && $doc !== false ? t('پوشه وضعیت بیرون DocumentRoot گزارش‌شده است.') : t('چیدمان فیزیکی کامل قابل تشخیص نیست.')),
            t('Alias و قواعد واقعی منع مشاهده وضعیت و لاگ را با درخواست HTTP کنترل‌شده بررسی کنید.'));
        $privateMarker = $state !== false && $this->matchesPolicy($state . '/.htaccess', StorageInitializer::PRIVATE_POLICY);
        $privateParent = $state !== false && is_dir(dirname($state));
        $add('private_parent', t('پوشهٔ والد وضعیت خصوصی'), $privateParent ? 'PASS' : 'UNKNOWN',
            $privateParent ? t('پوشهٔ والد در دسترس است.') : t('وجود پوشهٔ والد خصوصی تأیید نشد.'));
        $add('private_policy_file', t('فایل سیاست پوشه وضعیت و لاگ'), $privateMarker ? 'PASS' : 'WARNING',
            $privateMarker ? t('متن سیاست محلی مورد انتظار موجود است.') : t('فایل استاندارد سیاست محلی تأیید نشد.'),
            t('پوشهٔ خصوصی و قواعد واقعی وب‌سرور را جداگانه بررسی کنید.'));
        $external = (bool)FILMBAZ['download_rules_external'];
        $downloadTemplate = @file_get_contents(dirname(__DIR__) . '/ops/download.htaccess', false, null, 0, 16384);
        $downloadMarker = $downloads !== false && is_string($downloadTemplate)
            && $this->matchesPolicy($downloads . '/.htaccess', $downloadTemplate);
        $downloadPolicy = $downloads !== false && !is_link($downloads . '/.htaccess') && is_file($downloads . '/.htaccess')
            ? @file_get_contents($downloads . '/.htaccess', false, null, 0, 16384) : false;
        $previousDownloadMarker = is_string($downloadPolicy) && StorageInitializer::legacyDownloadPolicyMatches($downloadPolicy);
        $add('download_policy_file', t('فایل سیاست پوشه دانلود'), $external ? 'UNKNOWN' : ($downloadMarker ? 'PASS' : 'WARNING'),
            $external ? t('اعمال قواعد به پیکربندی خارجی سپرده شده است.')
                : ($downloadMarker ? t('متن فایل با الگوی برنامه یکسان است.')
                    : ($previousDownloadMarker ? t('الگوی نسخهٔ قبل حفظ شده است. سیاست تازه و پاسخ HTTP را در Staging بررسی کنید.')
                        : t('فایل استاندارد سیاست دانلود تأیید نشد.'))),
            t('وجود فایل تنظیمات به‌تنهایی اعمال سیاست HTTP را ثابت نمی‌کند.'));
        $add('http_access', t('منع دسترسی HTTP وضعیت، لاگ و جلوگیری از اجرای اسکریپت در دانلود'), 'UNKNOWN',
            t('این ابزار به مقصد وب درخواست نمی‌زند و اعمال واقعی قواعد وب‌سرور را گزارش نمی‌کند.'),
            t('در Staging، فایل آزمایشی مجاز و فایل‌های نشانگر غیرمحرمانه را طبق راهنما بررسی کنید.'));
        $add('large_files', t('ظرفیت واقعی فایل حجیم'), 'UNKNOWN',
            t('ابزار فایل حجیم ایجاد نمی‌کند. آزمون فعال فقط Seek بدون نوشتن در Offset بالا را بررسی می‌کند.'),
            t('برای Offset بزرگ از فایل تنک استفاده کنید. انتقال کامل چندگیگابایتی نیاز به تأیید جداگانه دارد.'));
        $extensions = get_loaded_extensions();
        sort($extensions, SORT_STRING);
        unset($scheduler['samples']);
        return [
            'generated_at' => gmdate(DATE_ATOM), 'active_probe' => $active, 'timed_io' => $timedIo, 'checks' => $rows,
            'acceptance_budget' => ['network_bytes' => 0, 'timed_io_bytes_per_root' => $timedIo ? 1048576 : 0,
                'zip_member_bytes' => 32, 'io_chunks_per_root' => $timedIo ? 4 : 0,
                'wall_clock' => 'bounded work; filesystem calls are subject to the PHP and hosting limits'],
            'environment' => [
                'php' => PHP_VERSION, 'architecture' => 8 * PHP_INT_SIZE, 'sapi' => PHP_SAPI, 'os_family' => PHP_OS_FAMILY,
                'curl' => $curlVersion, 'tls_available' => $tls, 'cli_version' => $cliVersion, 'extensions' => $extensions,
                'max_execution_seconds' => $executionLimit, 'memory_limit' => (string)ini_get('memory_limit'),
                'open_basedir_enabled' => (bool)ini_get('open_basedir'), 'disabled_functions' => array_slice($disabled, 0, 100),
                'system_load_average' => $load, 'process_cpu_ms' => $cpuMs, 'limits' => $runtimeLimits,
                'worker' => $scheduler,
            ],
        ];
    }

    private function matchesPolicy(string $path, string $expected): bool
    {
        $actual = !@is_link($path) && @is_file($path) ? @file_get_contents($path, false, null, 0, 16384) : false;
        return is_string($actual) && StorageInitializer::policyMatches($actual, $expected);
    }

    private function contains(string $parent, string $child): bool
    {
        $parent = rtrim(str_replace('\\', '/', $parent), '/');
        $child = rtrim(str_replace('\\', '/', $child), '/');
        if (PHP_OS_FAMILY === 'Windows') {
            $parent = strtolower($parent);
            $child = strtolower($child);
        }
        return $child === $parent || str_starts_with($child, $parent . '/');
    }

    private function probeFilesystem(string $root, bool $timedIo, bool $private): array
    {
        $rows = [];
        $add = static function (string $id, string $label, string $status, string $detail) use (&$rows): void {
            $rows[] = compact('id', 'label', 'status', 'detail');
        };
        $scope = $root . '/.filmbaz-check-' . bin2hex(random_bytes(12));
        if (!@mkdir($scope, 0700)) {
            $add('probe', t('محل ایزوله'), 'FAIL', t('پوشه منحصربه‌فرد آزمون ایجاد نشد.'));
            return $rows;
        }
        $from = $scope . '/sample.part';
        $to = $scope . '/replacement.part';
        $linked = $scope . '/linked.part';
        $timingPath = $scope . '/timed.part';
        $directoryFrom = $scope . '/dir-from';
        $directoryTo = $scope . '/dir-to';
        $probeZip = $scope . '/probe.zip.part';
        $payload = "HostFileForge probe\n";
        $stream = $secondary = false;
        try {
            $stream = @fopen($from, 'x+b');
            if ($stream === false || @fwrite($stream, $payload) !== strlen($payload) || !@fflush($stream)) {
                $add('write', t('نوشتن و fflush'), 'FAIL', t('نوشتن فایل کوچک آزمایشی موفق نبود.'));
            } else {
                $add('write', t('نوشتن و fflush'), 'PASS', t('نوشتن و Flush فایل کوچک انجام شد.'));
                $synced = function_exists('fsync') && @fsync($stream);
                $add('fsync', t('fsync فایل'), $synced ? 'PASS' : 'FAIL',
                    $synced ? t('همگام‌سازی فایل آزمایشی انجام شد.') : t('همگام‌سازی فایل تأیید نشد.'));
                $locked = function_exists('flock') && @flock($stream, LOCK_EX | LOCK_NB);
                $blocked = false;
                if ($locked) {
                    $secondary = @fopen($from, 'r+b');
                    if ($secondary !== false) {
                        $blocked = !@flock($secondary, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock === 1;
                        fclose($secondary);
                        $secondary = false;
                    }
                    @flock($stream, LOCK_UN);
                }
                $add('flock', t('flock محلی'), !$locked ? 'FAIL' : ($blocked ? 'PASS' : 'WARNING'),
                    $blocked ? t('قفل روی همان فایل از Handle دوم جلوگیری کرد.') : t('جلوگیری از گرفتن قفل دوم تأیید نشد.'));
                $seek = false;
                if (PHP_INT_SIZE >= 8) {
                    $high = 4 * 1024 ** 3 + 1;
                    $seek = @fseek($stream, $high, SEEK_SET) === 0 && @ftell($stream) === $high;
                }
                $add('seek64', t('Seek بالای ۴ GiB'), $seek ? 'PASS' : 'FAIL',
                    $seek ? t('Offset بزرگ بدون نوشتن فایل حجیم تأیید شد.') : t('Seek روی Offset بزرگ تأیید نشد.'));
                fclose($stream);
                $stream = false;
                $link = function_exists('link') && @link($from, $linked) && @file_get_contents($linked) === $payload;
                $noOverwrite = $link && !@link($from, $linked);
                $add('link', t('Hard Link بدون بازنویسی'), $noOverwrite ? 'PASS' : 'WARNING',
                    $noOverwrite ? t('ایجاد لینک جدید موفق شد و تلاش روی نام موجود رد شد.') : t('قابلیت Hard Link بدون بازنویسی تأیید نشد.'));
                $oldPayload = "Old probe\n";
                $prepared = @file_put_contents($to, $oldPayload) === strlen($oldPayload);
                $rename = $prepared && function_exists('rename') && @rename($from, $to)
                    && @file_get_contents($to) === $payload && !file_exists($from);
                $add('rename', t('Rename هم‌پوشه با جایگزینی'), $rename ? 'PASS' : 'WARNING',
                    $rename ? t('تغییر نام و مشاهده محتوای تازه در همان پوشه موفق بود.') : t('جایگزینی با تغییر نام تأیید نشد.'));
                $add('finalization', t('قابلیت انتشار اتمیک'), $noOverwrite ? 'PASS' : 'WARNING',
                    $noOverwrite ? t('آزمون Hard Link محلی موفق بود.') : t('مسیر Hard Link تأیید نشد.'));
            }
            $directories = $this->probeDirectories($directoryFrom, $directoryTo);
            $add('directory_publication', t('انتشار پوشه بدون جایگزینی'), $directories,
                $directories === 'SUPPORTED' ? t('مقصد موجود حفظ شد و انتقال به نام تازه موفق بود.')
                    : t('انتشار اتمیک بدون بازنویسی در این Volume و SAPI تأیید نشد.'));
            if ($private) {
                $zip = $this->probeZip($probeZip, $payload);
                $add('zip_round_trip', t('آزمون کوچک libzip'), $zip,
                    $zip === 'SUPPORTED' ? t('ساخت، باز کردن و تطبیق عضو آزمایشی موفق بود.')
                        : t('چرخهٔ محلی ZIP تأیید نشد.'));
            }
            if ($timedIo) {
                $timings = $this->measureWrites($timingPath);
                $add('io_timing', t('زمان نوشتن و fsync'), $timings !== null ? 'PASS' : 'FAIL',
                    $timings ?? t('اجرای چهار نمونهٔ ۲۵۶ KiB کامل نشد.'));
            }
        } finally {
            if (is_resource($secondary)) fclose($secondary);
            if (is_resource($stream)) fclose($stream);
            $clean = false;
            $resolvedScope = @realpath($scope);
            if (!is_link($scope) && $resolvedScope !== false
                && $this->contains($scope, $resolvedScope) && $this->contains($resolvedScope, $scope)) {
                foreach ([$from, $to, $linked, $timingPath, $probeZip] as $entry) {
                    if (is_link($entry) || is_file($entry)) @unlink($entry);
                }
                foreach ([$directoryFrom, $directoryTo] as $entry) {
                    if (!is_link($entry) && is_dir($entry)) @rmdir($entry);
                }
                $clean = @rmdir($scope);
            }
            if (!$clean) $add('cleanup', t('پاک‌سازی محل آزمون'), 'WARNING', t('پاک‌سازی پوشه منحصربه‌فرد آزمون تأیید نشد.'));
        }
        return $rows;
    }

    private function probeDirectories(string $source, string $destination): string
    {
        require_once dirname(__DIR__) . '/downloadFileManager/lib/Operations.php';
        $ops = new FileManagerOperations(new ProgressManager());
        try {
            $ops->requireDirectoryPublication();
        } catch (JobError $failure) {
            return 'UNSUPPORTED';
        }
        if (!@mkdir($source, 0700) || !@mkdir($destination, 0700)) {
            return 'UNKNOWN';
        }
        $current = FileManagerState::stat($destination);
        $moved = FileManagerState::stat($source);
        if ($current === null || $moved === null) {
            return 'UNKNOWN';
        }
        if ($ops->publishDirectory($source, $destination)
            || !FileManagerState::matches(FileManagerState::stat($destination), FileManagerState::identity($current))) {
            return 'UNSUPPORTED';
        }
        if (!@rmdir($destination) || !$ops->publishDirectory($source, $destination)) {
            return 'UNKNOWN';
        }
        return FileManagerState::matches(FileManagerState::stat($destination), FileManagerState::identity($moved))
            ? 'SUPPORTED' : 'UNKNOWN';
    }

    private function probeZip(string $path, string $payload): string
    {
        if (!MediaArchive::supported()) {
            return 'UNSUPPORTED';
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            return 'UNKNOWN';
        }
        $added = $zip->addFromString('sample.txt', $payload);
        if (!@$zip->close() || !$added || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            return 'UNKNOWN';
        }
        try {
            return $zip->numFiles === 1 && $zip->getFromIndex(0, 32) === $payload ? 'SUPPORTED' : 'UNKNOWN';
        } finally {
            $zip->close();
        }
    }

    private function measureWrites(string $path): ?string
    {
        $file = function_exists('fsync') ? @fopen($path, 'xb') : false;
        if ($file === false) {
            return null;
        }
        $write = $sync = [];
        try {
            for ($sample = 0; $sample < 4; $sample++) {
                $block = random_bytes(256 * 1024);
                $started = hrtime(true);
                if (@fwrite($file, $block) !== strlen($block) || !@fflush($file)) {
                    return null;
                }
                $flushed = hrtime(true);
                if (!@fsync($file)) {
                    return null;
                }
                $write[] = ($flushed - $started) / 1e6;
                $sync[] = (hrtime(true) - $flushed) / 1e6;
            }
        } finally {
            fclose($file);
        }
        sort($write);
        sort($sync);
        return sprintf(t('۴ × ۲۵۶ KiB / Median write + fflush %.2f ms / Median fsync %.2f ms / fsync max %.2f ms'),
            ($write[1] + $write[2]) / 2, ($sync[1] + $sync[2]) / 2, $sync[3]);
    }
}
