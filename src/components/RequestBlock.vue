<script setup>
defineProps({
	request: { type: Object, required: true },
})
</script>

<template>
	<div class="grocyimporter__request">
		<div class="grocyimporter__request-line">
			<span class="grocyimporter__request-method">{{ request.method }}</span>
			<span v-if="request.url" class="grocyimporter__request-url">{{ request.url }}</span>
			<span v-else class="grocyimporter__request-url">{{ request.target }}</span>
		</div>
		<pre v-for="(value, key) in (request.headers || {})"
			:key="key"
			class="grocyimporter__request-header">{{ key }}: {{ value }}</pre>
		<pre v-if="request.body" class="grocyimporter__request-body">{{ request.body }}</pre>
		<p v-if="request.note" class="grocyimporter__request-note">{{ request.note }}</p>
	</div>
</template>
