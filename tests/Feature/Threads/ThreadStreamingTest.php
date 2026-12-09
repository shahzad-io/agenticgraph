<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\ThreadSaved;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\Jobs\ExecuteGraphJob;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamEvent;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Threads\ThreadStore;

afterEach(fn () => FxHookNode::$before = null);

beforeEach(function () {
    FxHookNode::$before = null;
    config()->set('agenticgraph.streaming.store.driver', 'database');
    app()->forgetInstance(StreamStoreInterface::class);
    fxGraph('fx-chat', [FxTurnNode::class]);
    fxGraph('fx-plain', [FxTurnNode::class], schema: null);
    fxGraph('fx-a', [FxTurnNode::class, FxHookNode::class]);
    fxGraph('fx-b', [FxTurnNode::class]);
});

function fxRunTable(): int
{
    return DB::table('agenticgraph_executions')->count();
}

function fxRunJob(): void
{
    $job = null;
    Bus::assertDispatched(ExecuteGraphJob::class, function (ExecuteGraphJob $dispatched) use (&$job): bool {
        $job = $dispatched;

        return true;
    });
    $job->handle(app(GraphExecutor::class), app(GraphRegistry::class));
}

/** @return list<string> */
function fxStreamTypes(string $streamId): array
{
    return array_map(fn (StreamEvent $e) => $e->type(), iterator_to_array(app(StreamStoreInterface::class)->readFrom($streamId, 1, 200)));
}

it('loads and saves the thread of an inline stream: run 2 reads what run 1 saved', function () {
    $first = AgenticGraph::stream('fx-chat', new State(['want' => 'refund']), inline: true, thread: 'conv-1');
    $second = AgenticGraph::stream('fx-chat', new State, inline: true, thread: 'conv-1');

    $row = fxThreadRow('conv-1');
    expect($first->getFinalState()->get('seen_goal'))->toBe('none')
        ->and($second->getFinalState()->get('seen_goal'))->toBe('refund')
        ->and($second->getFinalState()->get('seen_version'))->toBe(1)
        ->and(fxThreadState('conv-1')['goal'])->toBe('refund')
        ->and((int) $row->version)->toBe(1)
        ->and($row->last_execution_id)->toBe($first->id())
        ->and(DB::table('agenticgraph_executions')->where('id', $first->id())->value('status'))->toBe('completed');
});

it('loads and saves the thread of a broadcast that runs now', function () {
    AgenticGraph::broadcast('fx-chat', new State(['want' => 'order']), async: false, thread: 'conv-1');
    $second = AgenticGraph::broadcast('fx-chat', new State, async: false, thread: 'conv-1');

    expect($second->getFinalState()->get('seen_goal'))->toBe('order')
        ->and(fxThreadState('conv-1')['goal'])->toBe('order')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1);
});

it('takes the thread of a streaming run from ExecutionOptions too', function () {
    AgenticGraph::execute('fx-chat', new State(['want' => 'login']), new ExecutionOptions(mode: ExecutionMode::SYNC, streaming: StreamingMode::ITERATOR, thread: 'conv-1'));

    expect(fxThreadState('conv-1')['goal'])->toBe('login');
});

it('fires ThreadSaved once for a streaming run, and keeps the thread copy in the run data', function () {
    Event::fake([ThreadSaved::class]);

    $handle = AgenticGraph::stream('fx-chat', new State(['want' => 'refund']), inline: true, thread: 'conv-1');

    Event::assertDispatchedTimes(ThreadSaved::class, 1);
    Event::assertDispatched(ThreadSaved::class, fn (ThreadSaved $e) => $e->executionId === $handle->id() && $e->toVersion === 1 && $e->changedFields === ['goal']);
    $final = json_decode(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('final_state'), true)['__agenticgraph_state']['data'];
    expect($final['thread']['goal'])->toBe('refund')->and($final['_thread']['id'])->toBe('conv-1');
});

it('writes nothing and keeps the version when a streaming run does not change the thread', function () {
    AgenticGraph::stream('fx-chat', new State(['want' => 'refund']), inline: true, thread: 'conv-1');
    $before = fxThreadRow('conv-1');
    Event::fake([ThreadSaved::class]);

    AgenticGraph::stream('fx-chat', new State, inline: true, thread: 'conv-1');

    expect((int) fxThreadRow('conv-1')->version)->toBe(1)->and(fxThreadRow('conv-1')->state)->toBe($before->state);
    Event::assertNotDispatched(ThreadSaved::class);
});

it('refuses a thread problem before the streaming run writes any row', function (Closure $start, string $exception) {
    expect($start)->toThrow($exception)
        ->and(fxRunTable())->toBe(0)
        ->and(DB::table('agenticgraph_threads')->count())->toBe($exception === ThreadSchemaException::class ? 1 : 0);
})->with([
    'no thread id on a thread graph' => [fn () => AgenticGraph::stream('fx-chat', new State, inline: true), LogicException::class],
    'a thread id on a graph without a schema' => [fn () => AgenticGraph::stream('fx-plain', new State, inline: true, thread: 'conv-1'), LogicException::class],
    'a bad thread id' => [fn () => AgenticGraph::stream('fx-chat', new State, inline: true, thread: ''), InvalidArgumentException::class],
    'a reserved key in the input' => [fn () => AgenticGraph::stream('fx-chat', new State(['thread' => ['goal' => 'x']]), inline: true, thread: 'conv-1'), InvalidArgumentException::class],
    'a stored thread from newer code' => [function () {
        DB::table('agenticgraph_threads')->insert(['id' => 'conv-1', 'schema' => FxChatThread::class, 'schema_version' => 9, 'version' => 1, 'state' => '{}', 'bytes' => 2, 'created_at' => now(), 'updated_at' => now()]);

        return AgenticGraph::stream('fx-chat', new State, inline: true, thread: 'conv-1');
    }, ThreadSchemaException::class],
]);

