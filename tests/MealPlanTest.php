<?php

declare(strict_types=1);

/**
 * Tests for MealPlan (the pure aggregation behind the Meal plan screen):
 * the 15-day window (today through +14), the per-product needs from
 * direct product entries and recipe entries expanded to their positions
 * (servings scaling, nested recipes, round-up, Grocy's display rules —
 * the stock-unit amount shown in the position's display unit, variable
 * amounts, the single-unit flag — quantization), the stock breakdown
 * (lots, available, short), the shopping-list side (entries and sub
 * products' entries counting toward the need, the entry's own display
 * unit, the list names) and the shopping-list additions behind the
 * "To shopping list" button (the X algorithm, the (product, display
 * unit, note) grouping, the in-place update of matching entries).
 *
 * The fixtures mirror the seeded test stack (ci/seed-grocy.sh) with
 * fixed dates: $today is 2026-12-04, so the results are deterministic.
 *
 * Grocy's storage semantics the fixtures reflect: a recipe position's
 * amount, a meal plan product entry's amount and a shopping entry's
 * amount are in the product's STOCK unit — the position's qu_id, the
 * entry's product_qu_id and the shopping entry's qu_id are display
 * units only. The exception: a position flagged
 * only_check_single_unit_in_stock stores its amount in its own unit
 * (Grocy's form skips the stock-unit conversion in that mode), so the
 * counted amount is converted through the resolved position-unit →
 * stock-unit conversion; when no conversion exists the position is
 * unconvertible: counted as zero and listed in the product's
 * `unconverted` list.
 */

use OCA\GrocyCompanion\Service\MealPlan;

// --- shared fixtures -------------------------------------------------------
// (defined at include time; the scenario function below uses them)

$GLOBALS['__mp_today'] = '2026-12-04';

$GLOBALS['__mp_products'] = [
    // location_id feeds the pantry order (the list follows the
    // default location, then the name): Apple and Milk in the Fridge,
    // Butter in the Pantry, Waxy potatoes in a location id that does
    // not resolve (sorts last).
    ['id' => 1, 'name' => 'Apple', 'active' => 1, 'qu_id_stock' => 4, 'location_id' => 1],
    ['id' => 2, 'name' => 'Milk', 'active' => 1, 'qu_id_stock' => 6, 'location_id' => 1],
    ['id' => 3, 'name' => 'Butter', 'active' => 1, 'qu_id_stock' => 4, 'location_id' => 3],
    ['id' => 4, 'name' => 'Egg', 'active' => 1, 'qu_id_stock' => 8, 'location_id' => 1],
    // Waxy potatoes and its sub products (the sub products' stock
    // counts toward the parent, as in Grocy's stock_current): sub 6
    // is stocked in the parent's unit, sub 8 in its own unit (pack)
    // with a product-specific conversion into g, sub 7 is inactive
    // (never counts).
    ['id' => 5, 'name' => 'Waxy potatoes', 'active' => 1, 'qu_id_stock' => 4, 'location_id' => 99],
    ['id' => 6, 'name' => 'Ratte potatoes', 'active' => 1, 'qu_id_stock' => 4, 'parent_product_id' => 5],
    ['id' => 7, 'name' => 'Inactive sub', 'active' => 0, 'qu_id_stock' => 4, 'parent_product_id' => 5],
    ['id' => 8, 'name' => 'Potato bags 500g', 'active' => 1, 'qu_id_stock' => 9, 'parent_product_id' => 5],
];

$GLOBALS['__mp_units'] = [
    ['id' => 4, 'name' => 'g', 'name_plural' => 'grams'],
    ['id' => 5, 'name' => 'kg', 'name_plural' => 'kilograms'],
    ['id' => 6, 'name' => 'ml', 'name_plural' => 'milliliters'],
    ['id' => 7, 'name' => 'l', 'name_plural' => 'liters'],
    ['id' => 8, 'name' => 'pcs', 'name_plural' => 'pieces'],
    ['id' => 9, 'name' => 'pack', 'name_plural' => 'packs'],
];

$GLOBALS['__mp_locations'] = [
    ['id' => 1, 'name' => 'Fridge'],
    ['id' => 2, 'name' => 'Freezer'],
    ['id' => 3, 'name' => 'Pantry'],
];

// The resolved-conversions rows: both directions per pair, plus the
// identity rows (the same shape the API entity answers).
$GLOBALS['__mp_conversions'] = [
    ['product_id' => 1, 'from_qu_id' => 4, 'to_qu_id' => 4, 'factor' => '1'],     // Apple: g -> g (identity)
    ['product_id' => 1, 'from_qu_id' => 5, 'to_qu_id' => 5, 'factor' => '1'],     // Apple: kg -> kg (identity)
    ['product_id' => 1, 'from_qu_id' => 4, 'to_qu_id' => 5, 'factor' => '0.001'], // Apple: g -> kg
    ['product_id' => 1, 'from_qu_id' => 5, 'to_qu_id' => 4, 'factor' => '1000'],  // Apple: kg -> g
    ['product_id' => 2, 'from_qu_id' => 6, 'to_qu_id' => 6, 'factor' => '1'],     // Milk: ml -> ml (identity)
    ['product_id' => 2, 'from_qu_id' => 7, 'to_qu_id' => 7, 'factor' => '1'],     // Milk: l -> l (identity)
    ['product_id' => 2, 'from_qu_id' => 6, 'to_qu_id' => 7, 'factor' => '0.001'], // Milk: ml -> l
    ['product_id' => 2, 'from_qu_id' => 7, 'to_qu_id' => 6, 'factor' => '1000'],  // Milk: l -> ml
    ['product_id' => 8, 'from_qu_id' => 9, 'to_qu_id' => 4, 'factor' => '500'],  // Potato bags: pack -> g
    ['product_id' => 8, 'from_qu_id' => 4, 'to_qu_id' => 9, 'factor' => '0.002'], // Potato bags: g -> pack
];

// Recipes: 10 is the seed recipe (Oat porridge, 2 base servings); 11 is
// Grocy's pseudo mealplan-day recipe; 12 carries a position whose display
// unit has no conversion from the stock unit; 13 nests 10; 14 and 15 nest
// each other (the cycle guard); 16/17/18 cover round-up, non-terminating
// servings and a malformed base_servings; 19 carries the positions
// flagged the way Grocy's stock check understands them; 20 the
// single-unit-flag real-data shape; 21/22 the fractional base_servings
// shape (Grocy recipes carry fractional base servings — 22 nests 21).
$GLOBALS['__mp_recipes'] = [
    ['id' => 10, 'name' => 'Oat porridge', 'base_servings' => 2, 'type' => ''],
    ['id' => 11, 'name' => '2026-12-04', 'base_servings' => 1, 'type' => 'mealplan-day'],
    ['id' => 12, 'name' => 'Broken recipe', 'base_servings' => 1, 'type' => ''],
    ['id' => 13, 'name' => 'Parent', 'base_servings' => 2, 'type' => ''],
    ['id' => 14, 'name' => 'Cycle A', 'base_servings' => 1, 'type' => ''],
    ['id' => 15, 'name' => 'Cycle B', 'base_servings' => 1, 'type' => ''],
    ['id' => 16, 'name' => 'Round recipe', 'base_servings' => 1, 'type' => ''],
    ['id' => 17, 'name' => 'Third recipe', 'base_servings' => 3, 'type' => ''],
    ['id' => 18, 'name' => 'No base', 'base_servings' => 0, 'type' => ''],
    ['id' => 19, 'name' => 'Flagged recipe', 'base_servings' => 1, 'type' => ''],
    // The real-data shape (a production meal plan): 300 g of a product
    // stocked in packs, at 6 servings over 4 base servings.
    ['id' => 20, 'name' => 'Arroz al horno', 'base_servings' => 4, 'type' => ''],
    // The fractional-base shape (real data: a production recipe whose
    // base servings is 2.5): positions per 2.5 base servings.
    ['id' => 21, 'name' => 'Half batch soup', 'base_servings' => 2.5, 'type' => ''],
    ['id' => 22, 'name' => 'Stew with soup', 'base_servings' => 1, 'type' => ''],
];

