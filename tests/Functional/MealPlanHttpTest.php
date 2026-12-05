<?php

declare(strict_types=1);

/**
 * The Meal plan screen's endpoint over HTTP, against the seeded stack:
 * GET /meal-plan-data (the per-product needs of the next 15 days —
 * direct entries plus recipe entries expanded to their positions — with
 * each product's stock breakdown and shopping-list entries).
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
}
