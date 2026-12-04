# Grocy companion (Nextcloud app) — Specification

Status: implemented (this document describes the behaviour and the
technical decisions of the shipped app).

The app lives at the root of this repository (app id
`grocycompanion`). The app was ported from a command-line tool that is
now **sunset** (no longer maintained); the app is the maintained
implementation, and the pipeline behaviour is stated in this document.
The few remaining CLI references are historical context.

Changes to the application should also result in this specification
to be updated appropriately, in order to keep a record of valuable
design and implementation decisions.  Updates to the spec should be
concise and concrete, generally aimed at describing the wish of the
developers rather than any implementation details (unless strictly
necessary).

## 1. Purpose

The app has three screens, reached from the app's sidebar:

- **Overview** (the main screen, route `/`): a read-only summary of the
  user's Grocy — the total number of products, the products that carry
  stock past their best-before date ("expired"), the chores whose next
  due date is today or in the past ("due"), and a product search that
  lists one product's stock lots (amount + stock unit, location,
  purchase date, best-before date) or says the product is not in stock
  (§4.1);
- **Meal plan** (route `/meal-plan`): a read-only shopping view over
  Grocy's meal plan — every product required by the meal plan's entries
  in the next 15 days (today through +14), with each product's
  remaining stock lots and the shortfall to shop for (§4.4);
- **Bulk import** (route `/bulk-import`): the import surface — the app
  keeps a per-user **import queue**, a grid of rows with five columns
  (`Product`, `Quantity`, `Unit`, `Location`, `Note`), and transfers
  those rows into a **Grocy** instance as stock entries (product lots):
  a one-way, batch, human-supervised import performed *inside*
  Nextcloud:
  - **(a) on-screen data entry:** the Bulk import screen shows the queue
    as a grid of text boxes — the user types rows directly, with
    typeahead for product names, units and locations (§4.2);
  - **(b) on-screen preview:** before anything is written, the page
    shows every request that would be sent (method, URL, headers with
    secrets masked, JSON body), derived from the queue's current
    contents;
  - **(c) direct import:** a button performs the requests to Grocy
    directly from Nextcloud, with the same stop-at-first-failure
    semantics.

The queue is the user's own: it is stored per user on the server
(`QueueService`, a JSON blob in an `IConfig` user value), autosaved as it
is edited, restored on every Bulk import page load, and — when the user
opts in — trimmed by the import itself. No other Nextcloud app is
involved.

Core properties:

- **Stock entries only.** The app never creates or modifies products,
  locations, or quantity units. Products must already exist in Grocy.
- **All-or-nothing.** Every row is validated before anything is written;
  any problem means *nothing* is imported and all problems are shown
  together.
- **Verifiable before committing.** The preview runs the full
  read/validate/prepare pipeline and writes nothing.
- **Optional queue behaviour.** Rows can be removed from the queue after
  a fully successful import.

## 2. Systems involved

| System | Role | Access |
|---|---|---|
| Nextcloud 30–35 | Host + storage of the queue and the per-user configuration | per-user `OCP\IConfig` values (app id `grocycompanion`) |
| Grocy (REST API) | Target for stock entries | API key sent in the `GROCY-API-KEY` header |

The CLI needed Nextcloud base URL + app password because it ran outside
the server; the app runs inside it, and the rows live in the app's own
queue, so there are no Nextcloud credentials in the loop at all (§3).

Grocy version requirement: **≥ 4.0** (the `quantity_unit_conversions_resolved`
entity). An older version is detected (404/400 on that endpoint) and the
run aborts with an actionable message.

## 3. Configuration

Nextcloud-native, **per user**, stored as user values of the app
(app id `grocycompanion`, via `OCP\IConfig`). There is no config file and
no admin-level configuration.

| Key | Meaning |
|---|---|
| `grocy_base_url` | e.g. `https://grocy.example.org/` (trailing slash tolerated, normalized) |
| `grocy_api_key` | Grocy API key (created in Grocy: settings → Manage API keys) |

(Storing the queue does not use a configuration key in the settings
sense: it is the app's own per-user data, the `queue` value, managed by
`QueueService` and the grid, §4.2.)

Rules:

- Missing values are a **setup error** reported before any network call,
  naming exactly what is missing (base URL / API key).
- **The raw API key is never sent to the client.** The settings form can
  only *set or replace* it: responses carry a boolean `has_api_key` flag,
  and saving an empty key keeps the previously stored one.
- The Grocy API key is sent only to the configured Grocy base URL.
- The five queue column titles remain part of the fixed contract
  (§5), not of the configuration.
- Saving the settings also deletes the legacy keys of the previous,
  Tables-based version (`table_id`, `auto_import`) so an upgrade does not
  leave dead values behind.

Settings are edited in **Settings → Personal settings → Grocy companion**
(a personal settings section registered via `OCP\Settings\IManager` in
`lib/AppInfo/Application.php`. The navigation entry is declared in
`info.xml` — `<navigations>` — the way current apps do it; the server
resolves the icon and route itself). The section/form classes implement
the `IIconSection`/`ISettings` interfaces — the abstract
`OCP\Settings\Section`/`Settings` base classes were removed from the
server, and the interface form is what NC 30–35 render. Initial state is
provided via `OCP\AppFramework\Services\IInitialState` (the removed
`OCP\Util::initialState()` is not used).

