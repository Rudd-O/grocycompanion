/**
 * The Bulk import screen: the import queue grid (columns, typeahead,
 * product auto-fill, autosave, row maintenance) and the "configuration
 * needed" state.
 */
import { test, expect, type Page } from '@playwright/test'
import {
	login,
	requireStack,
	resetUserState,
	setQueue,
	saveConfig,
	getQueue,
	GROCY_APP_URL,
	GROCY_API_KEY,
} from './helpers'

const GRID = '.grocycompanion__grid'

/** The data rows (the first [role=row] is the column-header row). */
const dataRows = (page: Page) =>
	page.locator(`${GRID} > [role="row"]:not(.grocycompanion__grid-head)`)

/** The five cell inputs of one data row, in column order. */
function rowInputs(page: Page, rowIndex: number) {
	const row = dataRows(page).nth(rowIndex)
	return {
		product: row.locator('input').nth(0),
		quantity: row.locator('input').nth(1),
		unit: row.locator('input').nth(2),
		location: row.locator('input').nth(3),
		note: row.locator('input').nth(4),
	}
}

/** Wait for the Grocy reference data to arrive (typeahead needs it). */
async function referenceLoaded(page: Page): Promise<void> {
	await expect(page.locator('.grocycompanion__reference-loading')).toHaveCount(0, {
		timeout: 20_000,
	})
}

