# Architecture

| Component | State and recovery |
|---|---|
| Downloader | Bounded transfer steps persist validators, committed offsets and verification state. The partial file remains unpublic until verification and safe publication. |
| Browser Upload | Upload records track owner, destination, accepted chunk offset and hashes. The client can reselect the same file. Worker verifies and publishes completed payloads. |
| File Operations | A durable journal coordinates source inventory, transfer, publication, source removal, history and cleanup. Trash and Restore retain their own ownership checks. |
| Reservations | Transfer, upload and file-operation paths exclude conflicting writers under shared tree and destination locks. Publication uses hard links for files and platform-specific no-replace operations for public directories. |
| Worker and Cron | CLI and Web load the same effective configuration. Short slices have explicit leases and deadlines. Cookie preferences stay in Web. |
| SHA-256 | A supplied expected digest verifies the whole completed file independently of individual transport checkpoints. |
| Optimizer | Passive measurements and bounded active probes inform proposed settings. Explicit approval, versioned settings and rollback protect configuration changes. |
| Localization | PHP and JavaScript use the same catalogs. Job states, versions, byte counts and reservation IDs are machine data. Known historical prose is translated when displayed. |

Temporary state is private. Recovery uses persisted identities and refuses ambiguous ownership. A crashed process may have written bytes past the last committed checkpoint. Recovery verifies ownership before discarding or replaying those bytes.
