#!/usr/bin/env bash
#
# SPDX-FileCopyrightText: 2026 Grocy Importer contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Seed a Grocy instance with the reference data the grocycompanion test
# suites expect (units, locations, products, QU conversions, test API
# key). Idempotent: safe to run repeatedly; existing objects are
# detected by name and skipped.
#
# How it works:
#   1. Wait until Grocy answers HTTP on its login page.
#   2. Run ci/grocy-bootstrap.php INSIDE the grocy container: a fresh
#      container never reaches grocy's PHP root route (the web root
#      serves the SPA directly for "/"), so its database stays empty
#      until the schema migration runs — the bootstrap is that
#      trigger, and it also installs the fixed test API key when the
#      api_keys table is empty.
#   3. Hand the database file back to the app user (the bootstrap runs
#      as root, the grocy web app runs as the image's app user).
#   4. Create everything else through the REST API.
#
# A fresh grocy ships with the units Piece/Pack, the location Fridge
# and one admin user — and nothing else. grocy auto-creates the
# inverse of every QU conversion, so only one direction per pair is
# seeded.
#
# Environment (all optional):
#   RUNTIME          container runtime: docker or podman (default: whichever
#                    of the two is on PATH)
#   GROCY_CONTAINER  grocy container name (default: grocy)
#   GROCY_HOST       URL the grocy web app answers on (default:
#                    http://localhost:8090)
#   GROCY_SEED_KEY   API key to install when none exists (default: the fixed
#                    value the test suites already use)
#   GROCY_WAIT_S     seconds to wait for grocy to boot (default: 300)

set -euo pipefail

GROCY_CONTAINER="${GROCY_CONTAINER:-grocy}"
GROCY_HOST="${GROCY_HOST:-http://localhost:8090}"
GROCY_SEED_KEY="${GROCY_SEED_KEY:-1c7ff45ddc8c3661735bd201787fa0c09acf043420392801}"
GROCY_WAIT_S="${GROCY_WAIT_S:-300}"

# --- container runtime -------------------------------------------------------
RUNTIME="${RUNTIME:-}"
if [ -z "$RUNTIME" ]; then
	if command -v podman >/dev/null; then
		RUNTIME=podman
	elif command -v docker >/dev/null; then
		RUNTIME=docker
	else
		echo "error: neither podman nor docker found — set RUNTIME" >&2
		exit 1
	fi
fi
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# REST call with the seeded key; prints the response body.
rest() {
	local method="$1" path="$2" body="${3:-}"
	if [ "$method" = "GET" ]; then
		curl -fsS "$GROCY_HOST$path" -H "GROCY-API-KEY: $GROCY_SEED_KEY"
	else
		curl -fsS -X "$method" "$GROCY_HOST$path" \
			-H "GROCY-API-KEY: $GROCY_SEED_KEY" \
			-H 'Content-Type: application/json' \
			-d "$body"
	fi
}

# --- wait for the web app ----------------------------------------------------
echo "seed-grocy: waiting for $GROCY_HOST …"
deadline=$(( $(date +%s) + GROCY_WAIT_S ))
while :; do
	code="$(curl -s -o /dev/null -w '%{http_code}' "$GROCY_HOST/login" || true)"
	case "$code" in
	200 | 302)
		break
		;;
	esac
	if [ "$(date +%s)" -ge "$deadline" ]; then
		echo "error: grocy did not come up at $GROCY_HOST within ${GROCY_WAIT_S}s" >&2
		exit 1
	fi
	sleep 2
done

# --- in-container bootstrap: migration + API key ------------------------------
"$RUNTIME" cp "$SCRIPT_DIR/grocy-bootstrap.php" "$GROCY_CONTAINER:/tmp/grocy-bootstrap.php"
"$RUNTIME" exec "$GROCY_CONTAINER" php /tmp/grocy-bootstrap.php

