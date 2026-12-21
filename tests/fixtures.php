<?php

declare(strict_types=1);

/**
 * Shared test fixtures, used by both the standalone runner and PHPUnit:
 *
 *  - FakeIUserConfig: an in-memory OCP\Config\IUserConfig with the full
 *    NC 32+ method set (so it works against the real interface from
 *    nextcloud/ocp as well as the minimal standalone stub), recording
 *    every call;
 *  - pipeline_fixture(): the pipeline test data (Grocy reference + queue
 *    rows, the CLI's example numbers);
 *  - queue_fixture(): queue rows in the grid's stored shape.
 *
 * The OCP\Config\IUserConfig interface comes from nextcloud/ocp when
 * composer has run (PHPUnit); for the standalone runner, the minimal
 * stub in tests/IUserConfigStub.php is loaded instead.
 */

use OCP\Config\IUserConfig;
use OCP\Config\ValueType;

if (!interface_exists(IUserConfig::class)) {
    require_once __DIR__ . '/IUserConfigStub.php';
}

final class FakeIUserConfig implements IUserConfig {
    /** @var array<string, array<string, array<string, string>>> user/app/key => value */
    public array $store = [];
    /** @var array<int, array<int, mixed>> recorded calls: [verb, userId, app, key, value?] */
    public array $calls = [];

    // --- the user-value methods the app services use ----------------------------

    public function getValueString(string $userId, string $app, string $key, string $default = '', bool $lazy = false): string {
        $this->calls[] = ['get', $userId, $app, $key, null];
        return $this->store[$userId][$app][$key] ?? (string) $default;
    }

    public function setValueString(string $userId, string $app, string $key, string $value, bool $lazy = false, int $flags = 0): bool {
        $this->calls[] = ['set', $userId, $app, $key, $value];
        $this->store[$userId][$app][$key] = $value;
        return true;
    }

    public function deleteUserConfig(string $userId, string $app, string $key): void {
        $this->calls[] = ['del', $userId, $app, $key, null];
        unset($this->store[$userId][$app][$key]);
    }

    // --- the rest of the interface: in-memory where it reads the store, no-op
    // --- elsewhere (the app services use none of these) ------------------------

    public function getUserIds(string $appId = ''): array {
        $ids = [];
        foreach ($this->store as $user => $apps) {
            if ($appId === '' || isset($apps[$appId])) {
                $ids[] = $user;
            }
        }
        return $ids;
    }

    public function getApps(string $userId): array {
        return array_keys($this->store[$userId] ?? []);
    }

    public function getKeys(string $userId, string $app): array {
        return array_keys($this->store[$userId][$app] ?? []);
    }

    public function hasKey(string $userId, string $app, string $key, ?bool $lazy = false): bool {
        return isset($this->store[$userId][$app][$key]);
    }

    public function isSensitive(string $userId, string $app, string $key, ?bool $lazy = false): bool {
        return false;
    }

    public function isIndexed(string $userId, string $app, string $key, ?bool $lazy = false): bool {
        return false;
    }

    public function isLazy(string $userId, string $app, string $key): bool {
        return false;
    }

    public function getValues(string $userId, string $app, string $prefix = '', bool $filtered = false): array {
        $values = $this->store[$userId][$app] ?? [];
        if ($prefix !== '') {
            $values = array_filter($values, static fn (string $k): bool => str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY);
        }
        return $values;
    }

    public function getAllValues(string $userId, bool $filtered = false): array {
        return $this->store[$userId] ?? [];
    }

    public function getValuesByApps(string $userId, string $key, bool $lazy = false, ?ValueType $typedAs = null): array {
        $out = [];
        foreach ($this->store[$userId] ?? [] as $app => $keys) {
            if (isset($keys[$key])) {
                $out[$app] = $keys[$key];
            }
        }
        return $out;
    }

    public function getValuesByUsers(string $app, string $key, ?ValueType $typedAs = null, ?array $userIds = null): array {
        $out = [];
        foreach ($this->store as $user => $apps) {
            if ($userIds !== null && !in_array($user, $userIds, true)) {
                continue;
            }
            if (isset($apps[$app][$key])) {
                $out[$user] = $apps[$app][$key];
            }
        }
        return $out;
    }

