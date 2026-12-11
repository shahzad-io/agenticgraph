<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\GraphExecutionCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\NodeExecutionCompleted;
use Shahzad\AgenticGraph\Events\NodeExecutionFailed;
use Shahzad\AgenticGraph\Events\ThreadSaved;
use Shahzad\AgenticGraph\Exceptions\ExecutionEndedException;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Execution\ExecutionRepository;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadStore;

beforeEach(function () {
    FxBadFieldNode::$attempts = 0;
    FxPlainFailNode::$attempts = 0;
    FxHookNode::$before = null;
    // The row of thread conv-1 that the failed runs must leave as it is.
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 1, 'pending' => null], 0);
    $this->stored = fxThreadRow('conv-1');
});

/** The one run row of a graph. */
function failedRun(string $graph): object
{
    return DB::table('agenticgraph_executions')->where('graph_name', $graph)->first();
}

function expectThreadUntouched(object $stored): void
{
    $now = fxThreadRow($stored->id);
    expect($now->state)->toBe($stored->state)
        ->and((int) $now->version)->toBe((int) $stored->version)
        ->and($now->updated_at)->toBe($stored->updated_at)
        ->and($now->last_execution_id)->toBe($stored->last_execution_id);
}

it('saves nothing when a later node throws, and the run is failed', function () {
    fxGraph('fx-late-fail', [FxTurnNode::class, FxPlainFailNode::class]);

    expect(fn () => AgenticGraph::run('fx-late-fail', new State(['want' => 'refund']), thread: 'conv-1'))
        ->toThrow(RuntimeException::class, 'plain failure');

    expect(failedRun('fx-late-fail')->status)->toBe('failed');
    expectThreadUntouched($this->stored);
});

it('creates no row for a new thread when the run fails', function () {
    fxGraph('fx-late-fail', [FxTurnNode::class, FxPlainFailNode::class]);

    expect(fn () => AgenticGraph::run('fx-late-fail', new State(['want' => 'refund']), thread: 'conv-new'))->toThrow(RuntimeException::class);

    expect(fxThreadRow('conv-new'))->toBeNull();
});

it('does not retry a schema violation, and saves nothing', function () {
    Event::fake([NodeExecutionFailed::class]);
    fxGraph('fx-bad', [FxBadFieldNode::class]);

    try {
        AgenticGraph::run('fx-bad', new State, thread: 'conv-1');
        $this->fail('The run must fail.');
    } catch (ThreadSchemaException $e) {
        expect($e->reason)->toBe('invalid')->and($e->field)->toBe('stall')->and($e->threadId)->toBe('conv-1');
    }

    expect(FxBadFieldNode::$attempts)->toBe(1)
        ->and(failedRun('fx-bad')->status)->toBe('failed');
    Event::assertDispatchedTimes(NodeExecutionFailed::class, 1);
    Event::assertDispatched(NodeExecutionFailed::class, fn (NodeExecutionFailed $e) => $e->willRetry === false);
    expectThreadUntouched($this->stored);
});

it('retries an error that is not a thread error, with the same budget (control)', function () {
    fxGraph('fx-plain-fail', [FxPlainFailNode::class]);

    expect(fn () => AgenticGraph::run('fx-plain-fail', new State, thread: 'conv-1'))->toThrow(RuntimeException::class, 'plain failure');

    expect(FxPlainFailNode::$attempts)->toBe(3);
});

it('refuses a top-level field that the schema does not list', function () {
    fxGraph('fx-unknown', [FxUnknownFieldNode::class]);

    try {
        AgenticGraph::run('fx-unknown', new State, thread: 'conv-1');
        $this->fail('The run must fail.');
    } catch (ThreadSchemaException $e) {
        expect($e->reason)->toBe('unknown_field')->and($e->field)->toBe('nope');
    }
    expectThreadUntouched($this->stored);
});

