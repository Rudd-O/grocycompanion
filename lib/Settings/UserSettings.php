<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Settings;

use OCA\GrocyCompanion\Service\ConfigService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\Settings\ISettings;

/**
 * The settings form inside the "Grocy companion" personal settings section:
 * the same two values as the app page (Grocy base URL, API key).
 *
 * Like the app page, the raw API key is never sent back to the client —
 * only whether one is set.
 */
class UserSettings implements ISettings {
    public function __construct(
        private readonly ConfigService $configService,
        private readonly IInitialState $initialState,
        private readonly IL10N $l10n,
        private readonly IUserSession $userSession,
    ) {
    }

    public function getForm(): TemplateResponse {
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);
        // Hand the settings front end its initial state before the layout
        // captures it; getForm() runs in the controller phase.
        $this->initialState->provideInitialState('config', [
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
        return new TemplateResponse('grocycompanion', 'settings');
    }

    public function getSection(): string {
        return 'grocycompanion';
    }

    public function getPriority(): int {
        return 10;
    }

    public function getName(): string {
        return $this->l10n->t('Grocy companion');
    }
}
