/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue'
import App from './components/App.vue'
import { loadState } from '@nextcloud/initial-state'
import './main.css'

// Both screens (Overview and Bulk import) render from the same template
// and bundle; the server tells the app which screen the route is (the
// 'view' initial state) plus the sidebar link URLs.
const app = createApp(App, {
	view: loadState('grocycompanion', 'view'),
	initialConfig: loadState('grocycompanion', 'config'),
	// The user's stored import queue (plain row objects) — the Bulk import
	// screen's grid restores these on load. The Overview route provides no
	// 'queue' state, so the fallback keeps loadState from throwing there.
	initialQueue: loadState('grocycompanion', 'queue', []),
	navUrls: loadState('grocycompanion', 'navUrls'),
	settingsUrl: loadState('grocycompanion', 'settingsUrl'),
})

// Mount onto the core-provided #content element. The App component
// renders NcContent with the app navigation (sidebar) and NcAppContent,
// which produce the standard #content-vue white panel, the sidebar column
// and the scrollable main#app-content-vue content area.
app.mount('#content')
