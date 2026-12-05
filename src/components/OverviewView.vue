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

// The overview payload (null until fetched): the server's summary
// document — products.total, expired_products.{total,items},
// due_chores.{total,items}.
const data = ref(null)
const loading = ref(false)
const error = ref('')
const fetchedAt = ref(null)

const hasConfig = computed(() =>
	config.value.grocy_base_url !== '' && config.value.has_api_key === true)

async function fetchOverview() {
	loading.value = true
	error.value = ''
	try {
		const result = await api.overview()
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
		fetchOverview()
		fetchReference()
	}
})

function expiredItems() {
	return data.value?.overview?.expired_products?.items ?? []
}

function dueItems() {
	return data.value?.overview?.due_chores?.items ?? []
}

function choreWhen(item) {
	return item.overdue_days === 0
		? 'due today'
		: `overdue by ${item.overdue_days} day${item.overdue_days === 1 ? '' : 's'}`
}

function fetchedLabel() {
	if (fetchedAt.value === null) {
		return ''
	}
	return fetchedAt.value.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
}

// --- Product search --------------------------------------------------------
// The autocomplete suggestions come from the reference payload (the same
// product list the import grid uses); the lot listing of a typed or
// selected product comes from the /product endpoint. Results are cached
// per product, so re-typing a name shows the listing instantly.
const reference = ref(null)
const query = ref('')
const highlighted = ref(-1)
const suggestionsOpen = ref(false)
// The product the result below the box belongs to (null while none),
// with the response's units map (the singular → plural forms the lot
// amounts display in).
const selectedName = ref(null)
const productResult = ref(null)
const productUnits = ref({})
const productLoading = ref(false)
const productError = ref('')
const productCache = new Map() // lower-cased name -> { product, units }
let fetchToken = 0

async function fetchReference() {
	try {
		const result = await api.reference()
		if (result.status === 'ok') {
			reference.value = result
		}
	} catch {
		// The grid on the import screen reports this; the search simply
		// has no suggestions without the product list.
	}
}

const productNames = computed(() =>
	(reference.value?.products ?? []).map((p) => p.name))

const suggestions = computed(() => {
	const prefix = query.value.trim().toLowerCase()
	if (prefix === '') {
		return []
	}
	return productNames.value
		.filter((name) => name.toLowerCase().startsWith(prefix))
		.slice(0, 8)
})

// The whole input equals an existing product name (case-insensitive).
function exactMatch() {
	const name = query.value.trim().toLowerCase()
	if (name === '') {
		return null
	}
	return productNames.value.find((p) => p.toLowerCase() === name) ?? null
}

async function loadProduct(name) {
	const key = name.toLowerCase()
	const cached = productCache.get(key)
	if (cached !== undefined) {
		productResult.value = cached.product
		productUnits.value = cached.units
		productError.value = ''
		return
	}
	const token = ++fetchToken
	productLoading.value = true
	productError.value = ''
	try {
		const result = await api.product(name)
		if (token !== fetchToken) {
			return // superseded by a newer input
		}
		if (result.status === 'ok') {
			productCache.set(key, {
				product: result.product,
				units: result.units ?? {},
			})
			productResult.value = result.product
			productUnits.value = result.units ?? {}
		} else {
			productResult.value = null
			productUnits.value = {}
			productError.value = result.message
		}
	} catch (err) {
		if (token === fetchToken) {
			productResult.value = null
			productUnits.value = {}
			productError.value = err.message
		}
	} finally {
		if (token === fetchToken) {
			productLoading.value = false
		}
	}
}

// Every keystroke updates the view below the box: an exact match shows
// that product's lots at once; anything else hides the result.
function onSearchInput() {
	highlighted.value = -1
	suggestionsOpen.value = suggestions.value.length > 0
	const name = exactMatch()
	if (name !== null) {
		selectedName.value = name
		loadProduct(name)
	} else {
		selectedName.value = null
		fetchToken++ // supersede any in-flight lookup
		productResult.value = null
		productUnits.value = {}
		productError.value = ''
	}
}

function onSearchKeydown(event) {
	if (!suggestionsOpen.value || suggestions.value.length === 0) {
		return
	}
	if (event.key === 'ArrowDown') {
		event.preventDefault()
		highlighted.value = (highlighted.value + 1) % suggestions.value.length
	} else if (event.key === 'ArrowUp') {
		event.preventDefault()
		highlighted.value = (highlighted.value - 1 + suggestions.value.length) % suggestions.value.length
	} else if (event.key === 'Enter' || event.key === 'Tab') {
		event.preventDefault()
		const name = suggestions.value[highlighted.value >= 0 ? highlighted.value : 0]
		if (name !== undefined) {
			selectProduct(name)
		}
	} else if (event.key === 'Escape') {
		suggestionsOpen.value = false
	}
}

// A suggestion was picked (mouse or keyboard): commit the name and show
// its lots below the box.
function selectProduct(name) {
	query.value = name
	selectedName.value = name
	suggestionsOpen.value = false
	highlighted.value = -1
	loadProduct(name)
}
</script>

