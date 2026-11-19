/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue'
import Settings from './components/Settings.vue'
import { loadState } from '@nextcloud/initial-state'
import './main.css'

const app = createApp(Settings, {
	initialConfig: loadState('grocycompanion', 'config'),
})

app.mount('#grocycompanion-settings-root')
