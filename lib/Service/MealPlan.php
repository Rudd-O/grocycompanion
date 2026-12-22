<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

/**
 * The pure aggregation behind the Meal plan screen (no HTTP, no server
 * API — takes the lists the Grocy API returns and a reference date, and
 * produces the per-product needs + stock breakdown the screen renders,
 * NCSPEC.md §4.4).
 *
 * Grocy's storage semantics: a recipe position's amount and a meal
 * plan product entry's amount are in the product's STOCK unit — the
 * position's qu_id and the entry's product_qu_id are display units
 * only (Grocy's own forms convert the typed display value into the
 * stock unit before saving, and its stock check compares the stock
 * against the raw amount). The exception is a recipe position flagged
 * only_check_single_unit_in_stock ("only check if any amount is in
 * stock"): its amount is in the position's own unit — Grocy's form
 * accepts any unit in that mode without converting (its amount picker
 * uses factor 1), and Grocy's own shopping-list flow converts such an
 * amount through the resolved position-unit → stock-unit conversion
 * before adding it to a list. The counted amount of such a position
 * is converted into the stock unit the same way; when no conversion
 * to the stock unit exists the position is unconvertible — its amount
 * has no stock-unit equivalent, so it counts as zero, is still listed
 * as an entry, and the screen states it in the position's unit with a
 * "maybe short" shortfall clause. The window is today through
 * today + WINDOW_DAYS - 1 (15 days, both ends inclusive). The fixed
 * rules:
 *
 *  - an entry whose `day` is outside the window is skipped;
 *  - an entry marked done (the meal was already consumed) is skipped;
 *  - a `note` entry carries no product and is skipped;
 *  - a `product` entry contributes its `product_amount` as-is
 *    (already in the stock unit) and shows it in the stock unit —
 *    the way Grocy's calendar card shows it; an entry whose
 *    product_id is unknown is skipped;
 *  - a `recipe` entry: the recipe's positions are expanded — each
 *    position amount scaled by (entry servings / recipe base
 *    servings), nested recipes (recipes_nestings) scaled by (nesting
 *    servings / child base servings), ceiled when the position
 *    carries round_up; a position flagged only_check_single_unit_in_stock
 *    is counted in the stock unit through the resolved position-unit
 *    → stock-unit conversion, as Grocy's own shopping-list flow does
 *    (unconvertible positions count as zero and land in the product's
 *    `unconverted` list). Positions
 *    flagged not_check_stock_fulfillment are skipped (Grocy marks
 *    them fulfilled and never counts them toward the need). Entries
 *    that reference Grocy's auto-generated mealplan-day/-week
 *    pseudo-recipes are skipped (they mirror the plan itself —
 *    counting them would double it);
 *  - every contributing entry counts in the product's need; each
 *    entry also carries the amount Grocy itself displays (amount +
 *    unit): for a position, the scaled amount converted into the
 *    position's display unit through the resolved stock-unit →
 *    display-unit conversion — the raw scaled amount in that unit
 *    when the position is flagged only_check_single_unit_in_stock
 *    (Grocy skips the factor) or when no conversion to the display
 *    unit exists; for a product entry, the amount in the stock unit.
 *    A position's non-empty variable_amount is what Grocy shows
 *    instead of the amount and is carried as-is (the unit is empty);
 *  - amounts are exact decimals (bcmath); the servings division runs
 *    at scale DIV_SCALE, and every counted amount is quantized
 *    half-up to the Grocy instance's
 *    stock_decimal_places_amounts (the same preference the import
 *    pipeline uses). Meaningless trailing zeros are stripped, so
 *    500.0000 arrives as "500".
 *
 * The shopping side (attachLots): a shopping entry's amount is stored
 * in the entry's product's STOCK unit (Grocy re-scales stored entries
 * when a product's stock unit changes) — the entry's qu_id is a
 * display unit only (Grocy defaults it to the product's purchase
 * unit). The entries of all shopping lists count toward the product's
 * need the same way the sub products' stock does: the product's own
 * entries as-is, its active direct sub products' entries converted
 * through the sub product's resolved stock-unit → parent-stock-unit
 * conversion (factor 1 when none exists). Grocy's own fulfillment
 * view counts every entry — done (bought) entries included — so no
 * entry is skipped for its state; rows of unknown products and rows
 * with no amount never qualify. `short` is `needed − (available +
 * shopping_available)`, floored at 0.
 *
 * Grocy 4.x API shapes used here:
 *  - /api/objects/meal_plan  → rows with day (Y-m-d), type, product_id,
 *    product_amount (in the product's stock unit), product_qu_id
 *    (display unit; null = the stock unit), recipe_id,
 *    recipe_servings, done, note
 *  - /api/objects/recipes    → id, name, base_servings, type
 *  - /api/objects/recipes_pos → recipe_id, product_id, amount (in the
 *    product's stock unit, per the recipe's base servings), qu_id
 *    (display unit), round_up, only_check_single_unit_in_stock,
 *    not_check_stock_fulfillment, variable_amount
 *  - /api/objects/recipes_nestings → recipe_id, includes_recipe_id,
 *    servings
 *  - /api/objects/products   → id, name, qu_id_stock
 *  - /api/objects/quantity_unit_conversions_resolved → product_id,
 *    from_qu_id, to_qu_id, factor (both directions per pair, plus
 *    the identity rows)
 *  - /api/stock/products/{id}/entries?include_sub_products=true → the
 *    product's remaining lots plus its sub products' lots (product_id,
 *    amount, location_id, purchased_date, best_before_date)
 *  - /api/objects/shopping_list → the entries of all shopping lists
 *    (id, product_id, amount (in the product's stock unit), qu_id
 *    (display unit only), shopping_list_id, done, note)
 *  - /api/objects/shopping_lists → id, name
 */
final class MealPlan {
    /** How many days the screen covers (today through +14). */
    public const WINDOW_DAYS = 15;

    /** Scale for the servings divisions (non-terminating decimals truncate here; quantization follows). */
    private const DIV_SCALE = 10;

    /** The types of Grocy's auto-generated meal plan pseudo-recipes. */
    private const PSEUDO_RECIPE_TYPES = ['mealplan-day', 'mealplan-week'];

