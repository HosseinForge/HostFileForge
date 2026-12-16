---
name: hostfileforge-ui-ux
description: Use when designing or reviewing HostFileForge navigation, forms, data tables, notifications or application shell flows.
---

Read repository-root `DESIGN.md`. Reuse `ApplicationShell` and preserve contextual links and operation selectors on migrated pages. Keep the primary list visible, group secondary actions, and handle loading, empty, completed and failed states in the same flow. Verify native control semantics, visible focus, and subdirectory navigation.

In the File Manager, retain selection only within the applied folder and filter scope and keep internal clipboard state visible when users change folders. When the destination, execution mode, alternate name or conflict policy changes, discard the preview approval. Require explicit consent for the replacements shown in a complete server preview.

Media tools share the bounded File Manager picker and bookmarks. Keep selection separate from access to the persisted result. Open previews only after a dedicated user action and link results to the matching operation.
