# CHANGES

Concise change log. Newest first; a few literal lines per entry.
Updated on every release (see `AGENTS.md` → Releasing).

## 1.5.0 (app) — 2026-12-26

- **Bulk import: a settings change reaches the preview without
  reloading the page** — the screen took the Grocy configuration as a
  one-shot snapshot at load: editing or completing it in the personal
  settings left the preview action and the needs-config panel driven by
  the stale snapshot, and the re-sync paths (back/forward-cache
  restore, tab foreground) gated on its stale `hasConfig`, so the
  correct preview only showed up after leaving the page and returning.
  Every preview now re-reads the configuration (`GET /config`) before
  planning — refetching the typeahead data when it changed — and the
  re-sync paths re-read it before they gate on it. Spec §4.3, the
  README, NCTESTS and two new E2E tests (`import.spec.ts`) say so.
- **Shortfall: opened stock no longer protects the minimum** — when a
  product has Grocy's "Treat opened as out of stock" flag on, the
  minimum-stock top-up is computed against the unopened lots: the
  plan's rows still count every lot and consume the opened ones first
  (Grocy's own consumption order), so with no plan rows the top-up
  equals Grocy's `amount_missing`; the screen's available is unchanged.
  Spec §4.5, the L1 scenarios (Salt/Pepper, Brine, Pickle, Thyme),
  the seed fixture (Sea salt) with its E2E test and the README say
  so.
- **Nextcloud 35 is the minimum supported version** (info.xml
  min-version 35; the PHP floor rises to 8.3 — the NC 35 requirement):
  the CI matrices collapse to Nextcloud 35 (and the workflow push
  triggers are fixed to `master`, the default branch), the local stack
  runs `nextcloud:35`, and the deprecated `IConfig` user-value methods
  are ported to `OCP\Config\IUserConfig` (ConfigService, QueueService,
  ImportState).
- **Grocy 4.8.1**: the dev stack's Grocy container and the CI Grocy
  image are 4.8.1 — the local `grocy-deb` image is now built from the
  official Grocy release archive (sha256-checked; no registry publishes
  a 4.8.1 image), and its entrypoint runs the schema migrations at boot
  (fresh container: schema + admin user; upgraded container: the new
  migrations). The app's Grocy API surface is unchanged across
  4.6.0 → 4.8.1 (verified against the release archives' OpenAPI specs:
  only additive endpoints and fields).
- **Tests run against any populated stack**: the functional suite (L3)
  picks its test products from the instance's own Grocy data instead of
  seed fixtures — CI seeds a fresh stack; a stack holding real data runs
  unchanged.
- **Bulk import typeahead**: the reference payload's per-product unit
  pools (`units_by_product`) are keyed by the listed active products
  only — they no longer carry entries for inactive products (the grid
  never shows those; found by the integration suite against a real
  Grocy holding inactive products with conversions).

## 1.4.0 (app) — 2026-12-21

Meal plan / Shortfall: a new **Shortfall** screen (sidebar, below Meal
plan) lists what the plan still misses — one row per shopping-list
entry to be written: the amount, the note, and the action (Add /
Update / Keep / No change) — and its header bar's cart button writes them:
`GET /meal-plan/shop-missing/preview` lists the groups (computed
server-side by the pure `MealPlan::shoppingEntries`: per product the
plan's needs are counted against the stock, each need that drives the
stock below zero becomes an entry "Needed for <source> on <day>"
(the recipe named without its servings count, so the note — part of
the match key — survives a plan entry's servings changing later in
the week), and a non-zero minimum stock above the remainder adds a
top-up "Needed for
minimum stock"), and `POST /meal-plan/shop-missing` writes them and
the screen re-fetches its table. Additions are grouped by (product,
display unit, note); a crossed-out entry is never amended — it counts
as a purchase in transit, and its group writes only the remainder
(need − covered) to the list's active entry or a new one, a covered
need being skipped — while a matching active entry is updated in
place, so pressing the button twice updates the same entries instead
of duplicating them.

The list also covers products outside the plan window that sit below
their minimum stock, counting their stock the same way a window
product's does: its own lots plus its active direct sub products'
lots. Additions write the amount converted into the unit they carry —
the purchase unit when Grocy's resolved conversions express it (exact
decimal arithmetic), else the stock unit — never the stock-unit amount
under a purchase-unit label (Grocy's own below-minimum auto-add writes
that; this does not mirror it).

The screens are responsive: below 720 px the Meal plan and Shortfall
tables re-stack into vertical cards (the Meal plan screen's
mini-table pattern — headers hidden, one card per row, label / value
lines sharing one value track), the Overview's detail lines wrap and
the import queue grid scrolls horizontally within its own region; the
Shortfall action column never breaks mid-word.

The screens' help copy was reworded and unified: the Shortfall intro
lists what the table holds and what the cart button amends, the Bulk
import subtitle describes the queue → **Preview requests** flow, and
both share the Overview's body-copy subtitle style.

Meal plan: the two metric cards are the list's view tabs now —
"Products" (everything the next 15 days need) and "To shop for" (only
what needs shopping: a non-zero shortfall or unconvertible positions)
— each carrying the count of the list it switches to, so the number on
a tab and the boxes below it always agree; they replace the cards and
the "Only what needs shopping" checkbox. The heading carries the
window as an italic, subdued annotation — "for the next 15 days".
Pinned by the meal-plan E2E spec.

## 1.3.10 (app) — 2026-12-21

Meal plan: a recipe's `base_servings` is no longer truncated to an
integer when scaling a meal plan entry's positions — Grocy recipes
carry fractional base servings (e.g. 2.5) and the API delivers them
as a number, so the scale is now the exact decimal division (the same
for nested recipes' child base). Before, a 2.5-base recipe planned at
2.5 servings scaled by 2.5/2 = 1.25: the recipe's 0.5-box (500 g per
box) spaghetti position read "312.5 grams needed" where Grocy itself
says 250. It now reads 0.5 boxes / 250 grams, as Grocy does.
Non-positive or malformed base servings still degrade to 1. Pinned by
the MealPlan scenario suite (fractional base, direct and nested).

License: the repository now carries the AGPL-3.0 license text
(LICENSE) — the license `appinfo/info.xml` already declares — with a
note at the end of the README.

README: the Features and Using the app sections merged into one —
per feature, how to use it and why it is useful, in concise language.

README: a table of the three screens' screenshots (`docs/`,
fixed-width thumbnails) right after the introduction.

