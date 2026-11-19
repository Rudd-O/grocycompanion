<?php

declare(strict_types=1);

/**
 * The per-user configuration over HTTP: the response carries only the
 * masked shape (never the raw API key), save round-trips, and saving
 * with an empty key keeps the stored one.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

final class ConfigHttpTest extends FunctionalTestCase {
    public function test_get_config_returns_only_the_masked_shape(): void {
        $secret = 'gi-func-secret-' . bin2hex(random_bytes(4));
        $this->saveConfig(GI_FUNCTIONAL_GROCY_APP_URL, $secret);

        $resp = $this->http('GET', $this->appPath('/config'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame(['grocy_base_url', 'has_api_key'], array_keys($resp['json']));
        $this->assertSame(GI_FUNCTIONAL_GROCY_APP_URL, $resp['json']['grocy_base_url']);
        $this->assertTrue($resp['json']['has_api_key']);
        $this->assertStringNotContainsString($secret, $resp['body'], 'the raw API key must never be returned');
    }

    public function test_save_config_round_trip(): void {
        $secret = 'gi-func-roundtrip-' . bin2hex(random_bytes(4));
        $saved = $this->saveConfig(GI_FUNCTIONAL_GROCY_APP_URL, $secret);
        $this->assertTrue($saved['has_api_key']);

        $got = $this->http('GET', $this->appPath('/config'));
        $this->assertSame(GI_FUNCTIONAL_GROCY_APP_URL, $got['json']['grocy_base_url']);
        $this->assertTrue($got['json']['has_api_key']);
    }

    public function test_empty_api_key_keeps_the_stored_one(): void {
        $secret = 'gi-func-keep-' . bin2hex(random_bytes(4));
        $this->saveConfig(GI_FUNCTIONAL_GROCY_APP_URL, $secret);

        // Re-saving with an empty key is what the settings form does when
        // the user does not replace the key — the stored one must survive.
        $resp = $this->http('POST', $this->appPath('/config'), [
            'grocy_base_url' => GI_FUNCTIONAL_GROCY_APP_URL,
            'grocy_api_key' => '',
        ]);
        $this->assertSame(200, $resp['status']);
        $this->assertTrue($resp['json']['has_api_key'], 'an empty submitted key keeps the stored one');
    }
}