No screen has a **configuration form**: the Meal plan screen is
read-only (§4.4), the Bulk import screen is the queue/preview/import
surface (§4.2) and the Overview screen is read-only (§4.1). When a
value is missing, each screen shows a short message naming exactly
which value(s) are missing and linking to the settings page — the form
is never rendered in the app, but the Bulk import grid stays fully
usable (typeahead is disabled until the Grocy reference data can be
fetched, and the Overview and Meal plan screens show the
configuration-needed state instead of data).

**Settings page layout** — the section renders in the standard personal
settings structure: `NcSettingsSection` (name + description, the
server's `settings-section` styling: ≤900 px wide, proper margins),
then the two values as stacked full-width `NcTextField`s (one per line,
each with a short `helper-text` hint), and the save button with inline
feedback. The longer "where to find each value" onboarding lives in a
collapsed `<details>` block so the page stays compact.

## 4. User interface

The app (Vue 3, `@nextcloud/vue`) has three screens — **Overview** (the
default main screen), **Meal plan** (the next-15-days needs + stock
view) and **Bulk import** (the queue/preview/import surface) —
selected by the app's sidebar; none has a configuration form (§3).

**Page layout** — the Vue app mounts onto the core-provided `#content`
element (`app.mount('#content')` in `src/main.js`; the app template
outputs no static markup) and its root component is
`<NcContent app-name="grocycompanion">` wrapping `<NcAppNavigation>`
(the standard sidebar, with the three screen links) and
`<NcAppContent>` (the active screen) — the structure current
Nextcloud apps use. `NcContent` renders the standard `#content-vue`
white, rounded panel; `NcAppNavigation` renders the sidebar column;
`NcAppContent` renders the scrollable `main#app-content-vue` content
area. All routes render the same `main` template and the same bundle;
the server's initial state says which screen the route is (`view`:
`overview`, `meal_plan` or `import`) and carries the three sidebar
link URLs (`navUrls`). The panel/scroll styles ship inside the app's
own CSS (bundled from `@nextcloud/vue`), so the look is identical on
any supported server.

### 4.1 The Overview screen

A read-only summary of the user's Grocy, fetched from the app's own
`GET /overview` endpoint (NoCSRF — it fetches from Grocy but writes
nothing), in the shape:

```json
{"status": "ok", "today": "YYYY-MM-DD",
 "overview": {"products": {"total": 4, "in_stock": 3},
              "expired_products": {"total": 1, "items": […]},
              "due_chores": {"total": 2, "items": […]}}}
```

The screen renders:

- **Metric cards** — the number of products, with a second number
  for the products that carry stock right now (`in_stock`), the number of
  expired products, the number of chores due today or in the past
  (all three cards share the same plain number treatment — no color
  highlighting);
- **Expired products** — one line per product whose stock carries a
  best-before date that is today or in the past: name, the date, and
  the remaining amount in the product's stock unit;
