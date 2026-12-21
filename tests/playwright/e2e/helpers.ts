/**
 * Shared helpers for the L4 E2E suite: environment, the stack probe,
 * the NC34 login flow, and test-only access to the app's own HTTP API
 * (used to set the per-user state — queue and config — deterministically
 * before the UI is exercised).
 */
import { test, expect, type Page } from '@playwright/test'

export const BASE_URL = process.env.GI_E2E_BASE_URL ?? 'http://localhost:8080'
export const E2E_USER = process.env.GI_E2E_USER ?? 'admin'
export const E2E_PASSWORD = process.env.GI_E2E_PASSWORD ?? 'grocy-test-2026'

// Grocy URL the APP reaches (the NC container reaches Grocy by
// container name) and the seeded Grocy API key.
export const GROCY_APP_URL = process.env.GI_E2E_GROCY_APP_URL ?? 'http://grocy'
export const GROCY_API_KEY =
	process.env.GI_E2E_GROCY_KEY ?? '1c7ff45ddc8c3661735bd201787fa0c09acf043420392801'
// Grocy as reached from the HOST (verifies what landed on the Grocy side).
export const GROCY_HOST_URL = process.env.GI_E2E_GROCY_HOST_URL ?? 'http://localhost:8090'

let stackAvailable: boolean | null = null

/** True when the Nextcloud stack answers /status.php. */
export async function stackUp(): Promise<boolean> {
	if (stackAvailable !== null) {
		return stackAvailable
	}
	try {
		const res = await fetch(BASE_URL + '/status.php', { signal: AbortSignal.timeout(5000) })
		stackAvailable = res.status === 200
	} catch {
		stackAvailable = false
	}
	return stackAvailable
}

/** Skip the whole suite when the stack is not up (make nc-up). */
export async function requireStack(): Promise<void> {
	const up = await stackUp()
	test.skip(!up, `Nextcloud stack not reachable at ${BASE_URL} (make nc-up && make grocy-up)`)
}

/**
 * The NC34 login flow: GET the login page, fill #user / #password,
 * press the "Log in" button. (Browsers send the Origin header on the
 * POST, which the server requires — the L3 functional suite had to add
 * it by hand for curl.)
 */
export async function login(page: Page): Promise<void> {
	await page.goto('/index.php/login', { waitUntil: 'load' })
	await page.waitForSelector('#user')
	await page.fill('#user', E2E_USER)
	await page.fill('#password', E2E_PASSWORD)
	await page.getByRole('button', { name: 'Log in', exact: true }).click()
	// The redirect can be slow right after a container start (first
	// login also triggers the firstrunwizard's background jobs).
	await page.waitForURL((url) => url.pathname.includes('/apps/'), { timeout: 60_000 })
	await dismissFirstRunWizard(page)
}

/**
 * A fresh instance shows the first-run wizard (an opaque modal, id
 * `firstrunwizard`) to the user on their first page render; it
 * intercepts pointer events on every page and blocks the suite.
 * Dismiss it if present. The dismissal is stored server-side per user
 * (the wizard's close endpoint), so it happens at most once per user —
 * on a live instance the check is a no-op. (The empty mount div
 * `#firstrunwizard` exists even when the wizard is closed, so the
 * visible modal is selected by its `modal-mask` class.)
 */
export async function dismissFirstRunWizard(page: Page): Promise<void> {
	const wizard = page.locator('#firstrunwizard.modal-mask')
	await wizard
		.first()
		.waitFor({ state: 'visible', timeout: 10_000 })
		.catch(() => {})
	if (!(await wizard.first().isVisible().catch(() => false))) {
		return
	}
	await wizard.first().getByRole('button', { name: 'Close', exact: true }).click()
	await wizard
		.first()
		.waitFor({ state: 'hidden', timeout: 10_000 })
		.catch(() => {})
}

/** The session request token from the page (head[data-requesttoken]). */
async function requestToken(page: Page): Promise<string> {
	return (await page.locator('head[data-requesttoken]').getAttribute('data-requesttoken')) ?? ''
}

