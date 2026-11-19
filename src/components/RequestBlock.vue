<script setup>
defineProps({
	request: { type: Object, required: true },
})
</script>

<template>
	<div class="grocycompanion__request">
		<div class="grocycompanion__request-line">
			<span class="grocycompanion__request-method">{{ request.method }}</span>
			<span v-if="request.url" class="grocycompanion__request-url">{{ request.url }}</span>
			<span v-else class="grocycompanion__request-url">{{ request.target }}</span>
		</div>
		<pre v-for="(value, key) in (request.headers || {})"
			:key="key"
			class="grocycompanion__request-header">{{ key }}: {{ value }}</pre>
		<pre v-if="request.body" class="grocycompanion__request-body">{{ request.body }}</pre>
		<p v-if="request.note" class="grocycompanion__request-note">{{ request.note }}</p>
	</div>
</template>
