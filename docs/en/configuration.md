# Configuration

Specify the private file by the absolute `HOSTFILEFORGE_ENV_FILE` environment variable. The parser accepts UTF-8, an optional leading BOM, LF and CRLF, and at most 16 KiB. Use one known key per line as `KEY=value`. Full-line comments begin with `#`. In unquoted values, a whitespace-separated `#` begins a comment. Single and double quotes both preserve literal contents. Quote delimiters are literal and there are no escapes or interpolation. Invalid syntax, duplicates, unknown file keys and explicitly selected missing files stop initialization.

| Key | Value |
|---|---|
| `HOSTFILEFORGE_USERNAME` | Administrator username |
| `HOSTFILEFORGE_PASSWORD_HASH` | Existing or generated PHP password hash |
| `HOSTFILEFORGE_DOWNLOAD_DIR` | Absolute download folder |
| `HOSTFILEFORGE_DOWNLOAD_URL` | Site-root-relative URL such as `/dl` |
| `HOSTFILEFORGE_STATE_DIR` | Absolute private state folder |
| `HOSTFILEFORGE_LEGACY_META_DIR` | Absolute legacy path or `null` |
| `HOSTFILEFORGE_REQUIRE_HTTPS` | `true`, `false`, `1` or `0` |
| `HOSTFILEFORGE_PROFILE` | `shared`, `low-resource`, `balanced` or `high-speed` |
| `HOSTFILEFORGE_DOCUMENT_ROOT` | Absolute web document root, including the parent root of a subdirectory install |
| `HOSTFILEFORGE_SESSION_IDLE_SECONDS` | Integer between 60 and 86400 |

For mapped settings, process environment values override the private environment file, which overrides legacy PHP settings. An explicit `HOSTFILEFORGE_CONFIG` selects legacy PHP configuration instead of `config.local.php`. Unmapped structured settings remain in that trusted PHP file. Profiles apply over public defaults before explicit values. Optimizer runtime tuning retains its original precedence and manual-key policy. Explicit Worker flags such as `--budget` still apply to that invocation.

Configure the same values for Web and Cron. Audit conflicting environment values before migrating, especially the username and password hash. The environment file is required only when `HOSTFILEFORGE_ENV_FILE` is set. Its resolved path must be outside the application and configured web roots. A final symlink is rejected. POSIX files must be regular files with no group or other access bits. Set and verify Windows ACLs on the host.

The legacy `FILMBAZ_` prefix is supported in both ENV layers. In each layer the new key takes precedence. [Complete migration mapping](../../ENV_MIGRATION_GUIDE.md) · [Optional site branding](branding.md)
