<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

/**
 * Per-row progress reporting for a live import run.
 *
 * While the import request executes, it publishes row-by-row progress so
 * the page that started the import can show a progress bar with a check
 * mark for each row as the requests are sent one by one (exactly what
 * "preview requests" mode prints — row by row, with the outcome).
 *
 * The execution loop itself is unchanged: one plan, POSTs strictly one
 * after another, stop at the first failure, deletions only after every
 * POST succeeded. This only makes that existing behaviour visible.
 *
 * Row states, in order of occurrence:
 *   pending → importing → imported → deleting → deleted
 * and, on failure:
 *   importing → import_failed
 *   deleting  → delete_failed
 */
interface ImportProgress {
    /**
     * Called once, just before the first POST is sent.
     *
     * @param list<array<string, mixed>> $items the plan's item details
     *                                          (row_id, product_id, product_name,
     *                                          plan_line, body_json, …)
     */
    public function started(array $items): void;

    /**
     * Called on every state change of a row.
     *
     * @param string $rowId queue row id
     * @param string $state one of: importing, imported, deleting, deleted,
     *                      import_failed, delete_failed
     * @param string|null $message failure reason (failed states only)
     */
    public function item(string $rowId, string $state, ?string $message = null): void;
}
