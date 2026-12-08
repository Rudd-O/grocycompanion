<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

use OCA\GrocyCompanion\Exception\RowException;
use OCA\GrocyCompanion\Exception\SetupException;

/**
 * Orchestrates the full import run, ported 1:1 from main() in
 * import-grocy.py (with the rows now coming from the app's own queue
 * instead of a Nextcloud Tables table):
 *
 *   1. fetch the queue rows (per-user JSON blob) and the Grocy
 *      reference data,
 *   2. validate EVERY row up front (strict: all or nothing),
 *   3. build the list of POST /api/stock/products/{id}/add requests,
 *      with the (product, location, note) combination unique per run,
 *   4. execute them (or just report them, in the preview), stopping at the
 *      first failure and listing the rows already imported,
 *   5. optionally delete the imported rows from the queue.
 *
 * Status contract (replaces the CLI's exit codes 0 / 1 / 2):
 *   ok                 — plan is valid, or the run finished (dry or live)
 *   validation_failed  — nothing imported; per-row errors in "errors"
 *   setup_error        — configuration / connection / authentication problem
 *   import_failed      — a POST failed part-way; "imported_row_ids" lists
 *                        the rows already written before the failure
 *   delete_failed      — import succeeded, a row deletion failed
 */
// Not `final` on purpose: the standalone tests expose the private plan()
// through a small subclass (see tests/PipelineTest.php).
class Importer {
    /** @var array{grocy_base_url: string, grocy_api_key: string} */
    private array $config;

    /**
     * @param array{grocy_base_url?: string, grocy_api_key?: string} $config
     * @throws SetupException when the configuration is incomplete
     */
    public function __construct(array $config) {
        $missing = [];
        if (trim((string)($config['grocy_base_url'] ?? '')) === '') {
            $missing[] = 'Grocy base URL';
        }
        if (trim((string)($config['grocy_api_key'] ?? '')) === '') {
            $missing[] = 'Grocy API key';
        }
        if ($missing !== []) {
            throw new SetupException(
                'Incomplete configuration: ' . implode(', ', $missing)
                . '. Please configure the app first (app page or Personal settings → Grocy companion).'
            );
        }
        $this->config = [
            'grocy_base_url' => rtrim(trim((string)$config['grocy_base_url']), '/'),
            'grocy_api_key' => trim((string)$config['grocy_api_key']),
        ];
    }

    /**
     * Read-only preview: fetch everything, validate, and report the requests
     * that would be sent (nothing is written).
     *
     * @param list<array{id: string, cells: array<string, mixed>}> $rows the queue, fill-down applied
     * @return array<string, mixed> result document
     */
    public function preview(array $rows, GrocyClient $grocy, bool $deleteImported): array {
        [$reference, $warnings] = $this->fetch($grocy);
        $result = $this->plan($rows, $reference, $deleteImported);
        $result['warnings'] = $warnings;

        if ($result['status'] !== 'ok') {
            return $result;
        }
        $n = count($result['items']);
        $suffix = $deleteImported ? ' and the rows would be removed from the queue' : '';
        $result['message'] = sprintf('Ready: %d row(s) would be imported into Grocy%s. No changes were made.', $n, $suffix);
        return $result;
    }

    /**
     * Live run: fetch, validate, import (stopping at the first failure),
     * optionally delete the imported rows from the queue.
     *
     * @param list<array{id: string, cells: array<string, mixed>}> $rows the queue, fill-down applied
     * @param callable $deleteRow fn(string $rowId): void (throws on failure);
     *                            only used when $deleteImported is true
     * @return array<string, mixed> result document
     */
    public function run(
        array $rows,
        GrocyClient $grocy,
        bool $deleteImported,
        ?ImportProgress $progress = null,
        ?callable $deleteRow = null,
    ): array {
        [$reference, $warnings] = $this->fetch($grocy);
        $result = $this->plan($rows, $reference, $deleteImported);
        $result['warnings'] = $warnings;

        if ($result['status'] !== 'ok' || $result['items'] === []) {
            if ($result['status'] === 'ok') {
                $result['message'] = 'Nothing to import.';
            }
            return $result;
        }

        return $this->executeItems(
            $result,
            static fn (string $productId, string $bodyJson): array => $grocy->addStock($productId, $bodyJson),
            $deleteRow
                ?? static function (string $rowId): void {
                },
            $deleteImported,
            $progress,
        );
    }