test.describe('bulk import — import queue grid', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
	})

	test('renders the grid with the column headers and one empty row', async ({ page }) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Bulk import')
		await expect(page.getByRole('grid', { name: 'Import queue' })).toBeVisible()

		const heads = page.locator('.grocycompanion__grid-head [role="columnheader"]')
		await expect(heads).toHaveCount(5)
		expect(await heads.allTextContents()).toEqual([
			'Product',
			'Quantity',
			'Unit',
			'Location',
			'Note',
		])

		// An empty queue shows exactly one (empty) row to type into.
		await expect(dataRows(page)).toHaveCount(1)
		// Configured → the preview action is available.
		await expect(page.getByRole('button', { name: 'Preview requests' })).toBeVisible()
	})

	test('shows the needs-config block, and "Open settings" reaches the settings page', async ({
		page,
	}) => {
		// Blank the base URL (an empty re-save keeps the stored key).
		await saveConfig(page, '')
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__needs-config')).toBeVisible()
		await expect(page.getByRole('heading', { name: 'Configuration needed' })).toBeVisible()
		await expect(page.locator('.grocycompanion__needs-config-missing li')).toHaveText([
			'Grocy base URL',
		])
		// No preview action without a complete configuration.
		await expect(page.getByRole('button', { name: 'Preview requests' })).toHaveCount(0)

		await page.getByRole('link', { name: 'Open settings' }).click()
		await page.waitForURL(/settings\/user\/grocycompanion/)
		await expect(page.getByRole('button', { name: 'Save settings' })).toBeVisible()

		// Leave the stack configured for the other specs.
		await saveConfig(page, GROCY_APP_URL, GROCY_API_KEY)
	})

	test('typeahead suggests from three characters, and ENTER commits the highlighted match', async ({
		page,
	}) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await referenceLoaded(page)

		const { product } = rowInputs(page, 0)
		await product.fill('App')

		const listbox = page.locator('.grocycompanion__typeahead[role="listbox"]')
		await expect(listbox).toBeVisible()
		const top = listbox.locator('[role="option"]').first()
		await expect(top).toHaveText('Apple')
		await expect(top).toHaveClass(/grocycompanion__typeahead-item--active/)

		await product.press('Enter')
		await expect(product).toHaveValue('Apple')
		await expect(listbox).toHaveCount(0)
	})

	test('an exact product name on the last row auto-fills the default unit and appends a fresh row', async ({
		page,
	}) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await referenceLoaded(page)

		const row = rowInputs(page, 0)
		await row.product.fill('Apple')
		await row.product.press('Enter')

		// Apple's default purchase unit is "g" (the seeded product has
		// no default location, so that field stays empty).
		await expect(row.unit).toHaveValue('g')
		await expect(row.location).toHaveValue('')
		// The last row gained data → a fresh empty row was appended.
		await expect(dataRows(page)).toHaveCount(2)
	})

	test('autosaves the queue and restores it on reload', async ({ page }) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await referenceLoaded(page)

		const row = rowInputs(page, 0)
		await row.product.fill('Butter')
		await row.product.press('Enter')
		await row.quantity.fill('250')
		await row.location.fill('Pantry')
		await row.note.fill('e2e autosave note')

		// The draft autosave is debounced (600 ms) — wait for "Saved".
		await expect(page.locator('.grocycompanion__save-state')).toHaveText('Saved')

		await page.reload({ waitUntil: 'load' })
		await page.locator('.grocycompanion').waitFor()
		const restored = rowInputs(page, 0)
		await expect(restored.product).toHaveValue('Butter')
		await expect(restored.quantity).toHaveValue('250')
		await expect(restored.location).toHaveValue('Pantry')
		await expect(restored.note).toHaveValue('e2e autosave note')

		const queue = await getQueue(page)
		expect(queue[0]).toMatchObject({
			product: 'Butter',
			quantity: '250',
			location: 'Pantry',
			note: 'e2e autosave note',
		})
	})

	test('backspacing the only character on the last row keeps focus in the field (product)', async ({
		page,
	}) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })

		// One empty row. Typing its first character appends a fresh row
		// below, so the row being edited is no longer the last.
		const { product } = rowInputs(page, 0)
		await product.click()
		await page.keyboard.press('a')
		await expect(dataRows(page)).toHaveCount(2)

		// Backspace it away: the row is entirely empty again, but focus
		// must stay in the field — the row is only deleted once focus
		// has LEFT it (regression: it used to be deleted out from under
		// the cursor, losing focus).
		await page.keyboard.press('Backspace')
		await expect(product).toHaveValue('')
		await expect(product).toBeFocused()
		await expect(dataRows(page)).toHaveCount(2)

		// The next keystroke lands in the same field.
		await page.keyboard.press('b')
		await expect(product).toHaveValue('b')
		await expect(product).toBeFocused()

		// Emptied again and left → the row is deleted after all, and
		// focus is on the clicked cell of the (now only) row.
		await page.keyboard.press('Backspace')
		await rowInputs(page, 1).product.click()
		await expect(dataRows(page)).toHaveCount(1)
		await expect(rowInputs(page, 0).product).toBeFocused()
	})

	test('backspacing the only character on the last row keeps focus in the field (location)', async ({
		page,
	}) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })

		const { location } = rowInputs(page, 0)
		await location.click()
		await page.keyboard.press('a')
		await expect(dataRows(page)).toHaveCount(2)

		await page.keyboard.press('Backspace')
		await expect(location).toHaveValue('')
		await expect(location).toBeFocused()

		await page.keyboard.press('b')
		await expect(location).toHaveValue('b')
		await expect(location).toBeFocused()
	})

	test('backspacing on the last row of a multi-row grid keeps focus, and the row is deleted once focus leaves', async ({
		page,
	}) => {
		await resetUserState(page)
		await setQueue(page, [
			{ id: 'e2e-row-a', product: 'Apple', quantity: '1', unit: 'g', location: 'Fridge', note: '' },
		])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await page.locator('.grocycompanion').waitFor()

		// The data row plus the fresh empty last row.
		await expect(dataRows(page)).toHaveCount(2)
		const last = rowInputs(page, 1)
		await last.product.click()
		await page.keyboard.press('a')
		await page.keyboard.press('Backspace')

		// Typing "a" appended a fresh row; backspacing it away empties
		// the row under the cursor, which is kept while it is focused
		// (three rows: Apple, the focused empty row, the fresh last row).
		await expect(last.product).toHaveValue('')
		await expect(last.product).toBeFocused()
		await expect(dataRows(page)).toHaveCount(3)

		// Focus moves onto the row above → the empty row is deleted…
		await rowInputs(page, 0).product.click()
		await expect(dataRows(page)).toHaveCount(2)
		await expect(rowInputs(page, 0).product).toHaveValue('Apple')
		await expect(rowInputs(page, 0).product).toBeFocused()
		await expect(rowInputs(page, 1).product).toHaveValue('')
	})

	test('the third character of a typeahead field updates the value and opens the dropdown', async ({
		page,
	}) => {
		await resetUserState(page)
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await referenceLoaded(page)

		// Keystroke by keystroke (fill() would bypass the per-keystroke
		// path): the first two characters are below the query threshold,
		// the third one starts the query and must show both the
		// character and the dropdown, and further characters keep
		// landing while the dropdown is open.
		const { product } = rowInputs(page, 0)
		await product.click()
		await page.keyboard.press('a')
		await page.keyboard.press('p')
		await expect(product).toHaveValue('ap')

		await page.keyboard.press('p')
		await expect(product).toHaveValue('app')
		await expect(page.locator('.grocycompanion__typeahead[role="listbox"]')).toBeVisible()

		await page.keyboard.press('l')
		await expect(product).toHaveValue('appl')
	})

	test('a fully empty row is deleted again (the last row is kept)', async ({ page }) => {
		await resetUserState(page)
		await setQueue(page, [
			{ id: 'e2e-row-a', product: 'Apple', quantity: '1', unit: 'g', location: 'Fridge', note: '' },
			{ id: 'e2e-row-b', product: 'Milk', quantity: '1', unit: 'ml', location: 'Fridge', note: '' },
		])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await page.locator('.grocycompanion').waitFor()

		// Two data rows plus the fresh empty last row.
		await expect(dataRows(page)).toHaveCount(3)

		const first = rowInputs(page, 0)
		for (const field of [first.product, first.quantity, first.unit, first.location, first.note]) {
			await field.fill('')
		}

		// Row 1 emptied out → deleted; the Milk row slid into its place.
		await expect(dataRows(page)).toHaveCount(2)
		await expect(rowInputs(page, 0).product).toHaveValue('Milk')
	})
})
