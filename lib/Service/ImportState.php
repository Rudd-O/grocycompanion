<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

use OCP\Config\IUserConfig;

/**
 * Tracks whether the logged-in user has a bulk import in flight, so the
 * preview page can detect that the table is being modified behind its back
 * (by this page, another tab, or another window) — and while the import
 * runs, the per-row progress that the importing page shows as a progress
 * bar with a check mark per row.
 *
 * Why: an import is one long request — every Grocy POST first, all row
 * deletions last. A preview taken mid-import sees rows that are about to
 * be deleted and would keep showing them as a "would be imported" plan
 * until the user re-previews manually. The front end instead waits for
 * the flag to clear (which only happens after the POSTs *and* the deletes
 * are all done) and then re-reads the table.
 *
 * Per-user keys (app id "grocycompanion"):
 *   import_in_progress — millisecond timestamp of the newest start,
 *                        removed when that import finishes ("")
 *   last_import_at     — millisecond timestamp of the last finished import
 *   import_progress    — JSON progress document of the running import
 *                        (see markProgressStarted)
 *
 * Concurrency: two overlapping imports both set the flag. Each one clears
 * the flag on finish only if it still carries *its own* start timestamp —
 * the first finisher therefore never wipes the flag that a still-running
 * second import set. A start marker older than STALE_AFTER_MS is an orphan
 * (the request died mid-import); it is ignored and removed so previews
 * are never stuck waiting on it. A progress document that is still
 * "running" after the same window is an orphan the same way.
 */
class ImportState {
    private const APP = 'grocycompanion';
    private const IN_PROGRESS_KEY = 'import_in_progress';
    private const LAST_AT_KEY = 'last_import_at';
    private const PROGRESS_KEY = 'import_progress';

    /** Markers older than this are orphans: the request never finished. */
    private const STALE_AFTER_MS = 300_000; // 5 minutes

    public function __construct(private readonly IUserConfig $config) {
    }

    /**
     * Mark the start of an import; returns the start timestamp (ms) that
     * the caller must pass back to markImportFinished().
     */
    public function markImportStarted(string $userId): int {
        if ($userId === '') {
            return 0; // nobody is logged in: nothing is marked.
        }
        $start = $this->now();
        $this->config->setValueString($userId, self::APP, self::IN_PROGRESS_KEY, (string) $start);
        return $start;
    }

    /**
     * Mark that the import started at $startMs has finished (all Grocy
     * POSTs and row deletions are done). The flag is cleared only if it
     * still carries our own start timestamp: a newer import may have
     * started in the meantime and must keep its flag.
     */
    public function markImportFinished(string $userId, int $startMs): void {
        if ($userId === '') {
            return; // nobody is logged in: nothing is marked.
        }
        $current = $this->config->getValueString($userId, self::APP, self::IN_PROGRESS_KEY);
        if ($current === '' || (int) $current === $startMs) {
            $this->config->deleteUserConfig($userId, self::APP, self::IN_PROGRESS_KEY);
        }
        $this->config->setValueString($userId, self::APP, self::LAST_AT_KEY, (string) $this->now());
    }

    /**
     * @return array{import_in_progress: bool, last_import_at: int|null}
     */
    public function snapshot(string $userId): array {
        if ($userId === '') {
            return ['import_in_progress' => false, 'last_import_at' => null];
        }
        $inProgress = false;
        $startRaw = $this->config->getValueString($userId, self::APP, self::IN_PROGRESS_KEY);
        if ($startRaw !== '') {
            if ($this->now() - (int) $startRaw < self::STALE_AFTER_MS) {
                $inProgress = true;
            } else {
                // Orphan marker — remove it so no future preview waits on it.
                $this->config->deleteUserConfig($userId, self::APP, self::IN_PROGRESS_KEY);
            }
        }

        $lastRaw = $this->config->getValueString($userId, self::APP, self::LAST_AT_KEY);

        return [
            'import_in_progress' => $inProgress,
            'last_import_at' => $lastRaw === '' ? null : (int) $lastRaw,
        ];
    }

