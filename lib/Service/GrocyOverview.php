<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

/**
 * Pure summary of Grocy data for the app's overview screen (no HTTP, no
 * server API — takes the lists the Grocy API returns and a date, and
 * produces the counts and the two lists the screen renders).
 *
 * The screen shows (NCSPEC.md §4.1):
 *  - the number of products — the total, and how many of them carry
 *    stock right now;
 *  - the products with stock past its best-before date ("expired");
 *  - the chores whose (next) due date is today or in the past ("due").
 *
 * Date comparisons are plain `Y-m-d` string comparisons (they sort
 * lexicographically). Amounts are exact decimals (bcmath) — the Grocy
 * API returns them as JSON numbers, which this app never mathemates on:
 * they are parsed, normalized and displayed.
 *
 * Grocy 4.x API shapes used here:
 *  - /api/objects/products      → raw product rows (id, name, qu_id_stock, …)
 *  - /api/stock                 → one row per stocked product
 *                                 (product_id, amount, best_before_date —
 *                                 the earliest lot's — and the product)
 *  - /api/chores                → one row per active chore with
 *                                 next_estimated_execution_time — the
 *                                 next due time Grocy itself computed
 *                                 ('2999-12-31 23:59:59' for manually
 *                                 tracked chores)
 *  - /api/stock/products/{id}/entries → the product's lots
 *                                 (amount, purchased_date, best_before_date, …)
 */
final class GrocyOverview {
    /** The sentinel Grocy uses for chores that are not scheduled. */
    private const MANUAL_CHORE_SENTINEL = '2999-12-31';

    /**
     * @param array<int, array<string, mixed>> $products      /api/objects/products
     * @param array<int, array<string, mixed>> $stock         /api/stock
     * @param array<int, array<string, mixed>> $chores        /api/chores
     * @param array<int, array<string, mixed>> $quantityUnits /api/objects/quantity_units
     * @param string $today                                   reference date, `Y-m-d`
     * @return array{
     *   products: array{total: int, in_stock: int},
     *   expired_products: array{total: int, items: list<array{name: string, best_before_date: string, amount: string, unit: string}>},
     *   due_chores: array{total: int, items: list<array{name: string, due_date: string, overdue_days: int>}}
     * }
     */
    public static function summarize(
        array $products,
        array $stock,
        array $chores,
        array $quantityUnits,
        string $today,
    ): array {
        return [
            'products' => [
                'total' => count($products),
                'in_stock' => self::countInStock($stock),
            ],
            'expired_products' => self::expiredProducts($stock, $quantityUnits, $today),
            'due_chores' => self::dueChores($chores, $today),
        ];
    }