// The amounts are in the products' stock units; qu_id is the display
// unit — except the single-unit-flagged position, whose amount is in
// its own unit (Grocy stores it as typed in that mode).
$GLOBALS['__mp_positions'] = [
    // Oat porridge: 1000 ml milk (shown as 1 liter) + 200 g butter
    // per 2 base servings.
    ['id' => 1, 'recipe_id' => 10, 'product_id' => 2, 'amount' => 1000, 'qu_id' => 7, 'round_up' => 0],
    ['id' => 2, 'recipe_id' => 10, 'product_id' => 3, 'amount' => 200, 'qu_id' => 4, 'round_up' => 0],
    // Broken recipe: the display unit pcs has no conversion from the
    // stock unit g — counted as 10 g, shown as "10 pcs".
    ['id' => 3, 'recipe_id' => 12, 'product_id' => 3, 'amount' => 10, 'qu_id' => 8, 'round_up' => 0],
    // Cycle recipes: one position each (the nestings close the loop)
    ['id' => 4, 'recipe_id' => 14, 'product_id' => 1, 'amount' => 1, 'qu_id' => 4, 'round_up' => 0],
    ['id' => 5, 'recipe_id' => 15, 'product_id' => 1, 'amount' => 1, 'qu_id' => 4, 'round_up' => 0],
    // Round recipe: 1.4 pcs, round_up
    ['id' => 6, 'recipe_id' => 16, 'product_id' => 4, 'amount' => 1.4, 'qu_id' => 8, 'round_up' => 1],
    // Third recipe: 100 g per 3 base servings (non-terminating scale)
    ['id' => 7, 'recipe_id' => 17, 'product_id' => 1, 'amount' => 100, 'qu_id' => 4, 'round_up' => 0],
    // No base: 100 g per 0 base servings (degrades to 1)
    ['id' => 8, 'recipe_id' => 18, 'product_id' => 1, 'amount' => 100, 'qu_id' => 4, 'round_up' => 0],
    // Flagged recipe: the position flags Grocy's stock check and
    // recipe page understand (variable amount, single-unit stock
    // check, don't-check-fulfillment).
    ['id' => 9, 'recipe_id' => 19, 'product_id' => 1, 'amount' => 100, 'qu_id' => 4, 'round_up' => 0, 'variable_amount' => 'a handful'],
    // 0.5 l as typed (the single-unit flag stores the amount in the
    // position's own unit): counted as 500 ml, shown as "0.5 l".
    ['id' => 10, 'recipe_id' => 19, 'product_id' => 2, 'amount' => 0.5, 'qu_id' => 7, 'round_up' => 0, 'only_check_single_unit_in_stock' => 1],
    ['id' => 11, 'recipe_id' => 19, 'product_id' => 3, 'amount' => 300, 'qu_id' => 4, 'round_up' => 0, 'not_check_stock_fulfillment' => 1],
    // The single-unit flag with a conversion to the stock unit (the
    // real-data shape): 300 g as typed, counted through g -> pack.
    ['id' => 12, 'recipe_id' => 20, 'product_id' => 8, 'amount' => 300, 'qu_id' => 4, 'round_up' => 0, 'only_check_single_unit_in_stock' => 1],
    // The single-unit flag with no conversion to the stock unit:
    // counted as-is (factor 1), shown in its own unit.
    ['id' => 13, 'recipe_id' => 20, 'product_id' => 3, 'amount' => 10, 'qu_id' => 8, 'round_up' => 0, 'only_check_single_unit_in_stock' => 1],
    // Fractional base: 500 g of Apple per 2.5 base servings.
    ['id' => 14, 'recipe_id' => 21, 'product_id' => 1, 'amount' => 500, 'qu_id' => 4, 'round_up' => 0],
];

$GLOBALS['__mp_nestings'] = [
    ['id' => 1, 'recipe_id' => 13, 'includes_recipe_id' => 10, 'servings' => 2],
    ['id' => 2, 'recipe_id' => 14, 'includes_recipe_id' => 15, 'servings' => 1],
    ['id' => 3, 'recipe_id' => 15, 'includes_recipe_id' => 14, 'servings' => 1],
    ['id' => 4, 'recipe_id' => 22, 'includes_recipe_id' => 21, 'servings' => 2.5],
];

