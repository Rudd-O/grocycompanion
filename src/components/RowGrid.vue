<script setup>
import { ref, nextTick } from 'vue'

/**
 * The import queue as a grid of text boxes (replaces the Nextcloud
 * Tables table as the data-entry surface).
 *
 * Rules:
 *  - the grid always has at least one row; as the user types in the last
 *    row a new empty row is added below it, and a row that is entirely
 *    empty is deleted again once focus has left it (the last row is
 *    never deleted, it is kept as the place to keep typing; a row the
 *    user is still editing is never deleted out from under the cursor);
 *  - the product, unit and location fields have "typeahead": from three
 *    characters on, a dropdown of substring matches (most likely first)
 *    can be selected with ENTER or by tabbing out of the field; ESC or
 *    unfocusing the field dismisses it without committing;
 *  - when a product name is entered that matches a product, and the row is
 *    the very last (now-nonempty) row, an empty unit field gains the
 *    product's default purchase unit and an empty location field its
 *    default storage area (playing nice with the fill-down rule, which
 *    takes care of the other rows);
 *  - TAB / Shift-TAB walk the grid in row-major order (at the last/first
 *    field of a row they jump to the first/last field of the next/previous
 *    row); Arrow-Down / Arrow-Up move between rows in the same column
 *    (while a dropdown is open they move the highlighted candidate).
 *
 * Every change is announced to the parent through the "rows-changed"
 * event (a new array of plain row objects); the parent persists it.
 */
const props = defineProps({
	// Plain rows restored from the server (initial queue contents).
	initialRows: { type: Array, default: () => [] },
	// Grocy reference data for the typeahead:
	// { products: [{id, name, default_unit, default_location}],
	//   units: [string], locations: [string],
	//   units_by_product: { productId: [string] } } — or null while
	// unavailable (the grid still works, without suggestions).
	reference: { type: Object, default: null },
})

const emit = defineEmits(['rows-changed'])

const COLS = ['product', 'quantity', 'unit', 'location', 'note']
const COL_LABELS = {
	product: 'Product',
	quantity: 'Quantity',
	unit: 'Unit',
	location: 'Location',
	note: 'Note',
}
const TYPEAHEAD_COLS = new Set(['product', 'unit', 'location'])
const MIN_QUERY_LENGTH = 3
const MAX_SUGGESTIONS = 8

function genId() {
	if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
		return crypto.randomUUID()
	}
	return 'r' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10)
}

function newRow() {
	return { id: genId(), product: '', quantity: '', unit: '', location: '', note: '' }
}

function coerceRow(entry) {
	if (entry === null || typeof entry !== 'object') {
		return newRow()
	}
	const out = newRow()
	const id = typeof entry.id === 'string' && entry.id !== '' ? entry.id.slice(0, 64) : null
	if (id !== null) {
		out.id = id
	}
	for (const col of COLS) {
		out[col] = typeof entry[col] === 'string' ? entry[col] : entry[col] === undefined ? '' : String(entry[col])
	}
	return out
}

function isRowEmpty(row) {
	return COLS.every((col) => row[col].trim() === '')
}

/**
 * Normalise the restored rows into the grid's invariant shape:
 *  - no completely empty rows except possibly the last one,
 *  - the last row is always empty (the place to keep typing).
 */
function normalize(list) {
	const kept = (Array.isArray(list) ? list : [])
		.map(coerceRow)
		.filter((row, i, arr) => !isRowEmpty(row) || i === arr.length - 1)
	if (kept.length === 0) {
		return [newRow()]
	}
	if (!isRowEmpty(kept[kept.length - 1])) {
		kept.push(newRow())
	}
	return kept
}

const rows = ref(normalize(props.initialRows))

/** The one open dropdown at a time: {row, col, matches, highlighted} */
const typeahead = ref(null)
// The focused cell, addressed by the row's stable id (row ids never
// change, row indices go stale as soon as a row above them is deleted):
// {rowId, col} — or null while no grid cell is focused.
const active = ref(null)

// The grid root — a stable DOM anchor for cell lookups: rows slide
// around under the user, but the root element never moves.
const gridEl = ref(null)

/**
 * The data-row index of the element an event fired on, or -1 when the
 * element is not part of the grid any more. The event handlers'
 * closure-captured indices are only valid for the render they were
 * created in, and a blur can delete a row before the next render, so
 * every handler re-derives the row from the DOM.
 */
