# HostFileForge design system

The Professional Operations Console uses an anchored navigation rail, a neutral work surface, and a single contextual accent. The file list owns the largest space. The inspector explains the selection and the activity area links to background work.

## Run locally

From a repository checkout, run `python tests/serve_design.py` and open `http://127.0.0.1:8765/tests/design-system/#files`. The loopback server serves the prototype and its shared tokens. Use the footer for design comparisons, sign-in and component examples. Reloading resets synthetic file and operation state. The prototype keeps its preferences separate from the product.

## Foundations

- `assets/css/design-tokens.css` is the canonical vocabulary for surfaces, text, rail, status, focus and controls. Runtime and prototype both load it. The dark palette balances layered surfaces and accent contrast. System theme follows the browser preference. Runtime initializes appearance from `assets/js/preferences.js` in the head.
- The prototype uses system-installed Segoe UI or Noto Sans in English, Tahoma in Persian, and fixed-width system fonts for technical identifiers. Inter and Vazirmatn are OFL 1.1 candidates for a later managed-font adoption. There are zero font requests. Icons are purpose-built line SVGs with text equivalents on icon-only controls.
- Spacing uses a 4 px base. Default controls occupy 44 px. Table rows use a 52 px baseline in Comfortable and 44 px in Compact. Wrapped text and coarse-pointer controls can increase a row. The production navigation joins the document flow at 56 rem. The production File Manager uses a persistent folder pane from 64 rem and a docked inspector from 85 rem. Below those widths the panes open on demand in native dialogs.
- Use borders to define regions. Elevation belongs to the modal overlay. Major layout changes happen without animation. Charts and status cells use labeled values and retain meaning without color.

## Component and content rules

- Use native buttons, labels, checkboxes, selects, progress and dialog. Keep a visible focus ring and announce changes that lack a new focus destination. Use the component reference at `#components`.
- Give breadcrumbs a landmark, navigation a current-page marker and table sorts an `aria-sort` state. Use stable row anchors and preserve focus after replacing a selection. Text truncation belongs inside the name cell. Retain the full accessible name, a desktop tooltip and an inspector path.
- Public-facing console branding stays independent. In Persian use a taller line height, logical CSS and explicit direction isolation. Keep brand, SHA-256, URL, Job ID and paths as technical LTR values. Isolate mixed filenames with `<bdi dir="auto">`. Localize counts and decimal displays.
- Put destructive commands behind a decision that names the affected items. A replacement policy requires explicit consent on a current, complete preview. Preview refresh clears earlier consent. Cancellation can leave committed results. Show partial and recovery-required states with a next action.
- Standard PHP is the default. Strict atomic no-replace may be available via optional backends. Report Web, CLI and the target filesystem separately. A same-volume metadata move reports inventory, validation and publication stages and metadata accounting. A content transfer reports committed and verified bytes, rate samples and an ETA only when known.
- Build shell routes with `I18n::basePath()`. The server inserts the active item and renders account and language forms with CSRF. Runtime preferences are scoped to the installation path and contain display choices. Localization continues to use the current server cookie.
- `lib/ApplicationShell.php` renders shared navigation and chrome. `assets/css/components.css` uses prefixed classes, and `assets/css/application-shell.css` connects the legacy sections to semantic surfaces while preserving their operation markup. New pages follow the layout in `dashboard.php` and `templates/login-page.php`. The dashboard uses a bounded snapshot of job records.
- Keep the File Manager table semantics on narrow displays. Show the name, icon, known size, selection and row actions. Put type and modified details in the inspector. Use the existing paginated listing for sorts and searches and fetch folder branches only as needed. Keep file-clipboard feedback visible across folder navigation. Preserve selection across pages of the same folder and filters. Include off-page items in the selection summary and show each affected path before confirmation. Operation Center owns the phase and final result of a queued job.
- Use the shared transfer panels, status badges, progress bars, metrics and dialog skin in `assets/css/transfer-console.css` for downloads, uploads, operations and Trash. The destination dialog uses the authenticated File Manager folder endpoint and keeps the original destination on dismissal. Its use of the shared endpoint keeps the same relative-path and folder-policy validation.
- Distinguish committed bytes from upload bytes observed in the tab, server-received bytes and bytes independently verified. An unknown download total uses indeterminate progress. Treat a full file buffer, verified bytes and publication as distinct milestones. Distinguish a recent observed CLI run from activity of this tab and the current operation lock.
- Queue rows derive their explanatory phase from the saved job. Show the observed inventory or merge counts and the available controls. Display an accepted Pause or Cancel as pending until the server reports its outcome. Keep signed purge review and retention confirmation anchored in the server workflow.

