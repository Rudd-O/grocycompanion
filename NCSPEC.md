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

The app has four screens, reached from the app's sidebar:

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
  remaining stock lots, its shopping-list entries, and the shortfall to
  shop for (stock and the shopping list both count toward the need)
  (§4.4);
- **Shortfall** (route `/shortfall`): the shopping-list additions the
  window's plan still misses — a table of exactly what the cart button
  would write (the entries to add, the entries to amend in place, the
  groups a checked-off entry covers), and the cart button in its header
  bar, which writes them into the Grocy shopping list and re-fetches
  the table (§4.5);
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
(`QueueService`, a JSON blob in an `IUserConfig` user value), autosaved as it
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
| Nextcloud 35 | Host + storage of the queue and the per-user configuration | per-user `OCP\Config\IUserConfig` values (app id `grocycompanion`) |
| Grocy (REST API) | Target for stock entries | API key sent in the `GROCY-API-KEY` header |

The CLI needed Nextcloud base URL + app password because it ran outside
the server; the app runs inside it, and the rows live in the app's own
queue, so there are no Nextcloud credentials in the loop at all (§3).

Grocy version requirement: **≥ 4.0** (the `quantity_unit_conversions_resolved`
entity). An older version is detected (404/400 on that endpoint) and the
run aborts with an actionable message.

## 3. Configuration

Nextcloud-native, **per user**, stored as user values of the app
(app id `grocycompanion`, via `OCP\Config\IUserConfig` — the `IConfig`
user-value methods are deprecated since NC 33 and not used). There is no
config file and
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
server, and the interface form is what NC 35 render. Initial state is
provided via `OCP\AppFramework\Services\IInitialState` (the removed
`OCP\Util::initialState()` is not used).

No screen has a **configuration form**: the Meal plan screen is
read-only (§4.4), the Bulk import screen is the queue/preview/import
surface (§4.2) and the Overview screen is read-only (§4.1). When a
value is missing, each screen shows a short message naming exactly
which value(s) are missing and linking to the settings page — the form
is never rendered in the app, but the Bulk import grid stays fully
usable (typeahead is disabled until the Grocy reference data can be
fetched, and the Overview, Meal plan and Shortfall screens show the
configuration-needed state instead of data).

