<?php

declare(strict_types=1);

/**
 * PageController::index() hands the Vue front end its initial state:
 * the stored configuration (masked), the user's stored import queue (so
 * the grid can restore the rows they typed earlier) and the settings
 * deep link. The raw Grocy API key must never reach the state.
 */

namespace OCA\GrocyImporter\Tests\Integration;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\IUserSession;

final class PageInitialStateTest extends IntegrationTestCase {
    public function test_index_provides_initial_state(): void {
        $this->scratchUser();
        $response = $this->pageController()->index();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('main', $response->getTemplateName());

        $states = gi_initial_states();
        $this->assertSame(['config', 'queue', 'settingsUrl'], array_keys($states));
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $states['config']);
        $this->assertSame([], $states['queue']);
        $this->assertIsString($states['settingsUrl']);
    }

    public function test_queue_state_restores_stored_rows(): void {
        $this->scratchUser();
        $rows = [
            ['id' => 'uuid-0001-aaaa', 'product' => 'Mantequilla', 'quantity' => '460', 'unit' => 'gramos', 'location' => 'frigo', 'note' => 'compra 1'],
            ['id' => 'uuid-0002-bbbb', 'product' => '', 'quantity' => '2', 'unit' => '', 'location' => '', 'note' => ''],
        ];
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);

        gi_reset_initial_states();
        $this->pageController()->index();
        $this->assertSame($rows, gi_initial_states()['queue']);
    }

    public function test_raw_api_key_never_reaches_initial_state(): void {
        $user = $this->scratchUser();
        gi_config_service()->save($user->getUID(), [
            'grocy_base_url' => 'http://grocy',
            'grocy_api_key' => 'super-secret-api-key-do-not-leak',
        ]);
        gi_reset_initial_states();
        $this->pageController()->index();

        $states = gi_initial_states();
        $this->assertSame(['grocy_base_url' => 'http://grocy', 'has_api_key' => true], $states['config']);
        $blob = (string)json_encode($states);
        $this->assertStringNotContainsString(
            'super-secret-api-key-do-not-leak',
            $blob,
            'the raw API key must never reach the initial state',
        );
    }

    public function test_index_for_logged_out_user(): void {
        gi_server()->get(IUserSession::class)->logout();
        gi_reset_initial_states();
        $this->pageController()->index();
        $states = gi_initial_states();
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $states['config']);
        $this->assertSame([], $states['queue']);
    }
}
