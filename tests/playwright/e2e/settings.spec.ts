/**
 * The Personal settings page (Personal settings → Grocy companion):
 * the form shows the stored values, masks the stored API key, and a
 * save round-trips through the real form.
 */
import { test, expect } from '@playwright/test'
import { login, requireStack, resetUserState, GROCY_APP_URL, GROCY_API_KEY } from './helpers'

test.describe('Personal settings → Grocy companion', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
	})

	test('shows the stored base URL and masks the stored API key', async ({ page }) => {
		await resetUserState(page)
		await page.goto('/index.php/settings/user/grocycompanion', { waitUntil: 'load' })
		await page.getByRole('button', { name: 'Save settings' }).waitFor()

		// Scope to the app's settings root: the page also carries a hidden
		// page-level heading with the same text.
		await expect(
			page.locator('#grocycompanion-settings-root').getByRole('heading', { name: 'Grocy companion' }),
		).toBeVisible()
		await expect(page.getByLabel('Grocy base URL')).toHaveValue(GROCY_APP_URL)

		const keyField = page.getByLabel('Grocy API key')
		await expect(keyField).toHaveAttribute(
			'placeholder',
			'Set — leave empty to keep the current key',
		)
		await expect(keyField).toHaveValue('')

		// The raw API key must never be rendered on the page.
		expect(await page.content()).not.toContain(GROCY_API_KEY)
	})

	test('saving through the form shows "Saved." and the key stays masked after a reload', async ({
		page,
	}) => {
		await resetUserState(page)
		await page.goto('/index.php/settings/user/grocycompanion', { waitUntil: 'load' })
		await page.getByLabel('Grocy API key').fill(GROCY_API_KEY)
		await page.getByRole('button', { name: 'Save settings' }).click()

		await expect(page.locator('.grocycompanion__config-ok')).toHaveText('Saved.')

		await page.reload({ waitUntil: 'load' })
		await page.getByLabel('Grocy API key').waitFor()
		await expect(page.getByLabel('Grocy base URL')).toHaveValue(GROCY_APP_URL)
		await expect(page.getByLabel('Grocy API key')).toHaveAttribute(
			'placeholder',
			'Set — leave empty to keep the current key',
		)
		expect(await page.content()).not.toContain(GROCY_API_KEY)
	})
})