it('fails the run when a node drops the thread metadata, instead of losing the save in silence', function () {
    fxGraph('fx-drop', [FxDropThreadNode::class]);

    expect(fn () => AgenticGraph::run('fx-drop', new State, thread: 'conv-1'))
        ->toThrow(ThreadSchemaException::class, '_thread');

    expect(failedRun('fx-drop')->status)->toBe('failed');
    expectThreadUntouched($this->stored);
});

it('fails the run when the thread is over threads.max_bytes at the end of a node', function () {
    config()->set('agenticgraph.threads.max_bytes', 41); // the stored thread has 41 bytes, so it opens; goal refund makes it 42
    fxGraph('fx-big', [FxTurnNode::class]);

    try {
        AgenticGraph::run('fx-big', new State(['want' => 'refund']), thread: 'conv-1');
        $this->fail('The run must fail.');
    } catch (ThreadSchemaException $e) {
        expect($e->reason)->toBe('too_large');
    }
    expect(failedRun('fx-big')->status)->toBe('failed');
    expectThreadUntouched($this->stored);
});

it('fails the run when the thread is over the limit at the commit, and the run row is not completed', function () {
    fxGraph('fx-big-late', [FxTurnNode::class]);
    // The node end passes. The limit drops before the commit, as a config change between two deploys would.
    Event::listen(NodeExecutionCompleted::class, fn () => config()->set('agenticgraph.threads.max_bytes', 20));

    try {
        AgenticGraph::run('fx-big-late', new State(['want' => 'refund']), thread: 'conv-1');
        $this->fail('The run must fail.');
    } catch (ThreadSchemaException $e) {
        expect($e->reason)->toBe('too_large');
    }

    $run = failedRun('fx-big-late');
    expect($run->status)->toBe('failed')->and($run->final_state)->toBeNull();
    expectThreadUntouched($this->stored);
});

it('does not save a thread for a run that ended elsewhere before its end', function () {
    fxGraph('fx-expired', [FxTurnNode::class, FxHookNode::class]);
    FxHookNode::$before = fn () => app(ExecutionRepository::class)->failed(fxRunId(), 'expired by the repair pass');

    expect(fn () => AgenticGraph::run('fx-expired', new State(['want' => 'refund']), thread: 'conv-1'))
        ->toThrow(ExecutionEndedException::class);

    expect(failedRun('fx-expired')->status)->toBe('failed')->and(failedRun('fx-expired')->error)->toBe('expired by the repair pass');
    expectThreadUntouched($this->stored);
});

it('fails the run on a conflict, rolls the run row back, and keeps the other value', function () {
    Event::fake([GraphExecutionFailed::class, GraphExecutionCompleted::class, ThreadSaved::class]);
    fxGraph('fx-conflict', [FxTurnNode::class, FxHookNode::class]);
    // Another run read version 1 as well, changed the thread and saved first.
    FxHookNode::$before = fn (StateContract $s) => app(ThreadStore::class)->save(
        'conv-1', FxChatThread::class, ['goal' => 'login', 'stall' => 1, 'pending' => null], ['goal' => 'ticket', 'stall' => 1, 'pending' => null], 1, 'other-run',
    );

    try {
        AgenticGraph::run('fx-conflict', new State(['want' => 'refund']), thread: 'conv-1');
        $this->fail('The run must fail.');
    } catch (ThreadConflictException $e) {
        expect($e->threadId)->toBe('conv-1')->and($e->expectedVersion)->toBe(1)->and($e->foundVersion)->toBe(2);
    }

    $run = failedRun('fx-conflict');
    expect($run->status)->toBe('failed')
        ->and($run->error)->toContain('changed while the run was open')
        // The UPDATE that completed the run was part of the rolled back transaction.
        ->and($run->final_state)->toBeNull()
        ->and($run->completed_at)->toBeNull()
        ->and(DB::transactionLevel())->toBe(0)
        // The other run's value stays, and this run's goal is not there.
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'ticket', 'stall' => 1, 'pending' => null])
        ->and((int) fxThreadRow('conv-1')->version)->toBe(2)
        ->and(fxThreadRow('conv-1')->last_execution_id)->toBe('other-run');
    Event::assertDispatchedTimes(GraphExecutionFailed::class, 1);
    Event::assertDispatched(GraphExecutionFailed::class, fn (GraphExecutionFailed $e) => $e->exception instanceof ThreadConflictException && $e->executionId === $run->id);
    Event::assertNotDispatched(GraphExecutionCompleted::class);
    Event::assertNotDispatched(ThreadSaved::class);
});