    /**
     * Execute the validated plan: POST the stock entries one by one,
     * stopping at the first failure (listing the rows already imported),
     * then optionally delete the imported rows from the queue.
     *
     * The transport is injected as callables so the loop is unit-testable
     * outside a Nextcloud server. If a progress reporter is given, it is
     * told about every per-row state change (see ImportProgress) — the
     * loop's behaviour itself is unchanged.
     *
     * @param array<string, mixed> $result the plan result (mutated)
     * @param callable $post fn(string $productId, string $bodyJson): array{status: int, body: string}
     * @param callable $delete fn(string $rowId): void (throws on failure)
     */
    public function executeItems(
        array $result,
        callable $post,
        callable $delete,
        bool $deleteImported,
        ?ImportProgress $progress = null,
    ): array {
        $importedRowIds = [];
        $importedRowNumbers = [];
        $progress?->started(array_values($result['itemDetails']));
        foreach ($result['itemDetails'] as $item) {
            $rowId = (string)$item['row_id'];
            $rowNumber = (int)$item['row_number'];
            $progress?->item($rowId, 'importing');
            try {
                $response = $post((string)$item['product_id'], $item['body_json']);
            } catch (\RuntimeException $e) {
                $progress?->item($rowId, 'import_failed', $e->getMessage());
                return $this->failImport(
                    $result,
                    $importedRowIds,
                    $importedRowNumbers,
                    sprintf(
                        'request failed while importing row %d (%s): %s',
                        $rowNumber,
                        $item['product_name'],
                        $e->getMessage(),
                    ),
                );
            }

            $status = $response['status'];
            $respBody = $response['body'];
            $parsed = $respBody !== '' ? (json_decode($respBody, true) ?: []) : [];
            $rejected = $status !== 200
                || (is_array($parsed) && array_key_exists('error_message', $parsed));
            if ($rejected) {
                $detail = is_array($parsed) && isset($parsed['error_message'])
                    ? (string)$parsed['error_message']
                    : mb_substr($respBody, 0, 200);
                $progress?->item($rowId, 'import_failed', sprintf('HTTP %d — %s', $status, $detail));
                return $this->failImport(
                    $result,
                    $importedRowIds,
                    $importedRowNumbers,
                    sprintf(
                        'Grocy rejected row %d (%s): HTTP %d — %s',
                        $rowNumber,
                        $item['product_name'],
                        $status,
                        $detail,
                    ),
                );
            }

            $importedRowIds[] = $rowId;
            $importedRowNumbers[] = $rowNumber;
            $progress?->item($rowId, 'imported');
            $result['log'][] = sprintf(
                "imported row %d: %s (%s into '%s')",
                $rowNumber,
                $item['product_name'],
                $item['amount'],
                $item['location_name'],
            );
        }
        $result['imported_row_ids'] = $importedRowIds;
        $result['imported_row_numbers'] = $importedRowNumbers;

        // Optionally delete the imported rows from the queue (only after a
        // fully successful import — like the CLI).
        if ($deleteImported && $importedRowIds !== []) {
            $result['log'][] = sprintf('Removing %d imported row(s) from the queue:', count($importedRowIds));
            $rowNumbers = [];
            foreach ($result['itemDetails'] as $item) {
                $rowNumbers[(string)$item['row_id']] = (int)$item['row_number'];
            }
            foreach ($importedRowIds as $rowId) {
                $progress?->item($rowId, 'deleting');
                try {
                    $delete($rowId);
                } catch (\Throwable $e) {
                    $progress?->item($rowId, 'delete_failed', $e->getMessage());
                    return $this->failDelete($result, $rowNumbers[$rowId], $e->getMessage());
                }
                $progress?->item($rowId, 'deleted');
                $result['log'][] = 'removed row ' . $rowNumbers[$rowId];
            }
        }

        $suffix = $deleteImported ? ' and removed them from the queue' : '';
        $result['message'] = sprintf('Done: imported %d row(s) into Grocy%s.', count($importedRowIds), $suffix);
        return $result;
    }

