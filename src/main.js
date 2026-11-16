/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue'
import App from './components/App.vue'
import { loadState } from '@nextcloud/initial-state'
import './main.css'

const app = createApp(App, {
	initialConfig: loadState('grocyimporter', 'config'),
	// The user's stored import queue (plain row objects) — the grid
	// restores these on load.
	initialQueue: loadState('grocyimporter', 'queue'),
	settingsUrl: loadState('grocyimporter', 'settingsUrl'),
})

// Mount onto the core-provided #content element. The App component
// renders NcContent/NcAppContent, which produce the standard
// #content-vue white panel and the scrollable main#app-content-vue
// content area.
app.mount('#content')
