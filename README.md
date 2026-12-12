# Grocy companion (Nextcloud app)

Your [Grocy](https://grocy.info) at a glance, what your meal plan's next
15 days will need, plus bulk import of your shopping lists and deliveries
as stock entries — directly from Nextcloud, with an on-screen preview of
every request before anything is written.

| Overview | Meal plan | Bulk import |
|---|---|---|
| <img src="docs/overview.png" alt="Overview screen" width="300"> | <img src="docs/meal-plan.png" alt="Meal plan screen" width="300"> | <img src="docs/bulk-import.png" alt="Bulk import screen" width="300"> |

Grocy companion has three screens, reached from the app's sidebar:

**Overview** — the main screen. How many products you have, which of
them carry stock past their best-before date, which chores are due today
or in the past, and a product search: type (or pick) a product name and
its stock lots appear immediately — each lot's amount in the stock unit,
purchase date and best-before date — or the message that the product is
not in stock.

**Meal plan** — the shopping-planning screen. Over the next 15 days
(today through +14) it lists every product the meal plan's entries
require — direct product entries plus recipe entries expanded to their
positions — one row each: the product name, and the need as a single
sentence ("200 grams needed"), the shortfall, if any, appended in red
(", 100 short"). The amounts are in the product's stock unit (the
unit in its plural form when the amount is not exactly 1). The
per-product shortfall is the amount to shop for. Grocy stores the
plan's amounts in each product's stock unit, so the needs are exact;
each plan entry is shown with the amount Grocy itself displays for it
— a position's display unit, a variable amount as-is. A product's
stock also counts its sub products' lots — converted into the
parent's stock unit the way Grocy's own stock check does — listed
with the sub product's name. Each row shows its plan entries, stock
lots and shopping-list entries as stacked mini tables (a name click
hides them); a checkbox filters to what needs shopping. On narrow
screens the rows and the mini tables re-stack vertically.

**Bulk import** — the import surface. It keeps a per-user **import
queue** — a grid of text boxes you type your rows into — and transfers
them to a Grocy instance as stock entries (product lots,
`transaction_type: purchase`). The whole cycle happens inside
Nextcloud:

1. **Type** the rows (product, quantity, unit, location, note) into the
   queue grid, with typeahead that knows your Grocy's products, units and
   locations.
2. **Preview** — the page shows the complete plan and every request that
   would be sent, with secrets masked. Nothing is written.
3. **Import** — one button performs the requests to Grocy, with live
   per-row progress, and (by default) removes the imported rows from the
   queue.

The queue and the configuration are yours: per user, stored on the
server, autosaved as you type.

## Why use it

- **Bulk entry without the tedium.** Grocy's own interface records one
  stock entry at a time, and its CSV import works on a file outside your
  browser. Here you type a list of any length directly into Nextcloud and
  import it with one button.
- **You check before it lands.** The preview runs exactly the same
  pipeline as the import — read, validate, unit conversion, request
  preparation — and shows the resulting plan plus every HTTP request
  (method, URL, headers with the API key masked, JSON body). What you see
  is what will be sent.
- **All-or-nothing, with every reason.** Each row is validated before
  anything is written. If any row has a problem, *nothing* is imported and
  *all* the problems are listed together, row by row.
- **Exact amounts.** Quantities are converted into each product's stock
  unit with exact decimal arithmetic (bcmath — never floats, so no
  `1028.9999999999999` remainders that leave stock un-consumable), rounded
  to your Grocy `stock_decimal_places_amounts` setting.
- **Per user, no shared state.** Each person has their own queue and their
  own Grocy settings. Nothing is shared between users, nothing is
  admin-level, and no Nextcloud credentials are needed at all.
- **Grocy is only ever written to, as stock.** The app never creates or
  modifies products, locations or quantity units — and the Grocy API key
  is sent only to the Grocy base URL you configured.

## Features

**Overview screen**