- **Chores due** — one line per chore whose next due time (the value
  Grocy itself computes — schedule, last tracked time and reschedules,
  served by Grocy's `/api/chores`) is today or in the past: name, the
  due date, and "due today" or the days past it. Manually tracked
  chores (Grocy's `2999-12-31` sentinel) are never due.

The counting and date rules are pure PHP (`lib/Service/GrocyOverview.php`)
and are covered by the L1 scenario suite.

**Product search** — a search box under the metrics, autocompleting
against the product names of the user's Grocy (the same reference
payload the import grid uses). Every keystroke updates the view below
the box immediately:

- when the box's content equals an existing product name
  (case-insensitive), or the user picks a suggestion (mouse, **ENTER**,
  or **TAB** on the highlighted one), the product's **lots** appear,
  one row per lot in the Files-app table look: the amount with the
  lot's location underneath (gray), then the purchase date and the
  best-before date, right-aligned under the **Purchased** and
  **Expires** column headers — soonest to expire first (lots without a
  best-before date last);
- a product with no lots shows the message "<product> is not in
  stock.";
- anything that is not a full product name hides the result; a product
  name not in Grocy returns no result (the endpoint's `product` is
  `null`).

The listing comes from `GET /product?name=…` (NoCSRF, read-only), which
resolves the name against *active* products and reads that product's
lots from Grocy's `/api/stock/products/{id}/entries`. Results are cached
per product in the page, so re-typing a name shows its listing
instantly.

**Configuration needed** — while a Grocy value (base URL / API key) is
missing, the screen shows which value(s) are still missing and links to
the settings page ("Open settings", same-tab navigation). A **Refresh**
button re-fetches the summary; the header carries the fetch time and
the server's reference date.

### 4.2 The queue grid

The rows live in the app's own grid of text boxes (`RowGrid.vue`) with the
same five columns — `Product`, `Quantity`, `Unit`, `Location`, `Note` —
that the queue has always required:

- **One row at first, as many as needed.** The grid always holds at least
  one row; as the user types into the last row, a fresh empty row is added
  below it. A row that becomes entirely empty is deleted again — except
  the last row, which is kept as the place to keep typing.
- **Typeahead** on the product, unit and location fields. From three
  characters on, a dropdown of substring matches (case-insensitive)
  appears, most likely first (exact match, then prefix, then substring;
  ties by shorter name, then alphabetically; at most 8 candidates). The
  most likely choice is selectable by pressing **ENTER** or by **tabbing
  out** of the field into the next field; **ESC** or any other unfocusing
  of the text box dismisses the dropdown without committing. The unit
  candidates are product-aware: when the row's product matches a Grocy
  product, only the units that convert into that product's stock unit are
  offered (the reference endpoint supplies them per product); otherwise
  all of Grocy's unit names.
- **Product defaults.** When a product name that matches a Grocy product
  is entered into the very last (now non-empty) row, an empty unit field
  gains the product's default purchase unit and an empty location field
  its default storage area. Already-typed values are never overwritten,
  and the fill-down rule (§5) takes care of the other rows.
- **Keyboard navigation.** TAB / Shift-TAB walk the grid in row-major
  order: at the last field of a row, TAB jumps to the first field of the
  next row (adding one when the last row still holds data); at the first
  field, Shift-TAB jumps to the last field of the previous row. At the
  grid's edges the browser's default takes over, so the user can leave
  the grid. **Arrow-Down / Arrow-Up** move between rows in the same
  column (while a typeahead dropdown is open, the arrows move the
  highlighted candidate instead).
- **Autosave.** Every change is persisted to the server after a short
  pause (a debounced `POST /rows` with the grid's rows as a JSON array);
  on page unload a pending save is flushed with `keepalive` so the last
  keystrokes are not lost. The stored queue is restored on every page
  load (initial state + `GET /rows` refreshes after server-side removals).

The stored queue is a per-user JSON array of rows, each with a **stable
client-generated id** (UUID) and the five column values as strings:

```json
[{"id": "…", "product": "Mantequilla", "quantity": "460",
  "unit": "gramos", "location": "frigo principal", "note": "compra 1"}]
```

Limits: 500 rows, 500 characters per cell, 64 characters per row id
(`QueueService::save` rejects anything larger with a clear error). A
corrupt stored blob degrades to an empty queue instead of breaking the
page.

Endpoints (all under `/apps/grocycompanion/`):

| Route | Method | Purpose |
|---|---|---|
| `/` | GET | the Overview screen (template `main`, initial state `view: overview`) |
| `/meal-plan` | GET | the Meal plan screen (same template; initial state `view: meal_plan`) |
| `/bulk-import` | GET | the Bulk import screen (same template; initial state `view: import` + the stored queue) |
| `/overview` | GET | the Overview screen's Grocy summary (§4.1; NoCSRF — read-only) |
| `/product` | GET | the Overview screen's product search: one product's lots, or "not in stock", or `product: null` (§4.1; NoCSRF — read-only) |
| `/meal-plan-data` | GET | the Meal plan screen's Grocy summary (§4.4; NoCSRF — read-only) |
| `/reference` | GET | Grocy reference data for the typeahead: active products (id, name, default purchase unit, default storage area — the id keys the per-product unit pool), quantity-unit names, location names, and the per-product convertible unit names keyed by product id (NoCSRF — read-only) |
| `/rows` | GET | the user's stored queue rows (NoCSRF) |
| `/rows` | POST | replace the stored queue with the grid's rows (CSRF) |
| `/preview` | GET | on-screen dry run (§6.5) |
| `/import` | POST | live import (§6.5–6.6) |
| `/state` | GET | cheap flag-only poll: is an import in flight? (§4.3) |
| `/progress` | GET | live per-row progress of the import in flight (§4.3) |

### 4.3 Preview, import and self-healing

- **Auto-preview** — as soon as the page loads with a complete
  configuration, it runs the full pipeline (queue read, real Grocy
  reference fetch, full validation) and renders the result on screen
  (§7); nothing is written. The **"Preview requests"** button re-runs it.
  The preview honours the "delete imported rows" checkbox by *showing*
  the would-be removals without performing them.
- **Self-healing plan** — the plan is a snapshot, but reality (the queue)
  can change behind the page's back: an import in another tab or window,
  a back/forward-cache restore. The page re-syncs itself so the user never
  has to re-press "Preview requests" to see the truth:
  - The import request marks the user as "import in progress" on the
    server (`ImportState`, a per-user start timestamp). The marker is
    cleared only in the request's `finally` block — i.e. **after every
    Grocy POST and every queue-row removal is done** — and only if it
    still carries this import's own start timestamp (a concurrent import
    in another tab keeps its flag until *it* finishes). A marker older
    than 5 minutes is an orphan (the request died mid-import) and is
    removed. Every preview answer and the flag-only `GET /state`
    endpoint therefore carry `import_in_progress` / `last_import_at`.
  - If a preview finds an import in flight, the page shows a notice that
    the plan may be stale and *waits* — polling the cheap `GET /state`
    endpoint every 2 s (flag only: no queue read, no Grocy call, so the
    queue is never re-checked while the removals are still
    outstanding). Once the flag clears, the page runs exactly one full
    preview and replaces the plan with the up-to-date one (its answer
    re-checks the flag, so a freshly started import resumes the wait) and
    re-reads the queue so removed rows leave the grid.
  - When an import finishes, it announces `import-finished` on a
    `BroadcastChannel('grocycompanion-imports')`; every other open
    tab/window re-previews and re-reads the queue immediately.
  - On a back/forward-cache restore (`pageshow` with `persisted`) and
    when the tab returns to the foreground (`visibilitychange`), the page
    re-previews quietly.
- **Configuration-needed message** — shown on the Bulk import screen
  while a Grocy value (base URL / API key) is missing: it names exactly
  which value(s) are still missing and points to the settings page.
- **"Open settings"** — a plain link (same-tab navigation, rendered by
  `NcButton` with an `href` — no `window.open`) to
  **Settings → Personal settings → Grocy companion**; the preview action
  is hidden while a value is missing. There is no form on this page.
- **Getting-started steps** (what each value is and where to find it)
  live on the settings page, not on the app's screens.
- **Plan table** — one row per row to import: product, quantity, unit
  as entered, the product's stock unit (the unit the amount is
  expressed in), exact amount, location, note. Row ids are client-
  generated UUIDs and are shown shortened (first 8 characters) with the
  full id in a tooltip.
