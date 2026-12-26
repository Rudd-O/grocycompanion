# Grocy companion (Nextcloud app)

Your [Grocy](https://grocy.info) at a glance, what your meal plan's next
15 days will need, plus bulk import of your shopping lists and deliveries
as stock entries — directly from Nextcloud, with an on-screen preview of
every request before anything is written.

| Overview | Meal plan | Shortfall | Bulk import |
|---|---|---|---|
| <img src="docs/overview.png" alt="Overview screen" width="300"> | <img src="docs/meal-plan.png" alt="Meal plan screen" width="300"> | <img src="docs/shortfall.png" alt="Shortfall screen" width="300"> | <img src="docs/bulk-import.png" alt="Bulk import screen" width="300"> |

Grocy companion has a few screens, reached from the app's sidebar:

**Overview** — the main screen. How many products you have, which of
them carry stock past their best-before date, which chores are due today
or in the past, and a product search: type (or pick) a product name and
its stock lots appear immediately — each lot's amount in the stock unit,
purchase date and best-before date — or the message that the product is
not in stock.

**Meal plan** — the shopping-planning screen. This is intended to help
you (1) double-check inventory of the products you'll need (2) add
missing products to your shopping lists.

**Shortfall** — the shopping-list screen: it lists exactly what the
cart button would write — the entries the plan still misses and the
minimum-stock top-ups — and its header bar's cart button writes them.

**Bulk import** — lets you create an **import queue** — a grid of text
boxes you type your rows into — and transfers them to a Grocy instance
as stock entries (product lots, `transaction_type: purchase`), making
an effort to register each entry as a separate lot in Grocy.

Very useful when you have to store (and label) a dozen or more products
of the same thing — the Grocy UI would require enormous amounts of user
interaction, and insist on amending the last lot of a product you add,
whereas this interface is a keyboard-accessible grid that enforces
individual lots and also guesses omitted values based on the previous row.

The screens adapt to the window: on narrow ones (phone, portrait) the
Meal plan and Shortfall tables re-stack into vertical cards, the
Overview's detail lines wrap and the import grid scrolls horizontally
within its own region; on wider windows every screen keeps its wide
tables.

## Features

The app opens on the **Overview** screen; the other screens are reached
from the sidebar. First, fill in the two values in **Settings →
Personal settings → Grocy companion** (see [Configuration](#configuration)).

**Overview — your Grocy without opening it** (read-only: it fetches
from Grocy, writes nothing).

- **Three metric cards** — products (with how many carry stock right
  now), expired products (stock past their best-before date) and chores
  due today or in the past — each with its detail list below: names,
  dates, remaining amounts, how many days past they are. There is
  nothing to operate: it is the state of the pantry and the chores at a
  glance.
- **Product search** — type (or pick) a product name; the autocomplete
  knows your Grocy's products. Its lots appear immediately: amount in
  the stock unit, location, purchase date, best-before date — soonest
  to expire first — or that the product is not in stock. Use it to see
  what you have, and when it expires, before shopping or cooking.

**Meal plan — what the next 15 days need, and why** (read-only).

- **One box per product** the meal plan's entries require over the next
  15 days (today through +14): the need as a single sentence — "200
  grams needed" — how much is already on the shopping list (it counts
  toward the need, as Grocy's own stock check does), and the shortfall,
  if any, in red — the amount to shop for. Two tabs at the top switch
  the list between everything the window needs and only what needs
  shopping; each tab carries its count. The amounts are exact — recipe
  positions scaled by servings (nested recipes scale too), rounded up
  where flagged, in the product's stock unit — so no arithmetic is left
  to you. Use it to double-check inventory and to fill the shopping
  list.
- **"Maybe short"** — an ingredient with no unit conversion into the
  product's stock unit (2 tablespoons of paprika, say) cannot be
  counted: the box flags it in red, so you check the pantry yourself.
- **Where the number comes from** — each box, open by default (click
  the header to collapse), lists the plan entries, the stock lots and
  the shopping-list entries behind its figure; a product's stock
  counts its sub products' lots the way Grocy's own stock check does.
  Use it to see why a product is short before changing the plan or
  buying.
- The **To shop for** tab filters the list to the shortfalls; the
  default order is the pantry's (default location, then name), so
  checking walks one location at a time. After changing the meal plan
  or a shopping list in Grocy, press **Refresh**.

**Shortfall — what the plan still misses, entry by entry** (the table
is read-only; the cart button writes).

- **One row per shopping-list entry to be written** — the product, the
  amount (an update shows the amount it replaces, "500 → 700 grams"),
  the reason ("Needed for … on …" after the plan entry that caused it,
  or "Needed for minimum stock"), and what will happen to the entry:
  add, update, or no change. For each product the plan's needs are
  counted against the stock you have — your own lots plus the lots of
  its sub products — and what the stock does not cover becomes an
  entry — plus a top-up to the product's minimum stock when it has
  one. When a product has Grocy's "Treat opened as out of stock"
  option on, opened lots don't count toward that minimum — the plan's
  needs still count them (they're on the shelf). Products the plan
  never mentions but that sit below their minimum stock are listed the
  same way. The amount an entry carries
  is written in the unit it names: your Grocy's conversions express
  it in the product's purchase unit (converted exactly) when they can,
  and its stock unit otherwise — the amount and its unit always
  agree.
- **Crossed-out entries are left alone** — they count as bought and on
  their way, and only what they do not cover is added; the covered
  amount shows under the row's amount.
- **The cart button** writes the listed entries into the Grocy
  shopping list, then reloads the table. Entries that already match are
  updated in place, so pressing the button twice duplicates nothing.

**Bulk import — your shopping list or a delivery, as stock entries,
with a full preview before anything is written.**

1. **Type** the rows into the queue grid — product, quantity, unit,
   location, note. The typeahead knows your Grocy's products, units and
   locations (ENTER commits the highlighted suggestion, tabbing out
   commits the most likely one, ESC dismisses; unit suggestions are
   product-aware — only units that convert into that product's stock
   unit); empty cells fill down from the row above; a matching product
   fills its default unit and location; the grid is fully
   keyboard-driven and everything autosaves, so the queue survives
   reloads. Limits: 500 rows, 500 characters per cell.
2. **Preview** — press **Preview requests** (it also runs on page
   load): the complete plan and every request that would be sent, with
   secrets masked; nothing is written. Every row is validated before
   the first write — a product that does not exist, a unit that cannot
   be converted, a location matching zero or several places, or a bad
   quantity fails the whole run, listing every problem at once. Fix
   the rows and preview again; nothing half-imports.
3. **Import** — press **Import into Grocy (N rows)**: the requests go
   one at a time, each row gaining a check mark as it lands; the run
   stops at the first failure. Imported rows leave the queue afterwards
   (checkbox, on by default) — the grid is a true queue.

Each row becomes a purchase stock entry — a product lot added through
Grocy's API: the note is the one you typed, or `<quantity> <unit>`
when the note is empty; the best-before date is left to Grocy's
per-product defaults, so the lots look like the ones Grocy's own forms
create. The queue and the configuration are yours — per user, stored
on your Nextcloud server.

## Requirements

- Nextcloud 35, PHP ≥ 8.3 with the `bcmath` extension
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

Changing a value takes effect without reloading an open screen: the
Bulk import screen re-reads the configuration before every **Preview
requests** run (and when the tab comes back to the foreground), so a
corrected URL or key shows up in the next preview — and a configuration
completed in the settings page turns the screen's needs-config state
into the preview on its own.

## Development

Development (building the front end, packaging, the test suites,
the local podman stack, compatibility notes) is documented in
[`Development.md`](Development.md).

## License

GNU Affero General Public License version 3.0 (`AGPL-3.0`) — the same
license `appinfo/info.xml` declares. See [LICENSE](LICENSE).
