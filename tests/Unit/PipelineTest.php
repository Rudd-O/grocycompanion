<?php

declare(strict_types=1);

/**
 * PHPUnit port of the standalone PipelineTest (same scenario function:
 * fill-down, validation, unit/location resolution, note uniqueness,
 * request plan, the Importer's plan/execute/progress behaviour).
 */

namespace OCA\GrocyCompanion\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PipelineTest extends TestCase {
    public function testPipeline(): void {
        test_pipeline();
    }
}
