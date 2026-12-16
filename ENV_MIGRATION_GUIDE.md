# HostFileForge ENV migration

FilmBazPro was rebranded as HostFileForge. The legacy names are accepted indefinitely for in-place upgrades. Keep the same installation folder, username, password hash, state and download paths, and Cron command during the upgrade.

| Legacy suffix under `FILMBAZ_` | Preferred suffix under `HOSTFILEFORGE_` | Purpose |
|---|---|---|
| `CONFIG` | `CONFIG` | Explicit trusted PHP configuration path |
| `ENV_FILE` | `ENV_FILE` | Explicit private environment file |
| `USERNAME`, `PASSWORD_HASH` | Same suffixes | Administrator identity and existing hash |
| `DOWNLOAD_DIR`, `DOWNLOAD_URL` | Same suffixes | Download storage and its public route |
| `STATE_DIR`, `LEGACY_META_DIR` | Same suffixes | Private state and optional legacy metadata |
| `DOCUMENT_ROOT` | `DOCUMENT_ROOT` | Known public root for configuration checks |
| `REQUIRE_HTTPS`, `PROFILE`, `SESSION_IDLE_SECONDS` | Same suffixes | Hosting and session settings |
| Optional aliases for `SITE_NAME`, `SITE_URL`, `SITE_LOGO_URL`, `SITE_FAVICON_URL` | Same suffixes | Optional per-site branding |

Within a single layer, a defined `HOSTFILEFORGE_` variable wins over its legacy alias, including an explicit empty value. Across layers, the process environment wins over the private ENV file, which wins over private PHP configuration, profile and defaults. Set `CONFIG` and `ENV_FILE` paths in the process environment. The cookie names, session principal, upload ownership, default state folder, locking, checkpoints and journal formats are preserved.

1. Back up the private settings, downloaded files and persisted state. Preserve the existing hash. Copy values verbatim when switching prefixes.
2. Install in place and verify the same effective Web, CLI and Cron configuration. Run a small transfer and check an existing queued operation.
3. Optionally add the new site branding keys and verify the panel. Keep existing Cron until you deliberately change it.
4. For rollback, restore the previous release and its configuration. Preserve legacy variable names until the rollback window closes. Review the current queues and restore private backups only where needed.

[English branding examples](docs/en/branding.md) · [نمونه‌های فارسی](docs/fa/branding.md)

## راهنمای مهاجرت فارسی

این تغییر نام درجا انجام می‌شود. نام پوشهٔ نصب، نام کاربری، هش معتبر، مسیر دانلود و State و فرمان Cron فعلی را حفظ کنید. جدول بالا نگاشت کامل کلیدهای قبلی و جدید را نشان می‌دهد. در یک لایه، مقدار تعریف‌شدهٔ `HOSTFILEFORGE_` از نام قدیمی مقدم است. تقدم لایه‌ها محیط پردازه، فایل ENV، تنظیم PHP خصوصی، پروفایل و پیش‌فرض است.

قبل از تغییر از تنظیمات، داده‌ها و State پشتیبان بگیرید. ابتدا با تنظیمات قبلی نسخهٔ جدید را بررسی کنید. سپس در صورت نیاز کلیدها را تغییر نام دهید و برند سایت را تنظیم کنید. هنگام بازگشت، بسته و تنظیمات قبلی را بازگردانید و قبل از برگرداندن State، وضعیت کارهای فعال را بررسی کنید.
