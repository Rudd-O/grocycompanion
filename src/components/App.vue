<script setup>
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationSpacer from '@nextcloud/vue/components/NcAppNavigationSpacer'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import OverviewView from './OverviewView.vue'
import MealPlanView from './MealPlanView.vue'
import ShortfallView from './ShortfallView.vue'
import ImportView from './ImportView.vue'

const props = defineProps({
	// Which screen this route is: 'overview' (the default main screen),
	// 'meal_plan' (the next-15-days needs + stock view), 'shortfall'
	// (the shopping-list additions the plan still misses) or 'import'
	// (the queue/preview/import surface).
	view: { type: String, default: 'overview' },
	initialConfig: { type: Object, default: () => ({}) },
	// The user's stored queue rows (plain row objects) — restored by the
	// Bulk import screen's grid on load.
	initialQueue: { type: Array, default: () => [] },
	// The sidebar link URLs (server-generated, every screen).
	navUrls: { type: Object, default: () => ({ overview: '', mealPlan: '', shortfall: '', import: '' }) },
	settingsUrl: { type: String, default: '' },
})

// Material icon paths for the sidebar items (NcIconSvgWrapper renders a
// 24×24 fill path).
const OVERVIEW_ICON = 'M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z'
const MEAL_PLAN_ICON = 'M11 9H9V2H7v7H5V2H3v7c0 2.12 1.66 3.84 3.75 3.97V22h2.5v-9.03C11.34 12.84 13 11.12 13 9V2h-2v7zm5-3v8h2.5v8H21V6c0-1.66-1.34-3-3-3z'
const SHORTFALL_ICON = 'M7 18c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zM1 2v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.14 0-.25-.11-.25-.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.58-6.49c.08-.14.12-.31.12-.48 0-.55-.45-1-1-1H5.21l-.94-2H1zm16 16c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2z'
const IMPORT_ICON = 'M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z'

const isOverview = props.view === 'overview'
const isMealPlan = props.view === 'meal_plan'
const isShortfall = props.view === 'shortfall'
const isImport = props.view === 'import'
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
			<NcAppNavigationItem name="Meal plan"
				:href="navUrls.mealPlan"
				:active="isMealPlan">
				<template #icon>
					<NcIconSvgWrapper :path="MEAL_PLAN_ICON" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem name="Shortfall"
				:href="navUrls.shortfall"
				:active="isShortfall">
				<template #icon>
					<NcIconSvgWrapper :path="SHORTFALL_ICON" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem name="Bulk import"
				:href="navUrls.import"
				:active="isImport">
				<template #icon>
					<NcIconSvgWrapper :path="IMPORT_ICON" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationSpacer />
		</NcAppNavigation>
		<OverviewView v-if="isOverview"
			:initial-config="initialConfig"
			:settings-url="settingsUrl" />
		<MealPlanView v-else-if="isMealPlan"
			:initial-config="initialConfig"
			:settings-url="settingsUrl" />
		<ShortfallView v-else-if="isShortfall"
			:initial-config="initialConfig"
			:settings-url="settingsUrl" />
		<ImportView v-else
			:initial-config="initialConfig"
			:initial-queue="initialQueue"
			:settings-url="settingsUrl" />
	</NcContent>
</template>
