<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\AppInfo;

use OCA\GrocyCompanion\Settings\UserSection;
use OCA\GrocyCompanion\Settings\UserSettings;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Settings\IManager;

/**
 * App bootstrap (Nextcloud 30-35, IBootstrap contract since NC 20).
 *
 * The server instantiates this class WITHOUT arguments
 * (ServerContainer::getAppContainer: `new $applicationClassName()`) and
 * then calls register() and boot() — same shape as the current official
 * apps (e.g. contacts), so the constructor takes no required arguments.
 *
 * The navigation entry is declared in appinfo/info.xml (<navigations>),
 * as modern apps do; the server resolves the icon and the route itself.
 * Only the personal settings section is registered from PHP.
 * OCP\Settings\IManager is the stable, cross-version way to register
 * settings sections (the classic ISettings::getForm() mechanism is still
 * rendered by the bundled settings app on 30-35).
 */
class Application extends App implements IBootstrap {
    public const ID = 'grocycompanion';

    public function __construct() {
        parent::__construct(self::ID);
    }

    public function register(IRegistrationContext $context): void {
        // Nothing to register: the app no longer hooks into other apps'
        // events (the rows live in the app's own queue, not in a
        // Nextcloud Tables table).
    }

    public function boot(IBootContext $context): void {
        // IRegistrationContext exposes no access to the DI containers, so
        // the settings section (which needs the server's IManager service)
        // is registered here — boot() runs at request start, before the
        // settings page is rendered.
        $server = $context->getServerContainer();
        /** @var IManager $settingsManager */
        $settingsManager = $server->get(IManager::class);

        // registerSection()/registerSetting() take a class-string; the DI
        // container instantiates the class and its dependencies. The third
        // argument (the app id) only exists on Nextcloud 35 and is silently
        // ignored on older versions — it scopes the entry to this app so
        // the server can hide it when the app is unavailable to a user.
        $settingsManager->registerSection(IManager::SETTINGS_PERSONAL, UserSection::class, self::ID);
        $settingsManager->registerSetting(IManager::SETTINGS_PERSONAL, UserSettings::class, self::ID);
    }
}
