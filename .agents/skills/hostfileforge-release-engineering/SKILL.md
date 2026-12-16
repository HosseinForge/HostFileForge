---
name: hostfileforge-release-engineering
description: Use when packaging, reviewing CI evidence or preparing a HostFileForge publication.
---

Inspect the actual staged paths and scan for credentials and private data. Packaging uses explicit allowlists in `ops/package_release.py`. Check both inventories when changing scope and exclude private screenshots, logs and reports. Record commit and CI evidence separately. Follow publication permissions for the active mission.
