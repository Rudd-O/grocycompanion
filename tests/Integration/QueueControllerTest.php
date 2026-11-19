<?php

declare(strict_types=1);

/**
 * The per-user import queue over the real store: saveRows/rows round
 * trip, payload limits (not-a-list, >500 rows), replace semantics and
 * per-user isolation.
 */

namespace OCA\GrocyCompanion\Tests\Integration;

use OCP\IUserSession;

final class QueueControllerTest extends IntegrationTestCase {
    public function test_rows_empty_by_default(): void {
        $this->scratchUser();
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request());
        $response = $controller->rows();
        $this->assertSame(200, $response->getStatus());
        $this->assertSame(['rows' => []], $response->getData());
    }

    public function test_save_rows_then_rows_round_trip(): void {
        $this->scratchUser();
        $rows = [
            ['id' => 'uuid-round-1', 'product' => 'Mantequilla', 'quantity' => '460', 'unit' => 'gramos', 'location' => 'frigo', 'note' => 'compra 1'],
            ['id' => 'uuid-round-2', 'product' => '', 'quantity' => '2', 'unit' => '', 'location' => '', 'note' => ''],
        ];
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $saved = $controller->saveRows();
        $this->assertSame(200, $saved->getStatus());
        $this->assertSame(['status' => 'ok'], $saved->getData());

        gi_swap_request($controller, gi_make_request());
        $this->assertSame(['rows' => $rows], $controller->rows()->getData());
    }

    public function test_save_rows_replaces_the_previous_queue(): void {
        $this->scratchUser();
        $controller = $this->grocyController();
        $first = [['id' => 'uuid-repl-1', 'product' => 'a', 'quantity' => '1', 'unit' => '', 'location' => '', 'note' => '']];
        $second = [['id' => 'uuid-repl-2', 'product' => 'b', 'quantity' => '2', 'unit' => '', 'location' => '', 'note' => '']];
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($first)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($second)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);
        gi_swap_request($controller, gi_make_request());
        $this->assertSame(['rows' => $second], $controller->rows()->getData());
    }

    public function test_rejects_payload_that_is_not_a_list(): void {
        $this->scratchUser();
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request(['rows' => '{"not":"a list"}'], 'POST'));
        $response = $controller->saveRows();
        $this->assertSame(200, $response->getStatus());
        $data = $response->getData();
        $this->assertSame('error', $data['status']);
        $this->assertSame('The queue payload is not a JSON array of rows.', $data['message']);

        // The rejected payload must not have been stored.
        gi_swap_request($controller, gi_make_request());
        $this->assertSame(['rows' => []], $controller->rows()->getData());
    }

    public function test_rejects_queue_above_max_rows(): void {
        $this->scratchUser();
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = ['id' => 'r-' . $i, 'product' => '', 'quantity' => '', 'unit' => '', 'location' => '', 'note' => ''];
        }
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $data = $controller->saveRows()->getData();
        $this->assertSame('error', $data['status']);
        $this->assertSame('Queue too large: 501 rows (maximum 500).', $data['message']);
    }

    public function test_queue_is_per_user(): void {
        $userA = $this->scratchUser('_a');
        $controller = $this->grocyController();
        $rows = [['id' => 'uuid-peruser-1', 'product' => 'x', 'quantity' => '1', 'unit' => '', 'location' => '', 'note' => '']];
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);

        // User B sees an empty queue.
        $this->scratchUser('_b');
        gi_swap_request($controller, gi_make_request());
        $this->assertSame(['rows' => []], $controller->rows()->getData());

        // Back to A: the queue is intact.
        $session = gi_server()->get(IUserSession::class);
        $this->assertTrue($session->login($userA->getUID(), gi_scratch_password()));
        $this->assertSame(['rows' => $rows], $controller->rows()->getData());
    }
}
