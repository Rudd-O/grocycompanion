<?php

declare(strict_types=1);

/**
 * Standalone test runner (no Nextcloud server needed):
 *
 *   php tests/run.php
 *
 * Covers: exact decimal arithmetic (Decimal), exact JSON parsing
 * (ExactJson), the full import pipeline (RowPipeline + Importer),
 * per-user configuration (ConfigService, against the real IConfig
 * v30–v35 contract) and the in-flight import marker (ImportState).
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/DecimalTest.php';
require_once __DIR__ . '/ExactJsonTest.php';
require_once __DIR__ . '/PipelineTest.php';
require_once __DIR__ . '/ConfigTest.php';
require_once __DIR__ . '/QueueTest.php';
require_once __DIR__ . '/OverviewTest.php';

test_decimal();
test_exact_json();
test_pipeline();
test_config();
test_import_state();
test_queue();
test_overview();

echo "\n";
if ($GLOBALS['__t_fail'] === 0) {
    echo sprintf("ALL %d ASSERTIONS PASSED\n", $GLOBALS['__t_pass']);
    exit(0);
}
echo sprintf("%d FAILED, %d passed\n", $GLOBALS['__t_fail'], $GLOBALS['__t_pass']);
exit(1);
