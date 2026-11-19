<?php

declare(strict_types=1);

/**
 * reference() and preview() against the REAL Grocy container of the test
 * stack (http://grocy from inside the NC container). Skips itself when
 * the stack is absent or unseeded, so the suite stays green elsewhere.
 */

namespace OCA\GrocyCompanion\Tests\Integration;

use OCA\GrocyCompanion\Service\GrocyClient;

final class ReferencePreviewTest extends IntegrationTestCase {
    /** @var array<string, mixed>[] real Grocy products (seeded stack) */
    private array $grocyProducts = [];

    protected function setUp(): void {
        parent::setUp();
        $this->scratchUser();
        try {
            $client = new GrocyClient(gi_grocy_base_url(), gi_grocy_api_key());
            $products = $client->get('objects/products', 'Grocy');
            if (!is_array($products) || $products === []) {
                throw new \RuntimeException('Grocy returned no products (unseeded stack?)');
            }
            $this->grocyProducts = $products;
        } catch (\Throwable $e) {
            $this->markTestSkipped('Grocy stack not reachable or not seeded: ' . $e->getMessage());
        }
    }

    private function configureUser(): void {
        gi_config_service()->save($this->loggedInUid(), [
            'grocy_base_url' => gi_grocy_base_url(),
            'grocy_api_key' => gi_grocy_api_key(),
        ]);
    }

    private function reference(): array {
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request());
        return $controller->reference()->getData();
    }

    public function test_reference_without_config_is_setup_error(): void {
        $data = $this->reference();
        $this->assertSame('setup_error', $data['status']);
        $this->assertSame('Configure the Grocy base URL and API key first.', $data['message']);
    }

    public function test_reference_returns_typeahead_payload(): void {
        $this->configureUser();
        $data = $this->reference();
        $this->assertSame('ok', $data['status']);
        $this->assertIsArray($data['products']);
        $this->assertNotEmpty($data['products']);
        foreach ($data['products'] as $product) {
            // The grid keys its per-product unit pool off the id.
            $this->assertArrayHasKey('id', $product);
            $this->assertArrayHasKey('name', $product);
            $this->assertArrayHasKey('default_unit', $product);
            $this->assertArrayHasKey('default_location', $product);
            $this->assertIsString($product['id']);
            $this->assertNotSame('', $product['id']);
        }
        $this->assertIsArray($data['units']);
        $this->assertIsArray($data['locations']);
        $this->assertIsArray($data['units_by_product']);
        // JSON object keys decode as ints when numeric — normalise both
        // sides to the product-id strings the contract uses.
        $ids = array_map(static fn(array $p): string => (string)$p['id'], $data['products']);
        foreach (array_keys($data['units_by_product']) as $productId) {
            $this->assertContains((string)$productId, $ids, 'units_by_product must be keyed by product ids');
        }
    }

    public function test_preview_of_unknown_product_fails_validation(): void {
        $this->configureUser();
        $controller = $this->grocyController();
        $rowId = 'uuid-invalid-1';
        $rows = [[
            'id' => $rowId,
            'product' => 'No Such Product XYZ-42',
            'quantity' => '1',
            'unit' => 'g',
            'location' => 'Fridge',
            'note' => '',
        ]];
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);

        gi_swap_request($controller, gi_make_request());
        $data = $controller->preview()->getData();
        $this->assertSame('validation_failed', $data['status']);
        $this->assertCount(1, $data['errors']);
        $this->assertSame($rowId, $data['errors'][0]['row']);
        $this->assertStringContainsString("product 'No Such Product XYZ-42' not found in Grocy", $data['errors'][0]['error']);
        $this->assertSame([], $data['requests'], 'nothing may be sent on validation failure');
    }

    public function test_preview_of_empty_queue_is_ready(): void {
        $this->configureUser();
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request());
        $data = $controller->preview()->getData();
        $this->assertSame('ok', $data['status']);
        $this->assertSame(['rows' => 0, 'skipped_empty' => 0], $data['queue']);
        $this->assertSame([], $data['items']);
        $this->assertSame([], $data['requests']);
        $this->assertStringContainsString('Ready: 0 row(s) would be imported', $data['message']);
    }

    public function test_preview_of_valid_row_builds_the_import_plan(): void {
        $this->configureUser();
        $controller = $this->grocyController();
        $reference = $this->reference();
        $this->assertSame('ok', $reference['status']);

        // A product that has at least one convertible unit, plus a real
        // location — guarantees a row the pipeline will accept.
        $chosen = null;
        foreach ($reference['products'] as $product) {
            if (!empty($reference['units_by_product'][$product['id']])) {
                $chosen = $product;
                break;
            }
        }
        $this->assertNotSame(null, $chosen, 'the seeded stack has a product with convertible units');
        $this->assertNotEmpty($reference['locations']);

        $rowId = 'uuid-valid-1';
        $rows = [[
            'id' => $rowId,
            'product' => $chosen['name'],
            'quantity' => '1',
            'unit' => $reference['units_by_product'][$chosen['id']][0],
            'location' => $reference['locations'][0],
            'note' => 'plan check',
        ]];

        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);

        gi_swap_request($controller, gi_make_request());
        $data = $controller->preview()->getData();
        $this->assertSame('ok', $data['status']);
        $this->assertSame([], $data['errors']);
        $this->assertCount(1, $data['items']);
        $item = $data['items'][0];
        $this->assertSame($rowId, $item['row_id']);
        $this->assertSame($chosen['name'], $item['product_name']);
        $this->assertSame('1', $item['quantity']);
        $this->assertNotSame('', $item['amount']);
        $this->assertCount(1, $data['requests']);
        $request = $data['requests'][0];
        $this->assertSame('POST', $request['method']);
        $this->assertStringContainsString('/api/stock/products/', $request['url']);
        // The Grocy API key is masked in the plan.
        $this->assertNotSame(gi_grocy_api_key(), $request['headers']['GROCY-API-KEY']);
        $this->assertStringContainsString('Ready: 1 row(s) would be imported', $data['message']);
        $this->assertSame(false, $data['import_in_progress']);
    }
}
