<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import StatusBanner from './StatusBanner.vue'
import RowGrid from './RowGrid.vue'
import PlanTable from './PlanTable.vue'
import RequestBlock from './RequestBlock.vue'
import ResultLog from './ResultLog.vue'
import ImportProgress from './ImportProgress.vue'
import { api } from '../api.js'

const props = defineProps({
	initialConfig: { type: Object, default: () => ({}) },
	// The user's stored queue rows (plain row objects, one per stored
	// row) — the grid restores them on load.
	initialQueue: { type: Array, default: () => [] },
	settingsUrl: { type: String, default: '' },
})

const config = ref({
	grocy_base_url: props.initialConfig?.grocy_base_url ?? '',
	has_api_key: props.initialConfig?.has_api_key ?? false,
})
const result = ref(null)
const busy = ref(null) // 'preview' | 'import' | null
const deleteImported = ref(true)
const showRequests = ref(true)

// Grocy reference data for the grid's typeahead (null while unavailable —
// the grid still works, just without suggestions).
const reference = ref(null)
const referenceError = ref('')

// The grid component (its load() method refreshes the rows after the
// server removed rows during an import).
const gridRef = ref(null)

// True while the server reports a bulk import in flight (from this page or
// another tab/window). The plan may be stale, so we re-check automatically.
const importInProgress = ref(false)

// Live per-row progress of the import this page started (the document the
// server publishes while the import request is in flight). While it is
// set, the page renders the progress bar + per-row check marks instead
// of the plan; the final summary comes from the import request itself.
const importProgress = ref(null)

// The grid's draft autosave (debounced; flushed on page unload).
const saveState = ref('idle') // 'idle' | 'saving' | 'saved' | 'error'
let pendingRows = null
let saveTimer = null
// The tail of the save chain: every autosave (and every preview/import
// flush) is queued after the ones before it, so the server's queue ends
// up as the grid's latest rows and a flush can wait for exactly this
// promise. The most recent save's error, if it failed — the preview and
// the import refuse to run on a queue the server never received.
let saveChain = Promise.resolve()
let saveError = null

const hasConfig = computed(() =>
	config.value.grocy_base_url !== '' && config.value.has_api_key === true)

/**
 * Re-read the configuration from the server. The page's copy is a
 * snapshot taken when it loaded; the settings can change behind the
 * page's back (the settings page, another tab or window). Every path
 * that re-syncs the page (the preview action, the tab-foreground and
 * back/forward-cache re-checks) refreshes it first, so a completed or
 * corrected configuration takes effect without a full reload. When the
 * configuration changed, the typeahead data is refetched as well — it
 * belongs to the previously configured Grocy.
 */
async function refreshConfig() {
	try {
		const data = await api.getConfig()
		const next = {
			grocy_base_url: data.grocy_base_url ?? '',
			has_api_key: data.has_api_key === true,
		}
		const changed = next.grocy_base_url !== config.value.grocy_base_url
			|| next.has_api_key !== config.value.has_api_key
		config.value = next
		if (changed) {
			fetchReference()
		}
	} catch {
		// The last known configuration stays; the preview's own request
		// surfaces any real problem.
	}
}

// --- Grid autosave ----------------------------------------------------------

/**
 * The grid announced a change (every keystroke, every row added or
 * removed): persist the queue after a short pause so typing stays fast.
 */
function onRowsChanged(rows) {
	pendingRows = rows
	clearTimeout(saveTimer)
	saveState.value = 'idle'
	saveTimer = setTimeout(() => {
		const toSave = pendingRows
		pendingRows = null
		saveTimer = null
		if (toSave === null) {
			return
		}
		saveRows(toSave)
	}, 600)
}

/**
 * Queue one save after the ones before it (the chain keeps the server's
 * queue in the order the grid made it — overlapping saves can no longer
 * arrive out of order) and hand back its promise.
 */
function saveRows(rows) {
	saveChain = saveChain.then(async () => {
		saveState.value = 'saving'
		try {
			await api.saveRows(rows)
			saveState.value = 'saved'
			saveError = null
		} catch (error) {
			saveState.value = 'error'
			saveError = error
		}
	})
	return saveChain
}

