<?php

declare(strict_types=1);

/**
 * Shared test fixtures, used by both the standalone runner and PHPUnit:
 *
 *  - FakeIConfig: an in-memory OCP\IConfig with the full v30–v35 method
 *    set (so it works against the real interface from nextcloud/ocp as
 *    well as the minimal standalone stub), recording every call;
 *  - pipeline_fixture(): the pipeline test data (Grocy reference + queue
 *    rows, the CLI's example numbers);
 *  - queue_fixture(): queue rows in the grid's stored shape.
 *
 * The OCP\IConfig interface comes from nextcloud/ocp when composer has
 * run (PHPUnit); for the standalone runner, the minimal stub in
 * tests/IConfigStub.php is loaded instead.
 */

use OCP\IConfig;

if (!interface_exists(IConfig::class)) {
    require_once __DIR__ . '/IConfigStub.php';
}

final class FakeIConfig implements IConfig {
    /** @var array<string, array<string, array<string, string>>> user/app/key => value */
    public array $store = [];
    /** @var array<int, array<int, mixed>> recorded calls: [verb, userId, appName, key, value?] */
    public array $calls = [];

    // --- user values (what the app services use) --------------------------------

    public function setUserValue($userId, $appName, $key, $value, $preCondition = null): void {
        $this->calls[] = ['set', $userId, $appName, $key, $value];
        $this->store[$userId][$appName][$key] = (string) $value;
    }

    public function getUserValue($userId, $appName, $key, $default = ''): string {
        $this->calls[] = ['get', $userId, $appName, $key, null];
        return $this->store[$userId][$appName][$key] ?? (string) $default;
    }

    public function deleteUserValue($userId, $appName, $key): void {
        $this->calls[] = ['del', $userId, $appName, $key, null];
        unset($this->store[$userId][$appName][$key]);
    }

    // --- the rest of the interface: no-op recording --------------------------------

    public function setSystemValues(array $configs): void {
        $this->calls[] = ['setSystemValues', null, null, null, $configs];
    }

    public function setSystemValue($key, $value): void {
        $this->calls[] = ['setSystemValue', null, null, $key, $value];
    }

    public function getSystemValue($key, $default = '') {
        return $default;
    }

    public function getSystemValueBool(string $key, bool $default = false): bool {
        return $default;
    }

    public function getSystemValueInt(string $key, int $default = 0): int {
        return $default;
    }

    public function getSystemValueString(string $key, string $default = ''): string {
        return $default;
    }

    public function getFilteredSystemValue($key, $default = '') {
        return $default;
    }

    public function deleteSystemValue($key): void {
    }

    public function getAppKeys($appName): array {
        return [];
    }

    public function setAppValue($appName, $key, $value): void {
    }

    public function getAppValue($appName, $key, $default = ''): string {
        return (string) $default;
    }

    public function deleteAppValue($appName, $key): void {
    }

    public function deleteAppValues($appName): void {
    }

    public function getUserValueForUsers($appName, $key, $userIds): array {
        return [];
    }

    public function getUserKeys($userId, $appName): array {
        return array_keys($this->store[$userId][$appName] ?? []);
    }

    public function getAllUserValues(string $userId): array {
        return $this->store[$userId] ?? [];
    }

    public function deleteAllUserValues($userId): void {
        unset($this->store[$userId]);
    }

    public function deleteAppFromAllUsers($appName): void {
        foreach ($this->store as $user => $apps) {
            unset($this->store[$user][$appName]);
        }
    }

    public function getUsersForUserValue($appName, $key, $value): array {
        return [];
    }
}

