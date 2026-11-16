<script setup>
defineProps({
	result: { type: Object, default: null },
})
</script>

<template>
	<div v-if="result?.log?.length" class="grocyimporter__section">
		<h3>Result log</h3>
		<pre class="grocyimporter__log">{{ result.log.join('\n') }}</pre>
	</div>
</template>