- **Request blocks** — every request that would be sent (or was sent):
  method, URL (for removals: the target queue row), headers with the API
  key masked (`abcd…(masked)`), and the JSON body.
- **"Delete imported rows after a successful import"** checkbox
  (**checked by default**) + **"Import into Grocy (N rows)"** button —
  the live run (§6.5–6.6). When unchecked, the import writes the stock
  entries but the queue rows are left untouched; rows are only removed
  after a fully successful import with the box ticked.
- **Live per-row progress** — clicking "Import into Grocy" keeps the
  import a *single server-side request* with one serial execution loop
  (unchanged: one plan, requests one after another, stop at the first
  failure, removals only after every POST succeeded), but while it runs
  the server publishes a per-row progress document and the page polls it
  every ~0.6 s (`GET /progress` — no queue read, no Grocy call) and
  renders it exactly as "preview requests" mode prints, one row at a
  time: a progress bar plus each row's plan line gaining a check mark as
  it succeeds — `pending → importing → imported ✓ → deleting →
  deleted ✓`, or `✗` + the reason on `import_failed` / `delete_failed`
  (and the JSON body each request sends, in a collapsible section). The
  final summary comes from the import request's own answer; other open
  tabs keep waiting on the flag-only `GET /state` as above.
- **Result log** — per-row import progress, removal lines, and the final
  summary; on a mid-run failure the list of rows already imported.
- **Status banner** — the outcome in one line, coloured by status
  (success / warning / error), plus any warnings (e.g. the
  amount-decimals fallback).

There are no command-line flags; for reference, the app's actions correspond to the modes of the original (sunset) CLI:

| CLI | App |
|---|---|
| (none) | "Import into Grocy" button (no removal) |
| `--dry-run` | "Preview requests" button |
| `--delete-imported` | the "Delete imported rows" checkbox, combined with either |

### 4.4 The Meal plan screen

A read-only shopping view over Grocy's meal plan, fetched from the
app's own `GET /meal-plan-data` endpoint (NoCSRF — it fetches from
Grocy but writes nothing), in the shape:

```json
{"status": "ok", "today": "YYYY-MM-DD", "window_end": "YYYY-MM-DD",
 "meal_plan": {"window_days": 15, "window_end": "YYYY-MM-DD",
               "products_total": 3, "products_with_shortfall": 2,
               "products": [{
                 "id": "2", "name": "Milk", "stock_unit": "ml",
                 "needed": "1500", "available": "750", "short": "750",
                 "entries": [{"day": "YYYY-MM-DD",
                              "source": "Oat porridge (2 servings)",
                              "note": "…", "amount": "1000",
                               "unit": "ml", "converted": true}],
                 "lots": [{"amount": "750", "unit": "ml",
                           "location": "Fridge",
                           "purchased_date": "YYYY-MM-DD",
                           "best_before_date": "YYYY-MM-DD"}]}]}}
```

**The window** — the entries whose `day` is today through today + 14
(15 days, both ends inclusive) contribute; plain `Y-m-d` comparison.

**The per-product needs** (pure PHP, `lib/Service/MealPlan.php`,
covered by the L1 scenario suite):

- a `product` entry contributes its `product_amount`, which is in the
  entry's own unit (`product_qu_id`; a null unit means the stock unit)
  and is converted into the product's stock unit through the same
  resolved-conversions view as the recipe positions;
- a `recipe` entry expands the recipe's positions: each position's
  amount (in the position's own unit) is scaled by
  `recipe_servings / base_servings` (the recipe's `base_servings`,
  non-positive values degrade to 1), nested recipes (`recipes_nestings`)
  contribute their positions scaled by
  `nesting servings / child base_servings` (recursion with a cycle
  guard), positions with `round_up` are ceiled, then every entry amount
  is converted into the product's stock unit through the
  resolved-conversions view and quantized half-up to the instance's
  `stock_decimal_places_amounts` (the same preference the import
  pipeline reads); amounts are exact decimals (bcmath) — the same
  guarantee as the import pipeline;
- a recipe position or a product entry whose unit has no conversion
  into the product's stock unit is not an error (such positions exist
  in real data — a conversion removed after the position was created,
  or data predating Grocy's conversion check): its entry
  keeps the amount in its own unit, carries
  `converted: false`, is not counted in the product's `needed` (and so
  not in its `short`), and the screen shows it as an informational line
  naming the product and the missing conversion;
- entries marked `done` (the meal was consumed) are skipped; `note`
  entries carry no product; entries that reference an unknown product,
  an unknown recipe, or a zero/missing amount are skipped; Grocy's
  auto-generated `mealplan-day` / `mealplan-week` pseudo-recipes are
  skipped (they mirror the plan itself — counting them would double
  it);
- the expansion uses the raw `recipes_pos` positions, **not**
  `recipes_pos_resolved`: the resolved view scales by the recipe's own
  `desired_servings` (a UI state the API-created entries do not
  update) and reports amounts in the position's unit, so it cannot
  answer "what does this entry need at *these* servings".

