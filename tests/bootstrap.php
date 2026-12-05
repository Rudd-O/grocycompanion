<?php

declare(strict_types=1);

/**
 * Test bootstrap shared by both runners:
 *
 *  - the standalone runner (tests/run.php, no server, no composer):
 *    assertions print "ok / FAIL" lines and are counted;
 *  - PHPUnit (tests/phpunit-bootstrap.php, defines GROCYCOMPANION_PHPUNIT):
 *    the same t_* helpers delegate to PHPUnit's assertions, so a failure
 *    fails the enclosing test method with the same name/detail.
 *
 * The scenario code (the test_*() functions in the *Test.php files) is
 * written once, against these helpers, and runs under both runners.
 */

require_once __DIR__ . '/../lib/Exception/SetupException.php';
require_once __DIR__ . '/../lib/Exception/RowException.php';
require_once __DIR__ . '/../lib/Service/Decimal.php';
require_once __DIR__ . '/../lib/Service/ExactJson.php';
require_once __DIR__ . '/../lib/Service/GrocyOverview.php';
require_once __DIR__ . '/../lib/Service/MealPlan.php';
require_once __DIR__ . '/../lib/Service/RowPipeline.php';
require_once __DIR__ . '/../lib/Service/ImportProgress.php';
require_once __DIR__ . '/../lib/Service/Importer.php';
require_once __DIR__ . '/../lib/Service/QueueService.php';
require_once __DIR__ . '/../lib/Service/Units.php';

$GLOBALS['__t_pass'] = 0;
$GLOBALS['__t_fail'] = 0;

function t_under_phpunit(): bool {
    return defined('GROCYCOMPANION_PHPUNIT');
}

function t_pass(string $name): void {
    if (t_under_phpunit()) {
        return; // PHPUnit tracks pass/fail itself
    }
    $GLOBALS['__t_pass']++;
    echo "  ok   - $name\n";
}

function t_fail(string $name, string $detail): void {
    if (t_under_phpunit()) {
        \PHPUnit\Framework\Assert::fail($name . ' — ' . $detail);
    }
    $GLOBALS['__t_fail']++;
    echo "  FAIL - $name\n";
    echo "         $detail\n";
}

function t_assert(bool $cond, string $name, string $detail = 'assertion failed'): void {
    if (t_under_phpunit()) {
        \PHPUnit\Framework\Assert::assertTrue(
            $cond,
            $name . ($detail === 'assertion failed' ? '' : ' — ' . $detail),
        );
        return;
    }
    $cond ? t_pass($name) : t_fail($name, $detail);
}

function t_eq(mixed $expected, mixed $actual, string $name): void {
    if (t_under_phpunit()) {
        \PHPUnit\Framework\Assert::assertSame($expected, $actual, $name);
        return;
    }
    if ($expected === $actual) {
        t_pass($name);
    } else {
        t_fail($name, 'expected: ' . var_export($expected, true) . ' | actual: ' . var_export($actual, true));
    }
}

function t_throws(callable $fn, string $exceptionClass, string $needle, string $name): void {
    if (t_under_phpunit()) {
        try {
            $fn();
        } catch (\Throwable $e) {
            \PHPUnit\Framework\Assert::assertInstanceOf($exceptionClass, $e, $name);
            if ($needle !== '') {
                \PHPUnit\Framework\Assert::assertStringContainsString(
                    $needle,
                    $e->getMessage(),
                    $name . ' (message)',
                );
            }
            return;
        }
        \PHPUnit\Framework\Assert::fail($name . ' — no exception thrown (expected ' . $exceptionClass . ')');
        return;
    }
    try {
        $fn();
        t_fail($name, "no exception thrown (expected $exceptionClass)");
    } catch (\Throwable $e) {
        if (!($e instanceof $exceptionClass)) {
            t_fail($name, 'wrong exception: ' . get_class($e) . ': ' . $e->getMessage());
            return;
        }
        if ($needle !== '' && !str_contains($e->getMessage(), $needle)) {
            t_fail($name, 'message missing ' . json_encode($needle) . ': ' . $e->getMessage());
            return;
        }
        t_pass($name);
    }
}
