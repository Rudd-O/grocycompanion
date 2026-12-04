<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

/**
 * The pure aggregation behind the Meal plan screen (no HTTP, no server
 * API — takes the lists the Grocy API returns and a reference date, and
 * produces the per-product needs + stock breakdown the screen renders,
 * NCSPEC.md §4.4).
 *
 * The window is today through today + WINDOW_DAYS - 1 (15 days, both
 * ends inclusive). The fixed rules:
 *
 *  - an entry whose `day` is outside the window is skipped;
 *  - an entry marked done (the meal was already consumed) is skipped;
 *  - a `note` entry carries no product and is skipped;
 *  - a `product` entry: `product_amount` is in the entry's own unit
 *    (`product_qu_id`; a null unit means the stock unit) and is
 *    converted into the product's stock unit through the resolved
 *    conversions, the same rule as a recipe position (a missing
 *    conversion yields an informational entry); an entry whose
 *    product_id is unknown is skipped;
 *  - a `recipe` entry: the recipe's positions are expanded — each
 *    position amount (its own unit) scaled by
 *    (entry servings / recipe base servings), nested recipes
 *    (recipes_nestings) scaled by (nesting servings / child base
 *    servings), rounded up when the position carries round_up, then
 *    converted into the product's stock unit through the resolved
 *    conversions. Entries that reference Grocy's auto-generated
 *    mealplan-day/-week pseudo-recipes are skipped (they mirror the
 *    plan itself — counting them would double it);
 *  - a position whose unit has no conversion into the product's stock
 *    unit (such positions exist in real data — a conversion removed
 *    after the position was created, or data predating Grocy's
 *    conversion check) is not a setup error: its entry keeps the amount
 *    in the position's own unit, carries converted=false, is not counted
 *    in the product's need, and names the missing conversion (the screen
 *    shows it as an informational line);
 *  - amounts are exact decimals (bcmath); the servings division runs at
 *    scale DIV_SCALE, and every entry amount is quantized half-up to
 *    the Grocy instance's stock_decimal_places_amounts (the same
 *    preference the import pipeline uses). Meaningless trailing zeros
 *    are stripped, so 500.0000 arrives as "500".
 *
 * Grocy 4.x API shapes used here:
 *  - /api/objects/meal_plan  → rows with day (Y-m-d), type, product_id,
 *    product_amount, recipe_id, recipe_servings, done, note
 *  - /api/objects/recipes    → id, name, base_servings, type
 *  - /api/objects/recipes_pos → recipe_id, product_id, amount (in its
 *    own unit, per the recipe's base servings), qu_id, round_up
 *  - /api/objects/recipes_nestings → recipe_id, includes_recipe_id,
 *    servings
 *  - /api/objects/products   → id, name, qu_id_stock
 *  - /api/objects/quantity_unit_conversions_resolved → product_id,
 *    from_qu_id, to_qu_id, factor
 *  - /api/stock/products/{id}/entries → the product's remaining lots
 *    (amount, location_id, purchased_date, best_before_date)
 */
final class MealPlan {
    /** How many days the screen covers (today through +14). */
    public const WINDOW_DAYS = 15;

    /** Scale for the servings divisions (non-terminating decimals truncate here; quantization follows). */
    private const DIV_SCALE = 10;

    /** The types of Grocy's auto-generated meal plan pseudo-recipes. */
    private const PSEUDO_RECIPE_TYPES = ['mealplan-day', 'mealplan-week'];

