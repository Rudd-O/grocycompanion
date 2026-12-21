<?php

declare(strict_types=1);

/**
 * Tests for ConfigService against the real IUserConfig contract.
 *
 * The user-value methods take $userId FIRST (NC 32+:
 * setValueString($userId, $app, $key, $value)). A call in the other
 * order stores under the wrong user/app silently — the assertions below
 * pin the argument order, not just the round trip.
 *
 * FakeIUserConfig and the OCP\Config\IUserConfig stub (standalone mode)
 * live in tests/fixtures.php / tests/IUserConfigStub.php, shared with
 * the other suites.
 */

namespace OCA\GrocyCompanion\Service {
    require_once __DIR__ . '/../lib/Service/ConfigService.php';
    require_once __DIR__ . '/../lib/Service/ImportState.php';
}

namespace {
    use OCA\GrocyCompanion\Service\ConfigService;

    function test_config(): void {
        echo "ConfigService\n";

        $fake = new FakeIUserConfig();
        $svc = new ConfigService($fake);

        // save() must store under the user id and the app id
        $saved = $svc->save('alice', [
            'grocy_base_url' => 'https://grocy.example.org/',
            'grocy_api_key' => 'key-1',
        ]);

        t_eq('https://grocy.example.org/', $saved['grocy_base_url'], 'save: base url stored');
        t_eq('key-1', $saved['grocy_api_key'], 'save: api key stored');
        t_assert(array_keys($saved) === ['grocy_base_url', 'grocy_api_key'],
            'save: the config has exactly the two Grocy keys');

        // every user-value call must target user "alice" / app "grocycompanion"
        $bad = array_filter($fake->calls, fn($c) => $c[1] !== 'alice' || $c[2] !== 'grocycompanion');
        t_eq(0, count($bad), 'argument order: userId/appId land in the right slots');

        // forUser() reads back what save() wrote
        $cfg = $svc->forUser('alice');
        t_eq('https://grocy.example.org/', $cfg['grocy_base_url'], 'forUser: base url');
        t_eq('key-1', $cfg['grocy_api_key'], 'forUser: api key');

        // another user sees nothing
        $other = $svc->forUser('bob');
        t_eq('', $other['grocy_base_url'], 'other user: empty base url');
        t_eq('', $other['grocy_api_key'], 'other user: no api key');

        // empty api key keeps the previously stored one (the raw key is
        // never sent back to the client, so the form can only replace it)
        $svc->save('alice', [
            'grocy_base_url' => 'https://grocy.example.org/',
            'grocy_api_key' => '',
        ]);
        $cfg = $svc->forUser('alice');
        t_eq('key-1', $cfg['grocy_api_key'], 'empty api key: previous key kept');

        // the base url is trimmed (and a missing key is tolerated)
        $svc->save('alice', [
            'grocy_base_url' => '  https://grocy.example.org/  ',
            'grocy_api_key' => 'key-2',
        ]);
        $cfg = $svc->forUser('alice');
        t_eq('https://grocy.example.org/', $cfg['grocy_base_url'], 'base url trimmed on save');
        t_eq('key-2', $cfg['grocy_api_key'], 'api key replaced');

        // legacy keys from the Tables-based version are cleaned up on save
        $fake->store['alice']['grocycompanion']['table_id'] = '7';
        $fake->store['alice']['grocycompanion']['auto_import'] = '1';
        $svc->save('alice', [
            'grocy_base_url' => 'https://grocy.example.org/',
            'grocy_api_key' => 'key-2',
        ]);
        t_assert(!isset($fake->store['alice']['grocycompanion']['table_id']),
            'legacy table_id removed on save');
        t_assert(!isset($fake->store['alice']['grocycompanion']['auto_import']),
            'legacy auto_import removed on save');
    }

