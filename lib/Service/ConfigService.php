<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

use OCP\IConfig;

/**
 * Nextcloud-native configuration: per-user values via IConfig, replacing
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

    public function __construct(private readonly IConfig $config) {
    }

    /**
     * @return array{
     *   grocy_base_url: string,
     *   grocy_api_key: string
     * }
     */
    public function forUser(string $userId): array {
        return [
            'grocy_base_url' => $this->config->getUserValue($userId, self::APP, 'grocy_base_url'),
            'grocy_api_key' => $this->config->getUserValue($userId, self::APP, 'grocy_api_key'),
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
        $grocyBaseUrl = trim((string)($values['grocy_base_url'] ?? ''));
        $grocyApiKey = (string)($values['grocy_api_key'] ?? '');
        if ($grocyApiKey === '') {
            $grocyApiKey = $this->config->getUserValue($userId, self::APP, 'grocy_api_key');
        }

        $this->config->setUserValue($userId, self::APP, 'grocy_base_url', $grocyBaseUrl);
        $this->config->setUserValue($userId, self::APP, 'grocy_api_key', $grocyApiKey);

        // The Tables-based version stored more keys; drop them so the
        // upgrade does not leave dead values behind.
        foreach (self::LEGACY_KEYS as $key) {
            $this->config->deleteUserValue($userId, self::APP, $key);
        }

        return $this->forUser($userId);
    }
}