it('fails the run on a lost insert race, with no found version, and still marks it failed', function () {
    Event::fake([GraphExecutionFailed::class, GraphExecutionCompleted::class]);
    fxGraph('fx-insert-race', [FxTurnNode::class, FxHookNode::class]);
    // Both runs read "no row". The other one inserts first. This run's INSERT then hits the unique key: on PostgreSQL
    // that statement aborts the transaction, so nothing else may be sent in it before the rollback.
    FxHookNode::$before = fn () => app(ThreadStore::class)->save(
        'conv-race', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0, 'other-run',
    );

    try {
        AgenticGraph::run('fx-insert-race', new State(['want' => 'refund']), thread: 'conv-race');
        $this->fail('The run must fail.');
    } catch (ThreadConflictException $e) {
        expect($e->expectedVersion)->toBe(0)->and($e->foundVersion)->toBeNull();
    }

    $run = failedRun('fx-insert-race');
    expect($run->status)->toBe('failed')
        ->and($run->final_state)->toBeNull()
        ->and($run->error)->toContain('changed while the run was open')
        ->and(DB::transactionLevel())->toBe(0)
        ->and(fxThreadState('conv-race')['goal'])->toBe('login')
        ->and((int) fxThreadRow('conv-race')->version)->toBe(1);
    Event::assertDispatched(GraphExecutionFailed::class, fn (GraphExecutionFailed $e) => $e->exception instanceof ThreadConflictException);
    Event::assertNotDispatched(GraphExecutionCompleted::class);
});

it('keeps the run completed and the thread saved when a ThreadSaved listener throws', function () {
    Exceptions::fake();
    Event::listen(ThreadSaved::class, fn () => throw new RuntimeException('listener broke'));
    fxGraph('fx-listener', [FxTurnNode::class]);

    $handle = AgenticGraph::run('fx-listener', new State(['want' => 'refund']), thread: 'conv-1');

    expect($handle->getFinalState()->get('thread.goal'))->toBe('refund')
        ->and(failedRun('fx-listener')->status)->toBe('completed')
        ->and(fxThreadState('conv-1')['goal'])->toBe('refund')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(2);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'listener broke');
});

it('does not report success for a thread run whose row was deleted, and saves nothing', function () {
    config()->set('agenticgraph.checkpoint.enabled', false); // PostgreSQL: a checkpoint of a deleted run breaks the foreign key first
    fxGraph('fx-deleted', [FxTurnNode::class, FxHookNode::class]);
    FxHookNode::$before = fn () => DB::table('agenticgraph_executions')->where('id', fxRunId())->delete();

    expect(fn () => AgenticGraph::run('fx-deleted', new State(['want' => 'refund']), thread: 'conv-1'))
        ->toThrow(ExecutionEndedException::class);

    expectThreadUntouched($this->stored);
});

it('keeps the old result for a run without a thread whose row was deleted (control)', function () {
    config()->set('agenticgraph.checkpoint.enabled', false);
    fxGraph('fx-deleted-plain', [FxHookNode::class], schema: null);
    FxHookNode::$before = fn () => DB::table('agenticgraph_executions')->where('id', fxRunId())->delete();

    $handle = AgenticGraph::run('fx-deleted-plain', new State);

    expect($handle->getFinalState())->toBeInstanceOf(StateContract::class);
});