Packaging: `make verify` dumps the package listing to `build/listing`
once and runs its `head`/`grep` checks against the file — piping tar
into `head`/`grep -q`, which exit at the first line they need, closed
the pipe under tar and printed harmless "tar: stdout: write error"
noise in the release logs.

## 1.3.9 (app) — 2026-12-12

Release pipeline: pushing a `v*` tag runs
`.github/workflows/release.yml` — it checks the tag against the versions
in `appinfo/info.xml` and `package.json`, builds the package
(`make verify`: front end, the reproducible tarball, the app-store
layout check — no tests), and publishes a GitHub release carrying
`grocycompanion-<version>.tar.gz` (notes: the change log entry for the
version). The workflow also runs manually (Actions → Run workflow, or
`gh workflow run release.yml -f tag=vX.Y.Z`) with the tag as an input —
the app is checked out from that tag, so even tags cut before the
workflow existed can be released. README.md → Installation points users
at the release tarball. No app-store signing or push — deliberately
simpler than the app-store release flows.

## 1.3.8 (app) — 2026-12-12

Meal plan: a recipe position flagged "only check if any amount is in
stock" (`only_check_single_unit_in_stock`) no longer has its amount
counted as if it were in the product's stock unit — Grocy stores such
a position's amount in the position's own unit (its form converts
nothing in that mode). When a conversion from that unit into the
product's stock unit exists the need converts it through the resolved
conversion, the one Grocy's own shopping-list flow applies; the entry
line keeps showing the typed amount as Grocy does. Before, a 450 g
position of a product stocked in bags read "450 bags needed"; it now
reads 0.45 bags, covered by the 3.57 bags in stock. When no conversion
exists the position is unconvertible: its amount counts as zero, the
box states it in the typed unit ("4.5 tablespoon needed") and its
shortfall clause reads ", maybe short" in error red instead of a
fabricated number; the "only what needs shopping" filter keeps such
products. The product boxes come in pantry order — by the product's
default location, then the name (an unresolvable location last) — so
inventory-checking walks one location at a time instead of the
shopping order (largest shortfall first). Pinned by the MealPlan
scenario suite.

## 1.3.7 (app) — 2026-12-08

Bulk import: the stock-entry note is the row's own note value; the
`<quantity> <unit>` text is only the fallback for a row whose note is
empty. Uniqueness is scoped to the (product, location, note)
combination among the entries of the run: the first entry with a
combination keeps its note, and each later entry repeating it gets
` (2)`, ` (3)`, … appended to its note.

