<?php

declare(strict_types=1);

/**
 * Integration test bootstrap: boots a real Nextcloud server in-process.
 *
 * Server root discovery (first hit wins):
 *   1. the NC_SERVER_ROOT environment variable (absolute path);
 *   2. walking up from getcwd() looking for lib/base.php +
 *      3rdparty/autoload.php — inside the test stack container the cwd
 *      is /var/www/html/apps/grocycompanion, so this finds /var/www/html.
 *
 * When no server root is found, GI_SERVER_AVAILABLE stays false and the
 * integration tests skip themselves, so the same files also run on a
 * machine without a server (host-side `composer test:integration`).
 *
 * IMPORTANT: nothing may be printed before lib/base.php is required —
 * the server's Config::readData() checks headers_sent() and treats any
 * prior output as a corrupt config file.
 */

define('GI_APP_ID', 'grocycompanion');

function gi_find_server_root(): ?string {
    $env = getenv('NC_SERVER_ROOT');
    if (is_string($env) && $env !== '' && is_dir($env)
        && is_file($env . '/lib/base.php') && is_file($env . '/3rdparty/autoload.php')) {
        return $env;
    }
    $dir = getcwd();
    while (is_string($dir) && $dir !== '' && $dir !== '/') {
        if (is_file($dir . '/lib/base.php') && is_file($dir . '/3rdparty/autoload.php')) {
            return $dir;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }
    return null;
}

$giServerRoot = gi_find_server_root();
if ($giServerRoot !== null) {
    require $giServerRoot . '/3rdparty/autoload.php';
    require $giServerRoot . '/lib/base.php';
}
define('GI_SERVER_ROOT', $giServerRoot);
define('GI_SERVER_AVAILABLE', $giServerRoot !== null);

/**
 * The live server container. Rely on the base test case's skip (or call
 * it yourself) before this is used.
 */
function gi_server(): \OC\Server {
    if (!GI_SERVER_AVAILABLE) {
        throw new \RuntimeException('No Nextcloud server available for integration tests');
    }
    return \OC::$server;
}

/**
 * Load the app (marks it loaded, which the core Router requires before
 * it will register an app's routes) and register its routes. Idempotent —
 * safe to call from every test.
 */
function gi_boot_app(): void {
    $sc = gi_server();
    $appManager = $sc->get(\OCP\App\IAppManager::class);
    if (!$appManager->isAppLoaded(GI_APP_ID)) {
        $appManager->loadApp(GI_APP_ID);
    }
    $sc->get(\OC\Route\Router::class)->loadRoutes(GI_APP_ID, true);
}

/**
 * A request with explicit parameters (the server's real Request class).
 * The parameters land in the 'get' or 'post' bag matching $method —
 * exactly what getParams()/getParam() then see.
 */
function gi_make_request(array $params = [], string $method = 'GET'): \OCP\IRequest {
    $sc = gi_server();
    $vars = ['method' => $method];
    $vars[$method === 'GET' ? 'get' : 'post'] = $params;
    return new \OC\AppFramework\Http\Request(
        $vars,
        $sc->get(\OCP\IRequestId::class),
        $sc->get(\OCP\IConfig::class),
    );
}

/**
 * Swap the request a controller sees (the base Controller::$request).
 * The server container has no set(), and its cached IRequest would carry
 * the CLI's empty superglobals — a fresh hand-built request is the
 * deterministic way in.
 */
function gi_swap_request(object $controller, \OCP\IRequest $request): void {
    $rp = new \ReflectionProperty(\OCP\AppFramework\Controller::class, 'request');
    $rp->setAccessible(true);
    $rp->setValue($controller, $request);
}

/**
 * Create a throwaway user and log them in (they become the session user).
 */
function gi_scratch_user(string $prefix = 'gi_it_'): \OCP\IUser {
    $sc = gi_server();
    $password = 'gi-test-password-1';
    $uid = $prefix . substr(md5(uniqid((string)mt_rand(), true)), 0, 8);
    $user = $sc->get(\OCP\IUserManager::class)->createUser($uid, $password);
    if ($user === false) {
        throw new \RuntimeException("could not create scratch user '$uid'");
    }
    if ($sc->get(\OCP\IUserSession::class)->login($uid, $password) !== true) {
        $user->delete();
        throw new \RuntimeException("could not log in scratch user '$uid'");
    }
    return $user;
}

/**
 * The scratch-user password (tests switch the session back to a user
 * they created themselves).
 */
function gi_scratch_password(): string {
    return 'gi-test-password-1';
}

/**
 * Log out and delete a scratch user.
 */
function gi_delete_user(\OCP\IUser $user): void {
    gi_server()->get(\OCP\IUserSession::class)->logout();
    $user->delete();
}

/**
 * The app's ConfigService (fresh instance over the real IUserConfig, so it
 * sees the same store the controllers use).
 */
function gi_config_service(): \OCA\GrocyCompanion\Service\ConfigService {
    return new \OCA\GrocyCompanion\Service\ConfigService(gi_server()->get(\OCP\Config\IUserConfig::class));
}

/**
 * The app's initial states, decoded:
 * ['config' => ..., 'queue' => ..., 'settingsUrl' => ...].
 */
function gi_initial_states(): array {
    // The concrete server class, not the OCP\IInitialStateService interface
    // (deprecated since NC 21; Server.php registers it as an alias, so both
    // keys resolve to the same instance).
    $states = gi_server()->get(\OC\InitialStateService::class)->getInitialStates();
    $out = [];
    foreach ($states as $key => $json) {
        if (str_starts_with((string)$key, GI_APP_ID . '-')) {
            $out[substr((string)$key, strlen(GI_APP_ID) + 1)] = json_decode((string)$json, true);
        }
    }
    return $out;
}

/**
 * Clear accumulated initial states (the server singleton accumulates
 * across tests in one process).
 */
function gi_reset_initial_states(): void {
    $service = gi_server()->get(\OC\InitialStateService::class);
    foreach (['states', 'lazyStates'] as $prop) {
        $rp = new \ReflectionProperty(get_class($service), $prop);
        $rp->setAccessible(true);
        try {
            $rp->setValue($service, []);
        } catch (\Throwable $e) {
            // The storage layout is server-internal; nothing to reset here.
        }
    }
}

/**
 * The Grocy the test stack runs against (overridable via env for other
 * stacks; the defaults match `make grocy-up` + the seed script).
 */
function gi_grocy_base_url(): string {
    $url = getenv('GI_GROCY_BASE_URL');
    return is_string($url) && $url !== '' ? $url : 'http://grocy';
}

function gi_grocy_api_key(): string {
    $key = getenv('GI_GROCY_API_KEY');
    return is_string($key) && $key !== '' ? $key : '1c7ff45ddc8c3661735bd201787fa0c09acf043420392801';
}
