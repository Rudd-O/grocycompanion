<?php

declare(strict_types=1);

/**
 * The HTTP boundary itself: anonymous requests are rejected, the login
 * flow works, and every POST requires a valid request token (412
 * without one) — the CSRF contract the front end relies on.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

final class SessionAuthTest extends FunctionalTestCase {
    public function test_unauthenticated_request_is_rejected_with_401_json(): void {
        $resp = $this->unauthenticatedHttp('GET', $this->appPath('/config'));
        $this->assertSame(401, $resp['status']);
        $this->assertSame('Current user is not logged in', $resp['json']['message'] ?? '');
    }

    public function test_unauthenticated_page_is_not_served(): void {
        $resp = $this->unauthenticatedHttp('GET', $this->appPath('/'));
        $this->assertNotSame(200, $resp['status'], 'the app page must not render without a session');
    }

    public function test_logged_in_session_renders_the_app_page(): void {
        $resp = $this->http('GET', $this->appPath('/'));
        $this->assertSame(200, $resp['status']);
        $this->assertStringContainsString('data-requesttoken', $resp['body']);
        $this->assertStringContainsString('<html', $resp['body']);
    }

    public function test_post_without_request_token_is_412(): void {
        $resp = $this->http('POST', $this->appPath('/config'), [
            'grocy_base_url' => GI_FUNCTIONAL_GROCY_APP_URL,
        ], '');
        $this->assertSame(412, $resp['status']);
        $this->assertSame('CSRF check failed', $resp['json']['message'] ?? '');
    }

    public function test_post_with_garbage_token_is_412(): void {
        $resp = $this->http('POST', $this->appPath('/config'), [
            'grocy_base_url' => GI_FUNCTIONAL_GROCY_APP_URL,
        ], 'not-a-real-token');
        $this->assertSame(412, $resp['status']);
    }

    public function test_post_with_the_session_token_passes_csrf(): void {
        $saved = $this->saveConfig();
        $this->assertSame(GI_FUNCTIONAL_GROCY_APP_URL, $saved['grocy_base_url']);
        $this->assertTrue($saved['has_api_key']);
    }
}
