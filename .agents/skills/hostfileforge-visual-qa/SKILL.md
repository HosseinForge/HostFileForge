---
name: hostfileforge-visual-qa
description: Use when testing HostFileForge layouts, prototype interactions, accessibility or regressions in browser screenshots.
---

Take a synthetic loopback baseline. Use `tests/application_shell.py` when testing actual PHP pages and retain the static prototype for design comparison. Inspect narrow and wide captures, including failure states, RTL/LTR, appearance persistence, keyboard controls and focus return. Record the browser version and keep captures private.

Use `--file-manager` to exercise real synthetic file operations with touch events at 320 and 390 CSS pixels. Verify the final files separately on disk and distinguish emulation results from physical device testing.

Use `--transfers-only` for actual small download and upload transfers, including a durable pause, real source reselection, verified publication and signed Trash purge. Test both a different file of the same size and the correct file on upload resume.

Use `--tools-only` for the two-width emulated touch test of Media Library, Optimizer and Hosting Diagnostics. Use `--tool-metrics` for the paired PHP and browser measurements. Keep snapshots from synthetic runs private. Use `--quality-metrics` for repeated samples on all routes or `tests/listing_profile.py` for an equal-fixture listing comparison.
