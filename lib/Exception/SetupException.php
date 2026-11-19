<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Exception;

/**
 * Configuration, connection or authentication problem.
 *
 * Equivalent of the CLI's SetupError (exit code 2). In the app this maps to
 * the JSON status "setup_error".
 */
class SetupException extends \Exception {
}