    /**
     * The per-product needs inside the window (no stock data yet):
     * one document per needed product, sorted by name.
     *
     * @param array<int, array<string, mixed>> $mealPlan        /api/objects/meal_plan
     * @param array<int, array<string, mixed>> $recipes         /api/objects/recipes
     * @param array<int, array<string, mixed>> $recipePositions /api/objects/recipes_pos
     * @param array<int, array<string, mixed>> $recipeNestings  /api/objects/recipes_nestings
     * @param array<int, array<string, mixed>> $products        /api/objects/products
     * @param array<int, array<string, mixed>> $quantityUnits   /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $conversions     /api/objects/quantity_unit_conversions_resolved
     * @param string $today         reference date, `Y-m-d`
     * @param int $amountDecimals   the instance's stock_decimal_places_amounts
     * @return array{window_days: int, window_end: string, products: list<array{id: string, name: string, stock_unit: string, needed: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string, converted: bool}>}>}
     */
    public static function summarize(
        array $mealPlan,
        array $recipes,
        array $recipePositions,
        array $recipeNestings,
        array $products,
        array $quantityUnits,
        array $conversions,
        string $today,
        int $amountDecimals,
    ): array {
        $windowEnd = self::windowEnd($today);
        $recipesById = self::indexById($recipes);
        $positionsByRecipe = self::positionsByRecipe($recipePositions);
        $nestingsByRecipe = self::nestingsByRecipe($recipeNestings);
        $productsById = self::indexById($products);
        $unitNames = self::idToName($quantityUnits);
        $factors = self::conversionFactors($products, $conversions);

        // productId => ['amount' => decimal string, 'entries' => list]
        $unitName = static fn (array $product): string =>
            $unitNames[(string)($product['qu_id_stock'] ?? '')] ?? '';

        $needs = [];
        foreach ($mealPlan as $entry) {
            if (!self::inWindow($entry['day'] ?? null, $today, $windowEnd)) {
                continue;
            }
            if (self::flagOn($entry['done'] ?? null)) {
                continue; // consumed
            }
            $type = (string)($entry['type'] ?? '');
            $note = trim((string)($entry['note'] ?? ''));
            $day = substr(trim((string)($entry['day'] ?? '')), 0, 10);

            if ($type === 'product') {
                $productId = (string)($entry['product_id'] ?? '');
                if ($productId === '' || !isset($productsById[$productId])) {
                    continue;
                }
                // A product entry's amount is in the entry's own unit
                // (product_qu_id; null means the stock unit): run it
                // through the same conversion as a recipe position
                // (a missing conversion yields an informational entry).
                $result = self::positionAmount(
                    ['amount' => $entry['product_amount'] ?? null, 'qu_id' => $entry['product_qu_id'] ?? null, 'round_up' => 0],
                    $productsById[$productId],
                    '1',
                    $factors,
                    $unitNames,
                    $amountDecimals,
                );
                if ($result === null) {
                    continue;
                }
                self::addNeed($needs, $productId, $day, 'Meal plan', $note, $result['amount'], $result['unit'], $result['converted']);
                continue;
            }

            if ($type !== 'recipe') {
                continue; // 'note' (and unknown types): no product
            }

            $recipeId = (string)($entry['recipe_id'] ?? '');
            if ($recipeId === '' || !isset($recipesById[$recipeId])) {
                continue;
            }
            $recipe = $recipesById[$recipeId];
            if (in_array((string)($recipe['type'] ?? ''), self::PSEUDO_RECIPE_TYPES, true)) {
                continue; // Grocy's per-day/week mirrors of the plan itself
            }
            $servings = Decimal::parseQuantity($entry['recipe_servings'] ?? null);
            if ($servings === null || bccomp($servings, '0', 20) <= 0) {
                continue;
            }

            $source = self::recipeSourceName($recipe, $servings);
            $scale = self::scale($servings, (string)self::baseServings($recipe));
            $visited = new \ArrayObject();
            foreach (self::expand(
                $recipeId,
                $scale,
                $recipesById,
                $positionsByRecipe,
                $nestingsByRecipe,
                $productsById,
                $factors,
                $unitNames,
                $visited,
                $amountDecimals,
            ) as [$productId, $amount, $converted, $unit]) {
                self::addNeed($needs, $productId, $day, $source, $note, $amount, $unit, $converted);
            }
        }

        $productsOut = [];
        foreach ($needs as $productId => $need) {
            // The accumulator is keyed by product id: PHP coerces
            // numeric-string keys to int, so the id is re-cast to the
            // documented string form.
            $productsOut[] = [
                'id' => (string)$productId,
                'name' => trim((string)($productsById[$productId]['name'] ?? '')),
                'stock_unit' => $unitName($productsById[$productId]),
                'needed' => self::trimZeros($need['amount']),
                'entries' => self::sortEntries($need['entries']),
            ];
        }

        usort($productsOut, static fn (array $a, array $b): int =>
            strcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));

