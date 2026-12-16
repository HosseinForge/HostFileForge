---
name: hostfileforge-visual-qa
description: Use when testing HostFileForge layouts, prototype interactions, accessibility or regressions in browser screenshots.
---

Take a synthetic loopback baseline. Use `tests/application_shell.py` when testing actual PHP pages and retain the static prototype for design comparison. Inspect narrow and wide captures, including failure states, RTL/LTR, appearance persistence, keyboard controls and focus return. Record the browser version and keep captures private.

Use `--file-manager` to exercise real synthetic file operations with touch events at 320 and 390 CSS pixels. Verify the final files separately on disk and distinguish emulation results from physical device testing.
