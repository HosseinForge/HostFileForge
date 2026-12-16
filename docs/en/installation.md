# Installation

| Scope | PHP compatibility |
|---|---|
| Architectural floor | PHP 8.1. Use 64-bit PHP with cURL for remote transfers. |
| Beta validation targets | PHP 8.3, 8.4 and 8.5 in the prepared CI matrix. |
| Runtime evidence | PHP 8.3 on Windows for this release. Independent PHP 8.4.24/Linux directory publication evidence is from the preceding release. |
| Optional features | Fileinfo for media inspection, ZipArchive/libzip for ZIP and FFI for Linux no-overwrite public directory publication. Check each publishing SAPI. |

1. Deploy `HostFileForge_Release.zip` into the application directory on a staging host. Compare its SHA-256 with the provided manifest and keep a copy of the previous release.
2. Select 64-bit PHP 8.1 or later for Web and Cron. Enable sessions, cURL for downloads, Fileinfo for media and ZipArchive/libzip when needed. Confirm that the account can create and sync files in the configured directories.
3. Keep the private environment file outside all document roots and aliases. Set mode `0600` on POSIX or limit the Windows ACL to the account running PHP. Set `HOSTFILEFORGE_ENV_FILE` for Web, CLI and Cron. See [configuration](configuration.md).
4. Generate the administrator hash with `tools/setup-password.php`. Store the generated hash in the private file. For an existing installation, copy the existing hash unchanged.
5. Configure HTTPS and the download route. Test denial for private markers on staging before adding user data. See [security](security.md) and [optional site branding](branding.md).
6. Open `login.php`, sign in, and verify both languages. Login and Worker initialize missing application directories and protect private state. A conflicting existing policy halts initialization for review.
7. Test a small authorized file. Check a full Worker cycle and run Cron with the same PHP binary and environment.

## Password setup

Feed two identical lines from hidden terminal prompts. The tool uses PHP password hashing and writes only the username and hash. With no file option it prints these settings for copying into the private file. With `--env-file` and `--document-root` it creates a new file exclusively and leaves pre-existing files alone.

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

PowerShell 7 supports `-MaskInput`. Use a UTF-8 native pipe when entering Unicode. The terminal reads secrets separately from the command so the command history contains no password. Handle the printed hash as sensitive.

## Upgrade

Back up private settings and state first. Keep the account name, password hash, storage paths, transfer profile and application directory when upgrading in place. Keep existing Cron arguments and Optimizer runtime settings. Replace app files with the new release and verify an existing queued operation and incomplete upload before retiring the backup.
