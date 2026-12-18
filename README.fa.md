[English](README.md) | [فارسی](README.fa.md)

# HostFileForge

![لوگوی HostFileForge](assets/brand/hostfileforge.svg)
[![مجوز MIT](assets/brand/mit.svg)](LICENSE)

**Unified Server File Operations Platform**

Manage. Download. Upload. Transfer. Automate.

مخزن GitHub در [HosseinForge/HostFileForge](https://github.com/HosseinForge/HostFileForge) است.

HostFileForge پنل PHP خودمیزبان برای انتقال فایل، مدیریت ذخیره‌سازی و آرشیو رسانه است. روی هاست اشتراکی و سرور مستقل قابل نصب است. نسخهٔ توسعه `v0.9.0-beta.2` است.

- **انتقال فایل** — ادامهٔ دانلود از نقاط ثبت‌شده و آپلود مرورگر در قطعه‌های قابل راستی‌آزمایی.
- **عملیات فایل** — کپی، انتقال، سطل زباله و بازیابی با صف پایدار و Worker خط فرمان.
- **کتابخانهٔ رسانه** — پیش‌نمایش، تغییر نام گروهی، یافتن فایل‌های تکراری، SHA-256، تحلیل فضا و مدیریت ZIP با سقف مشخص.
- **ابزارهای هاست** — تشخیص قابلیت‌های محیط و سنجش عملکرد برای انتخاب تنظیمات انتقال.
- **زبان‌ها** — انگلیسی پیش‌فرض و فارسی انتخابی با چیدمان راست‌به‌چپ.
- **برند سایت** — نام پنل، آدرس سایت، لوگو و Favicon را از فایل ENV خصوصی تنظیم کنید.

![دانلودر فارسی روی محیط آزمایشی](docs/screenshots/downloader-fa.png)

[دانلودر انگلیسی](docs/screenshots/downloader-en.png) · [مدیریت فایل](docs/screenshots/file-manager.png) · [آپلود](docs/screenshots/uploads.png) · [کتابخانه](docs/screenshots/media-library.png) · [بهینه‌ساز](docs/screenshots/optimizer.png) · [موبایل](docs/screenshots/mobile.png)

## نصب

حداقل معماری PHP ۶۴ بیتی ۸.۱ است. ماتریس CI نسخه‌های ۸.۳، ۸.۴ و ۸.۵ را روی Windows و Ubuntu پوشش می‌دهد. وضعیت هر Commit را جداگانه در [نتایج CI](https://github.com/HosseinForge/HostFileForge/actions/workflows/ci.yml) ببینید. [جدول سازگاری و افزونه‌ها](docs/fa/installation.md)

ZIP نصب را در مسیر برنامه استخراج کنید. تنظیمات خصوصی را بیرون همهٔ ریشه‌های وب قرار دهید و با ابزار خط فرمان هش رمز مدیر را بسازید. پس از آزمایش سیاست HTTP، Worker را با همان تنظیمات Web و فرمان `php worker.php --scheduled --budget=45` در زمان‌بند اجرا کنید.

[نصب](docs/fa/installation.md) · [تنظیمات](docs/fa/configuration.md) · [cPanel](docs/fa/cpanel.md) · [راهنمای کاربر](docs/fa/user-guide.md) · [معماری](docs/fa/architecture.md) · [امنیت](docs/fa/security.md) · [عیب‌یابی](docs/fa/troubleshooting.md)

[برند سایت](docs/fa/branding.md) · [مهاجرت ENV](ENV_MIGRATION_GUIDE.md) · [عملیات پوشه](docs/fa/directory-operations.md)

## محدودیت‌های بتا

در Staging، نسخهٔ PHP در Web، CLI و Cron، سهمیه، سقف درخواست و I/O را در محیط واقعی بررسی کنید. اعتبارسنجی هاست واقعی هنوز کامل نیست؛ پیش از استفاده، دسترسی عمومی و محافظت از داده‌های خصوصی را بررسی کنید. عملیات ZIP سقف دارد و ZIP64 در کتابخانه فعال نیست. محدودیت‌های ادغام و بازیابی در [راهنمای عملیات پوشه](docs/fa/directory-operations.md) آمده‌اند.

## مشارکت و مجوز

آزمون‌ها را با دادهٔ مصنوعی و HTTP محلی اجرا کنید. [راهنمای مشارکت](CONTRIBUTING.md) و [گزارش خصوصی امنیتی](SECURITY.md) را ببینید. حق نشر HostFileForge متعلق به HosseinForge در سال ۲۰۲۶ است و با [مجوز MIT](LICENSE) توزیع می‌شود. [اطلاعیه‌های شخص ثالث](THIRD_PARTY_NOTICES.md)
