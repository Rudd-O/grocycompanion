# AGENTS.md

Lore for working in this repository: what the project is, how it is
structured, and the procedures to follow.

Standing rule: keep project documentation and code comments **concise
and literal** — state what is, without marketing language.

## The project

A bulk importer for [Grocy](https://grocy.info) stock entries: a
Nextcloud app in this repository (app id `grocyimporter`), with a
per-user import queue (a grid on the app page). The original Python
CLI (input: a Nextcloud Tables table, "A importar en Grocy") is
**sunset** and has been removed from the repository. Both shared the
same pipeline: strict all-or-nothing validation, exact decimal
arithmetic.

## Document map

- `NCSPEC.md` — the full app specification, self-contained (the CLI's
  `SPEC.md` was dropped with the CLI's sunset).
- **`Development.md`** — building the front end, packaging, the test
  suites, the local podman stack, compatibility notes. Read it before
  development work.
- `NCTESTS.md` — the test layers (L0–L5) and the CI setup, as built.
- `README.md` — the user-facing app documentation (project root).
- `CHANGES.md` — the change log (procedure below).

## Code structure (the app)

- `lib/` — PHP, `OCA\GrocyImporter\` namespace only.
  - `Service/RowPipeline.php` — the pure pipeline: fill-down,
    validation, unit conversion, request preparation. The `COL_*`
    constants are the queue column keys.
  - `Service/QueueService.php` — the per-user queue (an IConfig blob).
  - `Service/Importer.php` / `ImportState.php` / `ImportProgress.php`
    — the import run and its state.
  - `Service/ConfigService.php` — the per-user Grocy settings.
  - `Controller/` — the page, the Grocy-API proxy routes, the settings
    routes; `Settings/UserSettings.php` — the personal settings section;
    `AppInfo/Application.php` — bootstrap (the `IBootstrap` contract).
- `src/` — the front end (Vue 2, `@nextcloud/vue`).
  `components/RowGrid.vue` is the queue grid: rows carry stable UUID
  ids as `data-row-id`, focus is tracked by row id, an empty non-last
  row is deleted on blur, the last row is never deleted. `api.js`
  talks to the app routes. The built bundles land in `js/` / `css/`
  (generated, git-ignored).
- `tests/` — `run.php` is the standalone scenario runner
  (`PipelineTest.php`, `QueueTest.php`, `ConfigTest.php`); `Unit/`,
  `Integration/`, `Functional/` are the PHPUnit layers (one
  `phpunit*.xml` each); `playwright/e2e/` is the browser E2E.

## Standards

- **OCP-only** server APIs; no `\OCA\` outside the app's own namespace.
- **Column keys are English**: `product`, `quantity`, `unit`,
  `location`, `note` (queue, pipeline, tests, UI).
- Queue limits: 500 rows, 500 characters per cell, row id ≤ 64
  characters.
- Amounts: exact decimal arithmetic only (bcmath; never float math).
- Pipeline `cells` arrays are pipeline-internal (built by
  `QueueService::rows()`, consumed by `RowPipeline`): never stored,
  never sent to the browser.

## Procedures

### Releasing

1. Bump the version in **both** `appinfo/info.xml`
   (`<version>`) **and** `package.json` (`"version"`,
   with `package-lock.json` following) — the two must always match.
   The info.xml version is also Nextcloud's cache buster for app
   assets (`?v=`); see `Development.md` → Pitfalls.
2. Rebuild the front end: `npm run build`
   (generated files, never committed).
3. `make nc-deploy` — builds the package (version read from
   info.xml), ships it into the live podman stack, and re-enables the
   app.
4. Run the suites and check the visible output (layers per
   `NCTESTS.md`): `make lint`, `make test`,
   `composer run test:unit`,
   `make nc-test-integration`, `make nc-test-functional`, and
   `GI_E2E_CHROMIUM=/usr/bin/chromium-browser npx
   playwright test` — the Playwright CDN browser download fails on
   this host, always use the system Chromium.
5. Add a `CHANGES.md` entry (below) and commit.

### CHANGES.md

`CHANGES.md` is the change log: concise, newest first, a few literal
lines per entry (what changed, no marketing). Add an entry on every
release; do not rewrite existing entries.

### Verifying work

Verify with visible evidence before calling anything done: command
output and test counts, not "should work".
