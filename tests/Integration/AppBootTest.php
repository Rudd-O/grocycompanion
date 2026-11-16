<?php

declare(strict_types=1);

/**
 * The app boots on the live server: it is installed and enabled, its
 * Application class and controllers resolve from the real server
 * container (full DI wiring), and all routes from appinfo/routes.php
 * are registered.
 */

namespace OCA\GrocyImporter\Tests\Integration;

use OCA\GrocyImporter\AppInfo\Application;
use OCA\GrocyImporter\Controller\GrocyController;
use OCA\GrocyImporter\Controller\PageController;
use OCA\GrocyImporter\Controller\SettingsController;
use OCA\GrocyImporter\Service\ConfigService;
use OCA\GrocyImporter\Service\GrocyClient;
use OCA\GrocyImporter\Service\Importer;
use OCA\GrocyImporter\Service\QueueService;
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
            ['GET', '/apps/grocyimporter/'],
            ['GET', '/apps/grocyimporter/config'],
            ['POST', '/apps/grocyimporter/config'],
            ['GET', '/apps/grocyimporter/preview'],
            ['POST', '/apps/grocyimporter/import'],
            ['GET', '/apps/grocyimporter/state'],
            ['GET', '/apps/grocyimporter/progress'],
            ['GET', '/apps/grocyimporter/reference'],
            ['GET', '/apps/grocyimporter/rows'],
            ['POST', '/apps/grocyimporter/rows'],
        ];
        sort($expected);
        $this->assertSame($expected, $found, 'route table must match appinfo/routes.php');
    }
}
