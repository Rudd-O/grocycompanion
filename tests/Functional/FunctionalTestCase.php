<?php

declare(strict_types=1);

/**
 * Base class for the L3 functional suite: a real-HTTP client against the
 * live stack.
 *
 * Every test method logs in fresh (a throwaway session), so tests never
 * share session state; the per-user app state (queue, config) is set up
 * by each test itself. The stack must be up (`make nc-up`); Grocy
 * (`make grocy-up`) is only needed by ImportHttpTest, which skips itself
 * when it is absent.
 */

namespace OCA\GrocyCompanion\Tests\Functional;

use PHPUnit\Framework\TestCase;

abstract class FunctionalTestCase extends TestCase {
    /** @var string cookie jar file for this test's session */
    private string $cookies = '';
    /** @var string request token of the current session (from the app page) */
    private string $token = '';

    protected function setUp(): void {
        parent::setUp();
        if (!GI_FUNCTIONAL_AVAILABLE) {
            $this->markTestSkipped('Nextcloud stack not reachable at ' . GI_FUNCTIONAL_BASE . ' (make nc-up).');
        }
        $this->cookies = (string)tempnam(sys_get_temp_dir(), 'gi-func-');
        $this->login();
    }

    protected function tearDown(): void {
        if ($this->cookies !== '' && is_file($this->cookies)) {
            @unlink($this->cookies);
        }
        $this->cookies = '';
        parent::tearDown();
    }

    /**
     * Log in through the real login page, the same way a browser does:
     * GET the form, take its request token, POST the credentials (with
     * the Origin header — the server rejects origin-less login
     * attempts), then take the session token from the app page.
     */
    private function login(): void {
        $resp = $this->http('GET', '/index.php/login');
        $this->assertSame(200, $resp['status'], 'login page must render');
        $token = $this->tokenFromHtml($resp['body']);
        $this->assertNotSame('', $token, 'login page must carry a request token');

        $resp = $this->http('POST', '/index.php/login', [
            'user' => GI_FUNCTIONAL_USER,
            'password' => GI_FUNCTIONAL_PASSWORD,
            'requesttoken' => $token,
        ]);
        $this->assertContains($resp['status'], [302, 303], 'login must redirect');
        $location = $this->header($resp['headers'], 'Location');
        $this->assertStringNotContainsString('/login', $location, "login was rejected (redirect to $location)");

        $resp = $this->http('GET', $this->appPath('/'));
        $this->assertSame(200, $resp['status'], 'app page must render for the logged-in user');
        $this->token = $this->tokenFromHtml($resp['body']);
        $this->assertNotSame('', $this->token, 'app page must carry a request token');
    }

    /**
     * The app's URL prefix (pretty routing; verified on the live stack).
     */
    protected function appPath(string $path): string {
        return '/apps/grocycompanion' . $path;
    }

