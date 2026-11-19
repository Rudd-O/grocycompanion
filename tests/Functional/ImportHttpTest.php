<?php

declare(strict_types=1);

/**
 * The full import path over real HTTP, verified on the Grocy side:
 * a valid row is planned (masked key, exact request), imported into the
 * real Grocy (new stock_log entry matching the plan), and the queue /
 * state / progress endpoints reflect the run. Validation failures write
 * nothing. Skips itself when the Grocy stack is absent.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

final class ImportHttpTest extends FunctionalTestCase {
    protected function setUp(): void {
        parent::setUp();
        $this->requireGrocy();
        $this->saveConfig(GI_FUNCTIONAL_GROCY_APP_URL, GI_FUNCTIONAL_GROCY_KEY);
    }

    /**
     * The live reference payload, asserted light here (its shape is
     * pinned deeply by the integration suite).
     *
     * @return array<string, mixed>
     */
    public function test_reference_carries_the_typeahead_payload(): void {
        $data = $this->reference();
        $this->assertNotEmpty($data['products']);
        foreach ($data['products'] as $product) {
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
    }

    public function test_preview_of_valid_row_builds_the_plan(): void {
        [$row] = $this->validRow($this->reference());
        $this->setQueue([$row]);

        $data = $this->http('GET', $this->appPath('/preview'))['json'];
        $this->assertSame('ok', $data['status']);
        $this->assertSame(1, $data['queue']['rows']);
        $this->assertSame(0, $data['queue']['skipped_empty']);
        $this->assertCount(1, $data['items']);
        $item = $data['items'][0];
        $this->assertSame($row['id'], $item['row_id']);
        $this->assertSame($row['product'], $item['product_name']);
        $this->assertSame($row['quantity'], $item['quantity']);
        $this->assertNotSame('', $item['amount']);
        $this->assertSame([], $data['errors']);
        $this->assertStringContainsString('Ready: 1 row(s) would be imported', $data['message']);

        $this->assertCount(1, $data['requests']);
        $request = $data['requests'][0];
        $this->assertSame('POST', $request['method']);
        $this->assertStringContainsString('/api/stock/products/', $request['url']);
        // The Grocy API key is masked in the plan — never raw.
        $this->assertNotSame(GI_FUNCTIONAL_GROCY_KEY, $request['headers']['GROCY-API-KEY']);
        $this->assertStringContainsString('masked', $request['headers']['GROCY-API-KEY']);
    }

    public function test_import_end_to_end_writes_to_grocy(): void {
        [$row, $productId] = $this->validRow($this->reference());
        $this->setQueue([$row]);

        $preview = $this->http('GET', $this->appPath('/preview'))['json'];
        $this->assertSame('ok', $preview['status']);
        $expectedNote = $preview['items'][0]['note'];

        $before = $this->stockLog();
        $resp = $this->http('POST', $this->appPath('/import'));
        $this->assertSame(200, $resp['status']);
        $data = $resp['json'];
        $this->assertSame('ok', $data['status']);
        $this->assertSame([$row['id']], $data['imported_row_ids']);
        $this->assertStringContainsString('Done: imported 1 row(s) into Grocy', $data['message']);

        // Grocy side: exactly one new stock entry, matching the plan.
        $after = $this->stockLog();
        $beforeIds = array_map(static fn(array $b): int|string => $b['id'], $before);
        $new = array_filter($after, static fn(array $e): bool => !in_array($e['id'], $beforeIds, true));
        $this->assertCount(1, $new, 'exactly one stock entry must have been created');
        $entry = array_values($new)[0];
        $this->assertSame((int)$productId, (int)$entry['product_id']);
        $this->assertSame('purchase', $entry['transaction_type']);
        $this->assertSame($expectedNote, $entry['note']);
        $this->assertGreaterThan(0, (float)$entry['amount']);

        // Without delete_imported the queue keeps its rows.
        $this->assertSame([$row], $this->getQueue());

        // state: the import has finished and a timestamp is set.
        $state = $this->http('GET', $this->appPath('/state'))['json'];
        $this->assertFalse($state['import_in_progress']);
        $this->assertIsInt($state['last_import_at']);

        // progress: the finished document for this run.
        $progress = $this->http('GET', $this->appPath('/progress'))['json']['progress'];
        $this->assertSame('ok', $progress['status']);
        $this->assertSame(1, $progress['total']);
        $this->assertSame($row['id'], $progress['items'][0]['row_id']);
        $this->assertSame('imported', $progress['items'][0]['state']);

        $this->setQueue([]);
    }

    public function test_import_with_delete_imported_clears_the_queue(): void {
        [$row] = $this->validRow($this->reference());
        $this->setQueue([$row]);

        $resp = $this->http('POST', $this->appPath('/import'), ['delete_imported' => '1']);
        $data = $resp['json'];
        $this->assertSame('ok', $data['status']);
        $this->assertSame([$row['id']], $data['imported_row_ids']);
        $this->assertStringContainsString('removed them from the queue', $data['message']);

        $this->assertSame([], $this->getQueue(), 'imported rows are removed from the queue after success');

        $progress = $this->http('GET', $this->appPath('/progress'))['json']['progress'];
        $this->assertSame('deleted', $progress['items'][0]['state']);
    }

    public function test_validation_failure_writes_nothing_to_grocy(): void {
        $before = $this->stockLog();
        $rowId = 'uuid-func-bad-' . bin2hex(random_bytes(4));
        $row = [
            'id' => $rowId,
            'product' => 'No Such Product XYZ-42',
            'quantity' => '1',
            'unit' => 'g',
            'location' => 'Fridge',
            'note' => '',
        ];
        $this->setQueue([$row]);

        $preview = $this->http('GET', $this->appPath('/preview'))['json'];
        $this->assertSame('validation_failed', $preview['status']);
        $this->assertCount(1, $preview['errors']);
        $this->assertSame($rowId, $preview['errors'][0]['row']);
        $this->assertStringContainsString("product 'No Such Product XYZ-42' not found in Grocy", $preview['errors'][0]['error']);
        $this->assertSame([], $preview['requests'], 'nothing may be sent on validation failure');

        $resp = $this->http('POST', $this->appPath('/import'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('validation_failed', $resp['json']['status']);

        $this->assertSame($before, $this->stockLog(), 'nothing may reach Grocy on validation failure');
        $this->assertSame([$row], $this->getQueue(), 'failed rows stay in the queue');

        $this->setQueue([]);
    }

    public function test_import_without_config_is_setup_error(): void {
        // Blank the base URL (the key survives — an empty URL is an
        // incomplete configuration by the app's own contract).
        $this->saveConfig('', '');

        $resp = $this->http('GET', $this->appPath('/preview'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('setup_error', $resp['json']['status']);
        // The preview/import path surfaces the Importer's SetupException
        // (reference() has its own wording).
        $this->assertSame(
            'Incomplete configuration: Grocy base URL. Please configure the app first (app page or Personal settings → Grocy companion).',
            $resp['json']['message'],
        );

        $this->saveConfig();
    }

    /**
     * A row the pipeline will accept, chosen off the live reference
     * payload: a product with at least one convertible unit, the first
     * location, a fresh client-generated id.
     *
     * @return array{0: array<string, string>, 1: string} [row, productId]
     */
    private function validRow(array $reference): array {
        $chosen = null;
        foreach ($reference['products'] as $product) {
            if (!empty($reference['units_by_product'][(string)$product['id']])) {
                $chosen = $product;
                break;
            }
        }
        $this->assertNotSame(null, $chosen, 'the seeded stack has a product with convertible units');
        $this->assertNotEmpty($reference['locations']);
        $units = $reference['units_by_product'][(string)$chosen['id']];
        $row = [
            'id' => 'uuid-func-' . bin2hex(random_bytes(8)),
            'product' => $chosen['name'],
            'quantity' => '2',
            'unit' => $units[0],
            'location' => $reference['locations'][0],
            'note' => 'e2e note',
        ];
        return [$row, (string)$chosen['id']];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stockLog(): array {
        [$status, $body] = $this->grocy('GET', 'objects/stock_log');
        $this->assertSame(200, $status, 'Grocy stock_log must be readable with the seeded key');
        return $body;
    }
}