/**
 * Replace the logged-in user's app config through the app's own API,
 * on the same session as the page (cookie jar + CSRF token).
 * An empty key keeps the stored one (the server's contract).
 */
export async function saveConfig(
	page: Page,
	grocyBaseUrl: string,
	grocyApiKey = '',
): Promise<{ grocy_base_url: string; has_api_key: boolean }> {
	const token = await requestToken(page)
	const res = await page.request.post(
		`${BASE_URL}/apps/grocycompanion/config?requesttoken=${encodeURIComponent(token)}`,
		{ form: { grocy_base_url: grocyBaseUrl, grocy_api_key: grocyApiKey } },
	)
	expect(res.status(), 'saving the config must succeed').toBe(200)
	return (await res.json()) as { grocy_base_url: string; has_api_key: boolean }
}

/** Replace the logged-in user's import queue through the app's own API. */
export async function setQueue(page: Page, rows: Array<Record<string, string>>): Promise<void> {
	const token = await requestToken(page)
	const res = await page.request.post(
		`${BASE_URL}/apps/grocycompanion/rows?requesttoken=${encodeURIComponent(token)}`,
		{ form: { rows: JSON.stringify(rows) } },
	)
	expect(res.status(), 'saving the queue must succeed').toBe(200)
	expect(await res.json(), 'the queue save must be accepted').toEqual({ status: 'ok' })
}

/** Read the logged-in user's import queue. */
export async function getQueue(page: Page): Promise<Array<Record<string, string>>> {
	const res = await page.request.get(`${BASE_URL}/apps/grocycompanion/rows`)
	expect(res.status()).toBe(200)
	const body = (await res.json()) as { rows?: Array<Record<string, string>> }
	return body.rows ?? []
}

/**
 * Deterministic starting point for every test: the seeded config plus
 * an empty queue (the tests all share one user, so the state has to be
 * reset, not assumed).
 */
export async function resetUserState(page: Page): Promise<void> {
	await saveConfig(page, GROCY_APP_URL, GROCY_API_KEY)
	await setQueue(page, [])
}

/**
 * The Grocy stock log as seen from the HOST (null when Grocy is
 * unreachable — specs that verify on the Grocy side skip that
 * assertion in that case).
 */
export async function grocyStockLog(): Promise<Array<Record<string, unknown>> | null> {
	try {
		const res = await fetch(GROCY_HOST_URL + '/api/objects/stock_log', {
			headers: { 'GROCY-API-KEY': GROCY_API_KEY },
			signal: AbortSignal.timeout(5000),
		})
		if (!res.ok) {
			return null
		}
		return (await res.json()) as Array<Record<string, unknown>>
	} catch {
		return null
	}
}

/**
 * The Grocy shopping list as seen from the HOST (null when Grocy is
 * unreachable — specs that verify on the Grocy side skip that
 * assertion in that case).
 */
export async function grocyShoppingList(): Promise<Array<Record<string, unknown>> | null> {
	try {
		const res = await fetch(GROCY_HOST_URL + '/api/objects/shopping_list', {
			headers: { 'GROCY-API-KEY': GROCY_API_KEY },
			signal: AbortSignal.timeout(5000),
		})
		if (!res.ok) {
			return null
		}
		return (await res.json()) as Array<Record<string, unknown>>
	} catch {
		return null
	}
}

/**
 * A write on the Grocy shopping list from the HOST — DELETE an entry
 * or PUT an entry's amount. Specs that mutate the shopping list use
 * it to restore the stack afterwards. Returns whether the write
 * succeeded.
 */
export async function grocyShoppingWrite(
	method: 'DELETE' | 'PUT',
	id: string,
	body?: Record<string, unknown>,
): Promise<boolean> {
	try {
		const res = await fetch(GROCY_HOST_URL + `/api/objects/shopping_list/${id}`, {
			method,
			headers: {
				'GROCY-API-KEY': GROCY_API_KEY,
				'Content-Type': 'application/json',
			},
			body: body === undefined ? undefined : JSON.stringify(body),
			signal: AbortSignal.timeout(5000),
		})
		return res.ok
	} catch {
		return false
	}
}
