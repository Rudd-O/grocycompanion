<?php

/**
 * Minimal OCP\IConfig stub for the standalone test runner (no composer /
 * no Nextcloud server on the machine). It declares only the user-value
 * methods the app services use, with the exact v30–v35 signatures
 * (userId FIRST — the argument order the assertions pin).
 *
 * When the real interface is available (PHPUnit with nextcloud/ocp, or a
 * server bootstrap), this file is not loaded.
 */

namespace OCP;

interface IConfig {
    public function setUserValue($userId, $appName, $key, $value, $preCondition = null);

    public function getUserValue($userId, $appName, $key, $default = '');

    public function deleteUserValue($userId, $appName, $key);
}