    /**
     * The per-product needs inside the window (no stock data yet):
     * one document per needed product, sorted by name.
     *
     * @param array<int, array<string, mixed>> $mealPlan        /api/objects/meal_plan
     * @param array<int, array<string, mixed>> $recipes         /api/objects/recipes
     * @param array<int, array<string, mixed>> $recipePositions /api/objects/recipes_pos
     * @param array<int, array<string, mixed>> $recipeNestings  /api/objects/recipes_nestings
     * @param array<int, array<string, mixed>> $products        /api/objects/products
     * @param array<int, array<string, mixed>> $quantityUnits   /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $conversions     /api/objects/quantity_unit_conversions_resolved
     * @param string $today         reference date, `Y-m-d`
     * @param int $amountDecimals   the instance's stock_decimal_places_amounts
     * @return array{window_days: int, window_end: string, products: list<array{id: string, name: string, stock_unit: string, needed: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string}>, unconverted: list<array{amount: string, unit: string}>}>}
     */
    public static function summarize(
        array $mealPlan,
        array $recipes,
        array $recipePositions,
        array $recipeNestings,
        array $products,
        array $quantityUnits,
        array $conversions,
        string $today,
        int $amountDecimals,
    ): array {
        $windowEnd = self::windowEnd($today);
        $productsById = self::indexById($products);
        $unitNames = self::idToName($quantityUnits);

        // productId => ['amount' => decimal string, 'entries' => list]
        $unitName = static fn (array $product): string =>
            $unitNames[(string)($product['qu_id_stock'] ?? '')] ?? '';

        $needs = self::needs(
            $mealPlan,
            $recipes,
            $recipePositions,
            $recipeNestings,
            $products,
            $quantityUnits,
            $conversions,
            $today,
            $amountDecimals,
        );
        $productsOut = [];
        foreach ($needs as $productId => $need) {
            // The accumulator is keyed by product id: PHP coerces
            // numeric-string keys to int, so the id is re-cast to the
            // documented string form. The internal "counted" sort key
            // (the entry's stock-unit amount) is dropped from the
            // payload; the unconvertible entries are also collected
            // into their own list (the screen states them in their
            // units when nothing else is counted for the product).
            $entries = [];
            $unconverted = [];
            foreach (self::sortEntries($need['entries']) as $entry) {
                $uncertain = (bool)($entry['uncertain'] ?? false);
                unset($entry['counted'], $entry['uncertain']);
                $entries[] = $entry;
                if ($uncertain) {
                    $unconverted[] = ['amount' => $entry['amount'], 'unit' => $entry['unit']];
                }
            }
            $productsOut[] = [
                'id' => (string)$productId,
                'name' => trim((string)($productsById[$productId]['name'] ?? '')),
                'stock_unit' => $unitName($productsById[$productId]),
                'needed' => self::trimZeros($need['amount']),
                'entries' => $entries,
                'unconverted' => $unconverted,
            ];
        }

        usort($productsOut, static fn (array $a, array $b): int =>
            strcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));

