/**
 * The Overview screen (the app's main screen): the metric cards (product
 * count, expired products, chores due), the detail lists, the sidebar
 * navigation to the Bulk import screen, the "configuration needed"
 * state, and the product search (autocomplete, the lot listing, the
 * "not in stock" state, instant updates).
 */
import { test, expect, type Page } from '@playwright/test'
import {
	login,
	requireStack,
	resetUserState,
	saveConfig,
	BASE_URL,
	GROCY_APP_URL,
	GROCY_API_KEY,
} from './helpers'

/** The overview payload through the app's own API (the DOM is checked against it). */
async function overview(page: Page): Promise<any> {
	const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/overview`)
	expect(res.status(), 'the overview endpoint must answer').toBe(200)
	const body = await res.json()
	expect(body.status, 'the overview must be ok with the seeded stack').toBe('ok')
	return body
}

/** The unit form the payload's units map picks for an amount (exactly
 * "1" is singular, everything else the plural form). */
function unitForm(amount: string, unit: string, units: Record<string, string> = {}): string {
	return amount === '1' ? unit : (units[unit] ?? unit)
}

test.describe('overview screen', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
		await resetUserState(page)
	})

	test('shows the metrics and the detail lists', async ({ page }) => {
		const data = await overview(page)
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Overview')

		// The metric cards show the API's numbers (the label is matched
		// exactly — 'Products' must not pick up 'Expired products').
		const metric = (label: string) =>
			page
				.locator('.grocycompanion__metric', {
					has: page.locator('.grocycompanion__metric-label', {
						hasText: new RegExp(`^${label}$`),
					}),
				})
				.locator('.grocycompanion__metric-value')
		// The Products card's big number is the in-stock count.
		await expect(metric('Products')).toHaveText(String(data.overview.products.in_stock), {
			timeout: 20_000,
		})
		await expect(metric('Expired products')).toHaveText(String(data.overview.expired_products.total))
		await expect(metric('Chores due')).toHaveText(String(data.overview.due_chores.total))

		// The detail lists carry the API's items (names). The expired
		// item's detail shows the remaining amount with its unit in
		// the plural form (from the payload's units map).
		for (const item of data.overview.expired_products.items) {
			const li = page
				.locator('.grocycompanion__overview-list')
				.first()
				.filter({ hasText: item.name })
			await expect(li).toBeVisible()
			if (item.unit !== '') {
				await expect(li).toContainText(
					`· ${item.amount} ${unitForm(item.amount, item.unit, data.units ?? {})} left`,
				)
			}
		}
		for (const item of data.overview.due_chores.items) {
			await expect(
				page.locator('.grocycompanion__overview-list').last().filter({ hasText: item.name }),
			).toBeVisible()
		}
	})

	test('the seeded stack shows one expired product and two chores due', async ({ page }) => {
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })
		// First metric card = Products; its number is the in-stock count
		// (the seed stocks Apple, Milk, the Kerrygold Butter sub product,
		// the two Waxy potatoes sub products and Sea salt; Egg, Butter,
		// Dried mushrooms and the Waxy parent itself have none).
		await expect(page.locator('.grocycompanion__metric-value').first()).toHaveText('6', {
			timeout: 20_000,
		})
		// Apple carries an expired lot (seeded 14 days past its best
		// before date); the other products do not.
		await expect(page.locator('.grocycompanion__metric-value').nth(1)).toHaveText('1')
		// Water the plants (due today) and Change bed linen (overdue).
		await expect(page.locator('.grocycompanion__metric-value').nth(2)).toHaveText('2')
		await expect(
			page.locator('.grocycompanion__overview-list li').filter({ hasText: 'Apple' }),
		).toBeVisible()
		await expect(
			page.locator('.grocycompanion__overview-list li').filter({ hasText: 'Water the plants' }),
		).toBeVisible()
		await expect(
			page.locator('.grocycompanion__overview-list li').filter({ hasText: 'Change bed linen' }),
		).toBeVisible()
	})

	test('the sidebar switches between the two screens', async ({ page }) => {
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Overview')

		await page.getByRole('link', { name: 'Bulk import' }).click()
		await page.waitForURL(/bulk-import/)
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Bulk import')

		await page.getByRole('link', { name: 'Overview' }).click()
		await page.waitForURL(/\/apps\/grocycompanion\/$/)
		await expect(page.locator('.grocycompanion__header h2')).toHaveText('Overview')
	})

	test('shows the needs-config state without a Grocy URL', async ({ page }) => {
		await saveConfig(page, '')
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__needs-config')).toBeVisible()
		await expect(page.getByRole('heading', { name: 'Configuration needed' })).toBeVisible()
		await expect(page.locator('.grocycompanion__needs-config-missing li')).toHaveText([
			'Grocy base URL',
		])
		await expect(page.getByRole('link', { name: 'Open settings' })).toBeVisible()

		// Leave the stack configured for the other specs.
		await saveConfig(page, GROCY_APP_URL, GROCY_API_KEY)
	})

	test('the search autocompletes and lists the product lots', async ({ page }) => {
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })
		// First metric card = Products; its number is the in-stock count
		// (the seed stocks Apple, Milk, the Kerrygold Butter sub product,
		// the two Waxy potatoes sub products and Sea salt; Egg, Butter,
		// Dried mushrooms and the Waxy parent itself have none).
		await expect(page.locator('.grocycompanion__metric-value').first()).toHaveText('6', {
			timeout: 20_000,
		})

		// The expected listing comes from the app's own endpoint — the
		// import specs may have added Apple lots on this stack.
		const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/product?name=Apple`)
		expect(res.status()).toBe(200)
		const body = (await res.json())
		const product = body.product

		const input = page.locator('.grocycompanion__search-input')
		await input.fill('App')

		// Autocomplete: the product names matching the prefix.
		const listbox = page.locator('.grocycompanion__search-suggestions[role="listbox"]')
		await expect(listbox).toBeVisible()
		await expect(listbox.locator('[role="option"]').first()).toHaveText('Apple')

		// Typing the exact name (or picking the suggestion) lists the
		// lots — the Files-style table: Amount / Purchased / Expires
		// columns, the lot's location as a gray subline.
		await input.fill('Apple')
		const result = page.locator('.grocycompanion__product-result')
		await expect(result).toBeVisible({ timeout: 20_000 })
		await expect(result.locator('.grocycompanion__product-name')).toContainText('Apple')
		await expect(result.locator('.grocycompanion__product-name')).toContainText(`stock unit: ${product.stock_unit}`)
		const header = result.locator('.grocycompanion__lots-header')
		await expect(header.locator('span').nth(0)).toHaveText('Amount')
		await expect(header.locator('span').nth(1)).toHaveText('Purchased')
		await expect(header.locator('span').nth(2)).toHaveText('Expires')
		const lots = result.locator('.grocycompanion__overview-list li')
		await expect(lots).toHaveCount(product.lots.length)
		const first = lots.first()
		// The amount with its unit in the right form (from the
		// response's units map — exactly "1" is singular).
		await expect(first.locator('.grocycompanion__lot-name')).toHaveText(
			`${product.lots[0].amount} ${unitForm(product.lots[0].amount, product.lots[0].unit, body.units ?? {})}`,
		)
		// The row carries the lot's dates, and its location (when set).
		await expect(first).toContainText(product.lots[0].purchased_date)
		await expect(first).toContainText(product.lots[0].best_before_date)
		if (product.lots[0].location !== '') {
			await expect(first).toContainText(product.lots[0].location)
		}
	})

	test('the search shows "not in stock" for a product without lots', async ({ page }) => {
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })
		// First metric card = Products; its number is the in-stock count
		// (the seed stocks Apple, Milk, the Kerrygold Butter sub product,
		// the two Waxy potatoes sub products and Sea salt; Egg, Butter,
		// Dried mushrooms and the Waxy parent itself have none).
		await expect(page.locator('.grocycompanion__metric-value').first()).toHaveText('6', {
			timeout: 20_000,
		})

		// Pick the suggestion from the dropdown (the mouse path).
		const input = page.locator('.grocycompanion__search-input')
		await input.fill('Egg')
		const option = page.locator('.grocycompanion__search-suggestions [role="option"]').first()
		await expect(option).toHaveText('Egg')
		await option.click()

		const result = page.locator('.grocycompanion__product-result')
		await expect(result).toBeVisible({ timeout: 20_000 })
		await expect(result).toContainText('Egg is not in stock.')
	})

	test('the search updates immediately as the query changes', async ({ page }) => {
		await page.goto('/apps/grocycompanion/', { waitUntil: 'load' })
		// First metric card = Products; its number is the in-stock count
		// (the seed stocks Apple, Milk, the Kerrygold Butter sub product,
		// the two Waxy potatoes sub products and Sea salt; Egg, Butter,
		// Dried mushrooms and the Waxy parent itself have none).
		await expect(page.locator('.grocycompanion__metric-value').first()).toHaveText('6', {
			timeout: 20_000,
		})

		const input = page.locator('.grocycompanion__search-input')
		await input.fill('Apple')
		const result = page.locator('.grocycompanion__product-result')
		await expect(result).toContainText('Apple', { timeout: 20_000 })

		// An in-between query is not a product: the listing is hidden.
		await input.fill('Apples')
		await expect(result).toHaveCount(0)

		// A non-matching name: hidden as well (no error, no listing).
		await input.fill('No such product 42')
		await expect(result).toHaveCount(0)

		// Back to the exact name: the listing returns (cached, instant).
		await input.fill('Apple')
		await expect(result).toContainText('Apple')
	})
})