Each product's document carries: the per-entry contributions
(`entries`, each with `day`, `source` — "Meal plan" for direct entries,
the recipe name plus the entry's servings for recipe entries — `note`,
`amount`, the unit the amount is expressed in (`unit` — the stock unit
when `converted` is true, the position's own unit otherwise) and
`converted` (false for an unconvertible position, which is not counted
in `needed`) — sorted by day), and the stock side (`lots`: the product's
remaining lots in its stock unit, soonest to expire first, the same rule
and order as the Overview product search; `available`: their sum;
`short`: `needed − available`, floored at 0 — the amount to shop for).
Products are sorted for shopping: the larger shortfall first, then the
larger need, then the name.

**The screen** renders:

- **Metric cards** — the number of products needed in the window
  (`products_total`) and the number that stock does not cover
  (`products_with_shortfall` — the "to shop for" count);
- **One section per needed product** — the name, the numbers in one
  line (need / have / short, each with the stock unit, the shortfall
  highlighted), then two columns: "Needed from the plan" (one line per
  entry: day, source, note, amount with its unit — the stock unit when
  the entry is converted, the entry's own unit otherwise; an
  unconverted entry carries the informational line under it) and
  "In stock"
  (one multi-line row per lot — the amount and its storage location on
  the first line, the purchase and best-before dates on the second —
  or "not in stock"). The columns stack vertically on narrow screens;
  the entry text wraps instead of overflowing its column;
- a plan with nothing in the window shows an empty-state line naming
  the window.

**Configuration needed** — while a Grocy value (base URL / API key) is
missing, the screen shows which value(s) are still missing and links
to the settings page ("Open settings", same-tab navigation). A
**Refresh** button re-fetches the document; the header carries the
fetch time and the window (today through `window_end`).

## 5. Input: the queue rows

The five titles (`Product`, `Quantity`, `Unit`, `Location`, `Note`)
are the fixed shape of a queue row — part of the contract, not of the
configuration. The grid's rows are already keyed by column (there is
no table-column mapping), so the pipeline's entry point is
`RowPipeline::fillDown()` applied to the stored queue rows:

- **fill-down** of the first four columns (the note is exempt);
- **skipping** of completely empty rows (counted as `skipped_empty`,
  never materialized) — the grid keeps one empty row at the end as the
  place to keep typing, and that is the row that gets skipped;
- **stable row ids** — each row carries the client-generated UUID it had
  when it was typed, so the import can remove exactly the imported rows
  by id even if other rows were added or removed in the meantime.

## 6. Import pipeline

The run proceeds in fixed stages; each stage's output is the next
stage's input. The stages have one strict, fixed semantics: every check
runs on every row before the first write, exact decimal arithmetic
throughout, half-up rounding to the user's
`stock_decimal_places_amounts`, note-uniqueness per run, stop at the
first failure with the list of rows already imported, and the
all-or-nothing guarantee extends to the queue.

### 6.1 Fetch

1. Queue rows from the per-user store (`QueueService::rows`), then
   `RowPipeline::fillDown`.
2. Reference data from Grocy over HTTP: products, locations, quantity
   units, resolved quantity-unit conversions, and the amount-decimals
   preference (default 4 with a visible warning when the endpoint is
   unavailable).

All fetch failures (Grocy unreachable, authentication rejected,
unexpected response, older Grocy) abort the run before anything else
happens and are reported as a `setup_error` (§8).

### 6.2 Per-row validation

Every non-empty row must pass every check; all
failures are collected and shown together, each attributed to its row
(product exact name against *active* products, sub-product guard,
numeric quantity > 0 with decimal-comma/thousands-separator text
tolerated, unit resolvable via the product's resolved conversions,
location matching exactly one existing location by case-insensitive
substring). On validation failure nothing is imported and the result is
`validation_failed` with the per-row errors (§7).

### 6.3 Preparation

Amount in the product's stock unit rounded half-up
to the user's decimal places; `transaction_type` always `purchase`;
location id from §6.2; `stock_label_type` from the product's own
`default_stock_label_type`; note = `<quantity as entered> <unit as
entered>` plus the `note` value when present, made unique per run
(` (2)`, ` (3)`, …). The JSON body is built so the amount stays an exact
decimal literal (a number, never a string, never a float artefact).

### 6.4 Unit conversion

Only conversions whose target is the product's stock
unit; exact (case-insensitive) name/plural match first, then lenient
trailing-`s` match; conflicting factors → ambiguous-unit error; no match
→ error listing the convertible units. Grocy's resolved-conversions
view is the source of truth (requires Grocy ≥ 4.0).

The view's rows are also exactly what makes the *identity* case work:
`quantity_unit_conversions_resolved` always contains a
stock-unit → stock-unit row with factor `1.0` for **every** product
(the `product_conversions` CTE adds `SELECT id, qu_id_stock,
qu_id_stock, 1.0 FROM products`), so a row whose unit *is* the product's
stock unit (g → g, pcs → pcs) resolves through that identity row and
validates with factor 1 — no special-casing in the app. (Verified
against the grocy/grocy `migrations/0232.sql` view definition.)

### 6.5 Import (or preview)

In queue order, `POST
/api/stock/products/{productId}/add` with `amount`,
`transaction_type`, `location_id`, `stock_label_type`, `note`. A rejected
or failed request stops the run, names the row, lists the rows already
imported, and is reported as `import_failed` (§8). `best_before_date` is
intentionally **not** sent. The preview performs the same
pipeline but renders the requests instead of sending them.

The Grocy response contract (verified against
`grocy/grocy` `controllers/Api/StockApiController.php` +
`BaseApiController.php`) is:

- **success: HTTP 200** with a JSON **array** of the created transaction
  rows (`ApiResponse()` never sets a status, so Slim's default 200 is
  returned — it is *not* a 201);
- **failure: HTTP 400** (the `GenericErrorResponse` default) with
  `{"error_message": "…"}`.

