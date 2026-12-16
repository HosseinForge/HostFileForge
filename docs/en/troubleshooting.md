# Troubleshooting

| Problem | Check |
|---|---|
| Initialization refused | Verify the private file and policy, POSIX permissions or Windows ACL, path separation and required PHP extensions. |
| Cannot sign in | Check the effective username and PHP hash in both environments. Inspect the rate-limit status and HTTPS configuration. |
| Resume is paused or interrupted | Review the recorded reason and whether the origin supports byte ranges and stable validators. Preserve the partial file and metadata until recovery is complete. |
| Directory publication unavailable | Check the selected mode and destination probe in Hosting Diagnostics. Strict mode needs a verified no-replace backend. [Directory operations](directory-operations.md) |
| Upload stuck after the last chunk | Check Worker, destination permissions and SHA-256 verification. Inspect the job before manually moving private data. |
| Archive fails | Check ZipArchive/libzip, ZIP limits, entry types and free space. ZIP64 extraction is unavailable. |
| Cron is idle | Confirm the absolute PHP and app paths, private environment, runtime budget and scheduler interval. |
| Browser language reset | Check cookies for that installation and the exact installation URL. Remove an invalid preference and choose a language again. |
