<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Shahzad\AgenticGraph\Events\ThreadSaved;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\RunEndMarker;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadStore;

beforeEach(function () {
    fxGraph('fx-chat', [FxTurnNode::class]);
    fxGraph('fx-plain', [FxTurnNode::class], schema: null);
});

afterEach(fn () => Carbon::setTestNow());

function runRows(): int
{
    return DB::table('agenticgraph_executions')->count();
}

it('run 2 reads what run 1 saved, on the same thread id', function () {
    $first = AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    $second = AgenticGraph::run('fx-chat', new State, thread: 'conv-1');

    $row = fxThreadRow('conv-1');
    expect($first->getFinalState()->get('seen_goal'))->toBe('none')
        ->and($first->getFinalState()->get('seen_version'))->toBe(0)
        ->and($second->getFinalState()->get('seen_goal'))->toBe('refund')
        ->and($second->getFinalState()->get('seen_version'))->toBe(1)
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 0, 'pending' => null])
        ->and((int) $row->version)->toBe(1)
        ->and($row->last_execution_id)->toBe($first->id())
        ->and($row->schema)->toBe(FxChatThread::class);
});

it('keeps one thread apart from another', function () {
    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    $other = AgenticGraph::run('fx-chat', new State, thread: 'conv-2');

    expect($other->getFinalState()->get('seen_goal'))->toBe('none')->and(fxThreadRow('conv-2'))->toBeNull();
});

it('takes the thread from ExecutionOptions too', function () {
    AgenticGraph::execute('fx-chat', new State(['want' => 'login']), (new ExecutionOptions)->withThread('conv-1'));

    expect(fxThreadState('conv-1')['goal'])->toBe('login');
});

it('saves a thread that a run changed, in the run end, and keeps the copy in the run data', function () {
    $handle = AgenticGraph::run('fx-chat', new State(['want' => 'order', 'stall_to' => 2]), thread: 'conv-1');

    $run = DB::table('agenticgraph_executions')->where('id', $handle->id())->first();
    $final = json_decode($run->final_state, true)['__agenticgraph_state']['data'];
    expect($run->status)->toBe('completed')
        ->and($final['thread'])->toBe(['goal' => 'order', 'stall' => 2, 'pending' => null])
        ->and($final['_thread']['id'])->toBe('conv-1')
        ->and($final['_thread']['version'])->toBe(0)
        ->and($final['_thread']['schema'])->toBe(FxChatThread::class);
});

it('writes nothing, keeps the version and moves updated_at when a run does not change the thread', function () {
    Carbon::setTestNow('2026-03-01 10:00:00');
    $first = AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    $before = fxThreadRow('conv-1');

    Carbon::setTestNow('2026-03-02 10:00:00');
    AgenticGraph::run('fx-chat', new State, thread: 'conv-1');
    $after = fxThreadRow('conv-1');

    expect((int) $after->version)->toBe(1)
        ->and($after->state)->toBe($before->state)
        ->and($after->last_execution_id)->toBe($first->id())
        ->and($after->created_at)->toBe($before->created_at)
        ->and($after->updated_at)->not->toBe($before->updated_at)
        ->and(Carbon::parse($after->updated_at)->toDateTimeString())->toBe('2026-03-02 10:00:00');
});

it('creates no row for a new thread that stays at its defaults', function () {
    AgenticGraph::run('fx-chat', new State, thread: 'conv-new');

    expect(fxThreadRow('conv-new'))->toBeNull();
});

it('fires ThreadSaved after a change, and not after a run that changed nothing', function () {
    Event::fake([ThreadSaved::class]);

    $first = AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    AgenticGraph::run('fx-chat', new State, thread: 'conv-1');
    $third = AgenticGraph::run('fx-chat', new State(['stall_to' => 3]), thread: 'conv-1');

    Event::assertDispatchedTimes(ThreadSaved::class, 2);
    Event::assertDispatched(ThreadSaved::class, fn (ThreadSaved $e) => $e->executionId === $first->id()
        && $e->graphName === 'fx-chat'
        && $e->threadId === 'conv-1'
        && $e->fromVersion === 0
        && $e->toVersion === 1
        && $e->changedFields === ['goal']
        && $e->bytes === strlen('{"goal":"refund","stall":0,"pending":null}')
        && $e->occurredAt instanceof DateTimeImmutable);
    Event::assertDispatched(ThreadSaved::class, fn (ThreadSaved $e) => $e->executionId === $third->id()
        && $e->fromVersion === 1 && $e->toVersion === 2 && $e->changedFields === ['stall']);
});

