<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Controller;

use OCA\GrocyCompanion\Exception\SetupException;
use OCA\GrocyCompanion\Service\ConfigService;
use OCA\GrocyCompanion\Service\Decimal;
use OCA\GrocyCompanion\Service\GrocyClient;
use OCA\GrocyCompanion\Service\GrocyOverview;
use OCA\GrocyCompanion\Service\ImportProgress;
use OCA\GrocyCompanion\Service\MealPlan;
use OCA\GrocyCompanion\Service\ImportState;
use OCA\GrocyCompanion\Service\Importer;
use OCA\GrocyCompanion\Service\QueueService;
use OCA\GrocyCompanion\Service\RowPipeline;
use OCA\GrocyCompanion\Service\Units;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The user-facing endpoints:
 *
 *   GET  /apps/grocycompanion/preview        — on-screen dry run: shows the
 *        requests that would be sent, without writing anything
 *   POST /apps/grocycompanion/import         — performs the import into Grocy
 *        directly from Nextcloud (optionally removing the imported rows
 *        from the queue); while it runs, it publishes per-row progress for
 *        the page
 *   GET  /apps/grocycompanion/state          — cheap flag-only poll: is an
 *        import in flight? (no queue read, no Grocy call)
 *   GET  /apps/grocycompanion/progress       — live per-row progress of the
 *        import in flight (progress bar + check mark per row)
 *   GET  /apps/grocycompanion/reference      — Grocy reference data for the
 *        grid's typeahead (product names, unit names, location names)
 *   GET  /apps/grocycompanion/overview       — the overview screen's Grocy
 *        summary (product count, expired products, chores due today or
 *        past)
 *   GET  /apps/grocycompanion/product        — the product search of the
 *        overview screen (the lots of one product, or "not in stock")
 *   GET  /apps/grocycompanion/meal-plan-data — the meal plan screen's
 *        Grocy summary (per-product needs of the next 15 days + the
 *        stock breakdown of each needed product)
 *   POST /apps/grocycompanion/meal-plan/shop-missing — the meal plan
 *        screen's "To shopping list" button: the window's missing
 *        products into the Grocy shopping list (a matching entry is
 *        updated in place), the screen re-fetching its document on
 *        success
 *   GET  /apps/grocycompanion/rows           — the user's stored queue rows
 *   POST /apps/grocycompanion/rows           — replace the user's stored
 *        queue with the grid's current rows (the draft autosave)
 *
 * The preview and import answers carry the status contract documented in
 * NCSPEC.md:
 * ok / validation_failed / setup_error / import_failed / delete_failed.
 */
class GrocyController extends Controller {
    public function __construct(
        string $appName,
        private readonly ConfigService $configService,
        private readonly QueueService $queueService,
        private readonly ImportState $importState,
        private readonly IUserSession $userSession,
        IRequest $request,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function preview(): DataResponse {
        $delete = $this->request->getParam('delete_imported', false) === true
            || $this->request->getParam('delete_imported', '0') === '1';
        $result = $this->runPipeline(true, $delete);

        // Tell the front end whether a (possibly concurrent) import is in
        // flight so it can flag the plan as potentially stale and re-check
        // automatically. A preview taken mid-import would otherwise keep
        // showing rows that are about to be removed.
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId !== null) {
            $state = $this->importState->snapshot($userId);
            $result['import_in_progress'] = $state['import_in_progress'];
            $result['last_import_at'] = $state['last_import_at'];
        }
        return new DataResponse($result);
    }

