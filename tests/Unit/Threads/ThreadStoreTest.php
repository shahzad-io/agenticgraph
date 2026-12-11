<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Exceptions\ThreadException;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Threads\ThreadSchema;
use Shahzad\AgenticGraph\Threads\ThreadSnapshot;
use Shahzad\AgenticGraph\Threads\ThreadStore;

class TstThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return ['goal' => 'none', 'stall' => 0];
    }

    public static function rules(): array
    {
        return ['goal' => ['required', 'string'], 'stall' => ['integer']];
    }

    public static function version(): int
    {
        return 2;
    }
}

const TST_DEFAULTS = ['goal' => 'none', 'stall' => 0];

function tstStore(): ThreadStore
{
    return app(ThreadStore::class);
}

afterEach(fn () => Carbon::setTestNow());

it('saves a new thread as version 1, with its schema, size and run', function () {
    $version = tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'refund', 'stall' => 0], 0, 'exec-1');

    $row = DB::table('agenticgraph_threads')->where('id', 't1')->first();
    expect($version)->toBe(1)
        ->and($row->schema)->toBe(TstThread::class)
        ->and((int) $row->schema_version)->toBe(2)
        ->and((int) $row->version)->toBe(1)
        ->and($row->last_execution_id)->toBe('exec-1')
        ->and((int) $row->bytes)->toBe(strlen('{"goal":"refund","stall":0}')) // the JSON the core measures; MySQL stores it with spaces
        ->and(json_decode($row->state, true))->toBe(['goal' => 'refund', 'stall' => 0]);
});

it('bumps the version when the base version is still the stored one', function () {
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'refund', 'stall' => 0], 0);

    $version = tstStore()->save('t1', TstThread::class, ['goal' => 'refund', 'stall' => 0], ['goal' => 'login', 'stall' => 1], 1, 'exec-2');

    expect($version)->toBe(2)->and(tstStore()->get('t1')->state)->toBe(['goal' => 'login', 'stall' => 1])
        ->and(DB::table('agenticgraph_threads')->value('last_execution_id'))->toBe('exec-2');
});

it('throws a conflict for a stale base version and leaves the stored thread alone', function () {
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'a', 'stall' => 0], 0);
    tstStore()->save('t1', TstThread::class, ['goal' => 'a', 'stall' => 0], ['goal' => 'b', 'stall' => 0], 1);

    try {
        tstStore()->save('t1', TstThread::class, ['goal' => 'a', 'stall' => 0], ['goal' => 'late', 'stall' => 0], 1);
        $this->fail('Expected ThreadConflictException.');
    } catch (ThreadConflictException $e) {
        expect($e)->toBeInstanceOf(ThreadException::class)
            ->and([$e->threadId, $e->expectedVersion, $e->foundVersion])->toBe(['t1', 1, 2]);
    }

    expect(tstStore()->get('t1'))->version->toBe(2)->state->toBe(['goal' => 'b', 'stall' => 0]);
});

it('lets only one of two inserts of the same id win', function () {
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'first', 'stall' => 0], 0);

    expect(fn () => tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'second', 'stall' => 0], 0))
        ->toThrow(ThreadConflictException::class);
    expect(tstStore()->get('t1')->state['goal'])->toBe('first')->and(DB::table('agenticgraph_threads')->count())->toBe(1);
});

it('throws a conflict, with no found version, when the thread was deleted after the run read it', function () {
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'a', 'stall' => 0], 0);
    tstStore()->forget('t1');

    try {
        tstStore()->save('t1', TstThread::class, ['goal' => 'a', 'stall' => 0], ['goal' => 'b', 'stall' => 0], 1);
        $this->fail('Expected ThreadConflictException.');
    } catch (ThreadConflictException $e) {
        expect($e->expectedVersion)->toBe(1)->and($e->foundVersion)->toBeNull();
    }
});

