<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Rendered inside Personal settings → Grocy companion. The form posts to
 * the same /config endpoint as the app page.
 */

\OCP\Util::addScript('grocycompanion', 'grocycompanion-settings');
\OCP\Util::addStyle('grocycompanion', 'grocycompanion-settings');
?>
<div id="grocycompanion-settings-root"></div>