    /**
     * @NoAdminRequired
     */
    public function import(): DataResponse {
        $delete = (bool)$this->request->getParam('delete_imported', false);
        $userId = $this->userSession->getUser()?->getUID();
        $start = null;
        if ($userId !== null) {
            $start = $this->importState->markImportStarted($userId);
        }
        $result = null;
        try {
            $result = $this->runPipeline(
                false,
                $delete,
                $userId !== null ? $this->progressReporter($userId) : null,
            );
            return new DataResponse($result);
        } finally {
            // Runs after every Grocy POST *and* every row removal is done —
            // and only clears the flag this import set (a concurrent import
            // keeps its own). The progress document is finished with the
            // run's final status so the page can show the outcome.
            if ($userId !== null) {
                if ($result !== null) {
                    $this->importState->markProgressFinished(
                        $userId,
                        (string)($result['status'] ?? 'setup_error'),
                        (string)($result['message'] ?? ''),
                    );
                }
                $this->importState->markImportFinished($userId, $start);
            }
        }
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function state(): DataResponse {
        // Cheap flag-only poll: the front end uses this to *wait* for an
        // in-flight import without re-reading the queue (which it would
        // still see mid-import). The queue is re-read once, by a full
        // preview, after the flag clears.
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['import_in_progress' => false, 'last_import_at' => null]);
        }
        return new DataResponse($this->importState->snapshot($userId));
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function progress(): DataResponse {
        // Live per-row progress of the import in flight: the page that
        // started the import polls this while the import request is still
        // pending and shows the rows one by one with a check mark as each
        // succeeds. No queue read, no Grocy call.
        $userId = $this->userSession->getUser()?->getUID();
        return new DataResponse([
            'progress' => $userId !== null
                ? $this->importState->progressSnapshot($userId)
                : null,
        ]);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function reference(): DataResponse {
        // The reference data the grid's typeahead needs: active product
        // names (with their default purchase unit and storage area), the
        // quantity-unit names, and the location names. Read-only — it
        // fetches from Grocy but writes nothing.
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['status' => 'setup_error', 'message' => 'No user is logged in.']);
        }
        try {
            $config = $this->configService->forUser($userId);
            if (trim($config['grocy_base_url']) === '' || trim($config['grocy_api_key']) === '') {
                return new DataResponse([
                    'status' => 'setup_error',
                    'message' => 'Configure the Grocy base URL and API key first.',
                ]);
            }
            $grocy = new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']);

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

            // unit id -> unit name (singular), for the defaults below
            $unitNames = [];
            foreach ($quantityUnits as $qu) {
                $name = trim((string)($qu['name'] ?? ''));
                if ($name !== '') {
                    $unitNames[(string)($qu['id'] ?? '')] = $name;
                }
            }

            // typeahead product list: active products with their defaults
            $productList = [];
            foreach ($products as $product) {
                $active = $product['active'] ?? 1;
                if ($active === 0 || $active === '0' || $active === false) {
                    continue;
                }
                $name = trim((string)($product['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $purchaseQuId = $product['qu_id_purchase'] ?? null;
                $productList[] = [
                    // The grid keys its per-product unit pool off this id
                    // (reference.units_by_product[productId]).
                    'id' => (string)($product['id'] ?? ''),
                    'name' => $name,
                    'default_unit' => $purchaseQuId === null ? '' : ($unitNames[(string)$purchaseQuId] ?? ''),
                    'default_location' => trim((string)($product['default_location'] ?? '')),
                ];
            }

            // typeahead unit list: every unit's name (singular + plural),
            // de-duplicated case-insensitively
            $unitList = [];
            $seenUnits = [];
            foreach ($quantityUnits as $qu) {
                foreach (['name', 'name_plural'] as $field) {
                    $name = trim((string)($qu[$field] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $key = mb_strtolower($name);
                    if (isset($seenUnits[$key])) {
                        continue;
                    }
                    $seenUnits[$key] = true;
                    $unitList[] = $name;
                }
            }

            // typeahead location list
            $locationList = [];
            $seenLocations = [];
            foreach ($locations as $location) {
                $name = trim((string)($location['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $key = mb_strtolower($name);
                if (isset($seenLocations[$key])) {
                    continue;
                }
                $seenLocations[$key] = true;
                $locationList[] = $name;
            }

            // per-product convertible unit names (for product-aware unit
            // typeahead): units that convert into the product's stock unit
            // (the resolved-conversions view carries no stock-unit column,
            // so the products' own qu_id_stock is the reference — the same
            // one the pipeline's unit resolution uses). Keyed off the
            // product list above — only products the grid shows can have a
            // pool, so no key dangles for a product it never lists (real
            // Grocies carry inactive products with conversions).
            $listedIds = [];
            foreach ($productList as $listed) {
                $listedIds[$listed['id']] = true;
            }
            $stockQuByProduct = [];
            foreach ($products as $product) {
                $id = (string)($product['id'] ?? '');
                if (!isset($listedIds[$id])) {
                    continue;
                }
                $stockQuId = $product['qu_id_stock'] ?? null;
                if ($stockQuId !== null) {
                    $stockQuByProduct[$id] = (string)$stockQuId;
                }
            }
            $unitsByProduct = [];
            foreach ($conversions as $row) {
                $productId = (string)($row['product_id'] ?? '');
                $toQuId = $row['to_qu_id'] ?? null;
                if ($productId === '' || $toQuId === null || !isset($stockQuByProduct[$productId])) {
                    continue;
                }
                if (!self::sameId($toQuId, $stockQuByProduct[$productId])) {
                    continue;
                }
                foreach (['from_qu_name', 'from_qu_name_plural'] as $field) {
                    $name = trim((string)($row[$field] ?? ''));
                    if ($name !== '') {
                        $unitsByProduct[$productId][] = $name;
                    }
                }
            }
            foreach ($unitsByProduct as &$names) {
                $names = array_values(array_unique($names));
                sort($names);
            }
            unset($names);

            return new DataResponse([
                'status' => 'ok',
                'products' => $productList,
                'units' => $unitList,
                'locations' => $locationList,
                'units_by_product' => $unitsByProduct,
            ]);
        } catch (SetupException $e) {
            return new DataResponse(['status' => 'setup_error', 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return new DataResponse([
                'status' => 'setup_error',
                'message' => 'Unexpected error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function overview(): DataResponse {
        // The overview screen's Grocy summary: how many products, which
        // of them carry stock past its best-before date, and which
        // chores are due today or in the past. Read-only — it fetches
        // from Grocy but writes nothing (GrocyOverview is pure; the
        // counting and date rules live there and in its tests).
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['status' => 'setup_error', 'message' => 'No user is logged in.']);
        }
        try {
            $config = $this->configService->forUser($userId);
            if (trim($config['grocy_base_url']) === '' || trim($config['grocy_api_key']) === '') {
                return new DataResponse([
                    'status' => 'setup_error',
                    'message' => 'Configure the Grocy base URL and API key first.',
                ]);
            }
            $grocy = new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']);

            $products = $grocy->get('objects/products', 'Grocy');
            if (!is_array($products)) {
                throw new SetupException('Grocy: /objects/products did not return a list');
            }
            // /stock: one row per stocked product, with its earliest
            // best-before date — the source of the "expired" metric.
            $stock = $grocy->get('stock', 'Grocy');
            if (!is_array($stock)) {
                throw new SetupException('Grocy: /stock did not return a list');
            }
            // /chores: one row per active chore, with
            // next_estimated_execution_time — the due time Grocy itself
            // computed (schedule + last tracked time + reschedules).
            $chores = $grocy->get('chores', 'Grocy');
            if (!is_array($chores)) {
                throw new SetupException('Grocy: /chores did not return a list');
            }
            $quantityUnits = $grocy->get('objects/quantity_units', 'Grocy');
            if (!is_array($quantityUnits)) {
                throw new SetupException('Grocy: /objects/quantity_units did not return a list');
            }

            $today = date('Y-m-d');
            $overview = GrocyOverview::summarize(
                $products,
                $stock,
                $chores,
                $quantityUnits,
                $today,
            );
            return new DataResponse([
                'status' => 'ok',
                'today' => $today,
                'units' => Units::forms(
                    $quantityUnits,
                    array_column($overview['expired_products']['items'], 'unit')
                ),
                'overview' => $overview,
            ]);
        } catch (SetupException $e) {
            return new DataResponse(['status' => 'setup_error', 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return new DataResponse([
                'status' => 'setup_error',
                'message' => 'Unexpected error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function product(): DataResponse {
        // The overview screen's product search: the lots of one product
        // (amount + stock unit, location, purchase date, best-before
        // date), or the "not in stock" state, or product null when no
        // such product exists. Read-only — the lot rules live in
        // GrocyOverview.
        $name = trim((string)$this->request->getParam('name', ''));
        if ($name === '') {
            return new DataResponse(['status' => 'setup_error', 'message' => 'Product name is required.']);
        }
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['status' => 'setup_error', 'message' => 'No user is logged in.']);
        }
        try {
            $config = $this->configService->forUser($userId);
            if (trim($config['grocy_base_url']) === '' || trim($config['grocy_api_key']) === '') {
                return new DataResponse([
                    'status' => 'setup_error',
                    'message' => 'Configure the Grocy base URL and API key first.',
                ]);
            }
            $grocy = new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']);

            $products = $grocy->get('objects/products', 'Grocy');
            if (!is_array($products)) {
                throw new SetupException('Grocy: /objects/products did not return a list');
            }

            // The product id (the name match is the pure
            // GrocyOverview::productLots rule; it is only resolved here
            // so the entries fetch can target one product).
            $productId = null;
            foreach ($products as $candidate) {
                if (GrocyOverview::isActiveForSearch($candidate, $name)) {
                    $productId = (string)($candidate['id'] ?? '');
                    break;
                }
            }
            if ($productId === null) {
                return new DataResponse(['status' => 'ok', 'units' => [], 'product' => null]);
            }

            // /stock/products/{id}/entries: the product's lots (the
            // stock table only holds remaining amounts).
            $entries = $grocy->get("stock/products/$productId/entries", 'Grocy');
            if (!is_array($entries)) {
                throw new SetupException('Grocy: /stock/products/' . $productId . '/entries did not return a list');
            }
            $quantityUnits = $grocy->get('objects/quantity_units', 'Grocy');
            if (!is_array($quantityUnits)) {
                throw new SetupException('Grocy: /objects/quantity_units did not return a list');
            }
            $locations = $grocy->get('objects/locations', 'Grocy');
            if (!is_array($locations)) {
                throw new SetupException('Grocy: /objects/locations did not return a list');
            }

            $product = GrocyOverview::productLots($products, $entries, $quantityUnits, $locations, $name);
            return new DataResponse([
                'status' => 'ok',
                'units' => Units::forms($quantityUnits, $product === null ? [] : [$product['stock_unit']]),
                'product' => $product,
            ]);
        } catch (SetupException $e) {
            return new DataResponse(['status' => 'setup_error', 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return new DataResponse([
                'status' => 'setup_error',
                'message' => 'Unexpected error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function mealPlan(): DataResponse {
        // The meal plan screen's Grocy summary: what the next 15 days
        // (today through +14) require per product — direct product
        // entries plus recipe entries expanded to their positions —
        // with each product's current stock breakdown (the shopping
        // view: needed, available, short). Read-only; the window,
        // exclusion and expansion rules live in the pure MealPlan
        // service (and its tests).
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['status' => 'setup_error', 'message' => 'No user is logged in.']);
        }
        try {
            $config = $this->configService->forUser($userId);
            if (trim($config['grocy_base_url']) === '' || trim($config['grocy_api_key']) === '') {
                return new DataResponse([
                    'status' => 'setup_error',
                    'message' => 'Configure the Grocy base URL and API key first.',
                ]);
            }
            $grocy = new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']);

            $mealPlan = $grocy->get('objects/meal_plan', 'Grocy');
            if (!is_array($mealPlan)) {
                throw new SetupException('Grocy: /objects/meal_plan did not return a list');
            }
            $recipes = $grocy->get('objects/recipes', 'Grocy');
            if (!is_array($recipes)) {
                throw new SetupException('Grocy: /objects/recipes did not return a list');
            }
            $recipePositions = $grocy->get('objects/recipes_pos', 'Grocy');
            if (!is_array($recipePositions)) {
                throw new SetupException('Grocy: /objects/recipes_pos did not return a list');
            }
            $recipeNestings = $grocy->get('objects/recipes_nestings', 'Grocy');
            if (!is_array($recipeNestings)) {
                throw new SetupException('Grocy: /objects/recipes_nestings did not return a list');
            }
            $products = $grocy->get('objects/products', 'Grocy');
            if (!is_array($products)) {
                throw new SetupException('Grocy: /objects/products did not return a list');
            }
            $quantityUnits = $grocy->get('objects/quantity_units', 'Grocy');
            if (!is_array($quantityUnits)) {
                throw new SetupException('Grocy: /objects/quantity_units did not return a list');
            }
            $locations = $grocy->get('objects/locations', 'Grocy');
            if (!is_array($locations)) {
                throw new SetupException('Grocy: /objects/locations did not return a list');
            }
            $shopping = $grocy->get('objects/shopping_list', 'Grocy');
            if (!is_array($shopping)) {
                throw new SetupException('Grocy: /objects/shopping_list did not return a list');
            }
            $shoppingLists = $grocy->get('objects/shopping_lists', 'Grocy');
            if (!is_array($shoppingLists)) {
                throw new SetupException('Grocy: /objects/shopping_lists did not return a list');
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

            // The instance's decimal places for stock amounts (the same
            // preference the import pipeline reads; Grocy answers its
            // built-in default when the setting is absent, and an
            // endpoint-less instance degrades to that default).
            $amountDecimals = RowPipeline::DEFAULT_AMOUNT_DECIMALS;
            try {
                $setting = $grocy->get('user/settings/stock_decimal_places_amounts', 'Grocy');
                $rawValue = is_array($setting) ? ($setting['value'] ?? RowPipeline::DEFAULT_AMOUNT_DECIMALS) : RowPipeline::DEFAULT_AMOUNT_DECIMALS;
                $amountDecimals = (int)Decimal::toDecimalString($rawValue);
            } catch (SetupException $e) {
                if (!(str_contains($e->getMessage(), 'HTTP 404') || str_contains($e->getMessage(), 'HTTP 400'))) {
                    throw $e; // unreachable / rejected: a real setup error
                }
            } catch (\InvalidArgumentException $e) {
                throw new SetupException(sprintf('Grocy: stock_decimal_places_amounts is not a number: %s', $e->getMessage()));
            }

            $today = date('Y-m-d');
            $plan = MealPlan::summarize(
                $mealPlan,
                $recipes,
                $recipePositions,
                $recipeNestings,
                $products,
                $quantityUnits,
                $conversions,
                $today,
                $amountDecimals,
            );

            // The stock side, only for the products the window actually
            // needs (the same per-product endpoint the product search
            // uses, with the sub products' lots included — the
            // screen's "have" counts them toward the parent's stock,
            // as Grocy's own stock check does). The shopping side is
            // the instance's whole shopping list (all lists), fetched
            // once.
            $entries = [];
            foreach (array_unique(array_column($plan['products'], 'id')) as $productId) {
                $lots = $grocy->get("stock/products/$productId/entries?include_sub_products=true", 'Grocy');
                if (!is_array($lots)) {
                    throw new SetupException('Grocy: /stock/products/' . $productId . '/entries did not return a list');
                }
                $entries[$productId] = $lots;
            }

            $plan = MealPlan::attachLots(
                $plan,
                $entries,
                $shopping,
                $shoppingLists,
                $products,
                $quantityUnits,
                $locations,
                $conversions,
                $amountDecimals,
            );
            return new DataResponse([
                'status' => 'ok',
                'today' => $today,
                'window_end' => $plan['window_end'],
                'meal_plan' => $plan,
            ]);
        } catch (SetupException $e) {
            return new DataResponse(['status' => 'setup_error', 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return new DataResponse([
                'status' => 'setup_error',
                'message' => 'Unexpected error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function shopMissingPreview(): DataResponse {
        // The meal plan screen's "To shopping list" button opens the
        // preview: what the button would write — the entries to add,
        // the entries it would amend in place, and the groups a
        // checked-off entry already covers — computed from a fresh
        // Grocy fetch at click time. Nothing is written.
        return $this->shopMissingResponse(true);
    }

    /**
     * @NoAdminRequired
     */
    public function shopMissing(): DataResponse {
        // The preview's confirmation: the same computation, fresh — a
        // shopping list that moved between the preview and the
        // confirmation is updated in place, never duplicated into.
        return $this->shopMissingResponse(false);
    }

    /**
     * The "To shopping list" flow behind both routes: the fresh fetch,
     * the pure `MealPlan::shoppingEntries()` computation, and — for
     * the confirmation — the writes into the shopping list with the
     * smallest id (Grocy's default). The preview answers with the
     * entries (what each row of the confirmation table shows); the
     * confirmation writes the adds and the updates — a group a
     * checked-off entry covers is skipped, the entry never amended —
     * and answers with the counts.
     */
    private function shopMissingResponse(bool $preview): DataResponse {
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['status' => 'setup_error', 'message' => 'No user is logged in.']);
        }
        try {
            $config = $this->configService->forUser($userId);
            if (trim($config['grocy_base_url']) === '' || trim($config['grocy_api_key']) === '') {
                return new DataResponse([
                    'status' => 'setup_error',
                    'message' => 'Configure the Grocy base URL and API key first.',
                ]);
            }
            $grocy = new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']);

            // The target list: the shopping list with the smallest id
            // (Grocy's default).
            $shoppingLists = $grocy->get('objects/shopping_lists', 'Grocy');
            if (!is_array($shoppingLists)) {
                throw new SetupException('Grocy: /objects/shopping_lists did not return a list');
            }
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
            if ($listId === null) {
                throw new SetupException('Grocy has no shopping list — create one in Grocy first');
            }

            // The fresh fetch — the same entities the screen's document
            // is built from.
            $mealPlan = $grocy->get('objects/meal_plan', 'Grocy');
            if (!is_array($mealPlan)) {
                throw new SetupException('Grocy: /objects/meal_plan did not return a list');
            }
            $recipes = $grocy->get('objects/recipes', 'Grocy');
            if (!is_array($recipes)) {
                throw new SetupException('Grocy: /objects/recipes did not return a list');
            }
            $recipePositions = $grocy->get('objects/recipes_pos', 'Grocy');
            if (!is_array($recipePositions)) {
                throw new SetupException('Grocy: /objects/recipes_pos did not return a list');
            }
            $recipeNestings = $grocy->get('objects/recipes_nestings', 'Grocy');
            if (!is_array($recipeNestings)) {
                throw new SetupException('Grocy: /objects/recipes_nestings did not return a list');
            }
            $products = $grocy->get('objects/products', 'Grocy');
            if (!is_array($products)) {
                throw new SetupException('Grocy: /objects/products did not return a list');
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

            // The instance's decimal places for stock amounts (the same
            // preference the screen's document reads).
            $amountDecimals = RowPipeline::DEFAULT_AMOUNT_DECIMALS;
            try {
                $setting = $grocy->get('user/settings/stock_decimal_places_amounts', 'Grocy');
                $rawValue = is_array($setting) ? ($setting['value'] ?? RowPipeline::DEFAULT_AMOUNT_DECIMALS) : RowPipeline::DEFAULT_AMOUNT_DECIMALS;
                $amountDecimals = (int)Decimal::toDecimalString($rawValue);
            } catch (SetupException $e) {
                if (!(str_contains($e->getMessage(), 'HTTP 404') || str_contains($e->getMessage(), 'HTTP 400'))) {
                    throw $e; // unreachable / rejected: a real setup error
                }
            } catch (\InvalidArgumentException $e) {
                throw new SetupException(sprintf('Grocy: stock_decimal_places_amounts is not a number: %s', $e->getMessage()));
            }

            $today = date('Y-m-d');
            $summary = MealPlan::summarize(
                $mealPlan,
                $recipes,
                $recipePositions,
                $recipeNestings,
                $products,
                $quantityUnits,
                $conversions,
                $today,
                $amountDecimals,
            );
            // The stock fetches cover the window's needs plus every
            // product with a non-zero min_stock_amount — a min-only
            // product's stock (its own lots and its active direct sub
            // products' lots, as the entries endpoint answers them)
            // decides whether it tops up at all. The walk itself skips
            // inactive products (as Grocy's stock overview does); their
            // fetched stock goes unused — the fetch set never being
            // narrower than the walk.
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
            $entries = [];
            foreach ($stockIds as $productId) {
                $lots = $grocy->get("stock/products/$productId/entries?include_sub_products=true", 'Grocy');
                if (!is_array($lots)) {
                    throw new SetupException('Grocy: /stock/products/' . $productId . '/entries did not return a list');
                }
                $entries[$productId] = $lots;
            }

            // The target list's current entries — the in-place update's
            // match candidates (the whole shopping list is fetched once,
            // as the screen's document does, and filtered here).
            $shopping = $grocy->get('objects/shopping_list', 'Grocy');
            if (!is_array($shopping)) {
                throw new SetupException('Grocy: /objects/shopping_list did not return a list');
            }
            $listEntries = [];
            foreach ($shopping as $row) {
                if ((int)($row['shopping_list_id'] ?? 0) === $listId) {
                    $listEntries[] = $row;
                }
            }

            $additions = MealPlan::shoppingEntries(
                $mealPlan,
                $recipes,
                $recipePositions,
                $recipeNestings,
                $products,
                $quantityUnits,
                $conversions,
                $entries,
                $listEntries,
                $today,
                $amountDecimals,
            );

            // The preview's rows: what each group does, with the names
            // the confirmation table shows — the product's name, the
            // display unit's forms, and the amount an update would
            // replace (the entry it amends' current amount).
            $productsById = [];
            foreach ($products as $product) {
                $productsById[(string)($product['id'] ?? '')] = $product;
            }
            $unitForms = [];
            foreach ($quantityUnits as $unit) {
                $name = trim((string)($unit['name'] ?? ''));
                $plural = trim((string)($unit['name_plural'] ?? ''));
                $unitForms[(string)($unit['id'] ?? '')] = [$name, $plural !== '' ? $plural : $name];
            }
            $listAmounts = [];
            foreach ($listEntries as $row) {
                $listAmounts[(string)($row['id'] ?? '')] = (string)($row['amount'] ?? '');
            }
            $entries = [];
            foreach ($additions as $addition) {
                $entries[] = [
                    'action' => (string)$addition['action'],
                    'product_id' => (string)$addition['product_id'],
                    'product_name' => (string)($productsById[(string)$addition['product_id']]['name'] ?? ''),
                    'amount' => (string)$addition['amount'],
                    'covered' => (string)$addition['covered'],
                    'current_amount' => $addition['update_id'] !== null
                        ? ($listAmounts[(string)$addition['update_id']] ?? null)
                        : null,
                    'update_id' => $addition['update_id'],
                    'unit' => $unitForms[(string)$addition['qu_id']][0] ?? '',
                    'unit_plural' => $unitForms[(string)$addition['qu_id']][1] ?? '',
                    'note' => (string)$addition['note'],
                ];
            }
            if ($preview) {
                return new DataResponse([
                    'status' => 'ok',
                    'list' => $listName,
                    'entries' => $entries,
                ]);
            }

            // The confirmation: the adds and the updates; a group a
            // checked-off entry covers is skipped (the entry is never
            // amended).
            $added = 0;
            $updated = 0;
            $skipped = 0;
            foreach ($additions as $addition) {
                if ($addition['action'] === 'skip') {
                    $skipped++;
                    continue;
                }
                $amount = Decimal::toJsonLiteral((string)$addition['amount']);
                $updateId = $addition['update_id'];
                if ($updateId !== null) {
                    // In place: the amount only (the entry's display
                    // unit and done state stay).
                    ['status' => $status, 'body' => $body] = $grocy->put(
                        'objects/shopping_list/' . $updateId,
                        sprintf('{"amount": %s}', $amount),
                    );
                    if ($status >= 200 && $status < 300) {
                        $updated++;
                        continue;
                    }
                    throw new SetupException(sprintf(
                        'Grocy: PUT objects/shopping_list/%s returned HTTP %d: %s',
                        $updateId,
                        $status,
                        mb_substr((string)$body, 0, 200),
                    ));
                }
                // New: the amount in the display unit the addition
                // writes (converted from the stock unit when that
                // unit differs and a resolved conversion exists), the
                // display unit itself, the note, in the target list.
                $quId = (int)$addition['qu_id'];
                $quPart = $quId > 0 ? sprintf('"qu_id": %d, ', $quId) : '';
                ['status' => $status, 'body' => $body] = $grocy->post(
                    'objects/shopping_list',
                    sprintf(
                        '{"product_id": %d, "amount": %s, %s"note": %s, "shopping_list_id": %d}',
                        (int)$addition['product_id'],
                        $amount,
                        $quPart,
                        json_encode((string)$addition['note'], JSON_UNESCAPED_UNICODE),
                        $listId,
                    ),
                );
                if ($status >= 200 && $status < 300) {
                    $added++;
                    continue;
                }
                throw new SetupException(sprintf(
                    'Grocy: POST objects/shopping_list returned HTTP %d: %s',
                    $status,
                    mb_substr((string)$body, 0, 200),
                ));
            }

            return new DataResponse([
                'status' => 'ok',
                'added' => $added,
                'updated' => $updated,
                'skipped' => $skipped,
                'list' => $listName,
            ]);
        } catch (SetupException $e) {
            return new DataResponse(['status' => 'setup_error', 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return new DataResponse([
                'status' => 'setup_error',
                'message' => 'Unexpected error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function rows(): DataResponse {
        // The user's stored queue rows (plain objects, one per grid row) —
        // used to refresh the grid, e.g. after an import removed rows.
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['rows' => []]);
        }
        return new DataResponse(['rows' => $this->queueService->plainRows($userId)]);
    }

    /**
     * @NoAdminRequired
     */
    public function saveRows(): DataResponse {
        // The grid's autosave: replace the user's stored queue with the
        // grid's current rows (a JSON array in the request body).
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return new DataResponse(['status' => 'error', 'message' => 'No user is logged in.']);
        }
        $raw = (string)$this->request->getParam('rows', '');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return new DataResponse([
                'status' => 'error',
                'message' => 'The queue payload is not a JSON array of rows.',
            ]);
        }
        try {
            $this->queueService->save($userId, $decoded);
        } catch (SetupException $e) {
            return new DataResponse(['status' => 'error', 'message' => $e->getMessage()]);
        }
        return new DataResponse(['status' => 'ok']);
    }

    /**
     * Progress reporter for one user: the execution loop calls it on
     * every per-row state change; it lands in the user's progress
     * document that GET /progress serves.
     */
    private function progressReporter(string $userId): ImportProgress {
        $state = $this->importState;
        return new class($userId, $state) implements ImportProgress {
            public function __construct(
                private string $userId,
                private ImportState $state,
            ) {
            }

            public function started(array $items): void {
                $this->state->markProgressStarted($this->userId, $items);
            }

            public function item(string $rowId, string $state, ?string $message = null): void {
                $this->state->markProgressItem($this->userId, $rowId, $state, $message);
            }
        };
    }

    /**
     * Build the pipeline from the logged-in user's configuration and queue
     * and run it. All failures are mapped into the JSON status contract —
     * the HTTP status stays 200 so the front end can render the detail.
     *
     * @return array<string, mixed>
     */
    private function runPipeline(bool $dryRun, bool $deleteImported, ?ImportProgress $progress = null): array {
        $userId = $this->userSession->getUser()?->getUID();
        if ($userId === null) {
            return ['status' => 'setup_error', 'message' => 'No user is logged in.'];
        }
        try {
            $config = $this->configService->forUser($userId);
            $importer = new Importer($config);
            $grocy = new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']);

            // The queue is the user's own rows (per-user JSON blob): map
            // them to the pipeline's shape and apply the fill-down rule
            // (NCSPEC.md §5) before validation.
            $rows = RowPipeline::fillDown($this->queueService->rows($userId));
            if ($dryRun) {
                return $importer->preview($rows, $grocy, $deleteImported);
            }
            $queue = $this->queueService;
            $delete = static function (string $rowId) use ($queue, $userId): void {
                $queue->delete($userId, [$rowId]);
            };
            return $importer->run($rows, $grocy, $deleteImported, $progress, $delete);
        } catch (SetupException $e) {
            return ['status' => 'setup_error', 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            return [
                'status' => 'setup_error',
                'message' => 'Unexpected error: ' . $e->getMessage(),
            ];
        }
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
}
