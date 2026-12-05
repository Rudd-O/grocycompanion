<script setup>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

defineProps({
	result: { type: Object, default: null },
})

function kindOf(status) {
	if (status === 'ok') return 'success'
	if (status === 'validation_failed') return 'warning'
	if (status === 'setup_error') return 'error'
	if (status === 'import_failed' || status === 'delete_failed') return 'error'
	return 'info'
}
</script>

<template>
	<div v-if="result?.message" class="grocycompanion__banner">
		<NcNoteCard :type="kindOf(result.status)" :text="result.message" />
		<NcNoteCard v-for="(w, i) in (result.warnings || [])" :key="i" type="info" :text="w" />
	</div>
</template>
