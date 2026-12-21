<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Controller;

use OCA\GrocyCompanion\Service\ConfigService;
use OCA\GrocyCompanion\Service\QueueService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Renders the app's four screens — the Overview (the default main
 * screen), Meal plan (the next-15-days needs + stock view), Shortfall
 * (the shopping-list additions the plan still misses) and Bulk import
 * (the queue/preview/import surface) — and hands the Vue front end its
 * initial state: which screen the route is, the stored configuration,
 * the app's four sidebar link URLs, and — for Bulk import — the user's
 * stored import queue (so the grid can restore the rows the user typed
 * earlier).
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
        // The main screen: the Grocy overview. The screen's numbers come
        // from the app's own /overview endpoint; only the configuration
        // (to know whether the screen can show data at all) is needed up
        // front.
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);

        $this->initialState->provideInitialState('view', 'overview');
        $this->initialState->provideInitialState('config', [
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
        $this->provideNavigationAndSettings($userId);

        // Default renderAs ('user'): the full NC layout, which is what
        // registers the scripts/styles and the initial-state container.
        // 'blank' (RENDER_AS_BLANK === '') is an *unwrapped* response in
        // v30–v35 — bare template content with no scripts at all.
        return new TemplateResponse('grocycompanion', 'main');
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function bulkImport(): TemplateResponse {
        // The Bulk import screen: the queue/preview/import surface.
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);

        $this->initialState->provideInitialState('view', 'import');
        $this->initialState->provideInitialState('config', [
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
        // The grid restores the user's queue from this (plain row objects,
        // one per stored row).
        $this->initialState->provideInitialState('queue', $this->queueService->plainRows($userId));
        $this->provideNavigationAndSettings($userId);

        return new TemplateResponse('grocycompanion', 'main');
    }

    /**
     * The Meal plan screen: the per-product needs of the next 15 days +
     * each product's stock breakdown. Like the Overview, the screen's
     * data comes from the app's own /meal-plan-data endpoint; only the
     * configuration is needed up front.
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function mealPlan(): TemplateResponse {
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);

        $this->initialState->provideInitialState('view', 'meal_plan');
        $this->initialState->provideInitialState('config', [
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
        $this->provideNavigationAndSettings($userId);

        return new TemplateResponse('grocycompanion', 'main');
    }

    /**
     * The Shortfall screen: the shopping-list additions the window's
     * plan still misses (the groups the /meal-plan/shop-missing/preview
     * endpoint answers with), and the cart button that writes them. The
     * screen's data comes from that endpoint; only the configuration is
     * needed up front.
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function shortfall(): TemplateResponse {
        $userId = $this->userSession->getUser()?->getUID() ?? '';
        $config = $this->configService->forUser($userId);

        $this->initialState->provideInitialState('view', 'shortfall');
        $this->initialState->provideInitialState('config', [
            'grocy_base_url' => $config['grocy_base_url'],
            'has_api_key' => $config['grocy_api_key'] !== '',
        ]);
        $this->provideNavigationAndSettings($userId);

        return new TemplateResponse('grocycompanion', 'main');
    }

    /**
     * The sidebar link URLs (every screen renders the same sidebar, so
     * the active item is a plain link to the other screens' routes) and
     * the personal-settings deep link.
     */
    private function provideNavigationAndSettings(string $userId): void {
        $this->initialState->provideInitialState('navUrls', [
            'overview' => $this->urlGenerator->linkToRoute('grocycompanion.page.index'),
            'mealPlan' => $this->urlGenerator->linkToRoute('grocycompanion.page.mealPlan'),
            'shortfall' => $this->urlGenerator->linkToRoute('grocycompanion.page.shortfall'),
            'import' => $this->urlGenerator->linkToRoute('grocycompanion.page.bulkImport'),
        ]);
        try {
            // The settings app's personal page (route 'PersonalSettings#index',
            // name settings.PersonalSettings.index in v30–v35, verified in all
            // six versions). Deep-links to our section.
            $settingsUrl = $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'grocycompanion']);
        } catch (\Exception $e) {
            // The bundled settings app is disabled on this instance — no deep link.
            $settingsUrl = '';
        }
        $this->initialState->provideInitialState('settingsUrl', $settingsUrl);
    }
}
