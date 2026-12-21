<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

use OCA\GrocyCompanion\Exception\SetupException;
use OCP\Config\IUserConfig;

/**
 * The user's import queue, stored as a per-user JSON blob (an IUserConfig
 * user value of the app). It replaces the Nextcloud Tables table the importer
 * used to read from: the user types rows into the app's own grid and they
 * are kept here, so a queue can be built up over several page loads and
 * imported later.
 *
 * The blob is a JSON array of rows, each with a stable id (so rows can be
 * deleted after an import even if other rows were added or removed in the
 * meantime) and the five queue columns as strings:
 *
 *   [
 *     {"id": "…", "product": "…", "quantity": "…", "unit": "…",
 *      "location": "…", "note": "…"},
 *     …
 *   ]
 *
 * Rows may be completely empty (the grid keeps one empty row at the end as
 * the place to keep typing); the pipeline skips them, as before.
 */
final class QueueService {
    private const APP = 'grocycompanion';
    private const KEY = 'queue';

    /** The queue is a modest, human-typed list — reject anything larger. */
    private const MAX_ROWS = 500;
    private const MAX_CELL_LENGTH = 500;

    /** @var list<string> the row fields, in queue order */
    private const FIELDS = ['product', 'quantity', 'unit', 'location', 'note'];

    public function __construct(private readonly IUserConfig $config) {
    }

    /**
     * The stored queue as plain rows: a list of
     * {"id": string, "product": string, … "note": string}.
     * An empty (or corrupt) store yields an empty list.
     *
     * @return list<array<string, string>>
     */
    public function plainRows(string $userId): array {
        return $this->decode($userId);
    }

    /**
     * The stored queue in the pipeline's shape (cells keyed by the queue
     * column names), ready for RowPipeline::fillDown().
     *
     * @return list<array{id: string, cells: array<string, mixed>}>
     */
    public function rows(string $userId): array {
        $rows = [];
        foreach ($this->decode($userId) as $row) {
            $rows[] = [
                'id' => (string)($row['id'] ?? ''),
                'cells' => [
                    RowPipeline::COL_PRODUCT => $row['product'] ?? '',
                    RowPipeline::COL_QUANTITY => $row['quantity'] ?? '',
                    RowPipeline::COL_UNIT => $row['unit'] ?? '',
                    RowPipeline::COL_LOCATION => $row['location'] ?? '',
                    RowPipeline::COL_NOTE => $row['note'] ?? '',
                ],
            ];
        }
        return $rows;
    }

    /**
     * Replace the user's queue with the given rows (the grid's current
     * contents). Each row is {"id": …, "product": …, … "note": …} with
     * string values; missing fields become empty strings.
     *
     * @param list<array<string, mixed>> $rows
     * @throws SetupException when the payload does not look like queue rows
     */
    public function save(string $userId, array $rows): void {
        if ($userId === '') {
            return; // nobody is logged in: the write is ignored.
        }
        $rows = array_values($rows);
        if (count($rows) > self::MAX_ROWS) {
            throw new SetupException(
                sprintf('Queue too large: %d rows (maximum %d).', count($rows), self::MAX_ROWS)
            );
        }
        $normalized = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                throw new SetupException(sprintf('Queue row %d is not an object.', $i + 1));
            }
            $id = (string)($row['id'] ?? '');
            if ($id === '' || mb_strlen($id) > 64) {
                throw new SetupException(sprintf('Queue row %d has no valid id.', $i + 1));
            }
            $normalized[] = ['id' => $id] + $this->cleanFields($row);
        }
        $this->config->setValueString(
            $userId,
            self::APP,
            self::KEY,
            (string)json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Delete rows from the user's queue by their stable ids (queue mode
     * after a fully successful import). Ids not present are ignored.
     *
     * @param list<string> $ids
     */
    public function delete(string $userId, array $ids): void {
        $ids = array_map('strval', $ids);
        $rows = $this->decode($userId);
        $kept = array_values(array_filter(
            $rows,
            static fn (array $row): bool => !in_array((string)($row['id'] ?? ''), $ids, true),
        ));
        if (count($kept) === count($rows)) {
            return; // nothing to do
        }
        $this->config->setValueString(
            $userId,
            self::APP,
            self::KEY,
            (string)json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Coerce the five row fields to trimmed-length-capped strings.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     * @throws SetupException when a cell is not a scalar or too long
     */
    private function cleanFields(array $row): array {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? '';
            if (!is_string($value) && !is_int($value) && !is_float($value) && $value !== null) {
                throw new SetupException(sprintf('Queue field "%s" is not a plain value.', $field));
            }
            $value = $value === null ? '' : (string)$value;
            if (mb_strlen($value) > self::MAX_CELL_LENGTH) {
                throw new SetupException(
                    sprintf('Queue field "%s" is too long (maximum %d characters).', $field, self::MAX_CELL_LENGTH)
                );
            }
            $out[$field] = $value;
        }
        return $out;
    }

    /**
     * Decode the stored blob, tolerating a corrupt one (returns an empty
     * queue instead of failing the page).
     *
     * @return list<array<string, string>>
     */
    private function decode(string $userId): array {
        if ($userId === '') {
            return []; // IUserConfig rejects an empty user id; nobody is logged in.
        }
        $raw = $this->config->getValueString($userId, self::APP, self::KEY);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }
        $rows = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = ['id' => (string)($row['id'] ?? '')] + $this->coerceFields($row);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function coerceFields(array $row): array {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? '';
            $out[$field] = is_scalar($value) ? (string)$value : '';
        }
        return $out;
    }
}