it('moves only updated_at when the state did not change, also when the key order differs', function () {
    Carbon::setTestNow('2026-01-01 10:00:00');
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'a', 'stall' => 3], 0, 'exec-1');
    Carbon::setTestNow('2026-01-05 10:00:00');

    $version = tstStore()->save('t1', TstThread::class, ['goal' => 'a', 'stall' => 3], ['stall' => 3, 'goal' => 'a'], 1, 'exec-2');

    $row = DB::table('agenticgraph_threads')->first();
    expect($version)->toBe(1)
        ->and((int) $row->version)->toBe(1)
        ->and($row->last_execution_id)->toBe('exec-1')
        ->and(Carbon::parse($row->updated_at)->toDateTimeString())->toBe('2026-01-05 10:00:00')
        ->and(Carbon::parse($row->created_at)->toDateTimeString())->toBe('2026-01-01 10:00:00');
});

it('creates no row when the state is unchanged and no row exists', function () {
    $version = tstStore()->save('t1', TstThread::class, TST_DEFAULTS, TST_DEFAULTS, 0);

    expect($version)->toBe(0)->and(DB::table('agenticgraph_threads')->count())->toBe(0);
});

it('reads a thread as a snapshot, and null for an unknown id', function () {
    Carbon::setTestNow('2026-01-01 10:00:00');
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'a', 'stall' => 0], 0);

    $snapshot = tstStore()->get('t1');

    expect($snapshot)->toBeInstanceOf(ThreadSnapshot::class)
        ->and([$snapshot->id, $snapshot->version, $snapshot->state, $snapshot->schema, $snapshot->schemaVersion])
        ->toBe(['t1', 1, ['goal' => 'a', 'stall' => 0], TstThread::class, 2])
        ->and($snapshot->createdAt->format('Y-m-d H:i:s'))->toBe('2026-01-01 10:00:00')
        ->and($snapshot->updatedAt->format('Y-m-d H:i:s'))->toBe('2026-01-01 10:00:00')
        ->and(tstStore()->get('nope'))->toBeNull();
});

it('forgets a thread and says whether there was one', function () {
    tstStore()->save('t1', TstThread::class, TST_DEFAULTS, ['goal' => 'a', 'stall' => 0], 0);

    expect(tstStore()->forget('t1'))->toBeTrue()
        ->and(tstStore()->get('t1'))->toBeNull()
        ->and(tstStore()->forget('t1'))->toBeFalse();
});

it('gives the app the store through AgenticGraph::threads()', function () {
    expect(AgenticGraph::threads())->toBeInstanceOf(ThreadStore::class)
        ->and(AgenticGraph::threads())->toBe(app(ThreadStore::class));
});

it('puts a thread outside a run: defaults filled, schema checked, version as a save gives it', function () {
    $first = AgenticGraph::threads()->put('t1', TstThread::class, ['goal' => 'refund']);
    $second = AgenticGraph::threads()->put('t1', TstThread::class, ['goal' => 'login', 'stall' => 2]);

    expect([$first->version, sortedKeys($first->state), $first->schema, $first->schemaVersion])->toBe([1, sortedKeys(['goal' => 'refund', 'stall' => 0]), TstThread::class, 2])
        ->and([$second->version, sortedKeys($second->state)])->toBe([2, sortedKeys(['goal' => 'login', 'stall' => 2])])
        ->and(AgenticGraph::threads()->put('t1', TstThread::class, ['goal' => 'login', 'stall' => 2])->version)->toBe(2)
        ->and(sortedKeys(tstStore()->get('t1')->state))->toBe(sortedKeys(['goal' => 'login', 'stall' => 2]));
});

it('refuses to put a thread that breaks the schema, and writes nothing', function () {
    expect(fn () => AgenticGraph::threads()->put('t1', TstThread::class, ['goal' => '']))->toThrow(ThreadException::class)
        ->and(fn () => AgenticGraph::threads()->put('t1', TstThread::class, ['nope' => 1]))->toThrow(ThreadException::class)
        ->and(tstStore()->get('t1'))->toBeNull();
});
