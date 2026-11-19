<?php

declare(strict_types=1);

/**
 * L3 functional test bootstrap: pure HTTP against a live stack.
 *
 * These tests do NOT boot the Nextcloud server in-process (that is the
 * L2 integration suite). They talk real HTTP to the running instance —
 * logging in through the login page and driving the app's endpoints
 * exactly like the front end does — and verify import results on the
 * Grocy side through Grocy's own REST API.
 *
 * Environment overrides (all optional; defaults match `make nc-up` +
 * `make grocy-up` on this machine):
 *   GI_FUNCTIONAL_BASE_URL     Nextcloud the tests hit (host port)
 *   GI_FUNCTIONAL_USER         login user
 *   GI_FUNCTIONAL_PASSWORD     login password
 *   GI_FUNCTIONAL_GROCY_APP_URL Grocy base URL the APP stores (the NC
 *                             container reaches Grocy by container name)
 *   GI_FUNCTIONAL_GROCY_HOST  Grocy the HOST verifies against (host port)
 *   GI_FUNCTIONAL_GROCY_KEY   the seeded Grocy API key
 *
 * When the stack is unreachable, GI_FUNCTIONAL_AVAILABLE stays false and
 * the suite skips itself, so `composer test:functional` stays green on
 * machines without the stack (CI checks the stack up first).
 */

if (!extension_loaded('curl')) {
    fwrite(STDERR, "functional tests require the php-curl extension\n");
    exit(1);
}

$giFuncBase = getenv('GI_FUNCTIONAL_BASE_URL');
define('GI_FUNCTIONAL_BASE', rtrim(is_string($giFuncBase) && $giFuncBase !== '' ? $giFuncBase : 'http://localhost:8080', '/'));

$giFuncGrocyHost = getenv('GI_FUNCTIONAL_GROCY_HOST');
define('GI_FUNCTIONAL_GROCY_HOST', rtrim(is_string($giFuncGrocyHost) && $giFuncGrocyHost !== '' ? $giFuncGrocyHost : 'http://localhost:8090', '/'));

define('GI_FUNCTIONAL_USER', getenv('GI_FUNCTIONAL_USER') ?: 'admin');
define('GI_FUNCTIONAL_PASSWORD', getenv('GI_FUNCTIONAL_PASSWORD') ?: 'grocy-test-2026');
define('GI_FUNCTIONAL_GROCY_APP_URL', getenv('GI_FUNCTIONAL_GROCY_APP_URL') ?: 'http://grocy');
define('GI_FUNCTIONAL_GROCY_KEY', getenv('GI_FUNCTIONAL_GROCY_KEY') ?: '1c7ff45ddc8c3661735bd201787fa0c09acf043420392801');

$giUp = false;
try {
    $ch = curl_init(GI_FUNCTIONAL_BASE . '/status.php');
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $giUp = curl_exec($ch) !== false && (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
} catch (\Throwable) {
    $giUp = false;
}
define('GI_FUNCTIONAL_AVAILABLE', $giUp);

// Composer autoload so OCA\GrocyCompanion\Tests\Functional\* resolves (the
// same mapping the unit suite uses). The app classes themselves are not
// needed here — this suite only talks to the running server over HTTP.
$giAutoload = __DIR__ . '/../../vendor/autoload.php';
if (is_file($giAutoload)) {
    require $giAutoload;
}
