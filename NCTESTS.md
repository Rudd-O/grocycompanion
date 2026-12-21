# NCTESTS — test suite for the `grocycompanion` Nextcloud app

What the app's automated tests look like today: the layered plan from the
original (Tables-era) report, **implemented in full** for the queue-based
architecture. Every layer below exists, runs, and is wired into CI.

Date: 2026-11-19 · App version: 1.2.6 · Target servers: NC 30–35 ·
Grocy: `lscr.io/linuxserver/grocy`

---

## 1. Short answers (from the original report, still true)

**What framework do Nextcloud apps use for automated functional
testing?**

| Layer | Tool |
|---|---|
| Server-side unit + integration | **PHPUnit** (the ecosystem standard; the official CI templates from `nextcloud/.github` run it against a real server). |
| Browser-level E2E / UI | **Playwright** (Nextcloud core's choice: `nextcloud/server` keeps its E2E suite in `tests/playwright/`; the org ships the `playwright.yml` app workflow template). |

**How is it wired into CI?** GitHub Actions, adapted from the
`nextcloud/server` workflow templates (`lint-php.yml`,
`phpunit-sqlite.yml`, `playwright.yml`) — copied into
`.github/workflows/` (see §5).

**Architectural difference from the original plan:** the app no longer
uses Nextcloud Tables. The per-user import queue is a JSON blob stored in
`IConfig` (user value `queue`, app id `grocycompanion`) via
`lib/Service/QueueService.php`. There is no auto-import — the user
previews and explicitly imports. The "seed a Tables table" step from the
old plan is replaced by the app's own queue endpoint, and Grocy reference
data (products/units/locations/API key) is seeded by
`ci/seed-grocy.sh` (§5.3).

---

## 2. The test pyramid, implemented

Limits: `MAX_ROWS` = 500 queue rows, `MAX_CELL_LENGTH` = 500 chars per
cell, row id ≤ 64 chars. Row ids are stable client-generated UUIDs;
the UI refers to rows by their position in the queue (row 1, row 2, …).

### L0 — Static checks (seconds, no runtime)

| Check | Command |
|---|---|
| `php -l` over every PHP file | `make lint` |
| JS gate: `npm ci && npm run build` (no eslint is configured; a clean Vite build is the JS check) | `make build` / CI `lint.yml` js job |
| Package layout (app-store entry names, no dev files leaked) | `make verify` |

**Result:** `php -l: all files clean` · build clean · verify OK.

### L1 — Unit tests (no server, no network)

Dual-runner design: the scenario code lives in standalone
`tests/*Test.php` files as plain `test_*()` functions with tiny `t_*`
assertion helpers in `tests/bootstrap.php`. When
`GROCYCOMPANION_PHPUNIT` is defined (by `tests/phpunit-bootstrap.php`),
those helpers delegate to `\PHPUnit\Framework\Assert::*`, and thin
PHPUnit classes in `tests/Unit/` run the same scenario files:

```
tests/
  run.php            # no-composer entry: php tests/run.php
  bootstrap.php      # loads the pure pipeline classes + t_* helpers
  fixtures.php       # shared scenario data
  DecimalTest.php    # bcmath exact decimal arithmetic
  ExactJsonTest.php  # string-aware number quoting before json_decode
  PipelineTest.php   # RowPipeline + Importer: validation, fill-down,
                     # unit/location matching, notes, dry-run, progress
  QueueTest.php      # QueueService: JSON blob contract, 500-row / 500-char
                     # / 64-char limits, per-user isolation
  ConfigTest.php     # ConfigService against the IConfig v30–v35 contract
  OverviewTest.php   # GrocyOverview: product count, expired products,
                     # chores due (Grocy's own next-due times, the manual
                     # sentinel), product lots (sort, "not in stock",
                     # name matching)
  IConfigStub.php    # no-composer fallback IConfig
  Unit/              # thin PHPUnit wrappers (Decimal/ExactJson/Pipeline/
                     # Queue/Config/Overview)
```

OCP types resolve through the `nextcloud/ocp` static-analysis package
(`^34.0`, `composer.json` `autoload-dev` maps `OCP\` to it); PHPUnit is
pinned to a PHP 8.1 platform (NC 30 compatibility).

**Run:** `make test` (426 assertions) · `composer run test:unit`
(PHUnit: 8 tests, 450 assertions). Both run the identical code.

### L2 — Integration tests (in-process, real Nextcloud server)

PHPUnit booting the real server: `tests/Integration/bootstrap.php`
discovers the server root (env `NC_SERVER_ROOT`, or by walking up until
`lib/base.php` + `3rdparty/autoload.php` are found). In-process gotchas
handled by the bootstrap and `IntegrationTestCase`:

- nothing may print before `lib/base.php` loads;
- the NC global exception handler swallows uncaught exceptions, so
  controller calls are wrapped in try/catch and rethrown;
- the app must be `loadApp()`-ed before `Router->loadRoutes()`
  (13 routes, all asserted in `AppBootTest`);
- the real `OC\AppFramework\Http\Request` is injected by swapping the
  private `Controller::$request` via reflection;
- scratch users are created with `IUserManager::createUser()` and
  deleted after the test; initial state is seeded through the
  server-level `OCP\IInitialStateService` and reset by reflection;
- if no server root is found the suite skips itself
  (`GI_SERVER_AVAILABLE`).

```
tests/Integration/
  bootstrap.php            # server-root discovery + lib/base.php load
  IntegrationTestCase.php  # request injection, scratch users, skip guard
  AppBootTest.php          # boot + all 13 routes registered
  PageInitialStateTest.php # initial state per screen: view
                           # (overview/import), config (masked key),
                           # navUrls, settingsUrl; queue only on the
                           # Bulk import screen
  SettingsControllerTest.php  # getConfig / saveConfig round-trip,
                           # per-user isolation, key masking
  QueueControllerTest.php  # rows GET/POST contract, limits, bad payloads
  ReferencePreviewTest.php # Grocy reference fetch + preview with a
                           # stubbed client
```

**Run:** `make nc-test-integration` (copies `tests/` + `vendor/` +
configs into the running `grocy-nc` container and runs
`phpunit -c phpunit-integration.xml` inside it) → **27 tests, 139
assertions**.

### L3 — Functional tests (host-side, real HTTP, real Grocy)

No Nextcloud boot on the host: plain `php-curl` against the running
stack. `tests/Functional/bootstrap.php` defines
env-overridable `GI_FUNCTIONAL_*` constants (defaults match the local
stack and CI): base `http://localhost:8080`, admin /
`grocy-test-2026`, app-side Grocy URL `http://grocy`, host-side
verify `http://localhost:8090`, seeded key. A `/status.php` probe
skips the suite when the stack is down.

`FunctionalTestCase` gives each test a fresh login (tempnam cookie
jar) and pins the HTTP contracts:

- NC34 login: token from `data-requesttoken` on `<head>` (XOR-encrypted
  `value:secret`); the POST needs an **Origin header** (rejected
  empty/untrusted); success → `303 /apps/dashboard/`, failure →
  `303 /login?direct=1&user=…`;
- token-less POST to a protected endpoint → **412**
  `{"message":"CSRF check failed"}`;
- unauthenticated request → **401**
  `{"message":"Current user is not logged in"}`;
- config GET/POST returns only `{grocy_base_url, has_api_key}` —
  never the raw key; an empty submitted key keeps the stored one.

One caveat: per-user app state (queue, config) is shared across test
methods within one run, so tests assert "unchanged", never "empty".

```
tests/Functional/
  bootstrap.php          # GI_FUNCTIONAL_* constants + skip guard
  FunctionalTestCase.php # http() / grocy() / setQueue() / reference() /
                         # tokenFromHtml() helpers
  SessionAuthTest.php    # login flow, CSRF 412, unauthenticated 401
  ConfigHttpTest.php     # config round-trip, masking, isolation
  QueueHttpTest.php      # queue contract: ok / not-a-list / 501 rows
  ImportHttpTest.php     # preview (message, requests, masked key),
                         # import (Grocy-side stock verified via its own
                         # REST API), failure path (no write, precise
                         # per-row reasons), progress document lifecycle
  OverviewHttpTest.php   # GET /overview + GET /product against the
                         # seeded stack, cross-checked against Grocy's
                         # own REST API (products / stock / chores /
                         # entries); "not in stock", unknown name,
                         # missing name, missing configuration
```

**Run:** `make nc-test-functional` → **26 tests, 566 assertions**.

### L4 — Playwright E2E (real browser)

`playwright.config.ts` + `tests/playwright/e2e/` — 34 tests, driven
against the live stack:

```
tests/playwright/e2e/
  helpers.ts     # stack probe/skip, NC34 login, app-API state reset
                 # (page.request + head[data-requesttoken]), Grocy-side
                 # verification
  settings.spec.ts  # (2) stored URL shown, key masked; save shows
                 #   "Saved.", key still masked after reload
  overview.spec.ts  # (7) metric cards match the /overview API; the
                 #   seeded counts (4 products, 1 expired, 2 chores
                 #   due); sidebar switching between the two screens;
                 #   needs-config state; search autocomplete + the lot
                 #   listing (amount + stock unit, purchase and
                 #   best-before dates); "not in stock"; the result
                 #   updates immediately as the query changes
  app-page.spec.ts  # (10) grid renders; needs-config block + "Open
                 #   settings" link; typeahead from 3 chars + ENTER
                 #   commit; exact product auto-fills unit + appends a
                 #   row; autosave + restore on reload; backspacing the
                 #   only character on the last row keeps focus in the
                 #   field (product, location, multi-row variants); the
                 #   third character updates the value AND opens the
                 #   dropdown (per keystroke); fully-empty row deleted
                 #   once focus leaves it
  meal-plan.spec.ts # (6) view tabs + the product boxes; the seeded
                 #   plan's needs (including the shopping-list counts);
                 #   the rows open to the plan entries and the stock
                 #   lots; the whole box header is the discloser (a
                 #   click anywhere toggles it); the mini tables
                 #   restack vertically on narrow screens; the sidebar
                 #   switches between the four screens; needs-config
                 #   state
  shortfall.spec.ts # (3) the table lists what the cart would write
                 #   (one row per group — product, amount, note,
                 #   action); the cart button writes the additions and
                 #   re-fetches the table (the written groups read as
                 #   updates; the second press duplicates nothing); the
                 #   sidebar links to the screen below Meal plan
  import.spec.ts    # (5) preview: plan, masked requests (POST Grocy +
                 #   DELETE queue row), writes nothing; a row without a
                 #   note falls back to "<qty> <unit>" and a duplicate
                 #   (product, location, note) gets " (2)"; preview
                 #   right after typing flushes the debounced autosave
                 #   and plans the typed rows; import: stock lands in
                 #   Grocy, rows leave the queue; validation failure:
                 #   problems listed, nothing imported
```

Config: `workers: 1, fullyParallel: false` (one shared admin user
whose server state is reset per test via `resetUserState()` in
`beforeEach`), `waitUntil: 'load'` always (NC keep-alive long-polling
never settles `networkidle`), `retries: 1` in CI, HTML reporter +
traces on failure. The login helper also dismisses the first-run
wizard when it is shown: a fresh instance shows it (an opaque modal)
on the user's first page render, where it intercepts every pointer
event; the dismissal is stored server-side per user, so it happens at
most once per user.

The suite found and drove the fix of a real front-end bug (§5): the
RowGrid column **index vs. name** defect, deployed as 1.1.1 + 1.1.2.
The 1.1.3 regression tests (backspace focus, third-character typing)
were added after two user-reported bugs that did not reproduce in the
local headless Chromium — see §5.

**Run locally:** `make nc-up && make grocy-up` (seed Grocy with
`ci/seed-grocy.sh`), then:
`npx playwright test` (with `GI_E2E_CHROMIUM=/usr/bin/chromium-browser`
on hosts where Playwright's own browser download is unreachable; on CI
the stock `npx playwright install --with-deps chromium` works) →
**23 passed**.

### L5 — CI (GitHub Actions, NC 30–35 matrix)

Three workflows in `.github/workflows/`, adapted from the
`nextcloud/server` templates (pinned action SHAs,
`permissions: contents: read`, `persist-credentials: false`,
concurrency groups, `on: pull_request` + push `main`):

**5.1 `lint.yml`** — L0. PHP `make lint` on a PHP 8.1/8.3 matrix (the
app's `info.xml` range), plus a JS job (`npm ci && npm run build`).

**5.2 `phpunit-sqlite.yml`** — L1+L2+L3 on an NC **30–35 matrix**
(`fail-fast: false`), two service containers per leg:

- `nextcloud`: `docker.io/nextcloud:<nc>` with the entrypoint's
  auto-install env (`NEXTCLOUD_ADMIN_USER` /
  `NEXTCLOUD_ADMIN_PASSWORD` / `SQLITE_DATABASE=owncloud.db` — the
  SQLITE var is what actually triggers the install), port 8080;
- `grocy`: `lscr.io/linuxserver/grocy:latest`, port 8090, seeded by
  `ci/seed-grocy.sh` before anything runs.

Both services share the Actions network, so the Nextcloud container
reaches Grocy by service name — `http://grocy` — exactly like the
local `grocy-net` stack. Host PHP 8.3 + composer; `make package` →
`docker cp` tarball → extract into `apps/` → `occ app:enable` → copy
test tooling (`tests/` is excluded from the package). In-container:
unit + integration. Host: functional. The suite defaults already match
this layout (localhost:8080 / localhost:8090 / admin /
`grocy-test-2026` / the seeded key), so **no env overrides are needed
in the workflow**.

**5.3 Grocy seeding — `ci/seed-grocy.sh` + `ci/grocy-bootstrap.php`.**
A fresh Grocy container must be seeded before any suite can run:

1. Wait for the login page to answer.
2. In-container bootstrap (`ci/grocy-bootstrap.php`): run the schema
   migrations and install the fixed test API key. **Gotcha:** a fresh
   container never reaches grocy's PHP root route — nginx serves the
   SPA for `/` directly — so the DB stays empty until something
   triggers `DatabaseMigrationService::MigrateDatabase()`; the
   bootstrap is that trigger (defines `GROCY_DATAPATH`, loads
   `packages/autoload.php` + the two config files).
3. Hand the DB back to the app user: the bootstrap runs as root, the
   web app as the image user (uid 911) — without
   `chown --reference=/config/data/config.php grocy.db` every API
   write fails with "attempt to write a readonly database".
4. REST seed (idempotent by name, dynamic ids from
   `created_object_id`): units `g kg ml l pcs`; locations `Freezer`
   (is_freezer) + `Pantry` (Fridge ships built-in); products
   Apple/Milk/Butter/Egg — note `qu_id_purchase` is NOT NULL, so the
   full unit set is required; QU conversions kg→g (Apple) and l→ml
   (Milk) — grocy **auto-creates the inverse**, seeding it would fail;
   stock lots via `/api/stock/products/{id}/add` (Apple: one lot 14
   days past its best-before date + one fresh lot 90 days ahead; Milk:
   one fresh lot 30 days ahead; Egg deliberately gets **no** stock —
   the Overview search's "not in stock" state); chores via
   `/api/objects/chores` (Grocy 4.7 schema: `period_type` /
   `period_days` / `period_interval` / `start_date`,
   `track_date_only: 1`) — "Water the plants" due today, "Change bed
   linen" overdue, "Clean the oven" not due yet, "Service the car"
   manually tracked (never due).

   Fresh state after seeding (identical to the local stack, verified
   on a throwaway container): units Piece(2)/Pack(3)/g(4)/kg(5)/ml(6)/
   l(7)/pcs(8); locations Fridge(2)/Freezer(3)/Pantry(4); products
   Apple(1)/Milk(2)/Butter(3)/Egg(4); conversions 1–4; stock: Apple
   3000 g (earliest best-before 14 days ago), Milk 750 ml (30 days
   ahead); 4 active chores; API key
   `1c7ff45ddc8c3661735bd201787fa0c09acf043420392801`.

**5.4 `playwright.yml`** — L4, same service stack on the NC 30–35
matrix, Node 22: `make package` (npm ci + build), seed Grocy,
`npx playwright install --with-deps chromium`, deploy the app,
`npx playwright test`; on failure the `test-results/` directory
(traces, screenshots, error context) is uploaded as an artifact.

**Not a test workflow:** `release.yml` — the fourth workflow file —
runs no test layer: on a `v*` tag push — or a manual dispatch with the
tag as an input — it packages the app (`make verify`) and publishes the
GitHub release carrying the tarball (Development.md → Packaging and
checks).

**Result (2026-11-19, local stack NC 34.0.6 + Grocy 4.7.1, app 1.2.6):**

| Layer | Suite | Result |
|---|---|---|
| L0 | `make lint` | all files clean |
| L1 | `make test` | 426/426 assertions |
| L1 | PHPUnit Unit (`phpunit.xml`) | 8 tests, 450 assertions |
| L2 | Integration, in-container (`phpunit-integration.xml`) | 27 tests, 139 assertions |
| L3 | Functional, host (`phpunit-functional.xml`) | 26 tests, 566 assertions |
| L4 | Playwright E2E | 30 passed (11.3 min) |
| L5 | Workflows | YAML-valid; seeding + NC auto-install verified on fresh containers |

---

## 3. Contracts the tests pin

Behavioural contracts that the suites treat as frozen (a change is a
breaking change until the tests are updated on purpose):

**HTTP/auth** — login 303 → `/apps/dashboard/` (POST needs Origin);
token-less POST → 412 `CSRF check failed`; unauthenticated → 401
`Current user is not logged in`; pretty URLs and `/index.php/apps/…`
both work.

**Messages** — setup error: reference path → `Configure the Grocy base
URL and API key first.`; preview/import → `Incomplete configuration:
Grocy base URL. Please configure the app first (app page or Personal
settings → Grocy companion).` Preview ok →
`Ready: N row(s) would be imported into Grocy%s. No changes were made.`
with `%s = " and the rows would be removed from the queue"` when
"delete imported rows" is on. Import ok → `Done: imported N row(s) into
Grocy and removed them from the queue.` Grocy note format:
`{qty} {unit} {row note}`.

**Request documents** — a preview with delete-on-success renders **two
documents per row**: the POST (Grocy URL, masked `GROCY-API-KEY`,
`Content-Type`, JSON body) and a DELETE (`url: null`,
`target: queue row <n>` (the row's position in the queue), note
`The row is removed from the import
queue (stored per user on this server).`). The API key is masked as a
4-char prefix + `…(masked)` (`****` when ≤ 4 chars) and never appears
raw in any response or page.

**Progress document** — `{started, total, status, finished, message,
items: [{row_id, product_id, product_name, plan_line, body_json, state,
message}]}`; a validation-failed run does **not** reset a finished
progress document.

**Front end** — grid `.grocycompanion__grid[role=grid]`; typeahead opens
from 3 characters (exact/prefix/substring scoring, max 8 options),
ENTER commits the highlighted match, Tab commits the top match and
moves focus, Esc/blur dismisses; an exact product name on the last
non-empty row auto-fills an empty unit from `qu_id_consume` (location
stays empty — `default_consume_location_id` is null); the last row
gaining data appends a fresh empty row; fully-empty non-last rows are
deleted **once focus has left the row** (a row the user is still
focused in is never deleted out from under the cursor — that is what
lost focus; the last row is never deleted at all). Autosave is
debounced (600 ms) with a `beforeunload` keep-alive flush; save state
shows Saving…/Saved/Save failed.

---

## 4. How to run everything

```bash
# L0 — always
make lint                     # php -l over the app
make verify                   # package layout

# L1 — always
make test                     # standalone runner → 426 assertions
composer run test:unit        # PHPUnit, no server

# L2/L3/L4 — need the local stack
make nc-up                    # podman Nextcloud 34 (sqlite), port 8080
make grocy-up                 # real Grocy on grocy-net, port 8090
ci/seed-grocy.sh              # seed Grocy (idempotent)
make nc-deploy                # ship the current package into the stack;
                              # bumps the theming cachebuster so browsers
                              # refetch — no version bump needed (the
                              # version bump belongs to releases)
make nc-test-integration      # L2 in-container
make nc-test-functional       # L3 host-side
npx playwright test           # L4
#   (add GI_E2E_CHROMIUM=/usr/bin/chromium-browser where the
#    Playwright browser download is unreachable)

# L5 — CI
# .github/workflows/{lint,phpunit-sqlite,playwright}.yml run on every
# pull request and on push to main; NC 30–35 matrix.
# release.yml runs no tests — on a v* tag push it packages the app and
# publishes the GitHub release (Development.md → Packaging and checks).
```

## 5. Bugs the suite found

- **RowGrid column index vs. name** (found by L4, fixed in 1.1.1/1.1.2):
  the grid template passed the column **index** to the cell handlers
  while `setCellValue` / `candidatePool` expect the column **name** —
  typed values landed in `row[0]` and were lost on autosave. A second
  defect in the same area: the typeahead listbox `v-if` still compared
  `typeahead.col === <index>` after the state carried the name, so the
  dropdown state was set but never rendered. Pinned by
  `app-page.spec.ts` (typeahead commit, autosave/restore) and
  `import.spec.ts` (preview of a typed row).
- **E2E expectation fixes** (app behaviour was correct, tests were not):
  the preview message carries the removal clause when "delete imported
  rows" is checked (default on); row ids display as their first 8
  characters; a preview with delete-on-success renders two request
  documents (POST + DELETE).
- **Fresh-Grocy boot** (found while building L5): a fresh container's
  API 500s because the SPA never triggers the migration route — solved
  by `ci/grocy-bootstrap.php` (§5.3); and the root-bootstrap
  ownership gotcha (readonly database) solved by the `chown
  --reference` step.
- **Backspace lost focus on the last row** (user-reported, fixed in
  1.1.3): typing the first character of the last (empty) row appends a
  fresh row below, so backspacing that character made the row
  entirely empty *and* non-last — `maintain()` then spliced the row
  out from under the focused cell and re-focused through the
  `cellInputs` `:ref` registry, whose slots shift when a keyed row
  slides: the removed row's ref cleanup and the sliding row's
  re-registration are an order-dependent race (worked in the local
  headless Chromium, lost focus elsewhere). The fix deletes an
  empty non-last row only when focus has LEFT it (blur path), tracks
  the focused cell by the row's stable UUID instead of its index
  (closures go stale after a row slide), and re-focuses by DOM lookup
  (`data-row-id` on the row + column position) instead of the ref
  registry. Pinned by the three backspace regression tests in
  `app-page.spec.ts`.
- **Hang at the third character of typeahead fields** (user-reported,
  fixed in 1.1.3): the only new work when the query starts (three
  characters) was the `matchesFor` sort, whose tie-break called
  `String.prototype.localeCompare` — the first `Intl` call in a fresh
  page initialises ICU on the main thread (the cost varies per
  platform and device), stalling the flush that renders both the
  typed character and the dropdown, so "no further characters appear
  until the dropdown does". The fix removes Intl from that path
  entirely: candidates are lowercased once and the tie-break is a
  byte-wise comparison (`bytewise()`). Pinned by the third-character
  keystroke test in `app-page.spec.ts`.
- **Preview right after typing planned the previously saved queue**
  (user-reported, fixed in 1.3.6): the preview (and the import) build
  their plan from the queue as the server has it, while the grid's
  autosave is debounced (~0.6 s) — pressing "Preview requests" inside
  that window read the previously saved queue, so the plan showed the
  saved rows and not the ones just typed; leaving the page and coming
  back "fixed" it (the unload flush had saved the draft by then). The
  preview and the import now flush the pending autosave (and await any
  save already in flight) before reading the queue server-side; the
  saves are chained so they reach the server in the order the grid made
  them, and a failed flush surfaces as an error instead of a stale
  plan. Pinned by `import.spec.ts` (preview right after typing).

## 6. Verification notes

- `nextcloud/server` master (checked 2026-11-17): `lint-php.yml`,
  `phpunit-sqlite.yml`, `playwright.yml` templates (action SHAs pinned
  from them: `actions/checkout@v7.0.1`,
  `shivammathur/setup-php@2.40.0`, `actions/setup-node@v7.1.0`,
  `actions/upload-artifact@v7.0.2`).
- NC34 auto-install via the entrypoint env was verified on a fresh
  `nextcloud:34` container: installed in ~32 s, `status.php` reports
  `"installed":true`, and the session-bound login flow (Origin +
  `data-requesttoken`) redirects to `/apps/dashboard/`.
- Grocy seeding verified on a fresh `lscr.io/linuxserver/grocy:latest`
  container: final state byte-identical to the local stack (ids,
  names, factors); re-running the seed is a no-op.
- Local stack at the time of writing: `grocy-nc` (NC 34.0.6, sqlite,
  app 1.1.3 deployed), `grocy` (Grocy 4.7.1, seeded per §5.3).