        return [
            'window_days' => self::WINDOW_DAYS,
            'window_end' => $windowEnd,
            'products' => $productsOut,
        ];
    }

    /**
     * The shopping-list additions — the Shortfall screen's "To
     * shopping list" button (NCSPEC.md §4.5): per product, X starts
     * at the counted stock (the screen's "available": the product's
     * own lots plus its active direct sub products' lots, in the
     * product's stock unit); every "Needed from the plan" row of that
     * product subtracts its counted stock-unit amount in the order the
     * screen lists the rows (day, then source, then note, then the
     * larger counted amount), and a row driving X negative adds a part
     * for `abs(X)` with the note "Needed for <source> on <day>" —
     * `<source>` the recipe's name or "Meal plan", without the Source
     * cell's servings parenthetical, so the note — part of the match
     * key — survives a plan entry's servings being edited (the entry's
     * note in quotes when it carries one) — zeroing X. After
     * the rows, a non-zero `min_stock_amount` above the minimum
     * check's stock adds one more part with the note "Needed for
     * minimum stock" — the check runs against X, or against the
     * unopened remainder when the product's Grocy flag treats opened
     * stock as out of stock (the rows consume the opened lots first,
     * Grocy's consumption order, so with no rows the top-up is
     * Grocy's own amount_missing; the rows keep counting every lot).
     * The loop walks the products the plan window requires plus
     * every other active product with a non-zero
     * `min_stock_amount` — a product below its minimum that the plan
     * never mentions still tops up (its counted stock, the own lots
     * and the active direct sub products' lots, decides; no row
     * subtracts from it).
     *
     * The parts are the writes' raw material: they are grouped by
     * (product, display unit, note) — the display unit the addition
     * would write (the product's purchase unit, else its stock unit,
     * '' when the product has neither — and the stock unit whenever
     * no resolved conversion expresses the amount in the purchase
     * unit) — and the parts of one group are summed into a single
     * amount, so two rows of the same source and day for one product
     * land in one entry. The written amount is the stock-unit amount
     * converted into the display unit through the product's resolved
     * stock-unit → display-unit conversion (exact, quantized): the
     * amount and its unit always agree — Grocy's own below-minimum
     * auto-add writes the stock-unit amount under the purchase unit,
     * which this does not mirror. X starts from the stock alone —
     * existing entries do not count toward it — but the target list
     * governs what each group does. A **done**
     * (crossed-out) entry with the same key is a purchase already
     * made but not yet inventoried: it is never amended, and its
     * amount counts as covered — the group writes only the remainder
     * (need − covered), to the list's **active** entry with the same
     * key (the first in entry-id order; its amount set, in place) or
     * to a new active entry when the list carries none. A done entry
     * covering the whole need skips the group (action 'skip'). A
     * group whose summed amount is zero is never written (an entry of
     * zero is never added). Pressing the button twice updates the
     * same entries instead of duplicating them.
     *
     * @param array<int, array<string, mixed>> $mealPlan        /api/objects/meal_plan
     * @param array<int, array<string, mixed>> $recipes         /api/objects/recipes
     * @param array<int, array<string, mixed>> $recipePositions /api/objects/recipes_pos
     * @param array<int, array<string, mixed>> $recipeNestings  /api/objects/recipes_nestings
     * @param array<int, array<string, mixed>> $products        /api/objects/products (carries min_stock_amount, qu_id_purchase, treat_opened_as_out_of_stock)
     * @param array<int, array<string, mixed>> $quantityUnits   /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $conversions     /api/objects/quantity_unit_conversions_resolved
     * @param array<string, array<int, array<string, mixed>>> $stockEntries product id → /api/stock/products/{id}/entries?include_sub_products=true
     * @param array<int, array<string, mixed>> $listEntries     the target list's current entries (/api/objects/shopping_list, filtered by shopping_list_id)
     * @param string $today         reference date, `Y-m-d`
     * @param int $amountDecimals   the instance's stock_decimal_places_amounts
     * @return list<array{product_id: string, amount: string, note: string, qu_id: string, update_id: string|null, action: string, covered: string}> what each group does — in product-name order and, within a product, in the order the parts were computed (the rows, then the minimum). `amount` is the amount written, in the display unit the entry carries (`qu_id`) (a skip: the group's need), `covered` the done entries' summed amount with the same key, in that unit, `action` 'add', 'update' or 'skip', and `update_id` the active entry an update amends (null for an add and a skip).
     */
    public static function shoppingEntries(
        array $mealPlan,
        array $recipes,
        array $recipePositions,
        array $recipeNestings,
        array $products,
        array $quantityUnits,
        array $conversions,
        array $stockEntries,
        array $listEntries,
        string $today,
        int $amountDecimals,
    ): array {
        $needs = self::needs(
            $mealPlan,
            $recipes,
            $recipePositions,
            $recipeNestings,
            $products,
            $quantityUnits,
            $conversions,
            $today,
            $amountDecimals,
        );
        $productsById = self::indexById($products);
        $subsByParent = self::subsByParent($products, $productsById);
        $factors = self::conversionFactors($conversions);

        // The target list's current entries, keyed for the match:
        // (product, display unit, note) → the summed amounts of the
        // done entries (purchases already made but not yet inventoried
        // — never amended, counted as covered), and the first active
        // entry in entry-id order (the update's target, when a list
        // anomalously carries two).
        $doneBy = [];
        $activeById = [];
        foreach ($listEntries as $entry) {
            $productId = (string)($entry['product_id'] ?? '');
            $id = (string)($entry['id'] ?? '');
            if ($productId === '' || $id === '') {
                continue;
            }
            $key = self::entryKey($productId, $entry['qu_id'] ?? null, $entry['note'] ?? null);
            if (self::flagOn($entry['done'] ?? null)) {
                $done = Decimal::parseQuantity($entry['amount'] ?? null) ?? '0';
                $doneBy[$key] = bcadd($doneBy[$key] ?? '0', $done, 20);
            } elseif (!isset($activeById[$key]) || (int)$id < (int)$activeById[$key]) {
                $activeById[$key] = $id;
            }
        }

        // The display unit an addition for a product writes: the
        // product's purchase unit, else its stock unit ('' when the
        // product has neither — Grocy's DB default, matching only
        // entries with no display unit).
        $displayUnit = static function (array $product): string {
            foreach (['qu_id_purchase', 'qu_id_stock'] as $field) {
                $qu = $product[$field] ?? null;
                $qu = $qu === null ? '' : (string)$qu;
                if ($qu !== '' && $qu !== '0') {
                    return $qu;
                }
            }
            return '';
        };

        // The products the loop walks: the window's needs, plus every
        // other active product whose min_stock_amount is non-zero — a
        // product below its minimum that the plan never mentions still
        // tops up (its X starts at the counted stock — the own lots and
        // the active direct sub products' lots — and no row subtracts
        // from it). Inactive products are skipped: Grocy's stock
        // overview hides them, and so does this list. The name order
        // the document lists them in, so the writes are deterministic.
        // (The need accumulator is keyed by product id: PHP coerces
        // numeric-string keys to int, as in summarize().)
        $inWindow = [];
        foreach ($needs as $needsProductId => $_) {
            $inWindow[(string)$needsProductId] = true;
        }
        $order = array_keys($needs);
        foreach ($products as $product) {
            $id = (string)($product['id'] ?? '');
            if ($id === '' || isset($inWindow[$id]) || !self::flagOn($product['active'] ?? null)) {
                continue;
            }
            $min = Decimal::parseQuantity($product['min_stock_amount'] ?? 0) ?? '0';
            if (bccomp($min, '0', 20) === 0) {
                continue;
            }
            $order[] = $id;
        }
        usort($order, static fn (int|string $a, int|string $b): int =>
            strcasecmp((string)($productsById[(string)$a]['name'] ?? ''), (string)($productsById[(string)$b]['name'] ?? ''))
            ?: strcmp((string)($productsById[(string)$a]['name'] ?? ''), (string)($productsById[(string)$b]['name'] ?? '')));

        $out = [];
        foreach ($order as $productId) {
            $productId = (string)$productId;
            $product = $productsById[$productId] ?? [];
            // The id as the summary document carries it (a string):
            // stockRows() compares it against the lot rows strictly.
            $product['id'] = $productId;
            $quId = $displayUnit($product);

            // The display unit the addition writes is the product's
            // purchase unit, else its stock unit — and the written
            // amount is converted from the stock unit into it through
            // the product's resolved stock-unit → display-unit
            // conversion (exact decimal arithmetic). When no such
            // conversion exists the amount cannot be expressed in the
            // purchase unit, so the addition writes the stock unit
            // instead — the amount and its unit always agree (Grocy's
            // own below-minimum auto-add writes the stock-unit amount
            // under the purchase unit; this does not mirror that).
            $stockQu = (string)($product['qu_id_stock'] ?? '');
            $displayFactor = null;
            if ($quId !== '' && $quId !== '0' && $stockQu !== '' && $stockQu !== '0' && $quId !== $stockQu) {
                $displayFactor = self::factorFor($factors, $productId, $stockQu, $quId);
                if ($displayFactor === null) {
                    $quId = $stockQu;
                }
            }

            // X: the counted stock — the screen's "available" total.
            // (The rows' amounts arrive as the API's exact strings or
            // as numbers; parse them like the lots() rule does.) The
            // opened rows are summed apart as well: a product whose
            // Grocy flag treats opened stock as out of stock protects
            // its minimum with the unopened rows only (below).
            $x = '0';
            $openedStart = '0';
            foreach (self::stockRows($stockEntries[$productId] ?? [], $product, $productsById, $subsByParent, $factors, $amountDecimals) as $row) {
                $rowAmount = Decimal::parseQuantity($row['amount'] ?? null);
                if ($rowAmount !== null) {
                    $x = bcadd($x, $rowAmount, 20);
                    if (self::flagOn($row['open'] ?? null)) {
                        $openedStart = bcadd($openedStart, $rowAmount, 20);
                    }
                }
            }
            $stockStart = $x;

            // The parts: one per row driving X negative (noted after
            // the row, X zeroed after it), then the minimum-stock
            // top-up. The parts of one note are summed — two rows of
            // the same source and day land in one entry.
            $groups = [];
            $groupOrder = [];
            $addPart = static function (string $note, string $amount) use (&$groups, &$groupOrder): void {
                if (!isset($groups[$note])) {
                    $groups[$note] = '0';
                    $groupOrder[] = $note;
                }
                $groups[$note] = bcadd($groups[$note], $amount, 20);
            };

            foreach (self::sortEntries($needs[$productId]['entries'] ?? []) as $entry) {
                $x = bcsub($x, $entry['counted'], 20);
                if (bccomp($x, '0', 20) >= 0) {
                    continue;
                }
                $source = self::noteSource($entry['source']);
                $source = $entry['note'] !== ''
                    ? $source . ' · “' . $entry['note'] . '”'
                    : $source;
                $addPart(
                    'Needed for ' . $source . ' on ' . $entry['day'],
                    self::quantize(bcsub('0', $x, 20), $amountDecimals),
                );
                $x = '0';
            }

            // The minimum check's stock: with Grocy's "treat opened as
            // out of stock" flag on, the opened lots do not protect the
            // minimum (Grocy's stock_missing_products counts them as
            // missing), and the rows consumed the opened lots first
            // (Grocy's consumption order, stock_next_use: opened
            // first) — so the check runs against the unopened
            // remainder, which with no rows is exactly Grocy's
            // amount_missing. The rows above keep counting every lot:
            // opened stock is still on the shelf for the recipe.
            $xMin = $x;
            if (self::flagOn($product['treat_opened_as_out_of_stock'] ?? null)) {
                $unopenedStart = bcsub($stockStart, $openedStart, 20);
                $consumed = bcsub($stockStart, $x, 20);
                $fromUnopened = bccomp($consumed, $openedStart, 20) > 0 ? bcsub($consumed, $openedStart, 20) : '0';
                $xMin = bcsub($unopenedStart, $fromUnopened, 20);
                if (bccomp($xMin, '0', 20) < 0) {
                    $xMin = '0';
                }
            }
            $min = Decimal::parseQuantity($product['min_stock_amount'] ?? 0) ?? '0';
            if (bccomp($min, '0', 20) !== 0 && bccomp($xMin, $min, 20) < 0) {
                $addPart('Needed for minimum stock', self::quantize(bcsub($min, $xMin, 20), $amountDecimals));
            }

            foreach ($groupOrder as $note) {
                $key = self::entryKey($productId, $quId, $note);
                $need = self::quantize($groups[$note], $amountDecimals);
                if (bccomp($need, '0', 20) === 0) {
                    continue; // an entry of zero is never added (nor zeroed)
                }
                // The written amount, in the display unit: the stock-
                // unit need times the conversion factor (1 when no
                // conversion applies — the display unit is the stock
                // unit). The done entries with the same key carry the
                // display unit, so their amounts compare against it
                // directly: the purchases already made (but not yet
                // inventoried) — counted as covered, never amended.
                $needDisplay = self::quantize(Decimal::mul($need, $displayFactor ?? '1'), $amountDecimals);
                $covered = self::quantize($doneBy[$key] ?? '0', $amountDecimals);
                $remaining = bcsub($needDisplay, $covered, 20);
                if (bccomp($remaining, '0', 20) <= 0) {
                    // A done entry already covers the need: nothing to
                    // write (the done entry stays as it is).
                    $out[] = [
                        'product_id' => $productId,
                        'amount' => $needDisplay,
                        'note' => $note,
                        'qu_id' => $quId,
                        'update_id' => null,
                        'action' => 'skip',
                        'covered' => $covered,
                    ];
                    continue;
                }
                // The remainder: to the list's active entry with the
                // same key (its amount set, in place), or a new entry.
                $updateId = $activeById[$key] ?? null;
                $out[] = [
                    'product_id' => $productId,
                    'amount' => self::quantize($remaining, $amountDecimals),
                    'note' => $note,
                    'qu_id' => $quId,
                    'update_id' => $updateId,
                    'action' => $updateId !== null ? 'update' : 'add',
                    'covered' => $covered,
                ];
            }
        }

        return $out;
    }

    /**
     * Add the stock and the shopping side: per product, its remaining
     * lots (same rule and order as the Overview product search), its
     * shopping-list entries (see the class docblock), the available
     * totals, and the shortfall (needed − available −
     * shopping_available, floored at 0). Products come in pantry
     * order: by their default location's name (products whose
     * location does not resolve sort last), then by name.
     *
     * A product's stock rows carry its own lots plus its sub
     * products' lots (fetched through the endpoint's
     * include_sub_products parameter) and are normalized to the
     * product's stock unit the way Grocy's stock_current view
     * aggregates them: a sub product's amount is converted through
     * that sub product's resolved stock-unit → parent-stock-unit
     * conversion (factor 1 when no conversion to the parent's unit
     * exists), and a sub product counts only while it (and the parent)
     * is active — direct sub products only, as Grocy's
     * products_resolved. Sub product lots are listed with the sub
     * product's name (lots[].product; empty for the product's own
     * lots). The shopping rows use the same sub product rule (and the
     * same factor-1 fallback): the product's own entries plus its
     * active direct sub products' entries, converted into the parent's
     * stock unit; each row carries the amount Grocy's shopping list
     * displays (the entry's own amount in its display unit, the raw
     * amount in that unit when no conversion to it exists), the list
     * name and the entry's note (shopping[].product: empty for the
     * product's own entries, the sub product's name otherwise).
     *
     * The document also carries a `units` map (singular → plural) for
     * the unit names it displays — the stock units, the entry display
     * units and the shopping rows' units — so the client can pick the
     * form per displayed amount (exactly "1" singular, everything else
     * plural).
     *
     * @param array $summary       the summarize() result
     * @param array<string, array<int, array<string, mixed>>> $entries product id → /api/stock/products/{id}/entries?include_sub_products=true
     * @param array<int, array<string, mixed>> $shopping      /api/objects/shopping_list (all lists)
     * @param array<int, array<string, mixed>> $shoppingLists /api/objects/shopping_lists
     * @param array<int, array<string, mixed>> $products      /api/objects/products
     * @param array<int, array<string, mixed>> $quantityUnits /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $locations     /api/objects/locations
     * @param array<int, array<string, mixed>> $conversions   /api/objects/quantity_unit_conversions_resolved
     * @param int $amountDecimals  the instance's stock_decimal_places_amounts
     * @return array{window_days: int, window_end: string, products_total: int, products_with_shortfall: int, products: list<array{id: string, name: string, stock_unit: string, needed: string, available: string, shopping_available: string, short: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string}>, unconverted: list<array{amount: string, unit: string}>, lots: list<array{amount: string, unit: string, product: string, location: string, note: string, purchased_date: string, best_before_date: string}>, shopping: list<array{amount: string, unit: string, product: string, list: string, note: string}>}, units: array<string, string>}>}
     */
    public static function attachLots(
        array $summary,
        array $entries,
        array $shopping,
        array $shoppingLists,
        array $products,
        array $quantityUnits,
        array $locations,
        array $conversions,
        int $amountDecimals,
    ): array {
        $unitNames = self::idToName($quantityUnits);
        $locationNames = self::idToName($locations);
        $listNames = self::idToName($shoppingLists);
        $productsById = self::indexById($products);
        $subsByParent = self::subsByParent($products, $productsById);
        $factors = self::conversionFactors($conversions);

        $products = [];
        $withShortfall = 0;
        foreach ($summary['products'] as $product) {
            $lots = self::lots(
                self::stockRows($entries[$product['id']] ?? [], $product, $productsById, $subsByParent, $factors, $amountDecimals),
                $product['stock_unit'],
                $locationNames,
            );
            $available = '0';
            foreach ($lots as $lot) {
                $available = bcadd($available, $lot['amount'], 20);
            }
            $shoppingRows = self::shoppingRows(
                $shopping,
                $product,
                $productsById,
                $subsByParent,
                $factors,
                $unitNames,
                $listNames,
                $amountDecimals,
            );
            $shoppingAvailable = '0';
            $shoppingOut = [];
            foreach ($shoppingRows as $row) {
                $shoppingAvailable = bcadd($shoppingAvailable, $row['counted'], 20);
                // The internal sort keys (the entry id, the counted
                // amount) never reach the payload.
                unset($row['id'], $row['counted']);
                $shoppingOut[] = $row;
            }
            $covered = bcadd($available, $shoppingAvailable, 20);
            $short = bccomp($product['needed'], $covered, 20) > 0
                ? bcsub($product['needed'], $covered, 20)
                : '0';
            if (bccomp($short, '0', 20) > 0) {
                $withShortfall++;
            }
            $products[] = [
                'id' => $product['id'],
                'name' => $product['name'],
                'stock_unit' => $product['stock_unit'],
                'needed' => $product['needed'],
                'available' => self::trimZeros($available),
                'shopping_available' => self::trimZeros($shoppingAvailable),
                'short' => self::trimZeros($short),
                'entries' => $product['entries'],
                'unconverted' => $product['unconverted'],
                'lots' => $lots,
                'shopping' => $shoppingOut,
            ];
        }

        // The list follows the pantry: the product's default location
        // first (products whose location does not resolve sort last),
        // then the name — inventory-checking walks one location at a
        // time instead of reopening the fridge a dozen times.
        usort($products, static function (array $a, array $b) use ($locationNames, $productsById): int {
            $locA = $locationNames[(string)($productsById[$a['id']]['location_id'] ?? '')] ?? '';
            $locB = $locationNames[(string)($productsById[$b['id']]['location_id'] ?? '')] ?? '';
            if ($locA === '' && $locB !== '') {
                return 1;
            }
            if ($locB === '' && $locA !== '') {
                return -1;
            }
            return strcasecmp($locA, $locB) ?: strcmp($locA, $locB)
                ?: strcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']);
        });

        // The unit names the document displays: the stock units, the
        // entry display units and the shopping rows' units (the lots
        // carry the parent's stock unit).
        $unitNames = [];
        foreach ($products as $product) {
            $unitNames[] = $product['stock_unit'];
            foreach ($product['entries'] as $entry) {
                $unitNames[] = $entry['unit'];
            }
            foreach ($product['shopping'] as $row) {
                $unitNames[] = $row['unit'];
            }
        }

        return [
            'window_days' => $summary['window_days'],
            'window_end' => $summary['window_end'],
            'products_total' => count($products),
            'products_with_shortfall' => $withShortfall,
            'products' => $products,
            'units' => Units::forms($quantityUnits, $unitNames),
        ];
    }

    /**
     * today + WINDOW_DAYS - 1, as `Y-m-d`.
     */
    public static function windowEnd(string $today): string {
        return date('Y-m-d', strtotime($today . ' +14 days'));
    }

    /**
     * The per-product need accumulator behind summarize() and
     * shoppingEntries(): one entry per contributing meal plan row,
     * carrying the internal "counted" (stock-unit) amount and the
     * "uncertain" flag — summarize() strips both from its payload, the
     * shopping-list additions (shoppingEntries()) use them. The
     * entries are unsorted (the callers sort them). The window,
     * exclusion and expansion rules are the class docblock's.
     *
     * @param array<int, array<string, mixed>> $mealPlan        /api/objects/meal_plan
     * @param array<int, array<string, mixed>> $recipes         /api/objects/recipes
     * @param array<int, array<string, mixed>> $recipePositions /api/objects/recipes_pos
     * @param array<int, array<string, mixed>> $recipeNestings  /api/objects/recipes_nestings
     * @param array<int, array<string, mixed>> $products        /api/objects/products
     * @param array<int, array<string, mixed>> $quantityUnits   /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $conversions     /api/objects/quantity_unit_conversions_resolved
     * @param string $today         reference date, `Y-m-d`
     * @param int $amountDecimals   the instance's stock_decimal_places_amounts
     * @return array<string, array{amount: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string, counted: string, uncertain: bool}>}>
     */
    private static function needs(
        array $mealPlan,
        array $recipes,
        array $recipePositions,
        array $recipeNestings,
        array $products,
        array $quantityUnits,
        array $conversions,
        string $today,
        int $amountDecimals,
    ): array {
        $windowEnd = self::windowEnd($today);
        $recipesById = self::indexById($recipes);
        $positionsByRecipe = self::positionsByRecipe($recipePositions);
        $nestingsByRecipe = self::nestingsByRecipe($recipeNestings);
        $productsById = self::indexById($products);
        $unitNames = self::idToName($quantityUnits);
        $factors = self::conversionFactors($conversions);

        // productId => ['amount' => decimal string, 'entries' => list]
        $unitName = static fn (array $product): string =>
            $unitNames[(string)($product['qu_id_stock'] ?? '')] ?? '';

        $needs = [];
        foreach ($mealPlan as $entry) {
            if (!self::inWindow($entry['day'] ?? null, $today, $windowEnd)) {
                continue;
            }
            if (self::flagOn($entry['done'] ?? null)) {
                continue; // consumed
            }
            $type = (string)($entry['type'] ?? '');
            $note = trim((string)($entry['note'] ?? ''));
            $day = substr(trim((string)($entry['day'] ?? '')), 0, 10);

            if ($type === 'product') {
                $productId = (string)($entry['product_id'] ?? '');
                if ($productId === '' || !isset($productsById[$productId])) {
                    continue;
                }
                // A product entry's amount is in the product's stock
                // unit (product_qu_id is a display unit only): count
                // it as-is and show it in the stock unit, the way
                // Grocy's calendar card does.
                $amount = Decimal::parseQuantity($entry['product_amount'] ?? null);
                if ($amount === null || bccomp($amount, '0', 20) <= 0) {
                    continue;
                }
                $counted = self::quantize($amount, $amountDecimals);
                self::addNeed($needs, $productId, $day, 'Meal plan', $note, $counted, $counted, $unitName($productsById[$productId]));
                continue;
            }

            if ($type !== 'recipe') {
                continue; // 'note' (and unknown types): no product
            }

            $recipeId = (string)($entry['recipe_id'] ?? '');
            if ($recipeId === '' || !isset($recipesById[$recipeId])) {
                continue;
            }
            $recipe = $recipesById[$recipeId];
            if (in_array((string)($recipe['type'] ?? ''), self::PSEUDO_RECIPE_TYPES, true)) {
                continue; // Grocy's per-day/week mirrors of the plan itself
            }
            $servings = Decimal::parseQuantity($entry['recipe_servings'] ?? null);
            if ($servings === null || bccomp($servings, '0', 20) <= 0) {
                continue;
            }

            $source = self::recipeSourceName($recipe, $servings);
            $scale = self::scale($servings, self::baseServings($recipe));
            $visited = new \ArrayObject();
            foreach (self::expand(
                $recipeId,
                $scale,
                $recipesById,
                $positionsByRecipe,
                $nestingsByRecipe,
                $productsById,
                $factors,
                $unitNames,
                $visited,
                $amountDecimals,
            ) as [$productId, $counted, $displayAmount, $displayUnit, $uncertain]) {
                self::addNeed($needs, $productId, $day, $source, $note, $counted, $displayAmount, $displayUnit, $uncertain);
            }
        }

        return $needs;
    }

    /**
     * The (product, display unit, note) match key of a shopping-list
     * entry (NCSPEC.md §4.4): the product id, the display unit and the
     * note as strings, "none" normalized (a null, 0 or empty display
     * unit is '') — so an entry with no display unit matches only an
     * addition with no display unit. The \x00 separators keep the
     * three parts from colliding.
     */
    private static function entryKey(mixed $productId, mixed $quId, mixed $note): string {
        $quId = $quId === null ? '' : (string)$quId;
        if ($quId === '0') {
            $quId = '';
        }
        return (string)$productId . "\x00" . $quId . "\x00" . trim((string)$note);
    }

    /**
     * Whether a meal plan row falls into [today, $windowEnd] (both ends
     * inclusive). The day is a plain `Y-m-d` string (it sorts
     * lexicographically); rows without a parseable day never qualify.
     */
    private static function inWindow(mixed $day, string $today, string $windowEnd): bool {
        $day = substr(trim((string)$day), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return false;
        }
        return strcmp($day, $today) >= 0 && strcmp($day, $windowEnd) <= 0;
    }

    /**
     * Grocy flags rows with 1/0 (they may arrive as int, numeric string
     * or boolean); rows without the field are not flagged.
     */
    private static function flagOn(mixed $value): bool {
        if ($value === null) {
            return false;
        }
        return $value === 1 || $value === '1' || $value === true;
    }

    /**
     * The base servings of a recipe row as an exact decimal string: Grocy
     * recipes carry fractional base servings (e.g. 2.5) and the API
     * delivers them as a number — truncating the base to an integer
     * would scale every position by the wrong factor. Non-positive or
     * malformed values degrade to 1 (the schema default) so a malformed
     * row cannot divide by zero.
     *
     * @param array<string, mixed> $recipe
     */
    private static function baseServings(array $recipe): string {
        $base = Decimal::parseQuantity($recipe['base_servings'] ?? 1);
        if ($base === null || bccomp($base, '0', 20) <= 0) {
            return '1';
        }
        return $base;
    }

    /**
     * servings / base_servings at scale DIV_SCALE (exact except for
     * non-terminating decimals, which the later quantization truncates).
     */
    private static function scale(string $servings, string $base): string {
        return Decimal::normalize(bcdiv($servings, $base, self::DIV_SCALE));
    }

    /**
     * The "source" label of a recipe entry: the recipe name plus the
     * entry's servings ("Oat porridge (2 servings)"). The shopping-
     * list note uses the name alone — see `noteSource()`.
     *
     * @param array<string, mixed> $recipe
     */
    private static function recipeSourceName(array $recipe, string $servings): string {
        $name = trim((string)($recipe['name'] ?? ''));
        if ($name === '') {
            $name = 'Recipe';
        }
        $plural = bccomp($servings, '1', 20) === 0 ? 'serving' : 'servings';
        return $name . ' (' . self::trimZeros($servings) . ' ' . $plural . ')';
    }

    /**
     * The source inside a shopping-list note: the Source-cell text
     * without the servings parenthetical ("Oat porridge (2 servings)"
     * → "Oat porridge"). The note is part of the (product, display
     * unit, note) match key, and it must survive a plan entry's
     * servings being edited — the same recipe writes the same note at
     * any servings, so the entry written earlier in the week still
     * matches. Strips exactly the suffix `recipeSourceName()` appended
     * (end-anchored), so a recipe name that itself carries a
     * parenthetical is untouched.
     */
    private static function noteSource(string $source): string {
        return preg_replace('/ \(\d+(?:\.\d+)? (?:serving|servings)\)$/', '', $source) ?? $source;
    }

    /**
     * One position's scaled amount: the position amount scaled by the
     * (possibly nested) servings scale, ceiled when the position is
     * flagged round_up, quantized. The amount is in the unit Grocy
     * stores it in — the product's stock unit, or the position's own
     * unit when it is flagged only_check_single_unit_in_stock (Grocy's
     * form skips the stock-unit conversion in that mode). Null for an
     * unparseable or non-positive amount (no entry).
     *
     * @param array<string, mixed> $position
     */
    private static function positionScaled(array $position, string $scale, int $amountDecimals): ?string {
        $amount = Decimal::parseQuantity($position['amount'] ?? null);
        if ($amount === null || bccomp($amount, '0', 20) <= 0) {
            return null;
        }
        $amount = Decimal::mul($amount, $scale);
        if (self::flagOn($position['round_up'] ?? null)) {
            $amount = self::ceilUp($amount);
        }
        return self::quantize($amount, $amountDecimals);
    }

    /**
     * One position's counted amount in the product's stock unit, and
     * whether the position is unconvertible. The scaled amount is
     * counted as-is for a normal position (Grocy stores the amount in
     * the stock unit); for a position flagged
     * only_check_single_unit_in_stock the stored amount is in the
     * position's own unit, so it is converted into the stock unit
     * through the resolved position-unit → stock-unit conversion, the
     * conversion Grocy's own shopping-list flow applies to such
     * positions. When no conversion to the stock unit exists the
     * position is unconvertible: its amount has no stock-unit
     * equivalent, so it counts as zero and is only listed as an entry
     * (the screen states it in the position's unit and calls the
     * shortfall "maybe short").
     *
     * @param array<string, mixed> $position
     * @param array<string, mixed> $product
     * @param array<string, array<string, string>> $factors
     * @return array{0: string, 1: bool} counted amount, unconvertible
     */
    private static function positionCounted(string $scaled, array $position, array $product, array $factors, int $amountDecimals): array {
        if (!self::flagOn($position['only_check_single_unit_in_stock'] ?? null)) {
            return [$scaled, false];
        }
        $factor = self::factorFor(
            $factors,
            (string)($product['id'] ?? ''),
            (string)($position['qu_id'] ?? ''),
            (string)($product['qu_id_stock'] ?? ''),
        );
        if ($factor === null) {
            return ['0', true];
        }
        return [self::quantize(Decimal::mul($scaled, $factor), $amountDecimals), false];
    }

    /**
     * One position's display, Grocy's recipe-page rule: the scaled
     * amount converted into the position's display unit through the
     * resolved stock-unit → display-unit conversion — the raw scaled
     * amount in that unit when the position is flagged
     * only_check_single_unit_in_stock (Grocy skips the factor) or when
     * no conversion to the display unit exists. A non-empty
     * variable_amount replaces the amount (and the unit) as-is.
     *
     * @param array<string, mixed> $position
     * @param array<string, mixed> $product
     * @param array<string, array<string, string>> $factors
     * @param array<string, string> $unitNames   unit id → name
     * @return array{amount: string, unit: string}
     */
    private static function positionDisplay(
        array $position,
        array $product,
        string $scaled,
        array $factors,
        array $unitNames,
        int $amountDecimals,
    ): array {
        $variable = trim((string)($position['variable_amount'] ?? ''));
        if ($variable !== '') {
            return ['amount' => $variable, 'unit' => ''];
        }
        $quQu = (string)($position['qu_id'] ?? '');
        $stockQu = (string)($product['qu_id_stock'] ?? '');
        $unit = $unitNames[$quQu] ?? ($unitNames[$stockQu] ?? '');
        if (self::flagOn($position['only_check_single_unit_in_stock'] ?? null)) {
            // Grocy shows such a position's amount as typed, in its
            // own unit: no factor on either side of the display.
            return ['amount' => $scaled, 'unit' => $unit];
        }
        $factor = $quQu !== ''
            ? self::factorFor($factors, (string)($product['id'] ?? ''), $stockQu, $quQu)
            : null;
        if ($factor !== null) {
            return [
                'amount' => self::quantize(Decimal::mul($scaled, $factor), $amountDecimals),
                'unit' => $unit,
            ];
        }
        return ['amount' => $scaled, 'unit' => $unit];
    }

    /**
     * The resolved conversion factor from one unit into another for a
     * product (exact decimal string), or null when no such conversion
     * exists. The identity case needs no row (the resolved view
     * carries a factor-1 row anyway, but the fallback keeps a missing
     * identity row from changing the display).
     */
    private static function factorFor(array $factors, string $productId, string $fromQu, string $toQu): ?string {
        if ($fromQu === '' || $toQu === '') {
            return null;
        }
        if ($fromQu === $toQu) {
            return '1';
        }
        return $factors[$productId][$fromQu][$toQu] ?? null;
    }

    /**
     * The product id → (from unit id → to unit id → factor) map of the
     * resolved-conversions rows (both directions per pair, plus the
     * identity rows). A repeated from→to pair (contradictory
     * definitions in Grocy) keeps the last row, as before.
     *
     * @param array<int, array<string, mixed>> $conversions
     * @return array<string, array<string, string>>
     */
    private static function conversionFactors(array $conversions): array {
        $factors = [];
        foreach ($conversions as $row) {
            $productId = (string)($row['product_id'] ?? '');
            $fromQu = $row['from_qu_id'] ?? null;
            $toQu = $row['to_qu_id'] ?? null;
            $factor = Decimal::parseQuantity($row['factor'] ?? null);
            if ($productId === '' || $fromQu === null || $toQu === null || $factor === null) {
                continue;
            }
            $factors[$productId][(string)$fromQu][(string)$toQu] = $factor;
        }
        return $factors;
    }

    /**
     * Recursively expand one recipe entry into (product id, amount)
     * pairs: the recipe's own positions, then — for every nested recipe
     * — the child's positions scaled by (nesting servings / child base
     * servings) on top of the inherited scale. The visited set keeps a
     * (malformed) nesting cycle from recursing forever: an already
     * visited recipe contributes nothing on the second visit.
     *
     * @param array<string, array<string, mixed>> $recipesById
     * @param array<string, array<int, array<string, mixed>>> $positionsByRecipe
     * @param array<string, array<int, array<string, mixed>>> $nestingsByRecipe
     * @param array<string, array<string, mixed>> $productsById
     * @param array<string, array<string, string>> $factors
     * @param array<string, string> $unitNames      unit id → name
     * @param \ArrayObject $visited
     * @return \Generator<string, array{0: string, 1: string, 2: string, 3: string, 4: bool}, mixed, void> [product id, counted amount, display amount, display unit, unconvertible]
     */
    private static function expand(
        string $recipeId,
        string $scale,
        array $recipesById,
        array $positionsByRecipe,
        array $nestingsByRecipe,
        array $productsById,
        array $factors,
        array $unitNames,
        \ArrayObject $visited,
        int $amountDecimals,
    ): \Generator {
        if ($visited->offsetExists($recipeId)) {
            return;
        }
        $visited->offsetSet($recipeId, true);

        foreach ($positionsByRecipe[$recipeId] ?? [] as $position) {
            if (self::flagOn($position['not_check_stock_fulfillment'] ?? null)) {
                continue; // Grocy marks such positions fulfilled: never counted
            }
            $productId = (string)($position['product_id'] ?? '');
            if ($productId === '' || !isset($productsById[$productId])) {
                continue;
            }
            $scaled = self::positionScaled($position, $scale, $amountDecimals);
            if ($scaled !== null) {
                $product = $productsById[$productId];
                [$counted, $uncertain] = self::positionCounted($scaled, $position, $product, $factors, $amountDecimals);
                $display = self::positionDisplay($position, $product, $scaled, $factors, $unitNames, $amountDecimals);
                yield [$productId, $counted, $display['amount'], $display['unit'], $uncertain];
            }
        }

        foreach ($nestingsByRecipe[$recipeId] ?? [] as $nesting) {
            $childId = (string)($nesting['includes_recipe_id'] ?? '');
            if ($childId === '' || !isset($recipesById[$childId])) {
                continue;
            }
            $servings = Decimal::parseQuantity($nesting['servings'] ?? null);
            if ($servings === null || bccomp($servings, '0', 20) <= 0) {
                continue;
            }
            $childScale = Decimal::mul($scale, self::scale($servings, self::baseServings($recipesById[$childId])));
            yield from self::expand(
                $childId,
                $childScale,
                $recipesById,
                $positionsByRecipe,
                $nestingsByRecipe,
                $productsById,
                $factors,
                $unitNames,
                $visited,
                $amountDecimals,
            );
        }
    }

    /**
     * Accumulate one entry into a product's need: the counted amount
     * (stock unit) is added to the total (zero for an unconvertible
     * position), and the entry is listed with the amount and unit
     * Grocy displays for it.
     *
     * @param array<string, array{amount: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string, counted: string, uncertain: bool}>}> $needs
     */
    private static function addNeed(array &$needs, string $productId, string $day, string $source, string $note, string $counted, string $amount, string $unit, bool $uncertain = false): void {
        if (!isset($needs[$productId])) {
            $needs[$productId] = ['amount' => '0', 'entries' => []];
        }
        $needs[$productId]['amount'] = bcadd($needs[$productId]['amount'], $counted, 20);
        $needs[$productId]['entries'][] = [
            'day' => $day,
            'source' => $source,
            'note' => $note,
            'amount' => $amount,
            'unit' => $unit,
            'counted' => $counted,
            'uncertain' => $uncertain,
        ];
    }

    /**
     * The entries of one product, for display: by day, then source,
     * then note, then the larger counted amount first (deterministic on
     * ties). The tie-break is the counted (stock-unit) amount, never
     * the display amount (which may be a free-text variable amount, or
     * in another unit).
     *
     * @param list<array{day: string, source: string, note: string, amount: string, unit: string, counted: string}> $entries
     * @return list<array{day: string, source: string, note: string, amount: string, unit: string, counted: string}>
     */
    private static function sortEntries(array $entries): array {
        usort($entries, static fn (array $a, array $b): int =>
            strcmp($a['day'], $b['day'])
            ?: strcasecmp($a['source'], $b['source']) ?: strcmp($a['source'], $b['source'])
            ?: strcasecmp($a['note'], $b['note']) ?: strcmp($a['note'], $b['note'])
            ?: bccomp($b['counted'], $a['counted'], 20));
        return $entries;
    }

    /**
     * The parent id → sub id map of the active products (direct sub
     * products only): a sub counts toward its parent only while both
     * are active (Grocy's products_resolved filters both sides).
     *
     * @param array<int, array<string, mixed>> $products
     * @param array<string, array<string, mixed>> $productsById
     * @return array<string, array<string, true>>
     */
    private static function subsByParent(array $products, array $productsById): array {
        $map = [];
        foreach ($products as $row) {
            $parentId = $row['parent_product_id'] ?? null;
            if ($parentId === null) {
                continue;
            }
            $parentId = (string)$parentId;
            $subId = (string)($row['id'] ?? '');
            if ($subId === '' || !self::flagOn($row['active'] ?? null)) {
                continue;
            }
            if (!isset($productsById[$parentId]) || !self::flagOn($productsById[$parentId]['active'] ?? null)) {
                continue;
            }
            $map[$parentId][$subId] = true;
        }
        return $map;
    }

    /**
     * A product's stock rows (its own lots plus, from the endpoint's
     * include_sub_products parameter, its sub products' lots)
     * normalized to the product's stock unit: a sub product's amount
     * is converted through that sub product's resolved
     * stock-unit → parent-stock-unit conversion (factor 1 when no
     * conversion exists, as Grocy's stock_current) and quantized to
     * the instance's decimal places; each row is tagged with the
     * product it comes from (empty for the product's own lots) and
     * keeps the endpoint's other fields — `open` among them (the
     * opened flag shoppingEntries() splits the counted stock by).
     * Rows with no remaining amount and rows of unknown products never
     * qualify.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed> $product       the product document from the summary
     * @param array<string, array<string, mixed>> $productsById
     * @param array<string, array<string, true>> $subsByParent
     * @param array<string, array<string, string>> $factors
     * @return array<int, array<string, mixed>>
     */
    private static function stockRows(
        array $entries,
        array $product,
        array $productsById,
        array $subsByParent,
        array $factors,
        int $amountDecimals,
    ): array {
        $productId = $product['id'];
        $parentStockQu = (string)($productsById[$productId]['qu_id_stock'] ?? '');
        $rows = [];
        foreach ($entries as $entry) {
            $rowProductId = (string)($entry['product_id'] ?? '');
            $amount = Decimal::parseQuantity($entry['amount'] ?? null);
            if ($rowProductId === '' || $amount === null || bccomp($amount, '0', 20) <= 0) {
                continue; // no remaining amount (or a malformed row)
            }
            if ($rowProductId === $productId) {
                $entry['product'] = '';
                $rows[] = $entry;
                continue;
            }
            if (!isset($subsByParent[$productId][$rowProductId])) {
                continue; // not the product's own lot nor an active sub product's
            }
            $factor = self::factorFor($factors, $rowProductId, (string)($productsById[$rowProductId]['qu_id_stock'] ?? ''), $parentStockQu);
            $entry['amount'] = self::quantize(Decimal::mul($amount, $factor === null ? '1' : $factor), $amountDecimals);
            $entry['product'] = trim((string)($productsById[$rowProductId]['name'] ?? ''));
            $rows[] = $entry;
        }
        return $rows;
    }

    /**
     * A product's shopping-list rows (its own entries plus its active
     * direct sub products' entries, the same sub product rule as the
     * stock side) counted in the product's stock unit: a sub product's
     * entry is converted through that sub product's resolved
     * stock-unit → parent-stock-unit conversion (factor 1 when no
     * conversion exists, as Grocy's stock_current) and quantized to
     * the instance's decimal places. Grocy's own fulfillment view
     * counts every entry — done (bought) entries included — so no
     * entry is skipped for its state; rows of unknown products and
     * rows without an amount never qualify. Each row is tagged with
     * the product it comes from (empty for the product's own entries)
     * and carries the amount Grocy's shopping list displays: the
     * entry's own amount (in the entry product's stock unit)
     * converted into the entry's display unit (the entry's qu_id —
     * display only, Grocy defaults it to the product's purchase unit)
     * through the resolved conversion, the raw amount in that unit
     * when no conversion to it exists (an empty qu_id falls back to
     * the entry product's stock unit). Sorted by the product name
     * (the product's own entries first), then the list name, then the
     * note, then the larger counted amount, then the entry id (the
     * internal sort keys are dropped by the caller).
     *
     * @param array<int, array<string, mixed>> $shopping  /api/objects/shopping_list (all lists)
     * @param array<string, mixed> $product       the product document from the summary
     * @param array<string, array<string, mixed>> $productsById
     * @param array<string, array<string, true>> $subsByParent
     * @param array<string, array<string, string>> $factors
     * @param array<string, string> $unitNames     unit id → name
     * @param array<string, string> $listNames     list id → list name
     * @return array<int, array{amount: string, unit: string, product: string, list: string, note: string, counted: string}>
     */
    private static function shoppingRows(
        array $shopping,
        array $product,
        array $productsById,
        array $subsByParent,
        array $factors,
        array $unitNames,
        array $listNames,
        int $amountDecimals,
    ): array {
        $productId = $product['id'];
        $parentStockQu = (string)($productsById[$productId]['qu_id_stock'] ?? '');
        $rows = [];
        foreach ($shopping as $entry) {
            $rowProductId = (string)($entry['product_id'] ?? '');
            $amount = Decimal::parseQuantity($entry['amount'] ?? null);
            if ($rowProductId === '' || $amount === null || bccomp($amount, '0', 20) <= 0) {
                continue; // no amount (or a malformed row)
            }
            if ($rowProductId === $productId) {
                $counted = self::quantize($amount, $amountDecimals);
                $productLabel = '';
            } elseif (isset($subsByParent[$productId][$rowProductId])) {
                $factor = self::factorFor($factors, $rowProductId, (string)($productsById[$rowProductId]['qu_id_stock'] ?? ''), $parentStockQu);
                $counted = self::quantize(Decimal::mul($amount, $factor === null ? '1' : $factor), $amountDecimals);
                $productLabel = trim((string)($productsById[$rowProductId]['name'] ?? ''));
            } else {
                continue; // not the product's own entry nor an active sub product's
            }
            $quId = $entry['qu_id'] ?? null;
            $quId = $quId === null ? '' : (string)$quId;
            $rowStockQu = (string)($productsById[$rowProductId]['qu_id_stock'] ?? '');
            $unitName = $unitNames[$quId] ?? $unitNames[$rowStockQu] ?? '';
            $factor = $quId !== '' ? self::factorFor($factors, $rowProductId, $rowStockQu, $quId) : null;
            $rows[] = [
                'id' => (string)($entry['id'] ?? ''),
                'amount' => $factor === null
                    ? self::quantize($amount, $amountDecimals)
                    : self::quantize(Decimal::mul($amount, $factor), $amountDecimals),
                'unit' => $unitName,
                'product' => $productLabel,
                'list' => $listNames[(string)($entry['shopping_list_id'] ?? '')] ?? '',
                'note' => trim((string)($entry['note'] ?? '')),
                'counted' => $counted,
            ];
        }

        usort($rows, static fn (array $a, array $b): int =>
            strcasecmp($a['product'], $b['product']) ?: strcmp($a['product'], $b['product'])
            ?: strcasecmp($a['list'], $b['list']) ?: strcmp($a['list'], $b['list'])
            ?: strcasecmp($a['note'], $b['note']) ?: strcmp($a['note'], $b['note'])
            ?: bccomp($b['counted'], $a['counted'], 20)
            ?: strcmp($a['id'], $b['id']));
        return $rows;
    }

    /**
     * A product's remaining lots (amount > 0 only), in the product's
     * stock unit — the same rule and order as the Overview product
     * search: soonest to expire first, lots without a best-before date
     * last, then by purchase date, then by lot id. Each lot carries
     * the product it comes from (empty for the product's own lots,
     * the sub product's name otherwise).
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, string> $locationNames
     * @return list<array{amount: string, unit: string, product: string, location: string, note: string, purchased_date: string, best_before_date: string}>
     */
    private static function lots(array $entries, string $unitName, array $locationNames): array {
        $lots = [];
        foreach ($entries as $entry) {
            $amount = Decimal::parseQuantity($entry['amount'] ?? null);
            if ($amount === null || bccomp($amount, '0', 20) <= 0) {
                continue; // no remaining amount: not in stock
            }
            $lots[] = [
                'id' => (string)($entry['id'] ?? ''),
                'amount' => self::trimZeros($amount),
                'unit' => $unitName,
                'product' => trim((string)($entry['product'] ?? '')),
                'location' => $locationNames[(string)($entry['location_id'] ?? '')] ?? '',
                'note' => trim((string)($entry['note'] ?? '')),
                'purchased_date' => substr(trim((string)($entry['purchased_date'] ?? '')), 0, 10),
                'best_before_date' => substr(trim((string)($entry['best_before_date'] ?? '')), 0, 10),
            ];
        }

        usort($lots, static fn (array $a, array $b): int =>
            strcmp($a['best_before_date'] === '' ? "\xff" : $a['best_before_date'],
                   $b['best_before_date'] === '' ? "\xff" : $b['best_before_date'])
            ?: strcmp($a['purchased_date'], $b['purchased_date'])
            ?: strcmp($a['id'], $b['id']));

        foreach ($lots as $i => $lot) {
            unset($lot['id']);
            $lots[$i] = $lot;
        }
        return $lots;
    }

    /**
     * Quantize one entry amount half-up to the instance's decimal
     * places (Grocy's stock_decimal_places_amounts — the same rounding
     * the import pipeline applies) and drop meaningless trailing zeros.
     */
    private static function quantize(string $amount, int $amountDecimals): string {
        return self::trimZeros(Decimal::roundHalfUp($amount, $amountDecimals));
    }

    /**
     * The smallest integer ≥ value (Grocy's round_up CEIL, exact).
     */
    private static function ceilUp(string $amount): string {
        $int = bcadd($amount, '0', 0);
        if (bccomp($int, $amount, 30) < 0) {
            $int = bcadd($int, '1', 0);
        }
        return $int;
    }

    /**
     * Trim meaningless trailing zeros ("500.0000" → "500",
     * "3.5000" → "3.5") after the canonical normalization.
     */
    private static function trimZeros(string $s): string {
        $s = Decimal::normalize($s);
        if (str_contains($s, '.')) {
            $s = rtrim($s, '0');
            $s = rtrim($s, '.');
        }
        return $s;
    }

    /**
     * The id → row map of one Grocy object list (recipes, products, …).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function indexById(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $map[(string)($row['id'] ?? '')] = $row;
        }
        return $map;
    }

    /**
     * The recipe id → positions map of the recipes_pos list.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function positionsByRecipe(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $map[(string)($row['recipe_id'] ?? '')][] = $row;
        }
        return $map;
    }

    /**
     * The recipe id → nestings map of the recipes_nestings list.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function nestingsByRecipe(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $map[(string)($row['recipe_id'] ?? '')][] = $row;
        }
        return $map;
    }

    /**
     * The id → name map of one Grocy object list (quantity units,
     * locations, …).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, string>
     */
    private static function idToName(array $rows): array {
        $names = [];
        foreach ($rows as $row) {
            $name = trim((string)($row['name'] ?? ''));
            if ($name !== '') {
                $names[(string)($row['id'] ?? '')] = $name;
            }
        }
        return $names;
    }
}
