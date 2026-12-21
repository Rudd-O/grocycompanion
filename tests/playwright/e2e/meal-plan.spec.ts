/**
 * The Meal plan screen: the view tabs (everything the window needs,
 * only what needs shopping — each tab carrying its count), the list of
 * product boxes (one box per product — and the entire box is the
 * discloser button: the name and the need as one sentence — "X <unit>
 * needed", then ", Y on shopping list" while the shopping list
 * counts, then ", Z short" in error red while short), the boxes (open
 * by default, collapsing on a click anywhere in the box; the plan's
 * entries, the stock lots and the shopping-list entries as three
 * stacked mini tables), the tab switching, the sidebar navigation, and
 * the "configuration needed" state.
 */
import { test, expect, type Page } from '@playwright/test'
import {
	login,
	requireStack,
	resetUserState,
	saveConfig,
	grocyShoppingList,
	grocyShoppingWrite,
	BASE_URL,
	GROCY_APP_URL,
	GROCY_API_KEY,
} from './helpers'

/** The meal plan payload through the app's own API (the DOM is checked against it). */
async function mealPlan(page: Page): Promise<any> {
	const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/meal-plan-data`)
	expect(res.status(), 'the meal plan endpoint must answer').toBe(200)
	const body = await res.json()
	expect(body.status, 'the meal plan must be ok with the seeded stack').toBe('ok')
	return body
}

/** The unit form the payload's units map picks for an amount (exactly
 * "1" is singular, everything else the plural form). */
function unitForm(amount: string, unit: string, units: Record<string, string> = {}): string {
	return amount === '1' ? unit : (units[unit] ?? unit)
}

/** The DOM text of an amount with its unit in the right form. */
function amountLabel(amount: string, unit: string, units: Record<string, string> = {}): string {
	const form = unitForm(amount, unit, units)
	return form === '' ? amount : `${amount} ${form}`
}

/** The row's summary sentence: "X <unit> needed", plus
 * ", Y on shopping list" (the amount bare — the unit is already
 * stated) while the shopping list counts toward the need, plus
 * ", Z short" (the short amount bare — the unit is already stated)
 * while short. */
function summaryText(product: any, units: Record<string, string> = {}): string {
	let text = `${amountLabel(product.needed, product.stock_unit, units)} needed`
	if (product.shopping_available !== '0') {
		text += `, ${product.shopping_available} on shopping list`
	}
	if (product.short !== '0') {
		text += `, ${product.short} short`
	}
	return text
}

function escapeRegExp(text: string): string {
	return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/** The product's box: the whole box is the discloser button, so its
 * accessible name is the product name followed by the need sentence. */
function findRow(rows: any, page: Page, name: string) {
	return rows.filter({
		has: page.getByRole('button', { name: new RegExp(`^${escapeRegExp(name)}\\s`) }),
	})
}

test.describe('meal plan screen', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
		await resetUserState(page)
	})

	test('shows the view tabs and the product boxes', async ({ page }) => {
		const data = await mealPlan(page)
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Meal plan')
		// The window's annotation next to the heading.
		await expect(page.locator('.grocycompanion__mealplan-window')).toHaveText('for the next 15 days')

		// The two view tabs: the heading labels with the counts of the
		// lists they switch to — everything the window needs, and only
		// what needs shopping (a non-zero shortfall or unconvertible
		// positions, so the count matches the tab's own rows).
		const tabs = page.getByRole('tablist', { name: 'Meal plan view' }).getByRole('tab')
		await expect(tabs, { timeout: 20_000 }).toHaveCount(2)
		const allTab = tabs.nth(0)
		const shortTab = tabs.nth(1)
		const shopCount = data.meal_plan.products.filter(
			(p: any) => p.short !== '0' || p.unconverted.length > 0,
		).length
		await expect(allTab).toContainText(String(data.meal_plan.products_total))
		await expect(allTab).toContainText('Products')
		await expect(shortTab).toContainText(String(shopCount))
		await expect(shortTab).toContainText('To shop for')
		await expect(allTab).toHaveAttribute('aria-selected', 'true')
		await expect(shortTab).toHaveAttribute('aria-selected', 'false')

		// The arrow-key navigation: the arrows switch the view and move
		// the focus between the two tabs.
		await allTab.focus()
		await page.keyboard.press('ArrowRight')
		await expect(shortTab).toHaveAttribute('aria-selected', 'true')
		await expect(shortTab).toBeFocused()
		await expect(page.locator('.grocycompanion__mealplan-row')).toHaveCount(shopCount)
		await page.keyboard.press('ArrowLeft')
		await expect(allTab).toHaveAttribute('aria-selected', 'true')
		await expect(allTab).toBeFocused()

		// One box per needed product: the box's header is the
		// discloser button (open by default), and the need as one
		// sentence — the needed amount with its unit in the right form
		// (picked from the payload's units map), then the shopping-list
		// clause while the list counts, then the shortfall clause in
		// error red, only while short.
		const units = data.meal_plan.units
		const products = data.meal_plan.products
		const rows = page.locator('.grocycompanion__mealplan-row')
		await expect(rows).toHaveCount(products.length)
		for (const product of products) {
			const row = findRow(rows, page, product.name)
			await expect(row).toHaveCount(1)
			const toggle = row.locator('.grocycompanion__mealplan-toggle')
			await expect(toggle).toHaveCount(1)
			await expect(toggle).toHaveAttribute('aria-expanded', 'true')
			const summary = row.locator('.grocycompanion__mealplan-summary')
			await expect(summary).toHaveText(summaryText(product, units))
			if (product.short === '0') {
				await expect(summary.locator('.is-short')).toHaveCount(0)
			} else {
				await expect(summary.locator('.is-short')).toHaveText(`, ${product.short} short`)
			}
		}
	})

	test('the seeded plan shows what to shop for', async ({ page }) => {
		const data = await mealPlan(page)
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		// The seed (seed day = today): Apple 250 g today, Milk 1500 ml
		// (the recipe's 1000 ml — shown as 1 l — plus the direct
		// 500 ml), Butter 200 g via the recipe (50 g in stock as the
		// sub product Kerrygold Butter), Dried mushrooms
		// 1 pack (shown as 1 cup in the position's display unit) via
		// the recipe, and Waxy potatoes 900 g on day +1 (no own stock,
		// but its sub products are — the sub products' stock counts
		// toward the parent). The seed also puts entries on the
		// shopping list: Apple 500 g, Milk 500 ml (stored in the stock
		// unit, displayed in its display unit), Butter 100 g (done —
		// still counted) and Potato bags 1 pack for the parent (in the
		// seed's second list). Egg is planned on day +15 — outside the
		// window. (Earlier import tests only add stock, so the needs
		// and the shopping-list clauses are the stable parts.)
		const rows = page.locator('.grocycompanion__mealplan-row')
		await expect(rows).toHaveCount(5, { timeout: 20_000 })
		const rowFor = (name: string) => findRow(rows, page, name)
		for (const name of ['Apple', 'Milk', 'Butter', 'Dried mushrooms', 'Waxy potatoes']) {
			await expect(rowFor(name)).toHaveCount(1)
		}
		await expect(rowFor('Egg')).toHaveCount(0)

		// The needs — as one sentence each, with the unit in the right
		// form (Dried mushrooms' need is exactly 1: the singular form),
		// the shopping-list clause while the list counts, and the
		// shortfall clause only while short.
		await expect(rowFor('Apple').locator('.grocycompanion__mealplan-summary'))
			.toHaveText('250 grams needed, 500 on shopping list')
		// Milk: the seed's milk lot is dated +30 from the seed day, so
		// re-seeding on another day adds a lot and the available total
		// (hence the shortfall) varies — the stable clauses are the
		// need and the shopping list; the short clause, if any, comes
		// from the payload.
		const milk = data.meal_plan.products.find((p: any) => p.name === 'Milk')
		await expect(rowFor('Milk').locator('.grocycompanion__mealplan-summary')).toHaveText(
			`1500 milliliters needed, 500 on shopping list` +
				(milk.short === '0' ? '' : `, ${milk.short} short`),
		)
		await expect(rowFor('Butter').locator('.grocycompanion__mealplan-summary'))
			.toHaveText('200 grams needed, 100 on shopping list, 50 short')
		await expect(rowFor('Dried mushrooms').locator('.grocycompanion__mealplan-summary'))
			.toHaveText('1 pack needed, 1 short')
		// Waxy potatoes: the sub product's shopping entry counts like
		// its stock — stock (800 g) + list (500 g) cover the need.
		await expect(rowFor('Waxy potatoes').locator('.grocycompanion__mealplan-summary'))
			.toHaveText('900 grams needed, 500 on shopping list')

		// The shortfall clause carries the bare amount — the unit is
		// already stated in the needed clause — and is absent for a
		// covered product.
		await expect(rowFor('Butter').locator('.is-short')).toHaveText(', 50 short')
		await expect(rowFor('Apple').locator('.is-short')).toHaveCount(0)
		await expect(rowFor('Waxy potatoes').locator('.is-short')).toHaveCount(0)

		// The "To shop for" tab: only the products with a shortfall
		// (the seed stack's Apple is the one without), and back to the
		// full list.
		const shortTab = page.getByRole('tab', { name: /To shop for/ })
		const allTab = page.getByRole('tab', { name: /Products/ })
		await shortTab.click()
		await expect(shortTab).toHaveAttribute('aria-selected', 'true')
		await expect(rows).toHaveCount(
			data.meal_plan.products.filter((p: any) => p.short !== '0').length,
		)
		await expect(rowFor('Apple')).toHaveCount(0)
		await allTab.click()
		await expect(allTab).toHaveAttribute('aria-selected', 'true')
		await expect(rows).toHaveCount(5)
	})

	test('the rows open to the plan entries and the stock lots', async ({ page }) => {
		const data = await mealPlan(page)
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		const units = data.meal_plan.units
		const products = data.meal_plan.products
		const rows = page.locator('.grocycompanion__mealplan-row')
		const rowFor = (name: string) => findRow(rows, page, name)
		const details = page.locator('.grocycompanion__mealplan-detail')
		// The list sits in the server's order, so the details sit in
		// the payload's order.
		const detailFor = (name: string) =>
			details.nth(products.findIndex((p: any) => p.name === name))

		// The boxes are open by default: one detail per product.
		await expect(details).toHaveCount(products.length, { timeout: 20_000 })

		// Waxy potatoes: 900 g from the plan's direct entry; the stock
		// is its two sub products' lots, converted into the parent's
		// stock unit and listed with the sub product's name.
		const waxy = products.find((p: any) => p.name === 'Waxy potatoes')
		const detail = detailFor('Waxy potatoes')
		const mini = (caption: string) =>
			detail.locator('table.grocycompanion__mealplan-mini').filter({
				has: page.locator('caption', { hasText: caption }),
			})
		await expect(mini('Needed from the plan')).toBeVisible()
		await expect(mini('In stock')).toBeVisible()
		await expect(mini('On the shopping list')).toBeVisible()

		// The plan's entry: the day, the source with its note in
		// quotes, the amount in the plural form.
		await expect(mini('Needed from the plan').locator('tbody tr')).toHaveCount(waxy.entries.length)
		const entry = waxy.entries[0]
		const planRow = mini('Needed from the plan').locator('tbody tr').first()
		await expect(planRow.locator('td').nth(0)).toHaveText(entry.day)
		await expect(planRow.locator('td').nth(1)).toHaveText(`Meal plan · “${entry.note}”`)
		await expect(planRow.locator('td').nth(2)).toHaveText(amountLabel(entry.amount, entry.unit, units))

		// The stock lots: soonest to expire first (the converted Potato
		// bags lot, then the Ratte potatoes lot), each with its sub
		// product's name in its own Product column, then the location,
		// the note (a dash when the entry has none) and the two dates.
		const stockRows = mini('In stock').locator('tbody tr')
		await expect(stockRows).toHaveCount(waxy.lots.length)
		for (const [i, lot] of waxy.lots.entries()) {
			const cells = stockRows.nth(i).locator('td')
			await expect(cells.nth(0)).toHaveText(lot.product)
			await expect(cells.nth(1)).toHaveText(amountLabel(lot.amount, lot.unit, units))
			await expect(cells.nth(2)).toHaveText(lot.location || '—')
			await expect(cells.nth(3)).toHaveText(lot.note || '—')
			await expect(cells.nth(4)).toHaveText(lot.purchased_date)
			await expect(cells.nth(5)).toHaveText(lot.best_before_date)
		}

		// The shopping-list entries: the sub product's entry counts
		// like its stock — listed with the sub product's name, in the
		// entry's own display unit, with the list's name and the
		// entry's note.
		const shopRows = mini('On the shopping list').locator('tbody tr')
		await expect(shopRows).toHaveCount(waxy.shopping.length)
		for (const [i, row] of waxy.shopping.entries()) {
			const cells = shopRows.nth(i).locator('td')
			await expect(cells.nth(0)).toHaveText(row.product)
			await expect(cells.nth(1)).toHaveText(amountLabel(row.amount, row.unit, units))
			await expect(cells.nth(2)).toHaveText(row.list || '—')
			await expect(cells.nth(3)).toHaveText(row.note || '—')
		}
		await expect(shopRows.first().locator('td').nth(0)).toHaveText('Potato bags 500g')
		await expect(shopRows.first().locator('td').nth(1)).toHaveText('1 pack')
		await expect(shopRows.first().locator('td').nth(2)).toHaveText('Seed list')
		await expect(shopRows.first().locator('td').nth(3)).toHaveText('seed:shop bags')

		// Dried mushrooms: a product without lots and without shopping
		// entries — the stock and shopping tables (with their titles)
		// are absent, so the box shows the plan table only.
		// The recipe position is shown in its display unit: exactly 1,
		// the singular form — with the recipe's name and servings as
		// the source.
		const mushrooms = products.find((p: any) => p.name === 'Dried mushrooms')
		const mushroomDetail = detailFor('Dried mushrooms')
		const mushroomRow = mushroomDetail
			.locator('table.grocycompanion__mealplan-mini')
			.first()
			.locator('tbody tr')
		await expect(mushroomRow.locator('td').nth(0)).toHaveText(mushrooms.entries[0].day)
		await expect(mushroomRow.locator('td').nth(1)).toContainText('Oat porridge (2 servings)')
		await expect(mushroomRow.locator('td').nth(2)).toHaveText('1 cup')
		const mushroomTables = mushroomDetail.locator('table.grocycompanion__mealplan-mini')
		await expect(mushroomTables).toHaveCount(1)
		await expect(
			mushroomTables.filter({ has: page.locator('caption', { hasText: 'In stock' }) }),
		).toHaveCount(0)
		await expect(
			mushroomTables.filter({ has: page.locator('caption', { hasText: 'On the shopping list' }) }),
		).toHaveCount(0)

		// The whole box is the discloser — a click on the need
		// sentence (not just the name) collapses the row, and a click
		// on the name reopens it.
		const mushroomButton = rowFor('Dried mushrooms').getByRole('button')
		await expect(mushroomButton).toHaveAttribute('aria-expanded', 'true')
		await mushroomButton.locator('.grocycompanion__mealplan-summary').click()
		await expect(details).toHaveCount(products.length - 1)
		await expect(mushroomButton).toHaveAttribute('aria-expanded', 'false')
		await mushroomButton.locator('.grocycompanion__mealplan-name').click()
		await expect(details).toHaveCount(products.length)
		await expect(mushroomButton).toHaveAttribute('aria-expanded', 'true')
	})

	test('the mini tables restack vertically on narrow screens', async ({ page }) => {
		const data = await mealPlan(page)
		await page.setViewportSize({ width: 500, height: 900 })
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		// The box stacks: the name on its own line (the chevron at the
		// line's right end), the need sentence under it — the name's
		// left margin lines up with the sentence's.
		const firstRow = page.locator('.grocycompanion__mealplan-row').first()
		const nameBox = await firstRow.locator('.grocycompanion__mealplan-name').boundingBox()
		const summaryBox = await firstRow.locator('.grocycompanion__mealplan-summary').boundingBox()
		expect(nameBox && summaryBox, 'both lines must be laid out').toBeTruthy()
		expect(nameBox!.x).toBe(summaryBox!.x)

		const waxy = data.meal_plan.products.find((p: any) => p.name === 'Waxy potatoes')
		const detail = page
			.locator('.grocycompanion__mealplan-detail')
			.filter({ hasText: 'Potato bags' })
		const stock = detail
			.locator('table.grocycompanion__mealplan-mini')
			.filter({ has: page.locator('caption', { hasText: 'In stock' }) })

		// The column headers are hidden, and each lot is a vertical
		// card: the cells become label / value lines (the labels from
		// the data-labels). (tbody > tr: the thead row also matches
		// "tbody tr", via the outer table's tbody ancestor.)
		await expect(stock.locator('thead')).toBeHidden()
		const cards = stock.locator('tbody > tr')
		await expect(cards).toHaveCount(waxy.lots.length, { timeout: 20_000 })
		const cells = cards.first().locator('td')
		await expect(cells.nth(0)).toHaveText(waxy.lots[0].product)
		const label = await cells.nth(0).evaluate(
			(el) => getComputedStyle(el, '::before').content,
		)
		expect(label).toContain('Product')
		// The lines stack vertically, one per line (the value spans
		// carry the boxes — in narrow the tds are display: contents).
		const v0 = await cells
			.nth(0)
			.locator('.grocycompanion__mealplan-mini-value')
			.boundingBox()
		const v1 = await cells
			.nth(1)
			.locator('.grocycompanion__mealplan-mini-value')
			.boundingBox()
		expect(v0 && v1, 'both values must be laid out').toBeTruthy()
		expect(v1!.y).toBeGreaterThanOrEqual(v0!.y + v0!.height)
	})

	test('the sidebar switches between the three screens', async ({ page }) => {
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Meal plan')

		await page.getByRole('link', { name: 'Overview' }).click()
		await page.waitForURL(/\/apps\/grocycompanion\/$/)
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Overview')

		await page.getByRole('link', { name: 'Bulk import' }).click()
		await page.waitForURL(/bulk-import/)
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Bulk import')

		await page.getByRole('link', { name: 'Meal plan' }).click()
		await page.waitForURL(/meal-plan/)
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Meal plan')
	})

	test('shows the needs-config state without a Grocy URL', async ({ page }) => {
		await saveConfig(page, '')
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__needs-config')).toBeVisible()
		await expect(page.getByRole('heading', { name: 'Configuration needed' })).toBeVisible()
		await expect(page.locator('.grocycompanion__needs-config-missing li')).toHaveText([
			'Grocy base URL',
		])
		await expect(page.getByRole('link', { name: 'Open settings' })).toBeVisible()

		// Leave the stack configured for the other specs.
		await saveConfig(page, GROCY_APP_URL, GROCY_API_KEY)
	})

	test('the shopping list button adds the missing products, in place', async ({ page }) => {
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		// The button next to Refresh: the cart icon, the accessible
		// name, the tooltip explaining the addition.
		const button = page.getByRole('button', { name: 'To shopping list' })
		await expect(button).toBeVisible({ timeout: 20_000 })
		await expect(button).toHaveAttribute(
			'title',
			'The products the plan still misses, and the minimum-stock top-ups, are added to the Grocy shopping list',
		)

		// The baseline: the seed's shopping entries (host side), so the
		// test can verify the writes and restore the stack afterwards.
		const before = await grocyShoppingList()
		expect(before, 'the shopping list must be reachable from the host').not.toBeNull()
		const beforeAmounts = new Map(before!.map((row) => [String(row.id), row.amount]))
		const beforeIds = new Set(beforeAmounts.keys())

		try {
			// The first press: the status line reports the addition, and
			// the screen re-fetches its document — no page reload — so
			// the written entries show up in the boxes' shopping tables.
			await button.click()
			const status = page.locator('.grocycompanion__banner')
			await expect(status).toBeVisible({ timeout: 20_000 })
			const statusText = ((await status.textContent()) ?? '').trim()
			expect(statusText).toMatch(
				/^(Added \d+ entr(y|ies)( and updated \d+ entr(y|ies))?|Updated \d+ entr(y|ies)) in “.+.”$|^Nothing to add/,
			)

			// The writes landed: the seed's Dried mushrooms are short
			// (1 pack, no stock), so at least one entry was created —
			// noted "Needed for …", all in one list.
			const after = await grocyShoppingList()
			expect(after).not.toBeNull()
			const created = after!.filter((row) => !beforeIds.has(String(row.id)))
			expect(created.length, 'the missing products were added').toBeGreaterThanOrEqual(1)
			for (const row of created) {
				expect(String(row.note)).toMatch(/^Needed for /)
				expect(Number(row.amount)).toBeGreaterThan(0)
			}
			const lists = new Set(created.map((row) => String(row.shopping_list_id)))
			expect(lists.size).toBe(1, 'the additions went to one list')

			// The screen re-fetched its document: the payload now
			// carries the new entries (they show in the boxes'
			// shopping-list tables).
			const data = await mealPlan(page)
			let neededRows = 0
			for (const product of data.meal_plan.products) {
				for (const row of product.shopping) {
					if (String(row.note).startsWith('Needed for ')) {
						neededRows++
					}
				}
			}
			expect(neededRows).toBe(created.length)

			// The second press: the same entries are updated in place —
			// the status reports updates, and nothing is duplicated.
			await button.click()
			await expect(status).toContainText(/Updated \d+ entr/, { timeout: 20_000 })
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
})