        return [
            'window_days' => self::WINDOW_DAYS,
            'window_end' => $windowEnd,
            'products' => $productsOut,
        ];
    }

    /**
     * Add the stock side: per product, its remaining lots (same rule and
     * order as the Overview product search), the available total, and
     * the shortfall (needed − available, floored at 0). Products are
     * re-sorted for shopping: shortfall first, then the larger need,
     * then the name.
     *
     * @param array $summary       the summarize() result
     * @param array<string, array<int, array<string, mixed>>> $entries product id → /api/stock/products/{id}/entries
     * @param array<int, array<string, mixed>> $quantityUnits /api/objects/quantity_units
     * @param array<int, array<string, mixed>> $locations     /api/objects/locations
     * @return array{window_days: int, window_end: string, products_total: int, products_with_shortfall: int, products: list<array{id: string, name: string, stock_unit: string, needed: string, available: string, short: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string, converted: bool}>, lots: list<array{amount: string, unit: string, location: string, purchased_date: string, best_before_date: string}>}>}
     */
    public static function attachLots(array $summary, array $entries, array $quantityUnits, array $locations): array {
        $unitNames = self::idToName($quantityUnits);
        $locationNames = self::idToName($locations);

        $products = [];
        $withShortfall = 0;
        foreach ($summary['products'] as $product) {
            $lots = self::lots($entries[$product['id']] ?? [], $product['stock_unit'], $locationNames);
            $available = '0';
            foreach ($lots as $lot) {
                $available = bcadd($available, $lot['amount'], 20);
            }
            $short = bccomp($product['needed'], $available, 20) > 0
                ? bcsub($product['needed'], $available, 20)
                : '0';
            if (bccomp($short, '0', 20) > 0) {
                $withShortfall++;
            }
            $products[] = [
                'id' => $product['id'],
                'name' => $product['name'],
                'stock_unit' => $product['stock_unit'],
                'needed' => $product['needed'],
                'available' => self::trimZeros($available),
                'short' => self::trimZeros($short),
                'entries' => $product['entries'],
                'lots' => $lots,
            ];
        }

        usort($products, static fn (array $a, array $b): int =>
            bccomp($b['short'], $a['short'], 20)
            ?: bccomp($b['needed'], $a['needed'], 20)
            ?: strcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));

        return [
            'window_days' => $summary['window_days'],
            'window_end' => $summary['window_end'],
            'products_total' => count($products),
            'products_with_shortfall' => $withShortfall,
            'products' => $products,
        ];
    }

    /**
     * today + WINDOW_DAYS - 1, as `Y-m-d`.
     */
    public static function windowEnd(string $today): string {
        return date('Y-m-d', strtotime($today . ' +14 days'));
    }

    /**
     * Whether a meal plan row falls into [today, $windowEnd] (both ends
     * inclusive). The day is a plain `Y-m-d` string (it sorts
     * lexicographically); rows without a parseable day never qualify.
     */
    private static function inWindow(mixed $day, string $today, string $windowEnd): bool {
        $day = substr(trim((string)$day), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return false;
        }
        return strcmp($day, $today) >= 0 && strcmp($day, $windowEnd) <= 0;
    }

    /**
     * Grocy flags rows with 1/0 (they may arrive as int, numeric string
     * or boolean); rows without the field are not flagged.
     */
    private static function flagOn(mixed $value): bool {
        if ($value === null) {
            return false;
        }
        return $value === 1 || $value === '1' || $value === true;
    }

    /**
     * The base servings of a recipe row (non-positive values degrade to 1 —
     * the schema default — so a malformed row cannot divide by zero).
     *
     * @param array<string, mixed> $recipe
     */
    private static function baseServings(array $recipe): int {
        $base = (int)($recipe['base_servings'] ?? 1);
        return $base > 0 ? $base : 1;
    }

    /**
     * servings / base_servings at scale DIV_SCALE (exact except for
     * non-terminating decimals, which the later quantization truncates).
     */
    private static function scale(string $servings, string $base): string {
        return Decimal::normalize(bcdiv($servings, $base, self::DIV_SCALE));
    }

    /**
     * The "source" label of a recipe entry: the recipe name plus the
     * entry's servings ("Oat porridge (2 servings)").
     *
     * @param array<string, mixed> $recipe
     */
    private static function recipeSourceName(array $recipe, string $servings): string {
        $name = trim((string)($recipe['name'] ?? ''));
        if ($name === '') {
            $name = 'Recipe';
        }
        $plural = bccomp($servings, '1', 20) === 0 ? 'serving' : 'servings';
        return $name . ' (' . self::trimZeros($servings) . ' ' . $plural . ')';
    }

    /**
     * One position into (amount, unit name, converted): the position
     * amount (its own unit) scaled by the (possibly nested) servings
     * scale, ceiled when the position is flagged, then — when a
     * conversion into the product's stock unit exists — converted and
     * quantized (converted is true, the unit is the stock unit). A
     * missing conversion leaves the amount in the position's own unit
     * (converted is false): the entry is informational and not counted
     * in the product's need.
     *
     * @param array<string, mixed> $position
     * @param array<string, mixed> $product
     * @param array<string, array<string, string>> $factors
     * @param array<string, string> $unitNames   unit id → name
     */
    private static function positionAmount(
        array $position,
        array $product,
        string $scale,
        array $factors,
        array $unitNames,
        int $amountDecimals,
    ): ?array {
        $amount = Decimal::parseQuantity($position['amount'] ?? null);
        if ($amount === null || bccomp($amount, '0', 20) <= 0) {
            return null;
        }
        $amount = Decimal::mul($amount, $scale);
        if (self::flagOn($position['round_up'] ?? null)) {
            $amount = self::ceilUp($amount);
        }
        $fromQu = (string)($position['qu_id'] ?? '');
        $stockQu = (string)($product['qu_id_stock'] ?? '');
        $factor = self::factorFor($factors, (string)($product['id'] ?? ''), $fromQu, $stockQu);
        if ($factor === null) {
            return [
                'amount' => self::quantize($amount, $amountDecimals),
                'unit' => $unitNames[$fromQu] ?? '',
                'converted' => false,
            ];
        }
        return [
            'amount' => self::quantize(Decimal::mul($amount, $factor), $amountDecimals),
            'unit' => $unitNames[$stockQu] ?? '',
            'converted' => true,
        ];
    }

    /**
     * The resolved conversion factor from one unit into the product's
     * stock unit (exact decimal string), or null when no such
     * conversion exists. The identity case needs no row (the resolved
     * view carries a factor-1 row anyway). A missing conversion is not
     * an error (such positions exist in real data — a conversion
     * removed after the position was created, or data predating
     * Grocy's conversion check), so the position is reported instead
     * (see positionAmount()).
     */
    private static function factorFor(array $factors, string $productId, string $fromQu, string $stockQu): ?string {
        if ($fromQu === '' || $stockQu === '') {
            return '1';
        }
        if ($fromQu === $stockQu) {
            return '1';
        }
        return $factors[$productId][$fromQu] ?? null;
    }

    /**
     * The product id → (from unit id → factor) map, built from the
     * resolved-conversions rows whose target is the product's own stock
     * unit (the same source of truth the import pipeline uses).
     *
     * @param array<int, array<string, mixed>> $products
     * @param array<int, array<string, mixed>> $conversions
     * @return array<string, array<string, string>>
     */
    private static function conversionFactors(array $products, array $conversions): array {
        $stockQuByProduct = [];
        foreach ($products as $product) {
            $stockQu = $product['qu_id_stock'] ?? null;
            if ($stockQu !== null) {
                $stockQuByProduct[(string)($product['id'] ?? '')] = (string)$stockQu;
            }
        }

        $factors = [];
        foreach ($conversions as $row) {
            $productId = (string)($row['product_id'] ?? '');
            $fromQu = $row['from_qu_id'] ?? null;
            $toQu = $row['to_qu_id'] ?? null;
            $factor = Decimal::parseQuantity($row['factor'] ?? null);
            if ($productId === '' || $fromQu === null || $toQu === null || $factor === null) {
                continue;
            }
            if (!isset($stockQuByProduct[$productId])) {
                continue;
            }
            if ((string)$toQu !== $stockQuByProduct[$productId]) {
                continue;
            }
            $factors[$productId][(string)$fromQu] = $factor;
        }
        return $factors;
    }

    /**
     * Recursively expand one recipe entry into (product id, amount)
     * pairs: the recipe's own positions, then — for every nested recipe
     * — the child's positions scaled by (nesting servings / child base
     * servings) on top of the inherited scale. The visited set keeps a
     * (malformed) nesting cycle from recursing forever: an already
     * visited recipe contributes nothing on the second visit.
     *
     * @param array<string, array<string, mixed>> $recipesById
     * @param array<string, array<int, array<string, mixed>>> $positionsByRecipe
     * @param array<string, array<int, array<string, mixed>>> $nestingsByRecipe
     * @param array<string, array<string, mixed>> $productsById
     * @param array<string, array<string, string>> $factors
     * @param array<string, string> $unitNames      unit id → name
     * @param \ArrayObject $visited
     * @return \Generator<string, array{0: string, 1: string, 2: bool, 3: string}, mixed, void> [product id, amount, converted, unit]
     */
    private static function expand(
        string $recipeId,
        string $scale,
        array $recipesById,
        array $positionsByRecipe,
        array $nestingsByRecipe,
        array $productsById,
        array $factors,
        array $unitNames,
        \ArrayObject $visited,
        int $amountDecimals,
    ): \Generator {
        if ($visited->offsetExists($recipeId)) {
            return;
        }
        $visited->offsetSet($recipeId, true);

        foreach ($positionsByRecipe[$recipeId] ?? [] as $position) {
            $productId = (string)($position['product_id'] ?? '');
            if ($productId === '' || !isset($productsById[$productId])) {
                continue;
            }
            $result = self::positionAmount($position, $productsById[$productId], $scale, $factors, $unitNames, $amountDecimals);
            if ($result !== null) {
                yield [$productId, $result['amount'], $result['converted'], $result['unit']];
            }
        }

        foreach ($nestingsByRecipe[$recipeId] ?? [] as $nesting) {
            $childId = (string)($nesting['includes_recipe_id'] ?? '');
            if ($childId === '' || !isset($recipesById[$childId])) {
                continue;
            }
            $servings = Decimal::parseQuantity($nesting['servings'] ?? null);
            if ($servings === null || bccomp($servings, '0', 20) <= 0) {
                continue;
            }
            $childScale = Decimal::mul($scale, self::scale($servings, (string)self::baseServings($recipesById[$childId])));
            yield from self::expand(
                $childId,
                $childScale,
                $recipesById,
                $positionsByRecipe,
                $nestingsByRecipe,
                $productsById,
                $factors,
                $unitNames,
                $visited,
                $amountDecimals,
            );
        }
    }

    /**
     * Accumulate one entry into a product's need. An entry with
     * $counted=false (its amount has no conversion into the stock
     * unit) is listed but not added to the total.
     *
     * @param array<string, array{amount: string, entries: list<array{day: string, source: string, note: string, amount: string, unit: string, converted: bool}>}> $needs
     */
    private static function addNeed(array &$needs, string $productId, string $day, string $source, string $note, string $amount, string $unit, bool $counted): void {
        if (!isset($needs[$productId])) {
            $needs[$productId] = ['amount' => '0', 'entries' => []];
        }
        if ($counted) {
            $needs[$productId]['amount'] = bcadd($needs[$productId]['amount'], $amount, 20);
        }
        $needs[$productId]['entries'][] = [
            'day' => $day,
            'source' => $source,
            'note' => $note,
            'amount' => $amount,
            'unit' => $unit,
            'converted' => $counted,
        ];
    }

    /**
     * The entries of one product, for display: by day, then source, then
     * note, then the larger amount first (deterministic on ties).
     *
     * @param list<array{day: string, source: string, note: string, amount: string}> $entries
     * @return list<array{day: string, source: string, note: string, amount: string}>
     */
    private static function sortEntries(array $entries): array {
        usort($entries, static fn (array $a, array $b): int =>
            strcmp($a['day'], $b['day'])
            ?: strcasecmp($a['source'], $b['source']) ?: strcmp($a['source'], $b['source'])
            ?: strcasecmp($a['note'], $b['note']) ?: strcmp($a['note'], $b['note'])
            ?: bccomp($b['amount'], $a['amount'], 20));
        return $entries;
    }

    /**
     * A product's remaining lots (amount > 0 only), in the product's
     * stock unit — the same rule and order as the Overview product
     * search: soonest to expire first, lots without a best-before date
     * last, then by purchase date, then by lot id.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, string> $locationNames
     * @return list<array{amount: string, unit: string, location: string, purchased_date: string, best_before_date: string}>
     */
    private static function lots(array $entries, string $unitName, array $locationNames): array {
        $lots = [];
        foreach ($entries as $entry) {
            $amount = Decimal::parseQuantity($entry['amount'] ?? null);
            if ($amount === null || bccomp($amount, '0', 20) <= 0) {
                continue; // no remaining amount: not in stock
            }
            $lots[] = [
                'id' => (string)($entry['id'] ?? ''),
                'amount' => self::trimZeros($amount),
                'unit' => $unitName,
                'location' => $locationNames[(string)($entry['location_id'] ?? '')] ?? '',
                'purchased_date' => substr(trim((string)($entry['purchased_date'] ?? '')), 0, 10),
                'best_before_date' => substr(trim((string)($entry['best_before_date'] ?? '')), 0, 10),
            ];
        }

        usort($lots, static fn (array $a, array $b): int =>
            strcmp($a['best_before_date'] === '' ? "\xff" : $a['best_before_date'],
                   $b['best_before_date'] === '' ? "\xff" : $b['best_before_date'])
            ?: strcmp($a['purchased_date'], $b['purchased_date'])
            ?: strcmp($a['id'], $b['id']));

        foreach ($lots as $i => $lot) {
            unset($lot['id']);
            $lots[$i] = $lot;
        }
        return $lots;
    }

    /**
     * Quantize one entry amount half-up to the instance's decimal
     * places (Grocy's stock_decimal_places_amounts — the same rounding
     * the import pipeline applies) and drop meaningless trailing zeros.
     */
    private static function quantize(string $amount, int $amountDecimals): string {
        return self::trimZeros(Decimal::roundHalfUp($amount, $amountDecimals));
    }

    /**
     * The smallest integer ≥ value (Grocy's round_up CEIL, exact).
     */
    private static function ceilUp(string $amount): string {
        $int = bcadd($amount, '0', 0);
        if (bccomp($int, $amount, 30) < 0) {
            $int = bcadd($int, '1', 0);
        }
        return $int;
    }

    /**
     * Trim meaningless trailing zeros ("500.0000" → "500",
     * "3.5000" → "3.5") after the canonical normalization.
     */
    private static function trimZeros(string $s): string {
        $s = Decimal::normalize($s);
        if (str_contains($s, '.')) {
            $s = rtrim($s, '0');
            $s = rtrim($s, '.');
        }
        return $s;
    }

    /**
     * The id → row map of one Grocy object list (recipes, products, …).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function indexById(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $map[(string)($row['id'] ?? '')] = $row;
        }
        return $map;
    }

    /**
     * The recipe id → positions map of the recipes_pos list.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function positionsByRecipe(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $map[(string)($row['recipe_id'] ?? '')][] = $row;
        }
        return $map;
    }

    /**
     * The recipe id → nestings map of the recipes_nestings list.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function nestingsByRecipe(array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            $map[(string)($row['recipe_id'] ?? '')][] = $row;
        }
        return $map;
    }

    /**
     * The id → name map of one Grocy object list (quantity units,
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