The app rejects a response when the status is not 200 **or** the body
carries an `error_message`; the failure message surfaces the Grocy
`error_message` verbatim (`Grocy rejected row #… (Product): HTTP 400 — …`).
The API prefix is `/api/` — Grocy's routes are registered under
`$app->group('/api', …)`; there is **no** `/api/v1/` segment.

### 6.6 Optional queue-row removal

Only when the user checked "delete imported rows"
and only after *every* import succeeded: each imported row is removed
from the user's queue by its stable id, in order; a failed removal stops
the run with an explicit warning that the row is still in the queue and
a re-run would import it again (`delete_failed`). Removals never happen
when any import failed.

## 7. On-screen reporting (replaces stdout/stderr)

Everything the CLI narrates is rendered on the Bulk import screen:

- **Status banner** — one line: what happened (ready / done / validation
  failed / setup error / import failed / delete failed), coloured by
  severity, plus non-fatal warnings (e.g. the amount-decimals fallback).
- **Counts** — queue rows found, empty rows skipped, active products,
  locations, quantity units, configured amount decimals (shown in the
  plan header).
- **Validation report** (on failure) — every failing row with its
  precise reason, before any write.
- **Plan** — one line per row (product, amount, location, note), as a
  table.
- **Requests** — each would-be (or sent) request with headers (secrets
  masked) and the JSON body, exactly as the CLI prints them in dry-run.
- **Live progress / result log** — while the import request is in
  flight the page shows a progress bar and each row's plan line gaining
  a check mark (`imported` ✓, then `removed` ✓) or a cross with the
  reason, one row at a time (polling `GET /progress`); once the request
  answers, the per-row result log (import lines, removal lines, final
  summary) is shown; on a mid-run failure the list of rows already
  imported is called out.

**Secrets** are never rendered in full: the only credential that ever
appears in a request block is the Grocy API key, and it is shown as a
short prefix plus a masked marker (`abcd…(masked)`; `****` for keys
shorter than 5 characters).

## 8. Status contract (replaces the CLI's exit codes)

Every pipeline result is a JSON document with a `status` field (HTTP
responses stay 200 so the front end can always render the detail):

| Status | Meaning (CLI counterpart) |
|---|---|
| `ok` | plan is valid, or the run finished (preview or live) — exit 0 |
| `validation_failed` | nothing imported; per-row errors in `errors` — exit 1 |
| `setup_error` | configuration / connection / authentication problem (incomplete config, Grocy unreachable, auth rejected, older Grocy) — exit 2 |
| `import_failed` | a POST failed part-way; `imported_row_ids` lists the rows already written before the failure — exit 1 |
| `delete_failed` | import succeeded, a row removal failed — exit 1 |

The document also carries `message`, `queue` (rows, skipped_empty),
`grocy` (counts + amount_decimals), `items`, `requests`, `errors`,
`log`, `warnings`, and `imported_row_ids`.

The **progress document** published while an import runs is separate
from the pipeline result above (served by `GET /progress`; per-user,
written by the running import request, orphan-cleaned after 5 minutes):
`{started, total, status, finished, message, items: [{row_id,
product_id, product_name, plan_line, body_json, state, message}]}`,
where `status` is `running` until the request finishes, and each row's
`state` walks `pending → importing → imported → deleting → deleted`
(or `import_failed` / `delete_failed`, with `message` the reason).
It mirrors the plan (the same `plan_line` / `body_json` "preview
requests" mode shows) and only makes the existing serial execution
visible — it changes no semantics.

## 9. Technical decisions (and why)

**Pipeline decisions** (the original design's, carried into the app and
pinned by the tests):

1. **All-or-nothing validation.** Every row is checked before the first
   write; a partial import would be harder to reconcile than fixing the
   rows and re-running.
2. **Exact product-name match, no fuzzy lookup.** A wrong product is a
   worse failure than a validation error, so names must match exactly
   (after trimming) and only active products qualify.
3. **Substring-but-exactly-one location match.** The user types lazy
   partial names by design; exact match would be unfriendly, while
   first-match would be unsafe. Ambiguity is a loud error listing the
   candidates.
4. **Conversion via the resolved-conversions view** rather than manual
   factor arithmetic: it is Grocy's own source of truth, includes
   product-specific factors and transitive paths, and cannot drift from
   what Grocy's UI computes. Requires Grocy ≥ 4.0, so an older server
   gets an explicit, actionable error instead of a 404.
5. **Unit matching by name/plural, case-insensitive, with a
   trailing-`s` fallback.** Tolerates how people actually type units
   (`grams` vs `gram`) while still failing clearly — and helpfully —
   when a unit cannot be converted.
6. **`best_before_date` omitted.** The app must not guess expiry dates;
   Grocy's per-product defaults (or "today") are the sane fallback.
7. **`stock_label_type` taken from the product's own default** rather
   than hardcoded or guessed: each entry matches what Grocy's product
   form would produce for that product, and label-printer behaviour
   stays consistent.
8. **Exact decimal arithmetic, rounded half-up to the user's configured
   decimal places** (bcmath; fetched from the live Grocy instance, not
   configured separately). This is the single most important decision
   for data quality: binary floating point would store noisy amounts
   (e.g. `1028.9999999999999`) that can never be fully consumed. Amounts
   are sent as decimal literals, not strings — the API expects a
   number, and a string buys nothing and costs type correctness.
9. **Note = quantity + unit + optional note text, unique per run.** The
   note is the only human-readable trace of the original row inside
   Grocy; making it self-describing and unique keeps every lot
   individually identifiable and sortable in the stock history.
10. **Fill-down for all columns except the note.** Reduces queue upkeep
    to "write only what changes". The note is excluded on purpose: rows
    often share a product but not a note, and silently copying a note
    would fabricate provenance.
11. **Completely empty rows are skipped, never materialized.** A blank
    row is queue noise, not a "repeat the row above" instruction;
    importing it would create duplicates.
12. **Preview is a first-class mode** that exercises the entire
    pipeline (real fetches, real validation) and shows the exact
    requests, with secrets masked — the recommended first run against a
    real instance.
13. **Row removal is opt-in and all-or-nothing.** Rows are removed only
    after a fully successful import, one at a time, with a clear
    "re-run would import again" warning if a removal fails. The default
    behaviour never touches the queue.
14. **Stable result contract** (the status document, §8): meaningful
    failure detection for the front end.
15. **Uniform 30 s timeout** per HTTP request, so a stalled server
    produces an error, not a hang.
16. **No product creation, no price import, no partial import/resume.**
    Deliberately out of scope (§11); the pipeline does one job well.

**App-specific decisions:**

1. **The queue is a per-user JSON blob in an `IConfig` user value**
    (`grocycompanion/queue`) instead of a Nextcloud Tables table: no
    second app to install, no table to create and configure, no in-
    process foreign service calls, and the rows are the app's own data —
    autosaved by the grid, restored on load, and trimmed by the import.
    `QueueService` is the single gate on the blob: it validates the
    payload (≤500 rows, ≤500 chars per cell, non-empty ≤64-char string
    ids), coerces values to strings, and tolerates a corrupt stored value
    (empty queue, not a broken page).
2. **Client-generated, stable string row ids** (UUIDs made in the
    browser, `crypto.randomUUID` + fallback): the grid owns identity, so
    a row keeps its id across autosaves and edits, and the import can
    remove exactly the imported rows by id even when other rows are
    added or removed in the meantime. On screen ids are shown shortened
    (first 8 characters); the full id travels in the data.
3. **Per-user `IConfig` values** instead of `~/.config/import-grocy.json`:
    configuration is where Nextcloud puts configuration (survives
    upgrades, editable in the UI, isolated per user); the two keys
    replace the CLI's six values (Nextcloud base URL and app password
    disappear, as do the table id and the auto-import flag).