    /**
     * One HTTP request on the logged-in session (cookie jar, Origin
     * header, and the session request token on POSTs).
     *
     * @param array<string, string> $fields form fields (POST body)
     * @param string|null $tokenOverride force (or drop, with '') the token header
     * @return array{status: int, headers: string, body: string, json: mixed}
     */
    protected function http(string $method, string $path, array $fields = [], ?string $tokenOverride = null): array {
        $url = GI_FUNCTIONAL_BASE . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEFILE => $this->cookies,
            CURLOPT_COOKIEJAR => $this->cookies,
        ]);
        $headers = ['Accept: application/json', 'Origin: ' . GI_FUNCTIONAL_BASE];
        if ($method === 'POST') {
            $token = $tokenOverride ?? $this->token;
            if ($token !== '') {
                $headers[] = 'requesttoken: ' . $token;
            }
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $this->assertSame('', $error, "HTTP $method $path failed: $error");

        return [
            'status' => $status,
            'headers' => substr($raw, 0, $hsize),
            'body' => substr($raw, $hsize),
            'json' => json_decode(substr($raw, $hsize), true),
        ];
    }

    /**
     * The same request on a FRESH, unauthenticated session.
     */
    protected function unauthenticatedHttp(string $method, string $path, array $fields = [], ?string $tokenOverride = null): array {
        $emptyJar = (string)tempnam(sys_get_temp_dir(), 'gi-func-anon-');
        $old = $this->cookies;
        $this->cookies = $emptyJar;
        try {
            return $this->http($method, $path, $fields, $tokenOverride);
        } finally {
            $this->cookies = $old;
            @unlink($emptyJar);
        }
    }

    /**
     * Grocy REST from the host (verifies import results on the Grocy
     * side, exactly as a human would with curl).
     *
     * @return array{0: int, 1: mixed} [status, decoded body]
     */
    protected function grocy(string $method, string $path, ?array $json = null): array {
        $url = GI_FUNCTIONAL_GROCY_HOST . '/api/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => [
                'GROCY-API-KEY: ' . GI_FUNCTIONAL_GROCY_KEY,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json ?? []));
        } elseif ($method !== 'GET') {
            // PUT / DELETE (and anything else): the method as-is, with
            // the JSON body when one is given.
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($json !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
            }
        }
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $this->assertSame('', $error, "Grocy $method /$path failed: $error");
        return [$status, json_decode(substr($raw, $hsize), true)];
    }

    /**
     * Skip the test when the Grocy stack is absent or unseeded.
     */
    protected function requireGrocy(): void {
        try {
            [$status, $body] = $this->grocy('GET', 'objects/products');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Grocy stack not reachable at ' . GI_FUNCTIONAL_GROCY_HOST . ': ' . $e->getMessage());
        }
        if ($status !== 200 || !is_array($body) || $body === []) {
            $this->markTestSkipped('Grocy not seeded (GET /api/objects/products → ' . $status . ').');
        }
    }

    /**
     * Store a value in the user's app config over HTTP. A null argument
     * means "the test-stack default"; pass '' to store an explicit
     * empty value.
     */
    protected function saveConfig(?string $baseUrl = null, ?string $apiKey = null): array {
        $resp = $this->http('POST', $this->appPath('/config'), [
            'grocy_base_url' => $baseUrl ?? GI_FUNCTIONAL_GROCY_APP_URL,
            'grocy_api_key' => $apiKey ?? GI_FUNCTIONAL_GROCY_KEY,
        ]);
        $this->assertSame(200, $resp['status']);
        return $resp['json'];
    }

    /**
     * Replace the user's import queue over HTTP.
     *
     * @param array<int, array<string, string>> $rows
     */
    protected function setQueue(array $rows): array {
        $resp = $this->http('POST', $this->appPath('/rows'), ['rows' => json_encode($rows)]);
        $this->assertSame(200, $resp['status']);
        return $resp['json'];
    }

    /**
     * @return array<int, array<string, string>>
     */
    protected function getQueue(): array {
        $resp = $this->http('GET', $this->appPath('/rows'));
        $this->assertSame(200, $resp['status']);
        return $resp['json']['rows'] ?? [];
    }

    /**
     * @return array<string, mixed> the reference() payload (status ok)
     */
    protected function reference(): array {
        $resp = $this->http('GET', $this->appPath('/reference'));
        $this->assertSame(200, $resp['status']);
        $this->assertSame('ok', $resp['json']['status'], 'reference() must succeed with a configured Grocy');
        return $resp['json'];
    }

    private function tokenFromHtml(string $html): string {
        return preg_match('/data-requesttoken="([^"]+)"/', $html, $m) ? $m[1] : '';
    }

    /**
     * Read a response header (case-insensitive, first match).
     */
    protected function header(string $headers, string $name): string {
        foreach (explode("\n", $headers) as $line) {
            $line = trim($line);
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            if (strcasecmp(trim(substr($line, 0, $pos)), $name) === 0) {
                return trim(substr($line, $pos + 1));
            }
        }
        return '';
    }
}