## 1.3.6 (app) — 2026-12-07

Bulk import: pressing "Preview requests" (or importing) right after
typing no longer plans the previously saved queue — the preview and the
import flush the grid's debounced autosave (and wait for any save
already in flight) before reading the queue server-side, so the plan is
always the rows visible in the grid. Autosaves are queued after one
another, so the server's queue ends up as the grid's latest rows even
when saves overlap; a preview whose flush failed reports the failure
instead of showing a stale plan.

## 1.3.5 (app) — 2026-12-05

Meal plan: in the narrow-mode stacked rows the label / value lines
sit on a grid shared by the box's three tables, whose label column
takes the widest label's own width (max-content) and whose values
take the rest, so the values of every row — in all three tables —
start at the same place; the amount value reads next to its label
instead of at the card's right edge (the wide table's
right-alignment leaked into the rows, where there is no column to
align against). The wide table keeps its right-aligned
amounts. The shopping-list clause of the need sentence is the bare
amount on "on shopping list" — the unit is already stated in the
needed clause. The "In stock" and "On the shopping list" tables now
name the product on its own rows too (before blank — a product's own
lot or entry carried no product, which is not a state Grocy has).
The box header (the product name and the need sentence) sits on the
app's grey surface again (before plain on the white box). The
stacked rows no longer bold the identity cell (the day, the product
name). The "In stock" table — title and table — is absent for a
product without lots, and the "On the shopping list" table for a
product without entries (before the empty-state lines "No lots in
stock." and "No entries on the shopping list."). In the stacked
layout the tables' titles and the row cards are spaced evenly
(before the wide layout's 16px inter-table gap also ran under the
titles).

## 1.3.3 (app) — 2026-12-05

Import messages now refer to queue rows by their position in the queue
(row 1, row 2, …) instead of a fragment of the row's internal UUID —
in the error list, the plan table's Row column, the plan/progress
lines, the queue-removal request target, the result log, and the "rows
already imported" list. The UUID stays in the hover tooltip and in the
API, where rows are actually addressed.

The app page's JavaScript bundle went from 2,099 kB to 356 kB
(115 kB gzipped), and the settings entry's from 2,008 kB to 134 kB
(51 kB gzipped). The screens import the `@nextcloud/vue` components
they use through per-component subpath imports instead of the
package's barrel entry, so each build only contains the components
its screens render. The build now also writes one stylesheet per
entry — it previously assumed the two entries shared one stylesheet,
which was true while the barrel imports made them identical and is no
longer the case.

Meal plan: each product is now its own box, and the entire box
(name + need sentence) is the discloser — a click anywhere on it
opens or closes the box (before, only the product name was the
button). On narrow screens the name sits on its own line with the
arrow at the line's right end, so the name's left margin lines up
with the sentence below it.

The Meal plan screen now shows what is already on Grocy's shopping
list: each product's row carries its shopping-list entries (its own,
plus its sub products' — the same counting rule as the sub products'
stock), and their amount counts toward the need, so the shortfall is
what stock and the list together do not cover (done entries count
too, as in Grocy's own fulfillment view). The need sentence gains a
", N <unit> on the shopping list" clause while the list counts, and
each opened row gains a third mini table, "On the shopping list".

The page's top row (title + actions) no longer scrolls away. Each
screen now renders its own `NcAppContent` with the screen name as
`page-heading` (driving the document title, as in the Files app),
and the app's CSS makes `main#app-content-vue` a non-scrolling
flex column (the Files app's mechanism): the header row stays in
place while the screen's own scroll region scrolls.

## 1.3.2 (app) — 2026-12-04

Meal plan: the amounts Grocy stores (a recipe position's amount, a
meal plan product entry's amount) are in the product's stock unit —
the position's `qu_id` and the entry's `product_qu_id` are display
units only. Every entry is now counted in the stock unit (before, a
product entry's amount was read in the entry's own unit, which
undercounted entries created in a non-stock unit — e.g. 2 kg of a
gram-stocked product read as 2 g), and each entry shows the amount
Grocy itself displays for it: a position's amount converted into
its display unit (a `variable_amount` as-is; the raw amount in the
display unit when the position is flagged
`only_check_single_unit_in_stock` or has no conversion into it —
such positions used to abort the screen with a setup error), a
product entry's amount in the stock unit. Positions flagged
`not_check_stock_fulfillment` are skipped, like Grocy's stock check.

Meal plan: a product's stock now counts its sub products' lots, the way
Grocy's own stock check does (its `stock_current` aggregation,
`amount_aggregated`). The stock side is fetched through the per-product
endpoint's `include_sub_products=true` parameter (Grocy ≥ 2.6): the
product's own lots plus its active direct sub products' lots, each
converted into the parent's stock unit through the sub product's
resolved stock-unit → parent-stock-unit conversion (factor 1 when no
conversion to the parent's unit exists). Direct sub products only, as
Grocy's `products_resolved` (grandchildren are not rolled up). Sub
product lots are listed with the sub product's name.

Meal plan screen: the per-product rows become a Files-style table —
no header row; each row says the product name and its need as one
sentence ("200 grams needed"), the shortfall, if any, appended in
red (", 100 short") — a covered product carries no shortfall clause.
The rows are open by default (a name click collapses them) and each
expands into two mini tables, stacked vertically — the plan's
entries (Day | Source | Amount) and the stock lots (Product | Amount
| Location | Note | Purchased | Expires; the lot's note, a dash when
it has none). A checkbox filters to the products with a shortfall
("Only what needs shopping"); the order is the server's (shortfall
first, then the larger need, then the name). On narrow screens the
rows become cards and the mini tables re-stack into vertical cards
(each row a card, its cells as label / value lines).

Meal plan: the name column now takes the full remaining table width —
the need sentence keeps its single line and sizes its own column,
where before the name column was a fixed 30 %. Long product names
wrap to the remaining width instead of stretching the table past it
(the core table rule, white-space: nowrap, had kept the cells from
wrapping at all); a name without break opportunities breaks
mid-name.

Units: every "amount + unit" display uses the unit's plural form
when the displayed amount is not exactly "1" (Grocy's quantity
units carry a singular name and a plural name): the need / have /
short amounts, the plan's entry amounts, the stock lot amounts, and
the Overview product search's lot rows and expired products' "…
left" lines. The meal plan, overview and product search payloads
carry a `units` map (singular → plural) for the unit names they
display. The stock unit moves from the grey "(stock unit: …)"
next to the product name into the amounts themselves.

The test stack seeds the display-unit cases (Oat porridge: Milk
1000 ml shown as 1 l, Dried mushrooms 1 pack shown as 1 cup), the
seed's product entries carry `product_qu_id`, and the seed's units
carry `name_plural`.

Screen: the state colors (shortfall, progress states, config
status) now use the readable `-text` tokens instead of the pale
background tints, and the grey secondary text no longer carries an
extra opacity dimming.

All screens: the Files-app top row — the sidebar toggle, the page
heading on the row (one line, body size, medium weight) and the
actions on the row; the screens' descriptive copy is body text below
the row (the meal plan's window subtitle is dropped). Overview and
Meal plan refresh is now a symbolic icon button. The action buttons
(Preview requests, Import into Grocy, Save settings) are fixed to
the primary variant they were meant to be (they rendered secondary).

## 1.3.1 (app) — 2026-12-04

New screen: **Meal plan** (route `/meal-plan`, read-only endpoint
`GET /meal-plan-data`). It lists every product the meal plan's entries
require over the next 15 days (today through +14) — direct product
entries plus recipe entries expanded to their positions (servings
scaled against the recipe's base servings, nested recipes, round-up
positions, converted into the product's stock unit, exact decimal
arithmetic) — and each product's remaining stock lots (location,
amount, best-before date), so the per-product shortfall is the amount
to shop for. Entries outside the window, done entries, note entries
and Grocy's mealplan-day/-week pseudo-recipes are excluded. Third
sidebar item; L1 scenario, L2 initial-state, L3 HTTP and L4 browser
tests; the seed now creates one recipe and meal plan entries around
the seed day (idempotent by note marker).

## 1.2.6 (app) — 2026-11-19

Lot table: the Purchased and Expires columns are now fixed-width, so
the header labels align with the date values in every row (the
columns were auto-sized per row, which offset the headers).

## 1.2.5 (app) — 2026-11-19

Product search lot table: one column each for **Purchased** and
**Expires** (best-before); the lot's **location** is a gray subline
under the amount; the icon column is removed. Each lot now carries
its location in the `GET /product` payload (resolved from
`/api/objects/locations`).

## 1.2.4 (app) — 2026-11-19

Refined the Overview screen's display (no logic change):

- **Products card** — the big number is now how many products carry
  stock right now (a new `products.in_stock` in the summary, counted
  from stock rows with a positive amount); the subtitle reads
  "in stock".
- **Metric cards** — all three now share one plain style: no colored
  numbers and no alert border (the earlier red/error tint on the
  Expired and Chores cards is gone).
- **Product search result** — a product's lot list is rendered in the
  Nextcloud Files table look: a header row (Amount / Best before), one
  file-style icon per lot, the amount with a gray "purchased …"
  subline, and the best-before date on the right.
- The expired-products card subtitle is now the shorter "stock past
  due".

## 1.2.0 (app) — 2026-11-19

Re-scoped from "Grocy Importer" to a Grocy companion with two screens:

- **Rename** — app id `grocyimporter` → `grocycompanion`, namespace
  `OCA\GrocyCompanion`, all routes, bundles, IConfig app name and
  prefixes. Values stored by the old app (queue, settings) sit under
  `grocyimporter` and are not carried over.
- **Standard sidebar** — `NcAppNavigation` with the two screen links;
  the app now opens on the Overview screen.
- **Overview screen (new main screen, `/`)** — read-only summary from
  the user's Grocy: total products, expired products (stock past its
  best-before date), chores due (today or in the past, against the
  next-due times Grocy itself computes — manually tracked chores never
  due), each with a detail list. Read-only endpoints `GET /overview`
  and `GET /product`.
- **Product search** — autocompleting box; a typed or selected product
  instantly lists its lots (amount + stock unit, purchase date,
  best-before date, soonest to expire first) or says it is not in
  stock; every change to the box updates the listing immediately
  (per-name cache, in-flight requests superseded).
- **Bulk import screen** — the previous main screen (queue grid,
  preview, import) moved to `/bulk-import`.
- **Grocy 4.7 alignment** — the overview logic follows the live API
  (`/api/stock`, `/api/chores`, `/api/stock/products/{id}/entries`).
- **Seed script** — the Grocy seed now also creates the overview
  state: an expired Apple lot plus a fresh one, a fresh Milk lot, Egg
  deliberately without stock, and 4 chores (due today, overdue, not
  due, manually tracked).
- **Tests** — new L1 `OverviewTest` (scenario + unit), L2 per-screen
  initial state (13 routes), L3 `OverviewHttpTest` (cross-checked
  against Grocy's own API), L4 `overview.spec.ts` (7 browser tests).
  Suite totals: L1 294 assertions / 7 tests · L2 27 · L3 26 · L4 22.

## 1.1.3 (app) — 2026-11-18

Fixed two queue-grid (RowGrid) defects:

- Backspace no longer drops focus when it deletes a row: the active
  cell is tracked by the row's stable id and refocused by DOM lookup
  (`data-row-id`); an empty row that is not the last is deleted on
  blur, and the focused row is never deleted.
- Typeahead no longer stalls from the third character: dropped
  `localeCompare` from the match hot path in favour of a bytewise
  tie-break over already-lowercased candidates.

Added four Playwright regression tests (backspace keeps focus ×3;
third character per keystroke). E2E is now 15 tests.

## 1.1.2 (app) — 2026-11-17

Built out the full test suite per `NCTESTS.md`, six layers, all wired
into CI:

- L0 lint (php -l, the front-end build, the package layout);
- L1 PHPUnit unit suite, dual-running the same 242 assertions as the
  standalone `make test` runner;
- L2 in-process integration (boot, routes, initial state, settings
  round-trip and per-user isolation, queue contract, reference/preview);
- L3 functional over real HTTP against a real Grocy (auth contracts,
  config, queue, preview + import verified on the Grocy side);
- L4 Playwright E2E (settings, queue grid, preview + import with
  Grocy-side verification, failure path);
- L5 CI workflows (NC 30–35 matrix, a `nextcloud` service, a `grocy`
  service seeded by `ci/seed-grocy.sh`).

The E2E layer found and drove the fix of the RowGrid column
index/name bug.

## Earlier (app)

- Replaced the Nextcloud Tables input with the app's own per-user
  import queue: a grid of text boxes with typeahead for products,
  units and locations, product-default auto-fill, arrow-key
  navigation, and server-side autosave/restore. The Nextcloud Tables
  app is no longer used anywhere.
- Removed all `\OCA\` API usage from the app; everything outside the
  app's own `OCA\GrocyImporter` namespace now uses `\OCP\` only
  (verified by grep).
