<script setup>
import { computed } from 'vue'
import { NcLoadingIcon } from '@nextcloud/vue'

/**
 * Live per-row progress of the import in flight, fed by the cheap
 * GET /progress poll. Mirrors what "preview requests" mode prints —
 * the plan line per row, one by one — with a check mark on the side
 * as each activity succeeds: ✓ sent to Grocy, ✓ removed from the
 * queue, ✗ failed (with the reason).
 */
const props = defineProps({
	progress: { type: Object, required: true },
	baseUrl: { type: String, default: '' },
})

const settled = ['imported', 'deleted', 'import_failed', 'delete_failed']
const failed = ['import_failed', 'delete_failed']

const settledCount = computed(() =>
	props.progress.items.filter((item) => settled.includes(item.state)).length)
const hasFailure = computed(() =>
	props.progress.items.some((item) => failed.includes(item.state)))
const percent = computed(() =>
	props.progress.total > 0
		? Math.round((settledCount.value / props.progress.total) * 100)
		: 0)

function stateLabel(state) {
	switch (state) {
		case 'pending': return 'waiting'
		case 'importing': return 'sending to Grocy…'
		case 'imported': return 'imported into Grocy'
		case 'deleting': return 'removing from queue…'
		case 'deleted': return 'removed from the queue'
		case 'import_failed': return 'failed to import'
		case 'delete_failed': return 'failed to remove'
		default: return state
	}
}

function isDone(state) {
	return state === 'imported' || state === 'deleted'
}

function isFailed(state) {
	return failed.includes(state)
}

function isActive(state) {
	return state === 'importing' || state === 'deleting'
}

function requestUrl(item) {
	if (!props.baseUrl || item.product_id === null || item.product_id === undefined) {
		return null
	}
	return props.baseUrl.replace(/\/+$/, '') + '/api/stock/products/' + item.product_id + '/add'
}
</script>

<template>
	<div class="grocyimporter__section grocyimporter__progress" role="status" aria-live="polite">
		<h3>
			Importing row by row — {{ settledCount }} of {{ progress.total }} done
		</h3>
		<div class="grocyimporter__progress-bar"
			:class="{ 'grocyimporter__progress-bar--failed': hasFailure }">
			<div class="grocyimporter__progress-bar-fill"
				:style="{ width: percent + '%' }"></div>
		</div>
		<ul class="grocyimporter__progress-rows">
			<li v-for="item in progress.items"
				:key="item.row_id"
				:class="['grocyimporter__progress-row', 'grocyimporter__progress-row--' + item.state]">
				<span class="grocyimporter__progress-state" aria-hidden="true">
					<NcLoadingIcon v-if="isActive(item.state)" :size="18" />
					<span v-else-if="isDone(item.state)">✓</span>
					<span v-else-if="isFailed(item.state)">✗</span>
					<span v-else>·</span>
				</span>
				<span class="grocyimporter__progress-line">{{ item.plan_line }}</span>
				<span class="grocyimporter__progress-status">{{ stateLabel(item.state) }}</span>
				<span v-if="item.message" class="grocyimporter__progress-error">
					{{ item.message }}
				</span>
			</li>
		</ul>
		<details class="grocyimporter__progress-requests">
			<summary>Requests, one by one ({{ progress.items.length }})</summary>
			<div v-for="item in progress.items"
				:key="'req-' + item.row_id"
				class="grocyimporter__request">
				<div class="grocyimporter__request-line">
					<span class="grocyimporter__request-method">POST</span>
					<span class="grocyimporter__request-url">
						{{ requestUrl(item) || '…/api/stock/products/<id>/add' }}
					</span>
				</div>
				<div class="grocyimporter__request-body">{{ item.body_json }}</div>
			</div>
		</details>
	</div>
</template>
