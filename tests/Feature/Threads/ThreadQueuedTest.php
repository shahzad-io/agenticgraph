<?php

use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Shahzad\AgenticGraph\Events\ThreadSaved;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\NodeMiddlewarePipeline;
use Shahzad\AgenticGraph\Execution\ParallelExecutionCoordinator;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\Jobs\ContinueExecutionJob;
use Shahzad\AgenticGraph\Jobs\ExecuteGraphJob;
use Shahzad\AgenticGraph\Jobs\ExecuteNodeJob;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadStore;

afterEach(fn () => FxHookNode::$before = null);

beforeEach(function () {
    FxHookNode::$before = null;
    fxGraph('fx-chat', [FxTurnNode::class]);
    fxGraph('fx-plain', [FxTurnNode::class], schema: null);
});

/** @return list<ExecuteGraphJob> the jobs of this class that were dispatched, in order */
function fxGraphJobs(): array
{
    $jobs = [];
    Bus::assertDispatched(ExecuteGraphJob::class, function (ExecuteGraphJob $job) use (&$jobs): bool {
        $jobs[] = $job;

        return true;
    });

    return $jobs;
}

function fxWork(ExecuteGraphJob|ContinueExecutionJob $job): void
{
    $job->handle(app(GraphExecutor::class), app(GraphRegistry::class));
}

it('dispatches with a thread: the stored options carry it, the job state does not, and nothing is read yet', function () {
    Bus::fake();

    $handle = AgenticGraph::dispatch('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    $run = DB::table('agenticgraph_executions')->where('id', $handle->id())->first();
    [$job] = fxGraphJobs();
    expect($run->status)->toBe('queued')
        ->and(json_decode($run->execution_options, true)['thread'])->toBe('conv-1')
        ->and($job->executionOptions->thread)->toBe('conv-1')
        ->and($job->stateData)->not->toHaveKey('thread')
        ->and($job->stateData)->not->toHaveKey('_thread')
        ->and(json_decode($run->initial_state, true)['__agenticgraph_state']['data'] ?? [])->not->toHaveKey('thread')
        ->and(fxThreadRow('conv-1'))->toBeNull();
});

it('reads the thread when the job starts, not when the run is dispatched', function () {
    Bus::fake();
    $handle = AgenticGraph::dispatch('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'order', 'stall' => 4, 'pending' => null], 0);

    fxWork(fxGraphJobs()[0]);

    $row = fxThreadRow('conv-1');
    $run = DB::table('agenticgraph_executions')->where('id', $handle->id())->first();
    $final = json_decode($run->final_state, true)['__agenticgraph_state']['data'];
    expect($run->status)->toBe('completed')
        ->and($final['seen_goal'])->toBe('order')
        ->and($final['seen_version'])->toBe(1)
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 4, 'pending' => null])
        ->and((int) $row->version)->toBe(2)
        ->and($row->last_execution_id)->toBe($handle->id());
});

it('lets a second queued run see what the first one saved', function () {
    Bus::fake();
    AgenticGraph::dispatch('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    AgenticGraph::dispatch('fx-chat', new State, thread: 'conv-1');
    [$one, $two] = fxGraphJobs();

    fxWork($one);
    fxWork($two);

    $second = DB::table('agenticgraph_executions')->where('id', $two->executionId)->first();
    expect(json_decode($second->final_state, true)['__agenticgraph_state']['data']['seen_goal'])->toBe('refund')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1);
});

