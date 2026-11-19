<?php

declare(strict_types=1);

/**
 * PHPUnit port of the standalone ConfigTest (same scenario functions:
 * ConfigService against the IConfig v30–v35 contract, and the ImportState
 * in-flight marker + per-row progress document).
 */

namespace OCA\GrocyCompanion\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase {
    public function testConfig(): void {
        test_config();
    }

    public function testImportState(): void {
        test_import_state();
    }
}