/**
 * Make the server's queue exactly the grid's rows before a server-side
 * read runs (the preview and the import build their plan from the
 * stored queue): the debounced autosave is flushed now instead of
 * waiting for its pause, and every save already in flight is awaited —
 * otherwise a preview taken right after typing would still see the
 * previously saved queue. Throws when a save fails: a plan built from a
 * queue the server never received would be stale without saying so.
 */
async function flushPendingSave() {
	clearTimeout(saveTimer)
	saveTimer = null
	if (pendingRows !== null) {
		const toSave = pendingRows
		pendingRows = null
		saveRows(toSave)
	}
	await saveChain
	if (saveError !== null) {
		throw saveError
	}
}

// On page unload, flush a pending autosave with keepalive so the last
// keystrokes are not lost even if the debounced save never ran.
function onBeforeUnload() {
	clearTimeout(saveTimer)
	if (pendingRows !== null) {
		api.saveRowsNow(pendingRows).catch(() => {})
		pendingRows = null
	}
}

// --- Grocy reference (typeahead data) ---------------------------------------

async function fetchReference() {
	referenceError.value = ''
	try {
		const data = await api.reference()
		if (data.status === 'ok') {
			reference.value = data
		} else {
			referenceError.value = data.message
		}
	} catch (error) {
		referenceError.value = error.message
	}
}

// --- Preview / import --------------------------------------------------------

async function doPreview() {
	busy.value = 'preview'
	result.value = null
	try {
		// The configuration can have changed behind the page's back:
		// re-read it, so the preview action and the needs-config panel
		// match the server's configuration.
		await refreshConfig()
		// The plan is built from the queue as the server has it: the rows
		// on screen must have landed there first — the autosave is
		// debounced, so right after typing it is still pending.
		await flushPendingSave()
		const data = await api.preview(deleteImported.value)
		result.value = data
		importInProgress.value = data.import_in_progress === true
		if (importInProgress.value) {
			scheduleRecheck()
		} else {
			stopRecheck()
		}
	} catch (error) {
		result.value = { status: 'setup_error', message: error.message }
		importInProgress.value = false
		stopRecheck()
	} finally {
		busy.value = null
	}
}

async function doImport() {
	busy.value = 'import'
	importProgress.value = null
	result.value = null
	try {
		// The import runs against the queue as the server has it: the
		// rows on screen must have landed there first (the autosave is
		// debounced — right after typing it is still pending).
		await flushPendingSave()
		// While the single import request runs on the server, poll the
		// live progress and show the rows one by one (progress bar +
		// check mark per row). The final summary is the request's answer.
		startProgressPolling()
		const data = await api.importRows(deleteImported.value)
		result.value = data
		importInProgress.value = false
		stopRecheck()
		announceImportFinished()
		// A fully successful import with "remove from the queue" left the
		// queue shorter on the server — refresh the grid from it (the
		// imported rows are gone, the rest is untouched).
		if (data.status === 'ok' && deleteImported.value) {
			await refreshQueue()
		}
	} catch (error) {
		result.value = { status: 'setup_error', message: error.message }
		importInProgress.value = false
		stopRecheck()
		announceImportFinished()
	} finally {
		stopProgressPolling()
		importProgress.value = null
		busy.value = null
	}
}

/**
 * Re-read the stored queue and hand it to the grid (used after an import
 * removed rows, and when another tab finished an import in the meantime).
 */
async function refreshQueue() {
	try {
		const data = await api.rows()
		// The server-side removals supersede the local draft: drop any
		// pending autosave so it cannot re-add the removed rows.
		clearTimeout(saveTimer)
		saveTimer = null
		pendingRows = null
		gridRef.value?.load(data.rows ?? [])
	} catch {
		// The import result is already on screen; keep the grid as is.
	}
}

// --- Self-healing ---------------------------------------------------------
// The plan is a snapshot, but reality (the queue) can change behind the
// page's back: an import in another tab or window, a back/forward-cache
// restore. Each mechanism below re-syncs the page with reality so the user
// never has to re-press "Preview requests" to get the truth.

let recheckTimer = null
let importChannel = null

function stopRecheck() {
	if (recheckTimer !== null) {
		clearTimeout(recheckTimer)
		recheckTimer = null
	}
}

// --- Live import progress -----------------------------------------------
// While the import request this page started is in flight, poll the cheap
// GET /progress endpoint (no queue read, no Grocy call) and render the
// per-row document the server publishes: a progress bar plus the plan
// line of each row with a check mark as the row's POST — and later its
// removal — succeeds. The poll stops the moment the import request
// answers; the on-screen progress then gives way to the final summary.
let progressTimer = null