## Reproducible browser smoke test

Use `python tests/application_shell.py` for the PHP dashboard and route checks. Add `--chrome "<Chromium executable>" --axe "<reviewed axe bundle>" --output "<private output directory>" Shell.test_browser` for real PHP browser tests. Add `--file-manager` for touch copy, move, rename, merge and Trash workflows. Use `--matrix` for the wider coverage, `--benchmark Shell.test_listing_benchmark` for synthetic listing measurements, and `--archive "<local application ZIP>" --subdirectory` for extracted-package checks. Python, Node.js and the browser are development tools.

With the prototype server running, use `node tests/mission02_browser.cjs http://127.0.0.1:8765/tests/design-system/ "<Chromium executable>" "<private output directory>" - smoke` for the static reference.

Use `--transfers-only Shell.test_browser` for touch transfer, operation and Trash workflows with the same Chromium arguments. Use `--transfer-metrics Shell.test_browser` to capture browser and PHP measurements from the same bounded history fixture before and after a change. The optional Gecko check can use the installed Firefox with an isolated WebDriver profile.

## Media and hosting tools

- The Media Library uses the File Manager’s folder and page validation and the shared media bookmarks. Its selection and tools remain visible beside results on wide layouts. A native folder picker loads one page of validated entries on demand. Preview controls load media explicitly. Rename approval is cleared when selection or rules change. Persistent media results link back to the same job in Operations Center.
- The Optimizer shows the selected mode and effective upper budgets before starting. The measurement view uses saved sample quality and coverage. Profile comparisons label modeled and observed throughput in separate rows. A configuration review uses the effective server values for a specific generation and displays the protected manual parameters. Apply and rollback both return through that review.
- Diagnostics groups the real report by runtime, filesystem, storage, HTTP and security, Worker and archives. Status counts and labels use the report’s own statuses. An active probe requires a dedicated POST. Web downloads of the current snapshot preserve its mode and do not re-run the probe.
- The media and hosting pages share the semantic roles in `assets/css/tool-workspace.css`. Label technical units and isolate identifiers. Place wide tables inside keyboard-accessible scroll regions and keep mobile confirmation controls reachable.

Run `python tests/application_shell.py --chrome "<Chromium executable>" --axe "<reviewed axe bundle>" --tools-only Shell.test_browser` for two real PHP touch workflows with local fixtures. Use `--tool-metrics` for loopback PHP peaks and browser timings on the same initial states. The touch test checks writes and contents independently after the browser finishes.

## Performance verification

- Use `python tests/application_shell.py --chrome "<Chromium executable>" --quality-metrics --output "<private output>" Shell.test_browser` for repeated cold and warm runs on all ten authenticated and unauthenticated routes. Compare two isolated versions with the same fixture, executable and viewports. Browser entries show the LCP element and origin of layout shifts. PHP entries carry matching sample IDs. Treat these traces as lab measurements.
- Use `python tests/listing_profile.py --against "<baseline checkout>" --large --output "<private output file>"` for synthetic flat and recursive listings, exact names, extensions and sorting. The benchmark records scan coverage, render and JSON times, and independent primitive timings. A listing halted by the budget carries its partial flag.
- File Manager retains its signed guards in the live page for the same folder and filter scope. It removes changed visible rows from the selection. Operations check the captured guard on the server. With a coarse pointer, the context menu uses a clamped, scrollable panel at the bottom of the viewport.
- The Diagnostics HTML carries one compact snapshot. JSON and text downloads are formatted from it on first activation. The Optimizer uses one status request at a time, pauses it in a hidden tab and backs off after transient errors.
