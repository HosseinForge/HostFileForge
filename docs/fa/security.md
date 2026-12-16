# امنیت

هش رمز، فایل ENV، State، لاگ و کارها را بیرون تمام مسیرهای عمومی نگه دارید. HTTPS و تشخیص TLS در PHP را بررسی کنید. ورود از password_verify، محدودیت تلاش، CSRF، نشست strict و بازتولید شناسهٔ نشست استفاده می‌کند. تغییر هش نشست‌های قبلی را نامعتبر می‌کند. مالک آپلود از نام کاربری مشتق می‌شود و چرخش رمز با نام کاربری ثابت آن را عوض نمی‌کند. تغییر نام کاربری نیاز به بررسی مالکیت دارد.

در Apache یا LiteSpeed، `.htaccess` نصب را نگه دارید و اجرای واقعی قواعد را با نشانگر مصنوعی بسنجید. پاسخ خصوصی باید 403 یا 404 باشد و مسیر دانلود عمومی نباید فایل را اجرا کند. سرور داخلی PHP برای کنترل HTTP تولید طراحی نشده است. [مجوز دسترسی Apache](https://httpd.apache.org/docs/2.4/mod/mod_authz_core.html#require)

در Nginx، قواعد منع را در بلوک server و پیش از قواعد عمومی درج کنید. نمونه برای نصب در ریشهٔ وب است. برای نصب زیرشاخه پیشوند مسیر را به قاعدهٔ پوشه‌ها اضافه کنید.

```nginx
location ~ (^|/)\. { deny all; }
location ~* ^/(lib|locales|tools|docs|tests|ops|templates|logs|meta|progress|locks|downloadFileManager/lib)(/|$) { deny all; }
location ~* (^|/)(config[^/]*\.php(\.[^/]*)?|bootstrap\.php|worker\.php)$ { deny all; }
location ~* (^|/)[^/]+\.env(\.[^/]*)?$ { deny all; }
location ~* ^/assets/site-branding/[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_-]*)*\.(png|jpe?g|webp|gif|ico)$ { try_files $uri =404; }
location /assets/site-branding/ { return 404; }
```

مسیر دانلود را فقط برای فایل ایستا، بدون فهرست پوشه یا اجرای اسکریپت تنظیم کنید. فایل ناقص، پنهان یا اجرایی را مسدود کنید و Aliasها و اولویت قواعد را بررسی کنید. [ماژول دسترسی Nginx](https://nginx.org/en/docs/http/ngx_http_access_module.html#deny)

ابزار آماده‌سازی در صورت پشتیبانی از Argon2id استفاده می‌کند. برای الگوریتم پیش‌فرض جایگزین، سقف ورودی ابزار ۷۲ بایت است. [مستندات PHP](https://www.php.net/manual/en/function.password-hash.php)
