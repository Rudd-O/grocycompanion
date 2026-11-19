<?php

declare(strict_types=1);

/**
 * The per-user import queue over HTTP: round trip, replace semantics,
 * and the payload limits (not-a-list, >500 rows) with their exact
 * error messages — the contract the grid's autosave depends on.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

final class QueueHttpTest extends FunctionalTestCase {
    public function test_rows_empty_by_default(): void {
        $this->setQueue([]);
        $this->assertSame([], $this->getQueue());
    }

    public function test_save_rows_then_rows_round_trip(): void {
        $rows = [
            ['id' => 'uuid-func-rt-1', 'product' => 'Butter', 'quantity' => '250', 'unit' => 'g', 'location' => 'Pantry', 'note' => 'round trip'],
            ['id' => 'uuid-func-rt-2', 'product' => '', 'quantity' => '', 'unit' => '', 'location' => '', 'note' => ''],
        ];
        $this->assertSame('ok', $this->setQueue($rows)['status']);
        $this->assertSame($rows, $this->getQueue());
    }

    public function test_save_replaces_the_previous_queue(): void {
        $this->setQueue([
            ['id' => 'uuid-func-repl-1', 'product' => 'a', 'quantity' => '1', 'unit' => '', 'location' => '', 'note' => ''],
        ]);
        $second = [
            ['id' => 'uuid-func-repl-2', 'product' => 'b', 'quantity' => '2', 'unit' => '', 'location' => '', 'note' => ''],
        ];
        $this->setQueue($second);
        $this->assertSame($second, $this->getQueue());
    }

    public function test_rejects_payload_that_is_not_a_list(): void {
        // The queue is shared per-user across test methods (all tests
        // log in as the same user) — assert "unchanged", not "empty".
        $previous = $this->getQueue();
        $resp = $this->http('POST', $this->appPath('/rows'), ['rows' => '{"not":"a list"}']);
        $this->assertSame(200, $resp['status']);
        $this->assertSame('error', $resp['json']['status']);
        $this->assertSame('The queue payload is not a JSON array of rows.', $resp['json']['message']);
        $this->assertSame($previous, $this->getQueue(), 'a rejected payload must not be stored');
    }

    public function test_rejects_queue_above_max_rows(): void {
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = ['id' => 'r-' . $i, 'product' => '', 'quantity' => '', 'unit' => '', 'location' => '', 'note' => ''];
        }
        $resp = $this->http('POST', $this->appPath('/rows'), ['rows' => json_encode($rows)]);
        $this->assertSame(200, $resp['status']);
        $this->assertSame('error', $resp['json']['status']);
        $this->assertSame('Queue too large: 501 rows (maximum 500).', $resp['json']['message']);
    }
}