# The bootstrap ran as root; give the database (and any journal/WAL
# sidecars) back to the app user so the web app can write to it.
"$RUNTIME" exec "$GROCY_CONTAINER" sh -c '
	for f in /config/data/grocy.db /config/data/grocy.db-journal /config/data/grocy.db-wal; do
		if [ -e "$f" ]; then
			chown --reference=/config/data/config.php "$f"
		fi
	done
'

# --- REST seed (idempotent by name) -------------------------------------------
echo "seed-grocy: seeding $GROCY_HOST …"

# -- units ---------------------------------------------------------------------
# The singular → plural form of each seed unit (Grocy's name_plural):
# the app shows "amount unit" in the plural form unless the amount is
# exactly 1.
UNITS_JSON="$(rest GET /api/objects/quantity_units)"
unit_id() { jq -r --arg n "$1" '.[] | select(.name == $n) | .id' <<<"$UNITS_JSON"; }

declare -A UNIT_PLURAL=(
	[g]=grams [kg]=kilograms [ml]=milliliters [l]=liters
	[pcs]=pieces [cup]=cups [pack]=packs
)
declare -A UNIT_ID
for name in g kg ml l pcs cup pack; do
	id="$(unit_id "$name")"
	if [ -z "$id" ]; then
		id="$(rest POST /api/objects/quantity_units "{\"name\":\"$name\",\"name_plural\":\"${UNIT_PLURAL[$name]}\"}" | jq -r '.created_object_id')"
		echo "  created unit $name (id $id)"
	else
		# Idempotent: a unit from an older seed run (before the plural
		# forms existed) gets its name_plural set.
		current="$(jq -r --arg n "$name" '.[] | select(.name == $n) | .name_plural // ""' <<<"$UNITS_JSON")"
		if [ "$current" != "${UNIT_PLURAL[$name]}" ]; then
			rest PUT "/api/objects/quantity_units/$id" "{\"name\":\"$name\",\"name_plural\":\"${UNIT_PLURAL[$name]}\"}" >/dev/null
			echo "  updated unit $name: name_plural → ${UNIT_PLURAL[$name]}"
		fi
	fi
	UNIT_ID[$name]="$id"
done

# -- locations -------------------------------------------------------------------
LOCATIONS_JSON="$(rest GET /api/objects/locations)"
loc_id() { jq -r --arg n "$1" '.[] | select(.name == $n) | .id' <<<"$LOCATIONS_JSON"; }

FRIDGE_ID="$(loc_id Fridge)"
if [ -z "$FRIDGE_ID" ]; then
	echo "error: built-in location 'Fridge' missing — not a vanilla grocy?" >&2
	exit 1
fi
FREEZER_ID="$(loc_id Freezer)"
if [ -z "$FREEZER_ID" ]; then
	FREEZER_ID="$(rest POST /api/objects/locations '{"name":"Freezer","is_freezer":true}' | jq -r '.created_object_id')"
	echo "  created location Freezer (id $FREEZER_ID)"
fi
PANTRY_ID="$(loc_id Pantry)"
if [ -z "$PANTRY_ID" ]; then
	PANTRY_ID="$(rest POST /api/objects/locations '{"name":"Pantry"}' | jq -r '.created_object_id')"
	echo "  created location Pantry (id $PANTRY_ID)"
fi

# -- products ----------------------------------------------------------------------
# qu_id_purchase is NOT NULL in the schema, so every product payload carries
# the full quantity-unit set.
PRODUCTS_JSON="$(rest GET /api/objects/products)"
prod_id() { jq -r --arg n "$1" '.[] | select(.name == $n) | .id' <<<"$PRODUCTS_JSON"; }

