<?php

declare(strict_types=1);

/**
 * PageController hands the Vue front end its initial state on all
 * three screens: which screen the route is ('view'), the stored
 * configuration (masked), the sidebar link URLs, and — for Bulk import
 * only — the user's stored import queue (so the grid can restore the
 * rows they typed earlier). The raw Grocy API key must never reach the
 * state.
 */

namespace OCA\GrocyCompanion\Tests\Integration;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\IUserSession;

final class PageInitialStateTest extends IntegrationTestCase {
    public function test_index_provides_overview_initial_state(): void {
        $this->scratchUser();
        $response = $this->pageController()->index();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('main', $response->getTemplateName());

        $states = gi_initial_states();
        $this->assertSame(['view', 'config', 'navUrls', 'settingsUrl'], array_keys($states));
        $this->assertSame('overview', $states['view']);
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $states['config']);
        // The Overview screen does not restore a queue: the key is absent.
        $this->assertArrayNotHasKey('queue', $states);
        // The sidebar links point at the two screens' routes.
        $this->assertArrayHasKey('overview', $states['navUrls']);
        $this->assertArrayHasKey('import', $states['navUrls']);
        $this->assertStringContainsString('/apps/grocycompanion/bulk-import', (string)$states['navUrls']['import']);
        $this->assertIsString($states['settingsUrl']);
    }

    public function test_meal_plan_provides_meal_plan_initial_state(): void {
        $this->scratchUser();
        $response = $this->pageController()->mealPlan();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('main', $response->getTemplateName());

        $states = gi_initial_states();
        $this->assertSame(['view', 'config', 'navUrls', 'settingsUrl'], array_keys($states));
        $this->assertSame('meal_plan', $states['view']);
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $states['config']);
        // The Meal plan screen does not restore a queue: the key is absent.
        $this->assertArrayNotHasKey('queue', $states);
        // The sidebar links point at all three screens' routes.
        $this->assertArrayHasKey('overview', $states['navUrls']);
        $this->assertArrayHasKey('mealPlan', $states['navUrls']);
        $this->assertArrayHasKey('import', $states['navUrls']);
        $this->assertStringContainsString('/apps/grocycompanion/meal-plan', (string)$states['navUrls']['mealPlan']);
        $this->assertIsString($states['settingsUrl']);
    }

    public function test_bulk_import_provides_import_initial_state(): void {
        $this->scratchUser();
        $response = $this->pageController()->bulkImport();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('main', $response->getTemplateName());

        $states = gi_initial_states();
        $this->assertSame(['view', 'config', 'queue', 'navUrls', 'settingsUrl'], array_keys($states));
        $this->assertSame('import', $states['view']);
        $this->assertSame([], $states['queue']);
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $states['config']);
        $this->assertArrayHasKey('overview', $states['navUrls']);
        $this->assertArrayHasKey('import', $states['navUrls']);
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
        $this->pageController()->bulkImport();
        $this->assertSame($rows, gi_initial_states()['queue']);
    }

    public function test_index_does_not_restore_stored_rows(): void {
        $this->scratchUser();
        $rows = [
            ['id' => 'uuid-0003-cccc', 'product' => 'Milk', 'quantity' => '1', 'unit' => 'l', 'location' => '', 'note' => ''],
        ];
        $controller = $this->grocyController();
        gi_swap_request($controller, gi_make_request(['rows' => json_encode($rows)], 'POST'));
        $this->assertSame('ok', $controller->saveRows()->getData()['status']);

        gi_reset_initial_states();
        $this->pageController()->index();
        $this->assertArrayNotHasKey('queue', gi_initial_states());
    }

    public function test_raw_api_key_never_reaches_initial_state(): void {
        $user = $this->scratchUser();
        gi_config_service()->save($user->getUID(), [
            'grocy_base_url' => 'http://grocy',
            'grocy_api_key' => 'super-secret-api-key-do-not-leak',
        ]);
        gi_reset_initial_states();
        $this->pageController()->bulkImport();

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
        $this->assertSame('overview', $states['view']);
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $states['config']);
        $this->assertArrayNotHasKey('queue', $states);
    }
}