    /**
     * Fetch the Grocy reference data (products, locations, quantity units,
     * resolved conversions, amount decimals).
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     * @throws SetupException
     */
    private function fetch(GrocyClient $grocy): array {
        $warnings = [];

        $products = $grocy->get('objects/products', 'Grocy');
        if (!is_array($products)) {
            throw new SetupException('Grocy: /objects/products did not return a list');
        }
        $locations = $grocy->get('objects/locations', 'Grocy');
        if (!is_array($locations)) {
            throw new SetupException('Grocy: /objects/locations did not return a list');
        }
        $quantityUnits = $grocy->get('objects/quantity_units', 'Grocy');
        if (!is_array($quantityUnits)) {
            throw new SetupException('Grocy: /objects/quantity_units did not return a list');
        }
        try {
            $conversions = $grocy->get('objects/quantity_unit_conversions_resolved', 'Grocy');
        } catch (SetupException $e) {
            if (str_contains($e->getMessage(), 'HTTP 404') || str_contains($e->getMessage(), 'HTTP 400')) {
                throw new SetupException(
                    $e->getMessage()
                    . ' — the entity ' . "'quantity_unit_conversions_resolved'" . ' requires '
                    . 'Grocy >= 4.0; please update Grocy'
                );
            }
            throw $e;
        }
        if (!is_array($conversions)) {
            throw new SetupException('Grocy: /objects/quantity_unit_conversions_resolved did not return a list');
        }

        // The user's configured number of decimal places for stock amounts.
        // GET /api/user/settings/{key} returns {"value": N}. When the setting
        // is absent Grocy answers with its built-in default, so a plain parse
        // is fine; fall back to the stock default only if the endpoint is
        // unreachable.
        try {
            $setting = $grocy->get('user/settings/stock_decimal_places_amounts', 'Grocy');
            $rawValue = is_array($setting) ? ($setting['value'] ?? RowPipeline::DEFAULT_AMOUNT_DECIMALS) : RowPipeline::DEFAULT_AMOUNT_DECIMALS;
            $amountDecimals = (int)Decimal::toDecimalString($rawValue);
        } catch (SetupException $e) {
            if (str_contains($e->getMessage(), 'HTTP 404') || str_contains($e->getMessage(), 'HTTP 400')) {
                $warnings[] = sprintf(
                    'could not read stock_decimal_places_amounts (%s); using Grocy default of %d',
                    $e->getMessage(),
                    RowPipeline::DEFAULT_AMOUNT_DECIMALS,
                );
                $amountDecimals = RowPipeline::DEFAULT_AMOUNT_DECIMALS;
            } else {
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            throw new SetupException(sprintf('Grocy: stock_decimal_places_amounts is not a number: %s', $e->getMessage()));
        }

        $reference = [
            'products' => $products,
            'locations' => $locations,
            'quantity_units' => $quantityUnits,
            'conversions' => $conversions,
            'amount_decimals' => $amountDecimals,
        ];
        return [$reference, $warnings];
    }

    /**
     * Strict validation of every row + request plan.
     *
     * @param list<array{id: string, cells: array<string, mixed>}> $rows
     * @param array<string, mixed> $reference
     * @return array<string, mixed>
     */
    // `protected` (not `private`) so the standalone test harness can call it
    // from a subclass — PHP's private visibility is not inherited.
    protected function plan(array $rows, array $reference, bool $deleteImported): array {
        $productIndex = RowPipeline::buildProductIndex($reference['products']);
        $conversionIndex = RowPipeline::buildConversionIndex($reference['conversions']);
        $unitNameIndex = RowPipeline::buildUnitNameIndex($reference['quantity_units']);
        $locations = $reference['locations'];
        $amountDecimals = (int)$reference['amount_decimals'];

        $items = [];
        $errors = [];
        $emptyCount = 0;
        $rowNumber = 0;
        foreach ($rows as $row) {
            $rowNumber++;
            if (RowPipeline::isRowEmpty($row['cells'])) {
                $emptyCount++;
                continue;
            }
            try {
                $item = RowPipeline::validateRow(
                    $row,
                    $productIndex,
                    $locations,
                    $conversionIndex,
                    $unitNameIndex,
                    $amountDecimals,
                );
                // The row's position in the queue (1-based, counting the
                // empty rows) — how the row is referred to on screen.
                $item['row_number'] = $rowNumber;
                $items[] = $item;
            } catch (RowException $e) {
                $errors[] = ['row' => $row['id'], 'row_number' => $rowNumber, 'error' => $e->getMessage()];
            }
        }

        $result = [
            'status' => 'ok',
            'message' => '',
            'queue' => [
                'rows' => count($rows),
                'skipped_empty' => $emptyCount,
            ],
            'grocy' => [
                'products' => count($productIndex),
                'locations' => count($locations),
                'quantity_units' => count($unitNameIndex),
                'amount_decimals' => $amountDecimals,
            ],
            'items' => [],
            'itemDetails' => [],
            'errors' => $errors,
            'requests' => [],
            'log' => [],
            'imported_row_ids' => [],
        ];

        if ($errors !== []) {
            $result['status'] = 'validation_failed';
            $result['message'] = sprintf(
                'VALIDATION FAILED — nothing was imported (%d row(s) with problems):',
                count($errors),
            );
            return $result;
        }

        // Disambiguate entries so the (product, location, note) combination
        // is unique among the entries of this run (NCSPEC.md §6.3) and
        // therefore (hopefully) produces a unique lot.
        $seenNotes = [];
        foreach ($items as &$item) {
            $item['note'] = RowPipeline::makeNoteUnique(
                (string)($item['product']['id'] ?? ''),
                (string)($item['location']['id'] ?? ''),
                $item['note'],
                $seenNotes,
            );
        }
        unset($item);

        $compact = [];
        foreach ($items as $item) {
            $productId = (string)($item['product']['id'] ?? '?');
            $url = $this->config['grocy_base_url'] . '/api/stock/products/' . $productId . '/add';
            $body = RowPipeline::stockBodyJson($item);
            $stockQuId = $item['product']['qu_id_stock'] ?? null;
            $stockUnit = $stockQuId !== null
                ? ($unitNameIndex[(string)$stockQuId] ?? '#' . (string)$stockQuId)
                : '?';
            $compact[] = [
                'row_id' => $item['row_id'],
                'row_number' => $item['row_number'],
                'product_id' => $item['product']['id'] ?? null,
                'product_name' => (string)($item['product']['name'] ?? '?'),
                'quantity' => (string)$item['quantity_display'],
                'unit' => (string)$item['unit'],
                'matched_unit' => (string)$item['matched_unit'],
                'stock_unit' => (string)$stockUnit,
                'amount' => (string)$item['amount'],
                'location_id' => $item['location']['id'] ?? null,
                'location_name' => (string)($item['location']['name'] ?? '?'),
                'note' => (string)$item['note'],
                'plan_line' => RowPipeline::planLine($item),
                'body_json' => $body,
            ];
            $result['requests'][] = [
                'method' => 'POST',
                'url' => $url,
                'headers' => [
                    'GROCY-API-KEY' => RowPipeline::mask($this->config['grocy_api_key']),
                    'Content-Type' => 'application/json',
                ],
                'body' => $body,
            ];
        }
        $result['items'] = $compact;
        // Full details used by the execution loop (product/location/amount/body)
        $result['itemDetails'] = $compact;

        if ($deleteImported) {
            foreach ($compact as $item) {
                $result['requests'][] = [
                    'method' => 'DELETE',
                    'url' => null,
                    'target' => sprintf('queue row %d', $item['row_number']),
                    'headers' => [],
                    'body' => null,
                    'note' => 'The row is removed from the import queue (stored per user on this server).',
                ];
            }
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     * @param list<string> $importedRowIds
     * @param list<int> $importedRowNumbers
     */
    private function failImport(array $result, array $importedRowIds, array $importedRowNumbers, string $message): array {
        $result['status'] = 'import_failed';
        $result['message'] = 'ERROR: ' . $message;
        $result['imported_row_ids'] = $importedRowIds;
        $result['imported_row_numbers'] = $importedRowNumbers;
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function failDelete(array $result, int $rowNumber, string $reason): array {
        $result['status'] = 'delete_failed';
        $result['message'] = sprintf(
            'ERROR: could not remove row %d: %s — the row is still in the queue; '
            . 're-running the import would import it again.',
            $rowNumber,
            $reason,
        );
        return $result;
    }
}