# Prints the product id to stdout (logging goes to stderr). The optional
# fourth argument is the parent product's id (the product is created as
# its sub product); the optional fifth is no_own_stock (a product that
# is only stocked through its sub products, as in Grocy's UI); the
# optional sixth is min_stock_amount and the seventh
# treat_opened_as_out_of_stock — set at creation; an existing product
# is returned as it is, so the fields ride the first creation.
product_id() {
	local name="$1" unit="$2" location="$3" parent="${4:-}" no_own_stock="${5:-}" min_stock="${6:-}" treat_opened="${7:-}" existing id
	existing="$(prod_id "$name")"
	if [ -n "$existing" ]; then
		echo "$existing"
		return
	fi
	local body="{\"name\":\"$name\",\"qu_id_purchase\":${UNIT_ID[$unit]},\"qu_id_stock\":${UNIT_ID[$unit]},\"qu_id_consume\":${UNIT_ID[$unit]},\"qu_id_price\":${UNIT_ID[$unit]},\"location_id\":$location"
	[ -n "$parent" ] && body="$body,\"parent_product_id\":$parent"
	[ -n "$no_own_stock" ] && body="$body,\"no_own_stock\":$no_own_stock"
	[ -n "$min_stock" ] && body="$body,\"min_stock_amount\":$min_stock"
	[ -n "$treat_opened" ] && body="$body,\"treat_opened_as_out_of_stock\":$treat_opened"
	body="$body}"
	id="$(rest POST /api/objects/products "$body" | jq -r '.created_object_id')"
	echo "  created product $name (id $id)" >&2
	echo "$id"
}

APPLE_ID="$(product_id Apple g "$FRIDGE_ID")"
MILK_ID="$(product_id Milk ml "$FRIDGE_ID")"
BUTTER_ID="$(product_id Butter g "$PANTRY_ID")"
# Kerrygold Butter: sub product of Butter — the meal plan screen's
# "In stock" sub product case with the parent's own unit (no
# conversion needed): its stock counts toward the parent, and the
# lot is listed under the sub product's name.
KERRYGOLD_ID="$(product_id "Kerrygold Butter" g "$PANTRY_ID" "$BUTTER_ID")"
EGG_ID="$(product_id Egg pcs "$FRIDGE_ID")"
MUSHROOMS_ID="$(product_id "Dried mushrooms" pack "$FRIDGE_ID")"
# Waxy potatoes and its sub products (meal plan screen: the sub
# products' stock counts toward the parent, as in Grocy's stock_current
# aggregation): the parent itself has NO stock; one sub product is
# stocked in the parent's unit, the other in its own unit with a
# product-specific conversion into it.
WAXY_ID="$(product_id "Waxy potatoes" g "$PANTRY_ID" "" 1)"
RATTES_ID="$(product_id "Ratte potatoes" g "$PANTRY_ID" "$WAXY_ID")"
BAGS_ID="$(product_id "Potato bags 500g" pack "$PANTRY_ID" "$WAXY_ID")"
# Sea salt: the Shortfall screen's opened-stock corner case — a 400 g
# minimum with the product's "treat opened as out of stock" flag on
# (Grocy's stock_missing_products counts the opened lots as missing):
# the top-up is 400 − the unopened lots, the opened lot protects
# nothing.
SEASALT_ID="$(product_id "Sea salt" g "$PANTRY_ID" "" "" 400 1)"

# -- QU conversions ------------------------------------------------------------------
CONV_JSON="$(rest GET /api/objects/quantity_unit_conversions)"
have_conv() {
	jq -r --argjson p "$1" --argjson f "$2" \
		' [.[] | select((.product_id | tostring) == ($p | tostring) and (.from_qu_id | tostring) == ($f | tostring))] | length ' \
		<<<"$CONV_JSON"
}

add_conv() {
	local product="$1" from="$2" to="$3" factor="$4" label="$5"
	# grocy auto-creates the inverse; seeding it would fail.
	[ "$(have_conv "$product" "$from")" -gt 0 ] && return
	rest POST /api/objects/quantity_unit_conversions \
		"{\"product_id\":$product,\"from_qu_id\":$from,\"to_qu_id\":$to,\"factor\":$factor}" >/dev/null
	echo "  created conversion $label (grocy auto-creates the inverse)"
}

