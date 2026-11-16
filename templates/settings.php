<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Rendered inside Personal settings → Grocy Importer. The form posts to
 * the same /config endpoint as the app page.
 */

\OCP\Util::addScript('grocyimporter', 'grocyimporter-settings');
\OCP\Util::addStyle('grocyimporter', 'grocyimporter-settings');
?>
<div id="grocyimporter-settings-root"></div>
