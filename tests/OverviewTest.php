<?php

declare(strict_types=1);

/**
 * Tests for GrocyOverview (the pure summary behind the Overview screen):
 * product count, expired products (stock past its best-before date),
 * chores due (next due time today or in the past), and the product
 * search's lot listing.
 *
 * The fixtures mirror the seeded test stack (ci/seed-grocy.sh) with
 * fixed dates: $today is 2026-11-18, so the results are deterministic.
 */

use OCA\GrocyCompanion\Service\GrocyOverview;

// --- shared fixtures -------------------------------------------------------
// (defined at include time; the scenario function below uses them)

$GLOBALS['__ov_today'] = '2026-11-18';

$GLOBALS['__ov_products'] = [
    ['id' => 1, 'name' => 'Apple', 'active' => 1, 'qu_id_stock' => 4],
    ['id' => 2, 'name' => 'Milk', 'active' => 1, 'qu_id_stock' => 6],
    ['id' => 3, 'name' => 'Butter', 'active' => 1, 'qu_id_stock' => 4],
    ['id' => 4, 'name' => 'Egg', 'active' => 1, 'qu_id_stock' => 8],
    // inactive: never matched by the search, never counted as a product
    ['id' => 5, 'name' => 'Old thing', 'active' => 0, 'qu_id_stock' => 4],
];

$GLOBALS['__ov_units'] = [
    ['id' => 4, 'name' => 'g', 'name_plural' => 'g'],
    ['id' => 6, 'name' => 'ml', 'name_plural' => 'ml'],
    ['id' => 8, 'name' => 'pcs', 'name_plural' => 'pcs'],
];

$GLOBALS['__ov_locations'] = [
    ['id' => 1, 'name' => 'Fridge'],
    ['id' => 2, 'name' => 'Freezer'],
];

// /api/stock rows: one per stocked product, with its earliest
// best-before date (Grocy 4.7 shape).
$GLOBALS['__ov_stock'] = [
    ['amount' => 3000, 'best_before_date' => '2026-11-04', 'product' => ['id' => 1, 'name' => 'Apple', 'qu_id_stock' => 4]],
    ['amount' => 750, 'best_before_date' => '2026-12-18', 'product' => ['id' => 2, 'name' => 'Milk', 'qu_id_stock' => 6]],
    ['amount' => 200, 'best_before_date' => '', 'product' => ['id' => 3, 'name' => 'Butter', 'qu_id_stock' => 4]],
];

// /api/chores rows: Grocy's own next due time per active chore.
$GLOBALS['__ov_chores'] = [
    ['chore_name' => 'Water the plants', 'next_estimated_execution_time' => '2026-11-18 23:59:59'],
    ['chore_name' => 'Change bed linen', 'next_estimated_execution_time' => '2026-11-13 23:59:59'],
    ['chore_name' => 'Clean the oven', 'next_estimated_execution_time' => '2026-12-18 23:59:59'],
    // manually tracked: Grocy's sentinel — never due
    ['chore_name' => 'Service the car', 'next_estimated_execution_time' => '2999-12-31 23:59:59'],
    // no next time at all: never due
    ['chore_name' => 'Unscheduled', 'next_estimated_execution_time' => ''],
];