4. **The raw API key never round-trips to the browser** — only a
    `has_api_key` flag; an empty key in the form keeps the stored one.
    The key can be set and replaced but never read back out.
5. **HTTP 200 + JSON `status` field** instead of exit codes: the web UI
    must render the failure detail (per-row errors, already-imported
    rows), so the transport layer cannot also encode success/failure.
6. **Preview is a real pipeline run, not a simulation:** the same code
    path reads the queue, fetches the reference, validates, and builds
    the exact requests; the only difference is that the transport is not
    invoked. What you see is what would be sent (secrets masked).
7. **Classic app layout (appinfo/lib/src, Vue 3, Vite, unhashed build
    output in `js/` + `css/`)** targeting Nextcloud 30–35: stable,
    boring, and installable by copying the folder into `apps/`.
    The `Application` class follows the current IBootstrap contract
    (no-arg constructor, `register()`/`boot()` — the server instantiates
    it with no arguments), navigation lives in `info.xml`, and only the
    settings registration is performed from PHP.
8. **Exact JSON decoding (string-aware number quoting before
    `json_decode`)** so Grocy numbers arrive as exact decimal strings —
    the PHP equivalent of the CLI's `parse_float=Decimal`; combined with
    bcmath this keeps `2.94 × 0.35` at exactly `1.029` end to end.