it('fires ThreadSaved only after the run end is stored', function () {
    $seen = null;
    Event::listen(ThreadSaved::class, function (ThreadSaved $e) use (&$seen) {
        $seen = DB::table('agenticgraph_executions')->where('id', $e->executionId)->value('status');
    });

    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    expect($seen)->toBe('completed');
});

it('refuses an input state that already has thread or _thread, before any row is written', function (string $key) {
    expect(fn () => AgenticGraph::run('fx-chat', new State([$key => ['goal' => 'refund']]), thread: 'conv-1'))
        ->toThrow(InvalidArgumentException::class, $key)
        ->and(runRows())->toBe(0)
        ->and(fxThreadRow('conv-1'))->toBeNull();
})->with(['thread', '_thread']);

it('refuses a thread graph without a thread id, and a thread id on a graph without a schema', function () {
    expect(fn () => AgenticGraph::run('fx-chat', new State))->toThrow(LogicException::class, 'thread')
        ->and(fn () => AgenticGraph::run('fx-plain', new State, thread: 'conv-1'))->toThrow(LogicException::class, 'thread')
        ->and(runRows())->toBe(0)
        ->and(DB::table('agenticgraph_threads')->count())->toBe(0);
});

it('refuses a bad thread id before any row is written', function (string $id) {
    expect(fn () => AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: $id))
        ->toThrow(InvalidArgumentException::class, 'thread')
        ->and(runRows())->toBe(0)
        ->and(DB::table('agenticgraph_threads')->count())->toBe(0);
})->with([
    'empty' => [''],
    '256 characters' => [str_repeat('a', 256)],
    'newline' => ["a\nb"],
    'null byte' => ["a\x00b"],
    'delete' => ["a\x7Fb"],
    'bad UTF-8' => ["a\xB1b"],
]);

it('takes a thread id of 255 characters, also of multi-byte characters', function (string $id) {
    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: $id);

    expect(fxThreadState($id)['goal'])->toBe('refund');
})->with([
    'ascii' => [str_repeat('a', 255)],
    'multi-byte' => [str_repeat('é', 255)],
]);

it('refuses executeUntil() for a graph with a thread schema, before any row is written', function () {
    $graph = AgenticGraph::get('fx-chat');

    expect(fn () => app(GraphExecutor::class)->executeUntil($graph, new State, fn () => true))
        ->toThrow(LogicException::class, 'thread')
        ->and(runRows())->toBe(0);
});

it('still runs executeUntil() for a graph without one', function () {
    $result = app(GraphExecutor::class)->executeUntil(AgenticGraph::get('fx-plain'), new State(['want' => 'x']), fn () => true);

    expect($result['executionId'])->toBeString();
});

it('upgrades an old row when it loads, and a run that changes nothing leaves the old schema version', function () {
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    DB::table('agenticgraph_threads')->where('id', 'conv-1')->update(['state' => json_encode(['goal' => 'login'])]);

    $handle = AgenticGraph::run('fx-chat', new State, thread: 'conv-1');

    // The stored row lacks stall and pending. The run sees the defaults, and nothing changed, so nothing is written.
    expect($handle->getFinalState()->get('thread'))->toBe(['goal' => 'login', 'stall' => 0, 'pending' => null])
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'login']);
});

it('holds the end marker only after the run end and the thread save are committed', function () {
    fxGraph('fx-marker', [FxTurnNode::class, FxHookNode::class]);
    $id = null;
    $duringSave = [];
    $afterSave = null;
    FxHookNode::$before = function () use (&$id) {
        $id = fxRunId();
    };
    // The thread queries run inside the transaction of the run end: no marker is held yet.
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$id, &$duringSave) {
        if ($id !== null && str_contains($query->sql, 'agenticgraph_threads')) {
            $duringSave[] = ['level' => DB::transactionLevel(), 'held' => RunEndMarker::data($id)];
        }
    });
    // ThreadSaved goes out after the commit and before the run end event takes the marker: it is held, outside a transaction.
    Event::listen(ThreadSaved::class, function (ThreadSaved $e) use (&$afterSave) {
        $afterSave = ['level' => DB::transactionLevel(), 'held' => RunEndMarker::data($e->executionId)];
    });

    AgenticGraph::run('fx-marker', new State(['want' => 'refund']), thread: 'conv-1');

    expect($duringSave)->not->toBeEmpty()
        ->and(collect($duringSave)->every(fn (array $q) => $q['level'] >= 1 && $q['held'] === null))->toBeTrue()
        ->and($afterSave['level'])->toBe(0)
        ->and($afterSave['held']['outcome'] ?? null)->toBe('completed');
});
