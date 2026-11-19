<script setup>
import { NcAppNavigation, NcAppNavigationItem, NcAppNavigationSpacer, NcAppContent, NcContent, NcIconSvgWrapper } from '@nextcloud/vue'
import OverviewView from './OverviewView.vue'
import ImportView from './ImportView.vue'

const props = defineProps({
	// Which screen this route is: 'overview' (the default main screen) or
	// 'import' (the queue/preview/import surface).
	view: { type: String, default: 'overview' },
	initialConfig: { type: Object, default: () => ({}) },
	// The user's stored queue rows (plain row objects) — restored by the
	// Bulk import screen's grid on load.
	initialQueue: { type: Array, default: () => [] },
	// The sidebar link URLs (server-generated, both screens).
	navUrls: { type: Object, default: () => ({ overview: '', import: '' }) },
	settingsUrl: { type: String, default: '' },
})

// Material icon paths for the sidebar items (NcIconSvgWrapper renders a
// 24×24 fill path).
const OVERVIEW_ICON = 'M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z'
const IMPORT_ICON = 'M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z'

const isOverview = props.view === 'overview'
</script>

<template>
	<NcContent app-name="grocycompanion">
		<NcAppNavigation aria-label="Grocy companion">
			<NcAppNavigationItem name="Overview"
				:href="navUrls.overview"
				:active="isOverview">
				<template #icon>
					<NcIconSvgWrapper :path="OVERVIEW_ICON" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem name="Bulk import"
				:href="navUrls.import"
				:active="!isOverview">
				<template #icon>
					<NcIconSvgWrapper :path="IMPORT_ICON" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationSpacer />
		</NcAppNavigation>
		<NcAppContent>
			<OverviewView v-if="isOverview"
				:initial-config="initialConfig"
				:settings-url="settingsUrl" />
			<ImportView v-else
				:initial-config="initialConfig"
				:initial-queue="initialQueue"
				:settings-url="settingsUrl" />
		</NcAppContent>
	</NcContent>
</template>