function rowIndexFromEvent(event) {
	const rowEl = event.target?.closest?.('[data-row-id]')
	if (!rowEl) {
		return -1
	}
	return rows.value.findIndex((row) => row.id === rowEl.dataset.rowId)
}

function snapshot() {
	return rows.value.map((row) => ({ ...row }))
}

function emitChange() {
	emit('rows-changed', snapshot())
}

/** Replace the grid's contents (e.g. after an import removed rows). */
function load(newRows) {
	rows.value = normalize(newRows)
	typeahead.value = null
	active.value = null
}

// --- Typeahead -------------------------------------------------------------

/** Case-insensitive exact match of the row's product against Grocy's. */
function matchProduct(value) {
	const q = (value ?? '').trim().toLowerCase()
	if (q === '') {
		return null
	}
	for (const product of props.reference?.products ?? []) {
		if (product.name.toLowerCase() === q) {
			return product
		}
	}
	return null
}

/**
 * The unit candidate pool for a row: the units that can be converted into
 * the row's product's stock unit, when the row's product is a known
 * product — otherwise all of Grocy's units.
 */
function unitPool(rowIndex) {
	const reference = props.reference
	const fallback = reference?.units ?? []
	const product = matchProduct(rows.value[rowIndex]?.product)
	if (product && reference?.units_by_product?.[product.id]) {
		return reference.units_by_product[product.id]
	}
	return fallback
}

function candidatePool(rowIndex, col) {
	const reference = props.reference
	if (col === 'product') {
		return (reference?.products ?? []).map((p) => p.name)
	}
	if (col === 'unit') {
		return unitPool(rowIndex)
	}
	if (col === 'location') {
		return reference?.locations ?? []
	}
	return []
}

/** Score one already-lowercased candidate: 0 exact, 1 prefix, 2 substring. */
function scoreMatch(lower, query) {
	if (lower === query) {
		return 0
	}
	if (lower.startsWith(query)) {
		return 1
	}
	if (lower.includes(query)) {
		return 2
	}
	return Infinity
}

/**
 * Deterministic (locale-independent) byte-wise comparison of two
 * lowercased strings. This runs on every keystroke from the third
 * character on, and it is deliberately NOT
 * String.prototype.localeCompare: the first Intl call in a fresh page
 * initialises ICU on the main thread (the cost varies per platform and
 * device), which stalled the keystroke flush long enough to feel like a
 * hang — "no further characters appear until the dropdown does".
 */
function bytewise(a, b) {
	const len = Math.min(a.length, b.length)
	for (let i = 0; i < len; i++) {
		const d = a.charCodeAt(i) - b.charCodeAt(i)
		if (d !== 0) {
			return d
		}
	}
	return a.length - b.length
}

function matchesFor(rowIndex, col) {
	const value = (rows.value[rowIndex]?.[col] ?? '').trim()
	const query = value.toLowerCase()
	if (query.length < MIN_QUERY_LENGTH) {
		return []
	}
	// Each candidate is lowercased exactly once; the tie-break compares
	// the lowercased forms byte-wise (see bytewise).
	return candidatePool(rowIndex, col)
		.map((candidate) => {
			const lower = candidate.toLowerCase()
			return [candidate, lower, scoreMatch(lower, query)]
		})
		.filter(([, , score]) => score !== Infinity)
		.sort((a, b) =>
			a[2] - b[2]
			|| a[1].length - b[1].length
			|| bytewise(a[1], b[1]))
		.slice(0, MAX_SUGGESTIONS)
		.map(([candidate]) => candidate)
}

function openTypeahead(rowIndex, col) {
	if (!TYPEAHEAD_COLS.has(col) || !props.reference) {
		typeahead.value = null
		return
	}
	const matches = matchesFor(rowIndex, col)
	typeahead.value = matches.length > 0
		? { row: rowIndex, col, matches, highlighted: 0 }
		: null
}

function closeTypeahead() {
	typeahead.value = null
}

function isActiveTypeahead(rowIndex, col) {
	return typeahead.value && typeahead.value.row === rowIndex && typeahead.value.col === col
}

// --- Row maintenance -------------------------------------------------------

/**
 * Keep the grid in its invariant shape after one row changed: the last
 * row gained data → add a fresh empty row below it. (Deleting empty rows
 * is onCellBlur's job — the row the user is focused in is never deleted
 * out from under the cursor; that is the focus-loss bug fixed in 1.1.3.)
 */
function maintain(rowIndex) {
	const row = rows.value[rowIndex]
	if (rowIndex === rows.value.length - 1 && !isRowEmpty(row)) {
		rows.value.push(newRow())
	}
}

