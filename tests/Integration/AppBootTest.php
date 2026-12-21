<?php

declare(strict_types=1);

/**
 * The app boots on the live server: it is installed and enabled, its
 * Application class and controllers resolve from the real server
 * container (full DI wiring), and all routes from appinfo/routes.php
 * are registered.
 */

namespace OCA\GrocyCompanion\Tests\Integration;

use OCA\GrocyCompanion\AppInfo\Application;
use OCA\GrocyCompanion\Controller\GrocyController;
use OCA\GrocyCompanion\Controller\PageController;
use OCA\GrocyCompanion\Controller\SettingsController;
use OCA\GrocyCompanion\Service\ConfigService;
use OCA\GrocyCompanion\Service\GrocyClient;
use OCA\GrocyCompanion\Service\Importer;
use OCA\GrocyCompanion\Service\QueueService;
use OCP\App\IAppManager;

final class AppBootTest extends IntegrationTestCase {
    public function test_app_is_installed_and_enabled(): void {
        $appManager = gi_server()->get(IAppManager::class);
        $this->assertTrue($appManager->isInstalled(GI_APP_ID), 'app must be installed');
        $this->assertTrue($appManager->isEnabledForUser(GI_APP_ID), 'app must be enabled');
    }

    public function test_application_and_controllers_resolve_from_server_container(): void {
        $server = gi_server();
        $this->assertInstanceOf(Application::class, $server->get(Application::class));
        $this->assertInstanceOf(GrocyController::class, $server->get(GrocyController::class));
        $this->assertInstanceOf(PageController::class, $server->get(PageController::class));
        $this->assertInstanceOf(SettingsController::class, $server->get(SettingsController::class));
    }

    public function test_app_services_wire_up(): void {
        $server = gi_server();
        $this->assertInstanceOf(ConfigService::class, $server->get(ConfigService::class));
        $this->assertInstanceOf(QueueService::class, $server->get(QueueService::class));
        // GrocyClient and Importer are built per request (not container
        // services) — check they construct with the config shape the
        // controller uses.
        $config = ['grocy_base_url' => 'http://example.invalid', 'grocy_api_key' => 'x'];
        $this->assertInstanceOf(GrocyClient::class, new GrocyClient($config['grocy_base_url'], $config['grocy_api_key']));
        $this->assertInstanceOf(Importer::class, new Importer($config));
    }

    public function test_all_routes_registered(): void {
        gi_boot_app();
        $found = [];
        foreach (gi_server()->get(\OC\Route\Router::class)->getRouteCollection()->all() as $route) {
            $path = (string)$route->getPath();
            if (str_starts_with($path, '/apps/' . GI_APP_ID)) {
                $found[] = [implode('|', $route->getMethods()), $path];
            }
        }
        sort($found);
        $expected = [
            ['GET', '/apps/grocycompanion/'],
            ['GET', '/apps/grocycompanion/bulk-import'],
            ['GET', '/apps/grocycompanion/config'],
            ['POST', '/apps/grocycompanion/config'],
            ['GET', '/apps/grocycompanion/meal-plan'],
            ['GET', '/apps/grocycompanion/meal-plan-data'],
            ['GET', '/apps/grocycompanion/shortfall'],
            ['POST', '/apps/grocycompanion/meal-plan/shop-missing'],
            ['GET', '/apps/grocycompanion/meal-plan/shop-missing/preview'],
            ['GET', '/apps/grocycompanion/overview'],
            ['GET', '/apps/grocycompanion/product'],
            ['GET', '/apps/grocycompanion/preview'],
            ['POST', '/apps/grocycompanion/import'],
            ['GET', '/apps/grocycompanion/state'],
            ['GET', '/apps/grocycompanion/progress'],
            ['GET', '/apps/grocycompanion/reference'],
            ['GET', '/apps/grocycompanion/rows'],
            ['POST', '/apps/grocycompanion/rows'],
        ];
        sort($expected);
        $this->assertSame($expected, $found, 'route table must match appinfo/routes.php');
    }
}
