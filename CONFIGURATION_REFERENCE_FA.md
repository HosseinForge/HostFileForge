# مرجع تنظیمات HostFileForge

نسخهٔ ۰٫۹ فایل ENV خصوصی را نیز پشتیبانی می‌کند. متغیر محیط پردازه و فایل ENV برای کلیدهای نگاشت‌شده بر فایل PHP قدیمی مقدم‌اند. [راهنمای تنظیمات جدید](docs/fa/configuration.md)

پیکربندی خصوصی یک آرایهٔ PHP است. HOSTFILEFORGE_CONFIG مسیر صریح تنظیمات را مشخص می‌کند. در صورت نبود مقدار صریح، config.local.php در کنار config.php خوانده می‌شود. config.php پیش‌فرض‌ها، پروفایل و تنظیم محلی را به همین ترتیب اعمال می‌کند. Optimizer فقط کلیدهای عملکردی Allowlist‌شده را تغییر می‌دهد. مقدار محلی صریح در حالت معمول اولویت دارد. CLI و وب باید همان فایل خصوصی را بخوانند. آرگومان budget پردازهٔ Worker بر worker_budget_seconds همان اجرا اولویت دارد.

تغییر فایل تنظیمات پس از شروع درخواست یا اجرای Worker به همان پردازه اعمال نمی‌شود. به‌جز موارد خاص، درخواست یا اجرای بعدی مقدار جدید را می‌خواند. قبل از جابه‌جایی مسیرها یا تغییر هویت مدیریت، کارهای فعال را در Checkpoint مکث و از داده‌ها پشتیبان تهیه کنید.

## مسیرها، امنیت و سیاست انتشار

| کلید یا متغیر | نوع و پیش‌فرض | دامنه و اثر |
|---|---|---|
| HOSTFILEFORGE_CONFIG | مسیر خصوصی اختیاری | فایل آرایهٔ PHP برای Web و CLI. |
| username / HOSTFILEFORGE_USERNAME | رشته، admin | نام حساب مدیر و شناسهٔ مالک نشست آپلود به آن وابسته‌اند. |
| password_hash / HOSTFILEFORGE_PASSWORD_HASH | هش PHP، خالی تا تنظیم مدیر | ورود، HMAC وضعیت Resume و تأییدهای مرتبط. تغییر هش ممکن است هش وضعیت ذخیره‌شده را نیازمند شروع مجدد Verify کند. |
| download_dir | مسیر، dl کنار پروژه | دادهٔ دانلود و نام‌های عمومی. تغییر مسیر باید با انتقال کنترل‌شدهٔ فایل‌ها و Claimها انجام شود. |
| download_url | مسیر عمومی نسبی، /dl | برای لینک‌های خروجی استفاده می‌شود. دامنهٔ دلخواه از Host Header ساخته نمی‌شود. |
| state_dir | مسیر، .filmbaz-state کنار پروژه | متادیتا، صف، ژورنال و وضعیت خصوصی. خارج DocumentRoot و Alias عمومی قرار گیرد. |
| legacy_meta_dir | مسیر، meta کنار پروژه یا null | دسترسی به متادیتای قدیمی. null آن را غیرفعال می‌کند. |
| download_rules_external | بولی، false | در حالت true سیاست HTTP بر عهدهٔ پیکربندی میزبان است. این مقدار مجوز انتشار پسوندهای محافظت‌شده را تغییر نمی‌دهد. |
| require_https | بولی، true | اجبار HTTPS برای Web. روی میزبان مقصد و Proxy تنظیم HTTPS واقعی را تأیید کنید. |
| session_idle_seconds | عدد صحیح، ۱۴۴۰۰ ثانیه | انقضای بی‌کاری نشست مدیر. |
| source_ports | فهرست پورت، ۸۰ و ۴۴۳ | دامنهٔ مجاز ارتباط Downloader. |
| private_origins | فهرست Origin دقیق، خالی | استثنای صریح برای IP literal و پورت مشخص. تنظیم آزمایش Loopback را به تولید منتقل نکنید. |
| extensions | فهرست پسوند، فهرست موجود در config.php | نوع رسانه و آرشیو مجاز. نام محافظت‌شده با افزودن پسوند به فهرست مجاز نمی‌شود. |

## دانلود، Retry و Worker

