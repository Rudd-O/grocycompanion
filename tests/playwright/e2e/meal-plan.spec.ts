/**
 * The Meal plan screen: the metric cards (products needed in the 15-day
 * window, products to shop for), the per-product sections (the plan's
 * entries per product, the stock lots, the shortfall), the sidebar
 * navigation to the other screens, and the "configuration needed"
 * state.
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

/** The meal plan payload through the app's own API (the DOM is checked against it). */
async function mealPlan(page: Page): Promise<any> {
	const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/meal-plan-data`)
	expect(res.status(), 'the meal plan endpoint must answer').toBe(200)
	const body = await res.json()
	expect(body.status, 'the meal plan must be ok with the seeded stack').toBe('ok')
	return body
}

test.describe('meal plan screen', () => {
	test.beforeEach(async ({ page }) => {
		await requireStack()
		await login(page)
		await resetUserState(page)
	})

	test('shows the metrics and the per-product sections', async ({ page }) => {
		const data = await mealPlan(page)
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		await expect(page.locator('.grocycompanion__title h2')).toHaveText('Meal plan')

		// The metric cards show the API's numbers (the label is matched
		// exactly).
		const metric = (label: string) =>
			page
				.locator('.grocycompanion__metric', {
					has: page.locator('.grocycompanion__metric-label', {
						hasText: new RegExp(`^${label}$`),
					}),
				})
				.locator('.grocycompanion__metric-value')
		await expect(metric('Products')).toHaveText(String(data.meal_plan.products_total), {
			timeout: 20_000,
		})
		await expect(metric('To shop for')).toHaveText(String(data.meal_plan.products_with_shortfall))

		// One section per needed product, carrying the API's numbers.
		const products = data.meal_plan.products
		await expect(page.locator('.grocycompanion__mealplan-product')).toHaveCount(products.length)
		for (const product of products) {
			const section = page
				.locator('.grocycompanion__mealplan-product')
				.filter({ hasText: product.name })
			await expect(section.locator('.grocycompanion__mealplan-name')).toContainText(product.name)
			await expect(section.locator('.grocycompanion__mealplan-needed')).toHaveText(`need ${product.needed} ${product.stock_unit}`)
			await expect(section.locator('.grocycompanion__mealplan-available')).toHaveText(`· have ${product.available} ${product.stock_unit}`)
			if (product.short !== '0') {
				await expect(section.locator('.grocycompanion__mealplan-short')).toHaveText(`· short ${product.short} ${product.stock_unit}`)
			} else {
				await expect(section.locator('.grocycompanion__mealplan-short')).toHaveCount(0)
			}
			// The "In stock" column lists the product's lots, one multi-line
			// row per lot (amount + storage location, then the dates).
			const lots = section.locator('.grocycompanion__mealplan-lots')
			if (product.lots.length === 0) {
				await expect(lots).toHaveCount(0)
				await expect(section.locator('.grocycompanion__product-notinstock')).toContainText(
					`${product.name} is not in stock.`,
				)
			} else {
				await expect(lots.locator('li')).toHaveCount(product.lots.length)
			}
		}
	})

	test('the seeded plan shows what to shop for', async ({ page }) => {
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })

		// The seed (seed day = today): Apple 250 g today, Milk 1500 ml
		// (the recipe's 1 l plus the direct 500 ml), Butter 200 g via
		// the recipe, and Dried mushrooms 1 cup via the recipe in a unit
		// without a conversion into the product's stock unit (the
		// informational line — not counted in the need). Egg is planned
		// on day +15 — outside the window.
		// (Earlier import tests only add Apple lots, so the Apple need
		// and the whole-need shortfalls are the stable parts.)
		// (toContainText asserts on exactly one element, so each product's
		// heading is checked through a filter.)
		const names = page.locator('.grocycompanion__mealplan-name')
		await expect(names.filter({ hasText: 'Apple' })).toHaveCount(1, { timeout: 20_000 })
		await expect(names.filter({ hasText: 'Milk' })).toHaveCount(1)
		await expect(names.filter({ hasText: 'Butter' })).toHaveCount(1)
		await expect(names.filter({ hasText: 'Dried mushrooms' })).toHaveCount(1)
		await expect(names.filter({ hasText: 'Egg' })).toHaveCount(0)

		// Four products are needed in the window.
		await expect(page.locator('.grocycompanion__metric-value').first()).toHaveText('4')

		// The needs (stable: the seed's meal plan entries are
		// recreated on the seed day).
		await expect(page.locator('.grocycompanion__mealplan-product').filter({ hasText: 'Apple' }))
			.toContainText('need 250')
		await expect(page.locator('.grocycompanion__mealplan-product').filter({ hasText: 'Milk' }))
			.toContainText('need 1500')
		await expect(page.locator('.grocycompanion__mealplan-product').filter({ hasText: 'Butter' }))
			.toContainText('need 200')

		// Butter has no stock: the whole need is the shortfall.
		await expect(page.locator('.grocycompanion__mealplan-product').filter({ hasText: 'Butter' }))
			.toContainText('short 200')
		// Apple's need is covered by the seeded lots: no shortfall.
		await expect(
			page.locator('.grocycompanion__mealplan-product').filter({ hasText: 'Apple' }).locator('.grocycompanion__mealplan-short'),
		).toHaveCount(0)

		// Dried mushrooms: the unconvertible position is shown in its own
		// unit, not counted in the need, with the informational line
		// naming the missing conversion.
		const mushrooms = page.locator('.grocycompanion__mealplan-product').filter({ hasText: 'Dried mushrooms' })
		await expect(mushrooms).toContainText('need 0')
		await expect(mushrooms.locator('.grocycompanion__mealplan-short')).toHaveCount(0)
		await expect(mushrooms.locator('.grocycompanion__mealplan-entry-amount')).toContainText('1 cup')
		await expect(mushrooms.locator('.grocycompanion__mealplan-entry-flag')).toHaveCount(1)
		await expect(mushrooms.locator('.grocycompanion__mealplan-entry-flag'))
			.toHaveText('Dried mushrooms: no conversion from cup to pack available — not counted in the need')

		// The recipe's contribution is listed as a plan entry, labeled by
		// the recipe name and its servings.
		await expect(
			page
				.locator('.grocycompanion__mealplan-product')
				.filter({ hasText: 'Milk' })
				.locator('.grocycompanion__mealplan-entries li')
				.filter({ hasText: 'Oat porridge (2 servings)' }),
		).toBeVisible()
	})

	test('the sidebar switches between the three screens', async ({ page }) => {
		await page.goto('/apps/grocycompanion/meal-plan', { waitUntil: 'load' })
		await expect(page.locator('.grocycompanion__title h2')).toHaveText('Meal plan')

		await page.getByRole('link', { name: 'Overview' }).click()
		await page.waitForURL(/\/apps\/grocycompanion\/$/)
		await expect(page.locator('.grocycompanion__title h2')).toHaveText('Overview')

		await page.getByRole('link', { name: 'Bulk import' }).click()
		await page.waitForURL(/bulk-import/)
		await expect(page.locator('.grocycompanion__title h2')).toHaveText('Bulk import')

		await page.getByRole('link', { name: 'Meal plan' }).click()
		await page.waitForURL(/meal-plan/)
		await expect(page.locator('.grocycompanion__title h2')).toHaveText('Meal plan')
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
})