    public function searchUsersByValueString(string $app, string $key, string $value, bool $caseInsensitive = false): Generator {
        yield from [];
    }

    public function searchUsersByValueInt(string $app, string $key, int $value): Generator {
        yield from [];
    }

    public function searchUsersByValues(string $app, string $key, array $values): Generator {
        yield from [];
    }

    public function searchUsersByValueBool(string $app, string $key, bool $value): Generator {
        yield from [];
    }

    public function getValueInt(string $userId, string $app, string $key, int $default = 0, bool $lazy = false): int {
        $raw = $this->store[$userId][$app][$key] ?? null;
        return $raw === null ? $default : (int) $raw;
    }

    public function getValueFloat(string $userId, string $app, string $key, float $default = 0, bool $lazy = false): float {
        $raw = $this->store[$userId][$app][$key] ?? null;
        return $raw === null ? $default : (float) $raw;
    }

    public function getValueBool(string $userId, string $app, string $key, bool $default = false, bool $lazy = false): bool {
        $raw = $this->store[$userId][$app][$key] ?? null;
        return $raw === null ? $default : in_array($raw, ['1', 'true', 'on', 'yes'], true);
    }

    public function getValueArray(string $userId, string $app, string $key, array $default = [], bool $lazy = false): array {
        $raw = $this->store[$userId][$app][$key] ?? null;
        if ($raw === null) {
            return $default;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $default;
    }

    public function getValueType(string $userId, string $app, string $key, ?bool $lazy = null): ValueType {
        return ValueType::STRING;
    }

    public function getValueFlags(string $userId, string $app, string $key, bool $lazy = false): int {
        return 0;
    }

    public function setValueInt(string $userId, string $app, string $key, int $value, bool $lazy = false, int $flags = 0): bool {
        $this->calls[] = ['set', $userId, $app, $key, $value];
        $this->store[$userId][$app][$key] = (string) $value;
        return true;
    }

    public function setValueFloat(string $userId, string $app, string $key, float $value, bool $lazy = false, int $flags = 0): bool {
        $this->calls[] = ['set', $userId, $app, $key, $value];
        $this->store[$userId][$app][$key] = (string) $value;
        return true;
    }

    public function setValueBool(string $userId, string $app, string $key, bool $value, bool $lazy = false): bool {
        $this->calls[] = ['set', $userId, $app, $key, $value];
        $this->store[$userId][$app][$key] = $value ? '1' : '0';
        return true;
    }

    public function setValueArray(string $userId, string $app, string $key, array $value, bool $lazy = false, int $flags = 0): bool {
        $this->calls[] = ['set', $userId, $app, $key, $value];
        $this->store[$userId][$app][$key] = json_encode($value);
        return true;
    }

    public function updateSensitive(string $userId, string $app, string $key, bool $sensitive): bool {
        return true;
    }

    public function updateGlobalSensitive(string $app, string $key, bool $sensitive): void {
    }

    public function updateIndexed(string $userId, string $app, string $key, bool $indexed): bool {
        return true;
    }

    public function updateGlobalIndexed(string $app, string $key, bool $indexed): void {
    }

    public function updateLazy(string $userId, string $app, string $key, bool $lazy): bool {
        return true;
    }

    public function updateGlobalLazy(string $app, string $key, bool $lazy): void {
    }

    public function getDetails(string $userId, string $app, string $key): array {
        return [];
    }

    public function deleteKey(string $app, string $key): void {
        foreach (array_keys($this->store) as $user) {
            unset($this->store[$user][$app][$key]);
        }
    }

    public function deleteApp(string $app): void {
        foreach (array_keys($this->store) as $user) {
            unset($this->store[$user][$app]);
        }
    }

    public function deleteAllUserConfig(string $userId): void {
        unset($this->store[$userId]);
    }

    public function clearCache(string $userId, bool $reload = false): void {
    }

    public function clearCacheAll(): void {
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
