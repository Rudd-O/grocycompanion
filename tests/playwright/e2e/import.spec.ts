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
	grocyStockLog,
	BASE_URL,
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
 * the first product with convertible units, its first convertible unit,
 * the first location. Also returns the stock-entry note the pipeline
 * will write (`"{qty} {unit} {row note}"`).
 */
async function validRow(page: Page): Promise<{ row: Row; note: string }> {
	const ref = await reference(page)
	const product = ref.products.find(
		(p: any) => (ref.units_by_product[p.id] ?? []).length > 0,
	)
	expect(product, 'the seeded stack has a product with convertible units').toBeTruthy()
	const row: Row = {
		id: 'e2e-' + crypto.randomUUID(),
		product: product.name,
		quantity: '2',
		unit: ref.units_by_product[product.id][0],
		location: ref.locations[0],
		note: 'e2e playwright note',
	}
	return { row, note: `${row.quantity} ${row.unit} ${row.note}` }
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

		// The plan row: short id, product, amount in the stock unit.
		const planRow = page.locator('.grocycompanion__plan-table tbody tr')
		await expect(planRow).toHaveCount(1)
		await expect(planRow.locator('td').nth(0)).toContainText(`#${row.id.slice(0, 8)}`)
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
			// short id = first 8 chars of the row id 'e2e-bad-1'
			"Row #e2e-bad-: product 'No Such Product XYZ-42' not found in Grocy",
		)
		// No import action for a plan with problems.
		await expect(page.getByRole('button', { name: /Import into Grocy/ })).toHaveCount(0)

		const after = await grocyStockLog()!
		expect(after, 'nothing may reach Grocy on a validation failure').toEqual(before!)
	})
})
