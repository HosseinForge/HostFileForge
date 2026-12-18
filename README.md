[English](README.md) | [فارسی](README.fa.md)

# HostFileForge

![HostFileForge logo](assets/brand/hostfileforge.svg)
[![MIT license](assets/brand/mit.svg)](LICENSE)

**Unified Server File Operations Platform**

Manage. Download. Upload. Transfer. Automate.

GitHub repository [HosseinForge/HostFileForge](https://github.com/HosseinForge/HostFileForge).

HostFileForge is a self-hosted PHP panel for file transfer, storage management and media archives. It runs on shared hosting and on a dedicated server. The development version is `v0.9.0-beta.2`.

- **Transfers** — Resume remote downloads from durable checkpoints and send browser uploads in independently verified chunks.
- **File operations** — Queue copy, move, Trash and restore work. The CLI Worker can resume after the browser closes.
- **Media Library** — Preview supported files, batch rename, find duplicates, verify SHA-256, analyze storage and work with bounded ZIP archives.
- **Hosting tools** — Check runtime capabilities and measure performance before tuning the transfer profile.
- **Languages** — English by default, Persian selectable, with left-to-right and right-to-left layouts.
- **Site branding** — Configure the panel name, website, logo and favicon through private ENV settings.

![English Downloader with synthetic data](docs/screenshots/downloader-en.png)

[Persian Downloader](docs/screenshots/downloader-fa.png) · [File Manager](docs/screenshots/file-manager.png) · [Upload Center](docs/screenshots/uploads.png) · [Media Library](docs/screenshots/media-library.png) · [Optimizer](docs/screenshots/optimizer.png) · [Mobile](docs/screenshots/mobile.png)

## Install

The architectural minimum is 64-bit PHP 8.1. The CI matrix covers PHP 8.3, 8.4 and 8.5 on Windows and Ubuntu. Check the [CI history](https://github.com/HosseinForge/HostFileForge/actions/workflows/ci.yml) for the status of the exact commit and the [compatibility table](docs/en/installation.md) for requirements.

Extract the installation ZIP into the application directory, create private configuration outside every document root and set the administrator password using the CLI setup tool. Configure the web server before exposing the panel. Run `php worker.php --scheduled --budget=45` from the account scheduler with the same configuration as Web.

[Installation](docs/en/installation.md) · [Configuration](docs/en/configuration.md) · [cPanel](docs/en/cpanel.md) · [User guide](docs/en/user-guide.md) · [Architecture](docs/en/architecture.md) · [Security](docs/en/security.md) · [Troubleshooting](docs/en/troubleshooting.md)

[Site branding](docs/en/branding.md) · [ENV migration](ENV_MIGRATION_GUIDE.md) · [Directory operations](docs/en/directory-operations.md)

## Beta limits

Check shared-hosting support with the diagnostics page, then verify the effective Web, CLI and Cron configuration on staging. Measure account quota, request limits and I/O under the actual host policy. Real-host validation is partial; validate public file access and private storage before use. ZIP operations are bounded and ZIP64 is unavailable. See [directory operations](docs/en/directory-operations.md) for merge, recovery and filesystem limitations.

## Contributing and license

Use synthetic fixtures and loopback HTTP for tests. See [Contributing](CONTRIBUTING.md) and [Security reporting](SECURITY.md). HostFileForge is © 2026 HosseinForge and is distributed under the [MIT license](LICENSE). See the [third-party notices](THIRD_PARTY_NOTICES.md) for independent licenses.