    /**
     * How many products carry stock right now: one /api/stock row per
     * stocked product, counted when its remaining amount is positive
     * (the same rule the product search's lot listing applies).
     *
     * @param array<int, array<string, mixed>> $stock
     */
    private static function countInStock(array $stock): int {
        $count = 0;
        foreach ($stock as $row) {
            $amount = Decimal::parseQuantity($row['amount'] ?? null);
            if ($amount !== null && bccomp($amount, '0', 20) > 0) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Products whose stock carries a best-before date that is today or
     * in the past. One line per product: name, the earliest expired
     * date, the remaining amount (exact decimal) in the product's stock
     * unit (the unit's name). /api/stock already carries one row per
     * stocked product with its earliest best-before date, so this is a
     * plain filter.
     *
     * @param array<int, array<string, mixed>> $stock
     * @param array<int, array<string, mixed>> $quantityUnits
     */
    public static function expiredProducts(array $stock, array $quantityUnits, string $today): array {
        $unitNames = self::idToName($quantityUnits);

        $items = [];
        foreach ($stock as $row) {
            $date = trim((string)($row['best_before_date'] ?? ''));
            if ($date === '' || strcmp($date, $today) > 0) {
                continue; // no date, or still good
            }
            $product = $row['product'] ?? [];
            $name = trim((string)($product['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $amount = Decimal::parseQuantity($row['amount'] ?? null);
            $items[] = [
                'name' => $name,
                'best_before_date' => $date,
                'amount' => $amount === null ? '0' : Decimal::normalize($amount),
                'unit' => $unitNames[(string)($product['qu_id_stock'] ?? '')] ?? '',
            ];
        }

        usort($items, static fn(array $a, array $b): int =>
            strcmp($a['best_before_date'], $b['best_before_date'])
            ?: strcasecmp($a['name'], $b['name']));

        return ['total' => count($items), 'items' => $items];
    }

    /**
     * Chores whose next estimated execution time (Grocy's own
     * computation — it folds in the chore's schedule, its last tracked
     * time and reschedules) is today or in the past. One line per chore:
     * name, the due date (the date part of the time) and the days past
     * it (0 = due today). Manually tracked chores (the 2999 sentinel or
     * no next time at all) are never due.
     *
     * @param array<int, array<string, mixed>> $chores
     */
    public static function dueChores(array $chores, string $today): array {
        $items = [];
        foreach ($chores as $chore) {
            $name = trim((string)($chore['chore_name'] ?? $chore['name'] ?? ''));
            $next = trim((string)($chore['next_estimated_execution_time'] ?? ''));
            if ($name === '' || $next === '') {
                continue; // not scheduled
            }
            $due = substr($next, 0, 10); // 'Y-m-d'
            if ($due === self::MANUAL_CHORE_SENTINEL || strcmp($due, $today) > 0) {
                continue; // manually tracked, or not due yet
            }
            $overdue = (int)floor((strtotime($today) - strtotime($due)) / 86400);
            $items[] = [
                'name' => $name,
                'due_date' => $due,
                'overdue_days' => $overdue,
            ];
        }
        usort($items, static fn(array $a, array $b): int =>
            strcmp($a['due_date'], $b['due_date'])
            ?: strcasecmp($a['name'], $b['name']));

        return ['total' => count($items), 'items' => $items];
    }

    /**
     * The product search of the overview screen: the lots of one
     * product — amount (exact decimal) in the product's stock unit,
     * the lot's location, purchase date, best-before date (empty when
     * unset) — or null when no product carries that name
     * (case-insensitive).
     *
     * @param array<int, array<string, mixed>> $products      /api/objects/products
     * @param array<int, array<string, mixed>> $entries       /api/stock/products/{id}/entries
     * @param array<int, array<string, mixed>> $quantityUnits /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $locations     /api/objects/locations
     * @return null|array{name: string, stock_unit: string, in_stock: bool, lots: list<array{amount: string, unit: string, location: string, purchased_date: string, best_before_date: string}>}
     */
    public static function productLots(
        array $products,
        array $entries,
        array $quantityUnits,
        array $locations,
        string $name,
    ): ?array {
        $unitNames = self::idToName($quantityUnits);
        $locationNames = self::idToName($locations);

        $product = null;
        foreach ($products as $candidate) {
            if (self::isActiveForSearch($candidate, $name)) {
                $product = $candidate;
                break;
            }
        }
        if ($product === null) {
            return null;
        }

        $stockUnit = (string)($product['qu_id_stock'] ?? '');
        $unitName = $unitNames[$stockUnit] ?? '';

        $lots = [];
        foreach ($entries as $entry) {
            $amount = Decimal::parseQuantity($entry['amount'] ?? null);
            if ($amount === null || bccomp($amount, '0', 20) <= 0) {
                continue; // no remaining amount: not in stock
            }
            $lots[] = [
                'id' => (string)($entry['id'] ?? ''),
                'amount' => Decimal::normalize($amount),
                'unit' => $unitName,
                'location' => $locationNames[(string)($entry['location_id'] ?? '')] ?? '',
                'purchased_date' => substr(trim((string)($entry['purchased_date'] ?? '')), 0, 10),
                'best_before_date' => substr(trim((string)($entry['best_before_date'] ?? '')), 0, 10),
            ];
        }

        // Soonest to expire first; lots without a best-before date last;
        // then by purchase date, then by lot id (stable order).
        usort($lots, static fn(array $a, array $b): int =>
            strcmp($a['best_before_date'] === '' ? "\xff" : $a['best_before_date'],
                   $b['best_before_date'] === '' ? "\xff" : $b['best_before_date'])
            ?: strcmp($a['purchased_date'], $b['purchased_date'])
            ?: strcmp($a['id'], $b['id']));

        foreach ($lots as $i => $lot) {
            unset($lot['id']);
            $lots[$i] = $lot;
        }

        return [
            'name' => trim((string)($product['name'] ?? '')),
            'stock_unit' => $unitName,
            'in_stock' => $lots !== [],
            'lots' => $lots,
        ];
    }

    /**
     * Whether a product row is an active product carrying the given
     * name (case-insensitive) — the product search's match rule.
     *
     * @param array<string, mixed> $product
     */
    public static function isActiveForSearch(array $product, string $name): bool {
        if (!self::isActive($product['active'] ?? null)) {
            return false;
        }
        return strcasecmp(trim((string)($product['name'] ?? '')), trim($name)) === 0;
    }

    /**
     * Grocy flags rows with `active` 1/0 (they may arrive as int or
     * numeric string); rows without the field are treated as active.
     */
    private static function isActive(mixed $value): bool {
        if ($value === null) {
            return true;
        }
        return $value === 1 || $value === '1' || $value === true;
    }

    /**
     * The id -> name map of one Grocy object list (quantity units,
     * locations, …).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, string>
     */
    private static function idToName(array $rows): array {
        $names = [];
        foreach ($rows as $row) {
            $name = trim((string)($row['name'] ?? ''));
            if ($name !== '') {
                $names[(string)($row['id'] ?? '')] = $name;
            }
        }
        return $names;
    }
}