add_conv "$APPLE_ID" "${UNIT_ID[kg]}" "${UNIT_ID[g]}" 1000 "kg->g (Apple)"
add_conv "$MILK_ID" "${UNIT_ID[l]}" "${UNIT_ID[ml]}" 1000 "l->ml (Milk)"
# Dried mushrooms: cup -> ml exists, but the stock unit pack stays
# disconnected in both directions — the position's display unit has no
# conversion from the stock unit, so Grocy's recipe page (and the meal
# plan screen) show the raw amount in the display unit.
add_conv "$MUSHROOMS_ID" "${UNIT_ID[cup]}" "${UNIT_ID[ml]}" 236.5 "cup->ml (Dried mushrooms)"
# Potato bags: the sub product's own unit (pack) into the parent's
# stock unit (g) — the aggregation's unit conversion case.
add_conv "$BAGS_ID" "${UNIT_ID[pack]}" "${UNIT_ID[g]}" 500 "pack->g (Potato bags 500g)"

# -- stock (overview screen: expired vs fresh lots) ----------------------------------
# Grocy 4.7 stock: the stock table holds the remaining lots (amount,
# purchased_date, best_before_date); lots are added through
# /api/stock/products/{id}/add — the same endpoint the app's import uses.
# Dates are relative to the seed day; the suites assert the stable parts
# (counts, names, units), not the dates themselves. Egg deliberately gets
# NO stock: the "not in stock" state of the overview search.
#
# A signed day offset (e.g. -14, +90, 0) as a Y-m-d date; an explicit
# Y-m-d date is returned as-is (a fixed best-before date keeps a lot
# stable across re-seeds on different days — the seed's idempotency
# check keys on (product, best-before date)).
date_offset() {
	if [[ "$1" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
		echo "$1"
	elif [ "${1#-}" != "$1" ]; then
		date -d "${1#-} days ago" +%Y-%m-%d
	else
		date -d "today + $1 days" +%Y-%m-%d
	fi
}

add_stock() {
	local product="$1" location="$2" quantity="$3" best_before_offset="$4"
	# idempotent: one lot per (product, best-before date) pair
	local best_before
	if [ "$best_before_offset" = "none" ]; then
		best_before=""
	else
		best_before="$(date_offset "$best_before_offset")"
	fi
	local existing
	existing="$(rest GET "/api/stock/products/$product/entries" | jq -r --arg b "$best_before" \
		'[.[] | select(((.best_before_date // "") == $b) and ((.amount // 0) | tonumber) > 0)] | length')"
	[ "$existing" -gt 0 ] && return
	local body="{\"amount\":$quantity,\"location_id\":$location,\"transaction_type\":\"purchase\""
	[ -n "$best_before" ] && body="$body,\"best_before_date\":\"$best_before\""
	body="$body}"
	rest POST "/api/stock/products/$product/add" "$body" >/dev/null
	echo "  created stock lot product $product: $quantity, best before ${best_before:-<none>}"
}

add_stock "$APPLE_ID" "$FRIDGE_ID" "1000" -14   # expired lot (best before 14 days ago)
add_stock "$APPLE_ID" "$FRIDGE_ID" "2000" +90   # fresh lot (best before 90 days ahead)
add_stock "$MILK_ID"  "$FRIDGE_ID" "750"  +30   # fresh lot (best before 30 days ahead)
# Waxy potatoes' sub products (the parent itself: no stock — the
# "out of stock but sub products are in stock" case of the meal plan
# screen): 300 g directly in the parent's unit, 1 pack = 500 g through
# the product-specific conversion. Fixed best-before dates, so the
# lots (and the meal plan suite's "have 800 g") are stable across
# re-seeds on different days.
add_stock "$RATTES_ID" "$PANTRY_ID" "300" 2027-01-15
add_stock "$BAGS_ID"  "$PANTRY_ID" "1"   2027-01-05
# Kerrygold Butter: 50 g in stock (sub product stock counts toward
# the parent Butter — the meal plan screen lists it as the sub
# product's lot). Fixed best-before date, stable across re-seeds.
add_stock "$KERRYGOLD_ID" "$PANTRY_ID" "50" 2027-01-20
# Sea salt: 250 g OPENED + 300 g unopened against the 400 g minimum —
# the shortfall screen's top-up is 100 g (the opened lot does not
# protect the minimum; with the flag off it would be nothing). Fixed
# best-before dates, stable across re-seeds.
add_stock "$SEASALT_ID" "$PANTRY_ID" "250" 2027-02-01
add_stock "$SEASALT_ID" "$PANTRY_ID" "300" 2027-02-15

# The 250 g lot is marked opened (the stock entry's open flag — the
# effect of Grocy's "Open" action). Idempotent: the flag is set in
# place on the existing lot; the entry edit endpoint nulls optional
# fields absent from its body, so the whole entry goes back (minus id
# and product_id), as set_stock_note below does.
open_stock_lot() {
	local product="$1" best_before="$2"
	local entry id
	entry="$(rest GET "/api/stock/products/$product/entries" | jq -c --arg b "$best_before" \
		'[.[] | select(((.best_before_date // "") == $b) and ((.amount // 0) | tonumber) > 0)] | .[0] // empty')"
	[ -z "$entry" ] && return
	id="$(echo "$entry" | jq -r '.id')"
	[ "$(echo "$entry" | jq -r '.open // 0')" = "1" ] && return
	rest PUT "/api/stock/entry/$id" \
		"$(echo "$entry" | jq -c --arg d "$(date '+%Y-%m-%d %H:%M:%S')" 'del(.id, .product_id) + {open: 1, opened_date: $d}')" >/dev/null
	echo "  opened stock lot product $product (best before $best_before)"
}
open_stock_lot "$SEASALT_ID" 2027-02-01

# One stock entry carries a note: the meal plan screen's "In stock"
# table lists the entry's note (the suites assert it). Idempotent: the
# note is set in place on the existing lot (the edit endpoint is
# partial, but amount / open / purchased_date must be echoed back).
set_stock_note() {
	local entry
	entry="$(rest GET "/api/stock/products/$1/entries" | jq -c --arg b "$2" \
		'[.[] | select(((.best_before_date // "") == $b) and ((.amount // 0) | tonumber) > 0)] | .[0] // empty')"
	[ -z "$entry" ] && return
	local id
	id="$(echo "$entry" | jq -r '.id')"
	# idempotent (and self-healing, e.g. after a partial edit cleared
	# the location): only PUT while the note or the location is off
	[ "$(echo "$entry" | jq -r '.note // ""')" = "$3" ] && \
		[ "$(echo "$entry" | jq -r '.location_id // empty')" = "$4" ] && return
	# the edit endpoint (singular /api/stock/entry/{id}) requires amount,
	# open and purchased_date, and nulls every optional field that is
	# absent from the body (best_before_date, price, location_id,
	# shopping_location_id, note) — echo the whole entry back, and set
	# the note and the seeded location
	rest PUT "/api/stock/entry/$id" \
		"$(echo "$entry" | jq -c --arg n "$3" --argjson l "$4" 'del(.id, .product_id) + {note: $n, location_id: $l}')" >/dev/null
	echo "  noted stock entry $id (product $1): $3"
}
set_stock_note "$BAGS_ID" 2027-01-05 "seed: 500 g bags" "$PANTRY_ID"

# -- chores (overview screen: due now vs due later) -------------------------------------
# Grocy 4.7 chores: the next due time is computed by Grocy itself (the
# chores_current view: start_date anchor, last tracked time + period,
# reschedules). track_date_only chores are due through 23:59:59 of their
# date, which keeps the app's date-level "due today or past" comparison
# clean.
add_chore() {
	local name="$1" period_type="$2" interval="$3" start_offset="$4"
	local existing
	existing="$(rest GET /api/objects/chores | jq -r --arg n "$name" \
		'[.[] | select(.name == $n)] | length')"
	[ "$existing" -gt 0 ] && return
	local start
	start="$(date_offset "$start_offset")"
	rest POST /api/objects/chores \
		"{\"name\":\"$name\",\"period_type\":\"$period_type\",\"period_days\":1,\"period_interval\":$interval,\"start_date\":\"$start 00:00:00\",\"track_date_only\":1,\"active\":1}" \
		>/dev/null
	echo "  created chore $name ($period_type, start $start)"
}

add_chore "Water the plants" "daily"    1  0     # due today
add_chore "Change bed linen" "daily"   30 -5     # 5 days overdue
add_chore "Clean the oven"   "daily"   90 +30    # not due yet
add_chore "Service the car"  "manually" 1 -30    # manually tracked: never due

# -- meal plan (meal plan screen: in-window vs excluded entries) -----------------
# One recipe ("Oat porridge", 2 base servings: Milk 1000 ml shown as
# 1 l + Butter 200 g + Dried mushrooms 1 pack shown as 1 cup — the
# amounts are in the products' stock units, the display units are the
# positions' qu; cup has no conversion from the stock unit pack) plus
# meal plan entries around the seed day. Dates are relative to the seed day;
# the suites assert the stable parts. Idempotent by note marker: pre-existing
# "seed:mp" entries are removed before the fresh set is created.
RECIPES_JSON="$(rest GET /api/objects/recipes)"
PORRIDGE_ID="$(jq -r --arg n "Oat porridge" '.[] | select(.name == $n) | .id' <<<"$RECIPES_JSON")"
if [ -z "$PORRIDGE_ID" ]; then
	PORRIDGE_ID="$(rest POST /api/objects/recipes '{"name":"Oat porridge","base_servings":2}' | jq -r '.created_object_id')"
	echo "  created recipe Oat porridge (id $PORRIDGE_ID)"
fi

# The recipe's positions are recreated from scratch on every seed: the
# amounts are in the products' stock units, and re-seeding must not
# accumulate stale positions when a seeded amount changes.
POS_JSON="$(rest GET "/api/objects/recipes_pos?query[]=recipe_id%3D$PORRIDGE_ID")"
for id in $(jq -r '.[] | .id' <<<"$POS_JSON"); do
	rest DELETE "/api/objects/recipes_pos/$id" >/dev/null
done
echo "  recreated Oat porridge positions (removed $(jq 'length' <<<"$POS_JSON") pre-existing)"

add_pos() {
	local product="$1" amount="$2" qu="$3"
	rest POST /api/objects/recipes_pos \
		"{\"recipe_id\":$PORRIDGE_ID,\"product_id\":$product,\"amount\":$amount,\"qu_id\":$qu}" >/dev/null
	echo "  created recipe position Oat porridge: $product $amount"
}
add_pos "$MILK_ID"  1000 "${UNIT_ID[l]}"   # 1000 ml per 2 servings, shown as 1 liter
add_pos "$BUTTER_ID" 200 "${UNIT_ID[g]}"  # 200 g per 2 servings, shown as 200 g
# Dried mushrooms per 2 servings, in cup: the amount is in the product's
# stock unit (pack), the display unit is cup — no pack->cup conversion,
# so the recipe page (and the meal plan screen) show "1 cup", counted
# as 1 pack.
add_pos "$MUSHROOMS_ID" 1 "${UNIT_ID[cup]}"

MP_JSON="$(rest GET /api/objects/meal_plan)"
SEED_MP_IDS="$(jq -r '[.[] | select((.note // "") | startswith("seed:mp")) | .id] | .[]' <<<"$MP_JSON")"
if [ -n "$SEED_MP_IDS" ]; then
	while IFS= read -r id; do
		rest DELETE "/api/objects/meal_plan/$id" >/dev/null
	done <<<"$SEED_MP_IDS"
	echo "  removed $(printf '%s' "$SEED_MP_IDS" | wc -l) pre-existing seed meal plan entries"
fi

add_mp_entry() {
	# day, type, then type-specific fields; the amount is in the
	# product's stock unit (Grocy stores it there), qu is the product
	# entry's display unit (product_qu_id), passed explicitly so the
	# suites exercise the non-null path.
	local day="$1" type="$2" product_id="$3" amount="$4" recipe_id="$5" servings="$6" done="$7"
	local note="$8" qu="$9"
	local body="{\"day\":\"$day\",\"type\":\"$type\",\"done\":$done,\"note\":\"$note\""
	[ "$type" = "product" ] && body="$body,\"product_id\":$product_id,\"product_amount\":$amount"
	[ -n "$qu" ] && body="$body,\"product_qu_id\":$qu"
	[ "$type" = "recipe" ] && body="$body,\"recipe_id\":$recipe_id,\"recipe_servings\":$servings"
	body="$body}"
	rest POST /api/objects/meal_plan "$body" >/dev/null
	echo "  created meal plan entry: $type $day ($note)"
}

TODAY="$(date +%Y-%m-%d)"
add_mp_entry "$(date_offset 0)"   product "$APPLE_ID" 250  "" "" 0 "seed:mp apple today" "${UNIT_ID[g]}"   # in window
add_mp_entry "$(date_offset +3)"  recipe  "" "" "$PORRIDGE_ID" 2 0 "seed:mp porridge" ""         # in window: recipe, 2 servings
add_mp_entry "$(date_offset +1)"  product "$WAXY_ID" 900 "" "" 0 "seed:mp potato" "${UNIT_ID[g]}"              # in window: 900 g needed, 800 g available from the sub products → short 100
add_mp_entry "$(date_offset +10)" product "$MILK_ID" 500 "" "" 0 "seed:mp milk" "${UNIT_ID[ml]}"               # in window
add_mp_entry "$(date_offset +15)" product "$EGG_ID" 6    "" "" 0 "seed:mp egg" "${UNIT_ID[pcs]}"                # out of window (day +15)
add_mp_entry "$(date_offset -1)"  product "$BUTTER_ID" 100 "" "" 0 "seed:mp butter past" "${UNIT_ID[g]}"      # in the past
add_mp_entry "$(date_offset 0)"   product "$APPLE_ID" 500 "" "" 1 "seed:mp apple done" "${UNIT_ID[g]}"        # done (consumed)
add_mp_entry "$(date_offset 0)"   note    "" "" "" "" 0 "seed:mp note today" ""                 # note entry: no product

# -- shopping list (meal plan screen: the entries count toward the need) ---
# Grocy stores a shopping entry's amount in the entry's product's stock
# unit (the entry's qu_id is a display unit only, defaulted to the
# product's purchase unit). The entries count toward the meal plan's
# needs the same way the sub products' stock does — done (bought)
# entries included, as in Grocy's own fulfillment view. Idempotent by
# note marker: pre-existing "seed:shop" entries are removed first.
SHOP_LISTS_JSON="$(rest GET /api/objects/shopping_lists)"
SEED_SHOP_LIST_ID="$(jq -r --arg n "Seed list" '.[] | select(.name == $n) | .id' <<<"$SHOP_LISTS_JSON")"
if [ -z "$SEED_SHOP_LIST_ID" ]; then
	SEED_SHOP_LIST_ID="$(rest POST /api/objects/shopping_lists '{"name":"Seed list"}' | jq -r '.created_object_id')"
	echo "  created shopping list Seed list (id $SEED_SHOP_LIST_ID)"
fi

SHOP_JSON="$(rest GET /api/objects/shopping_list)"
SEED_SHOP_IDS="$(jq -r '[.[] | select((.note // "") | startswith("seed:shop")) | .id] | .[]' <<<"$SHOP_JSON")"
if [ -n "$SEED_SHOP_IDS" ]; then
	while IFS= read -r id; do
		rest DELETE "/api/objects/shopping_list/$id" >/dev/null
	done <<<"$SEED_SHOP_IDS"
	echo "  removed $(printf '%s' "$SEED_SHOP_IDS" | wc -l) pre-existing seed shopping list entries"
fi

add_shop_entry() {
	# product, amount (in the product's stock unit), display unit, list,
	# done, note.
	local product="$1" amount="$2" qu="$3" list="$4" done="$5" note="$6"
	rest POST /api/objects/shopping_list \
		"{\"product_id\":$product,\"amount\":$amount,\"qu_id\":$qu,\"shopping_list_id\":$list,\"done\":$done,\"note\":\"$note\"}" >/dev/null
	echo "  created shopping entry: $product $amount $note (list $list, done $done)"
}
add_shop_entry "$APPLE_ID" 500 "${UNIT_ID[g]}" 1 0 "seed:shop apple"
add_shop_entry "$MILK_ID" 500 "${UNIT_ID[l]}" 1 0 "seed:shop milk"
add_shop_entry "$BAGS_ID" 1 "${UNIT_ID[pack]}" "$SEED_SHOP_LIST_ID" 0 "seed:shop bags"
add_shop_entry "$BUTTER_ID" 100 "${UNIT_ID[g]}" 1 1 "seed:shop butter"
add_shop_entry "$EGG_ID" 3 "${UNIT_ID[pcs]}" 1 0 "seed:shop egg"

# --- verification summary -------------------------------------------------------------
echo "seed-grocy: seed complete — final state at $GROCY_HOST:"
jq -r '.[] | "  unit       \(.id)\t\(.name) (plural: \(.name_plural // "<none>"))"' <<<"$(rest GET /api/objects/quantity_units)" | sort
jq -r '.[] | "  location   \(.id)\t\(.name) (freezer: \(.is_freezer))"' \
	<<<"$(rest GET /api/objects/locations)" | sort
jq -r '.[] | "  product    \(.id)\t\(.name) (consume unit \(.qu_id_consume))"' \
	<<<"$(rest GET /api/objects/products)" | sort
jq -r '.[] | "  conversion \(.id)\tproduct \(.product_id): \(.from_qu_id) -> \(.to_qu_id) x\(.factor)"' \
	<<<"$(rest GET /api/objects/quantity_unit_conversions)" | sort
jq -r '.[] | "  stock      product \(.product_id)\t\(.amount)\tbest before \(.best_before_date // "<none>")"' \
	<<<"$(rest GET /api/stock)" | sort
jq -r '.[] | "  chore      \(.chore_name)\tnext due \(.next_estimated_execution_time // "<manual>")"' \
	<<<"$(rest GET /api/chores)" | sort
jq -r '.[] | select(.id > 0) | "  recipe     \(.id)\t\(.name) (\(.base_servings) base servings)"' \
	<<<"$(rest GET /api/objects/recipes)" | sort
jq -r '.[] | "  meal plan  \(.id)\t\(.day)\t\(.type) (done: \(.done), note: \(.note // "<none>"))"' \
	<<<"$(rest GET /api/objects/meal_plan)" | sort
jq -r '.[] | "  shopping   product \(.product_id)\t\(.amount) (qu \(.qu_id), list \(.shopping_list_id), done: \(.done), note: \(.note // "<none>"))"' \
	<<<"$(rest GET /api/objects/shopping_list)" | sort
jq -r '.[] | "  shopping l \(.id)\t\(.name)"' \
	<<<"$(rest GET /api/objects/shopping_lists)" | sort
echo "seed-grocy: done (API key: $GROCY_SEED_KEY)"
