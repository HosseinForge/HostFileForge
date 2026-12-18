# Changelog

## 0.9.0-beta.2 — development

- Try a bounded header-only ranged request when HEAD does not provide a valid filename; retain URL fallback and destination safety checks.
- Add resumable preparation, review and execution of queued recursive directory merges; keep the prior destination available for recovery during queued replacement.
- Add paged large-directory traversal, durable batches of up to 200 selections and streamed copy to a new directory.
- Report the direct-copy time budget accurately and guide users toward queued execution when appropriate.
- Improve fresh-install download access rules; existing installations must verify their retained policy and HTTP responses.
- Reduce unnecessary filesystem reads in filtered File Manager listings and keep guarded selection across pages.
- Use a compact Diagnostics export snapshot, scope tool styles, and prevent overlapping Optimizer status reads.
- Grouped the Media Library around bounded file selection, on-demand previews and existing persistent operation results.
- Added benchmark budget and sample views, measured and modeled profile comparisons, and server-validated configuration reviews.
- Grouped Hosting Diagnostics by capability and added export of the currently displayed Web probe.
- Probe directory publication on the destination and preserve the existing durable recovery protocol.
- Support an optional administrator-installed Linux helper without making FFI or a native executable mandatory for the base installation.
- Report effective directory capabilities by SAPI and destination, and retain version-1 state.

## 0.9.0-beta.1 — candidate

- Rebranded FilmBazPro as HostFileForge. Added optional site identity and new ENV aliases while preserving the original session, storage and transfer identifiers.
- Finalized MIT licensing and included the license and third-party notices in both archives.

- Added English and Persian catalogs, a persistent language selector and bidirectional layout support.
- Added private environment configuration and password setup while retaining legacy configuration and session identity.
- Preserved persisted checkpoint and file-operation schemas from the baseline.
- Added bilingual guides, local regression coverage, CI and separate installation and source package workflows.