- **Your Grocy at a glance.** Three metric cards — products (with
  how many of them carry stock right now), expired products
  (stock past due), chores due today
  or in the past — each with its detail list below (the expired
  products' names, dates and remaining amounts; the chores' names, due
  dates and how many days past they are).
- **Product search.** A search box that autocompletes from your
  Grocy's product names. Pick a suggestion (or type a full name) and
  the product's lots appear immediately in a table — amount in the
  stock unit (with the location underneath), purchase date,
  best-before date — soonest to expire first. A product
  with no stock says so. Every change to the box updates the listing
  below it instantly.
- **Read-only.** The Overview fetches from Grocy but writes nothing.

**Meal plan screen**

- **What the next 15 days need.** One box per product the meal plan's
  entries require over the window (today through +14): the product
  name, and the need as a single sentence — "200 grams needed" — then,
  while the shopping list counts toward the need, how much is already
  on it (", 100 on shopping list" — the bare amount, the unit is
  already stated), and the shortfall, if
  any, appended in red (", 100 short"); a covered product has no
  shortfall clause. A product whose recipe need cannot be converted
  into its stock unit (a position Grocy checks as "any amount in
  stock" whose unit has no conversion into it) instead carries
  ", maybe short" in red — go look in the pantry — and when nothing
  else is counted for it the need sentence states the typed amounts
  in their own units ("4.5 tablespoon needed"). The whole box is one button: clicking anywhere on
  the name or the sentence opens or closes the box (the boxes are open
  by default). The amounts are in the product's stock unit (the unit
  in its plural form when the amount is not exactly 1). The two metric
  cards up top count the products needed in the window and the
  products that stock and the shopping list do not cover. On narrow
  screens the box stacks: the name on its own line (the arrow at the
  line's right end), the sentence under it.
- **Recipe entries expanded.** An entry that references a recipe
  contributes the recipe's positions, scaled by the entry's servings
  against the recipe's base servings; nested recipes (a recipe that
  includes another recipe) scale the same way further down; positions
  flagged for round-up are rounded up; every amount lands in the
  product's stock unit, with exact decimal arithmetic. A position
  flagged "only check if any amount is in stock" stores its amount in
  the unit it was typed in (Grocy converts nothing in that mode): the
  need converts it into the stock unit the way Grocy's shopping list
  does, while the entry line shows the typed amount as Grocy shows it
  ("450 grams"). When no conversion from the position's unit into the
  product's stock unit exists the amount cannot be counted at all:
  the box states it in the typed unit and calls the shortfall
  "maybe short".
- **Where the stock is.** Each box is open by default, showing up to
  three stacked mini tables (a click anywhere on the box's header
  collapses it; the stock and shopping tables are absent while the
  product has no lots / entries): "Needed from the plan" (one row per entry — day, source: the
  recipe's name and servings, or the meal plan itself — and the amount
  with the unit Grocy displays for it), "In stock" (one row per lot —
  the product the lot belongs to (the sub product's name for a sub
  product's lot, the product's own name for its own lots), the amount,
  the storage location, the lot's note (a dash when it has none), the
  purchase date and the best-before date — soonest to expire first;
  the table is absent for a product with no lots) and "On the
  shopping list" (one row per counted entry — the product the entry
  belongs to (the sub product's name for a sub product's entry, the
  product's own name for its own entries), the amount with the unit
  Grocy displays
  for it, the shopping list's name (a dash when it has none) and the
  entry's note (a dash when it has none); the table is absent for a
  product without entries). On narrow screens the
  mini tables re-stack into vertical cards (each row a card, its
  cells as label / value lines).
- **Filter.** A checkbox above the list ("Only what needs shopping")
  shows only the products with a shortfall or an unconvertible need.
  The default order is the pantry's: by the product's default
  location, then the name — inventory-checking walks one location at
  a time.
- **Read-only.** The Meal plan fetches from Grocy but writes nothing.
  Entries outside the window, entries marked done, note entries and
  Grocy's auto-generated mealplan-day/-week pseudo-recipes are excluded.