/**
 * When the product of the very last (now-nonempty) row is entered and it
 * matches a product, fill the unit with the product's default purchase
 * unit and the location with its default storage area — but only fields
 * that were empty before (the fill-down rule owns the other rows, and an
 * already-typed value is never overwritten).
 */
function autoFillProductDefaults(rowIndex, before) {
	const product = matchProduct(rows.value[rowIndex].product)
	if (!product) {
		return
	}
	// "The very last (now-nonempty) row": no non-empty row below.
	for (let i = rowIndex + 1; i < rows.value.length; i++) {
		if (!isRowEmpty(rows.value[i])) {
			return
		}
	}
	const row = rows.value[rowIndex]
	if (before.unit === '' && product.default_unit) {
		row.unit = product.default_unit
	}
	if (before.location === '' && product.default_location) {
		row.location = product.default_location
	}
}

/**
 * Set one cell's value (from user input or from committing a typeahead
 * suggestion) and apply the row maintenance and the product auto-fill.
 */
function setCellValue(rowIndex, col, value) {
	const row = rows.value[rowIndex]
	const before = { unit: row.unit, location: row.location }
	row[col] = value
	maintain(rowIndex)
	if (col === 'product') {
		autoFillProductDefaults(rowIndex, before)
	}
	emitChange()
}

function onCellInput(event, col) {
	const rowIndex = rowIndexFromEvent(event)
	if (rowIndex === -1) {
		return
	}
	setCellValue(rowIndex, col, event.target.value)
	// Recompute this cell's dropdown from the new value so suggestions
	// track what the user is typing.
	if (TYPEAHEAD_COLS.has(col)) {
		openTypeahead(rowIndex, col)
	}
}

// --- Focus / keyboard navigation -------------------------------------------

/**
 * Focus one cell by looking it up in the DOM (the row's stable id plus
 * the column's position among the row's cells) — not through a ref
 * registry whose slots shift whenever a row is deleted.
 */
function focusCell(rowIndex, col) {
	const rowId = rows.value[rowIndex]?.id
	if (rowId === undefined || !gridEl.value) {
		return
	}
	const rowEl = gridEl.value.querySelector(`[role="row"][data-row-id="${rowId}"]`)
	const cellEls = rowEl?.querySelectorAll('[role="gridcell"]')
	const el = cellEls?.[COLS.indexOf(col)]?.querySelector('input')
	if (!el) {
		return
	}
	el.focus()
	// Put the caret at the end: the user is continuing to type.
	const len = el.value.length
	if (typeof el.setSelectionRange === 'function') {
		el.setSelectionRange(len, len)
	}
}

function onCellFocus(event, col) {
	const rowIndex = rowIndexFromEvent(event)
	if (rowIndex === -1) {
		return
	}
	active.value = { rowId: rows.value[rowIndex].id, col }
	openTypeahead(rowIndex, col)
}

function onCellBlur(event, col) {
	const rowIndex = rowIndexFromEvent(event)
	if (rowIndex === -1) {
		return
	}
	const row = rows.value[rowIndex]
	// ESC or any other unfocusing dismisses the dropdown (no commit).
	if (isActiveTypeahead(rowIndex, col)) {
		closeTypeahead()
	}
	if (active.value && active.value.rowId === row.id) {
		active.value = null
	}
	// A row that is entirely empty is deleted once focus has left it —
	// the last row is kept as the place to keep typing, and a row the
	// user is still editing (still focused in) is kept until they move
	// on: deleting it out from under the cursor is what lost focus
	// (the bug fixed in 1.1.3).
	if (rowIndex < rows.value.length - 1 && isRowEmpty(row)) {
		rows.value.splice(rowIndex, 1)
		emitChange()
	}
}

/**
 * Walk to the next/previous field in row-major order. At the last field of
 * a row TAB goes to the first field of the next row (adding one when the
 * last row still holds data); at the first field Shift-TAB goes to the
 * last field of the previous row. At the grid's edges the browser's
 * default is allowed to take over, so the user can leave the grid.
 */
function moveFocus(rowIndex, col, dir) {
	const rowsLen = rows.value.length
	let r = rowIndex
	let c = COLS.indexOf(col)
	if (dir > 0) {
		if (c < COLS.length - 1) {
			c++
		} else if (r < rowsLen - 1) {
			r++
			c = 0
		} else if (!isRowEmpty(rows.value[r])) {
			rows.value.push(newRow())
			emitChange()
			r++
			c = 0
			// The fresh row is not in the DOM yet (Vue re-renders on
			// the next tick) — focus it once it is.
			nextTick(() => focusCell(r, COLS[c]))
			return
		} else {
			return // last field of the (empty) last row — leave the grid
		}
	} else {
		if (c > 0) {
			c--
		} else if (r > 0) {
			r--
			c = COLS.length - 1
		} else {
			return // first field of the first row — leave the grid
		}
	}
	focusCell(r, COLS[c])
}

