<script setup>
import { ref, computed, onMounted } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../api.js'
import { unitForm } from '../units.js'

// The material-design refresh arrow (NcIconSvgWrapper renders a 24×24
// fill path, scaled to the icon slot's 20 px).
const REFRESH_ICON = 'M17.65 6.35C16.2 4.9 14.21 4 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08c-.82 2.33-3.04 4-5.65 4-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z'

const props = defineProps({
	initialConfig: { type: Object, default: () => ({}) },
	settingsUrl: { type: String, default: '' },
})

const config = ref({
	grocy_base_url: props.initialConfig?.grocy_base_url ?? '',
	has_api_key: props.initialConfig?.has_api_key ?? false,
})

// The meal plan payload (null until fetched): per-product needs of the
// next 15 days (the server's meal_plan document —
// products[].{needed, available, shopping_available, short, entries,
// unconverted, lots, shopping}, plus the units map that picks the
// singular / plural form of a unit per displayed amount). The
// unconverted entries are the recipe positions Grocy checks as "any
// amount in stock" whose unit has no conversion into the product's
// stock unit: they count as zero, and the box states them in their
// own units with a "maybe short" clause.
const data = ref(null)
const loading = ref(false)
const error = ref('')

// The collapsed product rows (product id → true) — the rows are open by
// default — and the list's view tab: "all" (everything the window needs)
// or "short" (only what needs shopping). The two tabs' buttons (the
// arrow-key navigation moves the focus between them).
const collapsed = ref({})
const view = ref('all')
const tabAll = ref(null)
const tabShort = ref(null)

const hasConfig = computed(() =>
	config.value.grocy_base_url !== '' && config.value.has_api_key === true)

async function fetchMealPlan() {
	loading.value = true
	error.value = ''
	try {
		const result = await api.mealPlan()
		if (result.status === 'ok') {
			data.value = result
		} else {
			error.value = result.message
		}
	} catch (err) {
		error.value = err.message
	} finally {
		loading.value = false
	}
}

/** The Refresh button: re-fetches the document. */
function refresh() {
	fetchMealPlan()
}

onMounted(() => {
	if (hasConfig.value) {
		fetchMealPlan()
	}
})

function products() {
	return data.value?.meal_plan?.products ?? []
}

/** The rows the list shows: the server's order, under the active tab —
 * "short" keeps only the products that need shopping (a non-zero
 * shortfall or unconvertible positions; the latter may need shopping
 * while their counted shortfall is zero). */
function rows() {
	let list = products()
	if (view.value === 'short') {
		list = list.filter((p) => p.short !== '0' || p.unconverted.length > 0)
	}
	return list
}

/** The "To shop for" tab's count: the products the tab lists — the same
 * predicate as rows(), so the number on the tab and the boxes below it
 * always agree. */
function shopCount() {
	return products().filter((p) => p.short !== '0' || p.unconverted.length > 0).length
}

/** Switch the view tab, optionally moving the focus to its button (the
 * arrow-key navigation). */
function selectView(next, focus = false) {
	view.value = next
	if (focus) {
		const el = next === 'all' ? tabAll.value : tabShort.value
		if (el) {
			el.focus()
		}
	}
}

/** The tab pattern's key navigation: the arrows move between the two
 * tabs (switching the view and the focus), Home/End jump to the first/
 * last tab. */
function onTabKeydown(event) {
	if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
		return
	}
	event.preventDefault()
	if (event.key === 'Home') {
		selectView('all', true)
	} else if (event.key === 'End') {
		selectView('short', true)
	} else {
		selectView(view.value === 'all' ? 'short' : 'all', true)
	}
}

function units() {
	return data.value?.meal_plan?.units ?? {}
}

/** "1900 grams" — the amount with its unit in the right form (the unit
 * part omitted when it is empty). */
function amountLabel(amount, unit) {
	const form = unitForm(amount, unit, units())
	return form === '' ? amount : `${amount} ${form}`
}

/** The need sentence's amount part: the counted need in the stock
 * unit — or, when nothing is counted for the product, the
 * unconvertible positions' amounts in their own units ("4.5
 * tablespoon"), which is what the recipe actually asks for. */
function needLabel(product) {
	if (product.needed !== '0' || product.unconverted.length === 0) {
		return amountLabel(product.needed, product.stock_unit)
	}
	return product.unconverted.map((u) => amountLabel(u.amount, u.unit)).join(', ')
}

function isOpen(product) {
	return !collapsed.value[product.id]
}

