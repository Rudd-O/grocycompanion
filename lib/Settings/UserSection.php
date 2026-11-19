<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Settings;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

/**
 * The "Grocy companion" section in Personal settings.
 *
 * Implements IIconSection (the abstract OCP\Settings\Section base class
 * was removed from the server) so this works on Nextcloud 30-35.
 */
class UserSection implements IIconSection {
    public function __construct(
        private readonly IL10N $l10n,
        private readonly IURLGenerator $urlGenerator,
    ) {
    }

    public function getID(): string {
        return 'grocycompanion';
    }

    public function getName(): string {
        return $this->l10n->t('Grocy companion');
    }

    public function getPriority(): int {
        return 75;
    }

    public function getIcon(): string {
        return $this->urlGenerator->imagePath('grocycompanion', 'app.svg');
    }
}