function commitMatch(rowIndex, col, value) {
	setCellValue(rowIndex, col, value)
	closeTypeahead()
}

function onCellKeydown(event, col) {
	const rowIndex = rowIndexFromEvent(event)
	if (rowIndex === -1) {
		return
	}
	const taActive = isActiveTypeahead(rowIndex, col)
	if (event.key === 'Tab') {
		// Tabbing out of the field commits the most likely choice.
		if (taActive) {
			commitMatch(rowIndex, col, typeahead.value.matches[0])
		}
		event.preventDefault()
		moveFocus(rowIndex, col, event.shiftKey ? -1 : 1)
		return
	}
	if (event.key === 'Enter') {
		if (taActive) {
			event.preventDefault()
			commitMatch(rowIndex, col, typeahead.value.matches[typeahead.value.highlighted])
		}
		return
	}
	if (event.key === 'Escape') {
		if (taActive) {
			event.preventDefault()
			closeTypeahead()
		}
		return
	}
	if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
		if (taActive) {
			// The dropdown is open: the arrows move the highlighted
			// candidate, not the grid.
			event.preventDefault()
			const dir = event.key === 'ArrowDown' ? 1 : -1
			typeahead.value.highlighted = Math.max(
				0,
				Math.min(typeahead.value.matches.length - 1, typeahead.value.highlighted + dir),
			)
			return
		}
		// No dropdown: arrows move between rows, same column.
		event.preventDefault()
		const dir = event.key === 'ArrowDown' ? 1 : -1
		const target = Math.max(0, Math.min(rows.value.length - 1, rowIndex + dir))
		if (target !== rowIndex) {
			focusCell(target, col)
		}
		return
	}
}

function onSuggestionClick(event, col, match) {
	// mousedown is prevented so the input keeps its focus (a blur would
	// dismiss the dropdown before the click lands).
	event.preventDefault()
	const rowIndex = rowIndexFromEvent(event)
	if (rowIndex === -1) {
		return
	}
	commitMatch(rowIndex, col, match)
}

defineExpose({ load })
</script>

<template>
	<div ref="gridEl" class="grocycompanion__grid" role="grid" aria-label="Import queue">
		<div class="grocycompanion__grid-row grocycompanion__grid-head" role="row">
			<span v-for="col in COLS"
				:key="col"
				class="grocycompanion__grid-cell"
				role="columnheader">
				{{ COL_LABELS[col] }}
			</span>
		</div>
		<div v-for="(row, r) in rows"
			:key="row.id"
			:data-row-id="row.id"
			class="grocycompanion__grid-row"
			role="row">
			<div v-for="(col, c) in COLS"
				:key="col"
				class="grocycompanion__grid-cell"
				role="gridcell">
				<input type="text"
					:inputmode="col === 'quantity' ? 'decimal' : 'text'"
					:value="row[col]"
					:placeholder="col === 'product' ? 'Product name' : col === 'quantity' ? 'e.g. 460' : col === 'unit' ? 'e.g. gramos' : col === 'location' ? 'e.g. frigo' : ''"
					:aria-autocomplete="col === 'note' ? 'none' : 'list'"
					class="grocycompanion__grid-input"
					:class="{ 'grocycompanion__grid-input--suggesting': typeahead && typeahead.row === r && typeahead.col === col }"
					@input="(e) => onCellInput(e, col)"
					@focus="(e) => onCellFocus(e, col)"
					@blur="(e) => onCellBlur(e, col)"
					@keydown="(e) => onCellKeydown(e, col)">
				<div v-if="typeahead && typeahead.row === r && typeahead.col === col"
					class="grocycompanion__typeahead"
					role="listbox">
					<div v-for="(match, i) in typeahead.matches"
						:key="i"
						class="grocycompanion__typeahead-item"
						:class="{ 'grocycompanion__typeahead-item--active': i === typeahead.highlighted }"
						role="option"
						:aria-selected="i === typeahead.highlighted"
						@mousedown="onSuggestionClick($event, col, match)">
						{{ match }}
					</div>
				</div>
			</div>
		</div>
	</div>
</template>
