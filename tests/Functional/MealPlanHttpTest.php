<?php

declare(strict_types=1);

/**
 * The Meal plan screen's endpoints over HTTP, against the seeded stack:
 * GET /meal-plan-data (the per-product needs of the next 15 days —
 * direct entries plus recipe entries expanded to their positions — with
 * each product's stock breakdown and shopping-list entries),
 * GET /meal-plan/shop-missing/preview (the "To shopping list" button's
 * preview: the entries the addition would write) and
 * POST /meal-plan/shop-missing (the preview's confirmation: the
 * window's missing products into the shopping list, matching entries
 * updated in place — the test previews, presses twice to pin the
 * idempotence, crosses an entry off to pin the skip, halves it to pin
 * the shortfall, and restores the list afterwards).
 *
 * The expected document is not hard-coded: each test re-reads the same
 * data through Grocy's own REST API (host side) and recomputes it with
 * the pure MealPlan service — so the suite stays green whatever lots
 * earlier import tests added.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

use OCA\GrocyCompanion\Service\Decimal;
use OCA\GrocyCompanion\Service\MealPlan;

require_once __DIR__ . '/../../lib/Exception/SetupException.php';
require_once __DIR__ . '/../../lib/Service/Decimal.php';
require_once __DIR__ . '/../../lib/Service/MealPlan.php';
require_once __DIR__ . '/../../lib/Service/Units.php';

final class MealPlanHttpTest extends FunctionalTestCase {
    public function test_meal_plan_requires_configuration(): void {
        // Point the user's Grocy at an unreachable URL: the endpoint must
        // report setup_error without touching Grocy.
        $this->saveConfig('http://unreachable.invalid', 'whatever');

        $resp = $this->http('GET', $this->appPath('/meal-plan-data'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('setup_error', $resp['json']['status']);
        $this->assertIsString($resp['json']['message']);
    }

    public function test_meal_plan_matches_grocy(): void {
        $this->requireGrocy();
        $this->saveConfig();

        $resp = $this->http('GET', $this->appPath('/meal-plan-data'));
        $this->assertSame(200, $resp['status']);
        $json = $resp['json'];
        $this->assertSame('ok', $json['status'], 'mealPlan() must succeed: ' . ($json['message'] ?? ''));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $json['today']);
        $today = $json['today'];
        $this->assertSame(date('Y-m-d', strtotime($today . ' +14 days')), $json['window_end']);

        // Recompute the expected document from Grocy's own API (host
        // side), the same way the app does inside the container.
        [$status, $mealPlan] = $this->grocy('GET', 'objects/meal_plan');
        $this->assertSame(200, $status);
        [$status, $recipes] = $this->grocy('GET', 'objects/recipes');
        $this->assertSame(200, $status);
        [$status, $positions] = $this->grocy('GET', 'objects/recipes_pos');
        $this->assertSame(200, $status);
        [$status, $nestings] = $this->grocy('GET', 'objects/recipes_nestings');
        $this->assertSame(200, $status);
        [$status, $products] = $this->grocy('GET', 'objects/products');
        $this->assertSame(200, $status);
        [$status, $units] = $this->grocy('GET', 'objects/quantity_units');
        $this->assertSame(200, $status);
        [$status, $locations] = $this->grocy('GET', 'objects/locations');
        $this->assertSame(200, $status);
        [$status, $conversions] = $this->grocy('GET', 'objects/quantity_unit_conversions_resolved');
        $this->assertSame(200, $status);
        [$status, $shopping] = $this->grocy('GET', 'objects/shopping_list');
        $this->assertSame(200, $status);
        [$status, $shoppingLists] = $this->grocy('GET', 'objects/shopping_lists');
        $this->assertSame(200, $status);

        // The instance's decimal places for stock amounts (Grocy answers
        // its built-in default when the setting is absent).
        $amountDecimals = 4;
        [$status, $setting] = $this->grocy('GET', 'user/settings/stock_decimal_places_amounts');
        if ($status === 200 && is_array($setting) && array_key_exists('value', $setting)) {
            $amountDecimals = (int)Decimal::toDecimalString($setting['value']);
        }

        $summary = MealPlan::summarize(
            $mealPlan,
            $recipes,
            $positions,
            $nestings,
            $products,
            $units,
            $conversions,
            $today,
            $amountDecimals,
        );
        $stock = [];
        foreach (array_unique(array_column($summary['products'], 'id')) as $productId) {
            [$status, $entries] = $this->grocy('GET', "stock/products/$productId/entries?include_sub_products=true");
            $this->assertSame(200, $status);
            $stock[$productId] = $entries;
        }
        $expected = MealPlan::attachLots($summary, $stock, $shopping, $shoppingLists, $products, $units, $locations, $conversions, $amountDecimals);
        $this->assertSame($expected, $json['meal_plan'], 'the meal plan document matches the host-side recompute');

        // Structural checks (clearer failure messages than the whole-array
        // compare above): the amounts are exact decimal strings, and the
        // lots sum to the available total.
        $this->assertSame($expected['products_total'], $json['meal_plan']['products_total']);
        foreach ($json['meal_plan']['products'] as $product) {
            foreach (['id', 'name', 'stock_unit', 'needed', 'available', 'shopping_available', 'short'] as $field) {
                $this->assertIsString($product[$field]);
            }
            foreach (['needed', 'available', 'shopping_available', 'short'] as $field) {
                $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $product[$field]);
            }
            // The shortfall is the need minus stock minus the shopping
            // list, floored at 0 (exact decimal math on the trimmed
            // amounts).
            $covered = bcadd($product['available'], $product['shopping_available'], 20);
            $expectedShort = bccomp($product['needed'], $covered, 20) > 0
                ? rtrim(rtrim(bcsub($product['needed'], $covered, 20), '0'), '.')
                : '0';
            $this->assertSame($expectedShort, $product['short'], "short = needed − (available + shopping_available), floored at 0 ({$product['name']})");
            $sum = '0';
            foreach ($product['lots'] as $lot) {
                $this->assertIsString($lot['amount']);
                $this->assertIsString($lot['unit']);
                $this->assertIsString($lot['product']);
                $this->assertIsString($lot['location']);
                $this->assertIsString($lot['note']);
                $sum = bcadd($sum, $lot['amount'], 20);
            }
            $this->assertSame(0, bccomp($sum, $product['available'], 20), "lots sum to the available total ({$product['name']})");
            foreach ($product['entries'] as $entry) {
                foreach (['day', 'source', 'note', 'amount', 'unit'] as $field) {
                    $this->assertIsString($entry[$field]);
                }
                $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $entry['amount']);
            }
            foreach ($product['shopping'] as $row) {
                foreach (['amount', 'unit', 'product', 'list', 'note'] as $field) {
                    $this->assertIsString($row[$field]);
                }
                $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $row['amount']);
            }
        }

        // The seeded stack carries the seed's meal plan entries (the seed
        // script creates them): the needed products include the seed's
        // Apple, Milk, Butter and Dried mushrooms, and the window's
        // 15 days are echoed.
        $this->assertSame(15, $json['meal_plan']['window_days']);
        $names = array_map(static fn (array $p) => $p['name'], $json['meal_plan']['products']);
        foreach (['Apple', 'Milk', 'Butter', 'Dried mushrooms', 'Waxy potatoes'] as $seedName) {
            $this->assertContains($seedName, $names, "seeded needed product missing: $seedName");
        }

        // The units map covers every unit name the document displays
        // (the stock units, the entry display units and the shopping
        // rows' units), in first-appearance order — the client picks the
        // singular / plural form per displayed amount from it.
        $shownUnits = [];
        foreach ($json['meal_plan']['products'] as $product) {
            $shownUnits[$product['stock_unit']] = true;
            foreach ($product['entries'] as $entry) {
                $shownUnits[$entry['unit']] = true;
            }
            foreach ($product['shopping'] as $row) {
                $shownUnits[$row['unit']] = true;
            }
        }
        $this->assertEquals(array_keys($shownUnits), array_keys($json['meal_plan']['units']), 'units: covers the displayed unit names, first-appearance order');
        foreach ($json['meal_plan']['units'] as $plural) {
            $this->assertIsString($plural);
            $this->assertNotSame('', $plural);
        }

        // The seed's Waxy potatoes: no own stock, but two active sub
        // products are stocked — 300 g in the parent's unit and 1 pack ×
        // 500 g through the sub product's own conversion — so the
        // sub products' stock counts toward the parent (as in Grocy's
        // stock_current), and the sub product's lots carry the sub
        // product's name. The same rule on the shopping side: the seed's
        // Potato bags entry (1 pack, in the seed's second list) counts
        // 500 g toward the parent — stock + shopping list cover the 900
        // g need.
        $potatoes = null;
        foreach ($json['meal_plan']['products'] as $product) {
            if ($product['name'] === 'Waxy potatoes') {
                $potatoes = $product;
            }
        }
        $this->assertNotNull($potatoes, 'the seeded Waxy potatoes product is listed');
        $this->assertSame('900', $potatoes['needed']);
        $this->assertSame('800', $potatoes['available'], "the sub products' stock, converted into the parent's unit");
        $this->assertSame('500', $potatoes['shopping_available'], "the sub product's shopping entry, converted into the parent's unit");
        $this->assertSame('0', $potatoes['short'], 'stock + shopping list cover the need');
        $this->assertCount(2, $potatoes['lots'], "the two active sub products' lots");
        $lotNames = array_map(static fn (array $lot) => $lot['product'], $potatoes['lots']);
        $this->assertContains('Ratte potatoes', $lotNames, "the sub product's name on its lot");
        $this->assertContains('Potato bags 500g', $lotNames, "the converted sub product's name on its lot");
        $this->assertCount(1, $potatoes['shopping'], 'one shopping row: the sub product\'s entry (the inactive sub\'s entry is excluded)');
        $this->assertSame('Potato bags 500g', $potatoes['shopping'][0]['product'], "the sub product's name on its shopping row");
        $this->assertSame('1', $potatoes['shopping'][0]['amount']);
        $this->assertSame('pack', $potatoes['shopping'][0]['unit'], 'the entry is shown in its own unit');

        // The seed's Dried mushrooms position: 1 pack (the product's
        // stock unit) per 2 base servings, display unit cup (no
        // pack→cup conversion): counted in the need, shown as "1 cup" —
        // the way Grocy's recipe page shows it.
        $mushrooms = null;
        foreach ($json['meal_plan']['products'] as $product) {
            if ($product['name'] === 'Dried mushrooms') {
                $mushrooms = $product;
            }
        }
        $this->assertNotNull($mushrooms, 'the seeded Dried mushrooms product is listed');
        $this->assertSame('pack', $mushrooms['stock_unit']);
        $this->assertSame('1', $mushrooms['needed'], 'the position is counted in the stock unit');
        $this->assertSame('0', $mushrooms['shopping_available'], 'no shopping entries for the mushrooms');
        $this->assertSame([], $mushrooms['shopping'], 'no shopping rows for the mushrooms');
        $this->assertSame('1', $mushrooms['short'], 'no stock for the mushrooms: the whole need is the shortfall');
        $this->assertNotEmpty($mushrooms['entries']);
        foreach ($mushrooms['entries'] as $entry) {
            $this->assertSame('1', $entry['amount']);
            $this->assertSame('cup', $entry['unit']);
        }
    }

    public function test_shop_missing_writes_in_place_and_is_idempotent(): void {
        $this->requireGrocy();
        $this->saveConfig();

        // The app's own "today" (the container's clock) — the recompute
        // below must use the same reference date.
        $resp = $this->http('GET', $this->appPath('/meal-plan-data'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('ok', $resp['json']['status'], 'meal-plan-data must be ok: ' . ($resp['json']['message'] ?? ''));
        $today = $resp['json']['today'];

        // Everything the pure service needs, from Grocy's own API (host
        // side) — the same way the meal plan document test does.
        [$status, $mealPlan] = $this->grocy('GET', 'objects/meal_plan');
        $this->assertSame(200, $status);
        [$status, $recipes] = $this->grocy('GET', 'objects/recipes');
        $this->assertSame(200, $status);
        [$status, $positions] = $this->grocy('GET', 'objects/recipes_pos');
        $this->assertSame(200, $status);
        [$status, $nestings] = $this->grocy('GET', 'objects/recipes_nestings');
        $this->assertSame(200, $status);
        [$status, $products] = $this->grocy('GET', 'objects/products');
        $this->assertSame(200, $status);
        [$status, $units] = $this->grocy('GET', 'objects/quantity_units');
        $this->assertSame(200, $status);
        [$status, $conversions] = $this->grocy('GET', 'objects/quantity_unit_conversions_resolved');
        $this->assertSame(200, $status);
        [$status, $shoppingLists] = $this->grocy('GET', 'objects/shopping_lists');
        $this->assertSame(200, $status);

        // The instance's decimal places for stock amounts.
        $amountDecimals = 4;
        [$status, $setting] = $this->grocy('GET', 'user/settings/stock_decimal_places_amounts');
        if ($status === 200 && is_array($setting) && array_key_exists('value', $setting)) {
            $amountDecimals = (int)Decimal::toDecimalString($setting['value']);
        }

        // The target list: the smallest id (Grocy's default).
        $listId = null;
        $listName = '';
        foreach ($shoppingLists as $list) {
            $id = (int)($list['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($listId === null || $id < $listId) {
                $listId = $id;
                $listName = trim((string)($list['name'] ?? ''));
            }
        }
        $this->assertNotNull($listId, 'the seeded stack carries a shopping list');

        // The baseline: the whole shopping list — the match candidates
        // and the cleanup's reference.
        [$status, $shopping] = $this->grocy('GET', 'objects/shopping_list');
        $this->assertSame(200, $status);
        $baseline = [];
        $listEntries = [];
        foreach ($shopping as $row) {
            $baseline[(string)$row['id']] = $row;
            if ((int)($row['shopping_list_id'] ?? 0) === $listId) {
                $listEntries[] = $row;
            }
        }

        // The stock side, exactly as the controller fetches it (the
        // products the window needs).
        $summary = MealPlan::summarize(
            $mealPlan,
            $recipes,
            $positions,
            $nestings,
            $products,
            $units,
            $conversions,
            $today,
            $amountDecimals,
        );
        $stock = [];
        // The stock fetch mirrors the endpoint's: the window's needs
        // plus every product with a non-zero min_stock_amount (the walk
        // itself skips inactive products; the fetch does not).
        $stockIds = array_map('strval', array_unique(array_column($summary['products'], 'id')));
        foreach ($products as $product) {
            $id = (string)($product['id'] ?? '');
            if ($id === '' || in_array($id, $stockIds, true)) {
                continue;
            }
            $min = Decimal::parseQuantity($product['min_stock_amount'] ?? 0) ?? '0';
            if (bccomp($min, '0', 20) !== 0) {
                $stockIds[] = $id;
            }
        }
        foreach ($stockIds as $productId) {
            [$status, $entries] = $this->grocy('GET', "stock/products/$productId/entries?include_sub_products=true");
            $this->assertSame(200, $status);
            $stock[$productId] = $entries;
        }

        // The recompute: the pure service over the target list's current
        // entries — the endpoint and the test must agree whatever the
        // list carries (the done entries included).
        $recompute = function (array $listRows) use ($mealPlan, $recipes, $positions, $nestings, $products, $units, $conversions, $stock, $today, $amountDecimals): array {
            return MealPlan::shoppingEntries(
                $mealPlan,
                $recipes,
                $positions,
                $nestings,
                $products,
                $units,
                $conversions,
                $stock,
                $listRows,
                $today,
                $amountDecimals,
            );
        };
        $currentRows = function () use ($listId): array {
            [$status, $shopping] = $this->grocy('GET', 'objects/shopping_list');
            $this->assertSame(200, $status);
            $rows = [];
            foreach ($shopping as $row) {
                if ((int)($row['shopping_list_id'] ?? 0) === $listId) {
                    $rows[] = $row;
                }
            }
            return $rows;
        };
        // The preview's assertions: one row per group, in the endpoint's
        // own words — the action, the amount to write, the covered
        // amount, and the entry an update amends (with the amount it
        // replaces).
        $assertPreview = function (array $expected, array $listRows) use ($listName): void {
            $resp = $this->http('GET', $this->appPath('/meal-plan/shop-missing/preview'));
            $this->assertSame(200, $resp['status']);
            $this->assertSame('ok', $resp['json']['status'], 'the preview must succeed: ' . ($resp['json']['message'] ?? ''));
            $this->assertSame($listName, $resp['json']['list']);
            $this->assertCount(count($expected), $resp['json']['entries'], 'the preview lists every group exactly once');
            $byKey = [];
            foreach ($resp['json']['entries'] as $entry) {
                $byKey[(string)$entry['product_id'] . '|' . (string)$entry['note']] = $entry;
            }
            $amountsById = [];
            foreach ($listRows as $row) {
                $amountsById[(string)$row['id']] = (string)$row['amount'];
            }
            foreach ($expected as $group) {
                $key = (string)$group['product_id'] . '|' . (string)$group['note'];
                $this->assertArrayHasKey($key, $byKey, 'the preview carries the group: ' . $group['note']);
                $entry = $byKey[$key];
                $this->assertSame($group['action'], $entry['action'], 'the preview action: ' . $group['note']);
                $this->assertSame(0, bccomp((string)$group['amount'], (string)$entry['amount'], 6), 'the preview amount: ' . $group['note']);
                $this->assertSame(0, bccomp((string)$group['covered'], (string)$entry['covered'], 6), 'the preview covered: ' . $group['note']);
                $this->assertSame(
                    $group['update_id'] === null ? null : (string)$group['update_id'],
                    $entry['update_id'] === null ? null : (string)$entry['update_id'],
                    'the preview update target: ' . $group['note'],
                );
                if ($group['action'] === 'update') {
                    $this->assertArrayHasKey((string)$group['update_id'], $amountsById, 'the update targets a list entry');
                    $this->assertSame(0, bccomp($amountsById[(string)$group['update_id']], (string)$entry['current_amount'], 6), 'the preview carries the amount the update replaces: ' . $group['note']);
                }
                $this->assertIsString($entry['product_name']);
                $this->assertNotSame('', $entry['product_name'], 'the preview names the product');
                $this->assertIsString($entry['unit']);
                $this->assertIsString($entry['unit_plural']);
            }
        };

        $expected = $recompute($listEntries);
        $writes = array_values(array_filter($expected, static fn (array $group): bool => $group['action'] !== 'skip'));
        $expectedAdded = count(array_filter($writes, static fn (array $group): bool => $group['action'] === 'add'));

        $created = [];
        $byId = [];
        try {
            // The preview first: what the first press would write —
            // the groups, their actions and amounts — before anything
            // is touched.
            $assertPreview($expected, $listEntries);

            // The first press: the endpoint's counts must match the
            // recompute, and the writes must have landed.
            $resp = $this->http('POST', $this->appPath('/meal-plan/shop-missing'));
            $this->assertSame(200, $resp['status']);
            $this->assertSame('ok', $resp['json']['status'], 'shop-missing must succeed: ' . ($resp['json']['message'] ?? ''));
            $this->assertSame($expectedAdded, $resp['json']['added']);
            $this->assertSame(count($writes) - $expectedAdded, $resp['json']['updated']);
            $this->assertSame(count($expected) - count($writes), $resp['json']['skipped']);
            $this->assertSame($listName, $resp['json']['list']);

            [$status, $after] = $this->grocy('GET', 'objects/shopping_list');
            $this->assertSame(200, $status);
            foreach ($after as $row) {
                $byId[(string)$row['id']] = $row;
            }
            $created = array_diff_key($byId, $baseline);
            $this->assertCount($expectedAdded, $created, 'the new entries were created');
            foreach ($created as $row) {
                $this->assertSame($listId, (int)$row['shopping_list_id'], 'the created entries are in the target list');
            }
            // Every expected write is on the list now: the creations
            // with their amount, the updates set to their amount (the
            // entry the update targeted, by id); a skipped group has no
            // active entry, and the done entry covering it keeps its
            // amount.
            foreach ($expected as $write) {
                if ($write['action'] === 'skip') {
                    foreach ($byId as $row) {
                        if ((int)($row['shopping_list_id'] ?? 0) !== $listId
                            || (string)$row['product_id'] !== $write['product_id']
                            || trim((string)($row['note'] ?? '')) !== $write['note']
                            || (int)($row['done'] ?? 0) === 0) {
                            continue;
                        }
                        $this->assertSame(0, bccomp((string)$row['amount'], (string)($baseline[(string)$row['id']]['amount'] ?? $row['amount']), 6), 'the done entry covering a skipped group keeps its amount');
                    }
                    continue;
                }
                $matched = false;
                foreach ($byId as $row) {
                    if ((string)$row['product_id'] !== $write['product_id']
                        || trim((string)($row['note'] ?? '')) !== $write['note']) {
                        continue;
                    }
                    if ($write['update_id'] !== null) {
                        if ((string)$row['id'] === $write['update_id']) {
                            $this->assertSame(0, bccomp((string)$row['amount'], $write['amount'], 6), 'the matched entry was updated in place to the computed amount');
                            $matched = true;
                        }
                    } elseif (isset($created[(string)$row['id']])) {
                        $this->assertSame(0, bccomp((string)$row['amount'], $write['amount'], 6), 'the created entry carries the computed amount');
                        $matched = true;
                    }
                }
                $this->assertTrue($matched, 'the write is on the list: ' . $write['note']);
            }

            // The second press: the same entries are updated in place —
            // nothing new is created, nothing is duplicated.
            $resp = $this->http('POST', $this->appPath('/meal-plan/shop-missing'));
            $this->assertSame(200, $resp['status']);
            $this->assertSame('ok', $resp['json']['status'], 'the second press must succeed: ' . ($resp['json']['message'] ?? ''));
            $this->assertSame(0, $resp['json']['added'], 'the second press adds nothing new');
            $this->assertSame(count($writes), $resp['json']['updated'], 'the second press updates every entry in place');
            [$status, $after2] = $this->grocy('GET', 'objects/shopping_list');
            $this->assertSame(200, $status);
            $ids1 = array_map('strval', array_keys($byId));
            sort($ids1);
            $ids2 = array_map(static fn (array $row): string => (string)$row['id'], $after2);
            sort($ids2);
            $this->assertSame($ids1, $ids2, 'no entry was duplicated by the second press');

            // The crossed-out entry: the list's active entry for one
            // group is checked off — a purchase already made but not
            // yet inventoried (the group's entry: created by the first
            // press, or already on the list). The group it covers is
            // skipped: the preview shows the skip with the covered
            // amount, the confirmation writes nothing for it, and the
            // entry is never amended.
            $doneId = null;
            foreach ($after2 as $row) {
                if ((int)($row['shopping_list_id'] ?? 0) !== $listId || (int)($row['done'] ?? 0) !== 0) {
                    continue;
                }
                foreach ($expected as $group) {
                    if ((string)$group['product_id'] === (string)$row['product_id']
                        && trim((string)($row['note'] ?? '')) === $group['note']) {
                        $doneId = (string)$row['id'];
                        break 2;
                    }
                }
            }
            $this->assertNotNull($doneId, 'a group\'s entry is on the list to cross off');
            $doneAmount = (string)$byId[$doneId]['amount'];
            [$status] = $this->grocy('PUT', "objects/shopping_list/$doneId", ['done' => 1]);
            $this->assertSame(204, $status);

            $listDone = $currentRows();
            $expected = $recompute($listDone);
            $writes = array_values(array_filter($expected, static fn (array $group): bool => $group['action'] !== 'skip'));
            $assertPreview($expected, $listDone);

            $resp = $this->http('POST', $this->appPath('/meal-plan/shop-missing'));
            $this->assertSame(200, $resp['status']);
            $this->assertSame('ok', $resp['json']['status'], 'the press after crossing off must succeed: ' . ($resp['json']['message'] ?? ''));
            $this->assertSame(0, $resp['json']['added'], 'the crossed-off group is not re-added');
            $this->assertSame(count($writes), $resp['json']['updated'], 'the other entries are updated in place');
            $this->assertSame(count($expected) - count($writes), $resp['json']['skipped'], 'the crossed-off group is skipped');
            [$status, $afterDone] = $this->grocy('GET', 'objects/shopping_list');
            $this->assertSame(200, $status);
            $this->assertCount(count($byId), $afterDone, 'the crossed-off press creates nothing');
            foreach ($afterDone as $row) {
                if ((string)$row['id'] === $doneId) {
                    $this->assertSame(1, (int)$row['done'], 'the entry stays crossed out');
                    $this->assertSame(0, bccomp((string)$row['amount'], $doneAmount, 6), 'the crossed-off entry is never amended');
                }
            }

            // The shortfall: the crossed-off entry's amount is halved —
            // the purchase in transit no longer covers the full need.
            // The remainder is added fresh (no active entry carries the
            // group's key), and the crossed-off entry is still never
            // amended.
            $half = bcdiv($doneAmount, '2', 10);
            [$status] = $this->grocy('PUT', "objects/shopping_list/$doneId", ['amount' => $half]);
            $this->assertSame(204, $status);

            $listHalf = $currentRows();
            $expected = $recompute($listHalf);
            $writes = array_values(array_filter($expected, static fn (array $group): bool => $group['action'] !== 'skip'));
            $expectedAdded = count(array_filter($writes, static fn (array $group): bool => $group['action'] === 'add'));
            $assertPreview($expected, $listHalf);

            $resp = $this->http('POST', $this->appPath('/meal-plan/shop-missing'));
            $this->assertSame(200, $resp['status']);
            $this->assertSame('ok', $resp['json']['status'], 'the shortfall press must succeed: ' . ($resp['json']['message'] ?? ''));
            $this->assertSame($expectedAdded, $resp['json']['added'], 'the remainder is added fresh');
            $this->assertSame(count($writes) - $expectedAdded, $resp['json']['updated'], 'the other entries are updated in place');

            // The crossed-off entry still carries its halved amount;
            // the new entry carries the remainder.
            [$status, $afterHalf] = $this->grocy('GET', 'objects/shopping_list');
            $this->assertSame(200, $status);
            $remainder = false;
            foreach ($afterHalf as $row) {
                if ((string)$row['id'] === $doneId) {
                    $this->assertSame(1, (int)$row['done'], 'the entry stays crossed out');
                    $this->assertSame(0, bccomp((string)$row['amount'], $half, 6), 'the crossed-off entry keeps its halved amount');
                    continue;
                }
                if ((int)($row['shopping_list_id'] ?? 0) !== $listId || isset($baseline[(string)$row['id']])) {
                    continue;
                }
                foreach ($expected as $group) {
                    if ($group['action'] === 'add'
                        && (string)$group['product_id'] === (string)$row['product_id']
                        && trim((string)($row['note'] ?? '')) === $group['note']) {
                        $this->assertSame(0, bccomp((string)$row['amount'], $group['amount'], 6), 'the remainder entry carries the computed amount');
                        $remainder = true;
                    }
                }
            }
            $this->assertTrue($remainder, 'the remainder was added as a new entry');
        } finally {
            // Restore the stack, best effort: every entry the presses
            // created is removed — the first press's creations and the
            // shortfall press's remainder — and the baseline entries
            // are put back as they were (amount and done state).
            [$status, $final] = $this->grocy('GET', 'objects/shopping_list');
            if ($status === 200) {
                foreach ($final as $row) {
                    $id = (string)$row['id'];
                    if (!isset($baseline[$id])) {
                        $this->grocy('DELETE', 'objects/shopping_list/' . $id);
                        continue;
                    }
                    $orig = $baseline[$id];
                    if ((int)($row['done'] ?? 0) !== (int)($orig['done'] ?? 0)) {
                        $this->grocy('PUT', "objects/shopping_list/$id", ['done' => (int)($orig['done'] ?? 0)]);
                    }
                    if ((string)($row['amount'] ?? '') !== (string)($orig['amount'] ?? '')) {
                        $this->grocy('PUT', "objects/shopping_list/$id", ['amount' => $orig['amount']]);
                    }
                }
            }
        }
    }
}