**Settings page layout** — the section renders in the standard personal
settings structure: `NcSettingsSection` (name + description, the
server's `settings-section` styling: ≤900 px wide, proper margins),
then the two values as stacked full-width `NcTextField`s (one per line,
each with a short `helper-text` hint), and the save button with inline
feedback. The longer "where to find each value" onboarding lives in a
collapsed `<details>` block so the page stays compact.

## 4. User interface

The app (Vue 3, `@nextcloud/vue`) has four screens — **Overview** (the
default main screen), **Meal plan** (the next-15-days needs + stock
view), **Shortfall** (the shopping-list additions the plan still
misses) and **Bulk import** (the queue/preview/import surface) —
selected by the app's sidebar; none has a configuration form (§3).

**Page layout** — the Vue app mounts onto the core-provided `#content`
element (`app.mount('#content')` in `src/main.js`; the app template
outputs no static markup) and its root component is
`<NcContent app-name="grocycompanion">` wrapping `<NcAppNavigation>`
(the standard sidebar, with the four screen links) and the active
screen — the structure current Nextcloud apps use. Each screen
renders its own `<NcAppContent>` with a `page-heading` (the screen's
name — it drives the document title and a visually hidden `h1`, as
in the Files app). `NcContent` renders the standard `#content-vue`
white, rounded panel; `NcAppNavigation` renders the sidebar column;
`NcAppContent` renders the `main#app-content-vue` content area.

Every screen opens with a top row laid out like the Files app's:
the sidebar toggle (rendered by `NcAppNavigation` at the top-left of
the content), then the page heading on the row (one line, body size,
medium weight), then the right-aligned actions — a symbolic
**Refresh** icon button on Overview and Meal plan, the shopping-cart
"To shopping list" icon button on Shortfall, the primary
"Preview requests" on Bulk import. Where a screen has descriptive
copy, it is body copy below the row, not part of the heading. The
row stays in place while the screen scrolls, using the Files app's
mechanism: the app's CSS makes `#app-content-vue` a full-height,
non-scrolling flex column (`overflow: hidden`; the header row is its
first child, `flex: 0 0`, with the Files header margins aligned with
the navigation toggle), and a `.grocycompanion__scroll` child
(`flex: 1 1 auto`, `min-height: 0`, `overflow-y: auto`) is the only
scroll region — the screen's content (a centered ≤1100 px box) lives
inside it. All routes render the same `main` template and the same
bundle; the server's initial state says which screen the route is
(`view`: `overview`, `meal_plan` or `import`) and carries the three
sidebar link URLs (`navUrls`). The panel styles ship inside the
app's own CSS (bundled from `@nextcloud/vue`), so the look is
identical on any supported server.

**Responsive** — the app works in portrait and landscape, on phone and
standard PC form factors: the breakpoint is the viewport width, 720 px.
Below it the Meal plan screen's boxes and the Shortfall screen's table
re-stack into vertical cards — the mini-table pattern (§4.4, §4.5):
the column headers are hidden, one card per row, each cell a label /
value line (the labels from the cells' `data-label`), every value
sharing one track; the Overview screen's detail lines wrap; the Bulk
import queue grid keeps its columns and scrolls horizontally within
its own region (a data-entry grid is unreadable stacked without
labels). Above 720 px the wide layouts with column headers. The top
row (heading, window annotation, action buttons) stays on one line at
every width, and `.grocycompanion__scroll` remains the page's only
vertical scroll region — no screen scrolls horizontally at 390 px. A
new screen's narrow-screen rules belong in its own section and follow
the same pattern.

### 4.1 The Overview screen

A read-only summary of the user's Grocy, fetched from the app's own
`GET /overview` endpoint (NoCSRF — it fetches from Grocy but writes
nothing), in the shape:

```json
{"status": "ok", "today": "YYYY-MM-DD",
 "units": {"g": "grams"},
 "overview": {"products": {"total": 4, "in_stock": 3},
              "expired_products": {"total": 1, "items": […]},
              "due_chores": {"total": 2, "items": […]}}}
```

The `units` map carries the plural form of every unit name the
summary displays (here: the expired items' units) — singular →
plural, built from Grocy's quantity units (`name` / `name_plural`);
see the Meal plan screen's unit plural rule below.

The screen renders:

- **Metric cards** — the number of products, with a second number
  for the products that carry stock right now (`in_stock`), the number of
  expired products, the number of chores due today or in the past
  (all three cards share the same plain number treatment — no color
  highlighting);
- **Expired products** — one line per product whose stock carries a
  best-before date that is today or in the past: name, the date, and
  the remaining amount in the product's stock unit (the unit in its
  plural form when the amount is not exactly 1 — see the unit plural
  rule below);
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
  best-before date last); the amount's unit is in its plural form when
  the amount is not exactly 1 (per the response's `units` map);
- a product with no lots shows the message "<product> is not in
  stock.";
- anything that is not a full product name hides the result; a product
  name not in Grocy returns no result (the endpoint's `product` is
  `null`).

The listing comes from `GET /product?name=…` (NoCSRF, read-only), which
resolves the name against *active* products and reads that product's
lots from Grocy's `/api/stock/products/{id}/entries`. The response
carries the product document plus a `units` map (singular → plural)
for the product's stock unit — `[]` when the product is not found.
Results are cached
per product in the page, so re-typing a name shows its listing
instantly.

**Configuration needed** — while a Grocy value (base URL / API key) is
missing, the screen shows which value(s) are still missing and links to
the settings page ("Open settings", same-tab navigation). The **Refresh**
icon button re-fetches the summary; the body copy below the heading
carries the fetch time and the server's reference date.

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
  pause (a debounced `POST /rows` with the grid's rows as a JSON array;
  saves are queued after one another, so the server's queue always ends
  up as the grid's latest rows); on page unload a pending save is flushed
  with `keepalive` so the last keystrokes are not lost. The stored queue
  is restored on every page load (initial state + `GET /rows` refreshes
  after server-side removals). **Preview and import flush the pending
  autosave first** (§4.3): they read the queue server-side, so the rows
  on screen must have landed there before the request runs.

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
| `/shortfall` | GET | the Shortfall screen (same template; initial state `view: shortfall`) |
| `/bulk-import` | GET | the Bulk import screen (same template; initial state `view: import` + the stored queue) |
| `/overview` | GET | the Overview screen's Grocy summary (§4.1; NoCSRF — read-only) |
| `/product` | GET | the Overview screen's product search: one product's lots, or "not in stock", or `product: null` (§4.1; NoCSRF — read-only) |
| `/meal-plan-data` | GET | the Meal plan screen's Grocy summary (§4.4; NoCSRF — read-only) |
| `/meal-plan/shop-missing/preview` | GET | the Shortfall screen's table: one row per group — the action, the amount to write, the covered amount, the entry an update amends (§4.5; NoCSRF — read-only) |
| `/meal-plan/shop-missing` | POST | write the listed additions into the Grocy shopping list (a checked-off entry is never amended); the Shortfall screen re-fetches its table on success (§4.5; CSRF) |
| `/reference` | GET | Grocy reference data for the typeahead: active products (id, name, default purchase unit, default storage area — the id keys the per-product unit pool), quantity-unit names, location names, and the per-product convertible unit names keyed by the listed products' ids — no pool for a product the list does not carry (NoCSRF — read-only) |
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
  Every preview (the auto-preview and the button alike) **re-reads the
  configuration first** (`GET /config`): the page's copy of the
  configuration is otherwise a snapshot taken when it loaded, and a
  configuration changed behind the page's back (the settings page,
  another tab or window) would not otherwise show up until a reload.
  When the configuration changed, the typeahead data is refetched as
  well — it belongs to the previously configured Grocy.
  Both the auto-preview and the button **flush the grid's pending
  autosave first** (the debounced `POST /rows` of §4.2, plus any save
  already in flight): the plan is built from the queue as the server has
  it, so a preview taken right after typing shows the typed rows, not the
  previously saved queue. If that flush's save fails, the preview reports
  the failure instead of planning a queue the server never received. The
  import flushes the same way before it runs. The preview honours the
  "delete imported rows" checkbox by *showing* the would-be removals
  without performing them.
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
    re-previews quietly. These re-sync paths **re-read the configuration
    before they gate on it**: a configuration completed or corrected in
    the settings page in between takes effect on the restored page — the
    needs-config panel gives way to the preview — without a full reload.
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
  expressed in), exact amount, location, note. The Row column shows the
  row's position in the queue (1-based, counting empty rows); the row's
  UUID is in the tooltip.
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
               "units": {"ml": "milliliters", "l": "liters",
                         "g": "grams"},
               "products": [{
                 "id": "2", "name": "Milk", "stock_unit": "ml",
                 "needed": "1500", "available": "750",
                 "shopping_available": "500", "short": "250",
                 "entries": [{"day": "YYYY-MM-DD",
                              "source": "Oat porridge (2 servings)",
                              "note": "…", "amount": "1", "unit": "l"}],
                 "unconverted": [],
                 "lots": [{"amount": "750", "unit": "ml",
                           "product": "",
                           "location": "Fridge",
                           "note": "",
                           "purchased_date": "YYYY-MM-DD",
                           "best_before_date": "YYYY-MM-DD"}],
                 "shopping": [{"amount": "0.5", "unit": "l",
                               "product": "",
                               "list": "Shopping list",
                               "note": "\u2026"}]}]}}
