<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#mealPlan', 'url' => '/meal-plan', 'verb' => 'GET'],
		['name' => 'page#shortfall', 'url' => '/shortfall', 'verb' => 'GET'],
		['name' => 'page#bulkImport', 'url' => '/bulk-import', 'verb' => 'GET'],
		['name' => 'settings#getConfig', 'url' => '/config', 'verb' => 'GET'],
		['name' => 'settings#saveConfig', 'url' => '/config', 'verb' => 'POST'],
		['name' => 'grocy#overview', 'url' => '/overview', 'verb' => 'GET'],
		['name' => 'grocy#mealPlan', 'url' => '/meal-plan-data', 'verb' => 'GET'],
		['name' => 'grocy#shopMissingPreview', 'url' => '/meal-plan/shop-missing/preview', 'verb' => 'GET'],
		['name' => 'grocy#shopMissing', 'url' => '/meal-plan/shop-missing', 'verb' => 'POST'],
		['name' => 'grocy#product', 'url' => '/product', 'verb' => 'GET'],
		['name' => 'grocy#preview', 'url' => '/preview', 'verb' => 'GET'],
		['name' => 'grocy#import', 'url' => '/import', 'verb' => 'POST'],
		['name' => 'grocy#state', 'url' => '/state', 'verb' => 'GET'],
		['name' => 'grocy#progress', 'url' => '/progress', 'verb' => 'GET'],
		['name' => 'grocy#reference', 'url' => '/reference', 'verb' => 'GET'],
		['name' => 'grocy#rows', 'url' => '/rows', 'verb' => 'GET'],
		['name' => 'grocy#saveRows', 'url' => '/rows', 'verb' => 'POST'],
	],
];
