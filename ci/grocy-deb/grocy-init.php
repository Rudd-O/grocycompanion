<?php

declare(strict_types=1);

/**
 * First-boot schema migration for the grocy-deb image (run by the image's
 * entrypoint, grocy-entrypoint.sh). Runs Grocy's DatabaseMigrationService —
 * the same migrations the web UI's system page runs — so a fresh container
 * comes up with the full schema (and the default admin user, migration
 * 0027), and an upgraded container applies the new version's migrations at
 * boot. Idempotent: already-applied migrations are skipped.
 *
 * The data path and the app root are located the same way the CI seed
 * script's in-container bootstrap (ci/grocy-bootstrap.php) locates them.
 */

function gi_init_find_datapath(): string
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
    fwrite(STDERR, "grocy-init: cannot locate the data path (config.php)\n");
    exit(1);
}

function gi_init_find_app_root(): string
{
    foreach (['/opt/grocy', '/app/www', '/grocy', '/usr/share/grocy'] as $candidate) {
        if (file_exists($candidate . '/config-dist.php')) {
            return $candidate;
        }
    }
    fwrite(STDERR, "grocy-init: cannot locate the grocy app root (config-dist.php)\n");
    exit(1);
}

$datapath = gi_init_find_datapath();
$appRoot = gi_init_find_app_root();
define('GROCY_DATAPATH', $datapath);
define('GROCY_IS_EMBEDDED_INSTALL', false);

require $appRoot . '/packages/autoload.php';
require $datapath . '/config.php';
require $appRoot . '/config-dist.php';

try {
    \Grocy\Services\DatabaseMigrationService::GetInstance()->MigrateDatabase();
    echo "grocy-init: schema migration done\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'grocy-init: migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