<template>
	<NcAppContent page-heading="Overview">
		<div class="grocycompanion__header">
			<h2>Overview</h2>
			<div class="grocycompanion__actions">
				<NcButton v-if="hasConfig"
					variant="tertiary"
					:aria-label="loading ? 'Refreshing…' : 'Refresh'"
					:disabled="loading"
					@click="fetchOverview">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<NcIconSvgWrapper v-else :path="REFRESH_ICON" />
					</template>
				</NcButton>
			</div>
		</div>

		<div class="grocycompanion__scroll">
			<div class="grocycompanion">
				<p class="grocycompanion__subtitle">
					Your Grocy at a glance.
					<template v-if="fetchedAt">
						Updated at {{ fetchedLabel() }} ({{ data?.today }}).
					</template>
				</p>

				<div v-if="!hasConfig" class="grocycompanion__needs-config">
					<h3>Configuration needed</h3>
					<p>
						The overview reads your Grocy instance. To show it, fill in the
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

					<div v-if="data" class="grocycompanion__section grocycompanion__search-section">
						<h3>Product search</h3>
						<div class="grocycompanion__search">
							<input class="grocycompanion__search-input"
								v-model="query"
								type="text"
								placeholder="Search a product…"
								role="combobox"
								aria-autocomplete="list"
								:aria-expanded="suggestionsOpen"
								:aria-activedescendant="suggestionsOpen && highlighted >= 0 ? `grocycompanion-product-option-${highlighted}` : undefined"
								@input="onSearchInput"
								@keydown="onSearchKeydown"
								@focus="suggestionsOpen = suggestions.length > 0">
							<ul v-if="suggestionsOpen && suggestions.length > 0"
								class="grocycompanion__search-suggestions"
								role="listbox">
								<li v-for="(name, i) in suggestions"
									:key="name"
									:id="`grocycompanion-product-option-${i}`"
									role="option"
									:aria-selected="i === highlighted"
									class="grocycompanion__search-suggestion"
									:class="{ 'grocycompanion__search-suggestion--active': i === highlighted }"
									@mousedown.prevent="selectProduct(name)">
									{{ name }}
								</li>
							</ul>
						</div>

						<p v-if="productLoading" class="grocycompanion__product-loading">
							Loading lots…
						</p>
						<div v-if="productError" class="grocycompanion__banner">
							<NcNoteCard type="error" :text="productError" />
						</div>
						<section v-else-if="productResult" class="grocycompanion__product-result">
							<h4 class="grocycompanion__product-name">
								{{ productResult.name }}
								<template v-if="productResult.stock_unit !== ''">
									<span class="grocycompanion__product-unit">
										(stock unit: {{ productResult.stock_unit }})
									</span>
								</template>
							</h4>
							<p v-if="!productResult.in_stock" class="grocycompanion__product-notinstock">
								{{ productResult.name }} is not in stock.
							</p>
							<div v-else class="grocycompanion__lots">
								<div class="grocycompanion__lots-header" aria-hidden="true">
									<span>Amount</span>
									<span class="grocycompanion__lot-date">Purchased</span>
									<span class="grocycompanion__lot-date">Expires</span>
								</div>
								<ul class="grocycompanion__overview-list grocycompanion__overview-list--lots">
									<li v-for="(lot, i) in productResult.lots" :key="i">
										<span class="grocycompanion__lot-main">
											<span class="grocycompanion__lot-name">
												{{ lot.amount }} {{ unitForm(lot.amount, lot.unit, productUnits) }}
											</span>
											<span v-if="lot.location !== ''" class="grocycompanion__lot-sub">
												{{ lot.location }}
											</span>
										</span>
										<span class="grocycompanion__lot-date">
											{{ lot.purchased_date || '—' }}
										</span>
										<span class="grocycompanion__lot-date">
											{{ lot.best_before_date || '—' }}
										</span>
									</li>
								</ul>
							</div>
						</section>
					</div>

					<template v-if="data">
						<div class="grocycompanion__metrics">
							<div class="grocycompanion__metric">
								<span class="grocycompanion__metric-value">{{ data.overview.products.in_stock }}</span>
								<span class="grocycompanion__metric-label">Products</span>
								<span class="grocycompanion__metric-sub">in stock</span>
							</div>
							<div class="grocycompanion__metric">
								<span class="grocycompanion__metric-value">{{ data.overview.expired_products.total }}</span>
								<span class="grocycompanion__metric-label">Expired products</span>
								<span class="grocycompanion__metric-sub">stock past due</span>
							</div>
							<div class="grocycompanion__metric">
								<span class="grocycompanion__metric-value">{{ data.overview.due_chores.total }}</span>
								<span class="grocycompanion__metric-label">Chores due</span>
								<span class="grocycompanion__metric-sub">due today or in the past</span>
							</div>
						</div>

						<div class="grocycompanion__section">
							<h3>Expired products</h3>
							<p v-if="expiredItems().length === 0" class="grocycompanion__overview-empty">
								Nothing is past its best-before date.
							</p>
							<ul v-else class="grocycompanion__overview-list">
								<li v-for="product in expiredItems()" :key="product.name">
									<span class="grocycompanion__overview-name">{{ product.name }}</span>
									<span class="grocycompanion__overview-detail">
										expired since {{ product.best_before_date }}
										<template v-if="product.unit !== ''">
											· {{ product.amount }} {{ unitForm(product.amount, product.unit, data.units ?? {}) }} left
										</template>
									</span>
								</li>
							</ul>
						</div>

						<div class="grocycompanion__section">
							<h3>Chores due</h3>
							<p v-if="dueItems().length === 0" class="grocycompanion__overview-empty">
								No chores are due.
							</p>
							<ul v-else class="grocycompanion__overview-list">
								<li v-for="chore in dueItems()" :key="chore.name">
									<span class="grocycompanion__overview-name">{{ chore.name }}</span>
									<span class="grocycompanion__overview-detail">
										{{ choreWhen(chore) }}
										· due date {{ chore.due_date }}
									</span>
								</li>
							</ul>
						</div>
					</template>
				</template>
			</div>
		</div>
	</NcAppContent>
</template>
