<?php

declare(strict_types=1);

/**
 * The Overview screen's endpoints over HTTP, against the live stack:
 * GET /overview (product count, expired products, chores due) and
 * GET /product (the product search: lots or "not in stock").
 *
 * The expected numbers are not hard-coded: each test re-reads the same
 * data through Grocy's own REST API (host side) and checks the app's
 * summary against it, and the product search picks its products from
 * the instance's own data — so the suite stays green on any populated
 * stack (the seeded one or a real household's), whatever lots earlier
 * import tests added.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

final class OverviewHttpTest extends FunctionalTestCase {
    public function test_overview_requires_configuration(): void {
        // Point the user's Grocy at an unreachable URL: the endpoint must
        // report setup_error without touching Grocy.
        $this->saveConfig('http://unreachable.invalid', 'whatever');

        $resp = $this->http('GET', $this->appPath('/overview'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('setup_error', $resp['json']['status']);
        $this->assertIsString($resp['json']['message']);
    }

    public function test_overview_matches_grocy(): void {
        $this->requireGrocy();
        $this->saveConfig();

        $resp = $this->http('GET', $this->appPath('/overview'));
        $this->assertSame(200, $resp['status']);
        $json = $resp['json'];
        $this->assertSame('ok', $json['status'], 'overview() must succeed: ' . ($json['message'] ?? ''));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $json['today']);
        $today = $json['today'];

        // --- products ---
        [$status, $products] = $this->grocy('GET', 'objects/products');
        $this->assertSame(200, $status);
        // The app counts every product (active or not) in the total.
        $this->assertSame(count($products), $json['overview']['products']['total'], 'products total');
        // In stock = the stock rows with a remaining amount.
        [$status, $stock] = $this->grocy('GET', 'stock');
        $this->assertSame(200, $status);
        $inStock = 0;
        foreach ($stock as $row) {
            if ((float)$row['amount'] > 0) {
                $inStock++;
            }
        }
        $this->assertSame($inStock, $json['overview']['products']['in_stock'], 'products in stock');

        // --- expired products ---
        $expiredNames = [];
        foreach ($stock as $row) {
            $date = (string)($row['best_before_date'] ?? '');
            if ($date !== '' && strcmp($date, $today) <= 0) {
                $expiredNames[] = $row['product']['name'];
            }
        }
        $appExpiredNames = array_map(
            static fn (array $item) => $item['name'],
            $json['overview']['expired_products']['items'],
        );
        sort($expiredNames);
        sort($appExpiredNames);
        $this->assertSame($expiredNames, $appExpiredNames, 'expired products list');
        $this->assertSame(count($expiredNames), $json['overview']['expired_products']['total'], 'expired total');

        // The expired lot's unit name is the product's stock unit name.
        [$status, $units] = $this->grocy('GET', 'objects/quantity_units');
        $this->assertSame(200, $status);
        $unitNames = [];
        foreach ($units as $qu) {
            $unitNames[(string)$qu['id']] = $qu['name'];
        }
        foreach ($json['overview']['expired_products']['items'] as $item) {
            $product = null;
            foreach ($products as $p) {
                if (($p['name'] ?? '') === $item['name']) {
                    $product = $p;
                    break;
                }
            }
            $this->assertNotNull($product, "expired item references a real product: {$item['name']}");
            $this->assertSame($unitNames[(string)($product['qu_id_stock'] ?? '')] ?? '', $item['unit']);
        }

        // The units map carries the plural form of every unit name the
        // document displays (here: the expired items' units).
        $this->assertIsArray($json['units']);
        foreach ($json['overview']['expired_products']['items'] as $item) {
            $this->assertArrayHasKey($item['unit'], $json['units'], "units map covers the expired item's unit: {$item['unit']}");
        }

        // --- chores due ---
        [$status, $chores] = $this->grocy('GET', 'chores');
        $this->assertSame(200, $status);
        $dueChores = [];
        foreach ($chores as $chore) {
            $next = (string)($chore['next_estimated_execution_time'] ?? '');
            if ($next === '') {
                continue;
            }
            $due = substr($next, 0, 10);
            if ($due === '2999-12-31' || strcmp($due, $today) > 0) {
                continue;
            }
            $dueChores[] = $chore['chore_name'];
        }
        $appDueChores = array_map(
            static fn (array $item) => $item['name'],
            $json['overview']['due_chores']['items'],
        );
        sort($dueChores);
        sort($appDueChores);
        $this->assertSame($dueChores, $appDueChores, 'chores due list');
        $this->assertSame(count($dueChores), $json['overview']['due_chores']['total'], 'chores due total');

        // The instance carries products (requireGrocy() skips an empty
        // one): the overview is not vacuously empty.
        $this->assertGreaterThan(0, count($products), 'products present');
    }

    public function test_product_returns_the_lots(): void {
        $this->requireGrocy();
        $this->saveConfig();

        // The searched product: the first active one the instance has in
        // stock, picked from its own data (the suite runs on any
        // populated stack — seeded or a real household's). The name is
        // deduplicated against earlier active products: the search
        // resolves the first active match, so a stocked product whose
        // name an earlier active product carries would not be the one
        // found.
        [$status, $products] = $this->grocy('GET', 'objects/products');
        $this->assertSame(200, $status);
        [$status, $stock] = $this->grocy('GET', 'stock');
        $this->assertSame(200, $status);
        $stockedIds = [];
        foreach ($stock as $row) {
            if ((float)$row['amount'] > 0) {
                $stockedIds[(string)($row['product']['id'] ?? '')] = true;
            }
        }
        $chosen = null;
        $seenActiveNames = [];
        foreach ($products as $product) {
            if ((int)($product['active'] ?? 1) !== 1) {
                continue;
            }
            $name = trim((string)($product['name'] ?? ''));
            if (!isset($seenActiveNames[$name]) && isset($stockedIds[(string)($product['id'] ?? '')])) {
                $chosen = $product;
                break;
            }
            $seenActiveNames[$name] = true;
        }
        $this->assertNotNull($chosen, 'the stack carries an active product in stock');

        // The product's stock unit and its plural, host side (the way
        // Units::forms resolves them).
        [$status, $units] = $this->grocy('GET', 'objects/quantity_units');
        $this->assertSame(200, $status);
        [$status, $locations] = $this->grocy('GET', 'objects/locations');
        $this->assertSame(200, $status);
        $unitNames = [];
        $unitPlurals = [];
        foreach ($units as $unit) {
            $unitName = trim((string)($unit['name'] ?? ''));
            if ($unitName !== '') {
                $unitNames[(string)($unit['id'] ?? '')] = $unitName;
                $plural = trim((string)($unit['name_plural'] ?? ''));
                $unitPlurals[$unitName] = $plural !== '' ? $plural : $unitName;
            }
        }
        $name = trim((string)($chosen['name'] ?? ''));
        $stockUnit = $unitNames[(string)($chosen['qu_id_stock'] ?? '')] ?? '';
        $expectedUnits = $stockUnit === '' ? [] : [$stockUnit => $unitPlurals[$stockUnit]];

        $resp = $this->http('GET', $this->appPath('/product?name=' . rawurlencode($name)));
        $this->assertSame(200, $resp['status']);
        $json = $resp['json'];
        $this->assertSame('ok', $json['status']);
        $this->assertNotNull($json['product'], "$name must be found");
        $this->assertSame($name, $json['product']['name']);
        $this->assertSame($stockUnit, $json['product']['stock_unit']);
        $this->assertTrue($json['product']['in_stock']);
        $this->assertNotEmpty($json['product']['lots']);
        $this->assertSame($expectedUnits, $json['units'], 'the units map carries the plural form of the product\'s stock unit');

        // Every lot carries the exact amount, the stock unit's name, the
        // location, and the two dates.
        [$status, $entries] = $this->grocy('GET', 'stock/products/' . (string)$chosen['id'] . '/entries');
        $this->assertSame(200, $status);
        $locationNames = [''];
        foreach ($locations as $location) {
            $locationNames[] = (string)($location['name'] ?? '');
        }
        foreach ($json['product']['lots'] as $lot) {
            $this->assertIsString($lot['amount']);
            $this->assertSame($stockUnit, $lot['unit']);
            $this->assertIsString($lot['location']);
            $this->assertContains($lot['location'], $locationNames, 'location is a known location name (or empty)');
            $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $lot['amount'], 'amount is an exact decimal string');
            foreach (['purchased_date', 'best_before_date'] as $field) {
                $this->assertMatchesRegularExpression('/^(\d{4}-\d{2}-\d{2})?$/', $lot[$field]);
            }
        }
        // The listing sums to the stock the Grocy side shows.
        $sum = '0';
        foreach ($json['product']['lots'] as $lot) {
            $sum = bcadd($sum, $lot['amount'], 10);
        }
        $expected = '0';
        foreach ($entries as $entry) {
            if ((float)$entry['amount'] > 0) {
                $expected = bcadd($expected, (string)$entry['amount'], 10);
            }
        }
        $this->assertSame(0, bccomp($expected, $sum, 10), 'lot amounts sum to Grocy stock');
    }

    public function test_product_not_in_stock(): void {
        $this->requireGrocy();
        $this->saveConfig();

        // The searched product: the first active one the instance has no
        // stock for (no stock row with a remaining amount) — the "not in
        // stock" state, picked from its own data.
        [$status, $products] = $this->grocy('GET', 'objects/products');
        $this->assertSame(200, $status);
        [$status, $stock] = $this->grocy('GET', 'stock');
        $this->assertSame(200, $status);
        $stockedIds = [];
        foreach ($stock as $row) {
            if ((float)$row['amount'] > 0) {
                $stockedIds[(string)($row['product']['id'] ?? '')] = true;
            }
        }
        $chosen = null;
        $seenActiveNames = [];
        foreach ($products as $product) {
            if ((int)($product['active'] ?? 1) !== 1) {
                continue;
            }
            $name = trim((string)($product['name'] ?? ''));
            if (!isset($seenActiveNames[$name]) && !isset($stockedIds[(string)($product['id'] ?? '')])) {
                $chosen = $product;
                break;
            }
            $seenActiveNames[$name] = true;
        }
        if ($chosen === null) {
            $this->markTestSkipped('the stack carries no active product without stock');
        }

        [$status, $units] = $this->grocy('GET', 'objects/quantity_units');
        $this->assertSame(200, $status);
        $unitNames = [];
        $unitPlurals = [];
        foreach ($units as $unit) {
            $unitName = trim((string)($unit['name'] ?? ''));
            if ($unitName !== '') {
                $unitNames[(string)($unit['id'] ?? '')] = $unitName;
                $plural = trim((string)($unit['name_plural'] ?? ''));
                $unitPlurals[$unitName] = $plural !== '' ? $plural : $unitName;
            }
        }
        $name = trim((string)($chosen['name'] ?? ''));
        $stockUnit = $unitNames[(string)($chosen['qu_id_stock'] ?? '')] ?? '';
        $expectedUnits = $stockUnit === '' ? [] : [$stockUnit => $unitPlurals[$stockUnit]];

        $resp = $this->http('GET', $this->appPath('/product?name=' . rawurlencode($name)));
        $this->assertSame(200, $resp['status']);
        $json = $resp['json'];
        $this->assertSame('ok', $json['status']);
        $this->assertNotNull($json['product'], "$name must be found");
        $this->assertSame($name, $json['product']['name']);
        $this->assertFalse($json['product']['in_stock']);
        $this->assertSame([], $json['product']['lots']);
        $this->assertSame($expectedUnits, $json['units']);
    }

    public function test_product_unknown_name_returns_null(): void {
        $this->requireGrocy();
        $this->saveConfig();

        $resp = $this->http('GET', $this->appPath('/product?name=No-such-product-' . bin2hex(random_bytes(4))));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('ok', $resp['json']['status']);
        $this->assertNull($resp['json']['product']);
        $this->assertSame([], $resp['json']['units']);
    }

    public function test_product_requires_a_name(): void {
        $this->saveConfig();

        $resp = $this->http('GET', $this->appPath('/product'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('setup_error', $resp['json']['status']);
        $this->assertStringContainsString('name', $resp['json']['message']);
    }
}
