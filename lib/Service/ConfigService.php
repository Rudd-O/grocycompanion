<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

use OCP\Config\IUserConfig;

/**
 * Nextcloud-native configuration: per-user values via IUserConfig (the
 * IConfig user-value methods are deprecated since NC 33), replacing
 * the CLI's ~/.config/import-grocy.json.
 *
 * The Nextcloud credentials are no longer needed — the rows live in the
 * app's own per-user queue (QueueService), not in a Nextcloud Tables table.
 *
 * Keys (per user, app id "grocycompanion"):
 *   grocy_base_url  — e.g. https://grocy.example.org/
 *   grocy_api_key   — Grocy API key
 */
final class ConfigService {
    private const APP = 'grocycompanion';

    /** Legacy keys from the Tables-based version, cleaned up on save. */
    private const LEGACY_KEYS = ['table_id', 'auto_import'];

    public function __construct(private readonly IUserConfig $config) {
    }

    /**
     * @return array{
     *   grocy_base_url: string,
     *   grocy_api_key: string
     * }
     */
    public function forUser(string $userId): array {
        // IUserConfig rejects an empty user id (NC 33+), and the
        // controllers pass '' when nobody is logged in: an empty store,
        // not an error.
        if ($userId === '') {
            return ['grocy_base_url' => '', 'grocy_api_key' => ''];
        }
        return [
            'grocy_base_url' => $this->config->getValueString($userId, self::APP, 'grocy_base_url'),
            'grocy_api_key' => $this->config->getValueString($userId, self::APP, 'grocy_api_key'),
        ];
    }

    /**
     * Save the values entered in the settings form.
     *
     * An empty Grocy API key keeps the previously stored one (the raw key is
     * never sent back to the client, so the form can only set or replace it).
     *
     * @param array<string, mixed> $values
     * @return array{
     *   grocy_base_url: string,
     *   grocy_api_key: string
     * }
     */
    public function save(string $userId, array $values): array {
        if ($userId === '') {
            return ['grocy_base_url' => '', 'grocy_api_key' => '']; // nobody is logged in
        }
        $grocyBaseUrl = trim((string)($values['grocy_base_url'] ?? ''));
        $grocyApiKey = (string)($values['grocy_api_key'] ?? '');
        if ($grocyApiKey === '') {
            $grocyApiKey = $this->config->getValueString($userId, self::APP, 'grocy_api_key');
        }

        $this->config->setValueString($userId, self::APP, 'grocy_base_url', $grocyBaseUrl);
        $this->config->setValueString($userId, self::APP, 'grocy_api_key', $grocyApiKey);

        // The Tables-based version stored more keys; drop them so the
        // upgrade does not leave dead values behind.
        foreach (self::LEGACY_KEYS as $key) {
            $this->config->deleteUserConfig($userId, self::APP, $key);
        }

        return $this->forUser($userId);
    }
}
