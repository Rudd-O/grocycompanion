<?php

declare(strict_types=1);

/**
 * Tests for MealPlan (the pure aggregation behind the Meal plan screen):
 * the 15-day window (today through +14), the per-product needs from
 * direct product entries and recipe entries expanded to their positions
 * (servings scaling, nested recipes, round-up, unit conversion,
 * quantization), and the stock breakdown (lots, available, short).
 *
 * The fixtures mirror the seeded test stack (ci/seed-grocy.sh) with
 * fixed dates: $today is 2026-12-04, so the results are deterministic.
 */

use OCA\GrocyCompanion\Service\MealPlan;

// --- shared fixtures -------------------------------------------------------
// (defined at include time; the scenario function below uses them)

$GLOBALS['__mp_today'] = '2026-12-04';

$GLOBALS['__mp_products'] = [
    ['id' => 1, 'name' => 'Apple', 'active' => 1, 'qu_id_stock' => 4],
    ['id' => 2, 'name' => 'Milk', 'active' => 1, 'qu_id_stock' => 6],
    ['id' => 3, 'name' => 'Butter', 'active' => 1, 'qu_id_stock' => 4],
    ['id' => 4, 'name' => 'Egg', 'active' => 1, 'qu_id_stock' => 8],
];

$GLOBALS['__mp_units'] = [
    ['id' => 4, 'name' => 'g'],
    ['id' => 5, 'name' => 'kg'],
    ['id' => 6, 'name' => 'ml'],
    ['id' => 7, 'name' => 'l'],
    ['id' => 8, 'name' => 'pcs'],
];

$GLOBALS['__mp_locations'] = [
    ['id' => 1, 'name' => 'Fridge'],
    ['id' => 2, 'name' => 'Freezer'],
    ['id' => 3, 'name' => 'Pantry'],
];

// Resolved conversions into each product's stock unit (the rows the
// import pipeline and the meal plan share).
$GLOBALS['__mp_conversions'] = [
    ['product_id' => 1, 'from_qu_id' => 5, 'to_qu_id' => 4, 'factor' => '1000'], // Apple: kg -> g
    ['product_id' => 2, 'from_qu_id' => 7, 'to_qu_id' => 6, 'factor' => '1000'], // Milk: l -> ml
];

// Recipes: 10 is the seed recipe (Oat porridge, 2 base servings); 11 is
// Grocy's pseudo mealplan-day recipe; 12 carries a position in a unit
// without a conversion into the stock unit; 13 nests 10; 14 and 15 nest
// each other (the cycle guard); 16/17/18 cover round-up, non-terminating
// servings and a malformed base_servings.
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
];

$GLOBALS['__mp_positions'] = [
    // Oat porridge: 1 l milk + 200 g butter per 2 base servings
    ['id' => 1, 'recipe_id' => 10, 'product_id' => 2, 'amount' => 1, 'qu_id' => 7, 'round_up' => 0],
    ['id' => 2, 'recipe_id' => 10, 'product_id' => 3, 'amount' => 200, 'qu_id' => 4, 'round_up' => 0],
    // Broken recipe: the pcs position has no conversion into g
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
];

$GLOBALS['__mp_nestings'] = [
    ['id' => 1, 'recipe_id' => 13, 'includes_recipe_id' => 10, 'servings' => 2],
    ['id' => 2, 'recipe_id' => 14, 'includes_recipe_id' => 15, 'servings' => 1],
    ['id' => 3, 'recipe_id' => 15, 'includes_recipe_id' => 14, 'servings' => 1],
];

