<?php

declare(strict_types=1);

/**
 * SettingsController read/write against the real IUserConfig store:
 * round trip, key masking, "empty key keeps the stored one" semantics,
 * per-user isolation, legacy (Tables-era) key cleanup, logged-out.
 */

namespace OCA\GrocyCompanion\Tests\Integration;

use OCP\Config\IUserConfig;
use OCP\IUserSession;

final class SettingsControllerTest extends IntegrationTestCase {
    public function test_save_and_get_round_trip(): void {
        $this->scratchUser();
        $controller = $this->settingsController();
        gi_swap_request($controller, gi_make_request([
            'grocy_base_url' => 'http://grocy',
            'grocy_api_key' => 'secret-abc-123',
        ], 'POST'));
        $saved = $controller->saveConfig();
        $this->assertSame(200, $saved->getStatus());
        $this->assertSame(['grocy_base_url' => 'http://grocy', 'has_api_key' => true], $saved->getData());

        $got = $controller->getConfig();
        $this->assertSame(200, $got->getStatus());
        $this->assertSame(['grocy_base_url' => 'http://grocy', 'has_api_key' => true], $got->getData());
    }

    public function test_response_carries_nothing_but_the_mask(): void {
        $this->scratchUser();
        $controller = $this->settingsController();
        gi_swap_request($controller, gi_make_request([
            'grocy_base_url' => 'http://grocy',
            'grocy_api_key' => 'secret-abc-123',
        ], 'POST'));
        foreach ([$controller->saveConfig(), $controller->getConfig()] as $response) {
            $this->assertSame(['grocy_base_url', 'has_api_key'], array_keys($response->getData()));
        }
    }

    public function test_empty_api_key_keeps_the_stored_one(): void {
        $user = $this->scratchUser();
        $controller = $this->settingsController();

        gi_swap_request($controller, gi_make_request([
            'grocy_base_url' => 'http://grocy',
            'grocy_api_key' => 'first-key',
        ], 'POST'));
        $this->assertTrue($controller->saveConfig()->getData()['has_api_key']);

        // Re-saving with an empty key (the form only sends the key when
        // the user replaces it) must keep the stored one.
        gi_swap_request($controller, gi_make_request(['grocy_base_url' => 'http://grocy-2'], 'POST'));
        $saved = $controller->saveConfig();
        $this->assertSame('http://grocy-2', $saved->getData()['grocy_base_url']);
        $this->assertTrue($saved->getData()['has_api_key']);

        // A new key replaces the stored one.
        gi_swap_request($controller, gi_make_request([
            'grocy_base_url' => 'http://grocy-2',
            'grocy_api_key' => 'second-key',
        ], 'POST'));
        $this->assertTrue($controller->saveConfig()->getData()['has_api_key']);
        $this->assertSame('second-key', gi_config_service()->forUser($user->getUID())['grocy_api_key']);
    }

    public function test_config_is_per_user(): void {
        $userA = $this->scratchUser('_a');
        $controller = $this->settingsController();
        gi_swap_request($controller, gi_make_request([
            'grocy_base_url' => 'http://grocy-a',
            'grocy_api_key' => 'key-a',
        ], 'POST'));
        $this->assertTrue($controller->saveConfig()->getData()['has_api_key']);

        // User B sees no configuration at all.
        $this->scratchUser('_b');
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $controller->getConfig()->getData());

        // Back to A: A's config is intact.
        $session = gi_server()->get(IUserSession::class);
        $this->assertTrue($session->login($userA->getUID(), gi_scratch_password()));
        $this->assertSame(['grocy_base_url' => 'http://grocy-a', 'has_api_key' => true], $controller->getConfig()->getData());
    }

    public function test_save_removes_legacy_tables_keys(): void {
        $user = $this->scratchUser();
        $config = gi_server()->get(IUserConfig::class);
        $config->setValueString($user->getUID(), GI_APP_ID, 'table_id', '42');
        $config->setValueString($user->getUID(), GI_APP_ID, 'auto_import', '1');

        $controller = $this->settingsController();
        gi_swap_request($controller, gi_make_request(['grocy_base_url' => 'http://grocy'], 'POST'));
        $controller->saveConfig();

        $this->assertSame('', $config->getValueString($user->getUID(), GI_APP_ID, 'table_id'));
        $this->assertSame('', $config->getValueString($user->getUID(), GI_APP_ID, 'auto_import'));
    }

    public function test_get_config_for_logged_out_user(): void {
        gi_server()->get(IUserSession::class)->logout();
        $got = $this->settingsController()->getConfig();
        $this->assertSame(200, $got->getStatus());
        $this->assertSame(['grocy_base_url' => '', 'has_api_key' => false], $got->getData());
    }
}
