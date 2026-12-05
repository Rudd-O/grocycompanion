<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

\OCP\Util::addScript('grocycompanion', 'grocycompanion-main');
\OCP\Util::addStyle('grocycompanion', 'grocycompanion-main');
?>
<!-- Same page pattern as other modern apps: the Vue app mounts onto the
     core-provided #content element (main.js → app.mount('#content')) and
     the App component renders NcContent with the app navigation; each
     screen renders its own NcAppContent, which produces the standard
     #content-vue white panel and the main#app-content-vue content area
     (a non-scrolling flex column — the Files app's mechanism; the
     screen's header stays put while its scroll region scrolls).
     Whatever this template outputs is replaced when the app mounts. -->