**Bulk import screen**

- **A queue grid you build up over time.** One row at first; typing into
  the last row appends a fresh one below, and a row that becomes entirely
  empty is deleted again once you move on (the last row is always kept as
  the place to keep typing). The grid has five columns — product,
  quantity, unit, location, note — and empty cells are **filled down**
  from the closest non-empty row above (the note column is exempt), so you
  only spell out the values that change.
- **Typeahead that knows your Grocy.** On the product, unit and location
  fields, from three characters on, a dropdown of case-insensitive
  substring matches appears — most likely first (exact match, then
  prefix, then substring; at most eight candidates). **ENTER** commits
  the highlighted candidate, **tabbing out** commits the most likely one
  and moves to the next field, **ESC** (or any other unfocusing) dismisses
  without committing. Unit suggestions are product-aware: when the row's
  product matches a Grocy product, only the units that convert into that
  product's stock unit are offered.
- **Product defaults.** Enter a product name that matches a Grocy product
  in the last row and an empty unit field gains the product's default
  purchase unit, an empty location field its default storage area —
  already-typed values are never overwritten.
- **Fully keyboard-driven.** TAB / Shift-TAB walk the grid in row-major
  order; Arrow-Down / Arrow-Up move between rows in the same column (while
  the typeahead dropdown is open, the arrows move the highlighted
  candidate).
- **Autosave.** Every change is persisted to the server after a short
  pause (with a keep-alive flush on page unload, so the last keystrokes
  are not lost). The queue survives page reloads and browser restarts.
- **On-screen preview (dry run).** Run automatically on page load once
  configured, and re-run with the **Preview requests** button. It saves
  whatever you have typed but not yet auto-saved first, so the plan is
  always the rows you see in the grid — never a stale queue. Shows the
  plan — one row per queue row: product, quantity and unit as entered,
  the product's stock unit, the exact converted amount, location, note —
  plus every request that would be sent. It also *shows* the would-be
  queue-row removals without performing them.
- **Live import with progress.** The **Import into Grocy (N rows)** button
  performs the requests one at a time, directly from Nextcloud, while the
  page shows a progress bar and each row gaining a check mark as it is
  imported. It stops at the first failure and lists the rows that were
  already imported before it.
- **Optional queue trimming.** "Delete imported rows from the queue after
  a successful import" (checked by default) makes the queue a true queue:
  imported rows leave the grid.
- **A plan that keeps itself honest.** If an import runs in another tab or
  window, or the page is restored from the back/forward cache, the page
  notices, waits for the import to truly finish, and re-checks — you never
  have to re-press preview to see the truth.
- **Masked secrets.** The API key is displayed only as a masked prefix
  (e.g. `abcd…(masked)`); the raw key is never sent back to the browser.

## Requirements

- Nextcloud 30–35, PHP ≥ 8.1 with the `bcmath` extension
- Grocy ≥ 4.0 (older versions produce an actionable error message)
- No other Nextcloud app is required

## Installation

The app ships as a standard Nextcloud app package (a `.tar.gz` with a
single top-level `grocycompanion/` directory — the official app-store
format).  The Nextcloud administrator can install and enable this app.

**From the release tarball (the usual way):** every release tag carries
a GitHub release with the matching package attached —
<https://github.com/Rudd-O/grocycompanion/releases>. Download
`grocycompanion-<version>.tar.gz` and extract it into your Nextcloud
`apps/` (or `apps-extra/`) directory:

```sh
tar -xzf grocycompanion-<version>.tar.gz -C /path/to/nextcloud/apps/
```

Then enable **Grocy companion** on the admin screen (or ask your
administrator to).

**From this repository** (the `Makefile` builds the front end and produces
the package):

```sh
make package                                  # → build/grocycompanion-<version>.tar.gz
make install NC_APPS_DIR=/path/to/nextcloud/apps   # build + unpack into an instance
```

**From a source checkout, manually:**

