# CHANGES

Concise change log. Newest first; a few literal lines per entry.
Updated on every release (see `AGENTS.md` → Releasing).

## 1.3.2 (app) — 2026-12-04

Meal plan: a recipe position or a product entry whose unit has no
conversion into the product's stock unit no longer aborts the screen
with a setup error — such positions exist in real data (a conversion
removed after the position was created, or data predating Grocy's
conversion check). The entry is now shown in its own unit with an
informational line naming the product and the missing conversion, and
is not counted in the needed amount (or its shortfall).

Meal plan: a product entry's amount is in the entry's own unit
(`product_qu_id`, null meaning the stock unit) and is now converted
into the product's stock unit like a recipe position — it was used
as-is before, which undercounted entries created in a non-stock unit
(e.g. 2 kg of a gram-stocked product read as 2 g).

Meal plan screen: the stock unit moves from the grey "(stock unit: …)"
next to the product name to the need / have / short amounts.

The test stack seeds such a position (Dried mushrooms, 1 cup; stock
unit pack) and the seed's product entries carry `product_qu_id`.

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
