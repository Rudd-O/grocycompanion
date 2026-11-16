# CHANGES

Concise change log. Newest first; a few literal lines per entry.
Updated on every release (see `AGENTS.md` → Releasing).

## 1.1.3 (app) — 2026-11-18

Fixed two queue-grid (RowGrid) defects:

- Backspace no longer drops focus when it deletes a row: the active
  cell is tracked by the row's stable id and refocused by DOM lookup
  (`data-row-id`); an empty row that is not the last is deleted on
  blur, and the focused row is never deleted.
- Typeahead no longer stalls from the third character: dropped
  `localeCompare` from the match hot path in favour of a bytewise
  tie-break over already-lowercased candidates.

Added four Playwright regression tests (backspace keeps focus ×3;
third character per keystroke). E2E is now 15 tests.

## 1.1.2 (app) — 2026-11-17

Built out the full test suite per `NCTESTS.md`, six layers, all wired
into CI:

- L0 lint (php -l, the front-end build, the package layout);
- L1 PHPUnit unit suite, dual-running the same 242 assertions as the
  standalone `make test` runner;
- L2 in-process integration (boot, routes, initial state, settings
  round-trip and per-user isolation, queue contract, reference/preview);
- L3 functional over real HTTP against a real Grocy (auth contracts,
  config, queue, preview + import verified on the Grocy side);
- L4 Playwright E2E (settings, queue grid, preview + import with
  Grocy-side verification, failure path);
- L5 CI workflows (NC 30–35 matrix, a `nextcloud` service, a `grocy`
  service seeded by `ci/seed-grocy.sh`).

The E2E layer found and drove the fix of the RowGrid column
index/name bug.

## Earlier (app)

- Replaced the Nextcloud Tables input with the app's own per-user
  import queue: a grid of text boxes with typeahead for products,
  units and locations, product-default auto-fill, arrow-key
  navigation, and server-side autosave/restore. The Nextcloud Tables
  app is no longer used anywhere.
- Removed all `\OCA\` API usage from the app; everything outside the
  app's own `OCA\GrocyImporter` namespace now uses `\OCP\` only
  (verified by grep).