    /**
     * Publish the progress document for a new import: every row starts
     * "pending". Replaces any document left by a previous (concurrent)
     * import — the newest import is what the page is waiting for.
     *
     * @param list<array<string, mixed>> $items the plan's item details
     */
    public function markProgressStarted(string $userId, array $items): void {
        $doc = [
            'started' => $this->now(),
            'total' => count($items),
            'status' => 'running',
            'finished' => null,
            'message' => null,
            'items' => array_map(
                static fn (array $item): array => [
                    'row_id' => (string)$item['row_id'],
                    'product_id' => $item['product_id'] ?? null,
                    'product_name' => (string)($item['product_name'] ?? '?'),
                    'plan_line' => (string)($item['plan_line'] ?? ''),
                    'body_json' => (string)($item['body_json'] ?? ''),
                    'state' => 'pending',
                    'message' => null,
                ],
                array_values($items),
            ),
        ];
        $this->writeProgress($userId, $doc);
    }

    /**
     * Update the state of one row of the running progress document
     * (a no-op if the document is gone, e.g. the request already
     * finished).
     */
    public function markProgressItem(string $userId, string $rowId, string $state, ?string $message = null): void {
        $doc = $this->readProgress($userId);
        if ($doc === null) {
            return;
        }
        foreach ($doc['items'] as &$item) {
            if ((string)$item['row_id'] === $rowId) {
                $item['state'] = $state;
                $item['message'] = $message;
                break;
            }
        }
        unset($item);
        $this->writeProgress($userId, $doc);
    }

    /**
     * Mark the progress document as finished (final status + message).
     * A no-op if the import never got past planning (no document).
     *
     * @param string $status ok | import_failed | delete_failed | setup_error
     */
    public function markProgressFinished(string $userId, string $status, string $message): void {
        $doc = $this->readProgress($userId);
        if ($doc === null) {
            return;
        }
        $doc['status'] = $status;
        $doc['finished'] = $this->now();
        $doc['message'] = $message;
        $this->writeProgress($userId, $doc);
    }

    /**
     * Read the progress document, or null when there is none. A document
     * still "running" whose import started more than 5 minutes ago is an
     * orphan (the request died mid-import) and is removed so pages are
     * never stuck on it.
     *
     * @return array<string, mixed>|null
     */
    public function progressSnapshot(string $userId): ?array {
        $doc = $this->readProgress($userId);
        if ($doc === null) {
            return null;
        }
        if (($doc['status'] ?? '') === 'running') {
            $started = (int)($doc['started'] ?? 0);
            if ($started > 0 && $this->now() - $started > self::STALE_AFTER_MS) {
                $this->config->deleteUserConfig($userId, self::APP, self::PROGRESS_KEY);
                return null;
            }
        }
        return $doc;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readProgress(string $userId): ?array {
        if ($userId === '') {
            return null; // IUserConfig rejects an empty user id; nobody is logged in.
        }
        $raw = $this->config->getValueString($userId, self::APP, self::PROGRESS_KEY);
        if ($raw === '') {
            return null;
        }
        $doc = json_decode($raw, true);
        if (!is_array($doc) || !isset($doc['items']) || !is_array($doc['items'])) {
            // Corrupt document — drop it rather than render it.
            $this->config->deleteUserConfig($userId, self::APP, self::PROGRESS_KEY);
            return null;
        }
        return $doc;
    }

    /**
     * @param array<string, mixed> $doc
     */
    private function writeProgress(string $userId, array $doc): void {
        if ($userId === '') {
            return; // nobody is logged in: the write is ignored.
        }
        $this->config->setValueString(
            $userId,
            self::APP,
            self::PROGRESS_KEY,
            (string)json_encode($doc, JSON_UNESCAPED_SLASHES),
        );
    }

    /** Injectable clock for testing. */
    protected function now(): int {
        return (int) (microtime(true) * 1000);
    }
}
