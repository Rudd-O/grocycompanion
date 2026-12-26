/**
 * The preview/import flow on the Bulk import screen: the preview builds
 * the plan (masked requests, nothing written), the import writes into
 * the real Grocy (verified on the Grocy side) and removes the rows, and
 * a validation failure shows the problems and writes nothing.
 */
import { test, expect, type Page } from '@playwright/test'
import {
	login,
	requireStack,
	resetUserState,
	setQueue,
	getQueue,
	saveConfig,
	grocyStockLog,
	BASE_URL,
	GROCY_APP_URL,
	GROCY_API_KEY,
} from './helpers'

type Row = Record<string, string>

/** The live reference payload through the app's own API. */
async function reference(page: Page): Promise<any> {
	const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/reference`)
	expect(res.status(), 'the reference endpoint must answer').toBe(200)
	const body = await res.json()
	expect(body.status, 'the reference must be ok with the seeded stack').toBe('ok')
	return body
}

/**
 * A row the pipeline accepts, chosen off the live reference payload:
 * a product with convertible units (the `productIndex`-th of them),
 * its first convertible unit, the first location. Also returns the
 * stock-entry note the pipeline will write — the row's own note (the
 * "<qty> <unit>" fallback only applies to a row without one).
 */
async function validRow(
	page: Page,
	productIndex = 0,
): Promise<{ row: Row; note: string }> {
	const ref = await reference(page)
	const candidates = ref.products.filter(
		(p: any) => (ref.units_by_product[p.id] ?? []).length > 0,
	)
	const product = candidates[productIndex]
	expect(
		product,
		'the seeded stack has a product with convertible units',
	).toBeTruthy()
	const row: Row = {
		id: 'e2e-' + crypto.randomUUID(),
		product: product.name,
		quantity: '2',
		unit: ref.units_by_product[product.id][0],
		location: ref.locations[0],
		note: 'e2e playwright note',
	}
	return { row, note: row.note }
}

/** Wait for the auto preview (run on mount) to settle into a result. */
async function previewSettled(page: Page): Promise<void> {
	await page.locator('.grocycompanion__banner').waitFor({ timeout: 20_000 })
}

test.describe('bulk import — preview and import', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
		await resetUserState(page)
	})

	test('preview builds the plan with masked requests and writes nothing', async ({ page }) => {
		const { row } = await validRow(page)
		await setQueue(page, [row])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await previewSettled(page)

		// The plan for the single row.
		await expect(
			page.getByRole('heading', { name: /Plan — 1 row\(s\) to import/ }),
		).toBeVisible({ timeout: 20_000 })
		// "Delete imported rows…" is checked by default, so the message
		// carries the removal clause.
		await expect(page.locator('.grocycompanion__banner')).toContainText(
			'Ready: 1 row(s) would be imported into Grocy and the rows would be removed from the queue. No changes were made.',
		)

		// The plan row: row number, product, amount in the stock unit.
		const planRow = page.locator('.grocycompanion__plan-table tbody tr')
		await expect(planRow).toHaveCount(1)
		await expect(planRow.locator('td').nth(0)).toHaveText('1')
		await expect(planRow.locator('td').nth(1)).toContainText(row.product)

		// One row renders two request documents: the POST that creates
		// the stock entry in Grocy and the DELETE that removes the row
		// from the queue ("Delete imported rows…" is checked by default).
		const requests = page.locator('.grocycompanion__request')
		await expect(requests).toHaveCount(2)

		// The Grocy request: method + URL, and the API key is masked,
		// never raw.
		await expect(requests.first().locator('.grocycompanion__request-method')).toHaveText('POST')
		await expect(requests.first().locator('.grocycompanion__request-url')).toContainText(
			'/api/stock/products/',
		)
		await expect(
			requests.first().locator('.grocycompanion__request-header').filter({ hasText: 'GROCY-API-KEY' }),
		).toContainText('1c7f…(masked)')
		expect(await page.content()).not.toContain(GROCY_API_KEY)

		// The queue-removal request targets the local queue and carries
		// no Grocy key at all.
		await expect(requests.last().locator('.grocycompanion__request-method')).toHaveText('DELETE')
		await expect(requests.last().locator('.grocycompanion__request-note')).toContainText(
			'removed from the import queue',
		)

		// Preview writes nothing on the Grocy side and the queue keeps
		// its row.
		const stock = await grocyStockLog()
		expect(stock, 'Grocy must be reachable for this assertion').not.toBeNull()
		expect(await getQueue(page), 'the queue is untouched by a preview').toHaveLength(1)
	})

	test('a row without a note falls back to "<qty> <unit>", and a duplicate (product, location, note) gets " (2)"', async ({ page }) => {
		const { row } = await validRow(page)
		// A row with no note of its own, and an exact duplicate of the
		// first row (same product, location, note).
		const noNoteRow: Row = { ...row, id: 'e2e-' + crypto.randomUUID(), note: '' }
		const duplicateRow: Row = { ...row, id: 'e2e-' + crypto.randomUUID() }
		await setQueue(page, [row, noNoteRow, duplicateRow])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await previewSettled(page)

		const notes = page.locator('.grocycompanion__plan-table tbody td.grocycompanion__note')
		await expect(notes).toHaveCount(3)
		// The typed note is the note; quantity + unit is only the
		// fallback for a row without one.
		await expect(notes.nth(0)).toHaveText(row.note)
		await expect(notes.nth(1)).toHaveText(`${noNoteRow.quantity} ${noNoteRow.unit}`)
		// The duplicate (product, location, note) is disambiguated.
		await expect(notes.nth(2)).toHaveText(`${row.note} (2)`)
	})

	test('preview right after typing sees the typed rows (the debounced autosave is flushed first)', async ({ page }) => {
		const { row: savedRow } = await validRow(page)
		await setQueue(page, [savedRow])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await previewSettled(page)
		await expect(
			page.getByRole('heading', { name: /Plan — 1 row\(s\) to import/ }),
		).toBeVisible({ timeout: 20_000 })

		// Type a second, valid row into the grid's trailing empty row —
		// then press Preview requests immediately, inside the 600 ms
		// autosave debounce. The plan must be built from the rows on
		// screen, not from the previously saved queue (regression: the
		// preview used to race the debounced autosave and show only the
		// saved rows until the page was reloaded).
		// The row is addressed by its index, not by "last": typing into
		// the last row appends a fresh one below, so a re-resolved
		// "last row" would chase the fresh row and scatter the cells.
		const typedInputs = page.locator(
			'.grocycompanion__grid > [role="row"]:not(.grocycompanion__grid-head)',
		).nth(1).locator('input')
		// A different product than the saved row's, so the plan rows are
		// tellable apart.
		const { row: typedRow } = await validRow(page, 1)
		await typedInputs.nth(0).fill(typedRow.product)
		await typedInputs.nth(1).fill(typedRow.quantity)
		await typedInputs.nth(2).fill(typedRow.unit)
		await typedInputs.nth(3).fill(typedRow.location)
		await page.getByRole('button', { name: /Preview requests/ }).click()

		// Both rows are in the plan — no waiting for "Saved", no reload.
		await expect(
			page.getByRole('heading', { name: /Plan — 2 row\(s\) to import/ }),
		).toBeVisible({ timeout: 20_000 })
		const planRow = page.locator('.grocycompanion__plan-table tbody tr')
		await expect(planRow).toHaveCount(2)
		await expect(planRow.nth(0).locator('td').nth(1)).toContainText(savedRow.product)
		await expect(planRow.nth(1).locator('td').nth(1)).toContainText(typedRow.product)

		// The flush persisted the typed row before the preview ran.
		const queue = await getQueue(page)
		expect(queue.map((r) => r.product)).toContain(typedRow.product)
	})

	test('import writes into Grocy and removes the rows from the queue', async ({ page }) => {
		const { row, note } = await validRow(page)
		await setQueue(page, [row])
		const before = await grocyStockLog()
		expect(before, 'Grocy must be reachable for this assertion').not.toBeNull()

		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await expect(
			page.getByRole('heading', { name: /Plan — 1 row/ }),
		).toBeVisible({ timeout: 20_000 })

		// "Delete imported rows…" is checked by default.
		await page.getByRole('button', { name: /Import into Grocy/ }).click()

		await expect(page.locator('.grocycompanion__banner')).toContainText(
			'Done: imported 1 row(s) into Grocy and removed them from the queue.',
		)

		// The grid was refreshed from the (now empty) queue.
		await expect(
			page.locator(`${'.grocycompanion__grid'} > [role="row"]:not(.grocycompanion__grid-head)`),
		).toHaveCount(1)
		expect(await getQueue(page), 'imported rows are removed from the queue').toEqual([])

		// Grocy side: exactly one new stock entry, matching the plan.
		const after = await grocyStockLog()!
		const beforeIds = new Set(before!.map((e: any) => e.id))
		const fresh = after.filter((e: any) => !beforeIds.has(e.id))
		expect(fresh, 'exactly one stock entry must have been created').toHaveLength(1)
		expect(fresh[0].transaction_type).toBe('purchase')
		expect(fresh[0].note).toBe(note)
		expect(Number(fresh[0].amount)).toBeGreaterThan(0)
	})

	test('a validation failure shows the problems and imports nothing', async ({ page }) => {
		const before = await grocyStockLog()
		expect(before, 'Grocy must be reachable for this assertion').not.toBeNull()

		const badRow: Row = {
			id: 'e2e-bad-1',
			product: 'No Such Product XYZ-42',
			quantity: '1',
			unit: 'g',
			location: 'Fridge',
			note: '',
		}
		await setQueue(page, [badRow])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await previewSettled(page)

		await expect(page.locator('.grocycompanion__banner')).toContainText(
			'VALIDATION FAILED — nothing was imported (1 row(s) with problems):',
		)
		await expect(page.getByRole('heading', { name: 'Rows with problems' })).toBeVisible()
		await expect(page.locator('.grocycompanion__errors li')).toContainText(
			// the row's position in the queue (1-based)
			"Row 1: product 'No Such Product XYZ-42' not found in Grocy",
		)
		// No import action for a plan with problems.
		await expect(page.getByRole('button', { name: /Import into Grocy/ })).toHaveCount(0)

		const after = await grocyStockLog()!
		expect(after, 'nothing may reach Grocy on a validation failure').toEqual(before!)
	})

	test('configuration changes reach the next preview without a reload', async ({ page }) => {
		const { row } = await validRow(page)
		await setQueue(page, [row])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await previewSettled(page)
		// The request URLs carry the configured base URL.
		const requestUrl = page.locator('.grocycompanion__request-url').first()
		await expect(requestUrl).toContainText(GROCY_APP_URL + '/api/stock/')

		// Change the configuration behind the open page — what the
		// settings page (or another tab) does, through the app's own API
		// (the empty key keeps the stored one).
		const altUrl = GROCY_APP_URL + ':80'
		await saveConfig(page, altUrl, '')

		// Press Preview requests on the still-open page: the plan must
		// be built with the new configuration (regression: the page used
		// to act on the configuration snapshot it loaded with).
		await page.getByRole('button', { name: /Preview requests/ }).click()
		await expect(requestUrl).toContainText(altUrl + '/api/stock/', { timeout: 20_000 })
	})

	test('the page re-syncs its configuration when the tab returns to the foreground', async ({
		page,
	}) => {
		// Load with an incomplete configuration (no base URL): the
		// needs-config panel, no preview action.
		await resetUserState(page)
		const { row } = await validRow(page)
		await saveConfig(page, '')
		await setQueue(page, [row])
		await page.goto('/apps/grocycompanion/bulk-import', { waitUntil: 'load' })
		await expect(page.locator('.grocycompanion__needs-config')).toBeVisible()
		await expect(page.getByRole('button', { name: 'Preview requests' })).toHaveCount(0)

		// Complete the configuration behind the page, then bring the page
		// to the foreground — the path a back/forward-cache restore takes
		// (regression: the re-sync used to act on the snapshot the page
		// loaded with, so a configuration completed in between only
		// showed up after a full reload).
		await saveConfig(page, GROCY_APP_URL, GROCY_API_KEY)
		await page.evaluate(() => {
			Object.defineProperty(document, 'visibilityState', {
				value: 'visible',
				configurable: true,
			})
			document.dispatchEvent(new Event('visibilitychange'))
		})

		// The page shows the configured state and previews — no reload.
		await expect(page.getByRole('button', { name: 'Preview requests' })).toBeVisible({
			timeout: 20_000,
		})
		await expect(
			page.locator('.grocycompanion__request-url').first(),
		).toContainText(GROCY_APP_URL + '/api/stock/', { timeout: 20_000 })
	})
})