| کلید | پیش‌فرض Balanced یا مقدار پایه | واحد و دامنهٔ تغییرپذیر Optimizer |
|---|---|---|
| profile | balanced | shared، low-resource، balanced، high-speed |
| max_bytes | ۶۴ GiB | بایت، سقف نتیجهٔ Downloader |
| reserve_bytes | ۳۲ MiB | بایت ذخیرهٔ فضای Volume |
| max_jobs | ۵۰۰ | تعداد Jobهای Downloader |
| max_retries | ۵ | ۰ تا ۱۵ |
| retry_base_seconds | ۲ | ۰ تا ۳۰۰ ثانیه |
| retry_max_seconds | ۱۲۰ | ۰ تا ۸۶۴۰۰ ثانیه |
| retry_after_max_seconds | ۸۶۴۰۰ | ۱ تا ۶۰۴۸۰۰ ثانیه |
| slice_seconds | ۲۰ | ۱ تا ۶۰۰ ثانیه |
| continuous_seconds | ۳۰۰ | ۱ تا ۳۶۰۰ ثانیه |
| chunk_bytes | ۶۴ MiB | ۱ تا ۵۱۲ MiB |
| checkpoint_bytes | ۸ MiB | ۲۵۶ KiB تا ۱۶ MiB |
| checkpoint_seconds | ۲ | ۱ تا ۶۰ ثانیه |
| stall_seconds | ۱۰ | ۱ تا ۶۰۰ ثانیه |
| connect_seconds | ۶ | ۱ تا ۶۰ ثانیه |
| max_workers | ۲ | ۱ تا ۴ در Allowlist Optimizer. ظرفیت واقعی به میزبان وابسته است. |
| worker_budget_seconds | ۴۵ | ۱ تا ۳۶۰۰ ثانیه در Optimizer. پارامتر budget برای همان اجرای CLI حداکثر ۸۶۴۰۰ ثانیه است. |

تنظیم بازه و Retry در اجرای بعدی اثر دارد و بایت ثبت‌شدهٔ یک Checkpoint را دوباره تعبیر نمی‌کند. سقف‌های کوچک‌تر ممکن است Job فعال را متوقف کنند. آرگومان steps بین ۱ تا ۱۰۰ است و scheduled اجرای به‌روزشونده در Cron را علامت می‌زند. حالت‌های uid، operation و file-operations-only برای بررسی هدفمند‌اند.

## آپلود، کپی و ZIP

| کلید | پیش‌فرض و دامنه | اثر |
|---|---|---|
| upload_max_file_bytes | پیش‌فرض ۶۴ GiB، ۱ بایت تا ۱ TiB | سقف نشست جدید |
| upload_max_chunk_bytes | ۸ MiB، ۶۴ KiB تا ۱۶ MiB | پذیرش قطعهٔ PUT |
| upload_max_active_sessions | ۱۲، ۱ تا ۳۲ | نشست فعال |
| upload_max_pending_bytes | ۹۶ GiB، ۱ بایت تا ۱ TiB | پذیرش بایت‌های منتظر |
| upload_buffer_bytes | ۲۵۶ KiB، ۱۶ KiB تا ۱ MiB | بافر خواندن |
| upload_interrupted_retention_seconds | صفر، تا ۹۰ روز | سیاست نگهداری اختیاری، صفر غیرفعال |
| upload_staging_dir | اختیاری | Stage خصوصی روی Volume مقصد |
| file_copy_buffer_bytes | ۲۵۶ KiB، ۴ KiB تا ۱ MiB | بافر Copy |
| file_copy_checkpoint_bytes | ۶۴ MiB، ۱ تا ۶۴ MiB | سقف گام بایت |
| file_copy_checkpoint_seconds | ۴، ۱ تا ۳۰ ثانیه | سقف زمان گام تابع بودجه Worker |
| file_operation_staging_dir | اختیاری | Stage خصوصی عملیات و ZIP روی Volume مقصد |
| archive_max_members | ۴۰۰، ۱ تا ۸۰۰ | سقف فهرست ZIP |
| archive_max_entry_bytes | ۶۴ MiB، ۱ بایت تا ۱۲۸ MiB | سقف یک عضو ZIP |
| archive_max_total_bytes | ۱۹۲ MiB، ۱ بایت تا ۵۱۲ MiB | سقف مجموع ZIP. این مقدار تکمیل ظرف بودجه را تضمین نمی‌کند. |

سقف‌های ZIP برای بررسی ورودی و ظرفیت Stage هستند. نسبت ۱۰۰، عمق ۱۲ مؤلفه، CRC، محدودیت عضو فعال و قواعد بدون بازنویسی اعمال می‌شوند. کاهش سقف‌ها را پس از اتمام کارهای فعال انجام دهید.

## Optimizer و شواهد

| کلید | پیش‌فرض | اثر |
|---|---|---|
| optimizer_monitor | true | پایش اجرا و انتقال |
| optimizer_runtime_enabled | true | خواندن تنظیمات مؤثر Optimizer و تاریخچه |
| optimizer_override_manual | false | قابلیت اولویت Runtime روی مقدار دستی. اثر روی کلیدهای عملکردی محدود است. |
| optimizer_document_root | رشتهٔ خالی | مرز صریح بررسی فضای خصوصی |
| optimizer_cron_interval_seconds | null | دادهٔ اعلام‌شدهٔ فاصلهٔ Cron در تحلیل |
| optimizer_max_workers | null | سقف اعلام‌شدهٔ آزمایشی برای تحلیل |
| optimizer_max_replay_bytes | null | سقف اعلام‌شدهٔ بازپردازش بر اساس سیاست مدیر |

کلیدهای optimizer_explicit_keys، optimizer_revision و optimizer_runtime_status در زمان اجرا تولید می‌شوند. سقف Advanced در Benchmark برابر ۴۵ ثانیه است و مدت در پذیرش کاربر محدود می‌ماند. [کلیدهای نمونه](config.example.php) · [پروفایل‌ها](config.profiles.php) · [راهنمای استقرار](PRODUCTION_DEPLOYMENT_GUIDE_FA.md)
