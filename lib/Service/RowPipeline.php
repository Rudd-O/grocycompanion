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
 * The pure import pipeline, ported 1:1 from import-grocy.py:
 * row normalisation + fill-down, strict per-row validation, unit resolution,
 * location matching, amount quantisation and (product, location, note)
 * uniqueness.
 *
 * Every function works on plain arrays (no Nextcloud or Grocy objects), which
 * keeps the pipeline fully unit-testable outside a Nextcloud server.
 */
final class RowPipeline {
    /**
     * The queue columns, in order — the five fields of the app's import
     * queue: product, quantity, unit, location, note.
     */
    public const COL_PRODUCT = 'product';
    public const COL_QUANTITY = 'quantity';
    public const COL_UNIT = 'unit';
    public const COL_LOCATION = 'location';
    public const COL_NOTE = 'note';

    /** Grocy's built-in default for stock_decimal_places_amounts (fallback only). */
    public const DEFAULT_AMOUNT_DECIMALS = 4;

    /**
     * True when a cell value is missing or blank.
     *
     * @param mixed $value
     */
    public static function isEmptyCell(mixed $value): bool {
        if ($value === null) {
            return true;
        }
        if (is_string($value) && trim($value) === '') {
            return true;
        }
        return false;
    }

    /**
     * Fill empty cells down from the closest non-empty row above (except
     * the note column), so the queue only has to spell out values that
     * actually change (NCSPEC.md §5, fill-down).
     *
     * Completely empty rows are left untouched: they are skipped later in
     * the import run (counted, never materialized).
     *
     * @param list<array{id: int|string|null, cells: array<string, mixed>}> $rows
     * @return list<array{id: int|string|null, cells: array<string, mixed>}>
     */
    public static function fillDown(array $rows): array {
        $lastSeen = [];
        foreach ($rows as &$row) {
            $cells = $row['cells'];
            if (self::isRowEmpty($cells)) {
                continue;
            }
            foreach ([self::COL_PRODUCT, self::COL_QUANTITY, self::COL_UNIT, self::COL_LOCATION] as $title) {
                $value = $cells[$title] ?? null;
                if (self::isEmptyCell($value)) {
                    if (array_key_exists($title, $lastSeen)) {
                        $cells[$title] = $lastSeen[$title];
                    }
                } else {
                    $lastSeen[$title] = $value;
                }
            }
            $row['cells'] = $cells;
        }
        unset($row);
        return $rows;
    }

