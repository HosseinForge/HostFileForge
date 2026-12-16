# HostFileForge design system

The Professional Operations Console uses an anchored navigation rail, a neutral work surface, and a single contextual accent. The file list owns the largest space. The inspector explains the selection and the activity area links to background work.

## Run locally

From the repository root, run `python -m http.server 8765 --bind 127.0.0.1 --directory tests/design-system` and open `http://127.0.0.1:8765/#files`. The prototype has synthetic data and runs with HTML, CSS and JavaScript. Python only serves static files. Use the footer to open the design comparisons, sign-in or component examples. The app resets synthetic file and operation state when reloaded. Language, theme and density are stored separately.

## Foundations

- `tests/design-system/tokens.css` defines semantic surface, text, rail, status, focus and control colors. The separate dark palette balances layered surfaces and accent contrast. System theme follows the browser preference. The head loads `preferences.js` before CSS paints.
- The prototype uses system-installed Segoe UI or Noto Sans in English, Tahoma in Persian, and fixed-width system fonts for technical identifiers. Inter and Vazirmatn are OFL 1.1 candidates for a later managed-font adoption. There are zero font requests. Icons are purpose-built line SVGs with text equivalents on icon-only controls.
- Spacing uses a 4 px base. Default controls occupy 44 px. Table rows are 52 px in Comfortable and 44 px in Compact. Coarse-pointer controls stay at least 44 px high. The sidebar flows inline at 56 rem and the inspector joins the document flow at 77 rem. At 42 rem, file size is read beneath the filename and full dates are available in the inspector.
- Use borders to define regions. Elevation belongs to the modal overlay. Major layout changes happen without animation. Charts and status cells use labeled values and retain meaning without color.

## Component and content rules

- Use native buttons, labels, checkboxes, selects, progress and dialog. Keep a visible focus ring and announce changes that lack a new focus destination. Use the component reference at `#components`.
- Give breadcrumbs a landmark, navigation a current-page marker and table sorts an `aria-sort` state. Use stable row anchors and preserve focus after replacing a selection. Text truncation belongs inside the name cell. Retain the full accessible name, a desktop tooltip and an inspector path.
- Public-facing console branding stays independent. In Persian use a taller line height, logical CSS and explicit direction isolation. Keep brand, SHA-256, URL, Job ID and paths as technical LTR values. Isolate mixed filenames with `<bdi dir="auto">`. Localize counts and decimal displays.
- Put destructive commands behind a decision that names the affected items. A replacement policy requires explicit consent on a current, complete preview. Preview refresh clears earlier consent. Cancellation can leave committed results. Show partial and recovery-required states with a next action.
- Standard PHP is the default. Strict atomic no-replace may be available via optional backends. Report Web, CLI and the target filesystem separately. A same-volume metadata move reports inventory, validation and publication stages and metadata accounting. A content transfer reports committed and verified bytes, rate samples and an ETA only when known.
- Put functional relations on relative routes for subdirectory installs. Keep prototype designs and fixtures outside the installed web UI. Mission 03 is responsible for rolling out the design to operational pages.

## Reproducible browser smoke test

With the static server running, use `node tests/mission02_browser.cjs http://127.0.0.1:8765/ "<Chromium executable>" "<private output directory>" - smoke`. Omit `smoke` for the full matrix. Replace `-` with a reviewed axe-core bundle path to enable accessibility checks. Node.js is design QA tooling only.
