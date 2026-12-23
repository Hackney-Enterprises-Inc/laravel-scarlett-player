<?php

declare(strict_types=1);

use Hei\ScarlettPlayer\Data\BeaconPayload;
use Hei\ScarlettPlayer\Stores\EloquentBeaconStore;
use Illuminate\Support\Facades\DB;

const PLAYER_1283_KEY = 'wire-capture-key';

/** The full-session view of the 1.28.3 capture. */
const PLAYER_1283_VIEW = '1798049203693-py8z2id2f';

/** The `autoplay-blocked` scenario's view: a refused autoplay that never played. */
const PLAYER_1283_BLOCKED_VIEW = '1798049262831-eb99lkkr9';

/** The `stall-ceiling` scenario's view: played, then the stall ceiling ended it. */
const PLAYER_1283_STALLED_VIEW = '1798049265298-8qkdjkol5';

/*
 * The real 1.28.3 wire capture, replayed through the route. Against the 1.28.1 set no event
 * and no field name is new to the contract: three metrics vary only in integer versus decimal
 * representation, the recovered viewEnd carries the segment interval keys, and one heartbeat
 * and one playRequest trade places in the session sequence. The stalled error now counts its
 * stall reconnects in `attempts`.
 */

/** @return array<string, array<string, mixed>> */
function player1283Fixtures(): array
{
    $fixtures = [];
    foreach (glob(dirname(__DIR__, 2).'/Fixtures/wire/1.28.3/*.json') ?: [] as $path) {
        if (in_array(basename($path), ['manifest.json', '_session.sequence.json'], true)) {
            continue;
        }
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (isset($fixture['request']['body']['event'])) {
            $fixtures[basename($path)] = $fixture;
        }
    }
    ksort($fixtures);

    return $fixtures;
}

/** @return array<string, mixed> */
function player1283Sequence(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/wire/1.28.3/_session.sequence.json'), true, 512, JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    $this->usesMigrations();
    config()->set('queue.default', 'sync');
    config()->set('scarlett-player.beacons.key', PLAYER_1283_KEY);
    $this->replay1283 = function (array $request) {
        $server = [];
        foreach ($request['headers'] as $name => $value) {
            $server[$name === 'content-type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = (string) $value;
        }
        $query = (array) $request['query'];

        return $this->call('POST', $request['path'].($query === [] ? '' : '?'.http_build_query($query)), [], [], [], $server, (string) json_encode($request['body']));
    };
    $this->replayAll1283 = function (): void {
        $fixtures = player1283Fixtures();
        expect($fixtures)->toHaveCount(30);
        foreach ($fixtures as $fixture) {
            expect($fixture['request']['body'])->toHaveKey('sentAt');
            ($this->replay1283)($fixture['request'])->assertSuccessful();
        }

        $sequence = player1283Sequence();
        expect($sequence['beacons'])->toHaveCount(27);
        foreach ($sequence['beacons'] as $beacon) {
            ($this->replay1283)($beacon['request'])->assertSuccessful();
        }
    };
});

it('accepts captured 1.28.3 beacons and persists the full captured session', function (): void {
    ($this->replayAll1283)();

    $fixtures = player1283Fixtures();
    $view = DB::table('scarlett_views')->where('view_id', PLAYER_1283_VIEW)->sole();
    $ended = $fixtures['viewEnd.fetch.ended.json']['request']['body'];
    $custom = json_decode((string) $view->custom, true);

    expect($view->player_version)->toBe('1.28.3')
        ->and($view->start_state)->toBe('played')
        ->and((int) $view->qoe_version)->toBe(3)
        ->and((float) $view->completion_ratio)->toBe(1.0)
        ->and(abs((float) $view->rebuffer_fraction - ((float) $ended['rebufferRatio'] / 100)))->toBeLessThan(0.000000000001)
        ->and((int) $view->decoded_frames_total)->toBe((int) $ended['decodedFramesTotal'])
        ->and((int) $view->dropped_frames_total)->toBe((int) $ended['droppedFramesTotal'])
        ->and($custom)->toMatchArray(['tenant' => 'wire', 'gaugeScale' => 'percent'])
        ->and($custom)->not->toHaveKeys(['startState', 'stalled', 'sentAt']);
});

