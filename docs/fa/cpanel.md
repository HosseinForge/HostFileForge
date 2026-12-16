# cPanel و هاست اشتراکی

نسخهٔ PHP پنل و مسیر PHP خط فرمان همان حساب را بررسی کنید. فضای خصوصی و تنظیمات را بیرون مسیرها و Aliasهای عمومی قرار دهید. متغیر مسیر تنظیمات را در هر دو PHP تنظیم کنید. اگر میزبان امکان تنظیم ENV برای Web ندارد، از فایل خصوصی PHP مورداعتماد با اولویت مستند استفاده کنید.

ابتدا Worker را از Terminal با مسیرهای واقعی نصب خود آزمایش کنید.

```sh
HOSTFILEFORGE_ENV_FILE=/srv/private/hostfileforge.env /opt/php/bin/php /srv/www/panel/worker.php --scheduled --budget=45
```

فاصلهٔ Cron را بالاتر از بودجهٔ واقعی Worker انتخاب کنید و سقف درخواست، I/O، پردازه و حافظهٔ حساب را از میزبان بگیرید. مسیر دانلود، HTTPS و منع دسترسی به نشانگرهای خصوصی باید با HTTP روی همان vhost و SAPI آزموده شوند. [راهنمای Cron در cPanel](https://docs.cpanel.net/cpanel/advanced/cron-jobs/)