function test_overview(): void {
    echo "GrocyOverview\n";
    $today = $GLOBALS['__ov_today'];
    $products = $GLOBALS['__ov_products'];
    $stock = $GLOBALS['__ov_stock'];
    $chores = $GLOBALS['__ov_chores'];
    $units = $GLOBALS['__ov_units'];
    $locations = $GLOBALS['__ov_locations'];

    // --- summarize() ---
    $summary = GrocyOverview::summarize($products, $stock, $chores, $units, $today);
    t_eq(5, $summary['products']['total'], 'products.total counts every product');
    t_eq(3, $summary['products']['in_stock'], 'products.in_stock counts the stocked ones (Apple, Milk, Butter)');
    t_eq(1, $summary['expired_products']['total'], 'one expired product (Apple)');
    t_eq(2, $summary['due_chores']['total'], 'two chores due (Water the plants, Change bed linen)');
    // a zero-amount stock row does not count as stocked
    t_eq(
        0,
        GrocyOverview::summarize(
            [],
            [['amount' => 0, 'best_before_date' => '', 'product' => ['name' => 'X', 'qu_id_stock' => 4]]],
            [],
            $units,
            $today,
        )['products']['in_stock'],
        'zero-amount stock row: not in stock',
    );
    // a decimal amount counts
    t_eq(
        1,
        GrocyOverview::summarize(
            [],
            [['amount' => 0.5, 'best_before_date' => '', 'product' => ['name' => 'X', 'qu_id_stock' => 4]]],
            [],
            $units,
            $today,
        )['products']['in_stock'],
        'decimal-amount stock row: in stock',
    );

    // --- expiredProducts() ---
    $expired = GrocyOverview::expiredProducts($stock, $units, $today);
    t_eq(1, $expired['total'], 'expired total');
    t_eq(
        [
            'name' => 'Apple',
            'best_before_date' => '2026-11-04',
            'amount' => '3000',
            'unit' => 'g',
        ],
        $expired['items'][0],
        'expired item: name, date, exact amount, unit name',
    );

    // no date -> not expired; future date -> not expired; empty stock -> nothing
    t_eq(0, GrocyOverview::expiredProducts([], $units, $today)['total'], 'empty stock: none expired');
    t_eq(
        0,
        GrocyOverview::expiredProducts(
            [['amount' => 10, 'best_before_date' => '', 'product' => ['name' => 'X', 'qu_id_stock' => 4]]],
            $units,
            $today,
        )['total'],
        'no best-before date: not expired',
    );
    t_eq(
        0,
        GrocyOverview::expiredProducts(
            [['amount' => 10, 'best_before_date' => $today . 'x', 'product' => ['name' => 'X', 'qu_id_stock' => 4]]],
            $units,
            $today,
        )['total'],
        'future date: not expired',
    );
    t_eq(
        1,
        GrocyOverview::expiredProducts(
            [['amount' => 10, 'best_before_date' => $today, 'product' => ['name' => 'X', 'qu_id_stock' => 4]]],
            $units,
            $today,
        )['total'],
        'best before today: expired',
    );
    t_eq(
        0,
        GrocyOverview::expiredProducts(
            [['amount' => 10, 'best_before_date' => '2026-11-04', 'product' => ['name' => '', 'qu_id_stock' => 4]]],
            $units,
            $today,
        )['total'],
        'row without product name skipped',
    );
    // decimal amount (API number) normalized, exact
    t_eq(
        '2.5',
        GrocyOverview::expiredProducts(
            [['amount' => 2.5, 'best_before_date' => '2026-11-04', 'product' => ['name' => 'X', 'qu_id_stock' => 6]]],
            $units,
            $today,
        )['items'][0]['amount'],
        'decimal amount normalized to "2.5"',
    );
    // unknown unit id -> empty unit name (still listed)
    $noUnit = GrocyOverview::expiredProducts(
        [['amount' => 1, 'best_before_date' => '2026-11-04', 'product' => ['name' => 'X', 'qu_id_stock' => 99]]],
        $units,
        $today,
    );
    t_eq('', $noUnit['items'][0]['unit'], 'unknown unit id: empty unit name');

    // --- dueChores() ---
    $due = GrocyOverview::dueChores($chores, $today);
    t_eq(
        [
            'name' => 'Change bed linen',
            'due_date' => '2026-11-13',
            'overdue_days' => 5,
        ],
        $due['items'][0],
        'overdue chore first: date + days past',
    );
    t_eq(
        [
            'name' => 'Water the plants',
            'due_date' => '2026-11-18',
            'overdue_days' => 0,
        ],
        $due['items'][1],
        'due-today chore second: overdue_days 0',
    );
    t_eq(0, GrocyOverview::dueChores([], $today)['total'], 'no chores: none due');
    t_eq(
        0,
        GrocyOverview::dueChores(
            [['chore_name' => '', 'next_estimated_execution_time' => '2020-01-01 00:00:00']],
            $today,
        )['total'],
        'chore without name skipped',
    );
    // future due time -> not due
    t_eq(
        0,
        GrocyOverview::dueChores(
            [['chore_name' => 'Later', 'next_estimated_execution_time' => '2026-11-19 08:00:00']],
            $today,
        )['total'],
        'due tomorrow: not due',
    );
    // the manual sentinel at any time
    t_eq(
        0,
        GrocyOverview::dueChores(
            [['chore_name' => 'Manual', 'next_estimated_execution_time' => '2999-12-31 00:00:00']],
            $today,
        )['total'],
        'manual sentinel: never due',
    );
    // time-of-day does not shift the date: due at 00:00 counts as due today
    t_eq(
        1,
        GrocyOverview::dueChores(
            [['chore_name' => 'Now', 'next_estimated_execution_time' => '2026-11-18 00:00:00']],
            $today,
        )['total'],
        'due at 00:00 today: due',
    );

    // --- productLots() ---
    $appleEntries = [
        ['id' => 12, 'amount' => 2000, 'location_id' => 1, 'purchased_date' => '2026-11-16', 'best_before_date' => '2027-02-16'],
        ['id' => 11, 'amount' => 1000, 'location_id' => 2, 'purchased_date' => '2026-10-30', 'best_before_date' => '2026-11-04'],
    ];

    $apple = GrocyOverview::productLots($products, $appleEntries, $units, $locations, 'Apple');
    t_assert($apple !== null, 'Apple found (exact name)');
    t_eq('Apple', $apple['name'], 'product name');
    t_eq('g', $apple['stock_unit'], 'stock unit name');
    t_assert($apple['in_stock'] === true, 'Apple in stock');
    t_eq(2, count($apple['lots']), 'two lots');
    // soonest to expire first (the fixture is deliberately out of order)
    t_eq('2026-11-04', $apple['lots'][0]['best_before_date'], 'lot 1: soonest best-before first');
    t_eq('1000', $apple['lots'][0]['amount'], 'lot 1: exact amount');
    t_eq('g', $apple['lots'][0]['unit'], 'lot 1: unit name');
    t_eq('2026-10-30', $apple['lots'][0]['purchased_date'], 'lot 1: purchase date');
    t_eq('Freezer', $apple['lots'][0]['location'], 'lot 1: location name');
    t_eq('2027-02-16', $apple['lots'][1]['best_before_date'], 'lot 2: the fresh lot second');
    t_eq('2000', $apple['lots'][1]['amount'], 'lot 2: exact amount');
    t_eq('Fridge', $apple['lots'][1]['location'], 'lot 2: location name');
    // an unknown location id yields an empty location (no row breakage)
    t_eq(
        '',
        GrocyOverview::productLots(
            $products,
            [['id' => 1, 'amount' => 5, 'location_id' => 99, 'purchased_date' => '2026-10-01', 'best_before_date' => '']],
            $units,
            $locations,
            'Apple',
        )['lots'][0]['location'],
        'unknown location id: empty location',
    );

    t_eq($apple, GrocyOverview::productLots($products, $appleEntries, $units, $locations, 'apple'), 'case-insensitive match');
    t_eq($apple, GrocyOverview::productLots($products, $appleEntries, $units, $locations, '  Apple  '), 'surrounding whitespace trimmed');
    t_assert(GrocyOverview::productLots($products, $appleEntries, $units, $locations, 'Apples') === null, 'not a full name: null');
    t_assert(GrocyOverview::productLots($products, $appleEntries, $units, $locations, 'Nonexistent') === null, 'unknown product: null');
    t_assert(GrocyOverview::productLots($products, $appleEntries, $units, $locations, 'Old thing') === null, 'inactive product: null');

    // Egg: exists, has no lots -> the "not in stock" state
    $egg = GrocyOverview::productLots($products, [], $units, $locations, 'Egg');
    t_assert($egg !== null, 'Egg found');
    t_assert($egg['in_stock'] === false, 'Egg not in stock');
    t_eq([], $egg['lots'], 'Egg: no lots');
    t_eq('pcs', $egg['stock_unit'], 'Egg stock unit name');

    // consumed lots (amount 0) are dropped; a fully consumed product is
    // "not in stock"
    $consumed = GrocyOverview::productLots(
        $products,
        [['id' => 1, 'amount' => 0, 'purchased_date' => '2026-10-01', 'best_before_date' => '2026-11-04']],
        $units,
        $locations,
        'Apple',
    );
    t_assert($consumed['in_stock'] === false, 'fully consumed: not in stock');
    t_eq([], $consumed['lots'], 'fully consumed: no lots');

    // lots without a best-before date sort last
    $undated = GrocyOverview::productLots(
        $products,
        [
            ['id' => 1, 'amount' => 5, 'purchased_date' => '2026-10-01', 'best_before_date' => '2026-11-04'],
            ['id' => 2, 'amount' => 5, 'purchased_date' => '2026-10-02', 'best_before_date' => ''],
        ],
        $units,
        $locations,
        'Apple',
    );
    t_eq('2026-11-04', $undated['lots'][0]['best_before_date'], 'dated lot first');
    t_eq('', $undated['lots'][1]['best_before_date'], 'lot without best-before last');

    // same best-before -> by purchase date (the lot id is internal and is
    // stripped from the payload, so the dates carry the visible order)
    $tie = GrocyOverview::productLots(
        $products,
        [
            ['id' => 2, 'amount' => 5, 'purchased_date' => '2026-10-02', 'best_before_date' => '2026-11-04'],
            ['id' => 1, 'amount' => 5, 'purchased_date' => '2026-10-01', 'best_before_date' => '2026-11-04'],
        ],
        $units,
        $locations,
        'Apple',
    );
    t_eq('2026-10-01', $tie['lots'][0]['purchased_date'], 'earlier purchase date first on a tie');

    // --- isActiveForSearch() ---
    t_assert(GrocyOverview::isActiveForSearch(['name' => 'Apple', 'active' => 1], 'Apple'), 'active int 1');
    t_assert(GrocyOverview::isActiveForSearch(['name' => 'Apple', 'active' => '1'], 'apple'), 'active string "1"');
    t_assert(GrocyOverview::isActiveForSearch(['name' => 'Apple', 'active' => true], 'Apple'), 'active bool true');
    t_assert(GrocyOverview::isActiveForSearch(['name' => 'Apple'], 'Apple'), 'no active field: active');
    t_assert(!GrocyOverview::isActiveForSearch(['name' => 'Apple', 'active' => 0], 'Apple'), 'inactive int 0');
    t_assert(!GrocyOverview::isActiveForSearch(['name' => 'Apple', 'active' => '0'], 'Apple'), 'inactive string "0"');
    t_assert(!GrocyOverview::isActiveForSearch(['name' => 'Apple', 'active' => false], 'Apple'), 'inactive bool false');
    t_assert(!GrocyOverview::isActiveForSearch(['name' => 'Apple'], 'apples'), 'no match: false');
}
