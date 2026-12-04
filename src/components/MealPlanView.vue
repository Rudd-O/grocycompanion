<script setup>
import { ref, computed, onMounted } from 'vue'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import { api } from '../api.js'

const props = defineProps({
	initialConfig: { type: Object, default: () => ({}) },
	settingsUrl: { type: String, default: '' },
})

const config = ref({
	grocy_base_url: props.initialConfig?.grocy_base_url ?? '',
	has_api_key: props.initialConfig?.has_api_key ?? false,
})

// The meal plan payload (null until fetched): per-product needs of the
// next 15 days (the server's meal_plan document — products[].{needed,
// available, short, entries, lots}).
const data = ref(null)
const loading = ref(false)
const error = ref('')
const fetchedAt = ref(null)

const hasConfig = computed(() =>
	config.value.grocy_base_url !== '' && config.value.has_api_key === true)

async function fetchMealPlan() {
	loading.value = true
	error.value = ''
	try {
		const result = await api.mealPlan()
		if (result.status === 'ok') {
			data.value = result
			fetchedAt.value = new Date()
		} else {
			error.value = result.message
		}
	} catch (err) {
		error.value = err.message
	} finally {
		loading.value = false
	}
}

onMounted(() => {
	if (hasConfig.value) {
		fetchMealPlan()
	}
})

function products() {
	return data.value?.meal_plan?.products ?? []
}

function entryDetail(entry) {
	const parts = [entry.day, entry.source]
	if (entry.note !== '') {
		parts.push(`“${entry.note}”`)
	}
	return parts.join(' · ')
}

// The unit label for a product's need/have/short amounts (all in the
// stock unit); empty when the product carries no stock unit.
function stockUnit(product) {
	return product.stock_unit !== '' ? ` ${product.stock_unit}` : ''
}

function fetchedLabel() {
	if (fetchedAt.value === null) {
		return ''
	}
	return fetchedAt.value.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
}
</script>

<template>
	<div class="grocycompanion">
		<div class="grocycompanion__header">
			<div class="grocycompanion__title">
				<h2>Meal plan</h2>
				<p class="grocycompanion__subtitle">
					What the next 15 days need, and what is already in stock.
					<template v-if="fetchedAt">
						Updated at {{ fetchedLabel() }}
						({{ data?.today }} – {{ data?.window_end }}).
					</template>
				</p>
			</div>
			<div class="grocycompanion__actions">
				<NcButton v-if="hasConfig"
					:disabled="loading"
					@click="fetchMealPlan">
					<NcLoadingIcon v-if="loading" :size="20" class="grocycompanion__spinner" />
					{{ loading ? 'Refreshing…' : 'Refresh' }}
				</NcButton>
			</div>
		</div>

		<div v-if="!hasConfig" class="grocycompanion__needs-config">
			<h3>Configuration needed</h3>
			<p>
				The meal plan reads your Grocy instance. To show it, fill in the
				values listed below on the settings page:
			</p>
			<ul class="grocycompanion__needs-config-missing">
				<li v-if="config.grocy_base_url === ''">Grocy base URL</li>
				<li v-if="config.has_api_key !== true">Grocy API key</li>
			</ul>
			<NcButton v-if="settingsUrl"
				:href="settingsUrl">
				Open settings
			</NcButton>
			<p v-else class="grocycompanion__needs-config-fallback">
				Nextcloud settings → Personal settings → Grocy companion
			</p>
		</div>

		<template v-else>
			<div v-if="error" class="grocycompanion__banner">
				<NcNoteCard type="error" :text="error" />
			</div>

			<template v-if="data">
				<div class="grocycompanion__metrics">
					<div class="grocycompanion__metric">
						<span class="grocycompanion__metric-value">{{ data.meal_plan.products_total }}</span>
						<span class="grocycompanion__metric-label">Products</span>
						<span class="grocycompanion__metric-sub">needed in the window</span>
					</div>
					<div class="grocycompanion__metric">
						<span class="grocycompanion__metric-value">{{ data.meal_plan.products_with_shortfall }}</span>
						<span class="grocycompanion__metric-label">To shop for</span>
						<span class="grocycompanion__metric-sub">stock does not cover the need</span>
					</div>
				</div>

				<p v-if="products().length === 0" class="grocycompanion__overview-empty">
					Nothing is planned for {{ data.today }} – {{ data.window_end }}.
				</p>

				<section v-for="product in products()"
					:key="product.id"
					class="grocycompanion__mealplan-product">
					<div class="grocycompanion__mealplan-head">
						<h3 class="grocycompanion__mealplan-name">
							{{ product.name }}
						</h3>
						<div class="grocycompanion__mealplan-numbers">
							<span class="grocycompanion__mealplan-needed">
								need {{ product.needed }}{{ stockUnit(product) }}
							</span>
							<span class="grocycompanion__mealplan-available">
								· have {{ product.available }}{{ stockUnit(product) }}
							</span>
							<span v-if="product.short !== '0'"
								class="grocycompanion__mealplan-short">
								· short {{ product.short }}{{ stockUnit(product) }}
							</span>
						</div>
					</div>

					<div class="grocycompanion__mealplan-cols">
						<div>
							<h4>Needed from the plan</h4>
							<ul class="grocycompanion__mealplan-entries">
								<li v-for="(entry, i) in product.entries" :key="i">
									<div class="grocycompanion__mealplan-entry-row">
										<span class="grocycompanion__overview-detail">{{ entryDetail(entry) }}</span>
										<span class="grocycompanion__mealplan-entry-amount">
											{{ entry.amount }} {{ entry.converted ? product.stock_unit : entry.unit }}
										</span>
									</div>
									<!-- Informational line: a position whose unit has
										no conversion into the stock unit is shown in its
										own unit and not counted in the need. -->
									<p v-if="!entry.converted" class="grocycompanion__mealplan-entry-flag">
										{{ product.name }}: no conversion from {{ entry.unit }} to {{ product.stock_unit }} available — not counted in the need
									</p>
								</li>
							</ul>
						</div>

						<div>
							<h4>In stock</h4>
							<p v-if="product.lots.length === 0" class="grocycompanion__product-notinstock">
								{{ product.name }} is not in stock.
							</p>
							<!-- One multi-line row per lot: the amount and where
								it sits, then the dates. (No column grid — it
								overflowed the card on narrow screens.) -->
							<ul v-else class="grocycompanion__mealplan-lots">
								<li v-for="(lot, i) in product.lots" :key="i">
									<div class="grocycompanion__mealplan-lot-line">
										<span class="grocycompanion__mealplan-lot-amount">
											{{ lot.amount }} {{ lot.unit }}
										</span>
										<span v-if="lot.location !== ''" class="grocycompanion__mealplan-lot-location">
											— {{ lot.location }}
										</span>
									</div>
									<div class="grocycompanion__mealplan-lot-dates">
										<span>Purchased {{ lot.purchased_date || '—' }}</span>
										<span v-if="lot.best_before_date !== ''">· Expires {{ lot.best_before_date }}</span>
									</div>
								</li>
							</ul>
						</div>
					</div>
				</section>
			</template>
		</template>
	</div>
</template>
