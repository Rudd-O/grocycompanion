# AGENTS.md

Lore for working in this repository: what the project is, how it is
structured, and the procedures to follow.

Standing rule: keep project documentation and code comments **concise
and literal** — state what is, without marketing language.

## The project

A [Grocy](https://grocy.info) companion: a Nextcloud app in this
repository (app id `grocycompanion`) with two screens — an Overview
(read-only summary of the user's Grocy: product count, expired stock,
chores due, product search with lot details) and a Bulk import (a
per-user import queue, a grid the import runs from). The original
Python CLI (input: a Nextcloud Tables table, "A importar en Grocy") is
**sunset** and has been removed from the repository. The CLI and the
Bulk import screen share the same pipeline: strict all-or-nothing
validation, exact decimal arithmetic.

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

- `lib/` — PHP, `OCA\GrocyCompanion\` namespace only.
  - `Service/RowPipeline.php` — the pure pipeline: fill-down,
    validation, unit conversion, request preparation. The `COL_*`
    constants are the queue column keys.
  - `Service/GrocyOverview.php` — the pure Overview logic: product
    count, expired products, chores due (against Grocy's own
    next-due times), and the product search's lot listing.
  - `Service/QueueService.php` — the per-user queue (an IUserConfig blob).
  - `Service/Importer.php` / `ImportState.php` / `ImportProgress.php`
    — the import run and its state.
  - `Service/ConfigService.php` — the per-user Grocy settings.
  - `Controller/` — the two screens (`page#index` Overview,
    `page#bulkImport`), the Grocy proxy routes (`grocy#overview`,
    `grocy#product`, …), the settings routes;
    `Settings/UserSettings.php` — the personal settings section;
    `AppInfo/Application.php` — bootstrap (the `IBootstrap` contract).
- `src/` — the front end (Vue 3, `@nextcloud/vue`). `components/App.vue`
  is the sidebar shell (the `NcAppNavigation` with the two screen
  links); `OverviewView.vue` is the Overview screen (metric cards,
  detail lists, product search); `ImportView.vue` + `components/RowGrid.vue`
  are the Bulk import screen (the queue grid: rows carry stable UUID
  ids as `data-row-id`, focus is tracked by row id, an empty non-last
  row is deleted on blur, the last row is never deleted). `api.js`
  talks to the app routes. The built bundles land in `js/` / `css/`
  (generated, git-ignored).
- `tests/` — `run.php` is the standalone scenario runner
  (`DecimalTest.php`, `ExactJsonTest.php`, `PipelineTest.php`,
  `QueueTest.php`, `ConfigTest.php`, `OverviewTest.php`); `Unit/`,
  `Integration/`, `Functional/` are the PHPUnit layers (one
  `phpunit*.xml` each); `playwright/e2e/` is the browser E2E
  (`overview.spec.ts`, `app-page.spec.ts`, `import.spec.ts`,
  `settings.spec.ts`).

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

### Specification maintenance

All code changes must update the specification to encompass the
newly-implemented changes.  If the specification is what has been
updated (such a change is usually accompanied by a to-do item in
`TODO.txt`) then the code should implement the specification.

The specification lives in `NCSPEC.md`.

### User documentation maintenance

Changes to the code implementing new features or altering how those
features behave need to be documented in the user documentation.

Currently, the user documentation lives in `README.md`.

### Making changes to the codebase safely

Generally you will be using the following loop:

1. Rebuild the front end: `npm run build`
   (generated files, never committed).
2. `make nc-deploy` — builds the package (version read from
   info.xml), ships it into the live podman stack, and re-enables the
   app.
3. Run the suites and check the visible output (layers per
   `NCTESTS.md`): `make lint`, `make test`,
   `composer run test:unit`,
   `make nc-test-integration`, `make nc-test-functional`, and
   `GI_E2E_CHROMIUM=/usr/bin/chromium-browser npx
   playwright test` — the Playwright CDN browser download fails on
   this host, always use the system Chromium.
4. If migrations are required, verify that migrations work correctly
   so as to not leave users screwed when they update.
5. Check specification `NCSPEC.md` for correctness and update.
6. Check user documentation for correctness and update.
7. Check no production credentials or private data is about to be
   checked in.  (Obviously fixtures and test credentials are fine.)
   Erase them from any code about to be checked in.
8. Check no temporary or throwaway code is about to be checked in.
9. Add a `CHANGES.md` entry (see below).
10. Commit when the work you've been tackling is done.

### Releasing

1. Follow all steps listed in *Making changes safely*.
2. Bump the version in **both** `appinfo/info.xml`
   (`<version>`) **and** `package.json` (`"version"`,
   with `package-lock.json` following) — the two must always match.
   The info.xml version is also Nextcloud's cache buster for app
   assets (`?v=`); see `Development.md` → Pitfalls.
3. Stop for human review and ask the user before continuing.
4. Tag with a tag in the format `v<MAJOR>.<MINOR>.<MICRO>`
   Use regular tag, not annotated one.
5. Push to origin `master` and the tags.

### CHANGES.md

`CHANGES.md` is the change log: concise, newest first, a few literal
lines per entry (what changed, no marketing). Add an entry on every
release; do not rewrite existing entries.

### Verifying work

Verify with visible evidence before calling anything done: command
output and test counts, not "should work".
