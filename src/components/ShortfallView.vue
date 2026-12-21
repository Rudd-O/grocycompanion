<script setup>
import { ref, computed, onMounted } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../api.js'

// The material-design shopping cart — the header bar's "To shopping
// list" button's icon (the same 24×24 fill-path convention).
const CART_ICON = 'M7 18c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zM1 2v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.14 0-.25-.11-.25-.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.58-6.49c.08-.14.12-.31.12-.48 0-.55-.45-1-1-1H5.21l-.94-2H1zm16 16c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2z'

const props = defineProps({
	initialConfig: { type: Object, default: () => ({}) },
	settingsUrl: { type: String, default: '' },
})

const config = ref({
	grocy_base_url: props.initialConfig?.grocy_base_url ?? '',
	has_api_key: props.initialConfig?.has_api_key ?? false,
})

// The shortfall payload (null until fetched): the target list's name
// and one row per group — the action (add / update / skip), the
// product's name, the amount to write, the amount a checked-off entry
// covers, the amount an update replaces, the display unit's forms and
// the note (the server's /meal-plan/shop-missing/preview answer).
const data = ref(null)
const loading = ref(false)
const error = ref('')

// The cart button's request state and the status line it leaves behind
// after a write (cleared by the next action — the write's own reload
// keeps it).
const shopLoading = ref(false)
const shopStatus = ref('')

const hasConfig = computed(() =>
	config.value.grocy_base_url !== '' && config.value.has_api_key === true)