it('stores every beacon of the captured session, the sequence included, once per delivered body', function (): void {
    ($this->replayAll1283)();

    // What the capture sends for the session view, from both sources: the standalone
    // fixtures and the sequence. The two sets overlap on the beacons both carry, and
    // ingest keeps one row per event key, the body without sentAt (the hash test below
    // shows the rule), so a beacon captured twice is one row.
    $bodies = ['fixtures' => [], 'sequence' => []];

    foreach (player1283Fixtures() as $fixture) {
        if ($fixture['request']['body']['viewId'] === PLAYER_1283_VIEW) {
            $bodies['fixtures'][] = $fixture['request']['body'];
        }
    }

    foreach (player1283Sequence()['beacons'] as $beacon) {
        if ($beacon['request']['body']['viewId'] === PLAYER_1283_VIEW) {
            $bodies['sequence'][] = $beacon['request']['body'];
        }
    }

    // One entry per distinct body, deduplicated exactly as the store deduplicates it.
    $eventNames = function (array $sent): array {
        $names = [];

        foreach ($sent as $body) {
            $names[EloquentBeaconStore::eventKey(BeaconPayload::fromArray($body))] = $body['event'];
        }

        return $names;
    };

    $fromFixtures = $eventNames($bodies['fixtures']);
    $fromSequence = $eventNames($bodies['sequence']);
    $expected = array_count_values($fromFixtures + $fromSequence);
    $stored = array_count_values(DB::table('scarlett_beacon_events')->where('view_id', PLAYER_1283_VIEW)->pluck('event')->all());
    ksort($expected);
    ksort($stored);

    // The stored rows themselves, not just the per-name counts: one row can stand
    // in for another of the same name only if the keys match too, so every
    // delivered body is shown stored exactly once and nothing else is.
    $expectedKeys = array_keys($fromFixtures + $fromSequence);
    $storedKeys = DB::table('scarlett_beacon_events')->where('view_id', PLAYER_1283_VIEW)->pluck('event_key')->all();
    sort($expectedKeys);
    sort($storedKeys);

    expect($storedKeys)->toBe($expectedKeys);

    expect($stored)->toBe($expected);

    // Independent of the event key: every delivered body carrying a beaconSeq must
    // have a raw row with the same event name and seq, so a keying regression
    // cannot shrink the expectation. seq is stored per raw event (bounded and
    // rounded, and every captured beaconSeq is a small positive integer).
    $expectedSeqs = [];

    foreach (array_merge($bodies['fixtures'], $bodies['sequence']) as $body) {
        if (isset($body['beaconSeq'])) {
            $expectedSeqs[] = $body['event'].':'.$body['beaconSeq'];
        }
    }

    $storedSeqs = [];

    foreach (DB::table('scarlett_beacon_events')->where('view_id', PLAYER_1283_VIEW)->get(['event', 'seq']) as $row) {
        if ($row->seq !== null) {
            $storedSeqs[] = $row->event.':'.$row->seq;
        }
    }

    expect(array_diff($expectedSeqs, $storedSeqs))->toBe([]);

    // The rows only the sequence can put there: its own beacons, whose names the
    // standalone fixtures cannot reach on their own. Dropping the sequence leaves
    // each of these names short.
    $only = array_count_values(array_diff_key($fromSequence, $fromFixtures));
    $standalone = array_count_values($fromFixtures);

    expect($only)->not->toBe([]);

    foreach ($only as $name => $count) {
        expect($stored[$name])->toBe($expected[$name])
            ->and($stored[$name])->toBeGreaterThanOrEqual(($standalone[$name] ?? 0) + $count);
    }
});

