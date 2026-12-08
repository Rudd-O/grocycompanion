<?php

declare(strict_types=1);

/**
 * Tests for the full validation pipeline (port of the CLI's pipeline,
 * with the CLI's example numbers): fill-down, strict validation, unit and
 * location resolution, exact decimal arithmetic (460 g -> 460.0,
 * 2.94 x 350 -> exactly 1029.00), (product, location, note) uniqueness,
 * and the request plan.
 *
 * The rows are in the queue's shape: {id: string, cells: {column title:
 * value}} — the grid stores them as such (QueueService), so no table
 * column mapping is involved any more.
 *
 * The shared fixture (pipeline_fixture()) lives in tests/fixtures.php.
 */

use OCA\GrocyCompanion\Exception\RowException;
use OCA\GrocyCompanion\Exception\SetupException;
use OCA\GrocyCompanion\Service\RowPipeline;

function test_pipeline(): void {
    echo "RowPipeline — fill-down\n";

    $fx = pipeline_fixture();
    $rows = RowPipeline::fillDown($fx['rows']);

    t_eq(6, count($rows), 'row count preserved');
    t_eq('Mantequilla', $rows[0]['cells'][RowPipeline::COL_PRODUCT], 'row 10 product');
    t_eq('compra 1', $rows[0]['cells'][RowPipeline::COL_NOTE], 'row 10 note');

    // fill-down: row 11 inherits product/unit/location, note stays empty
    t_eq('Mantequilla', $rows[1]['cells'][RowPipeline::COL_PRODUCT], 'fill-down product');
    t_eq('gramos', $rows[1]['cells'][RowPipeline::COL_UNIT], 'fill-down unit');
    t_eq('frigo principal', $rows[1]['cells'][RowPipeline::COL_LOCATION], 'fill-down location');
    t_assert(!array_key_exists(RowPipeline::COL_NOTE, $rows[1]['cells']), 'note is NOT filled down');

    // completely empty row stays empty
    t_assert(RowPipeline::isRowEmpty($rows[2]['cells']), 'empty row untouched');

    // a value never fills *up* into an earlier row
    $rowsUp = RowPipeline::fillDown([
        ['id' => 'a', 'cells' => []],
        ['id' => 'b', 'cells' => [RowPipeline::COL_PRODUCT => 'Harina']],
    ]);
    t_assert(RowPipeline::isRowEmpty($rowsUp[0]['cells']), 'first row not filled from below');

    $ref = $fx['reference'];
    $productIndex = RowPipeline::buildProductIndex($ref['products']);
    $conversionIndex = RowPipeline::buildConversionIndex($ref['conversions']);
    $unitNameIndex = RowPipeline::buildUnitNameIndex($ref['quantity_units']);

    echo "RowPipeline — indexes\n";
    t_assert(isset($productIndex['Mantequilla']), 'active product indexed');
    t_assert(!isset($productIndex['Producto inactivo']), 'inactive product excluded');
    t_eq('gramo', $unitNameIndex['2'], 'unit name index entry');
    t_eq(2, count($conversionIndex['1']), 'conversion index per product');

    echo "RowPipeline — validation\n";

    // row 10: 460 g -> 460.0000 (4 decimal places), note = the row's note
    $item = RowPipeline::validateRow($rows[0], $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4);
    t_eq('460.0000', $item['amount'], '460 g quantized to 4 dp');
    t_eq('compra 1', $item['note'], 'note = the row\'s note value');
    t_eq('1', (string)$item['location']['id'], 'location matched by substring');
    t_eq('Frigo principal', $item['location']['name'], 'location name');
    t_eq('0', (string)$item['stock_label_type'], 'stock label type from product default');
    t_eq('gramo', $item['matched_unit'], 'matched unit name');

    // row 11 (filled down): 2 g -> 2.0000, no note of its own -> the note
    // falls back to "<qty> <unit>"
    $item11 = RowPipeline::validateRow($rows[1], $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4);
    t_eq('2.0000', $item11['amount'], 'filled-down row validates');
    t_eq('2 gramos', $item11['note'], 'note = "<qty> <unit>" when the row has no note');

    // row 13: Harina 2.94 bolsas (2.94 x 0.35 kg = exactly 1.029 kg); with a
    // 2-dp setting the exact value rounds half-up to 1.03 (no float artefact)
    $ref2 = $ref;
    $ref2['amount_decimals'] = 2;
    $item13 = RowPipeline::validateRow($rows[3], $productIndex, $ref2['locations'], $conversionIndex, $unitNameIndex, 2);
    t_eq('1.03', $item13['amount'], '2.94 bolsas -> exactly 1.029 kg; 2 dp -> 1.03');
    t_eq('Bodega', (string)$item13['location']['name'], 'bodega matched case-insensitively');
    t_eq('1', (string)$item13['stock_label_type'], 'stock label type 1 from product');

    // row 13 with 4 dp
    $item13b = RowPipeline::validateRow($rows[3], $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4);
    t_eq('1.0290', $item13b['amount'], '2.94 x 0.35 -> exactly 1.0290 (4 dp, no float artefact)');

    // row 14: decimal comma "460,00", plural unit "gramos" -> 460.0000; note keeps the raw cell
    $item14 = RowPipeline::validateRow($rows[4], $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4);
    t_eq('460.0000', $item14['amount'], 'decimal comma quantity parsed');
    t_eq('gramo', $item14['matched_unit'], 'plural unit matched (gramos -> gramo)');
    t_eq('460,00 gramos', $item14['note'], 'note keeps the quantity as entered');

    // lenient trailing-s match: Azúcar, unit "piezas"
    $rowPiezas = ['id' => '30', 'cells' => [
        RowPipeline::COL_PRODUCT => 'Azúcar',
        RowPipeline::COL_QUANTITY => '3',
        RowPipeline::COL_UNIT => 'piezas',
        RowPipeline::COL_LOCATION => 'bodega',
    ]];
    $itemPiezas = RowPipeline::validateRow($rowPiezas, $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4);
    t_eq('pieza', $itemPiezas['matched_unit'], 'trailing-s lenient match (piezas -> pieza)');
    t_eq('3.0000', $itemPiezas['amount'], 'piezas amount');

    echo "RowPipeline — error cases (exact CLI wording)\n";

    $mk = static fn (array $cells): array => ['id' => '99', 'cells' => $cells];
    $base = fn (string $unit = 'gramos', string $loc = 'frigo principal', ?string $note = null): array => [
        RowPipeline::COL_PRODUCT => 'Mantequilla',
        RowPipeline::COL_QUANTITY => '5',
        RowPipeline::COL_UNIT => $unit,
        RowPipeline::COL_LOCATION => $loc,
        RowPipeline::COL_NOTE => $note,
    ];

    t_throws(fn () => RowPipeline::validateRow(['id' => '1', 'cells' => []], $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'product name is empty', 'empty product name');

    $badQty = $base();
    $badQty[RowPipeline::COL_QUANTITY] = 'abc';
    t_throws(fn () => RowPipeline::validateRow($mk($badQty), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, "quantity 'abc' is not a number", 'non-numeric quantity');

    $nullQty = $base();
    $nullQty[RowPipeline::COL_QUANTITY] = null;
    t_throws(fn () => RowPipeline::validateRow($mk($nullQty), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, "quantity 'None' is not a number", 'null quantity renders as None');

    $zeroQty = $base();
    $zeroQty[RowPipeline::COL_QUANTITY] = '0';
    t_throws(fn () => RowPipeline::validateRow($mk($zeroQty), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'quantity must be > 0 (got 0)', 'zero quantity');

    $noUnit = $base();
    $noUnit[RowPipeline::COL_UNIT] = '';
    t_throws(fn () => RowPipeline::validateRow($mk($noUnit), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'unit is empty', 'empty unit');

    $noLoc = $base();
    $noLoc[RowPipeline::COL_LOCATION] = '';
    t_throws(fn () => RowPipeline::validateRow($mk($noLoc), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'location is empty', 'empty location');

    $unknown = $base();
    $unknown[RowPipeline::COL_PRODUCT] = 'No existe';
    t_throws(fn () => RowPipeline::validateRow($mk($unknown), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, "product 'No existe' not found in Grocy", 'unknown product');

    $inactive = $base();
    $inactive[RowPipeline::COL_PRODUCT] = 'Producto inactivo';
    t_throws(fn () => RowPipeline::validateRow($mk($inactive), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, "product 'Producto inactivo' not found in Grocy", 'inactive product treated as not found');

    $sub = $base();
    $sub[RowPipeline::COL_PRODUCT] = 'Subproducto';
    t_throws(fn () => RowPipeline::validateRow($mk($sub), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'has no own stock (it is a sub-product)', 'sub-product rejected');

    $badUnit = $base('litro');
    t_throws(fn () => RowPipeline::validateRow($mk($badUnit), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, "unit 'litro' cannot be converted to the product's stock unit 'gramo'", 'unconvertible unit');

    $ambigUnit = $base('caja');
    $ambigUnit[RowPipeline::COL_PRODUCT] = 'Producto ambiguo';
    t_throws(fn () => RowPipeline::validateRow($mk($ambigUnit), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'unit \'caja\' is ambiguous', 'conflicting factors -> ambiguous unit');

    $noLocMatch = $base('gramos', 'neveria');
    t_throws(fn () => RowPipeline::validateRow($mk($noLocMatch), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, "location 'neveria' does not match any existing location", 'location not found');

    t_throws(fn () => RowPipeline::validateRow($mk($base('gramos', 'frigo')), $productIndex, $ref['locations'], $conversionIndex, $unitNameIndex, 4),
        RowException::class, 'location \'frigo\' matches 2 locations', 'ambiguous location');

    echo "RowPipeline — note uniqueness ((product, location, note) per run)\n";

    $seen = [];
    t_eq('460 g', RowPipeline::makeNoteUnique('1', '1', '460 g', $seen), 'first note kept');
    t_eq('460 g (2)', RowPipeline::makeNoteUnique('1', '1', '460 g', $seen), 'duplicate gets " (2)"');
    t_eq('460 g (3)', RowPipeline::makeNoteUnique('1', '1', '460 g', $seen), 'third gets " (3)"');
    t_eq('461 g', RowPipeline::makeNoteUnique('1', '1', '461 g', $seen), 'other notes unaffected');
    t_eq('460 g', RowPipeline::makeNoteUnique('2', '1', '460 g', $seen), 'another product: same note is fine');
    t_eq('460 g', RowPipeline::makeNoteUnique('1', '2', '460 g', $seen), 'another location: same note is fine');

    echo "RowPipeline — request plan pieces\n";

    $body = RowPipeline::stockBodyJson($item);
    t_eq(
        '{"amount": 460.0, "transaction_type": "purchase", "location_id": 1, "stock_label_type": 0, "note": "compra 1"}',
        $body,
        'stock body JSON with exact decimal literal',
    );
    $decoded = json_decode($body, true);
    t_eq('purchase', $decoded['transaction_type'], 'body parses as JSON');

    // the row number (position in the queue) is set by the importer; a
    // standalone row gets it from the test
    $item['row_number'] = 1;
    $line = RowPipeline::planLine($item);
    t_eq(
        "row 1: Mantequilla -> amount 460.0000 (stock unit of product #1), location #1 'Frigo principal', note \"compra 1\"",
        $line,
        'plan line mirrors the CLI output',
    );

    t_eq('abcd…(masked)', RowPipeline::mask('abcd1234'), 'mask long secret');
    t_eq('****', RowPipeline::mask('abc'), 'mask short secret');

    echo "Importer — plan / validation_failed / requests\n";

    // The private plan() needs a full config but no live clients, so a small
    // subclass exposes it to the tests.
    $importer = new class([
        'grocy_base_url' => 'https://grocy.example.org/',
        'grocy_api_key' => 'abcd1234',
    ]) extends \OCA\GrocyCompanion\Service\Importer {
        public function planPublic(array $rows, array $reference, bool $deleteImported): array {
            return $this->plan($rows, $reference, $deleteImported);
        }
    };

    // all fixture rows are valid -> a clean plan
    $plan = $importer->planPublic($rows, $ref, true);
    t_eq('ok', $plan['status'], 'fixture rows all validate');

    // force a bad row into an otherwise valid set
    $rowsBad = $rows;
    $rowsBad[4]['cells'][RowPipeline::COL_QUANTITY] = 'not-a-number';
    $planBad = $importer->planPublic($rowsBad, $ref, false);
    t_eq('validation_failed', $planBad['status'], 'bad quantity -> validation_failed');
    t_eq(1, count($planBad['errors']), 'exactly one row error collected');
    t_eq('14', $planBad['errors'][0]['row'], 'error attributed to row 14 (string id)');
    t_eq(5, $planBad['errors'][0]['row_number'], 'error attributed to queue position 5');
    t_str_contains($planBad['errors'][0]['error'], "quantity 'not-a-number' is not a number");

    // all-valid plan: (product, location, note) dedup + masked request headers
    $rowsOk = $rows;
    $rowsOk[2] = ['id' => '12', 'cells' => []]; // still empty -> skipped
    $planOk = $importer->planPublic($rowsOk, $ref, true);
    t_eq('ok', $planOk['status'], 'valid plan');
    t_eq(5, count($planOk['items']), '5 rows imported (1 empty skipped)');
    t_eq(1, $planOk['queue']['skipped_empty'], 'empty row counted');
    t_eq(6, $planOk['queue']['rows'], 'queue row count reported');
    t_eq('compra 1', $planOk['items'][0]['note'], 'first note');
    t_eq('compra 1 (2)', $planOk['items'][4]['note'], 'duplicate (product, location, note) gets " (2)"');
    t_eq(10, count($planOk['requests']), '5 POST + 5 DELETE requests');
    t_eq('POST', $planOk['requests'][0]['method'], 'POST method');
    t_eq('https://grocy.example.org/api/stock/products/1/add', $planOk['requests'][0]['url'], 'POST url');
    t_eq('abcd…(masked)', $planOk['requests'][0]['headers']['GROCY-API-KEY'], 'API key masked in plan');
    t_eq('DELETE', $planOk['requests'][5]['method'], 'DELETE method after POSTs');
    t_eq('queue row 1', $planOk['requests'][5]['target'], 'DELETE targets the queue row');

    t_throws(
        static fn () => new \OCA\GrocyCompanion\Service\Importer(['grocy_base_url' => '', 'grocy_api_key' => 'k']),
        SetupException::class,
        'Incomplete configuration',
        'missing base URL -> setup error',
    );
    t_throws(
        static fn () => new \OCA\GrocyCompanion\Service\Importer(['grocy_base_url' => 'https://x', 'grocy_api_key' => '']),
        SetupException::class,
        'Incomplete configuration',
        'missing API key -> setup error',
    );

    echo "Importer — executeItems (import loop)\n";

    $postLog = [];
    $deleteLog = [];
    $postOk = function (string $productId, string $bodyJson) use (&$postLog): array {
        $postLog[] = [$productId, $bodyJson];
        return ['status' => 200, 'body' => '{"stock_id": 1}'];
    };
    $deleteOk = function (string $rowId) use (&$deleteLog): void {
        $deleteLog[] = $rowId;
    };

    // success with deletion
    $res = $importer->executeItems($planOk, $postOk, $deleteOk, true);
    t_eq('ok', $res['status'], 'execute: all ok');
    t_eq(5, count($postLog), 'execute: 5 POSTs sent');
    t_eq(['10', '11', '13', '14', '15'], $deleteLog, 'execute: rows deleted after full success (string ids)');
    t_eq(['10', '11', '13', '14', '15'], $res['imported_row_ids'], 'execute: imported ids recorded');
    t_eq([1, 2, 4, 5, 6], $res['imported_row_numbers'], 'execute: imported row numbers recorded (empty row 3 skipped)');
    t_str_contains($res['message'], 'Done: imported 5 row(s) into Grocy and removed them from the queue');
    t_eq("imported row 1: Mantequilla (460.0000 into 'Frigo principal')", $res['log'][0], 'execute: log line 1');

    // stop at first failure, list already-imported rows
    // (fresh deletion log: the previous scenario already deleted 5 rows)
    $deleteLog = [];
    $failOnSecond = function (string $productId, string $bodyJson): array {
        static $n = 0;
        $n++;
        if ($n === 2) {
            return ['status' => 422, 'body' => '{"error_message": "invalid amount"}'];
        }
        return ['status' => 200, 'body' => '{"stock_id": 1}'];
    };
    $resFail = $importer->executeItems($planOk, $failOnSecond, $deleteOk, true);
    t_eq('import_failed', $resFail['status'], 'execute: import_failed on 2nd POST');
    t_eq(['10'], $resFail['imported_row_ids'], 'execute: only first row imported');
    t_eq([1], $resFail['imported_row_numbers'], 'execute: only first row number recorded');
    t_str_contains($resFail['message'], 'Grocy rejected row 2 (Mantequilla): HTTP 422 — invalid amount');
    t_eq(0, count($deleteLog), 'execute: nothing deleted after a failed import');

    // connection failure (transport exception)
    $resConn = $importer->executeItems(
        $planOk,
        static fn (): array => throw new \RuntimeException('cURL error 6: Could not resolve host'),
        $deleteOk,
        false,
    );
    t_eq('import_failed', $resConn['status'], 'execute: transport failure -> import_failed');
    t_str_contains($resConn['message'], 'request failed while importing row 1');
    t_eq([], $resConn['imported_row_ids'], 'execute: nothing imported before transport failure');

    // deletion failure after a successful import
    $deleteFail = static function (string $rowId): void {
        throw new \RuntimeException('row not found');
    };
    $resDel = $importer->executeItems($planOk, $postOk, $deleteFail, true);
    t_eq('delete_failed', $resDel['status'], 'execute: delete_failed');
    t_eq(5, count($resDel['imported_row_ids']), 'execute: import itself completed');
    t_str_contains($resDel['message'], 'ERROR: could not remove row 1: row not found');
    t_str_contains($resDel['message'], 're-running the import would import it again');

    echo "Importer — executeItems progress reporting\n";

    // A recorder implementing the progress contract.
    $events = [];
    $progress = new class($events) implements \OCA\GrocyCompanion\Service\ImportProgress {
        public array $events;
        public function __construct(array &$out) {
            $this->events = &$out;
        }
        public function started(array $items): void {
            $this->events[] = ['started', count($items)];
        }
        public function item(string $rowId, string $state, ?string $message = null): void {
            $this->events[] = ['item', $rowId, $state, $message];
        }
    };
    $render = static function (array $events): array {
        $out = [];
        foreach ($events as $e) {
            $out[] = $e[0] === 'started' ? 'started(' . $e[1] . ')' : $e[2] . '#' . $e[1];
        }
        return $out;
    };

    // Full success with deletion: every row walks
    // pending -> importing -> imported -> deleting -> deleted, in order.
    $events = [];
    $resProg = $importer->executeItems($planOk, $postOk, $deleteOk, true, $progress);
    t_eq('ok', $resProg['status'], 'progress: run completes normally');
    t_eq(
        [
            'started(5)',
            'importing#10', 'imported#10',
            'importing#11', 'imported#11',
            'importing#13', 'imported#13',
            'importing#14', 'imported#14',
            'importing#15', 'imported#15',
            'deleting#10', 'deleted#10',
            'deleting#11', 'deleted#11',
            'deleting#13', 'deleted#13',
            'deleting#14', 'deleted#14',
            'deleting#15', 'deleted#15',
        ],
        $render($events),
        'progress: per-row event ordering (import all, then delete all)',
    );

    // Without deletion the rows stop at "imported".
    $events = [];
    $importer->executeItems($planOk, $postOk, $deleteOk, false, $progress);
    t_eq(
        [
            'started(5)',
            'importing#10', 'imported#10',
            'importing#11', 'imported#11',
            'importing#13', 'imported#13',
            'importing#14', 'imported#14',
            'importing#15', 'imported#15',
        ],
        $render($events),
        'progress: no delete events when deletion is off',
    );

    // Failure on the second POST: the run stops there, the failing row is
    // flagged import_failed with its reason, and nothing is deleted.
    $failCount = 0;
    $failOnSecondFresh = function (string $productId, string $bodyJson) use (&$failCount): array {
        $failCount++;
        if ($failCount === 2) {
            return ['status' => 422, 'body' => '{"error_message": "invalid amount"}'];
        }
        return ['status' => 200, 'body' => '{"stock_id": 1}'];
    };
    $events = [];
    $deleteLog = [];
    $resProgFail = $importer->executeItems(
        $planOk,
        $failOnSecondFresh,
        function (string $rowId) use (&$deleteLog): void { $deleteLog[] = $rowId; },
        true,
        $progress,
    );
    t_eq('import_failed', $resProgFail['status'], 'progress: run reports import_failed');
    t_eq(
        ['started(5)', 'importing#10', 'imported#10', 'importing#11', 'import_failed#11'],
        $render($events),
        'progress: stops at the failing row',
    );
    $last = end($events);
    t_eq('import_failed', $last[2], 'progress: failing row state');
    t_assert(is_string($last[3]) && str_contains($last[3], 'invalid amount'),
        'progress: failure reason recorded', 'got: ' . var_export($last[3], true));
    t_eq(0, count($deleteLog), 'progress: nothing deleted after a failed import');

    // No reporter at all (null) still works — the original behaviour.
    $resNoProgress = $importer->executeItems($planOk, $postOk, $deleteOk, false, null);
    t_eq('ok', $resNoProgress['status'], 'progress: null reporter is a no-op');
}

function t_str_contains(string $haystack, string $needle): void {
    t_assert(str_contains($haystack, $needle), 'contains ' . json_encode($needle), 'actual: ' . $haystack);
}