```

The `units` map carries the plural form of every unit name the
document displays (the products' stock units, the entries' units and
the shopping rows' units), in first-appearance order. **Unit plural rule** — every "amount +
unit" display (the needed amounts, the entry amounts, the lot
amounts, and the Overview's lot rows and expired lines) uses the
unit's singular name when the displayed amount is exactly `"1"` and
its plural form (Grocy's `name_plural`) otherwise — `"0"` and
`"1.5"` are plural, and a unit without a plural form falls back to its
singular name. The screen's shortfall clause carries no unit (the
bare amount — the unit is already stated in the needed clause).

**The window** — the entries whose `day` is today through today + 14
(15 days, both ends inclusive) contribute; plain `Y-m-d` comparison.

**Storage semantics** — Grocy stores a recipe position's amount, a
meal plan product entry's amount and a shopping entry's amount in the
product's **stock unit** (Grocy re-scales stored shopping entries when
a product's stock unit changes); the position's `qu_id`, the entry's
`product_qu_id` and the shopping entry's `qu_id` are display units
only (Grocy's own forms convert the typed display value into the stock
unit before saving, and its stock check compares the stock against the
raw amount). The exception is a recipe position flagged
`only_check_single_unit_in_stock` ("only check if any amount is in
stock"): its amount is in the position's own unit — Grocy's form
accepts any unit in that mode without converting (its amount picker
uses factor 1 for every unit), and its own shopping-list flow
converts such an amount through the resolved position-unit →
stock-unit conversion before adding it to a list. When no conversion
to the stock unit exists the position is **unconvertible**: its amount
has no stock-unit equivalent, so it counts as zero (it is excluded
from `needed`), is still listed among the entries, and is collected
into the product's `unconverted` list — the screen states such
amounts in the position's unit and calls the shortfall "maybe short"
instead of a number. The screen matches Grocy: every contributing
entry counts in the stock unit, and each entry is shown with the
amount Grocy itself displays.

**The per-product needs** (pure PHP, `lib/Service/MealPlan.php`,
covered by the L1 scenario suite):

- a `product` entry contributes its `product_amount` as-is (already in
  the stock unit) and shows it in the stock unit — the way Grocy's
  calendar card shows it;
- a `recipe` entry expands the recipe's positions: each position's
  amount is scaled by `recipe_servings / base_servings` (the recipe's
  `base_servings` — Grocy recipes may carry fractional base servings
  like 2.5, so the scale is the exact decimal division, never a
  truncated one; non-positive or malformed values degrade to 1),
  nested recipes (`recipes_nestings`) contribute their positions
  scaled by `nesting servings / child base_servings` (the same exact
  division; recursion with a cycle guard), positions with `round_up`
  are ceiled; a position flagged
  `only_check_single_unit_in_stock` carries its amount in its own unit
  (see the storage semantics above), so its counted amount is
  converted into the stock unit through the resolved position-unit →
  stock-unit conversion — when no conversion exists the position is
  unconvertible: counted as zero and listed in the product's
  `unconverted`; every counted amount is
  quantized half-up to the instance's `stock_decimal_places_amounts`
  (the same preference the import pipeline reads); amounts are exact
  decimals (bcmath) — the same guarantee as the import pipeline;
- a position flagged `not_check_stock_fulfillment` is skipped (Grocy
  marks such positions fulfilled and never counts them toward the
  need);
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

**The entry display** (`entries[].amount` + `entries[].unit` — the
amount Grocy displays for that entry):

- for a position, the position's scaled amount (servings-scaled,
  ceiled when `round_up`) shown in the position's display unit:
  converted from the stock unit through the resolved
  `stock unit → display unit` conversion for a normal position, the
  raw scaled amount for one flagged `only_check_single_unit_in_stock`
  (Grocy skips the factor) or when no conversion to the display unit
  exists (such positions exist in real data — a conversion removed
  after the position was created, or data predating Grocy's conversion
  check); a non-empty `variable_amount` replaces the amount (the
  `unit` is empty);
- for a product entry, the amount in the stock unit (`product_qu_id`
  is not used — Grocy's calendar card shows the raw amount with the
  stock unit name).

`needed`, `available`, `shopping_available` and `short` are always in
the product's stock unit.

Each product's document carries: the per-entry contributions
(`entries`, each with `day`, `source` — "Meal plan" for direct entries,
the recipe name plus the entry's servings for recipe entries — `note`,
and `amount` + `unit` — the amount and unit Grocy displays for that
entry — sorted by day, then source, then note, then the larger counted
amount), the stock side (`lots`: the product's
remaining lots in its stock unit, soonest to expire first, the same rule
and order as the Overview product search; `available`: their sum), and
the shopping side (`shopping`: the product's shopping-list entries as
rows — see below; `shopping_available`: their counted sum in the
product's stock unit). The shortfall counts both sides:
`short = needed − (available + shopping_available)`, floored at 0 —
the amount still to shop for. Products come in pantry order: by
their default location's name (products whose location does not
resolve sort last), then by name — the list follows the pantry, so
inventory-checking walks one location at a time.

**Shopping-list entries** — the screen fetches the instance's whole
shopping list (all lists, `objects/shopping_list` + the list names from
`objects/shopping_lists`) and, per product, lists the entries that
count toward its need, the same way the sub products' stock does: the
product's own entries as-is, plus its active direct sub products'
entries converted into the parent's stock unit through the sub
product's resolved stock-unit → parent-stock-unit conversion (factor 1
when none exists — the same rule and fallback as the stock side; a sub
product counts only while it and its parent are active, direct sub
products only). Grocy's own fulfillment view counts every entry —
done (bought) entries included — so no entry is skipped for its state;
rows of unknown products and rows with an unparseable or non-positive
amount never qualify. Each row carries `amount` + `unit` — the amount
Grocy's shopping list displays: the entry's own amount (in the entry
product's stock unit) converted into the entry's display unit
(`qu_id`, display only — Grocy defaults it to the product's purchase
unit) through the resolved conversion, the raw amount in that unit
when no conversion to it exists (an empty `qu_id` falls back to the
entry product's stock unit) — plus `product` (empty for the product's
own entries, the sub product's name otherwise), `list` (the shopping
list's name) and `note`. The rows are sorted by the product name (the
product's own entries first), then the list name, then the note, then
the larger counted amount, then the entry id.

**Sub products** — the stock side is fetched through the per-product
endpoint's `include_sub_products=true` parameter (Grocy ≥ 2.6; the app
requires 4.0): it answers the product's own lots plus the lots of its
active direct sub products, each row carrying its own `product_id`.
A sub product's lots count toward the parent the way Grocy's
`stock_current` view aggregates them (`amount_aggregated`): the amount
is converted into the parent's stock unit through the sub product's
resolved stock-unit → parent-stock-unit conversion (factor 1 when no
conversion to the parent's unit exists), and a sub product counts only
while it and its parent are active — direct sub products only, as
Grocy's `products_resolved` (it does not roll grandchildren up into
the grandparent). Sub product lots carry the sub product's name
(`lots[].product`; empty for the product's own lots).

**The screen** renders:

- **View tabs** — a two-tab tab bar under the heading switches the list
  below: "Products" (everything the window needs) and "To shop for"
  (only the products that need shopping — a non-zero shortfall or
  unconvertible positions; the latter may need shopping while their
  counted shortfall is zero). Each tab carries the count of the list it
  shows — the same predicate as the list, so the number on a tab and
  the boxes below it always agree. The heading ("Meal plan") carries
  the window as an italic, subdued annotation next to it — "for the
  next 15 days";
- **One box per product** — the screen is a list of boxes, one per
  needed product, stacked vertically; the entire box header — the
  name and the need as a single sentence — is the discloser (a button
  across the whole box, `aria-expanded`, open by default). The
  sentence: "<needed> <unit> needed" — the counted needed amount in
  the stock unit, its unit in the right form (the plural rule
  above); when the counted need is zero the `unconverted` amounts in
  their own units (comma-joined, each in the right form) — while
  `shopping_available` is non-zero a shopping-list clause ",
  <shopping_available> on shopping list" (the bare amount — the unit
  is already stated), then the shortfall clause in error red: for a
  product with unconvertible positions ", maybe short" (the screen
  cannot judge a need it cannot convert, whatever the numeric
  shortfall is), otherwise, while the product is short, ", <short>
  short" (the bare amount — the unit is already stated); a covered
  product without unconvertible positions has no shortfall clause.
  The name takes the rest
  of the line: the sentence keeps its single line (it sizes its own
  width) and the name wraps to the remaining width;
- **Box details** — the opened box carries a detail area below the
  discloser (any click in the box header toggles it; the boxes are
  open by default) holding three mini tables, stacked vertically:
  "Needed from the plan" (one row per entry: day, source — the note in
  quotes — and the amount with the unit Grocy displays for it; a
  position may show its display unit, and a variable amount carries no
  unit), "In stock" (one row per lot: product — the sub product's name
  for a sub product's lot, the product's own name for its own lots —
  the amount, the location, the entry's note (a dash when it has none),
  the purchase date and the best-before date; the table is absent
  for a product without lots) and "On the shopping list" (one row per
  counted shopping entry: product — the sub product's name for a sub
  product's entry, the product's own name for its own entries — the
  amount
  with the unit Grocy displays for it, the shopping list's name (a
  dash when it has none) and the entry's note (a dash when it has
  none); the table is absent for a product without entries);
- **Wrapping** — the name and the mini tables' cell contents
  (product names, locations, notes, sources) wrap to the box width
  instead of stretching it; a name that carries no break
  opportunities breaks mid-name;
- **Narrow screens** — below 720 px each box stacks: the name sits on
  its own line (the chevron pushed to the line's right end, so the
  name's left margin lines up with the sentence below it), the need
  sentence wraps under it, the detail comes last, and the mini tables
  re-stack into vertical cards — the column headers are hidden, each
  row becomes a card, and each cell becomes a line with the column
  label at the start and the value after it (the labels from the
  cells' `data-label`); the three tables share one label column,
  which takes the box's widest label's own width (max-content), and
  the values take the rest, so the values of every row start at the
  same place;
- a plan with nothing in the window shows an empty-state line naming
  the window (as does the "To shop for" tab, when it leaves nothing).

**Configuration needed** — while a Grocy value (base URL / API key) is
missing, the screen shows which value(s) are still missing and links
to the settings page ("Open settings", same-tab navigation). The
**Refresh** icon button re-fetches the document.

The shopping-list additions the plan still misses — the listed table,
the crossed-off rule and the routes — live on the **Shortfall** screen
(§4.5): its table lists exactly what the cart button would write, and
the cart button writes them and re-fetches the table. The Meal plan
screen itself never writes.

### 4.5 The Shortfall screen

The shopping-list additions the app would write — the window's missing
products, the minimum-stock top-ups, and every product below its
minimum stock — a table of exactly what the cart button would write, so
the list can be inspected before it is touched. The rows come from the
app's own
`GET /meal-plan/shop-missing/preview` endpoint (NoCSRF — it fetches
from Grocy but writes nothing), fetched on load and again after every
write. One row per group: the product's name, the amount to write (an
update shows the amount it replaces, "500 → 700 grams" — a single
amount when the list already carries exactly that), the note, and
the action — **Add**, **Update**, **Keep** or **No change**: an
update whose written amount equals the amount the list carries reads
**Keep**. A group a
checked-off entry covers is the muted "No change" row, and every row a
checked-off entry partially covers carries, under the amount, the
covered amount ("150 grams already on the list (checked off)"). An
intro line says what the table lists — the products the meal plan
needs, their minimum-stock top-ups, and every other product below its
minimum stock — and that the cart button above amends the target list
as shown; the checked-off rule shows in the rows themselves (the
covered hint under the amount, the muted "No change" row). An empty
list
reads "Nothing to add — the plan is covered by stock." The heading
carries the window as an italic, subdued annotation — "for the next 15
days" (the Meal plan screen's window). **Narrow screens** — below
720 px the table restacks into vertical cards, the Meal plan screen's
mini-table pattern: the column headers are hidden, each row becomes a
card, and each cell becomes a line with the column label (from the
cell's `data-label`) at the start and the value after it — every value
starts at the same place (the shared value track), and the amount
cell's covered hint stays in that track, under the amount.

The header bar's **cart button** (accessible name "To shopping list";
its title doubles as the tooltip — the products the plan still misses,
the minimum-stock top-ups, and the products below their minimum stock,
are added to the Grocy shopping list),
disabled while its request is in flight. Pressing it writes the listed
additions (`POST /meal-plan/shop-missing`) and re-fetches the table —
so the table then shows what the list now carries (the written groups
read as updates). On success a status line reports how many entries
were added and updated, and to which list (e.g. `Added 2 entries and
updated 1 in “Shopping list”`; `Nothing to add — the plan is covered
by stock.` when the plan is fully covered by stock; `Nothing to add —
checked-off entries on the list cover the plan.` when only checked-off
entries cover it); on failure the error note. The screen never reloads
the page. It covers every product of the meal plan's window plus every
active product below its minimum stock, window or not — the Meal plan
screen's view tabs filter their list, not the addition.

The additions are computed server-side at click time from a fresh
Grocy fetch (the screen's document recomputed — never a stale page),
by the pure `MealPlan::shoppingEntries()` (covered by the L1 scenario
suite): per product, X starts at the counted stock (`available`, in
the product's stock unit). Every "Needed from the plan" row of that
product then subtracts its counted stock-unit amount — the amount the
need sums, not the display amount (which may be in another unit; an
unconvertible row counts zero) — in the row order the screen lists
them (day, then source, then note, then the larger counted amount).
When a row drives X negative, a shopping entry is added for `abs(X)`
— quantized half-up to the instance's decimal places — with the note
`Needed for <source> on <day>`: `<source>` the recipe's name or
"Meal plan" — the Source-cell text without the servings parenthetical,
so the note (part of the match key below) survives a plan entry's
servings being edited — plus the entry's note in quotes when it
carries one; `<day>` the row's day — and X is zeroed. After the rows, when the product's
`min_stock_amount` is non-zero and X is below it, one further entry is
added for `min_stock_amount − X` with the note `Needed for minimum
stock` (the product's own minimum only — Grocy's
`cumulate_min_stock_amount_of_sub_products` alert setting is out of
scope). When the product carries Grocy's `treat_opened_as_out_of_stock`
flag (the product-form checkbox), the opened lots do not protect the
minimum — Grocy's own `stock_missing_products` view counts them as
missing — so the check runs against the unopened remainder: the rows
above consume the opened lots first (Grocy's consumption order,
`stock_next_use`: opened first), and with no rows the top-up is exactly
Grocy's `amount_missing`. The rows keep counting every lot — opened
stock is still on the shelf for the recipe — and the screen's
`available` is unchanged. The loop walks the window's products plus every other active
product with a non-zero `min_stock_amount` (Grocy's stock overview
hides inactive products, and so does this list): a product below its
minimum that the plan never mentions tops up the same way — its counted
stock, the own lots and the active direct sub products' lots, decides,
no row subtracting from it — and a product at or above its minimum adds
nothing. An entry of zero is never added. X starts from the stock alone
— existing shopping-list entries do not count toward it — but they
govern the writes: the additions are grouped by (product, display
unit, note), the display unit being the one the addition would write
(the product's purchase unit, else its stock unit — and the stock
unit whenever no resolved conversion expresses the amount in the
purchase unit); the parts of one group are summed into a single
amount (two rows of the same source and day for one product land in
one entry). The written amount is the stock-unit amount converted
into the display unit through the product's resolved stock-unit →
display-unit conversion (exact decimal arithmetic, quantized to the
instance's decimal places), so the amount and its unit always agree —
Grocy's own below-minimum auto-add writes the stock-unit amount under
the purchase unit, which this deliberately does not mirror. The
search is the target list's — entries in Grocy's other lists are left
alone.

A **done** (crossed-out) entry with the group's key is a purchase
already made but not yet inventoried: it is **never amended**, and its
amount counts as **covered** — the group writes only the remainder
(need − covered), both in the display unit (the done entry carries
the group's display unit; the need is converted into it). The
remainder goes to the list's **active** entry
with the same key (the first in entry-id order when a list anomalously
carries two; its amount set, in place), or to a new active entry when
the list carries none; a done entry covering the whole need skips the
group — the crossed-out entry stays as it is. An active entry with the
key is updated in place (the amount set, not added), so pressing the
button twice updates the same entries instead of duplicating them.

The routes: `GET /meal-plan/shop-missing/preview` (no CSRF — read-only)
answers with the target list's name and one entry per group — the
action (`add` / `update` / `skip`), the product's id and name, the
amount to write, the covered amount, the amount an update replaces
(`current_amount`), the entry an update amends (`update_id`), the
display unit's singular and plural name, and the note — and writes
nothing. `POST /meal-plan/shop-missing` (CSRF) — the cart button —
recomputes from a fresh fetch (a list that moved between the listing
and the write is updated in place, never duplicated into) and
writes the entries to the shopping list with the smallest id — Grocy's
default list — erroring when the instance has none: a new entry is a
Grocy shopping-list entry with the amount in the display unit
(converted from the stock unit as above), the display unit the
product's purchase unit (the stock unit when it has none — Grocy's
shopping-form default) and the note above; a matched active entry is
updated in place (Grocy's PUT, the amount only). The response carries the added, updated and skipped counts and
the list's name.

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
`stock_decimal_places_amounts`, (product, location, note)-uniqueness per
run, stop at the first failure with the list of rows already imported,
and the all-or-nothing guarantee extends to the queue.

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
`default_stock_label_type`; note = the row's own `note` value when it
is not empty, else `<quantity as entered> <unit as entered>` (the note
is exempt from fill-down, §5, so it never inherits the previous row's
value). The (product, location, note) combination must be unique among
all the entries of the run — the preview and the live import build the
same plan: the first entry with a given combination keeps its note,
and each later entry repeating it gets ` (2)`, ` (3)`, … appended to
its note until the combination is unique. The JSON body is built so
the amount stays an exact decimal literal (a number, never a string,
never a float artefact).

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
`error_message` verbatim (`Grocy rejected row 2 (Product): HTTP 400 — …`
— the number is the row's position in the queue).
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
| `import_failed` | a POST failed part-way; `imported_row_ids` (and the parallel `imported_row_numbers`) list the rows already written before the failure — exit 1 |
| `delete_failed` | import succeeded, a row removal failed — exit 1 |

The document also carries `message`, `queue` (rows, skipped_empty),
`grocy` (counts + amount_decimals), `items`, `requests`, `errors`,
`log`, `warnings`, and `imported_row_ids` / `imported_row_numbers`.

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
9. **Note = the row's note text, or quantity + unit when the note is
   empty; the (product, location, note) combination is unique per
   run.** The note is the only human-readable trace of the original
   row inside Grocy; keeping the combination unique — later
   duplicates disambiguated with ` (2)`, ` (3)`, … — keeps every lot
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

1. **The queue is a per-user JSON blob in an `IUserConfig` user value**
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
    added or removed in the meantime. On screen rows are referred to by
    their position in the queue (row 1, row 2, …); the full id travels
    in the data (and in the tooltip).
3. **Per-user `IUserConfig` values** instead of `~/.config/import-grocy.json`:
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
    output in `js/` + `css/`)** targeting Nextcloud 35: stable,
    boring, and installable by copying the folder into `apps/`.
    The `Application` class follows the current IBootstrap contract
    (no-arg constructor, `register()`/`boot()` — the server instantiates
    it with no arguments), navigation lives in `info.xml`, and only the
    settings registration is performed from PHP. Each entry imports
    the `@nextcloud/vue` components it renders through per-component
    subpath imports (not the package's barrel entry), so the build
    contains only what its screens use — one unhashed file per entry
    in `js/` and one stylesheet per entry in `css/`.
8. **Exact JSON decoding (string-aware number quoting before
    `json_decode`)** so Grocy numbers arrive as exact decimal strings —
    the PHP equivalent of the CLI's `parse_float=Decimal`; combined with
    bcmath this keeps `2.94 × 0.35` at exactly `1.029` end to end.
9. **Guzzle exceptions live in `GuzzleHttp\Exception\`**
    (`GuzzleHttp\Exception\RequestException`,
    `GuzzleHttp\Exception\ConnectException`): Nextcloud 35 bundles
    Guzzle 7, where the bare `GuzzleHttp\RequestException` /
    `GuzzleHttp\ConnectException` names **do not exist** — `catch`
    blocks against them silently never match (verified with
    `class_exists` on the bundled copy), so connection errors surface as
    the wrong error class and HTTP-error detail handling is dead code.
    The `Exception\` namespace is stable across Guzzle 6/7, so it is the
    correct choice across the whole supported range.
10. **PSR-3 `Psr\Log\LoggerInterface`** is the only logging interface
    form that compiles and runs across the supported range (see the
    project history): `OCP\ILogger` is deprecated since NC 20 and gone
    by NC 34; `Psr\Log\LoggerInterface` is DI-resolvable in NC 35 as
    well.
11. **No `name=` on single boolean `NcCheckboxRadioSwitch` checkboxes**
    (front end): in `@nextcloud/vue` v9 the component's `mounted()` hook
    **throws** ("When using groups of checkboxes, the updated value will
    be an array.") when `name` is set while `modelValue` is not an array.
    `name` is for checkbox *groups* (and radios); a lone boolean
    checkbox must omit it, or the whole component tree fails to mount.
12. **App-version cache busting drives the deploy workflow:** the
    server's `.htaccess` serves every `.js`/`.css` with
    `Cache-Control: max-age=15778463` (~182 days) — `immutable` on top
    when the URL carries `?v=` — and the `?v=` suffix is the only cache
    buster there is. It carries two parts, `?v=<version hash>-<theming
    cachebuster>`: app styles' hash is `md5(<version>)[0:8]`, app
    scripts' hash is `md5` over **all installed apps' versions** plus
    the server version (`TemplateLayout::$versionHash`) — either changes
    when the app's `<version>` changes (verified on NC 34: 1.3.5 → 1.3.6
    changed both) — and the cachebuster is an instance value
    (`occ config:app:set theming cachebuster`) appended to every asset
    URL. Consequences: (a) the dev stack's `make nc-deploy` sets the
    cachebuster to a fresh timestamp after every deploy, so every deploy
    — same version included — changes every asset URL and the browsers
    refetch; a deploy by other means at an unchanged version busts
    nothing (same URLs, `immutable`); (b) keep `debug` off everywhere,
    test instances included: in debug mode the `?v=` suffix is omitted
    entirely (`TemplateLayout::getVersionHashSuffix()` returns `''`, for
    Chrome workspace mapping) while the ~182-day cache headers remain —
    constant URLs cached for months, the same staleness with no way to
    bust it; (c) the release `<version>` bump is what invalidates the
    cache on the user's production server — no cache purge needed;
    (d) a tab left open across a deploy keeps running the old bundle
    until reloaded — a plain reload picks up the new `?v=` URLs, no
    cache clearing needed.
13. **Autosave with a keepalive flush on unload** (front end): the grid
    persists through a debounced `POST /rows` (~0.6 s after the last
    change; saves are chained, so they reach the server in the order the
    grid made them); `beforeunload` re-sends any pending change with
    `fetch(…, {keepalive: true})` so the browser does not abort the
    request when the page goes away. Server-side removals (the import
    with "delete imported rows") supersede the local draft: the page
    re-reads the queue via `GET /rows` and hands the result to the grid,
    cancelling any pending autosave first. The preview and the import run
    the other way round: they **flush** the pending draft (and await any
    save in flight) before reading the queue server-side — a preview taken
    right after typing would otherwise plan the previously saved queue.
14. **Releases are tag-driven and automated**
    (`.github/workflows/release.yml`): pushing a `v*` tag — or a manual
    `workflow_dispatch` run taking the tag as an input (the workflow
    definition runs from the default branch, the code is checked out
    from the tag, so tags cut before the workflow existed can be
    released too) — checks the tag
    against the `<version>` in `info.xml` and `package.json`, packages
    the app with `make verify` (front-end build, the reproducible
    tarball, the app-store layout check — no tests; the test workflows
    cover the code), and publishes a GitHub release carrying
    `grocycompanion-<version>.tar.gz` (release notes: the matching
    `CHANGES.md` entry). That tarball is the installation artifact users
    are pointed at (README → Installation). Deliberately simpler than
    the app-store release flows: no signing, no push to the Nextcloud
    app store.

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
- **The (product, location, note) combination is unique per run**, not
  against stock entries already present in Grocy before the run.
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
- Requires **Nextcloud 35**, PHP ≥ 8.3 with `ext-bcmath`, and
  **Grocy ≥ 4.0** (the app's API surface is unchanged through 4.8.1).
  No other Nextcloud app is required.

## 12. Local end-to-end test stack

The project root ships a podman-based test stack (`Makefile` targets
`nc-up` / `grocy-up` / `nc-deploy` / `nc-down` / `nc-down-hard`,
documented in [`Development.md`](Development.md)):

- a `docker.io/nextcloud:35` container (sqlite; the `SQLITE_DATABASE`
  env var is required for the image's entrypoint to auto-install — the
  admin user/password vars alone are not enough);
- a real Grocy container (the local `grocy-deb:4.8.1` image — unmodified
  Grocy from the official release archive; no registry publishes a 4.8.1
  image), fresh DB, first login `admin` / `admin` (the image's entrypoint
  runs the schema migrations at boot), API key created under Settings →
  "Manage API keys";
- `ci/seed-grocy.sh` — a deterministic seed (units, locations,
  products, conversions, stock lots, chores, meal plan, shopping
  list) that the suites assert against: ten products (Apple, Milk,
  Butter + the sub product Kerrygold Butter, Egg, Dried mushrooms,
  Waxy potatoes + the sub products Ratte potatoes and Potato bags
  500g, Sea salt); Apple with one expired lot and one fresh lot, Milk
  with one fresh lot, the Waxy sub products stocked (300 g + 1 pack —
  the bags lot carrying a note the meal plan screen lists), Kerrygold
  Butter with 50 g, Sea salt with one opened lot (250 g) and one
  unopened (300 g) against its 400 g minimum and the
  `treat_opened_as_out_of_stock` flag on — the Shortfall screen's
  top-up is 100 g, the opened lot protecting nothing — and Egg, Dried
  mushrooms and the Waxy parent deliberately without stock; 4 chores
  (one due today, one overdue, one not due yet,
  one manually tracked); the meal plan screen's fixtures: one recipe
  ("Oat porridge", 2 base servings: Milk 1 l + Butter 200 g + Dried
  mushrooms 1 cup, the last in a unit without a conversion into the
  product's stock unit — the informational-line fixture) and eight
  meal plan entries around the seed day (a direct product entry today,
  the recipe +3 days, the Waxy potatoes 900 g +1 day — the sub
  products' stock covers 800 g, leaving the 100 g shortfall the screen
  shows, a product entry +10 days, one out of the +15 window, one in
  the past, one done, one note); and the shopping side: the built-in
  "Shopping list" plus a seeded "Seed list", five `seed:shop` entries
  (one done) counting toward the meal plan's needs — idempotent by the
  `seed:` note markers (stale marker entries are removed before the
  fresh set is created).

Both containers run on the shared `grocy-net` podman network, so the NC
container reaches Grocy by container name (`http://grocy`); the app's
per-user config uses that URL plus the API key. (Podman's default pasta
networking cannot be attached to a network later, which is why the
`Makefile` creates the containers with `--network grocy-net`.)

The full app behaviour (the Overview screen — metrics, product search
with lot listing and "not in stock" — the Meal plan screen: view
tabs, per-product needs + stock breakdown — the Shortfall screen: the
listed additions and the cart button's write — the sidebar — and the
Bulk import screen: queue editing + typeahead, autosave, preview,
import, partial failure, delete-imported) is exercised against this
stack in a browser: exact POST bodies, stop-at-first-failure with the
precise rejection message, queue-row removal after a successful import.
The Grocy side is verified via its REST API
(`GET /api/objects/stock_log` / `/api/stock` / `/api/chores` /
`/api/objects/meal_plan`).
