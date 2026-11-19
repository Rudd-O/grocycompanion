<?php

declare(strict_types=1);

/**
 * PHPUnit port of the standalone ExactJsonTest (same scenario function).
 */

namespace OCA\GrocyCompanion\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ExactJsonTest extends TestCase {
    public function testExactJson(): void {
        test_exact_json();
    }
}
