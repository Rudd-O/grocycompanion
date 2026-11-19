<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Controller;

use OCA\GrocyCompanion\Service\ConfigService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Read/write the user's configuration.
 *
 * The raw Grocy API key is never returned to the client — only a
 * "has_api_key" flag — so the form can replace (but not read) it.
 */
class SettingsController extends Controller {
    public function __construct(
        string $appName,
        private readonly ConfigService $configService,
        private readonly IUserSession $userSession,
        IRequest $request,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function getConfig(): DataResponse {
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);
        return new DataResponse([
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
    }

    /**
     * @NoAdminRequired
     */
    public function saveConfig(): DataResponse {
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $saved = $this->configService->save($userId, $this->request->getParams());
        return new DataResponse([
            'grocy_base_url' => $saved['grocy_base_url'],
            'has_api_key' => $saved['grocy_api_key'] !== '',
        ]);
    }
}