function toggle(product) {
	collapsed.value[product.id] = !collapsed.value[product.id]
}

/** An entry's source cell: the source, plus its note in quotes. */
function sourceDetail(entry) {
	const parts = [entry.source]
	if (entry.note !== '') {
		parts.push(`“${entry.note}”`)
	}
	return parts.join(' · ')
}
</script>

<template>
	<NcAppContent page-heading="Meal plan">
		<div class="grocycompanion__header">
			<div class="grocycompanion__header-title">
				<h2>Meal plan</h2>
				<span class="grocycompanion__mealplan-window">for the next 15 days</span>
			</div>
			<div class="grocycompanion__actions">
				<NcButton v-if="hasConfig"
					variant="tertiary"
					:aria-label="loading ? 'Refreshing…' : 'Refresh'"
					:disabled="loading"
					@click="refresh">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<NcIconSvgWrapper v-else :path="REFRESH_ICON" />
					</template>
				</NcButton>
			</div>
		</div>

		<div class="grocycompanion__scroll">
			<div class="grocycompanion">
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
						<!-- The two view tabs: everything the window needs and
							only what needs shopping — each carrying the count of
							the list it switches to (they replace the old metric
							cards and the "only what needs shopping" checkbox).
							The button-vue class exempts the buttons from the
							server's plain-button reset, the same way
							@nextcloud/vue buttons are exempted. -->
						<div class="grocycompanion__mealplan-tabs" role="tablist" aria-label="Meal plan view">
							<button type="button"
								id="grocycompanion-mealplan-tab-all"
								ref="tabAll"
								class="button-vue grocycompanion__mealplan-tab"
								:class="{ 'is-active': view === 'all' }"
								role="tab"
								:aria-selected="view === 'all' ? 'true' : 'false'"
								aria-controls="grocycompanion-mealplan-panel"
								:tabindex="view === 'all' ? 0 : -1"
								@click="selectView('all')"
								@keydown="onTabKeydown">
								<span class="grocycompanion__mealplan-tab-count">{{ products().length }}</span>
								<span class="grocycompanion__mealplan-tab-label">Products</span>
							</button>
							<button type="button"
								id="grocycompanion-mealplan-tab-short"
								ref="tabShort"
								class="button-vue grocycompanion__mealplan-tab"
								:class="{ 'is-active': view === 'short' }"
								role="tab"
								:aria-selected="view === 'short' ? 'true' : 'false'"
								aria-controls="grocycompanion-mealplan-panel"
								:tabindex="view === 'short' ? 0 : -1"
								title="Stock and the shopping list do not cover the need"
								@click="selectView('short')"
								@keydown="onTabKeydown">
								<span class="grocycompanion__mealplan-tab-count">{{ shopCount() }}</span>
								<span class="grocycompanion__mealplan-tab-label">To shop for</span>
							</button>
						</div>

						<p v-if="products().length === 0" class="grocycompanion__overview-empty"
							id="grocycompanion-mealplan-panel" role="tabpanel"
							:aria-labelledby="view === 'all' ? 'grocycompanion-mealplan-tab-all' : 'grocycompanion-mealplan-tab-short'">
							Nothing is planned for {{ data.today }} – {{ data.window_end }}.
						</p>

						<div v-else class="grocycompanion__mealplan"
							id="grocycompanion-mealplan-panel" role="tabpanel"
							:aria-labelledby="view === 'all' ? 'grocycompanion-mealplan-tab-all' : 'grocycompanion-mealplan-tab-short'">
							<p v-if="rows().length === 0" class="grocycompanion__overview-empty">
								Everything needed is in stock — nothing to shop for.
							</p>

							<div v-else class="grocycompanion__mealplan-list">
								<div v-for="product in rows()" :key="product.id"
									class="grocycompanion__mealplan-row"
									:class="{ 'is-open': isOpen(product) }">
									<!-- One box per product — and the entire box is
										the discloser: the name (with its chevron)
										and the need as one sentence live in one
										button (aria-expanded — the boxes are open
										by default). The button-vue class exempts
										it from the server's plain-button reset
										(width, padding, background), the same way
										@nextcloud/vue buttons are exempted. -->
									<button type="button"
										class="button-vue grocycompanion__mealplan-toggle"
										:aria-expanded="isOpen(product) ? 'true' : 'false'"
										@click="toggle(product)">
										<span class="grocycompanion__mealplan-name">
											<span class="grocycompanion__mealplan-name-chevron"
												aria-hidden="true">▸</span>{{ product.name }}
										</span>
										<!-- The need as one sentence: the needed
											amount with its unit (the unconvertible
											amounts in their own units when nothing
											is counted), then the shopping-list
											clause (the bare amount — the unit is
											already stated; only while the shopping
											list counts toward the need), then the
											shortfall clause in error red: ", maybe
											short" for a product whose recipe needs
											cannot be converted into its stock unit
											(the screen cannot judge it), else the
											bare shortfall while short. The spans
											follow "needed" directly, so there is
											no gap in the sentence. -->
										<span class="grocycompanion__mealplan-summary">{{ needLabel(product) }} needed<span v-if="product.shopping_available !== '0'">, {{ product.shopping_available }} on shopping list</span><span v-if="product.unconverted.length > 0" class="is-short">, maybe short</span><span v-else-if="product.short !== '0'" class="is-short">, {{ product.short }} short</span></span>
									</button>

									<!-- The row's detail (open by default): the
										plan's entries, the stock lots and the
										shopping-list entries as mini tables,
										stacked vertically (the stock and
										shopping tables are absent while the
										product has no lots / entries). -->
									<div v-if="isOpen(product)" class="grocycompanion__mealplan-detail">
										<div class="grocycompanion__mealplan-detail-cols">
											<table class="grocycompanion__mealplan-mini">
												<caption>Needed from the plan</caption>
												<thead>
													<tr>
														<th>Day</th>
														<th>Source</th>
														<th class="num">Amount</th>
													</tr>
												</thead>
												<tbody>
													<tr v-for="(entry, i) in product.entries" :key="i">
														<td class="day" data-label="Day"><span class="grocycompanion__mealplan-mini-value">{{ entry.day }}</span></td>
														<td data-label="Source"><span class="grocycompanion__mealplan-mini-value">{{ sourceDetail(entry) }}</span></td>
														<td class="num" data-label="Amount"><span class="grocycompanion__mealplan-mini-value">{{ amountLabel(entry.amount, entry.unit) }}</span></td>
													</tr>
												</tbody>
											</table>
											<table v-if="product.lots.length > 0" class="grocycompanion__mealplan-mini">
												<caption>In stock</caption>
												<thead>
													<tr>
														<th>Product</th>
														<th class="num">Amount</th>
														<th>Location</th>
														<th>Note</th>
														<th>Purchased</th>
														<th>Expires</th>
													</tr>
												</thead>
												<tbody>
													<tr v-for="(lot, i) in product.lots" :key="i">
														<td data-label="Product"><span class="grocycompanion__mealplan-mini-value">{{ lot.product || product.name }}</span></td>
														<td class="num" data-label="Amount"><span class="grocycompanion__mealplan-mini-value">{{ amountLabel(lot.amount, lot.unit) }}</span></td>
														<td data-label="Location"><span class="grocycompanion__mealplan-mini-value">{{ lot.location || '—' }}</span></td>
														<td data-label="Note"><span class="grocycompanion__mealplan-mini-value">{{ lot.note || '—' }}</span></td>
														<td data-label="Purchased"><span class="grocycompanion__mealplan-mini-value">{{ lot.purchased_date || '—' }}</span></td>
														<td data-label="Expires"><span class="grocycompanion__mealplan-mini-value">{{ lot.best_before_date || '—' }}</span></td>
													</tr>
												</tbody>
											</table>
											<table v-if="product.shopping.length > 0" class="grocycompanion__mealplan-mini">
												<caption>On the shopping list</caption>
												<thead>
													<tr>
														<th>Product</th>
														<th class="num">Amount</th>
														<th>List</th>
														<th>Note</th>
													</tr>
												</thead>
												<tbody>
													<tr v-for="(row, i) in product.shopping" :key="i">
														<td data-label="Product"><span class="grocycompanion__mealplan-mini-value">{{ row.product || product.name }}</span></td>
														<td class="num" data-label="Amount"><span class="grocycompanion__mealplan-mini-value">{{ amountLabel(row.amount, row.unit) }}</span></td>
														<td data-label="List"><span class="grocycompanion__mealplan-mini-value">{{ row.list || '—' }}</span></td>
														<td data-label="Note"><span class="grocycompanion__mealplan-mini-value">{{ row.note || '—' }}</span></td>
													</tr>
												</tbody>
											</table>
										</div>
									</div>
								</div>
							</div>
						</div>
					</template>
				</template>
			</div>
		</div>
	</NcAppContent>
</template>