    function test_import_state(): void {
        echo "ImportState\n";

        // A subclass with a controllable clock so the stale-marker window
        // can be exercised without sleeping.
        $state = new class(new FakeIUserConfig()) extends \OCA\GrocyCompanion\Service\ImportState {
            public int $nowMs = 1_000_000;
            protected function now(): int {
                return $this->nowMs;
            }
        };
        $state->nowMs = 1_000_000;

        // No import in flight yet.
        $snap = $state->snapshot('alice');
        t_eq(false, $snap['import_in_progress'], 'initial: not in progress');
        t_assert($snap['last_import_at'] === null, 'initial: no last import');

        // Starting an import marks it in progress (returns its start ts).
        $startA = $state->markImportStarted('alice');
        t_eq(1_000_000, $startA, 'started: returns the start timestamp');
        $snap = $state->snapshot('alice');
        t_eq(true, $snap['import_in_progress'], 'started: in progress');

        // Finishing (with its own start ts) clears the flag and records
        // the timestamp.
        $state->nowMs = 2_000_000;
        $state->markImportFinished('alice', $startA);
        $snap = $state->snapshot('alice');
        t_eq(false, $snap['import_in_progress'], 'finished: no longer in progress');
        t_eq(2_000_000, $snap['last_import_at'], 'finished: last_import_at recorded');

        // Another user is unaffected.
        $snap = $state->snapshot('bob');
        t_eq(false, $snap['import_in_progress'], 'other user: not in progress');
        t_assert($snap['last_import_at'] === null, 'other user: no last import');

        // Concurrent imports: the first finisher must NOT wipe the flag
        // that the still-running second import set (clock advances stay
        // inside the 5-minute stale window).
        $start1 = $state->markImportStarted('alice'); // now = 2_000_000
        $state->nowMs = 2_000_500;
        $start2 = $state->markImportStarted('alice'); // overwrites the marker
        $state->nowMs = 2_001_000;
        $state->markImportFinished('alice', $start1); // import #1 done
        $snap = $state->snapshot('alice');
        t_eq(true, $snap['import_in_progress'], 'concurrent: second import still in progress');
        $state->nowMs = 2_002_000;
        $state->markImportFinished('alice', $start2); // import #2 done
        $snap = $state->snapshot('alice');
        t_eq(false, $snap['import_in_progress'], 'concurrent: cleared once the last one finished');
        t_eq(2_002_000, $snap['last_import_at'], 'concurrent: last_import_at from the last finish');

        // A start marker older than the 5-minute window is treated as an
        // orphan (request died mid-import) and removed, so previews are
        // never stuck waiting on it.
        $state->nowMs = 10_000_000;
        $state->markImportStarted('alice');
        $state->nowMs = 10_000_000 + 300_001; // just past the 300 000 ms bound
        $snap = $state->snapshot('alice');
        t_eq(false, $snap['import_in_progress'], 'stale marker: not in progress');

        // --- per-row progress document ---
        $state->nowMs = 20_000_000;

        t_assert($state->progressSnapshot('alice') === null, 'progress: none before an import');
        t_assert($state->progressSnapshot('bob') === null, 'progress: isolated per user');

        // Starting an import publishes the document: every row pending.
        // (row ids are the queue's client-generated string ids)
        $state->markProgressStarted('alice', [
            ['row_id' => 'uuid-7', 'product_id' => 1, 'product_name' => 'Apple', 'plan_line' => 'row 1: Apple …', 'body_json' => '{"amount": 2940.0}'],
            ['row_id' => 'uuid-8', 'product_id' => 4, 'product_name' => 'Milk', 'plan_line' => 'row 2: Milk …', 'body_json' => '{"amount": 1500.0}'],
        ]);
        $doc = $state->progressSnapshot('alice');
        t_eq('running', $doc['status'], 'progress: status running');
        t_eq(2, $doc['total'], 'progress: total rows');
        t_eq('pending', $doc['items'][0]['state'], 'progress: rows start pending');
        t_eq('uuid-7', $doc['items'][0]['row_id'], 'progress: row id kept (string)');
        t_eq('{"amount": 2940.0}', $doc['items'][0]['body_json'], 'progress: body kept');
        t_eq('Apple', $doc['items'][0]['product_name'], 'progress: product name kept');

        // Per-row state updates land in the right row only.
        $state->markProgressItem('alice', 'uuid-7', 'imported');
        $doc = $state->progressSnapshot('alice');
        t_eq('imported', $doc['items'][0]['state'], 'progress: row 7 imported');
        t_eq('pending', $doc['items'][1]['state'], 'progress: row 8 still pending');
        $state->markProgressItem('alice', 'uuid-8', 'import_failed', 'HTTP 422 — invalid amount');
        $doc = $state->progressSnapshot('alice');
        t_eq('import_failed', $doc['items'][1]['state'], 'progress: row 8 flagged failed');
        t_eq('HTTP 422 — invalid amount', $doc['items'][1]['message'], 'progress: failure message kept');

        // Updates before the document exists are a safe no-op.
        $state->markProgressItem('bob', 'uuid-99', 'imported');
        $state->markProgressFinished('bob', 'ok', 'n/a');
        t_assert($state->progressSnapshot('bob') === null, 'progress: no document created by updates');

        // Finishing stamps the final status, message and timestamp.
        $state->nowMs = 20_001_000;
        $state->markProgressFinished('alice', 'import_failed', 'ERROR: Grocy rejected row 2');
        $doc = $state->progressSnapshot('alice');
        t_eq('import_failed', $doc['status'], 'progress: final status');
        t_eq(20_001_000, $doc['finished'], 'progress: finished timestamp set');
        t_eq('ERROR: Grocy rejected row 2', $doc['message'], 'progress: final message kept');

        // A still-"running" document older than the 5-minute window is an
        // orphan (the request died mid-import) and is removed.
        $state->nowMs = 30_000_000;
        $state->markProgressStarted('alice', [['row_id' => 'uuid-9', 'product_name' => 'Egg', 'plan_line' => '', 'body_json' => '']]);
        t_assert($state->progressSnapshot('alice') !== null, 'progress: fresh running document visible');
        $state->nowMs = 30_000_000 + 300_001;
        t_assert($state->progressSnapshot('alice') === null, 'progress: stale running document removed');
    }
}
