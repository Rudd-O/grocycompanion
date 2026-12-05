<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * One-shot Grocy bootstrap for the CI seed (ci/seed-grocy.sh), run INSIDE
 * the grocy container. Two things, both idempotent:
 *
 *  1. Run the schema migrations. A fresh container never reaches grocy's
 *     PHP root route (the web root serves the SPA directly for "/"), so
 *     the database stays empty until something triggers the migration —
 *     this script is that something.
 *  2. Install the fixed test API key when the api_keys table is empty
 *     (a fresh grocy ships without any API key).
 *
 * The key is read from GROCY_SEED_KEY (falls back to the value the test
 * suites default to).
 */

function gi_find_datapath(): string
{
    $env = getenv('GROCY_DATAPATH');
    if ($env !== false && is_dir($env) && file_exists($env . '/config.php')) {
        return $env;
    }
    foreach (['/config/data', '/app/www/data'] as $candidate) {
        if (file_exists($candidate . '/config.php')) {
            return $candidate;
        }
    }
    fwrite(STDERR, "grocy-bootstrap: cannot locate the data path (config.php)\n");
    exit(1);
}

function gi_find_app_root(): string
{
    foreach (['/app/www', '/grocy', '/usr/share/grocy', '/opt/grocy'] as $candidate) {
        if (file_exists($candidate . '/config-dist.php')) {
            return $candidate;
        }
    }
    fwrite(STDERR, "grocy-bootstrap: cannot locate the grocy app root (config-dist.php)\n");
    exit(1);
}

$datapath = gi_find_datapath();
$appRoot = gi_find_app_root();
define('GROCY_DATAPATH', $datapath);
define('GROCY_IS_EMBEDDED_INSTALL', false);

require $appRoot . '/packages/autoload.php';
require $datapath . '/config.php';
require $appRoot . '/config-dist.php';

try {
    $service = \Grocy\Services\DatabaseMigrationService::GetInstance();
    $service->MigrateDatabase();
    echo "grocy-bootstrap: schema migration done\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'grocy-bootstrap: migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $datapath . '/grocy.db');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$statement = $pdo->query('SELECT COUNT(*) FROM api_keys');
$keyCount = (int)$statement->fetchColumn();

if ($keyCount === 0) {
    $key = getenv('GROCY_SEED_KEY');
    if ($key === false || $key === '') {
        $key = '1c7ff45ddc8c3661735bd201787fa0c09acf043420392801';
    }
    $statement = $pdo->prepare(
        'INSERT INTO api_keys (api_key, user_id, expires, row_created_timestamp, key_type, description)
         VALUES (?, 1, "2999-12-31 23:59:59", datetime("now"), "default", "grocycompanion test key")'
    );
    $statement->execute([$key]);
    echo "grocy-bootstrap: test API key installed\n";
} else {
    echo "grocy-bootstrap: API key already present ($keyCount rows)\n";
}