    /**
     * True when every cell of the row is missing or blank.
     *
     * @param array<string, mixed> $cells
     */
    public static function isRowEmpty(array $cells): bool {
        if ($cells === []) {
            return true;
        }
        foreach ($cells as $value) {
            if (!self::isEmptyCell($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Map product name -> product object (active products only).
     *
     * @param list<array<string, mixed>> $products
     * @return array<string, array<string, mixed>>
     */
    public static function buildProductIndex(array $products): array {
        $index = [];
        foreach ($products as $product) {
            $active = $product['active'] ?? 1;
            if ($active === 0 || $active === '0' || $active === false) {
                continue;
            }
            $name = trim((string)($product['name'] ?? ''));
            if ($name !== '') {
                $index[$name] = $product;
            }
        }
        return $index;
    }

    /**
     * Map product_id -> list of resolved conversion rows for that product.
     *
     * @param list<array<string, mixed>> $conversions
     * @return array<string, list<array<string, mixed>>>
     */
    public static function buildConversionIndex(array $conversions): array {
        $index = [];
        foreach ($conversions as $row) {
            $productId = $row['product_id'] ?? null;
            if ($productId === null) {
                continue;
            }
            $index[(string)$productId][] = $row;
        }
        return $index;
    }

    /**
     * Map quantity-unit id -> name (for helpful error messages).
     *
     * @param list<array<string, mixed>> $quantityUnits
     * @return array<string, string>
     */
    public static function buildUnitNameIndex(array $quantityUnits): array {
        $index = [];
        foreach ($quantityUnits as $qu) {
            $name = $qu['name'] ?? null;
            $index[(string)($qu['id'] ?? '')] = (is_string($name) && $name !== '') ? $name : '?';
        }
        return $index;
    }

    /**
     * Find the conversion factor from the table's unit to the product's stock
     * unit. Returns [factor, matchedUnitName].
     *
     * Exact (case-insensitive) match on the QU name or plural name first,
     * then a lenient match ignoring a trailing 's' (gram/grams, piece/pieces).
     *
     * @param array<string, mixed> $product
     * @param list<array<string, mixed>> $productConversions
     * @param array<string, string> $unitNameIndex
     * @return array{0: string, 1: string}
     * @throws RowException when the unit cannot be resolved (0 matches or ambiguous)
     */
    public static function resolveUnitFactor(
        array $product,
        string $unit,
        array $productConversions,
        array $unitNameIndex,
    ): array {
        $stockQuId = $product['qu_id_stock'] ?? null;
        $stockQuName = self::sameId($stockQuId, $stockQuId)
            && isset($unitNameIndex[(string)$stockQuId])
            ? $unitNameIndex[(string)$stockQuId]
            : '#' . ($stockQuId === null ? 'None' : (string)$stockQuId);

        $candidates = static function (bool $stripS) use ($unit, $stockQuId, $productConversions, $stockQuName): array {
            $norm = static fn (string $s): string => $stripS ? rtrim(mb_strtolower(trim($s)), 's') : mb_strtolower(trim($s));
            $unitNorm = $norm($unit);
            $found = [];
            foreach ($productConversions as $row) {
                if (!self::sameId($row['to_qu_id'] ?? null, $stockQuId)) {
                    continue;
                }
                foreach (['from_qu_name', 'from_qu_name_plural'] as $nameField) {
                    $quNorm = $norm((string)($row[$nameField] ?? ''));
                    if ($quNorm !== '' && $quNorm === $unitNorm) {
                        $name = $row['from_qu_name'] ?? null;
                        $found[] = [$row, is_string($name) && $name !== '' ? $name : $stockQuName];
                        break;
                    }
                }
            }
            return $found;
        };

        $found = $candidates(false) !== [] ? $candidates(false) : $candidates(true);
        if ($found === []) {
            $convertible = [];
            foreach ($productConversions as $row) {
                if (!self::sameId($row['to_qu_id'] ?? null, $stockQuId)) {
                    continue;
                }
                if (self::sameId($row['from_qu_id'] ?? null, $stockQuId)) {
                    continue;
                }
                $name = $row['from_qu_name'] ?? null;
                if (!is_string($name) || $name === '') {
                    $name = $unitNameIndex[(string)($row['from_qu_id'] ?? '')] ?? '?';
                }
                $convertible[] = trim($name);
            }
            $convertible = array_values(array_unique($convertible));
            usort($convertible, static fn (string $a, string $b): int => strcasecmp($a, $b));
            throw new RowException(sprintf(
                "unit '%s' cannot be converted to the product's stock unit '%s'. "
                . "Units convertible for '%s': %s",
                $unit,
                $stockQuName,
                (string)($product['name'] ?? '?'),
                $convertible !== [] ? implode(', ', $convertible) : 'none',
            ));
        }

        $factors = [];
        foreach ($found as [$row, $name]) {
            $factors[] = Decimal::toDecimalString($row['factor']);
        }
        if (count(array_unique($factors)) > 1) {
            $names = array_values(array_unique(array_map(static fn (array $f): string => $f[1], $found)));
            sort($names);
            $factors = array_values(array_unique($factors));
            sort($factors, SORT_NUMERIC);
            throw new RowException(sprintf(
                "unit '%s' is ambiguous for '%s': matches %s with conflicting conversion factors %s",
                $unit,
                (string)($product['name'] ?? '?'),
                json_encode($names, JSON_UNESCAPED_UNICODE),
                json_encode($factors, JSON_UNESCAPED_UNICODE),
            ));
        }
        return [self::normalizeFactor($factors[0]), $found[0][1]];
    }

    /**
     * Case-insensitive substring match of the table's value against location
     * names. Exactly one match is required.
     *
     * @param list<array<string, mixed>> $locations
     * @return array<string, mixed> the matching location
     * @throws RowException
     */
    public static function findLocation(string $locationQuery, array $locations): array {
        $needle = mb_strtolower($locationQuery);
        $matches = [];
        foreach ($locations as $loc) {
            $name = mb_strtolower((string)($loc['name'] ?? ''));
            if ($name !== '' && mb_strpos($name, $needle) !== false) {
                $matches[] = $loc;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        if ($matches === []) {
            $allNames = array_map(static fn (array $loc): string => (string)($loc['name'] ?? '?'), $locations);
            sort($allNames);
            throw new RowException(sprintf(
                "location '%s' does not match any existing location (available: %s)",
                $locationQuery,
                implode(', ', $allNames),
            ));
        }
        $names = array_map(static fn (array $m): string => (string)($m['name'] ?? '?'), $matches);
        sort($names);
        throw new RowException(sprintf(
            "location '%s' matches %d locations (%s) — it must match exactly one",
            $locationQuery,
            count($matches),
            implode(', ', $names),
        ));
    }

    /**
     * Validate one table row and prepare the Grocy payload.
     * Returns {"row_id", "product", "location", "amount", "unit",
     *          "matched_unit", "stock_label_type", "note", "quantity_display"}.
     *
     * @param array{id: int|null, cells: array<string, mixed>} $row
     * @param array<string, array<string, mixed>> $productIndex
     * @param list<array<string, mixed>> $locations
     * @param array<string, list<array<string, mixed>>> $conversionIndex
     * @param array<string, string> $unitNameIndex
     * @return array<string, mixed>
     * @throws RowException with a precise message on any problem
     */
    public static function validateRow(
        array $row,
        array $productIndex,
        array $locations,
        array $conversionIndex,
        array $unitNameIndex,
        int $amountDecimals,
    ): array {
        $cells = $row['cells'];

        $name = trim((string)($cells[self::COL_PRODUCT] ?? ''));
        if ($name === '') {
            throw new RowException('product name is empty');
        }

        $quantity = Decimal::parseQuantity($cells[self::COL_QUANTITY] ?? null);
        if ($quantity === null) {
            throw new RowException(sprintf(
                "quantity '%s' is not a number",
                self::cellRepr($cells[self::COL_QUANTITY] ?? null),
            ));
        }
        if (Decimal::compare($quantity, '0') <= 0) {
            throw new RowException(sprintf('quantity must be > 0 (got %s)', $quantity));
        }

        $unit = trim((string)($cells[self::COL_UNIT] ?? ''));
        if ($unit === '') {
            throw new RowException('unit is empty');
        }

        $locationQuery = trim((string)($cells[self::COL_LOCATION] ?? ''));
        if ($locationQuery === '') {
            throw new RowException('location is empty');
        }

        $noteCell = trim((string)($cells[self::COL_NOTE] ?? ''));

        $product = $productIndex[$name] ?? null;
        if ($product === null) {
            throw new RowException(sprintf("product '%s' not found in Grocy", $name));
        }
        if (!empty($product['no_own_stock'])) {
            throw new RowException(sprintf(
                "product '%s' has no own stock (it is a sub-product) — import its parent product instead",
                $name,
            ));
        }

        // The label type the product itself defaults to
        // (default_stock_label_type: 0 = no label, 1 = single label, 2 = label per unit).
        $stockLabelType = (int)($product['default_stock_label_type'] ?? 0);

        $location = self::findLocation($locationQuery, $locations);

        $conversionKey = $product['id'] ?? null;
        $productConversions = $conversionKey === null ? [] : ($conversionIndex[(string)$conversionKey] ?? []);
        [$factor, $matchedUnit] = self::resolveUnitFactor($product, $unit, $productConversions, $unitNameIndex);

        // Round the converted amount to the user's configured decimal places
        // (exact decimal arithmetic: no float artefacts like 1028.9999999999999).
        $amount = Decimal::roundHalfUp(Decimal::mul($quantity, $factor), $amountDecimals);
        if (Decimal::compare($amount, '0') <= 0) {
            throw new RowException(sprintf('converted amount is not > 0 (got %s)', $amount));
        }

        // Note = the row's own note value when present, else "<quantity>
        // <unit>" (the note is exempt from fill-down, so it never inherits
        // the previous row's value).
        $note = $noteCell !== ''
            ? $noteCell
            : Decimal::displayQuantity($cells[self::COL_QUANTITY] ?? null) . ' ' . $unit;

        return [
            'row_id' => $row['id'],
            'product' => $product,
            'location' => $location,
            'amount' => $amount,
            'unit' => $unit,
            'matched_unit' => $matchedUnit,
            'stock_label_type' => $stockLabelType,
            'note' => $note,
            'quantity_display' => Decimal::displayQuantity($cells[self::COL_QUANTITY] ?? null),
        ];
    }

    /**
     * Return a note that keeps the (product, location, note) combination
     * unique among the entries of the run: when this product + location
     * already carries $note, try " (2)", " (3)", ... until a free variant
     * is found (NCSPEC.md §6.3).
     *
     * @param array<string, array<string, bool>> $seen (by reference; keyed
     *        by product id + location id, valued by the notes used for
     *        that combination)
     */
    public static function makeNoteUnique(string $productId, string $locationId, string $note, array &$seen): string {
        $combination = $productId . "\0" . $locationId;
        if (!isset($seen[$combination][$note])) {
            $seen[$combination][$note] = true;
            return $note;
        }
        $counter = 2;
        while (true) {
            $candidate = $note . ' (' . $counter . ')';
            if (!isset($seen[$combination][$candidate])) {
                $seen[$combination][$candidate] = true;
                return $candidate;
            }
            $counter++;
        }
    }

    /**
     * Shorten a secret for safe printing (mirrors the CLI's _mask).
     */
    public static function mask(string $value): string {
        return mb_strlen($value) > 4 ? mb_substr($value, 0, 4) . '…(masked)' : '****';
    }

    /**
     * The JSON body of POST /api/stock/products/{id}/add.
     *
     * Built by hand so the amount keeps its exact decimal literal
     * (460.0, 1029.0, 1.33 — never a float artefact, and never a string,
     * which would be a type mismatch for the API).
     *
     * @param array<string, mixed> $item result of validateRow()
     */
    public static function stockBodyJson(array $item): string {
        $locationId = (int)($item['location']['id'] ?? 0);
        $note = json_encode((string)$item['note'], JSON_UNESCAPED_UNICODE);
        return sprintf(
            '{"amount": %s, "transaction_type": "purchase", "location_id": %d, "stock_label_type": %d, "note": %s}',
            Decimal::toJsonLiteral((string)$item['amount']),
            $locationId,
            (int)$item['stock_label_type'],
            $note,
        );
    }

    /**
     * One-line plan summary, mirroring the CLI's print_plan line. The
     * row is referred to by its position in the queue (row_number,
     * 1-based, set by Importer::plan); the row id itself never appears
     * on screen.
     *
     * @param array<string, mixed> $item result of validateRow()
     */
    public static function planLine(array $item): string {
        $product = $item['product'];
        return sprintf(
            "row %d: %s -> amount %s (stock unit of product #%s), location #%s '%s', note \"%s\"",
            (int)$item['row_number'],
            (string)($product['name'] ?? '?'),
            (string)$item['amount'],
            (string)($product['id'] ?? '?'),
            (string)($item['location']['id'] ?? '?'),
            (string)($item['location']['name'] ?? '?'),
            (string)$item['note'],
        );
    }

    /**
     * @param mixed $value
     */
    private static function cellRepr(mixed $value): string {
        if ($value === null) {
            return 'None';
        }
        if (is_bool($value)) {
            return $value ? 'True' : 'False';
        }
        return (string)$value;
    }

    /**
     * Compare two Grocy ids that may arrive as int or numeric string.
     *
     * @param mixed $a
     * @param mixed $b
     */
    private static function sameId(mixed $a, mixed $b): bool {
        if ($a === null && $b === null) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        return (string)$a === (string)$b;
    }

    /**
     * Normalise a factor for consistent comparison ("2.50" -> "2.5").
     */
    private static function normalizeFactor(string $factor): string {
        return Decimal::normalize($factor);
    }
}