async function fetchPreview() {
	loading.value = true
	error.value = ''
	try {
		const result = await api.shopMissingPreview()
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

/** The cart button: the server writes the listed additions into the
 * Grocy shopping list (a crossed-off entry is never amended — it
 * counts as bought and on its way, and only what it does not cover is
 * added), then the listed data is re-fetched, so the table shows what
 * the list now carries. */
async function shopMissing() {
	shopLoading.value = true
	shopStatus.value = ''
	error.value = ''
	try {
		const result = await api.shopMissing()
		if (result.status !== 'ok') {
			error.value = result.message
			return
		}
		const added = result.added ?? 0
		const updated = result.updated ?? 0
		const skipped = result.skipped ?? 0
		if (added === 0 && updated === 0) {
			shopStatus.value = skipped > 0
				? 'Nothing to add — checked-off entries on the list cover the plan.'
				: 'Nothing to add — the plan is covered by stock.'
		} else {
			const count = (n) => `${n} ${n === 1 ? 'entry' : 'entries'}`
			shopStatus.value = added > 0
				? (updated > 0
					? `Added ${count(added)} and updated ${count(updated)} in “${result.list}”`
					: `Added ${count(added)} in “${result.list}”`)
				: `Updated ${count(updated)} in “${result.list}”`
		}
		await fetchPreview()
	} catch (err) {
		error.value = err.message
	} finally {
		shopLoading.value = false
	}
}

onMounted(() => {
	if (hasConfig.value) {
		fetchPreview()
	}
})

const rows = computed(() => data.value?.entries ?? [])

/** A row's amount cell: what the addition writes — an update shows the
 * amount it replaces ("500 → 700 grams"); a single amount when the
 * list already carries exactly that. */
function amountLabel(entry) {
	const form = unitLabel(entry.amount, entry.unit, entry.unit_plural)
	if (entry.action === 'update' && entry.current_amount !== null && entry.current_amount !== undefined && Number(entry.current_amount) !== Number(entry.amount)) {
		return `${entry.current_amount} → ${entry.amount} ${form}`.trim()
	}
	return `${entry.amount} ${form}`.trim()
}

/** The covered hint's amount: what the checked-off entries already
 * carry for the row ("150 grams"). */
function coveredLabel(entry) {
	return `${entry.covered} ${unitLabel(entry.covered, entry.unit, entry.unit_plural)}`.trim()
}

/** The row's unit form for an amount — the payload carries the unit's
 * singular and plural name. */
function unitLabel(amount, unit, plural) {
	if (unit === '') {
		return ''
	}
	return amount === '1' ? unit : (plural || unit)
}

/** The action label: an update whose written amount equals the amount
 * the list already carries reads "Keep". */
function actionLabel(entry) {
	if (entry.action === 'add') {
		return 'Add'
	}
	if (entry.action === 'skip') {
		return 'No change'
	}
	return entry.current_amount !== null && entry.current_amount !== undefined && Number(entry.current_amount) === Number(entry.amount)
		? 'Keep'
		: 'Update'
}
</script>

<template>
	<NcAppContent page-heading="Shortfall">
		<div class="grocycompanion__header">
			<div class="grocycompanion__header-title">
				<h2>Shortfall</h2>
				<span class="grocycompanion__mealplan-window">for the next 15 days</span>
			</div>
			<div class="grocycompanion__actions">
				<!-- The cart button: the listed additions are written
					into the Grocy shopping list and the listed data is
					re-fetched — so the table shows what the list now
					carries. Its title is the tooltip (the accessible name
					carries the button's name); disabled while its request
					is in flight. -->
				<NcButton v-if="hasConfig"
					variant="tertiary"
					aria-label="To shopping list"
					title="The products the plan still misses, the minimum-stock top-ups, and the products below their minimum stock, are added to the Grocy shopping list"
					:disabled="shopLoading"
					@click="shopMissing">
					<template #icon>
						<NcLoadingIcon v-if="shopLoading" :size="20" />
						<NcIconSvgWrapper v-else :path="CART_ICON" />
					</template>
				</NcButton>
			</div>
		</div>

		<div class="grocycompanion__scroll">
			<div class="grocycompanion">
				<div v-if="!hasConfig" class="grocycompanion__needs-config">
					<h3>Configuration needed</h3>
					<p>
						The shortfall reads your Grocy instance. To show it, fill in the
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

					<!-- The result of the cart button: the write's counts
						and the target list. It survives the write's own
						re-fetch and is cleared by the next action. -->
					<div v-if="shopStatus" class="grocycompanion__banner">
						<NcNoteCard type="success" :text="shopStatus" />
					</div>

					<div v-if="loading" class="grocycompanion__shop-preview-loading">
						<NcLoadingIcon :size="32" name="Computing the shortfall…" />
					</div>

					<template v-else-if="data">
						<p class="grocycompanion__subtitle">
							These are all the products needed for the meal plan — and
							their minimum stock top-ups — as well as any other product
							currently below its minimum stock. The shopping cart button
							above amends your “{{ data.list }}” as shown below.
						</p>
						<p v-if="rows.length === 0" class="grocycompanion__overview-empty">
							Nothing to add — the plan is covered by stock.
						</p>
						<table v-else class="grocycompanion__shop-table">
							<thead>
								<tr>
									<th>Product</th>
									<th class="num">Amount</th>
									<th>Note</th>
									<th>Action</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="(entry, i) in rows" :key="i"
									:class="{ 'is-skip': entry.action === 'skip' }">
									<td data-label="Product"><span class="grocycompanion__shop-cell">{{ entry.product_name }}</span></td>
									<td class="num" data-label="Amount">
										<span class="grocycompanion__shop-amounts">
											<span class="grocycompanion__shop-cell">{{ amountLabel(entry) }}</span>
											<span v-if="entry.covered !== '0'" class="grocycompanion__shop-covered">
												{{ coveredLabel(entry) }} already on the list (checked off)
											</span>
										</span>
									</td>
									<td data-label="Note"><span class="grocycompanion__shop-cell">{{ entry.note }}</span></td>
									<td data-label="Action"><span class="grocycompanion__shop-cell">{{ actionLabel(entry) }}</span></td>
								</tr>
							</tbody>
						</table>
					</template>
				</template>
			</div>
		</div>
	</NcAppContent>
</template>