it('fires ThreadSaved from the job', function () {
    Bus::fake();
    $handle = AgenticGraph::dispatch('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    Event::fake([ThreadSaved::class]);

    fxWork(fxGraphJobs()[0]);

    Event::assertDispatched(ThreadSaved::class, fn (ThreadSaved $e) => $e->executionId === $handle->id() && $e->toVersion === 1);
});

it('refuses a thread problem at dispatch, before the row and the job', function (Closure $start, string $exception) {
    Bus::fake();

    expect($start)->toThrow($exception)->and(DB::table('agenticgraph_executions')->count())->toBe(0);
    Bus::assertNotDispatched(ExecuteGraphJob::class);
})->with([
    'no thread id on a thread graph' => [fn () => AgenticGraph::dispatch('fx-chat', new State), LogicException::class],
    'a thread id on a graph without a schema' => [fn () => AgenticGraph::dispatch('fx-plain', new State, thread: 'conv-1'), LogicException::class],
    'an empty thread id' => [fn () => AgenticGraph::dispatch('fx-chat', new State, thread: ''), InvalidArgumentException::class],
    'a control character in the id' => [fn () => AgenticGraph::dispatch('fx-chat', new State, thread: "a\nb"), InvalidArgumentException::class],
    'a reserved key in the input' => [fn () => AgenticGraph::dispatch('fx-chat', new State(['thread' => []]), thread: 'conv-1'), InvalidArgumentException::class],
    'ExecutionOptions with no id' => [fn () => AgenticGraph::execute('fx-chat', new State, new ExecutionOptions(mode: ExecutionMode::ASYNC, streaming: StreamingMode::NONE)), LogicException::class],
]);

it('fails a queued run whose thread cannot be loaded when the job starts: the job throws, and the worker ends the run as failed', function () {
    Bus::fake();
    $handle = AgenticGraph::dispatch('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');
    DB::table('agenticgraph_threads')->insert(['id' => 'conv-1', 'schema' => FxChatThread::class, 'schema_version' => 9, 'version' => 1, 'state' => '{}', 'bytes' => 2, 'created_at' => now(), 'updated_at' => now()]);
    [$job] = fxGraphJobs();

    try {
        fxWork($job);
        $this->fail('The job must throw.');
    } catch (ThreadSchemaException $e) {
        expect($e->reason)->toBe('schema_newer');
        $job->failed($e); // what the worker calls when the job is out of tries
    }

    expect(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('failed')
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1);
});

it('fails the queued run that lost the race, and keeps the other value', function () {
    Bus::fake();
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    fxGraph('fx-a', [FxTurnNode::class, FxHookNode::class]);
    $handle = AgenticGraph::dispatch('fx-a', new State(['want' => 'refund']), thread: 'conv-1');
    FxHookNode::$before = fn () => app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'login', 'stall' => 0, 'pending' => null], ['goal' => 'ticket', 'stall' => 0, 'pending' => null], 1, 'other-run');

    expect(fn () => fxWork(fxGraphJobs()[0]))->toThrow(ThreadConflictException::class);

    expect(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('failed')
        ->and(fxThreadState('conv-1')['goal'])->toBe('ticket');
});

it('saves once for a queued run with a parallel step that continues after the batch', function () {
    Bus::fake();
    fxFanOutGraph('fx-batch', FxGoalBranch::class, FxStallBranch::class);
    $handle = AgenticGraph::dispatch('fx-batch', new State, thread: 'conv-1');
    Event::fake([ThreadSaved::class]);

    fxWork(fxGraphJobs()[0]);
    // Nothing is saved while the branches run.
    expect(fxThreadRow('conv-1'))->toBeNull()
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->not->toBe('completed');

    $registry = app(GraphRegistry::class);
    Bus::assertBatched(function ($batch) use ($registry, $handle): bool {
        foreach ($batch->jobs as $nodeJob) {
            expect($nodeJob)->toBeInstanceOf(ExecuteNodeJob::class);
            $nodeJob->handle($registry, app(NodeMiddlewarePipeline::class));
        }
        $coordinator = app(ParallelExecutionCoordinator::class);
        $batchDouble = Mockery::mock(Batch::class);
        $batchDouble->id = 'thread-batch';
        $coordinator->handleBatchCompletion($batchDouble, 'fx-batch', $handle->id(), 'start', ['b1', 'b2']);

        return true;
    });
    expect(fxThreadRow('conv-1'))->toBeNull(); // the branches and the join saved nothing

    $continue = null;
    Bus::assertDispatched(ContinueExecutionJob::class, function (ContinueExecutionJob $job) use (&$continue): bool {
        $continue = $job;

        return true;
    });
    expect($continue->stateData['thread'])->toBe(['goal' => 'refund', 'stall' => 2, 'pending' => null])
        ->and($continue->stateData['_thread']['version'])->toBe(0);

    fxWork($continue);

    $row = fxThreadRow('conv-1');
    expect(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 2, 'pending' => null])
        ->and((int) $row->version)->toBe(1)
        ->and($row->last_execution_id)->toBe($handle->id())
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('completed');
    Event::assertDispatchedTimes(ThreadSaved::class, 1);
});
