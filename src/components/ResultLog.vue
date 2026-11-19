<script setup>
defineProps({
	result: { type: Object, default: null },
})
</script>

<template>
	<div v-if="result?.log?.length" class="grocycompanion__section">
		<h3>Result log</h3>
		<pre class="grocycompanion__log">{{ result.log.join('\n') }}</pre>
	</div>
</template>