// The window's meal plan entries (plus the excluded ones: out of window,
// past, done, note, unknown ids, zero amount, malformed day). The product
// amounts are in the products' stock units; product_qu_id is the display
// unit.
$GLOBALS['__mp_entries'] = [
    ['id' => 1, 'day' => '2026-12-04', 'type' => 'product', 'product_id' => 1, 'product_amount' => 250, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp apple'],
    ['id' => 2, 'day' => '2026-12-07', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 10, 'recipe_servings' => 2, 'done' => 0, 'note' => 'porridge'],
    ['id' => 3, 'day' => '2026-12-14', 'type' => 'product', 'product_id' => 2, 'product_amount' => 500, 'product_qu_id' => 6, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp milk'],
    ['id' => 4, 'day' => '2026-12-19', 'type' => 'product', 'product_id' => 4, 'product_amount' => 6, 'product_qu_id' => 8, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp egg'], // +15: out of window
    ['id' => 5, 'day' => '2026-12-03', 'type' => 'product', 'product_id' => 3, 'product_amount' => 100, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp butter past'],
    ['id' => 6, 'day' => '2026-12-04', 'type' => 'product', 'product_id' => 1, 'product_amount' => 500, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 1, 'note' => 'mp apple done'],
    ['id' => 7, 'day' => '2026-12-04', 'type' => 'note', 'product_id' => '', 'product_amount' => '', 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'just a note'],
    ['id' => 8, 'day' => '2026-12-04', 'type' => 'product', 'product_id' => 99, 'product_amount' => 10, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'unknown product'],
    ['id' => 9, 'day' => '2026-12-04', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 99, 'recipe_servings' => 1, 'done' => 0, 'note' => 'unknown recipe'],
    ['id' => 10, 'day' => '2026-12-04', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 11, 'recipe_servings' => 1, 'done' => 0, 'note' => 'pseudo day'],
    ['id' => 11, 'day' => '2026-12-05', 'type' => 'product', 'product_id' => 2, 'product_amount' => 0, 'product_qu_id' => 6, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'zero amount'],
    ['id' => 12, 'day' => 'not-a-date', 'type' => 'product', 'product_id' => 1, 'product_amount' => 100, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'malformed day'],
    ['id' => 13, 'day' => '2026-12-05', 'type' => 'product', 'product_id' => 5, 'product_amount' => 900, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp potato'],
];

// The remaining stock, per product id (Apple: two lots, one expired;
// Milk: one lot; Butter and Egg: none). Waxy potatoes: the endpoint's
// include_sub_products response — its own rows (none here) plus the
// sub products' rows; the inactive sub product's row must not count.
$GLOBALS['__mp_stock'] = [
    '1' => [
        ['id' => 11, 'product_id' => 1, 'amount' => 1000, 'location_id' => 1, 'purchased_date' => '2026-11-20', 'best_before_date' => '2026-11-20'],
        ['id' => 12, 'product_id' => 1, 'amount' => 2000, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => '2027-03-04'],
    ],
    '2' => [
        ['id' => 21, 'product_id' => 2, 'amount' => 750, 'location_id' => 1, 'purchased_date' => '2026-11-04', 'best_before_date' => '2027-01-03'],
    ],
    '5' => [
        ['id' => 31, 'product_id' => 8, 'amount' => 1, 'location_id' => 3, 'purchased_date' => '2026-12-01', 'best_before_date' => '2026-12-14'],
        ['id' => 32, 'product_id' => 6, 'amount' => 300, 'location_id' => 3, 'purchased_date' => '2026-12-02', 'best_before_date' => '2026-12-24'],
        ['id' => 33, 'product_id' => 7, 'amount' => 999, 'location_id' => 3, 'purchased_date' => '2026-12-03', 'best_before_date' => '2026-12-30'],
    ],
];

// The shopping lists and their entries (all lists in one list, the
// way /api/objects/shopping_list answers). The amounts are in the
// entry's product's stock unit; qu_id is the display unit only. The
// last three rows are the exclusions: an unknown product, a zero
// amount, a product the window does not need — and the inactive sub
// product's entry (it never counts toward the parent).
$GLOBALS['__mp_shopping_lists'] = [
    ['id' => 1, 'name' => 'Shopping list'],
    ['id' => 2, 'name' => 'Seed list'],
];
$GLOBALS['__mp_shopping'] = [
    ['id' => 1, 'product_id' => 1, 'amount' => 500, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'seed:shop apple'],
    ['id' => 2, 'product_id' => 2, 'amount' => 500, 'qu_id' => 7, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'seed:shop milk'],
    ['id' => 3, 'product_id' => 8, 'amount' => 1, 'qu_id' => 9, 'shopping_list_id' => 2, 'done' => 0, 'note' => 'seed:shop bags'],
    ['id' => 4, 'product_id' => 3, 'amount' => 100, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'seed:shop butter'],
    ['id' => 5, 'product_id' => 9, 'amount' => 1, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'unknown product'],
    ['id' => 6, 'product_id' => 2, 'amount' => 0, 'qu_id' => 6, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'zero amount'],
    ['id' => 7, 'product_id' => 4, 'amount' => 3, 'qu_id' => 8, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'not needed in the window'],
    ['id' => 8, 'product_id' => 7, 'amount' => 2, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'inactive sub'],
];

function test_meal_plan(): void {
    echo "MealPlan\n";
    $today = $GLOBALS['__mp_today'];
    $entries = $GLOBALS['__mp_entries'];
    $recipes = $GLOBALS['__mp_recipes'];
    $positions = $GLOBALS['__mp_positions'];
    $nestings = $GLOBALS['__mp_nestings'];
    $products = $GLOBALS['__mp_products'];
    $units = $GLOBALS['__mp_units'];
    $locations = $GLOBALS['__mp_locations'];
    $conversions = $GLOBALS['__mp_conversions'];
    $stock = $GLOBALS['__mp_stock'];
    $shopping = $GLOBALS['__mp_shopping'];
    $shoppingLists = $GLOBALS['__mp_shopping_lists'];

    // --- windowEnd() ---
    t_eq('2026-12-18', MealPlan::windowEnd('2026-12-04'), 'window end: today + 14 days');
    t_eq(15, MealPlan::WINDOW_DAYS, 'the window covers 15 days');

    // --- summarize(): the seeded entries ---
    $summary = MealPlan::summarize($entries, $recipes, $positions, $nestings, $products, $units, $conversions, $today, 4);
    t_eq(15, $summary['window_days'], 'window_days echoed');
    t_eq('2026-12-18', $summary['window_end'], 'window_end echoed');
    t_eq(['Apple', 'Butter', 'Milk', 'Waxy potatoes'], array_map(static fn (array $p) => $p['name'], $summary['products']), 'products sorted by name');

    $byName = [];
    foreach ($summary['products'] as $product) {
        $byName[$product['name']] = $product;
    }

    // Apple: the direct entry only (the done twin is excluded), shown in
    // the stock unit.
    t_eq('1', $byName['Apple']['id'], 'Apple: product id as string');
    t_eq('g', $byName['Apple']['stock_unit'], 'Apple: stock unit name');
    t_eq('250', $byName['Apple']['needed'], 'Apple: 250 g needed (the done 500 g entry is excluded)');
    t_eq(
        [
            ['day' => '2026-12-04', 'source' => 'Meal plan', 'note' => 'mp apple', 'amount' => '250', 'unit' => 'g'],
        ],
        $byName['Apple']['entries'],
        'Apple: the direct entry, labeled "Meal plan"',
    );

    // Milk: the recipe position (1000 ml per 2 servings, entry at 2
    // servings → 1000 ml, shown as 1 l) plus the direct 500 ml.
    t_eq('1500', $byName['Milk']['needed'], 'Milk: 1000 ml from the recipe + 500 ml direct');
    t_eq(
        [
            ['day' => '2026-12-07', 'source' => 'Oat porridge (2 servings)', 'note' => 'porridge', 'amount' => '1', 'unit' => 'l'],
            ['day' => '2026-12-14', 'source' => 'Meal plan', 'note' => 'mp milk', 'amount' => '500', 'unit' => 'ml'],
        ],
        $byName['Milk']['entries'],
        'Milk: entries sorted by day, the recipe entry shown in its display unit',
    );

    // Butter: the recipe position only (the past 100 g entry is excluded).
    t_eq('200', $byName['Butter']['needed'], 'Butter: 200 g from the recipe (the past entry is excluded)');
    t_eq(
        [
            ['day' => '2026-12-07', 'source' => 'Oat porridge (2 servings)', 'note' => 'porridge', 'amount' => '200', 'unit' => 'g'],
        ],
        $byName['Butter']['entries'],
        'Butter: the recipe position, display unit = stock unit',
    );

    // Waxy potatoes: the direct entry, in the stock unit.
    t_eq('900', $byName['Waxy potatoes']['needed'], 'Waxy potatoes: 900 g needed');
    t_eq(
        [
            ['day' => '2026-12-05', 'source' => 'Meal plan', 'note' => 'mp potato', 'amount' => '900', 'unit' => 'g'],
        ],
        $byName['Waxy potatoes']['entries'],
        'Waxy potatoes: the direct entry, shown in the stock unit',
    );

    // The excluded entries leave no trace: Egg (out of window) is absent.
    t_assert(!isset($byName['Egg']), 'Egg: the out-of-window entry is excluded');

    // --- summarize(): the edge rules ---
    // The window is inclusive on both ends.
    $boundary = MealPlan::summarize(
        [
            ['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''],
            ['id' => 2, 'day' => '2026-12-18', 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''],
            ['id' => 3, 'day' => '2026-12-03', 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''],
            ['id' => 4, 'day' => '2026-12-19', 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''],
        ],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('2', $boundary['products'][0]['needed'], 'window boundaries: today and +14 in, yesterday and +15 out');
    // done arrives as a numeric string: excluded like an int
    $stringDone = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'recipe_id' => '', 'recipe_servings' => '', 'done' => '1', 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq([], $stringDone['products'], 'done as string "1": excluded');
    // an empty plan: no products at all
    t_eq(
        [],
        MealPlan::summarize([], $recipes, $positions, $nestings, $products, $units, $conversions, $today, 4)['products'],
        'empty plan: no products',
    );

    // --- recipe expansion ---
    // Servings scaling: the same recipe at 3 of 2 base servings (x1.5).
    $scaled = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 10, 'recipe_servings' => 3, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    $scaledByName = [];
    foreach ($scaled['products'] as $product) {
        $scaledByName[$product['name']] = $product;
    }
    t_eq('1500', $scaledByName['Milk']['needed'], 'scaling: 1000 ml x 1.5 -> 1500 ml');
    t_eq('1.5', $scaledByName['Milk']['entries'][0]['amount'], 'scaling: the display follows (1500 ml -> 1.5 l)');
    t_eq('l', $scaledByName['Milk']['entries'][0]['unit'], 'scaling: the display unit');
    t_eq('300', $scaledByName['Butter']['needed'], 'scaling: 200 g x 1.5 -> 300 g');

    // Nested recipes: Parent (2 base servings) includes Oat porridge at 2
    // servings; an entry at 2 Parent servings needs the porridge's
    // positions as-is.
    $nested = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 13, 'recipe_servings' => 2, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    $nestedByName = [];
    foreach ($nested['products'] as $product) {
        $nestedByName[$product['name']] = $product;
    }
    t_eq('1000', $nestedByName['Milk']['needed'], 'nesting: the child recipe contributes its positions');
    t_eq('1', $nestedByName['Milk']['entries'][0]['amount'], 'nesting: the child position shown in its display unit');
    t_eq('200', $nestedByName['Butter']['needed'], 'nesting: the child recipe contributes its positions (2)');
    t_eq('Parent (2 servings)', $nestedByName['Milk']['entries'][0]['source'], 'nesting: the entry is labeled by the top-level recipe');

    // The nesting cycle is broken: 14 → 15 → 14 stops at the second visit.
    $cycled = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 14, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    $cycledByName = [];
    foreach ($cycled['products'] as $product) {
        $cycledByName[$product['name']] = $product;
    }
    t_eq('2', $cycledByName['Apple']['needed'], 'cycle: 1 g from 14 and 1 g from 15, the loop stops');

    // round_up: 1.4 is ceiling to 2 before the quantization.
    $rounded = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 16, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('2', $rounded['products'][0]['needed'], 'round_up: 1.4 ceiling to 2');
    t_eq('2', $rounded['products'][0]['entries'][0]['amount'], 'round_up: the display is ceiled too');
    t_eq('pcs', $rounded['products'][0]['entries'][0]['unit'], 'round_up: display unit = stock unit');

    // Non-terminating servings (1/3 of a position of 100 g), quantized:
    $third = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 17, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('33.3333', $third['products'][0]['needed'], 'quantization: 100 g / 3 to 4 decimals');
    $third1 = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 17, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        1,
    );
    t_eq('33.3', $third1['products'][0]['needed'], 'quantization: 100 g / 3 to 1 decimal (half-up)');

    // base_servings 0 degrades to 1 (no division by zero).
    $noBase = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 18, 'recipe_servings' => 2, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('200', $noBase['products'][0]['needed'], 'base_servings 0: treated as 1');

    // Fractional base_servings (Grocy recipes carry them — the real
    // data: a 2.5-base recipe planned at 2.5 servings): the scale is
    // the exact division, never the truncated one. 500 g at 2.5 of 2.5
    // servings stays 500 g (truncating the base to 2 would scale by
    // 1.25 and report 625 g); 5 servings scale by 2. The same holds
    // through a nesting: the parent's entry at 1 serving contributes
    // the child's positions at the exact child scale (2.5 of 2.5).
    $fractional = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 21, 'recipe_servings' => 2.5, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('500', $fractional['products'][0]['needed'], 'fractional base_servings: 500 g at 2.5 of 2.5 servings (scale 1)');
    t_eq(
        [
            ['day' => $today, 'source' => 'Half batch soup (2.5 servings)', 'note' => '', 'amount' => '500', 'unit' => 'g'],
        ],
        $fractional['products'][0]['entries'],
        'fractional base_servings: the entry as Grocy shows it',
    );
    $fractionalDouble = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 21, 'recipe_servings' => 5, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('1000', $fractionalDouble['products'][0]['needed'], 'fractional base_servings: 500 g at 5 of 2.5 servings (scale 2)');
    $fractionalNested = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 22, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq('500', $fractionalNested['products'][0]['needed'], 'fractional base_servings through a nesting: the child scale is exact too (2.5 of 2.5)');

    // A position whose display unit has no conversion from the stock
    // unit: counted in the stock unit, shown in the display unit — the
    // way Grocy's recipe page shows it (such positions exist in real
    // data — a conversion removed after the position was created, or
    // data predating Grocy's conversion check).
    $broken = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 12, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    t_eq(1, count($broken['products']), 'no conversion to the display unit: the product still appears');
    t_eq('Butter', $broken['products'][0]['name'], 'no conversion to the display unit: the product is named');
    t_eq('10', $broken['products'][0]['needed'], 'no conversion to the display unit: still counted in the stock unit');
    t_eq(
        [
            ['day' => $today, 'source' => 'Broken recipe (1 serving)', 'note' => '', 'amount' => '10', 'unit' => 'pcs'],
        ],
        $broken['products'][0]['entries'],
        'no conversion to the display unit: the entry keeps the raw amount in the display unit',
    );

    // The position flags: variable_amount is shown as-is (counted in
    // the stock unit); only_check_single_unit_in_stock shows the typed
    // amount in its own unit (Grocy skips the factor) and counts it in
    // the stock unit through the position-unit → stock-unit conversion;
    // not_check_stock_fulfillment is skipped entirely (Grocy marks such
    // positions fulfilled).
    $flagged = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 19, 'recipe_servings' => 1, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    $flaggedByName = [];
    foreach ($flagged['products'] as $product) {
        $flaggedByName[$product['name']] = $product;
    }
    t_eq(2, count($flagged['products']), 'flags: Apple and Milk, the not-checked Butter position is skipped');
    t_eq('100', $flaggedByName['Apple']['needed'], 'variable_amount: the amount is counted in the stock unit');
    t_eq('a handful', $flaggedByName['Apple']['entries'][0]['amount'], 'variable_amount: shown as-is');
    t_eq('', $flaggedByName['Apple']['entries'][0]['unit'], 'variable_amount: no separate unit');
    t_eq('500', $flaggedByName['Milk']['needed'], 'single-unit flag: the typed amount is converted into the stock unit');
    t_eq('0.5', $flaggedByName['Milk']['entries'][0]['amount'], 'single-unit flag: the typed amount is shown');
    t_eq('l', $flaggedByName['Milk']['entries'][0]['unit'], 'single-unit flag: in the typed unit, the factor is skipped');
    t_eq([], $flaggedByName['Milk']['unconverted'], 'single-unit flag with a conversion: nothing unconvertible');
    t_assert(!isset($flaggedByName['Butter']), 'not_check_stock_fulfillment: the position is skipped');

    // The single-unit flag with a conversion to the stock unit (the
    // real-data shape: a 450 g need of a product stocked in packs):
    // the counted amount is converted through g -> pack (0.9 packs)
    // while the entry shows the amount the way Grocy does ("450 g");
    // without a conversion to the stock unit the position is
    // unconvertible: counted as zero, listed in `unconverted`.
    $singleUnit = MealPlan::summarize(
        [['id' => 1, 'day' => $today, 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 20, 'recipe_servings' => 6, 'done' => 0, 'note' => '']],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    $singleByName = [];
    foreach ($singleUnit['products'] as $product) {
        $singleByName[$product['name']] = $product;
    }
    t_eq(2, count($singleUnit['products']), 'single-unit conversions: the potato bags and the butter');
    t_eq('pack', $singleByName['Potato bags 500g']['stock_unit'], 'single-unit conversion: the product\'s stock unit');
    t_eq('0.9', $singleByName['Potato bags 500g']['needed'], 'single-unit conversion: 450 g counted as 0.9 packs');
    t_eq([], $singleByName['Potato bags 500g']['unconverted'], 'single-unit conversion: nothing unconvertible');
    t_eq(
        [
            ['day' => $today, 'source' => 'Arroz al horno (6 servings)', 'note' => '', 'amount' => '450', 'unit' => 'g'],
        ],
        $singleByName['Potato bags 500g']['entries'],
        'single-unit conversion: the entry shows the amount the way Grocy does',
    );
    t_eq('0', $singleByName['Butter']['needed'], 'unconvertible position: counted as zero (no conversion to the stock unit)');
    t_eq('15', $singleByName['Butter']['entries'][0]['amount'], 'unconvertible position: the typed amount is shown');
    t_eq('pcs', $singleByName['Butter']['entries'][0]['unit'], 'unconvertible position: in its own unit');
    t_eq(
        [['amount' => '15', 'unit' => 'pcs']],
        $singleByName['Butter']['unconverted'],
        'unconvertible position: listed for the need sentence',
    );

    // A product entry's amount is in the product's stock unit
    // (product_qu_id is a display unit only): counted as-is, shown in
    // the stock unit — the way Grocy's calendar card shows it.
    $unitEntry = MealPlan::summarize(
        [
            ['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 1, 'product_amount' => 1000, 'product_qu_id' => 5, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''], // 1000 g Apple, display unit kg
            ['id' => 2, 'day' => $today, 'type' => 'product', 'product_id' => 3, 'product_amount' => 10, 'product_qu_id' => 8, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''], // 10 g Butter, display unit pcs
        ],
        $recipes,
        $positions,
        $nestings,
        $products,
        $units,
        $conversions,
        $today,
        4,
    );
    $unitByName = [];
    foreach ($unitEntry['products'] as $product) {
        $unitByName[$product['name']] = $product;
    }
    t_eq('1000', $unitByName['Apple']['needed'], 'product entry: the amount is in the stock unit');
    t_eq(
        [
            ['day' => $today, 'source' => 'Meal plan', 'note' => '', 'amount' => '1000', 'unit' => 'g'],
        ],
        $unitByName['Apple']['entries'],
        'product entry: shown in the stock unit, the display unit is not used',
    );
    t_eq('10', $unitByName['Butter']['needed'], 'product entry: the amount is in the stock unit');
    t_eq(
        [
            ['day' => $today, 'source' => 'Meal plan', 'note' => '', 'amount' => '10', 'unit' => 'g'],
        ],
        $unitByName['Butter']['entries'],
        'product entry: shown in the stock unit',
    );

    // --- attachLots(): the stock and the shopping side ---
    $plan = MealPlan::attachLots($summary, $stock, $shopping, $shoppingLists, $products, $units, $locations, $conversions, 4);
    t_eq(4, $plan['products_total'], 'products_total');
    // The shopping entries count toward the need: Milk (1500 − 750
    // stock − 500 shopping = 250) and Butter (200 − 0 − 100 = 100)
    // stay short; Waxy potatoes (900 − 800 − 500) and Apple are
    // covered by stock + shopping list.
    t_eq(2, $plan['products_with_shortfall'], 'two products need shopping (Milk, Butter — the shopping entries count)');
    t_eq(['Apple', 'Milk', 'Butter', 'Waxy potatoes'], array_map(static fn (array $p) => $p['name'], $plan['products']), 'pantry order: by the default location (Fridge before Pantry), the unresolvable location last, then the name');
    // The units map carries the plural form of every unit name the
    // document displays (the stock units, the entry units and the
    // shopping rows' units), in first-appearance order.
    t_eq(
        ['g' => 'grams', 'ml' => 'milliliters', 'l' => 'liters', 'pack' => 'packs'],
        $plan['units'],
        'units: plural forms of the displayed unit names (first-appearance order)',
    );

    $planByName = [];
    foreach ($plan['products'] as $product) {
        $planByName[$product['name']] = $product;
    }

    // Apple: 3000 g available covers the 250 g need (no shortfall), and the
    // lots are soonest-to-expire first. The 500 g shopping entry counts
    // toward the need, shown in its own (stock) unit.
    t_eq('3000', $planByName['Apple']['available'], 'Apple: available sums the lots');
    t_eq('500', $planByName['Apple']['shopping_available'], 'Apple: the shopping entry, counted in the stock unit');
    t_eq('0', $planByName['Apple']['short'], 'Apple: covered');
    t_eq(
        [
            ['amount' => '500', 'unit' => 'g', 'product' => '', 'list' => 'Shopping list', 'note' => 'seed:shop apple'],
        ],
        $planByName['Apple']['shopping'],
        'Apple: the shopping row (own entry, no sub product name)',
    );
    t_eq(2, count($planByName['Apple']['lots']), 'Apple: two lots');
    t_eq(
        [
            'amount' => '1000',
            'unit' => 'g',
            'product' => '',
            'location' => 'Fridge',
            'note' => '',
            'purchased_date' => '2026-11-20',
            'best_before_date' => '2026-11-20',
        ],
        $planByName['Apple']['lots'][0],
        'Apple: the soonest-to-expire lot first (no sub product name on its own lots)',
    );
    t_eq('2027-03-04', $planByName['Apple']['lots'][1]['best_before_date'], 'Apple: the fresh lot second');

    // Milk: 750 ml of the 1500 ml needed in stock, plus the 500 ml
    // shopping entry (stored in the stock unit, shown in its display
    // unit — 0.5 l) → short 250. The zero-amount twin is excluded.
    t_eq('750', $planByName['Milk']['available'], 'Milk: available');
    t_eq('500', $planByName['Milk']['shopping_available'], 'Milk: the shopping entry, counted in the stock unit');
    t_eq('250', $planByName['Milk']['short'], 'Milk: the shortfall to shop for (stock + shopping list)');
    t_eq(
        [
            ['amount' => '0.5', 'unit' => 'l', 'product' => '', 'list' => 'Shopping list', 'note' => 'seed:shop milk'],
        ],
        $planByName['Milk']['shopping'],
        'Milk: the shopping row shown in the entry\'s display unit (500 ml → 0.5 l)',
    );
    t_eq(
        [
            'amount' => '750',
            'unit' => 'ml',
            'product' => '',
            'location' => 'Fridge',
            'note' => '',
            'purchased_date' => '2026-11-04',
            'best_before_date' => '2027-01-03',
        ],
        $planByName['Milk']['lots'][0],
        'Milk: the lot with the stock unit name',
    );

    // Butter: no stock at all; the done (bought) 100 g shopping entry
    // still counts (Grocy's own fulfillment view counts every entry) →
    // short 100.
    t_eq('0', $planByName['Butter']['available'], 'Butter: nothing in stock');
    t_eq('100', $planByName['Butter']['shopping_available'], 'Butter: the done shopping entry still counts');
    t_eq('100', $planByName['Butter']['short'], 'Butter: the shortfall (stock + shopping list)');
    t_eq(
        [
            ['amount' => '100', 'unit' => 'g', 'product' => '', 'list' => 'Shopping list', 'note' => 'seed:shop butter'],
        ],
        $planByName['Butter']['shopping'],
        'Butter: the done shopping row is listed',
    );
    t_eq([], $planByName['Butter']['lots'], 'Butter: no lots');

    // Waxy potatoes: the sub products' stock counts toward the parent
    // (the endpoint's include_sub_products rows): 300 g in the
    // parent's unit plus 1 pack × 500 g through the sub product's own
    // conversion; the inactive sub product's lot is excluded; sub
    // product lots carry the sub product's name. The same rule on the
    // shopping side: the Potato bags entry (1 pack, in the second list)
    // counts 500 g toward the parent and is listed with the sub
    // product's name and the list's name; the inactive sub's shopping
    // entry does not count → covered by stock + shopping list.
    t_eq('800', $planByName['Waxy potatoes']['available'], 'Waxy potatoes: the sub products\' stock, converted into the parent\'s unit');
    t_eq('500', $planByName['Waxy potatoes']['shopping_available'], 'Waxy potatoes: the sub product\'s shopping entry, converted (1 pack × 500 g) — the inactive sub\'s entry excluded');
    t_eq('0', $planByName['Waxy potatoes']['short'], 'Waxy potatoes: covered by stock + shopping list');
    t_eq(
        [
            ['amount' => '1', 'unit' => 'pack', 'product' => 'Potato bags 500g', 'list' => 'Seed list', 'note' => 'seed:shop bags'],
        ],
        $planByName['Waxy potatoes']['shopping'],
        'Waxy potatoes: the sub product\'s shopping row (counted 1 pack, shown in its own unit)',
    );
    t_eq(2, count($planByName['Waxy potatoes']['lots']), 'Waxy potatoes: the two active sub products\' lots (the inactive sub\'s lot is excluded)');
    t_eq(
        [
            'amount' => '500',
            'unit' => 'g',
            'product' => 'Potato bags 500g',
            'location' => 'Pantry',
            'note' => '',
            'purchased_date' => '2026-12-01',
            'best_before_date' => '2026-12-14',
        ],
        $planByName['Waxy potatoes']['lots'][0],
        'Waxy potatoes: the converted sub product lot (1 pack × 500), soonest to expire first',
    );
    t_eq('300', $planByName['Waxy potatoes']['lots'][1]['amount'], 'Waxy potatoes: the sub product lot in the parent\'s unit');
    t_eq('Ratte potatoes', $planByName['Waxy potatoes']['lots'][1]['product'], 'Waxy potatoes: the sub product\'s name on the lot');

    // A fully covered need: available > needed → short 0 (never negative).
    $covered = MealPlan::attachLots(
        MealPlan::summarize(
            [['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 1, 'product_amount' => 100, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => '']],
            $recipes,
            $positions,
            $nestings,
            $products,
            $units,
            $conversions,
            $today,
            4,
        ),
        $stock,
        [],
        [],
        $products,
        $units,
        $locations,
        $conversions,
        4,
    );
    t_eq('0', $covered['products'][0]['short'], 'covered: short floored at 0');
    t_eq(0, $covered['products_with_shortfall'], 'covered: no shortfall products');

    // Consumed lots (amount 0) do not count toward the available total.
    $zeroLot = MealPlan::attachLots(
        MealPlan::summarize(
            [['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 3, 'product_amount' => 10, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => '']],
            $recipes,
            $positions,
            $nestings,
            $products,
            $units,
            $conversions,
            $today,
            4,
        ),
        ['3' => [['id' => 1, 'product_id' => 3, 'amount' => 0, 'location_id' => 1, 'purchased_date' => '2026-11-01', 'best_before_date' => '2026-12-01']]],
        [],
        [],
        $products,
        $units,
        $locations,
        $conversions,
        4,
    );
    t_eq('0', $zeroLot['products'][0]['available'], 'zero-amount lot: dropped');
    t_eq('10', $zeroLot['products'][0]['short'], 'zero-amount lot: the need is uncovered');

    // Lots without a best-before date sort last; unknown locations are
    // empty names.
    $undated = MealPlan::attachLots(
        MealPlan::summarize(
            [['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => '']],
            $recipes,
            $positions,
            $nestings,
            $products,
            $units,
            $conversions,
            $today,
            4,
        ),
        [
            '1' => [
                ['id' => 2, 'product_id' => 1, 'amount' => 5, 'location_id' => 99, 'purchased_date' => '2026-10-02', 'best_before_date' => ''],
                ['id' => 1, 'product_id' => 1, 'amount' => 5, 'location_id' => 1, 'purchased_date' => '2026-10-01', 'best_before_date' => '2026-11-04'],
            ],
        ],
        [],
        [],
        $products,
        $units,
        $locations,
        $conversions,
        4,
    );
    t_eq('2026-11-04', $undated['products'][0]['lots'][0]['best_before_date'], 'dated lot first');
    t_eq('', $undated['products'][0]['lots'][1]['best_before_date'], 'lot without best-before last');
    t_eq('', $undated['products'][0]['lots'][1]['location'], 'unknown location id: empty location');

    // A sub product in its own unit with no conversion into the
    // parent's unit counts at factor 1 (Grocy's stock_current:
    // IFNULL(factor, 1.0)) — the lot is listed in the parent's unit.
    $noConvProducts = [
        ['id' => 50, 'name' => 'Plain parent', 'active' => 1, 'qu_id_stock' => 4],
        ['id' => 51, 'name' => 'Bagged sub', 'active' => 1, 'qu_id_stock' => 9, 'parent_product_id' => 50],
    ];
    $noConvUnits = [
        ['id' => 4, 'name' => 'g'],
        ['id' => 9, 'name' => 'pack'],
    ];
    $noConv = MealPlan::attachLots(
        MealPlan::summarize(
            [['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 50, 'product_amount' => 10, 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => '']],
            $recipes,
            $positions,
            $nestings,
            $noConvProducts,
            $noConvUnits,
            [],
            $today,
            4,
        ),
        ['50' => [['id' => 1, 'product_id' => 51, 'amount' => 2, 'location_id' => 1, 'purchased_date' => '2026-11-01', 'best_before_date' => '2026-12-01']]],
        [['id' => 1, 'product_id' => 51, 'amount' => 2, 'qu_id' => 9, 'shopping_list_id' => 1, 'done' => 0, 'note' => '']],
        [['id' => 1, 'name' => 'Shopping list']],
        $noConvProducts,
        $noConvUnits,
        $locations,
        [],
        4,
    );
    t_eq('2', $noConv['products'][0]['available'], 'sub without conversion: counted at factor 1');
    t_eq('2', $noConv['products'][0]['shopping_available'], 'sub without conversion: the shopping entry counted at factor 1 too');
    t_eq('6', $noConv['products'][0]['short'], 'sub without conversion: the rest is the shortfall (stock + shopping)');
    t_eq('2', $noConv['products'][0]['lots'][0]['amount'], 'sub without conversion: the raw amount');
    t_eq('g', $noConv['products'][0]['lots'][0]['unit'], 'sub without conversion: the lot in the parent\'s unit');
    t_eq('Bagged sub', $noConv['products'][0]['lots'][0]['product'], 'sub without conversion: the sub product\'s name');
    t_eq(
        [
            ['amount' => '2', 'unit' => 'pack', 'product' => 'Bagged sub', 'list' => 'Shopping list', 'note' => ''],
        ],
        $noConv['products'][0]['shopping'],
        'sub without conversion: the shopping row in its own unit, listed with the sub product\'s name',
    );

    // No shopping entries at all: the stock-only shortfall (the
    // pre-shopping numbers), empty shopping sides everywhere.
    $noShopping = MealPlan::attachLots($summary, $stock, [], [], $products, $units, $locations, $conversions, 4);
    $noShoppingByName = [];
    foreach ($noShopping['products'] as $product) {
        $noShoppingByName[$product['name']] = $product;
    }
    t_eq(3, $noShopping['products_with_shortfall'], 'no shopping entries: the stock-only shortfall (Milk, Butter, Waxy potatoes)');
    t_eq('750', $noShoppingByName['Milk']['short'], 'no shopping entries: Milk short 750 again');
    t_eq('100', $noShoppingByName['Waxy potatoes']['short'], 'no shopping entries: Waxy potatoes short 100 again');
    t_eq('0', $noShoppingByName['Apple']['shopping_available'], 'no shopping entries: shopping_available zero');
    t_eq([], $noShoppingByName['Apple']['shopping'], 'no shopping entries: no shopping rows');
    t_eq(
        ['g' => 'grams', 'ml' => 'milliliters', 'l' => 'liters'],
        $noShopping['units'],
        'no shopping entries: no shopping units in the map',
    );

    // A shopping entry whose display unit has no conversion from the
    // entry product's stock unit: counted in the stock unit, shown in
    // the display unit — the same rule as the recipe positions.
    $shopNoConv = MealPlan::attachLots(
        MealPlan::summarize(
            [['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 3, 'product_amount' => 10, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => '']],
            $recipes,
            $positions,
            $nestings,
            $products,
            $units,
            $conversions,
            $today,
            4,
        ),
        [],
        [['id' => 1, 'product_id' => 3, 'amount' => 10, 'qu_id' => 8, 'shopping_list_id' => 1, 'done' => 0, 'note' => '']],
        [['id' => 1, 'name' => 'Shopping list']],
        $products,
        $units,
        $locations,
        $conversions,
        4,
    );
    t_eq('10', $shopNoConv['products'][0]['shopping_available'], 'shopping, no conversion to the display unit: still counted in the stock unit');
    t_eq('0', $shopNoConv['products'][0]['short'], 'shopping, no conversion to the display unit: the need is covered');
    t_eq(
        [
            ['amount' => '10', 'unit' => 'pcs', 'product' => '', 'list' => 'Shopping list', 'note' => ''],
        ],
        $shopNoConv['products'][0]['shopping'],
        'shopping, no conversion to the display unit: the raw amount in the display unit',
    );

    // --- shoppingEntries(): the "To shopping list" button (NCSPEC.md
    // §4.4) ---
    // The spec's first example: 250 g of Karotten in stock, 200 g
    // needed by Bourguignon on 2026-12-15 and 250 g by Carrot cake on
    // 2026-12-16 — the stock covers the first need, drives the second
    // 200 g below zero: one entry for 200 g, noted after the row that
    // caused it, the stock zeroed for the rows after it. The display
    // unit is the product's stock unit (it has no purchase unit).
    $shopToday = '2026-12-04';
    $shopProducts = [
        ['id' => 50, 'name' => 'Karotten', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
    ];
    $shopRecipes = [
        ['id' => 60, 'name' => 'Bourguignon', 'base_servings' => 1, 'type' => ''],
        ['id' => 61, 'name' => 'Carrot cake', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions = [
        ['id' => 1, 'recipe_id' => 60, 'product_id' => 50, 'amount' => 200, 'qu_id' => 4, 'round_up' => 0],
        ['id' => 2, 'recipe_id' => 61, 'product_id' => 50, 'amount' => 250, 'qu_id' => 4, 'round_up' => 0],
    ];
    $shopPlan = [
        ['id' => 1, 'day' => '2026-12-15', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 60, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
        ['id' => 2, 'day' => '2026-12-16', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 61, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
    ];
    $shopStock = [
        '50' => [
            ['id' => 1, 'product_id' => 50, 'amount' => 250, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => '2026-12-30'],
        ],
    ];
    $additions = MealPlan::shoppingEntries($shopPlan, $shopRecipes, $shopPositions, [], $shopProducts, $units, [], $shopStock, [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '50', 'amount' => '200', 'note' => 'Needed for Carrot cake on 2026-12-16', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions,
        'shopping entries: the spec\'s Karotten example — one entry for the row that drives the stock below zero',
    );

    // The spec's second example: 500 ml of Milk in stock, a minimum of
    // 250 ml, Chocolate cake needing 300 ml — the cake's row does not
    // drive the stock below zero, but the minimum stock does: one
    // entry for 50 ml, noted "Needed for minimum stock".
    $shopProducts2 = [
        ['id' => 51, 'name' => 'Milk', 'active' => 1, 'qu_id_stock' => 6, 'min_stock_amount' => 250],
    ];
    $shopRecipes2 = [
        ['id' => 62, 'name' => 'Chocolate cake', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions2 = [
        ['id' => 3, 'recipe_id' => 62, 'product_id' => 51, 'amount' => 300, 'qu_id' => 6, 'round_up' => 0],
    ];
    $shopPlan2 = [
        ['id' => 3, 'day' => '2026-12-05', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 62, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
    ];
    $shopStock2 = [
        '51' => [
            ['id' => 2, 'product_id' => 51, 'amount' => 500, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => '2026-12-30'],
        ],
    ];
    $additions2 = MealPlan::shoppingEntries($shopPlan2, $shopRecipes2, $shopPositions2, [], $shopProducts2, $units, [], $shopStock2, [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '51', 'amount' => '50', 'note' => 'Needed for minimum stock', 'qu_id' => '6', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions2,
        'shopping entries: the spec\'s Milk example — the minimum-stock top-up only',
    );

    // The remaining rules in one scenario: an unconvertible row counts
    // zero (Paprika — no entry, and no minimum either); a covered
    // product with no minimum gets nothing (Salt); a product entry is
    // noted "Meal plan" and its amount quantizes to the instance's
    // decimal places (Yeast: 10.12346 -> 10.1235); the entry's note
    // joins the source in quotes and the minimum top-up follows the
    // rows (Cream); the parts of one (product, display unit, note)
    // group are summed within the run (Flour: two identical rows, one
    // entry for 300); a done entry with the group's key counts as
    // covered and is never amended (Cream's minimum: the done entry 77
    // carries 999 against the need 100 — the group is skipped); and an
    // entry with a different display unit does not match (entry 78, in
    // liters, leaves Cream's row part a creation).
    $shopProducts3 = [
        ['id' => 52, 'name' => 'Paprika', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
        ['id' => 53, 'name' => 'Cream', 'active' => 1, 'qu_id_stock' => 6, 'min_stock_amount' => 100],
        ['id' => 54, 'name' => 'Salt', 'active' => 1, 'qu_id_stock' => 8, 'min_stock_amount' => 0],
        ['id' => 55, 'name' => 'Yeast', 'active' => 1, 'qu_id_stock' => 4, 'qu_id_purchase' => 4, 'min_stock_amount' => 0],
        ['id' => 56, 'name' => 'Flour', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
    ];
    $shopRecipes3 = [
        ['id' => 63, 'name' => 'Soup', 'base_servings' => 1, 'type' => ''],
        ['id' => 64, 'name' => 'Bread', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions3 = [
        // Soup: 2 pcs of Paprika checked as "any amount in stock" —
        // pcs has no conversion into the stock unit g: unconvertible,
        // counted zero. And 500 ml of Cream, counted as-is.
        ['id' => 4, 'recipe_id' => 63, 'product_id' => 52, 'amount' => 2, 'qu_id' => 8, 'round_up' => 0, 'only_check_single_unit_in_stock' => 1],
        ['id' => 5, 'recipe_id' => 63, 'product_id' => 53, 'amount' => 500, 'qu_id' => 6, 'round_up' => 0],
        // Bread: 200 g of Flour per serving.
        ['id' => 6, 'recipe_id' => 64, 'product_id' => 56, 'amount' => 200, 'qu_id' => 4, 'round_up' => 0],
    ];
    $shopPlan3 = [
        ['id' => 4, 'day' => '2026-12-05', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 63, 'recipe_servings' => 1, 'done' => 0, 'note' => 'for the soup'],
        ['id' => 5, 'day' => '2026-12-05', 'type' => 'product', 'product_id' => 54, 'product_amount' => 2, 'product_qu_id' => 8, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''],
        ['id' => 6, 'day' => '2026-12-05', 'type' => 'product', 'product_id' => 55, 'product_amount' => '10.12346', 'product_qu_id' => 4, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''],
        ['id' => 7, 'day' => '2026-12-06', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 64, 'recipe_servings' => 1, 'done' => 0, 'note' => 'batch'],
        ['id' => 8, 'day' => '2026-12-06', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 64, 'recipe_servings' => 1, 'done' => 0, 'note' => 'batch'],
    ];
    $shopStock3 = [
        '53' => [
            ['id' => 3, 'product_id' => 53, 'amount' => 400, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => '2026-12-30'],
        ],
        '54' => [
            ['id' => 4, 'product_id' => 54, 'amount' => 10, 'location_id' => 3, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
        '56' => [
            ['id' => 5, 'product_id' => 56, 'amount' => 100, 'location_id' => 3, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
    ];
    $shopListEntries = [
        // The target list's current entries: Cream's minimum is covered
        // by the done entry 77 (999 against the need 100 — skipped, the
        // entry never amended), and Cream's row-part note exists in
        // liters — a different display unit, so no match.
        ['id' => 77, 'product_id' => 53, 'amount' => 999, 'qu_id' => 6, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for minimum stock'],
        ['id' => 78, 'product_id' => 53, 'amount' => 50, 'qu_id' => 7, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'Needed for Soup · “for the soup” on 2026-12-05'],
    ];
    $additions3 = MealPlan::shoppingEntries($shopPlan3, $shopRecipes3, $shopPositions3, [], $shopProducts3, $units, [], $shopStock3, $shopListEntries, $shopToday, 4);
    t_eq(
        [
            ['product_id' => '53', 'amount' => '100', 'note' => 'Needed for Soup · “for the soup” on 2026-12-05', 'qu_id' => '6', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
            ['product_id' => '53', 'amount' => '100', 'note' => 'Needed for minimum stock', 'qu_id' => '6', 'update_id' => null, 'action' => 'skip', 'covered' => '999'],
            ['product_id' => '56', 'amount' => '300', 'note' => 'Needed for Bread · “batch” on 2026-12-06', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
            ['product_id' => '55', 'amount' => '10.1235', 'note' => 'Needed for Meal plan on 2026-12-05', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions3,
        'shopping entries: unconvertible rows count zero, covered products get nothing, product entries note "Meal plan", amounts quantize, same-group parts sum, a done entry covers its group (skipped, never amended), a different display unit does not match',
    );

    // The crossed-out entries in every shape (NCSPEC.md §4.4): a done
    // entry with the group's key is a purchase already made but not yet
    // inventoried — never amended, counted as covered. Butter's need
    // 700 with 300 covered: the remainder 400 is added (no active entry
    // with the key). Cheese's need 500 with 200 covered and an active
    // entry 82 with the key: the remainder 300 updates entry 82 in
    // place. Honey's need 100 with 150 covered: skipped (the done entry
    // stays as it is). Oil's done entry carries a different note: no
    // match, the full need 100 is added.
    $shopProducts4 = [
        ['id' => 57, 'name' => 'Butter', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
        ['id' => 58, 'name' => 'Cheese', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
        ['id' => 59, 'name' => 'Honey', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
        ['id' => 60, 'name' => 'Oil', 'active' => 1, 'qu_id_stock' => 6, 'min_stock_amount' => 0],
    ];
    $shopRecipes4 = [
        ['id' => 65, 'name' => 'Pancakes', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions4 = [
        ['id' => 7, 'recipe_id' => 65, 'product_id' => 57, 'amount' => 700, 'qu_id' => 4, 'round_up' => 0],
        ['id' => 8, 'recipe_id' => 65, 'product_id' => 58, 'amount' => 500, 'qu_id' => 4, 'round_up' => 0],
        ['id' => 9, 'recipe_id' => 65, 'product_id' => 59, 'amount' => 100, 'qu_id' => 4, 'round_up' => 0],
        ['id' => 10, 'recipe_id' => 65, 'product_id' => 60, 'amount' => 100, 'qu_id' => 6, 'round_up' => 0],
    ];
    $shopPlan4 = [
        ['id' => 9, 'day' => '2026-12-10', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 65, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
    ];
    $shopListEntries4 = [
        ['id' => 80, 'product_id' => 57, 'amount' => 300, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for Pancakes on 2026-12-10'],
        ['id' => 81, 'product_id' => 58, 'amount' => 200, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for Pancakes on 2026-12-10'],
        ['id' => 82, 'product_id' => 58, 'amount' => 999, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'Needed for Pancakes on 2026-12-10'],
        ['id' => 83, 'product_id' => 59, 'amount' => 150, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for Pancakes on 2026-12-10'],
        ['id' => 84, 'product_id' => 60, 'amount' => 500, 'qu_id' => 6, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for something else on 2026-12-10'],
    ];
    $additions4 = MealPlan::shoppingEntries($shopPlan4, $shopRecipes4, $shopPositions4, [], $shopProducts4, $units, [], [], $shopListEntries4, $shopToday, 4);
    t_eq(
        [
            ['product_id' => '57', 'amount' => '400', 'note' => 'Needed for Pancakes on 2026-12-10', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '300'],
            ['product_id' => '58', 'amount' => '300', 'note' => 'Needed for Pancakes on 2026-12-10', 'qu_id' => '4', 'update_id' => '82', 'action' => 'update', 'covered' => '200'],
            ['product_id' => '59', 'amount' => '100', 'note' => 'Needed for Pancakes on 2026-12-10', 'qu_id' => '4', 'update_id' => null, 'action' => 'skip', 'covered' => '150'],
            ['product_id' => '60', 'amount' => '100', 'note' => 'Needed for Pancakes on 2026-12-10', 'qu_id' => '6', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions4,
        'shopping entries: crossed-out entries are never amended and count as covered — the remainder is added or updates the active entry, a covered need is skipped, a different note does not match',
    );

    // Minimum stock outside the plan window (NCSPEC.md §4.5): a product
    // the plan never mentions but whose min_stock_amount sits above the
    // counted stock still tops up. Filter pack: min 2, no lots of its
    // own, but its active direct sub product Filter refills carries 1.5
    // — the counted stock is 1.5, so 0.5 tops up (the sub product's lot
    // counts toward the parent). Olive oil: min 100, stock 40, and the
    // done entry 85 covers 30 of the 60 needed — the remainder 30 is
    // added. Sugar: min 100, stock 0 — 100 is added. Vinegar: min 50,
    // stock 200 — nothing. Discontinued spice: inactive, min 9 — skipped.
    $shopProducts5 = [
        ['id' => 61, 'name' => 'Sugar', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 100],
        ['id' => 62, 'name' => 'Vinegar', 'active' => 1, 'qu_id_stock' => 6, 'min_stock_amount' => 50],
        ['id' => 63, 'name' => 'Olive oil', 'active' => 1, 'qu_id_stock' => 6, 'min_stock_amount' => 100],
        ['id' => 64, 'name' => 'Filter pack', 'active' => 1, 'qu_id_stock' => 6, 'min_stock_amount' => 2],
        ['id' => 65, 'name' => 'Filter refills', 'active' => 1, 'parent_product_id' => 64, 'qu_id_stock' => 6, 'min_stock_amount' => 0],
        ['id' => 66, 'name' => 'Discontinued spice', 'active' => 0, 'qu_id_stock' => 4, 'min_stock_amount' => 9],
    ];
    $shopStock5 = [
        '63' => [
            ['id' => 6, 'product_id' => 63, 'amount' => 40, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
        '62' => [
            ['id' => 7, 'product_id' => 62, 'amount' => 200, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
        '64' => [
            ['id' => 8, 'product_id' => 65, 'amount' => 1.5, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
    ];
    $shopListEntries5 = [
        ['id' => 85, 'product_id' => 63, 'amount' => 30, 'qu_id' => 6, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for minimum stock'],
    ];
    $additions5 = MealPlan::shoppingEntries([], [], [], [], $shopProducts5, $units, [], $shopStock5, $shopListEntries5, $shopToday, 4);
    t_eq(
        [
            ['product_id' => '64', 'amount' => '0.5', 'note' => 'Needed for minimum stock', 'qu_id' => '6', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
            ['product_id' => '63', 'amount' => '30', 'note' => 'Needed for minimum stock', 'qu_id' => '6', 'update_id' => null, 'action' => 'add', 'covered' => '30'],
            ['product_id' => '61', 'amount' => '100', 'note' => 'Needed for minimum stock', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions5,
        'shopping entries: minimum stock outside the plan window tops up too — a sub product\'s lot counts toward its parent, a done entry covers its part, a product at or above its minimum gets nothing, an inactive product is skipped',
    );

    // The written amount's unit (NCSPEC.md §4.5): an addition writes
    // the product's purchase unit when the resolved conversions can
    // express the stock-unit amount in it — converted exactly — else
    // the stock unit, so the amount and its unit always agree. Flour:
    // purchase kilograms, stock grams, min 2000 g, stock 500 g — the
    // need 1500 g writes 1.5 kilograms. Quinoa pops: purchase bags,
    // stock grams, no conversion defined — the need 35 g writes 35
    // grams (the stock unit). Soup mix: purchase kilograms, stock
    // grams, conversion exists; min 3000 g, stock 0 — the need 3 kg;
    // the done entry 1 kilogram covers it, the active entry takes the
    // remainder 2 kilograms (the covered amount is in the display
    // unit, like the written one).
    $shopProducts6 = [
        ['id' => 71, 'name' => 'Flour', 'active' => 1, 'qu_id_purchase' => 5, 'qu_id_stock' => 4, 'min_stock_amount' => 2000],
        ['id' => 72, 'name' => 'Quinoa pops', 'active' => 1, 'qu_id_purchase' => 10, 'qu_id_stock' => 4, 'min_stock_amount' => 50],
        ['id' => 73, 'name' => 'Soup mix', 'active' => 1, 'qu_id_purchase' => 5, 'qu_id_stock' => 4, 'min_stock_amount' => 3000],
    ];
    $shopStock6 = [
        '71' => [
            ['id' => 9, 'product_id' => 71, 'amount' => 500, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
        '72' => [
            ['id' => 10, 'product_id' => 72, 'amount' => 15, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
    ];
    $shopConversions6 = [
        ['product_id' => 71, 'from_qu_id' => 4, 'to_qu_id' => 5, 'factor' => 0.001],
        ['product_id' => 71, 'from_qu_id' => 5, 'to_qu_id' => 4, 'factor' => 1000],
        ['product_id' => 73, 'from_qu_id' => 4, 'to_qu_id' => 5, 'factor' => 0.001],
        ['product_id' => 73, 'from_qu_id' => 5, 'to_qu_id' => 4, 'factor' => 1000],
        // Product 72 carries no conversion — the fallback to the stock
        // unit (the amount and its unit always agree).
    ];
    $shopListEntries6 = [
        ['id' => 90, 'product_id' => 73, 'amount' => 1, 'qu_id' => 5, 'shopping_list_id' => 1, 'done' => 1, 'note' => 'Needed for minimum stock'],
        ['id' => 91, 'product_id' => 73, 'amount' => 0.5, 'qu_id' => 5, 'shopping_list_id' => 1, 'done' => 0, 'note' => 'Needed for minimum stock'],
    ];
    $additions6 = MealPlan::shoppingEntries([], [], [], [], $shopProducts6, $units, $shopConversions6, $shopStock6, $shopListEntries6, $shopToday, 4);
    t_eq(
        [
            ['product_id' => '71', 'amount' => '1.5', 'note' => 'Needed for minimum stock', 'qu_id' => '5', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
            ['product_id' => '72', 'amount' => '35', 'note' => 'Needed for minimum stock', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
            ['product_id' => '73', 'amount' => '2', 'note' => 'Needed for minimum stock', 'qu_id' => '5', 'update_id' => '91', 'action' => 'update', 'covered' => '1'],
        ],
        $additions6,
        'shopping entries: the written amount is converted into the display unit exactly — the purchase unit when a resolved conversion expresses it, else the stock unit — and the done entries cover it in the display unit',
    );

    // The note survives a servings edit (NCSPEC.md §4.5): the note is
    // part of the (product, display unit, note) match key, so the
    // recipe's servings count stays out of it — the same plan at 1 and
    // at 3 servings notes the same entry, and the entry written at 1
    // serving updates in place at 3 servings (no duplicate).
    $shopProducts7 = [
        ['id' => 74, 'name' => 'Cake mix', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 0],
    ];
    $shopRecipes7 = [
        ['id' => 75, 'name' => 'Serve-agnostic cake', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions7 = [
        ['id' => 11, 'recipe_id' => 75, 'product_id' => 74, 'amount' => 200, 'qu_id' => 4, 'round_up' => 0],
    ];
    $shopPlanAt1 = [
        ['id' => 12, 'day' => '2026-12-05', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 75, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
    ];
    $shopPlanAt3 = [
        ['id' => 13, 'day' => '2026-12-05', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 75, 'recipe_servings' => 3, 'done' => 0, 'note' => ''],
    ];
    $additionsAt1 = MealPlan::shoppingEntries($shopPlanAt1, $shopRecipes7, $shopPositions7, [], $shopProducts7, $units, [], [], [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '74', 'amount' => '200', 'note' => 'Needed for Serve-agnostic cake on 2026-12-05', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additionsAt1,
        'shopping entries: the note carries the recipe name without the servings count',
    );
    // The plan entry's servings change to 3 later in the week: the
    // note is unchanged, so the entry written above (id 95, active,
    // 200 at 1 serving) matches the group — it updates in place to
    // 600 instead of a second entry being added.
    $listWrittenAt1Serving = [
        ['id' => 95, 'product_id' => 74, 'amount' => 200, 'qu_id' => 4, 'shopping_list_id' => 1, 'done' => 0, 'note' => $additionsAt1[0]['note']],
    ];
    $additionsAt3 = MealPlan::shoppingEntries($shopPlanAt3, $shopRecipes7, $shopPositions7, [], $shopProducts7, $units, [], [], $listWrittenAt1Serving, $shopToday, 4);
    t_eq(
        [
            ['product_id' => '74', 'amount' => '600', 'note' => 'Needed for Serve-agnostic cake on 2026-12-05', 'qu_id' => '4', 'update_id' => '95', 'action' => 'update', 'covered' => '0'],
        ],
        $additionsAt3,
        'shopping entries: the note survives a servings edit — the entry written at 1 serving updates in place at 3 servings, no duplicate',
    );

    // Opened stock and the minimum (NCSPEC.md §4.5): a product whose
    // Grocy flag treats opened stock as out of stock protects its
    // minimum with the unopened lots only — the plan rows keep
    // counting every lot and consume the opened ones first (Grocy's
    // consumption order), so with no rows the top-up is Grocy's own
    // amount_missing (min − unopened). Salt: opened 1500 + unopened
    // 500, min 1000 — the top-up is 500, not the 0 the full 2000
    // would give. Pepper (the flag off) counts the opened lots:
    // 2000 ≥ 1000 — nothing.
    $shopProducts8 = [
        ['id' => 76, 'name' => 'Salt', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 1000, 'treat_opened_as_out_of_stock' => 1],
        ['id' => 77, 'name' => 'Pepper', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 1000],
    ];
    $shopStock8 = [
        '76' => [
            ['id' => 12, 'product_id' => 76, 'amount' => 1500, 'open' => 1, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
            ['id' => 13, 'product_id' => 76, 'amount' => 500, 'open' => 0, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
        '77' => [
            ['id' => 14, 'product_id' => 77, 'amount' => 1500, 'open' => 1, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
            ['id' => 15, 'product_id' => 77, 'amount' => 500, 'open' => 0, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
    ];
    $additions8 = MealPlan::shoppingEntries([], [], [], [], $shopProducts8, $units, [], $shopStock8, [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '76', 'amount' => '500', 'note' => 'Needed for minimum stock', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions8,
        'shopping entries: opened stock does not protect the minimum when the product treats opened as out of stock — the top-up is Grocy\'s amount_missing (min − unopened); the flag-off product counts the opened lots (2000 ≥ 1000 — nothing)',
    );

    // The rows consume the opened lots first (NCSPEC.md §4.5): Brine
    // needs 300 g of the Salt above — the row is covered by stock (no
    // entry for it), and the top-up stays 500: the 300 came out of the
    // opened lot, the unopened 500 are untouched.
    $shopRecipes8 = [
        ['id' => 78, 'name' => 'Brine', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions8 = [
        ['id' => 16, 'recipe_id' => 78, 'product_id' => 76, 'amount' => 300, 'qu_id' => 4, 'round_up' => 0],
    ];
    $shopPlan8 = [
        ['id' => 17, 'day' => '2026-12-05', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 78, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
    ];
    $additions8b = MealPlan::shoppingEntries($shopPlan8, $shopRecipes8, $shopPositions8, [], [$shopProducts8[0]], $units, [], $shopStock8, [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '76', 'amount' => '500', 'note' => 'Needed for minimum stock', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions8b,
        'shopping entries: the plan rows keep counting the opened lots (no entry for the covered 300) and consume them first — the minimum check runs against the untouched unopened 500',
    );

    // The rows eat into the unopened lots too (NCSPEC.md §4.5): Relish
    // needs 1200 g of Pickle — opened 500 + unopened 500 — X goes 200
    // negative (the entry for the 200), and the top-up is the full
    // 1000: the rows consumed the opened and the unopened lots alike,
    // so nothing is left to protect the minimum.
    $shopProducts8c = [
        ['id' => 79, 'name' => 'Pickle', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 1000, 'treat_opened_as_out_of_stock' => 1],
    ];
    $shopRecipes8c = [
        ['id' => 80, 'name' => 'Relish', 'base_servings' => 1, 'type' => ''],
    ];
    $shopPositions8c = [
        ['id' => 20, 'recipe_id' => 80, 'product_id' => 79, 'amount' => 1200, 'qu_id' => 4, 'round_up' => 0],
    ];
    $shopPlan8c = [
        ['id' => 21, 'day' => '2026-12-05', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 80, 'recipe_servings' => 1, 'done' => 0, 'note' => ''],
    ];
    $shopStock8c = [
        '79' => [
            ['id' => 18, 'product_id' => 79, 'amount' => 500, 'open' => 1, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
            ['id' => 19, 'product_id' => 79, 'amount' => 500, 'open' => 0, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
    ];
    $additions8c = MealPlan::shoppingEntries($shopPlan8c, $shopRecipes8c, $shopPositions8c, [], $shopProducts8c, $units, [], $shopStock8c, [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '79', 'amount' => '200', 'note' => 'Needed for Relish on 2026-12-05', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
            ['product_id' => '79', 'amount' => '1000', 'note' => 'Needed for minimum stock', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions8c,
        'shopping entries: the rows consume the opened lots first and then the unopened — the shortfall entry for the 200 and the full minimum top-up (nothing unopened is left)',
    );

    // No opened lots: the flag changes nothing (NCSPEC.md §4.5) — the
    // check runs against the same stock either way. Thyme: min 2500,
    // unopened 2000 — the top-up is 500, as it would be with the flag
    // off.
    $shopProducts8d = [
        ['id' => 81, 'name' => 'Thyme', 'active' => 1, 'qu_id_stock' => 4, 'min_stock_amount' => 2500, 'treat_opened_as_out_of_stock' => 1],
    ];
    $shopStock8d = [
        '81' => [
            ['id' => 22, 'product_id' => 81, 'amount' => 2000, 'open' => 0, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => ''],
        ],
    ];
    $additions8d = MealPlan::shoppingEntries([], [], [], [], $shopProducts8d, $units, [], $shopStock8d, [], $shopToday, 4);
    t_eq(
        [
            ['product_id' => '81', 'amount' => '500', 'note' => 'Needed for minimum stock', 'qu_id' => '4', 'update_id' => null, 'action' => 'add', 'covered' => '0'],
        ],
        $additions8d,
        'shopping entries: with no opened lots the flag changes nothing — the top-up is min − stock as before',
    );
}