it('stores the captured refused autoplay as a raw playBlocked and an awaitingTap view', function (): void {
    ($this->replayAll1283)();

    $blocked = player1283Fixtures()['playBlocked.fetch.json']['request']['body'];
    $view = DB::table('scarlett_views')->where('view_id', PLAYER_1283_BLOCKED_VIEW)->sole();
    $custom = json_decode((string) $view->custom, true);
    $raw = DB::table('scarlett_beacon_events')->where('view_id', PLAYER_1283_BLOCKED_VIEW)->where('event', 'playBlocked')->sole();

    expect($view->start_state)->toBe('awaitingTap')
        ->and($view->exit_type)->toBe('abandoned')
        ->and((int) $view->qoe_version)->toBe(3)
        ->and($view->qoe_score)->toBeNull()
        ->and($view->first_frame_at)->toBeNull()
        ->and($custom)->toMatchArray(['reason' => 'autoplay', 'errorName' => 'NotAllowedError'])
        ->and(json_decode((string) $raw->payload, true))->toMatchArray([
            'reason' => 'autoplay',
            'errorName' => 'NotAllowedError',
            'readyState' => $blocked['readyState'],
        ]);
});

it('stores the captured stall ceiling as a stalled error row and a played view that errored', function (): void {
    ($this->replayAll1283)();

    $view = DB::table('scarlett_views')->where('view_id', PLAYER_1283_STALLED_VIEW)->sole();
    $error = DB::table('scarlett_view_errors')->where('view_id', PLAYER_1283_STALLED_VIEW)->where('stalled', true)->sole();

    expect((bool) $error->stalled)->toBeTrue()
        ->and((bool) $error->reconnect_exhausted)->toBeTrue()
        ->and((bool) $error->fatal)->toBeTrue()
        ->and($view->start_state)->toBe('played')
        ->and($view->exit_type)->toBe('error')
        ->and($view->qoe_score)->not->toBeNull()
        ->and((float) $view->qoe_score)->toBe(0.0);
});

it('stores the stall reconnect count of the captured stalled error', function (): void {
    $request = player1283Fixtures()['error.fetch.stalled.json']['request'];

    expect($request['body'])->toHaveKey('attempts')
        ->and($request['body']['attempts'])->toBeGreaterThan(0);

    ($this->replay1283)($request)->assertSuccessful();

    $error = DB::table('scarlett_view_errors')->where('view_id', PLAYER_1283_STALLED_VIEW)->sole();

    expect((int) $error->attempts)->toBe($request['body']['attempts']);
});

it('stores one 1.28.3 beacon delivered twice with different dispatch times once', function (string $name): void {
    $request = player1283Fixtures()[$name]['request'];
    ($this->replay1283)($request)->assertSuccessful();
    $request['body']['sentAt'] += 1500;
    ($this->replay1283)($request)->assertSuccessful();

    $viewId = $request['body']['viewId'];
    expect(DB::table('scarlett_beacon_events')->where('view_id', $viewId)->count())->toBe(1);

    if ($request['body']['event'] === 'error') {
        expect(DB::table('scarlett_view_errors')->where('view_id', $viewId)->count())->toBe(1);
    }
})->with([
    'error.fetch.json',
    'heartbeat.fetch.json',
    'viewEnd.sendBeacon.unload.json',
    'playBlocked.fetch.json',
    'error.fetch.stalled.json',
    'viewEnd.fetch.awaiting-tap.json',
]);

it('hashes a 1.28.3 beacon as the same body without sentAt', function (): void {
    foreach (player1283Fixtures() as $fixture) {
        $body = $fixture['request']['body'];
        $without = $body;
        unset($without['sentAt']);

        expect(EloquentBeaconStore::eventKey(BeaconPayload::fromArray($body)))
            ->toBe(EloquentBeaconStore::eventKey(BeaconPayload::fromArray($without)));
    }
});