function pipeline_fixture(): array {
    $products = [
        ['id' => '1', 'name' => 'Mantequilla', 'active' => '1', 'no_own_stock' => '0', 'qu_id_stock' => '2', 'default_stock_label_type' => '0'],
        ['id' => '2', 'name' => 'Harina', 'active' => '1', 'no_own_stock' => '0', 'qu_id_stock' => '1', 'default_stock_label_type' => '1'],
        ['id' => '3', 'name' => 'Producto inactivo', 'active' => '0', 'no_own_stock' => '0', 'qu_id_stock' => '2', 'default_stock_label_type' => '0'],
        ['id' => '4', 'name' => 'Subproducto', 'active' => '1', 'no_own_stock' => '1', 'qu_id_stock' => '2', 'default_stock_label_type' => '0'],
        ['id' => '5', 'name' => 'Azúcar', 'active' => '1', 'no_own_stock' => '0', 'qu_id_stock' => '3', 'default_stock_label_type' => '0'],
        ['id' => '6', 'name' => 'Producto ambiguo', 'active' => '1', 'no_own_stock' => '0', 'qu_id_stock' => '2', 'default_stock_label_type' => '0'],
    ];

    $locations = [
        ['id' => '1', 'name' => 'Frigo principal'],
        ['id' => '2', 'name' => 'Frigo 2'],
        ['id' => '3', 'name' => 'Bodega'],
        ['id' => '4', 'name' => 'Cámara fría'],
    ];

    $quantityUnits = [
        ['id' => '1', 'name' => 'kilogramo'],
        ['id' => '2', 'name' => 'gramo'],
        ['id' => '3', 'name' => 'unidad'],
        ['id' => '6', 'name' => 'caja A'],
        ['id' => '7', 'name' => 'caja B'],
    ];

    $conversions = [
        // Mantequilla: stock unit g
        ['product_id' => '1', 'from_qu_id' => '2', 'to_qu_id' => '2', 'from_qu_name' => 'gramo', 'from_qu_name_plural' => 'gramos', 'factor' => '1'],
        ['product_id' => '1', 'from_qu_id' => '1', 'to_qu_id' => '2', 'from_qu_name' => 'kilogramo', 'from_qu_name_plural' => 'kilogramos', 'factor' => '1000'],
        // Harina: stock unit kg; bolsa = 350 g = 0.35 kg
        ['product_id' => '2', 'from_qu_id' => '8', 'to_qu_id' => '1', 'from_qu_name' => 'bolsa', 'from_qu_name_plural' => 'bolsas', 'factor' => '0.35'],
        ['product_id' => '2', 'from_qu_id' => '2', 'to_qu_id' => '1', 'from_qu_name' => 'gramo', 'from_qu_name_plural' => 'gramos', 'factor' => '0.001'],
        // Azúcar: stock unit u; pieza/piezas
        ['product_id' => '5', 'from_qu_id' => '9', 'to_qu_id' => '3', 'from_qu_name' => 'pieza', 'from_qu_name_plural' => 'piezas', 'factor' => '1'],
        // Producto ambiguo: two different units named "caja", conflicting factors
        ['product_id' => '6', 'from_qu_id' => '6', 'to_qu_id' => '2', 'from_qu_name' => 'caja', 'from_qu_name_plural' => 'cajas', 'factor' => '200'],
        ['product_id' => '6', 'from_qu_id' => '7', 'to_qu_id' => '2', 'from_qu_name' => 'caja', 'from_qu_name_plural' => 'cajas', 'factor' => '250'],
    ];

    $rows = [
        // row 10: complete
        ['id' => '10', 'cells' => [
            \OCA\GrocyCompanion\Service\RowPipeline::COL_PRODUCT => 'Mantequilla',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_QUANTITY => '460',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_UNIT => 'gramos',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_LOCATION => 'frigo principal',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_NOTE => 'compra 1',
        ]],
        // row 11: only the quantity — product/unit/location filled down
        ['id' => '11', 'cells' => [
            \OCA\GrocyCompanion\Service\RowPipeline::COL_QUANTITY => '2',
        ]],
        // row 12: completely empty — must be skipped
        ['id' => '12', 'cells' => []],
        // row 13: Harina, 2.94 bolsas (2.94 x 350 g = 1029 g = 1.029 kg)
        ['id' => '13', 'cells' => [
            \OCA\GrocyCompanion\Service\RowPipeline::COL_PRODUCT => 'Harina',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_QUANTITY => '2.94',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_UNIT => 'bolsa',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_LOCATION => 'bodega',
        ]],
        // row 14: decimal comma quantity
        ['id' => '14', 'cells' => [
            \OCA\GrocyCompanion\Service\RowPipeline::COL_PRODUCT => 'Mantequilla',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_QUANTITY => '460,00',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_UNIT => 'gramos',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_LOCATION => 'frigo principal',
        ]],
        // row 15: exact duplicate of row 10 (same product, location, note)
        // to exercise note dedup
        ['id' => '15', 'cells' => [
            \OCA\GrocyCompanion\Service\RowPipeline::COL_PRODUCT => 'Mantequilla',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_QUANTITY => '460',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_UNIT => 'gramos',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_LOCATION => 'frigo principal',
            \OCA\GrocyCompanion\Service\RowPipeline::COL_NOTE => 'compra 1',
        ]],
    ];

    return ['rows' => $rows, 'reference' => [
        'products' => $products,
        'locations' => $locations,
        'quantity_units' => $quantityUnits,
        'conversions' => $conversions,
        'amount_decimals' => 4,
    ]];
}

function queue_fixture(): array {
    return [
        ['id' => 'uuid-1', 'product' => 'Mantequilla', 'quantity' => '460', 'unit' => 'gramos', 'location' => 'frigo', 'note' => 'compra 1'],
        ['id' => 'uuid-2', 'product' => '', 'quantity' => '2', 'unit' => '', 'location' => '', 'note' => ''],
    ];
}
