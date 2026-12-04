<?php

declare(strict_types=1);

/**
 * PHPUnit port of the standalone MealPlanTest (same scenario function —
 * the t_* helpers in tests/bootstrap.php dispatch to PHPUnit's
 * assertions when run under PHPUnit, so this runs the identical code).
 */

namespace OCA\GrocyCompanion\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class MealPlanTest extends TestCase {
    public function testMealPlan(): void {
        test_meal_plan();
    }
}
