<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap: loads the exact same scenario code as the standalone
 * runner (tests/run.php), with the t_* assertion helpers dispatching to
 * PHPUnit's assertions (see tests/bootstrap.php).
 *
 * The OCP\Config\IUserConfig interface comes from the nextcloud/ocp dev
 * dependency (composer install); without composer the standalone runner +
 * its minimal stub cover the same ground.
 */

define('GROCYCOMPANION_PHPUNIT', true);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/DecimalTest.php';
require_once __DIR__ . '/ExactJsonTest.php';
require_once __DIR__ . '/PipelineTest.php';
require_once __DIR__ . '/ConfigTest.php';
require_once __DIR__ . '/QueueTest.php';
require_once __DIR__ . '/OverviewTest.php';
require_once __DIR__ . '/MealPlanTest.php';
