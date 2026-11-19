<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Exception;

/**
 * A single table row cannot be imported.
 *
 * Equivalent of the CLI's RowError: errors are collected per row, all of
 * them are reported, and nothing is written (strict all-or-nothing
 * validation).
 */
class RowException extends \Exception {
}
