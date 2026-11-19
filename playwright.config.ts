/**
 * L4 Playwright E2E configuration for the grocycompanion app
 * (the browser layer of the NCTESTS.md plan).
 *
 * The suite drives a real browser against a live Nextcloud stack
 * (`make nc-up && make grocy-up`) and verifies the import end to end —
 * including on the Grocy side. Environment overrides (all optional; the
 * defaults match the local `make nc-up` / `make grocy-up` stack):
 *   GI_E2E_BASE_URL       Nextcloud the tests hit (host port)
 *   GI_E2E_USER           login user
 *   GI_E2E_PASSWORD       login password
 *   GI_E2E_CHROMIUM       path to a Chromium binary to launch (used when
 *                         Playwright's own browser download is not
 *                         available on the machine)
 *   GI_E2E_GROCY_APP_URL  Grocy base URL the APP stores (as seen from the
 *                         NC container)
 *   GI_E2E_GROCY_KEY      the seeded Grocy API key
 *   GI_E2E_GROCY_HOST_URL Grocy the HOST verifies against
 *
 * When the stack is unreachable the suite skips itself (it stays green
 * on machines without the stack; CI brings the stack up first).
 */
import { defineConfig, devices } from '@playwright/test'

const baseURL = process.env.GI_E2E_BASE_URL ?? 'http://localhost:8080'
const chromiumPath = process.env.GI_E2E_CHROMIUM || undefined

export default defineConfig({
	testDir: 'tests/playwright/e2e',
	testMatch: ['**/*.spec.ts'],
	// Every test logs in as the same user, whose server-side state
	// (queue + config) is shared — the tests must run one at a time.
	workers: 1,
	fullyParallel: false,
	timeout: 90_000,
	expect: { timeout: 15_000 },
	retries: process.env.CI ? 1 : 0,
	reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : [['list']],
	outputDir: 'test-results',
	use: {
		baseURL,
		headless: true,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{
			name: 'chromium',
			use: {
				...devices['Desktop Chrome'],
				launchOptions: chromiumPath ? { executablePath: chromiumPath } : undefined,
			},
		},
	],
})
