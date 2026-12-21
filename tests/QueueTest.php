<?php

declare(strict_types=1);

/**
 * Tests for QueueService — the per-user JSON blob that stores the grid's
 * import queue (replaces the Nextcloud Tables table): save/read round
 * trips, the pipeline mapping, deletion by stable id, tolerance of a
 * corrupt blob, and the payload validation limits.
 *
 * Reuses the FakeIUserConfig and queue_fixture() from tests/fixtures.php
 * (loaded before this file by the runners).
 */

use OCA\GrocyCompanion\Exception\SetupException;
use OCA\GrocyCompanion\Service\QueueService;
use OCA\GrocyCompanion\Service\RowPipeline;

function test_queue(): void {
    echo "QueueService\n";

    $fake = new FakeIUserConfig();
    $svc = new QueueService($fake);

    // empty store -> empty queue
    t_eq([], $svc->plainRows('alice'), 'no stored blob: empty queue');
    t_eq([], $svc->rows('alice'), 'no stored blob: empty pipeline rows');

    // save + read back (plain and pipeline shape)
    $svc->save('alice', queue_fixture());
    t_eq(queue_fixture(), $svc->plainRows('alice'), 'save/round trip keeps the rows');

    $pipe = $svc->rows('alice');
    t_eq(2, count($pipe), 'pipeline rows: count');
    t_eq('uuid-1', $pipe[0]['id'], 'pipeline rows: id kept');
    t_eq('Mantequilla', $pipe[0]['cells'][RowPipeline::COL_PRODUCT], 'pipeline rows: product cell');
    t_eq('460', $pipe[0]['cells'][RowPipeline::COL_QUANTITY], 'pipeline rows: quantity cell');
    t_eq('compra 1', $pipe[0]['cells'][RowPipeline::COL_NOTE], 'pipeline rows: note cell');
    t_eq('', $pipe[1]['cells'][RowPipeline::COL_UNIT], 'pipeline rows: empty field stays empty string');

    // stored under user + app
    t_assert(isset($fake->store['alice']['grocycompanion']['queue']), 'blob stored as alice/grocycompanion/queue');
    t_eq([], $svc->plainRows('bob'), 'other user: empty queue');

    // values are coerced to strings (form-encoded payloads, sloppy clients)
    $svc->save('alice', [['id' => 'x1', 'product' => 'Harina', 'quantity' => 2, 'unit' => null, 'location' => 'bodega', 'note' => '']]);
    t_eq('2', $svc->plainRows('alice')[0]['quantity'], 'int quantity coerced to string');
    t_eq('', $svc->plainRows('alice')[0]['unit'], 'null unit coerced to empty string');

    // delete rows by stable id (unknown ids are ignored)
    $svc->save('alice', queue_fixture());
    $svc->delete('alice', ['uuid-2', 'nope']);
    t_eq(1, count($svc->plainRows('alice')), 'delete: one row removed');
    t_eq('uuid-1', $svc->plainRows('alice')[0]['id'], 'delete: the other row kept');
    $svc->delete('alice', ['nope']); // no-op
    t_eq(1, count($svc->plainRows('alice')), 'delete: unknown id is a no-op');
    $svc->delete('alice', ['uuid-1']);
    t_eq([], $svc->plainRows('alice'), 'delete: queue can become empty');

    // a corrupt blob is tolerated (the page must not break)
    $fake->store['alice']['grocycompanion']['queue'] = '{not json';
    t_eq([], $svc->plainRows('alice'), 'corrupt blob: empty queue, no exception');
    $fake->store['alice']['grocycompanion']['queue'] = json_encode(['oops' => true]);
    t_eq([], $svc->plainRows('alice'), 'non-list blob: empty queue');
    $fake->store['alice']['grocycompanion']['queue'] = json_encode([['id' => 'a', 'product' => 42], 'junk']);
    t_eq('42', $svc->plainRows('alice')[0]['product'], 'non-string cell coerced on read');

    // --- save() payload validation ---
    $mkRow = static fn (string $id, string $product = 'Mantequilla'): array => [
        'id' => $id, 'product' => $product, 'quantity' => '1', 'unit' => 'g', 'location' => 'frigo', 'note' => '',
    ];

    $many = [];
    for ($i = 0; $i < 501; $i++) {
        $many[] = $mkRow('r' . $i);
    }
    t_throws(fn () => $svc->save('alice', $many), SetupException::class, 'Queue too large', '501 rows rejected');

    $max = [];
    for ($i = 0; $i < 500; $i++) {
        $max[] = $mkRow('r' . $i);
    }
    $svc->save('alice', $max);
    t_eq(500, count($svc->plainRows('alice')), '500 rows accepted (boundary)');

    t_throws(fn () => $svc->save('alice', ['not an array']), SetupException::class, 'not an object', 'non-array row rejected');
    t_throws(fn () => $svc->save('alice', [['id' => '', 'product' => 'x']]), SetupException::class, 'no valid id', 'empty row id rejected');
    t_throws(fn () => $svc->save('alice', [['id' => str_repeat('a', 65)]]), SetupException::class, 'no valid id', 'overlong row id rejected');
    t_throws(fn () => $svc->save('alice', [['id' => 'x', 'product' => ['nested' => 'array']]]), SetupException::class, 'not a plain value', 'array field rejected');
    t_throws(fn () => $svc->save('alice', [['id' => 'x', 'product' => str_repeat('m', 501)]]), SetupException::class, 'too long', 'overlong cell rejected');
}
