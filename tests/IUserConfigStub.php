<?php

/**
 * Minimal OCP\Config\IUserConfig stub for the standalone test runner (no
 * composer / no Nextcloud server on the machine). It declares only the
 * user-value methods the app services use, with the exact NC 32+
 * signatures (userId FIRST — the argument order the assertions pin).
 *
 * When the real interface is available (PHPUnit with nextcloud/ocp, or a
 * server bootstrap), this file is not loaded.
 */

namespace OCP\Config;

interface IUserConfig {
    public function getValueString(string $userId, string $app, string $key, string $default = '', bool $lazy = false): string;

    public function setValueString(string $userId, string $app, string $key, string $value, bool $lazy = false, int $flags = 0): bool;

    public function deleteUserConfig(string $userId, string $app, string $key): void;
}