function stopProgressPolling() {
	if (progressTimer !== null) {
		clearTimeout(progressTimer)
		progressTimer = null
	}
}

function startProgressPolling() {
	stopProgressPolling()
	const tick = async () => {
		try {
			const data = await api.progress()
			if (data.progress) {
				importProgress.value = data.progress
			}
		} catch {
			// Transient failure: keep the last progress on screen and
			// keep polling — the import request is the source of truth.
		}
		if (busy.value === 'import') {
			progressTimer = setTimeout(tick, 600)
		}
	}
	progressTimer = setTimeout(tick, 400)
}

// While the server reports an import in flight, *wait* for it: poll the
// cheap flag-only endpoint every 2 s (no queue read, no Grocy call) until
// the flag clears — which the server does only after every Grocy POST
// and every row removal is done — then run one full preview, which
// re-reads the (now settled) queue, and refresh the grid. The on-screen
// plan is therefore never replaced with a mid-import snapshot; until the
// import finishes the banner explains why the plan on screen may be stale.
function scheduleRecheck() {
	stopRecheck()
	recheckTimer = setTimeout(async () => {
		recheckTimer = null
		if (!importInProgress.value || !hasConfig.value || busy.value !== null) {
			return
		}
		try {
			const data = await api.state()
			importInProgress.value = data.import_in_progress === true
			if (importInProgress.value) {
				scheduleRecheck() // still in flight — keep waiting
			} else {
				await doPreview() // finished — read the queue exactly once
				await refreshQueue()
			}
		} catch {
			// Transient failure: keep the plan on screen, wait and retry.
			if (importInProgress.value && busy.value === null) {
				scheduleRecheck()
			}
		}
	}, 2000)
}

// Tell the other open tabs/windows that an import finished, so their
// snapshots refresh right away (BroadcastChannel never crosses origins).
function announceImportFinished() {
	try {
		importChannel?.postMessage({ type: 'import-finished' })
	} catch {
		// channel already closed — nothing to deliver
	}
}

async function onOtherImportFinished() {
	// Re-read the configuration before the guard: a page restored from
	// the back/forward cache, or left open across a settings change, must
	// not act on the snapshot it loaded with — a configuration completed
	// or corrected in between has to take effect here, not only after a
	// full reload.
	await refreshConfig()
	if (!hasConfig.value || busy.value !== null) {
		return
	}
	// In that order: the preview flushes the grid's draft to the server
	// first, and the grid refresh must not read the server's queue while
	// a draft is still on its way to it.
	await doPreview()
	await refreshQueue()
}

function onPageShow(event) {
	// A page restored from the back/forward cache does not re-run
	// onMounted — fetch the plan again so the restored page is not left
	// showing a stale snapshot.
	if (event.persisted) {
		onOtherImportFinished()
	}
}

function onVisibilityChange() {
	// The tab comes back to the foreground: the queue may have changed
	// meanwhile (import in another tab, manual edits in another window) —
	// quietly re-fetch the plan and the queue.
	if (document.visibilityState === 'visible') {
		onOtherImportFinished()
	}
}

onMounted(() => {
	if (hasConfig.value) {
		doPreview()
		fetchReference()
	}
	if (typeof BroadcastChannel !== 'undefined') {
		importChannel = new BroadcastChannel('grocycompanion-imports')
		importChannel.onmessage = (event) => {
			if (event.data?.type === 'import-finished') {
				onOtherImportFinished()
			}
		}
	}
	window.addEventListener('pageshow', onPageShow)
	document.addEventListener('visibilitychange', onVisibilityChange)
	window.addEventListener('beforeunload', onBeforeUnload)
})

onBeforeUnmount(() => {
	stopRecheck()
	stopProgressPolling()
	clearTimeout(saveTimer)
	importChannel?.close()
	window.removeEventListener('pageshow', onPageShow)
	document.removeEventListener('visibilitychange', onVisibilityChange)
	window.removeEventListener('beforeunload', onBeforeUnload)
})
</script>