9. **Guzzle exceptions live in `GuzzleHttp\Exception\`**
    (`GuzzleHttp\Exception\RequestException`,
    `GuzzleHttp\Exception\ConnectException`): Nextcloud 30–35 bundle
    Guzzle 7, where the bare `GuzzleHttp\RequestException` /
    `GuzzleHttp\ConnectException` names **do not exist** — `catch`
    blocks against them silently never match (verified with
    `class_exists` on the bundled copy), so connection errors surface as
    the wrong error class and HTTP-error detail handling is dead code.
    The `Exception\` namespace is stable across Guzzle 6/7, so it is the
    correct choice across the whole NC 30–35 range.
10. **PSR-3 `Psr\Log\LoggerInterface`** is the only logging interface
    form that compiles and runs across the NC 30–35 range (see the
    project history): `OCP\ILogger` is deprecated since NC 20 and gone
    by NC 34; `Psr\Log\LoggerInterface` is DI-resolvable in NC 30 and 34
    alike.
11. **No `name=` on single boolean `NcCheckboxRadioSwitch` checkboxes**
    (front end): in `@nextcloud/vue` v9 the component's `mounted()` hook
    **throws** ("When using groups of checkboxes, the updated value will
    be an array.") when `name` is set while `modelValue` is not an array.
    `name` is for checkbox *groups* (and radios); a lone boolean
    checkbox must omit it, or the whole component tree fails to mount.
12. **App-version cache busting drives the deploy workflow:** Nextcloud
    appends `?v=<hash of the app version>` to app script/style URLs and
    serves them with `Cache-Control: max-age=15778463` (~182 days) — but
    only while the system `debug` setting is **off**; in debug mode the
    suffix is omitted entirely (`TemplateLayout::getVersionHashSuffix()`
    returns `''`). Consequences: (a) bump `<version>` in
    `appinfo/info.xml` on every redeploy, otherwise browsers keep the
    stale JS for months; (b) keep `debug` off on test instances, or the
    same bug appears with no obvious cause; (c) the version bump is what
    invalidates the cache on the user's production server — no cache
    purge needed.
13. **Autosave with a keepalive flush on unload** (front end): the grid
    persists through a debounced `POST /rows` (~0.6 s after the last
    change); `beforeunload` re-sends any pending change with
    `fetch(…, {keepalive: true})` so the browser does not abort the
    request when the page goes away. Server-side removals (the import
    with "delete imported rows") supersede the local draft: the page
    re-reads the queue via `GET /rows` and hands the result to the grid,
    cancelling any pending autosave first.

## 10. Guarantees

- If any row fails validation, **zero** requests that write data are
  made.
- In preview mode, **zero** writes are made (Nextcloud and Grocy).
- Queue rows are removed **only** after all imports succeeded, and only
  when the user opted in.
- Every amount sent to Grocy has at most the user's configured number of
  decimal places, as an exact decimal literal.
- The UI never renders a full credential; the browser never receives the
  Grocy API key at all.
- Queue row order is preserved in the import order.
- A failed batch run modifies the queue only for rows removed after a
  fully successful import (opt-in); otherwise the queue is untouched and
  a re-run re-imports the whole validated set (no resume).

## 11. Out of scope / known limitations

**Pipeline:**

- **Products must pre-exist** in Grocy; nothing creates or edits
  products, locations, units, or conversions.
- **No resume/partial import:** a failed live run lists the
  already-imported rows, but reconciliation is manual — the queue is
  not modified, so re-running imports the *entire* validated set again
  (including rows already imported) unless queue mode is used.
- **Notes are unique per run**, not against notes of stock entries
  already present in Grocy before the run.
- **`best_before_date` is never set** (§9).
- **Prices are not imported** (the API supports them; the workflow does
  not need them).

**App:**

- **The queue is modest by design:** 500 rows and 500 characters per
  cell are the storage limits (`QueueService`); the grid is meant for
  human-typed purchase lists, not bulk data.
- **Grocy label / best-before management is out of scope:**
  `best_before_date` is intentionally never sent, and no label content
  is generated (only the product's own `default_stock_label_type` is
  forwarded).
- **No admin (instance-wide) settings:** configuration is per user by
  design; there is no shared "instance" Grocy connection.
- **No background jobs:** the import runs synchronously inside the user's
  request; there is no retry queue.
- **The meal plan screen reads, it never writes:** the plan, the
  recipes and the stock are shown as Grocy's UI would; nothing in the
  app creates or edits meal plan entries, recipes, or lots. Recipe
  entries are expanded from the raw `recipes_pos` positions at the
  entry's own servings (§4.4) — Grocy's `desired_servings` UI state is
  not part of the calculation.
- **Typeahead is client-side and reference-based:** suggestions come
  from the user's own Grocy instance (active products, quantity-unit
  names, locations); a Grocy that is unreachable or not yet configured
  simply means no suggestions, and the grid remains fully usable.
- Requires **Nextcloud 30–35**, PHP ≥ 8.1 with `ext-bcmath`, and
  **Grocy ≥ 4.0**. No other Nextcloud app is required.

## 12. Local end-to-end test stack

The project root ships a podman-based test stack (`Makefile` targets
`nc-up` / `grocy-up` / `nc-deploy` / `nc-down` / `nc-down-hard`,
documented in [`Development.md`](Development.md)):

- a `docker.io/nextcloud:34` container (sqlite; the `SQLITE_DATABASE`
  env var is required for the image's entrypoint to auto-install — the
  admin user/password vars alone are not enough);
- a real Grocy container (`lscr.io/linuxserver/grocy:latest` — Grocy
  publishes no official Docker Hub image), fresh DB, first login
  `admin` / `admin`, API key created under Settings → "Manage API
  keys";
- `ci/seed-grocy.sh` — a deterministic seed (units, locations,
  products, conversions, stock lots, chores, meal plan) that the
  suites assert against: 5 products (Apple / Milk / Butter / Egg /
  Dried mushrooms), Apple with one expired lot and one fresh lot, Milk
  with one fresh lot, Egg and Dried mushrooms deliberately without
  stock, 4 chores (one due today, one overdue, one not due yet, one
  manually tracked), and the meal plan screen's fixtures: one recipe
  ("Oat porridge", 2 base servings: Milk 1 l + Butter 200 g + Dried
  mushrooms 1 cup, the last in a unit without a conversion into the
  product's stock unit — the informational-line fixture) and meal plan
  entries around the seed day (a
  direct product entry today, the recipe +3 days, a product entry
  +10 days, one out of the +15 window, one in the past, one done, one
  note) — idempotent by `seed:mp` note marker (stale marker entries are
  removed before the fresh set is created).

Both containers run on the shared `grocy-net` podman network, so the NC
container reaches Grocy by container name (`http://grocy`); the app's
per-user config uses that URL plus the API key. (Podman's default pasta
networking cannot be attached to a network later, which is why the
`Makefile` creates the containers with `--network grocy-net`.)

The full app behaviour (the Overview screen — metrics, product search
with lot listing and "not in stock" — the Meal plan screen: metric
cards, per-product needs + stock breakdown, the sidebar — and the
Bulk import screen: queue editing + typeahead, autosave, preview,
import, partial failure, delete-imported) is exercised against this
stack in a browser: exact POST bodies, stop-at-first-failure with the
precise rejection message, queue-row removal after a successful import.
The Grocy side is verified via its REST API
(`GET /api/objects/stock_log` / `/api/stock` / `/api/chores` /
`/api/objects/meal_plan`).