// The window's meal plan entries (plus the excluded ones: out of window,
// past, done, note, unknown ids, zero amount, malformed day).
$GLOBALS['__mp_entries'] = [
    ['id' => 1, 'day' => '2026-12-04', 'type' => 'product', 'product_id' => 1, 'product_amount' => 250, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp apple'],
    ['id' => 2, 'day' => '2026-12-07', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 10, 'recipe_servings' => 2, 'done' => 0, 'note' => 'porridge'],
    ['id' => 3, 'day' => '2026-12-14', 'type' => 'product', 'product_id' => 2, 'product_amount' => 500, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp milk'],
    ['id' => 4, 'day' => '2026-12-19', 'type' => 'product', 'product_id' => 4, 'product_amount' => 6, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp egg'], // +15: out of window
    ['id' => 5, 'day' => '2026-12-03', 'type' => 'product', 'product_id' => 3, 'product_amount' => 100, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'mp butter past'],
    ['id' => 6, 'day' => '2026-12-04', 'type' => 'product', 'product_id' => 1, 'product_amount' => 500, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 1, 'note' => 'mp apple done'],
    ['id' => 7, 'day' => '2026-12-04', 'type' => 'note', 'product_id' => '', 'product_amount' => '', 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'just a note'],
    ['id' => 8, 'day' => '2026-12-04', 'type' => 'product', 'product_id' => 99, 'product_amount' => 10, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'unknown product'],
    ['id' => 9, 'day' => '2026-12-04', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 99, 'recipe_servings' => 1, 'done' => 0, 'note' => 'unknown recipe'],
    ['id' => 10, 'day' => '2026-12-04', 'type' => 'recipe', 'product_id' => '', 'product_amount' => '', 'recipe_id' => 11, 'recipe_servings' => 1, 'done' => 0, 'note' => 'pseudo day'],
    ['id' => 11, 'day' => '2026-12-05', 'type' => 'product', 'product_id' => 2, 'product_amount' => 0, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'zero amount'],
    ['id' => 12, 'day' => 'not-a-date', 'type' => 'product', 'product_id' => 1, 'product_amount' => 100, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => 'malformed day'],
];

// The remaining stock, per product id (Apple: two lots, one expired;
// Milk: one lot; Butter and Egg: none).
$GLOBALS['__mp_stock'] = [
    '1' => [
        ['id' => 11, 'amount' => 1000, 'location_id' => 1, 'purchased_date' => '2026-11-20', 'best_before_date' => '2026-11-20'],
        ['id' => 12, 'amount' => 2000, 'location_id' => 1, 'purchased_date' => '2026-12-01', 'best_before_date' => '2027-03-04'],
    ],
    '2' => [
        ['id' => 21, 'amount' => 750, 'location_id' => 1, 'purchased_date' => '2026-11-04', 'best_before_date' => '2027-01-03'],
    ],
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

    // --- windowEnd() ---
    t_eq('2026-12-18', MealPlan::windowEnd('2026-12-04'), 'window end: today + 14 days');
    t_eq(15, MealPlan::WINDOW_DAYS, 'the window covers 15 days');

    // --- summarize(): the seeded entries ---
    $summary = MealPlan::summarize($entries, $recipes, $positions, $nestings, $products, $units, $conversions, $today, 4);
    t_eq(15, $summary['window_days'], 'window_days echoed');
    t_eq('2026-12-18', $summary['window_end'], 'window_end echoed');
    t_eq(['Apple', 'Butter', 'Milk'], array_map(static fn (array $p) => $p['name'], $summary['products']), 'products sorted by name');

    $byName = [];
    foreach ($summary['products'] as $product) {
        $byName[$product['name']] = $product;
    }

    // Apple: the direct entry only (the done twin is excluded).
    t_eq('1', $byName['Apple']['id'], 'Apple: product id as string');
    t_eq('g', $byName['Apple']['stock_unit'], 'Apple: stock unit name');
    t_eq('250', $byName['Apple']['needed'], 'Apple: 250 g needed (the done 500 g entry is excluded)');
    t_eq(
        [
            ['day' => '2026-12-04', 'source' => 'Meal plan', 'note' => 'mp apple', 'amount' => '250', 'unit' => 'g', 'converted' => true],
        ],
        $byName['Apple']['entries'],
        'Apple: the direct entry, labeled "Meal plan"',
    );

    // Milk: the recipe position (1 l per 2 servings, entry at 2 servings →
    // 1000 ml) plus the direct 500 ml.
    t_eq('1500', $byName['Milk']['needed'], 'Milk: 1000 ml from the recipe + 500 ml direct');
    t_eq(
        [
            ['day' => '2026-12-07', 'source' => 'Oat porridge (2 servings)', 'note' => 'porridge', 'amount' => '1000', 'unit' => 'ml', 'converted' => true],
            ['day' => '2026-12-14', 'source' => 'Meal plan', 'note' => 'mp milk', 'amount' => '500', 'unit' => 'ml', 'converted' => true],
        ],
        $byName['Milk']['entries'],
        'Milk: entries sorted by day, the recipe entry converted to the stock unit',
    );

    // Butter: the recipe position only (the past 100 g entry is excluded).
    t_eq('200', $byName['Butter']['needed'], 'Butter: 200 g from the recipe (the past entry is excluded)');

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
    t_eq('1500', $scaledByName['Milk']['needed'], 'scaling: 1 l x 1.5 -> 1500 ml');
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

    // round_up: 1.4 is ceiling to 2 before the conversion and quantization.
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

    // A position in a unit without a conversion into the stock unit is
    // informational: shown in its own unit, not counted in the need
    // (such positions exist in real data — a conversion removed after
    // the position was created, or data predating Grocy's conversion
    // check).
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
    t_eq(1, count($broken['products']), 'missing conversion: the product still appears');
    t_eq('Butter', $broken['products'][0]['name'], 'missing conversion: the product is named');
    t_eq('0', $broken['products'][0]['needed'], 'missing conversion: the amount is not counted in the need');
    t_eq(
        [
            ['day' => $today, 'source' => 'Broken recipe (1 serving)', 'note' => '', 'amount' => '10', 'unit' => 'pcs', 'converted' => false],
        ],
        $broken['products'][0]['entries'],
        'missing conversion: the entry keeps its own unit and is flagged',
    );

    // A product entry's amount is in the entry's own unit (product_qu_id):
    // converted like a position when a conversion exists.
    $unitEntry = MealPlan::summarize(
        [
            ['id' => 1, 'day' => $today, 'type' => 'product', 'product_id' => 1, 'product_amount' => 1, 'product_qu_id' => 5, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''], // 1 kg Apple
            ['id' => 2, 'day' => $today, 'type' => 'product', 'product_id' => 3, 'product_amount' => 10, 'product_qu_id' => 8, 'recipe_id' => '', 'recipe_servings' => '', 'done' => 0, 'note' => ''], // 10 pcs Butter (no conversion)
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
    t_eq('1000', $unitByName['Apple']['needed'], 'product entry: 1 kg converts to 1000 g');
    t_eq(
        [
            ['day' => $today, 'source' => 'Meal plan', 'note' => '', 'amount' => '1000', 'unit' => 'g', 'converted' => true],
        ],
        $unitByName['Apple']['entries'],
        'product entry: converted into the stock unit',
    );
    t_eq('0', $unitByName['Butter']['needed'], 'product entry: the unconvertible amount is not counted');
    t_eq(
        [
            ['day' => $today, 'source' => 'Meal plan', 'note' => '', 'amount' => '10', 'unit' => 'pcs', 'converted' => false],
        ],
        $unitByName['Butter']['entries'],
        'product entry: the unconvertible entry keeps its own unit and is flagged',
    );

    // --- attachLots(): the stock side ---
    $plan = MealPlan::attachLots($summary, $stock, $units, $locations);
    t_eq(3, $plan['products_total'], 'products_total');
    t_eq(2, $plan['products_with_shortfall'], 'two products need shopping (Milk, Butter)');
    t_eq(['Milk', 'Butter', 'Apple'], array_map(static fn (array $p) => $p['name'], $plan['products']), 'shopping order: shortfall first, then name');

    $planByName = [];
    foreach ($plan['products'] as $product) {
        $planByName[$product['name']] = $product;
    }

    // Apple: 3000 g available covers the 250 g need (no shortfall), and the
    // lots are soonest-to-expire first.
    t_eq('3000', $planByName['Apple']['available'], 'Apple: available sums the lots');
    t_eq('0', $planByName['Apple']['short'], 'Apple: covered');
    t_eq(2, count($planByName['Apple']['lots']), 'Apple: two lots');
    t_eq(
        [
            'amount' => '1000',
            'unit' => 'g',
            'location' => 'Fridge',
            'purchased_date' => '2026-11-20',
            'best_before_date' => '2026-11-20',
        ],
        $planByName['Apple']['lots'][0],
        'Apple: the soonest-to-expire lot first',
    );
    t_eq('2027-03-04', $planByName['Apple']['lots'][1]['best_before_date'], 'Apple: the fresh lot second');

    // Milk: 750 ml of the 1500 ml needed → short 750.
    t_eq('750', $planByName['Milk']['available'], 'Milk: available');
    t_eq('750', $planByName['Milk']['short'], 'Milk: the shortfall to shop for');
    t_eq(
        [
            'amount' => '750',
            'unit' => 'ml',
            'location' => 'Fridge',
            'purchased_date' => '2026-11-04',
            'best_before_date' => '2027-01-03',
        ],
        $planByName['Milk']['lots'][0],
        'Milk: the lot with the stock unit name',
    );

    // Butter: no stock at all → the whole need is the shortfall.
    t_eq('0', $planByName['Butter']['available'], 'Butter: nothing in stock');
    t_eq('200', $planByName['Butter']['short'], 'Butter: short by the whole need');
    t_eq([], $planByName['Butter']['lots'], 'Butter: no lots');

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
        $units,
        $locations,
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
        ['3' => [['id' => 1, 'amount' => 0, 'location_id' => 1, 'purchased_date' => '2026-11-01', 'best_before_date' => '2026-12-01']]],
        $units,
        $locations,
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
                ['id' => 2, 'amount' => 5, 'location_id' => 99, 'purchased_date' => '2026-10-02', 'best_before_date' => ''],
                ['id' => 1, 'amount' => 5, 'location_id' => 1, 'purchased_date' => '2026-10-01', 'best_before_date' => '2026-11-04'],
            ],
        ],
        $units,
        $locations,
    );
    t_eq('2026-11-04', $undated['products'][0]['lots'][0]['best_before_date'], 'dated lot first');
    t_eq('', $undated['products'][0]['lots'][1]['best_before_date'], 'lot without best-before last');
    t_eq('', $undated['products'][0]['lots'][1]['location'], 'unknown location id: empty location');
}
