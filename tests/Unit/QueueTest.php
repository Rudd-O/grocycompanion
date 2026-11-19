<?php

declare(strict_types=1);

/**
 * PHPUnit port of the standalone QueueTest (same scenario function: the
 * per-user queue blob — round trips, pipeline mapping, deletion by
 * stable id, corrupt-blob tolerance, payload limits).
 */

namespace OCA\GrocyCompanion\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase {
    public function testQueue(): void {
        test_queue();
    }
}