```sh
npm ci            # reproducible install from package-lock.json
npm run build     # produces js/ + css/ (the front end is generated, not committed)
# then copy the runtime folders (appinfo/ img/ js/ css/ lib/ templates/)
# into apps/grocycompanion/ (or apps-extra/grocycompanion/) and enable it
```

After enabling, **Grocy companion** appears in the Nextcloud navigation.

## Configuration

Configuration is Nextcloud-native and **per user** — set it once per person,
in **Settings → Personal settings → Grocy companion** (no config file, no
admin-level settings):

1. **Create an API key in Grocy.** Grocy settings → *Manage API keys* →
   create a key with REST API access.
2. **Fill in the two values in Nextcloud:**
   - **Grocy base URL** — e.g. `https://grocy.example.org/` (the URL your
     Nextcloud server reaches Grocy at; a trailing slash is tolerated).
   - **Grocy API key** — the key from step 1. The raw key is never sent
     back to the browser, and saving an empty key keeps the stored one.

The settings page carries short hints for each value and a
getting-started block explaining where each one comes from. Until both
values are set, each screen shows exactly which one(s) are still missing
and an **Open settings** link — on the Bulk import screen the queue grid
is fully usable in the meantime (the typeahead waits for Grocy's
reference data); the Overview and the Meal plan show their
configuration-needed state instead of data.

## Using the app

The app opens on the **Overview** screen; the other features are accessible
using the left sidebar links.

1. Open **Grocy companion** from the navigation.
2. If prompted, open the settings page and fill in the two values.

### The overview page

1. On the Overview, try the product search: it lists any product's
   lots, or says the product is not in stock.

### The meal plan page

1. On **Meal plan**, each box says what the next 15 days need, what
   is already on the shopping list (it counts toward the need, as
   Grocy's own stock check does) and — in red — what is still short,
   so you can see what to shop for at a glance. The boxes show each
   product's plan entries, stock lots and shopping-list entries by
   default (a click anywhere on the box's header hides them); tick
   "Only what needs shopping" to filter. After changing your meal plan or shopping list in Grocy,
   press **Refresh** to update the screen.

### Bulk import

1. On **Bulk import**, type your rows into the import queue. Start
   typing a product, unit or location and pick a suggestion from the
   dropdown (ENTER, or just keep tabbing). Rows appear and disappear as
   you type; everything autosaves.
2. Press **Preview requests** (it also runs automatically on page load):
   review the plan and the requests that would be sent. If any row has a
   problem, a "Rows with problems" list shows every issue — fix the rows
   and preview again; nothing has been written.
3. Decide whether the imported rows should leave the queue (checkbox, on
   by default), then press **Import into Grocy (N rows)** and watch the
   rows get check marks one by one.

#### What happens to each row

On preview or import, every row goes through the same pipeline:

- the product must already exist in Grocy — looked up by exact,
  case-insensitive name;
- the location is matched case-insensitively against your Grocy location
  names (substring match; exactly one location must match);
- the quantity is converted into the product's stock unit using Grocy's
  own (resolved) quantity-unit conversions, with exact decimal
  arithmetic, rounded to your `stock_decimal_places_amounts`;
- the stock-entry note is the note you typed, or — when the row's note
  is empty — `<quantity> <unit>`; the (product, location, note)
  combination is unique within the run (later duplicates get ` (2)`,
  ` (3)`, … appended to their note);
- the row becomes `POST /api/stock/products/{id}/add` with
  `transaction_type: purchase` and the product's default stock label
  type. The best-before date is intentionally not set — Grocy applies
  the product's default best-before days.

Validation is strict and all-or-nothing: a product not found, a unit that
cannot be converted, a location matching zero or several locations, or a
bad quantity fails the *whole* run, with every problem listed.

#### Limits

The queue holds at most **500 rows** with at most **500 characters per
cell**. A row beyond the limits is rejected with a clear error.

## Development

Development (building the front end, packaging, the test suites,
the local podman stack, compatibility notes) is documented in
[`Development.md`](Development.md).