it('saves nothing when a streaming node fails after it changed the thread', function () {
    fxGraph('fx-fail', [FxTurnNode::class, FxPlainFailNode::class]);
    FxPlainFailNode::$attempts = 0;

    expect(fn () => AgenticGraph::stream('fx-fail', new State(['want' => 'refund']), inline: true, thread: 'conv-1'))->toThrow(RuntimeException::class, 'plain failure');

    expect(fxThreadRow('conv-1'))->toBeNull()
        ->and(DB::table('agenticgraph_executions')->value('status'))->toBe('failed');
});

it('fails a streaming run whose thread was saved by another run in between, and keeps the other value', function () {
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    $b = null;
    FxHookNode::$before = function () use (&$b) {
        $b = AgenticGraph::run('fx-b', new State(['want' => 'ticket']), thread: 'conv-1');
    };
    $failed = null;
    Event::listen(GraphExecutionFailed::class, function (GraphExecutionFailed $e) use (&$failed) {
        $failed = $e;
    });

    expect(fn () => AgenticGraph::stream('fx-a', new State(['want' => 'refund']), inline: true, thread: 'conv-1'))->toThrow(ThreadConflictException::class);

    $run = DB::table('agenticgraph_executions')->where('graph_name', 'fx-a')->first();
    expect($run->status)->toBe('failed')
        ->and($run->final_state)->toBeNull()
        ->and($failed?->exception)->toBeInstanceOf(ThreadConflictException::class)
        ->and(fxThreadState('conv-1')['goal'])->toBe('ticket')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(2);
    $streamId = $run->stream_id;
    expect(fxStreamTypes($streamId))->toContain('graph_failed')->not->toContain('graph_complete');
});

it('starts an async stream with a thread: the job loads it when it starts and saves it with the run end', function () {
    Bus::fake();

    $handle = AgenticGraph::stream('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    // The thread changes after the dispatch and before the worker takes the job.
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'order', 'stall' => 4, 'pending' => null], 0);
    expect(fxThreadState('conv-1')['goal'])->toBe('order');

    fxRunJob();

    $row = fxThreadRow('conv-1');
    $run = DB::table('agenticgraph_executions')->where('id', $handle->id())->first();
    expect(json_decode($run->execution_options, true)['thread'])->toBe('conv-1')
        ->and($run->status)->toBe('completed')
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 4, 'pending' => null])
        ->and((int) $row->version)->toBe(2)
        ->and($row->last_execution_id)->toBe($handle->id())
        ->and(fxStreamTypes($handle->streamId()))->toContain('graph_complete');
});

it('starts an async broadcast with a thread, and loads it in the job', function () {
    Bus::fake();

    $handle = AgenticGraph::broadcast('fx-chat', new State(['want' => 'login']), thread: 'conv-1');
    fxRunJob();

    expect(fxThreadState('conv-1')['goal'])->toBe('login')
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('completed');
});

it('refuses a thread problem at dispatch of an async stream or broadcast, before the row and the job', function (Closure $start, string $exception) {
    Bus::fake();

    expect($start)->toThrow($exception)->and(fxRunTable())->toBe(0);
    Bus::assertNotDispatched(ExecuteGraphJob::class);
})->with([
    'stream, no thread id' => [fn () => AgenticGraph::stream('fx-chat', new State), LogicException::class],
    'stream, id on a plain graph' => [fn () => AgenticGraph::stream('fx-plain', new State, thread: 'conv-1'), LogicException::class],
    'stream, bad id' => [fn () => AgenticGraph::stream('fx-chat', new State, thread: str_repeat('x', 256)), InvalidArgumentException::class],
    'broadcast, no thread id' => [fn () => AgenticGraph::broadcast('fx-chat', new State), LogicException::class],
    'broadcast, reserved key' => [fn () => AgenticGraph::broadcast('fx-chat', new State(['_thread' => []]), thread: 'conv-1'), InvalidArgumentException::class],
]);

it('saves nothing while a streaming run waits for approval, and saves it against the first base when the stream resumes', function () {
    config()->set('agenticgraph.checkpoint.enabled', true);
    fxGraph('fx-gated', [FxTurnNode::class, FxGateNode::class]);
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);

    $handle = AgenticGraph::stream('fx-gated', new State(['want' => 'refund']), inline: true, thread: 'conv-1');
    $checkpointId = $handle->getFinalState()->getInterruptCheckpointId();

    expect($checkpointId)->not->toBeNull()
        ->and(fxThreadState('conv-1')['goal'])->toBe('login')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1);

    $handle->resume(['ok' => true]); // a streaming handle resumes through the streaming coordinator

    expect(fxThreadState('conv-1')['goal'])->toBe('refund')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(2)
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('completed');
});

it('fails a resumed streaming run with a conflict when another run saved the thread while it waited', function () {
    config()->set('agenticgraph.checkpoint.enabled', true);
    fxGraph('fx-gated', [FxTurnNode::class, FxGateNode::class]);
    $store = app(ThreadStore::class);
    $store->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    $handle = AgenticGraph::stream('fx-gated', new State(['want' => 'refund']), inline: true, thread: 'conv-1');
    $store->save('conv-1', FxChatThread::class, ['goal' => 'login', 'stall' => 0, 'pending' => null], ['goal' => 'ticket', 'stall' => 0, 'pending' => null], 1, 'other-run');

    expect(fn () => $handle->resume(['ok' => true]))->toThrow(ThreadConflictException::class);

    expect(fxThreadState('conv-1')['goal'])->toBe('ticket')
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('failed');
});
