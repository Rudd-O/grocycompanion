/**
 * The Shortfall screen: the shopping-list additions the window's plan
 * still misses — one row per group (product, display unit, note): the
 * amount to write (an update shows the amount it replaces), the note
 * and the action (Add / Update / Keep / No change; a group a checked-off entry
 * covers is the muted "No change" row) — and the header bar's cart
 * button, which writes the listed additions into the Grocy shopping
 * list and re-fetches the table (so the table then shows the updates
 * instead of the additions).
 */
import { test, expect } from '@playwright/test'
import {
	login,
	requireStack,
	resetUserState,
	grocyShoppingList,
	grocyShoppingWrite,
	BASE_URL,
} from './helpers'

/** The preview endpoint's answer (the table's own source). */
async function preview(page: any): Promise<any> {
	const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/meal-plan/shop-missing/preview`)
	expect(res.status(), 'the preview endpoint must answer').toBe(200)
	const body = await res.json()
	expect(body.status, 'the preview must be ok').toBe('ok')
	return body
}

/** The action label the Shortfall screen shows for a preview entry:
 * an update whose written amount equals the amount the list already
 * carries reads "Keep". */
function actionOf(entry: any): string {
	if (entry.action === 'add') {
		return 'Add'
	}
	if (entry.action === 'skip') {
		return 'No change'
	}
	return entry.current_amount !== null && entry.current_amount !== undefined && Number(entry.current_amount) === Number(entry.amount)
		? 'Keep'
		: 'Update'
}

test.describe('shortfall screen', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
		await resetUserState(page)
	})

	test('the screen lists what the cart would write', async ({ page }) => {
		await page.goto('/apps/grocycompanion/shortfall', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Shortfall')
		await expect(page.locator('.grocycompanion__mealplan-window')).toHaveText('for the next 15 days')

		// The cart button in the header bar: the accessible name and the
		// tooltip explaining the write.
		const button = page.getByRole('button', { name: 'To shopping list' })
		await expect(button).toBeVisible({ timeout: 20_000 })
		await expect(button).toHaveAttribute(
			'title',
			'The products the plan still misses, the minimum-stock top-ups, and the products below their minimum stock, are added to the Grocy shopping list',
		)

		// The table: one row per preview entry — the product, the amount
		// (containing it), the note and the action in the endpoint's
		// words.
		const data = await preview(page)
		expect(data.entries.length, 'the seeded plan misses products').toBeGreaterThan(0)
		const table = page.locator('.grocycompanion__shop-table')
		const rows = table.locator('tbody tr')
		await expect(rows, { timeout: 20_000 }).toHaveCount(data.entries.length)
		for (const [i, entry] of data.entries.entries()) {
			const cells = rows.nth(i).locator('td')
			await expect(cells.nth(0)).toHaveText(String(entry.product_name))
			await expect(cells.nth(1)).toContainText(String(entry.amount))
			await expect(cells.nth(2)).toHaveText(String(entry.note))
			const action = actionOf(entry)
			await expect(cells.nth(3)).toHaveText(action)
		}
	})

	test('opened stock does not protect the minimum — the seeded Sea salt', async ({ page }) => {
		const data = await preview(page)
		const salt = data.entries.find((entry: any) => entry.product_name === 'Sea salt')
		expect(salt, 'the seeded Sea salt tops up').toBeDefined()
		expect(salt.note).toBe('Needed for minimum stock')
		// min 400 g − the unopened 300 g: the opened 250 g do not
		// protect the minimum (the product's treat_opened_as_out_of_stock
		// flag — Grocy's own below-minimum counts them as missing).
		expect(Number(salt.amount)).toBe(100)
		expect(salt.action).toBe('add')

		// The screen's table carries the row too.
		await page.goto('/apps/grocycompanion/shortfall', { waitUntil: 'load' })
		const rows = page.locator('.grocycompanion__shop-table tbody tr')
		await expect(rows, { timeout: 20_000 }).toHaveCount(data.entries.length)
		const saltRow = rows.filter({ hasText: 'Sea salt' })
		await expect(saltRow).toHaveCount(1)
		await expect(saltRow.locator('td').nth(1)).toContainText('100')
		await expect(saltRow.locator('td').nth(2)).toHaveText('Needed for minimum stock')
	})

	test('the cart button writes the additions, then re-fetches the table', async ({ page }) => {
		await page.goto('/apps/grocycompanion/shortfall', { waitUntil: 'load' })
		const table = page.locator('.grocycompanion__shop-table')
		await expect(table.locator('tbody tr').first(), { timeout: 20_000 }).toBeVisible()

		// The baseline: the shopping list as it is (host side), so the
		// test can verify the writes and restore the stack afterwards.
		const before = await grocyShoppingList()
		expect(before, 'the shopping list must be reachable from the host').not.toBeNull()
		const beforeIds = new Set(before!.map((row) => String(row.id)))
		const beforeAmounts = new Map(before!.map((row) => [String(row.id), row.amount]))

		try {
			// What the press would write, before it does: the adds are
			// the creations to expect (a list that already carries the
			// groups expects none — the press then updates in place).
			const before0 = await preview(page)
			const expectedAdds = before0.entries.filter(
				(entry: any) => entry.action === 'add').length

			// The first press: the status line reports the addition and
			// the table is re-fetched — the groups now have entries on
			// the list, so they read as updates, not additions.
			await page.getByRole('button', { name: 'To shopping list' }).click()
			const status = page.locator('.grocycompanion__banner')
			await expect(status).toBeVisible({ timeout: 20_000 })
			const statusText = ((await status.textContent()) ?? '').trim()
			expect(statusText).toMatch(
				/^(Added \d+ entr(y|ies)( and updated \d+ entr(y|ies))?|Updated \d+ entr(y|ies)) in “.+.”$|^Nothing to add/,
			)

			// The writes landed: exactly the previewed adds were created
			// (noted "Needed for …"), and every group is on the list.
			const after = await grocyShoppingList()
			expect(after).not.toBeNull()
			const created = after!.filter((row) => !beforeIds.has(String(row.id)))
			expect(created.length, 'the previewed adds were created').toBe(expectedAdds)
			for (const row of created) {
				expect(String(row.note)).toMatch(/^Needed for /)
				expect(Number(row.amount)).toBeGreaterThan(0)
			}

			// The re-fetched table: the additions are on the list now,
			// so no row reads "Add" any more.
			await expect
				.poll(
					async () =>
						(await table.locator('tbody tr td:nth-child(4)').allTextContents()).every((text) => text !== 'Add'),
					{ timeout: 20_000 },
				)
				.toBe(true)

			// The second press: the same entries are updated in place —
			// the status reports updates, and nothing is duplicated.
			await page.getByRole('button', { name: 'To shopping list' }).click()
			await expect(status).toContainText(/Updated \d+ entr/, { timeout: 20_000 })
			// The re-fetched table: the written amounts are on the list
			// now, so the update rows read "Keep" (their amount no
			// longer changes).
			const data2 = await preview(page)
			await expect
				.poll(async () => table.locator('tbody tr td:nth-child(4)').allTextContents(), { timeout: 20_000 })
				.toEqual(data2.entries.map(actionOf))
			const after2 = await grocyShoppingList()
			expect(after2).not.toBeNull()
			const ids1 = after!.map((row) => String(row.id)).sort()
			const ids2 = after2!.map((row) => String(row.id)).sort()
			expect(ids2).toEqual(ids1)
		} finally {
			// Restore the stack: the created entries are removed and the
			// touched baseline entries' amounts are put back.
			const current = await grocyShoppingList()
			for (const row of current ?? []) {
				const id = String(row.id)
				if (!beforeIds.has(id)) {
					await grocyShoppingWrite('DELETE', id)
				} else if (String(beforeAmounts.get(id)) !== String(row.amount)) {
					await grocyShoppingWrite('PUT', id, { amount: beforeAmounts.get(id) })
				}
			}
		}
	})

	test('the sidebar links to the screen below Meal plan', async ({ page }) => {
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		// The sidebar order: Overview, Meal plan, Shortfall, Bulk import.
		const links = page.getByRole('navigation', { name: 'Grocy companion' }).getByRole('link')
		const names = await links.allTextContents()
		const order = names.map((name) => name.trim()).filter((name) =>
			['Overview', 'Meal plan', 'Shortfall', 'Bulk import'].includes(name))
		expect(order).toEqual(['Overview', 'Meal plan', 'Shortfall', 'Bulk import'])

		await page.getByRole('link', { name: 'Shortfall' }).click()
		await page.waitForURL(/shortfall/)
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Shortfall')
	})

	test('the table restacks into vertical cards on narrow screens', async ({ page }) => {
		const data = await preview(page)
		expect(data.entries.length, 'the seeded plan misses products').toBeGreaterThan(0)

		// Narrow portrait: the column headers are hidden and each row is
		// a card of label / value lines (the labels from the
		// data-labels) — the Meal plan screen's mini-table pattern.
		// Every value starts at the same place (the shared value
		// track), and the covered hint (when the row carries one)
		// stays in that track, under the amount.
		await page.setViewportSize({ width: 500, height: 900 })
		await page.goto('/apps/grocycompanion/shortfall', { waitUntil: 'load' })
		const table = page.locator('.grocycompanion__shop-table')
		await expect(table.locator('thead')).toBeHidden({ timeout: 20_000 })
		const cards = table.locator('tbody tr')
		await expect(cards).toHaveCount(data.entries.length)
		const first = cards.first().locator('td')
		for (const [i, label] of ['Product', 'Amount', 'Note', 'Action'].entries()) {
			const content = await first.nth(i).evaluate((el) => getComputedStyle(el, '::before').content)
			expect(content, `the ${label} label`).toContain(label)
		}
		const productValue = await first.nth(0).locator('.grocycompanion__shop-cell').boundingBox()
		const amountValue = await first.nth(1).locator('.grocycompanion__shop-cell').boundingBox()
		expect(productValue && amountValue, 'both values must be laid out').toBeTruthy()
		expect(productValue!.x).toBe(amountValue!.x)
		const covered = first.nth(1).locator('.grocycompanion__shop-covered')
		if (await covered.count()) {
			const coveredBox = await covered.boundingBox()
			expect(coveredBox!.x, 'the covered hint stays in the value track').toBe(amountValue!.x)
		}

		// Normal landscape: the wide table — the column headers are
		// visible again, one row per entry.
		await page.setViewportSize({ width: 900, height: 500 })
		await page.reload({ waitUntil: 'load' })
		await expect(table.locator('thead')).toBeVisible({ timeout: 20_000 })
		await expect(cards).toHaveCount(data.entries.length)
	})
})