<template>
	<NcAppContent page-heading="Bulk import">
		<div class="grocycompanion__header">
			<h2>Bulk import</h2>
			<div class="grocycompanion__actions">
				<NcButton v-if="hasConfig"
					variant="primary"
					:disabled="!!busy"
					@click="doPreview">
					<template #icon>
						<NcLoadingIcon v-if="busy === 'preview'" :size="20" />
					</template>{{ busy === 'preview' ? 'Checking…' : 'Preview requests' }}
				</NcButton>
			</div>
		</div>

		<div class="grocycompanion__scroll">
			<div class="grocycompanion">
				<p class="grocycompanion__subtitle">
					Create a list of product stock entries you want to bulk import
					using the table below, then push
					<strong>Preview requests</strong> above to preview what the
					import would add to your stock.
				</p>

				<div v-if="!hasConfig" class="grocycompanion__needs-config">
					<h3>Configuration needed</h3>
					<p>
						The queue below is ready to use, but previewing or importing needs the
						values listed below. Fill them in on the settings page:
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

				<div class="grocycompanion__section grocycompanion__queue-section">
					<h3 class="grocycompanion__queue-heading">
						Import queue
						<span v-if="saveState === 'saving'" class="grocycompanion__save-state">Saving…</span>
						<span v-else-if="saveState === 'saved'" class="grocycompanion__save-state">Saved</span>
						<span v-else-if="saveState === 'error'" class="grocycompanion__save-state grocycompanion__save-state--error">Save failed</span>
					</h3>
					<RowGrid ref="gridRef"
						:initial-rows="initialQueue"
						:reference="reference"
						@rows-changed="onRowsChanged" />
					<p v-if="referenceError" class="grocycompanion__reference-error">
						Typeahead is unavailable: {{ referenceError }}
					</p>
					<p v-else-if="reference === null && hasConfig" class="grocycompanion__reference-loading">
						Loading product, unit and location suggestions…
					</p>
				</div>

				<div v-if="importInProgress" class="grocycompanion__import-in-progress" role="status">
					An import is in progress (from this page, or another tab or window) and may
					still be removing rows from the queue — this plan could be stale. Re-checking
					automatically…
				</div>

				<StatusBanner :result="result" />

				<ImportProgress v-if="importProgress"
					:progress="importProgress"
					:base-url="config.grocy_base_url" />

				<template v-if="result?.status === 'ok' && result.items?.length">
					<div class="grocycompanion__section">
						<h3>
							Plan — {{ result.items.length }} row(s) to import
							<template v-if="result.queue?.skipped_empty">
								({{ result.queue.skipped_empty }} empty row(s) skipped)
							</template>
						</h3>
						<PlanTable :items="result.items" />
					</div>

					<div class="grocycompanion__section">
						<h3 class="grocycompanion__requests-toggle" @click="showRequests = !showRequests">
							{{ showRequests ? '▾' : '▸' }}
							Requests that {{ result.imported_row_ids?.length ? 'were sent' : 'would be sent' }}
						</h3>
						<div v-if="showRequests" class="grocycompanion__requests">
							<RequestBlock v-for="(req, i) in result.requests" :key="i" :request="req" />
						</div>
					</div>
				</template>

				<template v-if="result?.status === 'validation_failed'">
					<div class="grocycompanion__section">
						<h3>Rows with problems</h3>
						<ul class="grocycompanion__errors">
							<li v-for="(err, i) in result.errors" :key="i" :title="err.row">
								Row {{ err.row_number }}: {{ err.error }}
							</li>
						</ul>
					</div>
				</template>

				<ResultLog :result="result" />

				<div v-if="result?.status === 'ok' && result.items?.length" class="grocycompanion__run">
					<NcCheckboxRadioSwitch v-model="deleteImported"
						type="checkbox">
						Delete imported rows from the queue after a successful import
					</NcCheckboxRadioSwitch>
					<NcButton variant="primary"
						:disabled="!!busy"
						@click="doImport">
						<template #icon>
							<NcLoadingIcon v-if="busy === 'import'" :size="20" />
						</template>{{ busy === 'import' ? 'Importing…' : `Import into Grocy (${result.items.length} rows)` }}
					</NcButton>
				</div>
				<p v-if="result?.status === 'import_failed' && result.imported_row_ids?.length" class="grocycompanion__imported">
					Rows already imported before the failure:
					{{ (result.imported_row_numbers ?? []).join(', ') }}
				</p>
			</div>
		</div>
	</NcAppContent>
</template>
