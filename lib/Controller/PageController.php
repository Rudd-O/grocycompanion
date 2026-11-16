<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyImporter\Controller;

use OCA\GrocyImporter\Service\ConfigService;
use OCA\GrocyImporter\Service\QueueService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Renders the app's main page and hands the Vue front end its initial
 * state (stored configuration + the user's stored import queue, so the
 * grid can restore the rows the user typed earlier).
 */
class PageController extends Controller {
    public function __construct(
        string $appName,
        private readonly ConfigService $configService,
        private readonly QueueService $queueService,
        private readonly IInitialState $initialState,
        private readonly IURLGenerator $urlGenerator,
        private readonly IUserSession $userSession,
        IRequest $request,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function index(): TemplateResponse {
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);

        $this->initialState->provideInitialState('config', [
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
        // The grid restores the user's queue from this (plain row objects,
        // one per stored row).
        $this->initialState->provideInitialState('queue', $this->queueService->plainRows($userId));
        try {
            // The settings app's personal page (route 'PersonalSettings#index',
            // name settings.PersonalSettings.index in v30–v35, verified in all
            // six versions). Deep-links to our section.
            $settingsUrl = $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'grocyimporter']);
        } catch (\Exception $e) {
            // The bundled settings app is disabled on this instance — no deep link.
            $settingsUrl = '';
        }
        $this->initialState->provideInitialState('settingsUrl', $settingsUrl);

        // Default renderAs ('user'): the full NC layout, which is what
        // registers the scripts/styles and the initial-state container.
        // 'blank' (RENDER_AS_BLANK === '') is an *unwrapped* response in
        // v30–v35 — bare template content with no scripts at all.
        return new TemplateResponse('grocyimporter', 'main');
    }
}
