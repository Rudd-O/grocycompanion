<script setup>
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../api.js'

const props = defineProps({
	initialConfig: { type: Object, default: () => ({}) },
})

const form = ref({
	grocy_base_url: props.initialConfig?.grocy_base_url ?? '',
	grocy_api_key: '',
})
const hasApiKey = ref(props.initialConfig?.has_api_key ?? false)

const saving = ref(false)
const feedback = ref(null)

async function save() {
	saving.value = true
	feedback.value = null
	try {
		const saved = await api.saveConfig({
			grocy_base_url: form.value.grocy_base_url,
			grocy_api_key: form.value.grocy_api_key,
		})
		hasApiKey.value = saved.has_api_key
		form.value.grocy_api_key = ''
		feedback.value = 'ok'
	} catch (error) {
		feedback.value = error.message
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<NcSettingsSection
		name="Grocy companion"
		description="Bulk-import the rows in your import queue into Grocy as stock entries. Settings are stored per user and apply only to you.">

		<div class="grocycompanion__settings-form">
			<NcTextField v-model="form.grocy_base_url"
				type="url"
				label="Grocy base URL"
				placeholder="https://grocy.example.org/"
				helper-text="The address of your Grocy instance — the URL you use in your browser."
				:disabled="saving" />
			<NcTextField v-model="form.grocy_api_key"
				type="password"
				label="Grocy API key"
				:placeholder="hasApiKey ? 'Set — leave empty to keep the current key' : '…'"
				helper-text="Create a key in Grocy under Settings → Manage API keys with Grocy REST API access. It is stored on the server only and never shown to you again."
				:disabled="saving" />
			<div class="grocycompanion__settings-actions">
				<NcButton variant="primary" :disabled="saving" @click="save">
					<template #icon>
						<NcLoadingIcon v-if="saving" :size="20" />
					</template>{{ saving ? 'Saving…' : 'Save settings' }}
				</NcButton>
				<span v-if="feedback === 'ok'" class="grocycompanion__config-ok">Saved.</span>
				<span v-else-if="feedback" class="grocycompanion__config-error">{{ feedback }}</span>
			</div>
		</div>

		<details class="grocycompanion__settings-help">
			<summary>First time? Where to find each value</summary>
			<ol class="grocycompanion__onboarding-steps">
				<li>
					<strong>Grocy base URL</strong> — the address of your Grocy
					instance, e.g. <code>https://grocy.example.org</code> (the URL
					you use in your browser).
				</li>
				<li>
					<strong>Grocy API key</strong> — in Grocy, open
					<em>Settings → Manage API keys</em> and create a new key with
					<em>Grocy REST API</em> access enabled. Paste the key into the
					form; it is stored only on the server and never shown to you
					again.
				</li>
			</ol>
			<p class="grocycompanion__settings-help-note">
				After saving, the app page shows your import queue (the rows are
				yours to type, with suggestions for products, units and
				locations) and previews every request that would be sent before
				anything is written to Grocy.
			</p>
		</details>
	</NcSettingsSection>
</template>
