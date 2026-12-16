# نصب

| دامنه | سازگاری PHP |
|---|---|
| حداقل معماری | PHP ۸.۱. برای انتقال از PHP ۶۴ بیتی با cURL استفاده کنید. |
| هدف ماتریس بتا | PHP ۸.۳، ۸.۴ و ۸.۵ روی Windows و Ubuntu. |
| قابلیت اختیاری | Fileinfo برای رسانه، ZipArchive/libzip برای ZIP و FFI یا Helper تأییدشده برای انتشار اتمیک Strict در Linux. حالت Standard به این دو قابلیت Native نیاز ندارد. |

[راهنمای عملیات پوشه](directory-operations.md) نصب Helper اختیاری و بازیابی را توضیح می‌دهد.

۱. `HostFileForge_Release.zip` را ابتدا روی Staging استخراج کنید و SHA-256 را با Manifest تطبیق دهید. یک نسخه از بستهٔ فعلی نگه دارید.

۲. برای Web و Cron از PHP ‌۶۴ بیتی ۸.۱ یا جدیدتر استفاده کنید. نشست PHP، cURL برای انتقال، Fileinfo برای رسانه و ZipArchive/libzip برای ZIP را بررسی کنید. پوشه‌های تنظیم‌شده باید امکان نوشتن و همگام‌سازی فایل داشته باشند.

۳. فایل خصوصی را بیرون همهٔ DocumentRootها و Aliasهای عمومی قرار دهید. روی POSIX مجوز `0600` و روی Windows یک ACL محدود به حساب سرویس PHP تنظیم کنید. `HOSTFILEFORGE_ENV_FILE` را در Web، CLI و Cron تنظیم کنید. [تنظیمات](configuration.md)

۴. با `tools/setup-password.php` هش رمز مدیر را بسازید. برای ارتقا هش فعلی را بدون تغییر منتقل کنید. ابزار از دو خط ورودی یکسان می‌خواند و فقط نام حساب و هش را می‌نویسد.

۵. HTTPS، مسیر دانلود و قواعد منع دسترسی را تنظیم و با دادهٔ آزمایشی بررسی کنید. پس از ورود در `login.php` هر دو زبان و اجرای Worker با یک فایل کوچک را بررسی کنید. نصب اولیهٔ Web و Worker پوشه‌های مفقود را آماده می‌کند و سیاست متعارض را برای بررسی مدیر حفظ می‌کند. [امنیت](security.md) · [برند اختیاری سایت](branding.md)

## تولید هش

```bash
read -rs -p 'Password: ' first; printf '\n'
read -rs -p 'Confirm: ' second; printf '\n'
printf '%s\n%s\n' "$first" "$second" | php tools/setup-password.php --username=admin
unset first second
```

```powershell
$first = Read-Host 'Password' -MaskInput
$second = Read-Host 'Confirm' -MaskInput
$first, $second | php tools/setup-password.php --username=admin
Remove-Variable first, second
```

در PowerShell 7 برای رمز یونیکد از ورودی لوله‌ای UTF-8 استفاده کنید. رمز در پاسخ به Prompt دریافت می‌شود. هش چاپ‌شده را محرمانه نگه دارید. برای ساخت فایل تازه با تأیید مدیر، مسیرهای مطلق را از طریق `--env-file` و `--document-root` بدهید. ابزار فایل موجود را حفظ می‌کند.

## ارتقا

از تنظیمات خصوصی و فضای State نسخهٔ پشتیبان بگیرید. در ارتقای درجا، نام کاربری، هش، مسیرهای ذخیره‌سازی، پروفایل، محل برنامه و فرمان‌های Cron را حفظ کنید. پس از جایگزینی فایل‌های اجرا، یک کار قبلی در صف و یک آپلود ناتمام را بررسی کنید.
