/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { loadState } from '@nextcloud/initial-state'

// The CSRF token lives on the <head> element in v30–v35
// (window._oc_requesttoken was removed long ago).
const getToken = () =>
	document.querySelector('head[data-requesttoken]')?.dataset.requesttoken ?? ''

// Nextcloud's CSRF middleware reads `requesttoken` from the query string
// or the form body, so append it to every request URL.
const withToken = (url) => {
	const token = getToken()
	if (!token) {
		return url
	}
	return url + (url.includes('?') ? '&' : '?') + 'requesttoken=' + encodeURIComponent(token)
}

// Bodies are form-encoded (what @nextcloud/router sends): the AppFramework's
// IRequest::getParams() merges query + form fields, but never parses a JSON
// body. null/undefined become empty strings on the wire.
const formBody = (values) => new URLSearchParams(
	Object.entries(values).map(([key, value]) =>
		[key, value === null || value === undefined ? '' : String(value)]),
).toString()

/**
 * Minimal fetch helper for the app's JSON endpoints.
 * The app answers with HTTP 200 and a `status` field (see NCSPEC.md), so the
 * caller inspects `data.status` rather than the HTTP code.
 */
async function request(url, options = {}) {
	const res = await fetch(withToken(url), {
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
			Accept: 'application/json',
		},
		...options,
	})
	let data = null
	try {
		data = await res.json()
	} catch (error) {
		// non-JSON answer: surface the HTTP error
	}
	if (!res.ok || !data) {
		throw new Error(data?.message || `Request failed (HTTP ${res.status})`)
	}
	return data
}

const configUrl = '/apps/grocycompanion/config'

export const api = {
	getConfig: () => request(configUrl),
	saveConfig: (values) => request(configUrl, {
		method: 'POST',
		body: formBody(values),
	}),
	preview: (deleteImported) => request(
		`/apps/grocycompanion/preview?delete_imported=${deleteImported ? 1 : 0}`,
	),
	// Flag-only poll: reports whether an import is in flight without
	// touching the queue or Grocy — used to wait for an import to finish.
	state: () => request('/apps/grocycompanion/state'),
	// Live per-row progress of the import in flight (poll while the import
	// request is pending): progress bar + check mark per row.
	progress: () => request('/apps/grocycompanion/progress'),
	importRows: (deleteImported) => request('/apps/grocycompanion/import', {
		method: 'POST',
		body: formBody({ delete_imported: deleteImported ? 1 : 0 }),
	}),
	// Grocy reference data for the grid's typeahead (product names with
	// their defaults, unit names, location names, per-product units).
	reference: () => request('/apps/grocycompanion/reference'),
	// The overview screen's Grocy summary (product count, expired
	// products, chores due today or past). Read-only.
	overview: () => request('/apps/grocycompanion/overview'),
	// The product search of the overview screen: the lots of one product
	// (amount + stock unit, purchase date, best-before date) or the
	// "not in stock" state. Read-only.
	product: (name) => request(
		`/apps/grocycompanion/product?name=${encodeURIComponent(name)}`),
	// The meal plan screen: per-product needs of the next 15 days (today
	// through +14) with each product's stock breakdown. Read-only.
	mealPlan: () => request('/apps/grocycompanion/meal-plan-data'),
	// The Shortfall screen's table: what the cart button would write —
	// the entries to add, the entries to amend in place, and the groups
	// a checked-off entry covers. Read-only.
	shopMissingPreview: () => request('/apps/grocycompanion/meal-plan/shop-missing/preview'),
	// The Shortfall screen's cart button: the same computation, fresh —
	// the entries are written into the Grocy shopping list (a
	// checked-off entry is never amended); the screen then re-fetches
	// its table.
	shopMissing: () => request('/apps/grocycompanion/meal-plan/shop-missing', {
		method: 'POST',
	}),
	// The user's stored queue rows (to refresh the grid, e.g. after an
	// import removed rows).
	rows: () => request('/apps/grocycompanion/rows'),
	// Replace the user's stored queue with the grid's current rows
	// (the draft autosave). `rows` is a JSON array of row objects.
	saveRows: (rows) => request('/apps/grocycompanion/rows', {
		method: 'POST',
		body: formBody({ rows: JSON.stringify(rows) }),
	}),
	// Same as saveRows(), but with keepalive so the request still goes out
	// when the page is being unloaded (the beforeunload flush of the
	// autosave). The answer cannot be awaited there — fire and forget.
	saveRowsNow: (rows) => request('/apps/grocycompanion/rows', {
		method: 'POST',
		keepalive: true,
		body: formBody({ rows: JSON.stringify(rows) }),
	}),
}

export { loadState }
