<?php

use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Prism\Prism\Exceptions\PrismException;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\GraphExecutionCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\GraphExecutionSkipped;
use Shahzad\AgenticGraph\Events\InterruptExpired;
use Shahzad\AgenticGraph\Events\LlmCallFailed;
use Shahzad\AgenticGraph\Events\NodeExecutionFailed;
use Shahzad\AgenticGraph\Events\RouteFellBack;
use Shahzad\AgenticGraph\Events\ToolCallCaptured;
use Shahzad\AgenticGraph\Exceptions\ExceptionSnapshot;
use Shahzad\AgenticGraph\Exceptions\InterruptExpiredException;
use Shahzad\AgenticGraph\Exceptions\QueuedRunSkippedException;
use Shahzad\AgenticGraph\Exceptions\RecoveredRunEndException;
use Shahzad\AgenticGraph\Exceptions\StaleExecutionException;
use Shahzad\AgenticGraph\Execution\ExecutionContext;
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\ExecutionRepository;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\InterruptRecord;
use Shahzad\AgenticGraph\Execution\ParallelExecutionCoordinator;
use Shahzad\AgenticGraph\Execution\RunEndEvent;
use Shahzad\AgenticGraph\Execution\RunEndMarker;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\Jobs\ExecuteGraphJob;
use Shahzad\AgenticGraph\Nodes\AbstractNode;
use Shahzad\AgenticGraph\Nodes\PrismNode;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamEvent;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Streaming\Events\StreamEventImpl;
use Shahzad\AgenticGraph\Streaming\StreamEventEnvelope;
use Shahzad\AgenticGraph\Streaming\StreamOptions;
use Shahzad\AgenticGraph\Tracing\Contracts\TracerExporter;
use Shahzad\AgenticGraph\Tracing\PulseExporter;
use Shahzad\AgenticGraph\Tracing\TraceTime;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * Core 0.5.0: the end marker. Every end of a run is stored with a marker in the same UPDATE, and the live paths claim
 * the event and confirm the stream frames, so that a later repair pass can tell what is left to do.
 */

class EmNode extends AbstractNode
{
    /** The run this node ran in last. Execution ids do not sort by creation within the same instant. */
    public static string $lastRun = '';

    public function getRetryAttempts(): int
    {
        return 1;
    }

    public function execute(StateContract $state): StateContract
    {
        self::$lastRun = app(ExecutionContext::class)->executionId;
        if ($state->get('boom')) {
            throw new RuntimeException('node broke');
        }

        return $state->set('done', true);
    }
}

class EmApprovalNode extends PrismNode
{
    public function getRetryAttempts(): int
    {
        return 1;
    }

    public function execute(StateContract $state): StateContract
    {
        return $state->set('processed', true);
    }

    public function shouldInterrupt(StateContract $state): bool
    {
        return ! $state->has('approved');
    }

    public function getInterruptReason(StateContract $state): string
    {
        return 'Needs approval';
    }

    public function onResume(StateContract $state, mixed $humanInput): StateContract
    {
        return $this->handleApproval($state, $humanInput['approved'] ?? false, null);
    }
}

function emGraph(string $name = 'em', string $node = EmNode::class): void
{
    AgenticGraph::register($name, GraphBuilder::create($name)
        ->addNode('step', $node)
        ->setEntryPoint('step')
        ->addExitPoint('step')
        ->build());
}

function emOptions(StreamingMode $streaming = StreamingMode::NONE, ExecutionMode $mode = ExecutionMode::SYNC): ExecutionOptions
{
    return new ExecutionOptions(mode: $mode, streaming: $streaming, interrupts: true);
}

function emRow(string $id): object
{
    return DB::table('agenticgraph_executions')->where('id', $id)->first();
}

/** The id of the run that EmNode ran in last. */
function emLastId(): string
{
    return EmNode::$lastRun;
}

/**
 * A queued run as the package leaves it, with its job, which has not run.
 *
 * @return array{id: string, stream_id: string, job: ExecuteGraphJob}
 */
function emQueued(StreamingMode $streaming = StreamingMode::SSE): array
{
    emGraph();
    Bus::fake();
    $id = AgenticGraph::execute('em', new State, emOptions($streaming, ExecutionMode::ASYNC))->id();

    return ['id' => $id, 'stream_id' => (string) emRow($id)->stream_id, 'job' => Bus::dispatched(ExecuteGraphJob::class)->last()];
}

/** Makes a queued run stale for agenticgraph:executions:expire. */
function emAge(string $id): void
{
    DB::table('agenticgraph_executions')->where('id', $id)->update(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
}

/** A sync run that waits for approval, with its interrupt past expires_at. */
function emExpiredInterrupt(StreamingMode $streaming): string
{
    emGraph('em-approval', EmApprovalNode::class);
    $id = AgenticGraph::execute('em-approval', new State, emOptions($streaming))->id();
    InterruptRecord::query()->forExecution($id)->update(['expires_at' => now()->subMinute()]);

    return $id;
}

/** @return list<string> */
function emTypes(string $streamId): array
{
    return array_map(fn (StreamEvent $e) => $e->type(), iterator_to_array(app(StreamStoreInterface::class)->readFrom($streamId, 1, 200), false));
}

/** @return ArrayObject<int, array{0: string, 1: string}> every run-ending event, as [class basename, execution id] */
function emEvents(): ArrayObject
{
    $seen = new ArrayObject;
    foreach ([GraphExecutionCompleted::class, GraphExecutionFailed::class, GraphExecutionSkipped::class, InterruptExpired::class] as $event) {
        Event::listen($event, fn (object $e) => $seen[] = [class_basename($e), $e->executionId]);
    }

    return $seen;
}

/** @return ArrayObject<int, array{sql: string, bindings: array<int, mixed>, level: int}> every query from now on */
function emQueries(): ArrayObject
{
    $queries = new ArrayObject;
    DB::listen(fn (QueryExecuted $q) => $queries[] = ['sql' => $q->sql, 'bindings' => $q->bindings, 'level' => $q->connection->transactionLevel()]);

    return $queries;
}

/** @return list<array{sql: string, bindings: array<int, mixed>, level: int}> the schema checks of the executions table */
function emSchemaChecks(ArrayObject $queries): array
{
    return array_values(array_filter($queries->getArrayCopy(), fn (array $q): bool => preg_match('/pragma_table|information_schema\.columns|pg_attribute/', $q['sql']) === 1
        && str_contains($q['sql'].json_encode($q['bindings']), 'agenticgraph_executions')));
}

function emMigration(): object
{
    return include __DIR__.'/../../database/migrations/zzzz_add_end_marker_to_agenticgraph_executions_table.php';
}

/** The app as it is before it runs the 0.5.0 migration. */
function emUnmigrate(): void
{
    emMigration()->down();
    RunEndMarker::reset();
}

beforeEach(function () {
    config()->set('agenticgraph.checkpoint.enabled', true);
    config()->set('agenticgraph.interrupts.persistence_enabled', true);
    config()->set('agenticgraph.streaming.store.driver', 'database');
    config()->set('agenticgraph.execution.queue_connection', 'sync');
    app()->forgetInstance(StreamStoreInterface::class);
});

// Schema detection.

it('detects the marker columns once per process', function () {
    RunEndMarker::reset();
    $db = app(DatabaseManager::class);
    $queries = emQueries();

    expect(RunEndMarker::available($db, 'agenticgraph_executions'))->toBeTrue()
        ->and(RunEndMarker::available($db, 'agenticgraph_executions'))->toBeTrue()
        ->and(emSchemaChecks($queries))->toHaveCount(1);

    emUnmigrate();
    expect(RunEndMarker::available($db, 'agenticgraph_executions'))->toBeFalse();
    emMigration()->up();
    expect(RunEndMarker::available($db, 'agenticgraph_executions'))->toBeFalse(); // a cached "no": restart workers

    RunEndMarker::reset();
    expect(RunEndMarker::available($db, 'agenticgraph_executions'))->toBeTrue();
});

it('counts a schema check that throws as unmigrated and does not cache it', function () {
    RunEndMarker::reset();
    $broken = Mockery::mock(DatabaseManager::class);
    $broken->shouldReceive('connection')->andThrow(new RuntimeException('database down'));
    Exceptions::fake();

    expect(RunEndMarker::available($broken, 'agenticgraph_executions'))->toBeFalse()
        ->and(RunEndMarker::available(app(DatabaseManager::class), 'agenticgraph_executions'))->toBeTrue()
        ->and(RunEndMarker::available($broken, 'agenticgraph_executions'))->toBeTrue(); // cached now
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'database down');
});

// An app that has not migrated.

it('guard: without the columns every end path works as in 0.4.x, and names no marker column', function (StreamingMode $streaming) {
    emUnmigrate();
    $events = emEvents();
    $queries = emQueries();
    $expected = [];
    $end = function (string $id, string $status, string ...$names) use (&$expected, $streaming): void {
        expect(emRow($id)->status)->toBe($status);
        foreach ($names as $name) {
            $expected[] = [$name, $id];
        }
        $streamId = (string) emRow($id)->stream_id;
        if ($streaming !== StreamingMode::NONE) {
            expect(array_slice(emTypes($streamId), -1))->toBe(['execution_terminal']);
        }
    };
    emGraph();

    // Completion and run failure.
    $completed = AgenticGraph::execute('em', new State, emOptions($streaming))->id();
    $end($completed, 'completed', 'GraphExecutionCompleted');
    expect(fn () => AgenticGraph::execute('em', new State(['boom' => true]), emOptions($streaming)))->toThrow(RuntimeException::class, 'node broke');
    $end(emLastId(), 'failed', 'GraphExecutionFailed');

    // Reopen: an explicit new run of an ended execution.
    app(GraphExecutor::class)->executeFromNode(app(GraphRegistry::class)->get('em'), new State, 'step', $completed);
    $expected[] = ['GraphExecutionCompleted', $completed];
    expect(emRow($completed)->status)->toBe('completed');

    // Job failed(), expiry, skip and batch failure of queued runs.
    $failed = emQueued($streaming);
    $failed['job']->failed(new RuntimeException('worker gave up'));
    $end($failed['id'], 'failed', 'GraphExecutionFailed');

    $stale = emQueued($streaming);
    emAge($stale['id']);
    Artisan::call('agenticgraph:executions:expire');
    $end($stale['id'], 'failed', 'GraphExecutionFailed');

    $skipped = emQueued($streaming);
    AgenticGraph::skipQueuedRunsUsing(fn () => 'no longer wanted');
    app()->call([$skipped['job'], 'handle']);
    AgenticGraph::skipQueuedRunsUsing(null);
    $end($skipped['id'], 'failed', 'GraphExecutionSkipped');

    $batched = emQueued(StreamingMode::NONE);
    $batch = Mockery::mock(Batch::class);
    $batch->id = 'batch-1';
    app(ParallelExecutionCoordinator::class)->handleBatchFailure($batch, $batched['id'], new RuntimeException('branch broke'), 'em');
    expect(emRow($batched['id'])->status)->toBe('failed');
    $expected[] = ['GraphExecutionFailed', $batched['id']];

    $interrupted = emExpiredInterrupt($streaming);
    Artisan::call('agenticgraph:interrupt:expire');
    $end($interrupted, 'failed', 'GraphExecutionFailed', 'InterruptExpired');

    expect($events->getArrayCopy())->toBe($expected);
    $naming = array_filter($queries->getArrayCopy(), fn (array $q): bool => str_contains($q['sql'], 'end_claim') || str_contains($q['sql'], 'end_pending'));
    expect($naming)->toBe([]);
})->with(['non-streaming' => StreamingMode::NONE, 'streaming' => StreamingMode::SSE]);

it('checks the schema once for many ends, before any transaction', function (string $first) {
    emGraph();
    $stale = $first === 'expiry' ? emQueued() : null;
    $interrupted = $first === 'interrupt expiry' ? emExpiredInterrupt(StreamingMode::SSE) : null;
    RunEndMarker::reset();
    $queries = emQueries();

    match ($first) {
        'failure' => rescue(fn () => AgenticGraph::execute('em', new State(['boom' => true]), emOptions()), report: false),
        'expiry' => (function () use ($stale): void {
            emAge($stale['id']);
            Artisan::call('agenticgraph:executions:expire');
        })(),
        'interrupt expiry' => Artisan::call('agenticgraph:interrupt:expire'),
    };
    AgenticGraph::execute('em', new State, emOptions());
    AgenticGraph::execute('em', new State, emOptions(StreamingMode::SSE));

    $checks = emSchemaChecks($queries);
    expect($checks)->toHaveCount(1)->and($checks[0]['level'])->toBe(0);
})->with(['failure', 'expiry', 'interrupt expiry']);

// Marker writes.

/**
 * The marker of each run as its ending UPDATE left it, before any live path claims it.
 *
 * @return ArrayObject<string, array{status: string, claim: string, at: string, data: array<string, mixed>}>
 */
function emWritten(): ArrayObject
{
    $written = new ArrayObject;
    DB::listen(function (QueryExecuted $q) use ($written): void {
        if (! str_starts_with($q->sql, 'update') || ! str_contains($q->sql, 'status') || ! str_contains($q->sql, 'end_claim')) {
            return;
        }
        foreach (DB::table('agenticgraph_executions')->whereNotNull('end_claim')->get() as $row) {
            if (! isset($written[$row->id])) {
                $written[$row->id] = ['status' => $row->status, 'claim' => $row->end_claim, 'at' => (string) $row->end_pending_at, 'data' => json_decode($row->end_pending, true)];
            }
        }
    });

    return $written;
}

/** @return array{0: mixed, 1: mixed, 2: mixed} end_pending_at, end_claim, end_pending */
function emMarker(string $id): array
{
    $row = emRow($id);

    return [$row->end_pending_at, $row->end_claim, $row->end_pending === null ? null : json_decode($row->end_pending, true)];
}

/**
 * The end_pending of a new marker.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function emData(array $fields): array
{
    return $fields + [
        'v' => 1, 'outcome' => 'failed', 'ended_at' => now()->getTimestamp(), 'frames' => false, 'event' => true,
        'stream_id' => null, 'streaming' => null, 'seq' => 0, 'client' => null,
        'span' => null, 'reason' => null, 'error' => null, 'stale_seconds' => null, 'interrupt_id' => null,
    ];
}

/** @return array<string, mixed> the stream fields of a marker with pending frames */
function emStreamData(string $id, string $streaming, int $seq): array
{
    return ['frames' => true, 'stream_id' => (string) emRow($id)->stream_id, 'streaming' => $streaming, 'seq' => $seq];
}

/** The seq of the first stored event of $type, less one: the session's seq when the run ended. */
function emSeqBefore(string $id, string $type): int
{
    return (int) DB::table('stream_events')->where('stream_id', emRow($id)->stream_id)->where('type', $type)->min('seq') - 1;
}

/** @return array<string, string> */
function emClientError(Throwable $e): array
{
    return StreamEventEnvelope::clientError($e);
}

it('writes the marker of a completion and of a run failure in the ending UPDATE', function (StreamingMode $streaming) {
    Carbon::setTestNow(now()->startOfSecond());
    $written = emWritten();
    $queries = emQueries();
    emGraph();

    $completed = AgenticGraph::execute('em', new State, emOptions($streaming))->id();
    $broke = new RuntimeException('node broke');
    rescue(fn () => AgenticGraph::execute('em', new State(['boom' => true]), emOptions($streaming)), report: false);
    $failed = emLastId();

    $stream = fn (string $id, string $type) => $streaming === StreamingMode::NONE ? [] : emStreamData($id, 'sse', emSeqBefore($id, $type));
    expect($written[$completed]['status'])->toBe('completed')
        ->and($written[$completed]['claim'])->toHaveLength(32)
        ->and($written[$completed]['at'])->toStartWith(now()->addSeconds(60)->format('Y-m-d H:i:s'))
        ->and($written[$completed]['data'])->toEqual(emData(['outcome' => 'completed', 'span' => $written[$completed]['data']['span']] + $stream($completed, 'graph_complete')))
        ->and($written[$completed]['data']['span'])->toBeString()->not->toBe('');
    expect($written[$failed]['status'])->toBe('failed')
        ->and($written[$failed]['data'])->toEqual(emData([
            'error' => ['class' => RuntimeException::class, 'message' => 'node broke'],
            'client' => $streaming === StreamingMode::NONE ? null : emClientError($broke),
            'span' => $written[$failed]['data']['span'],
        ] + $stream($failed, 'graph_failed')));
    // The UPDATE that sets each marker is the one that ends the row.
    $sets = array_filter($queries->getArrayCopy(), fn (array $q): bool => str_starts_with($q['sql'], 'update') && str_contains($q['sql'], 'status') && str_contains($q['sql'], 'end_claim'));
    expect($sets)->toHaveCount(2);
})->with(['non-streaming' => StreamingMode::NONE, 'streaming' => StreamingMode::SSE]);

it('writes the marker of a job failed(), an expiry, an interrupt expiry and a skip', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $written = emWritten();
    $span = fn (string $id) => $written[$id]['data']['span'];

    $job = emQueued();
    $gaveUp = new RuntimeException('worker gave up');
    $job['job']->failed($gaveUp);

    $stale = emQueued();
    emAge($stale['id']);
    Artisan::call('agenticgraph:executions:expire');

    $skip = emQueued();
    AgenticGraph::skipQueuedRunsUsing(fn () => 'no longer wanted');
    app()->call([$skip['job'], 'handle']);
    AgenticGraph::skipQueuedRunsUsing(null);

    $interrupted = emExpiredInterrupt(StreamingMode::SSE);
    $interrupt = InterruptRecord::query()->forExecution($interrupted)->firstOrFail();
    $seqBeforeExpiry = (int) $interrupt->metadata()['stream_last_seq'];
    Artisan::call('agenticgraph:interrupt:expire');

    expect($written[$job['id']]['data'])->toEqual(emData([
        'error' => ['class' => RuntimeException::class, 'message' => 'worker gave up'], 'client' => emClientError($gaveUp), 'span' => $job['job']->rootSpanId,
    ] + emStreamData($job['id'], 'sse', 0)));
    $staleError = new StaleExecutionException($stale['id'], 'stale_queued', 300);
    expect($written[$stale['id']]['data'])->toEqual(emData([
        'reason' => 'stale_queued', 'stale_seconds' => 300, 'span' => $span($stale['id']),
        'error' => ['class' => StaleExecutionException::class, 'message' => $staleError->getMessage()], 'client' => emClientError($staleError),
    ] + emStreamData($stale['id'], 'sse', 0)))
        ->and($span($stale['id']))->toBe($stale['job']->rootSpanId);
    expect($written[$skip['id']]['data'])->toEqual(emData([
        'outcome' => 'skipped', 'reason' => 'no longer wanted',
        'error' => ['class' => QueuedRunSkippedException::class, 'message' => (new QueuedRunSkippedException($skip['id']))->getMessage()],
        'client' => emClientError(new QueuedRunSkippedException($skip['id'])),
    ] + emStreamData($skip['id'], 'sse', 0)));
    expect($written[$interrupted]['data'])->toMatchArray([
        'outcome' => 'failed', 'reason' => 'interrupt_expired', 'interrupt_id' => $interrupt->interruptId(), 'stale_seconds' => null,
    ] + emStreamData($interrupted, 'sse', $seqBeforeExpiry))
        ->and($written[$interrupted]['data']['error']['class'])->toBe(InterruptExpiredException::class)
        ->and($span($interrupted))->toBeString();
});

it('marks a batch failure with no frames, and not at all without a graph name', function (?string $graphName) {
    $written = emWritten();
    $run = emQueued(StreamingMode::NONE);
    $batch = Mockery::mock(Batch::class);
    $batch->id = 'batch-1';

    app(ParallelExecutionCoordinator::class)->handleBatchFailure($batch, $run['id'], new RuntimeException('branch broke'), $graphName, 'span-1');

    expect(emRow($run['id'])->status)->toBe('failed');
    if ($graphName === null) {
        expect($written->getArrayCopy())->toBe([])->and(emMarker($run['id']))->toBe([null, null, null]);

        return;
    }
    expect($written[$run['id']]['data'])->toMatchArray([
        'outcome' => 'failed', 'frames' => false, 'event' => true, 'span' => 'span-1',
        'error' => ['class' => RuntimeException::class, 'message' => 'branch broke'],
    ]);
})->with(['with a graph name' => 'em', 'without' => null]);

it('keeps frames out of the marker of a run with the stream store disabled', function () {
    $written = emWritten();
    emGraph();

    $handle = app(GraphExecutor::class)->executeWithStreaming('em', new State, new StreamOptions(delivery: 'iterator', storeEnabled: false), 'exec-no-store', emOptions(StreamingMode::ITERATOR));

    expect($written[$handle->executionId()]['data'])->toMatchArray(['frames' => false, 'stream_id' => null]);
});

it('gives the marker the grace period as its lease, at least 10 seconds', function (?int $configured, int $seconds) {
    Carbon::setTestNow(now()->startOfSecond());
    if ($configured !== null) {
        config()->set('agenticgraph.execution.end_repair_grace', $configured);
    }
    $written = emWritten();
    emGraph();

    $id = AgenticGraph::execute('em', new State, emOptions())->id();

    expect($written[$id]['at'])->toStartWith(now()->addSeconds($seconds)->format('Y-m-d H:i:s'));
})->with(['default' => [null, 60], 'configured' => [120, 120], 'below the minimum' => [1, 10]]);

it('has the grace period in the config file, with a default of 60', function () {
    $config = require __DIR__.'/../../config/agenticgraph.php';

    expect($config['execution']['end_repair_grace'])->toBe(60);
});

it('ends a skipped run whose reason has invalid UTF-8', function () {
    $written = emWritten();
    $run = emQueued();
    AgenticGraph::skipQueuedRunsUsing(fn () => "bad \xB1 reason");

    app()->call([$run['job'], 'handle']);
    AgenticGraph::skipQueuedRunsUsing(null);

    expect(emRow($run['id'])->status)->toBe('failed')
        ->and($written[$run['id']]['data']['reason'])->toBe("bad \u{FFFD} reason");
});

it('stores an error message with invalid UTF-8 without stopping the end', function (StreamingMode $streaming) {
    $written = emWritten();
    $run = emQueued($streaming);

    $run['job']->failed(new RuntimeException("bad \xB1 byte"));

    expect(emRow($run['id'])->status)->toBe('failed')
        ->and($written[$run['id']]['data']['error'])->toBe(['class' => RuntimeException::class, 'message' => "bad \u{FFFD} byte"]);
})->with(['non-streaming' => StreamingMode::NONE, 'streaming' => StreamingMode::SSE]);

it('writes no marker for an end that fires no run end event', function () {
    $graph = GraphBuilder::create('em-until')
        ->addNode('step', EmNode::class)
        ->addNode('last', EmNode::class)
        ->addEdge('step', 'last')
        ->setEntryPoint('step')
        ->addExitPoint('last')
        ->build();
    expect(fn () => app(GraphExecutor::class)->executeUntil($graph, new State(['boom' => true]), fn () => false))
        ->toThrow(RuntimeException::class, 'node broke');
    expect(emRow(emLastId())->status)->toBe('failed')->and(emMarker(emLastId()))->toBe([null, null, null]);

    $run = emQueued();
    app(ExecutionRepository::class)->failed($run['id'], 'by hand');
    expect(emMarker($run['id']))->toBe([null, null, null]);
});

/**
 * A run ended with a marker through the writer, as the live paths do it. This process holds its lease.
 */
function emEnd(string $id, bool $frames = true): string
{
    $repo = app(ExecutionRepository::class);
    $repo->queued($id, 'em');
    $repo->started($id, 'em');
    $replay = RunEndMarker::replay(streamId: $frames ? 'stream-'.$id : null, streaming: $frames ? 'sse' : null);
    expect(ExecutionRepository::withEndMarker($id, $replay, fn () => $repo->failed($id, 'broke')))->toBeTrue();

    return (string) emRow($id)->end_claim;
}

it('keeps the marker of an ended run when a second end changes no row, and holds none for a run with no row', function () {
    $claim = emEnd('exec-twice');
    $repo = app(ExecutionRepository::class);

    expect(ExecutionRepository::withEndMarker('exec-twice', RunEndMarker::replay(), fn () => $repo->failed('exec-twice', 'again')))->toBeFalse()
        ->and(ExecutionRepository::withEndMarker('exec-twice', RunEndMarker::replay(), fn () => $repo->completed('exec-twice', [], 1.0)))->toBeFalse()
        ->and(ExecutionRepository::withEndMarker('exec-twice', RunEndMarker::replay(), fn () => $repo->skipped('exec-twice', 'no')))->toBeFalse()
        ->and(emRow('exec-twice')->end_claim)->toBe($claim);

    expect(ExecutionRepository::withEndMarker('exec-no-row', RunEndMarker::replay(), fn () => $repo->completed('exec-no-row', [], 1.0)))->toBeTrue();
    $queries = emQueries();
    expect(RunEndMarker::claimEvent('exec-no-row'))->toBeTrue()->and($queries)->toHaveCount(0);
});

it('clears all three columns in the UPDATE that reopens a run, and when a row is queued again', function (string $how) {
    emEnd('exec-clear');
    $repo = app(ExecutionRepository::class);
    $queries = emQueries();

    $how === 'reopen' ? $repo->reopen('exec-clear') : $repo->queued('exec-clear', 'em');

    expect(emMarker('exec-clear'))->toBe([null, null, null])
        ->and(emRow('exec-clear')->status)->toBe($how === 'reopen' ? 'running' : 'queued');
    $clearing = array_filter($queries->getArrayCopy(), fn (array $q): bool => str_contains($q['sql'], 'end_claim') && ! str_starts_with($q['sql'], 'select'));
    expect($clearing)->toHaveCount(1)->and(array_values($clearing)[0]['sql'])->toContain('status');
    // The old owner is out: it neither renews nor claims.
    expect(RunEndMarker::renew('exec-clear'))->toBeFalse()->and(emMarker('exec-clear'))->toBe([null, null, null]);
})->with(['reopen', 'queued']);

// The claim protocol: each operation is one conditional UPDATE that changes a value.

/** Runs one claim operation and returns its result and the statements it sent. */
function emOperation(Closure $operation): array
{
    static $queries = null, $connection = null;
    if ($connection !== DB::connection()) {
        $connection = DB::connection();
        $queries = emQueries();
    }
    $from = count($queries);
    $result = $operation();

    return [$result, array_map(fn (array $q) => strtok($q['sql'], ' '), array_slice($queries->getArrayCopy(), $from))];
}

/** Another writer takes the lease. */
function emStealLease(string $id): void
{
    DB::table('agenticgraph_executions')->where('id', $id)->update(['end_claim' => str_repeat('z', 32)]);
}

it('renews its own lease with a new token and a new time, and not one it lost', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $claim = emEnd('exec-renew');
    Carbon::setTestNow(now()->addSeconds(40));

    expect(emOperation(fn () => RunEndMarker::renew('exec-renew')))->toBe([true, ['update']])
        ->and(emRow('exec-renew')->end_claim)->toHaveLength(32)->not->toBe($claim)
        ->and((string) emRow('exec-renew')->end_pending_at)->toStartWith(now()->addSeconds(60)->format('Y-m-d H:i:s'));

    emStealLease('exec-renew');
    $before = emMarker('exec-renew');
    expect(emOperation(fn () => RunEndMarker::renew('exec-renew')))->toBe([false, ['update']])
        ->and(emMarker('exec-renew'))->toBe($before);
});

it('takes over an expired lease of an ended run only, and only with the token it saw', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $claim = emEnd('exec-take');
    RunEndMarker::reset(); // another process
    $data = emMarker('exec-take')[2];
    $take = fn (string $seen) => emOperation(fn () => app(ExecutionRepository::class)->takeOverEnd('exec-take', $seen, $data));

    expect($take($claim))->toBe([false, ['update']]); // the lease is still active
    Carbon::setTestNow(now()->addSeconds(61));
    expect($take(str_repeat('a', 32)))->toBe([false, ['update']]);

    DB::table('agenticgraph_executions')->where('id', 'exec-take')->update(['status' => 'running']);
    expect($take($claim))->toBe([false, ['update']]);
    DB::table('agenticgraph_executions')->where('id', 'exec-take')->update(['status' => 'failed']);

    expect($take($claim))->toBe([true, ['update']])
        ->and(emRow('exec-take')->end_claim)->not->toBe($claim)
        ->and((string) emRow('exec-take')->end_pending_at)->toStartWith(now()->addSeconds(60)->format('Y-m-d H:i:s'))
        ->and($take($claim))->toBe([false, ['update']]); // the seen token is gone
});

it('marks the frames done, and clears the marker when nothing is left', function (bool $eventPending) {
    $claim = emEnd('exec-frames');
    if (! $eventPending) {
        RunEndMarker::claimEvent('exec-frames');
    }

    expect(emOperation(fn () => RunEndMarker::framesDone('exec-frames')))->toBe([true, ['update']]);

    if (! $eventPending) {
        expect(emMarker('exec-frames'))->toBe([null, null, null]);

        return;
    }
    [$at, $now, $data] = emMarker('exec-frames');
    expect($now)->toBe($claim)->and($at)->not->toBeNull()->and($data)->toMatchArray(['frames' => false, 'event' => true]);

    emStealLease('exec-frames');
    expect(RunEndMarker::framesDone('exec-frames'))->toBeFalse();
})->with(['the event is pending' => true, 'the event is claimed' => false]);

it('claims the event, and keeps the marker while frames remain', function (bool $framesStored) {
    $claim = emEnd('exec-claim');
    if ($framesStored) {
        RunEndMarker::framesStored('exec-claim'); // no statement: the event claim writes it
    }

    expect(emOperation(fn () => RunEndMarker::claimEvent('exec-claim')))->toBe([true, ['update']]);

    if ($framesStored) {
        expect(emMarker('exec-claim'))->toBe([null, null, null]);

        return;
    }
    expect(emMarker('exec-claim')[1])->toBe($claim)->and(emMarker('exec-claim')[2])->toMatchArray(['frames' => true, 'event' => false]);
})->with(['frames stored' => true, 'frames pending' => false]);

it('does not give the event to a writer that lost the lease', function () {
    emEnd('exec-lost');
    emStealLease('exec-lost');
    $before = emMarker('exec-lost');

    expect(emOperation(fn () => RunEndMarker::claimEvent('exec-lost')))->toBe([false, ['update']])
        ->and(emMarker('exec-lost'))->toBe($before);
});

it('keeps the marker, and reports, when the event claim query fails', function () {
    $claim = emEnd('exec-error');
    $before = emMarker('exec-error');
    Exceptions::fake();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update') && str_contains($sql, 'end_claim')) {
            throw new RuntimeException('database gone');
        }
    });

    expect(RunEndMarker::claimEvent('exec-error'))->toBeFalse()
        ->and(emMarker('exec-error'))->toBe($before)
        ->and($before[1])->toBe($claim);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'database gone');
});

// The live paths.

/** The configured stream store, with a hook before each append. The hook can travel in time, act or throw. */
class EmHookStore implements StreamStoreInterface
{
    public function __construct(private readonly StreamStoreInterface $inner, public ?Closure $before = null) {}

    public function append(StreamEvent $event): void
    {
        $this->before?->__invoke($event);
        $this->inner->append($event);
    }

    public function readFrom(string $streamId, int $fromSeq, int $limit = 200): Generator
    {
        return $this->inner->readFrom($streamId, $fromSeq, $limit);
    }

    public function lastSeq(string $streamId): ?int
    {
        return $this->inner->lastSeq($streamId);
    }

    public function firstSeq(string $streamId): ?int
    {
        return $this->inner->firstSeq($streamId);
    }

    public function truncate(string $streamId, int $beforeSeq): void
    {
        $this->inner->truncate($streamId, $beforeSeq);
    }
}

/** @param  Closure(StreamEvent): void  $before */
function emHookStore(Closure $before): EmHookStore
{
    app()->forgetInstance(StreamStoreInterface::class);
    $store = new EmHookStore(app(StreamStoreInterface::class), $before);
    app()->instance(StreamStoreInterface::class, $store);

    return $store;
}

/** Appends of $type fail. */
function emStoreDownAt(string ...$types): EmHookStore
{
    return emHookStore(function (StreamEvent $e) use ($types): void {
        if (in_array($e->type(), $types, true)) {
            throw new RuntimeException('store down at '.$e->type());
        }
    });
}

/** @return list<string> the statements that wrote a marker, as end, renew, claim or other */
function emMarkerWrites(ArrayObject $queries): array
{
    $writes = [];
    foreach ($queries as $q) {
        $set = str_starts_with($q['sql'], 'update') ? (string) strstr($q['sql'], ' where ', true) : '';
        if (! str_contains($set, 'end_claim') && ! str_contains($set, 'end_pending')) {
            continue;
        }
        $writes[] = match (true) {
            str_contains($set, 'status') => 'end',
            ! str_contains($set, 'end_claim') => 'remaining',
            preg_match('/end_pending(?!_)/', $set) !== 1 => 'renew',
            default => 'clear',
        };
    }

    return $writes;
}

it('adds exactly one statement, the event claim, to a normal run', function (StreamingMode $streaming, string $path) {
    $run = function () use ($streaming, $path): array {
        $queued = $path === 'queued' ? emQueued($streaming) : null;
        $input = new State($path === 'failure' ? ['boom' => true] : []);
        emGraph();
        $events = emEvents();
        $queries = emQueries();
        $from = count($queries);
        match ($path) {
            'queued' => app()->call([$queued['job'], 'handle']),
            default => rescue(fn () => AgenticGraph::execute('em', $input, emOptions($streaming)), report: false),
        };
        $sent = array_slice($queries->getArrayCopy(), $from);
        $id = $queued['id'] ?? emLastId();
        $mine = array_values(array_filter($events->getArrayCopy(), fn (array $event) => $event[1] === $id));

        return [$id, array_values(array_filter($sent, fn (array $q) => preg_match('/pragma_table|information_schema|pg_attribute/', $q['sql']) !== 1)), $mine];
    };

    emUnmigrate();
    [, $before] = $run();
    emMigration()->up();
    RunEndMarker::reset();
    [$id, $after, $events] = $run();

    expect(count($after) - count($before))->toBe(1)
        ->and(count(array_filter($after, fn ($q) => str_starts_with($q['sql'], 'update'))) - count(array_filter($before, fn ($q) => str_starts_with($q['sql'], 'update'))))->toBe(1)
        ->and($events)->toBe([[$path === 'failure' ? 'GraphExecutionFailed' : 'GraphExecutionCompleted', $id]])
        ->and(emMarker($id))->toBe([null, null, null]);
})->with(['non-streaming' => StreamingMode::NONE, 'streaming' => StreamingMode::SSE])->with(['completion', 'failure', 'queued']);

it('claims the event before the listeners run, on every end path that has one', function () {
    $atListener = new ArrayObject;
    foreach ([GraphExecutionCompleted::class, GraphExecutionFailed::class, GraphExecutionSkipped::class, InterruptExpired::class] as $event) {
        Event::listen($event, fn (object $e) => $atListener[] = [class_basename($e), ...emMarker($e->executionId)]);
    }
    $queries = emQueries();
    emGraph();

    AgenticGraph::execute('em', new State, emOptions(StreamingMode::SSE));
    rescue(fn () => AgenticGraph::execute('em', new State(['boom' => true]), emOptions()), report: false);
    emQueued()['job']->failed(new RuntimeException('worker gave up'));
    $stale = emQueued();
    emAge($stale['id']);
    Artisan::call('agenticgraph:executions:expire');
    $skip = emQueued();
    AgenticGraph::skipQueuedRunsUsing(fn () => 'no longer wanted');
    app()->call([$skip['job'], 'handle']);
    AgenticGraph::skipQueuedRunsUsing(null);
    emExpiredInterrupt(StreamingMode::SSE);
    Artisan::call('agenticgraph:interrupt:expire');

    expect($atListener->getArrayCopy())->toBe(array_map(fn (string $name) => [$name, null, null, null], [
        'GraphExecutionCompleted', 'GraphExecutionFailed', 'GraphExecutionFailed', 'GraphExecutionFailed',
        'GraphExecutionSkipped', 'GraphExecutionFailed', 'InterruptExpired',
    ]))->and(array_count_values(emMarkerWrites($queries)))->toBe(['end' => 6, 'clear' => 6]);
});

it('does not dispatch the event when another writer owns the end', function (bool $boom) {
    $events = emEvents();
    emGraph();
    $run = fn () => RunEndEvent::beforeListeners('exec-owned', fn () => emStealLease('exec-owned'), fn () => app(GraphExecutor::class)
        ->execute(app(GraphRegistry::class)->get('em'), new State($boom ? ['boom' => true] : []), emOptions(), executionId: 'exec-owned'));

    $boom ? expect($run)->toThrow(RuntimeException::class, 'node broke') : $run();

    expect($events->getArrayCopy())->toBe([])
        ->and(emRow('exec-owned')->status)->toBe($boom ? 'failed' : 'completed')
        ->and(emRow('exec-owned')->end_claim)->toBe(str_repeat('z', 32));
})->with(['completion' => false, 'failure' => true]);

it('keeps a completed run completed when the event claim query fails', function (StreamingMode $streaming) {
    $events = emEvents();
    Exceptions::fake();
    emGraph();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update') && str_contains((string) strstr($sql, ' where '), 'end_claim')) {
            throw new RuntimeException('database gone');
        }
    });

    $id = AgenticGraph::execute('em', new State, emOptions($streaming))->id();

    expect(emRow($id)->status)->toBe('completed')
        ->and($events->getArrayCopy())->toBe([])
        ->and(emMarker($id)[1])->not->toBeNull()
        ->and(emMarker($id)[2])->toMatchArray(['event' => true]);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'database gone');
})->with(['non-streaming' => StreamingMode::NONE, 'streaming' => StreamingMode::SSE]);

it('does not fire InterruptExpired either when the failure event of that expiry is not its own', function () {
    $events = emEvents();
    $id = emExpiredInterrupt(StreamingMode::SSE);
    emHookStore(function (StreamEvent $e) use ($id): void {
        if ($e->type() === 'execution_terminal') {
            emStealLease($id);
        }
    });

    Artisan::call('agenticgraph:interrupt:expire');

    expect(emRow($id)->status)->toBe('failed')->and($events->getArrayCopy())->toBe([]);
});

it('guard: fires InterruptExpired for a run that had already ended', function () {
    $events = emEvents();
    $id = emExpiredInterrupt(StreamingMode::NONE);
    app(ExecutionRepository::class)->failed($id, 'ended elsewhere');

    Artisan::call('agenticgraph:interrupt:expire');

    expect($events->getArrayCopy())->toBe([['InterruptExpired', $id]]);
});

/** Runs one end path of a streaming run to its end, with whatever the stream store does, and returns the run id. */
function emEndPath(string $path): string
{
    if ($path === 'completion' || $path === 'failure') {
        emGraph();
        rescue(fn () => AgenticGraph::execute('em', new State($path === 'failure' ? ['boom' => true] : []), emOptions(StreamingMode::SSE)), report: false);

        return emLastId();
    }
    if ($path === 'interrupt expiry') {
        $id = InterruptRecord::query()->latest('id')->firstOrFail()->executionId();
        Artisan::call('agenticgraph:interrupt:expire');

        return (string) $id;
    }
    $run = emQueued();
    if ($path === 'job failed()') {
        rescue(fn () => $run['job']->failed(new RuntimeException('worker gave up')), report: false);
    }
    if ($path === 'expiry') {
        emAge($run['id']);
        Artisan::call('agenticgraph:executions:expire');
    }
    if ($path === 'skip') {
        AgenticGraph::skipQueuedRunsUsing(fn () => 'no longer wanted');
        rescue(fn () => app()->call([$run['job'], 'handle']), report: false);
        AgenticGraph::skipQueuedRunsUsing(null);
    }

    return $run['id'];
}

dataset('streaming end paths', ['completion', 'failure', 'job failed()', 'expiry', 'skip', 'interrupt expiry']);

it('keeps the frames pending when the terminal is not stored, and still fires the event once', function (string $path) {
    Exceptions::fake();
    if ($path === 'interrupt expiry') {
        emExpiredInterrupt(StreamingMode::SSE);
    }
    $events = emEvents();
    emStoreDownAt('execution_terminal');

    $id = emEndPath($path);

    $mine = array_values(array_filter($events->getArrayCopy(), fn (array $e) => $e[0] !== 'InterruptExpired'));
    expect($mine)->toHaveCount(1)
        ->and(emMarker($id)[1])->not->toBeNull()
        ->and(emMarker($id)[2])->toMatchArray(['frames' => true, 'event' => false]);
})->with('streaming end paths');

it('clears the marker when the terminal is stored, also when the graph frame was lost', function (string $path) {
    Exceptions::fake();
    if ($path === 'interrupt expiry') {
        emExpiredInterrupt(StreamingMode::SSE);
    }
    if (in_array($path, ['completion', 'failure'], true)) {
        emStoreDownAt('graph_complete', 'graph_failed');
    }

    $id = emEndPath($path);

    expect(array_slice(emTypes((string) emRow($id)->stream_id), -1))->toBe(['execution_terminal'])
        ->and(emMarker($id))->toBe([null, null, null]);
})->with('streaming end paths');

it('renews the lease before the next write once half the grace period has passed', function (int $seconds, array $writes) {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $queries = emQueries();
    emHookStore(function (StreamEvent $e) use ($seconds): void {
        if ($e->type() === 'graph_complete') {
            Carbon::setTestNow(now()->addSeconds($seconds));
        }
    });

    $id = emEndPath('completion');

    expect(emMarkerWrites($queries))->toBe($writes)
        ->and(array_slice(emTypes((string) emRow($id)->stream_id), -2))->toBe(['graph_complete', 'execution_terminal'])
        ->and($events)->toHaveCount(1)
        ->and(emMarker($id))->toBe([null, null, null]);
})->with(['before half' => [29, ['end', 'clear']], 'past half' => [31, ['end', 'renew', 'clear']]]);

it('writes no more frames and fires nothing when the renewal changes no row', function (string $path, string $slow) {
    Carbon::setTestNow(now()->startOfSecond());
    if ($path === 'interrupt expiry') {
        emExpiredInterrupt(StreamingMode::SSE);
    }
    $events = emEvents();
    emHookStore(function (StreamEvent $e) use ($slow): void {
        if ($e->type() === $slow) { // this write is slow, and another writer takes the end meanwhile
            Carbon::setTestNow(now()->addSeconds(31));
            emStealLease($e->executionId());
        }
    });

    $id = emEndPath($path);

    $types = emTypes((string) emRow($id)->stream_id);
    expect(end($types))->toBe($slow) // no terminal after it (an interrupt's own `interrupted` terminal comes earlier)
        ->and($events->getArrayCopy())->toBe([])
        ->and(emRow($id)->end_claim)->toBe(str_repeat('z', 32))
        ->and(emMarker($id)[2])->toMatchArray(['frames' => true, 'event' => true]);
})->with([
    'completion' => ['completion', 'graph_complete'],
    'failure' => ['failure', 'graph_failed'],
    'job failed()' => ['job failed()', 'graph_failed'],
    'expiry' => ['expiry', 'graph_failed'],
    'skip' => ['skip', 'graph_failed'],
    'interrupt expiry' => ['interrupt expiry', 'graph_failed'],
]);

it('sends no live terminal or close after it lost the lease during the stored terminal', function (string $path) {
    Carbon::setTestNow(now()->startOfSecond());
    $app = frameRecorder();
    $live = frameRecorder();
    useStreamBroadcaster($app, $live);
    $events = emEvents();
    emHookStore(function (StreamEvent $e): void {
        if ($e->type() === 'execution_terminal') {
            Carbon::setTestNow(now()->addSeconds(31));
            emStealLease($e->executionId());
        }
    });

    if ($path === 'completion') {
        emGraph();
        AgenticGraph::execute('em', new State, emOptions(StreamingMode::BROADCAST));
    } else {
        emQueued(StreamingMode::BROADCAST)['job']->failed(new RuntimeException('worker gave up'));
    }

    $sent = array_column(unpackFrames($live->frames), 0);
    expect($sent)->not->toContain('execution_terminal')->not->toContain('stream_close')
        ->and($events->getArrayCopy())->toBe([]);
})->with(['completion', 'job failed()']);

// A job's failed() on a run that has already ended: the marker says who writes the frames.

/**
 * A queued streaming run that has been stored as failed with a marker, with no frames yet: its process stopped there.
 *
 * @return array{id: string, stream_id: string, job: ExecuteGraphJob, claim: string}
 */
function emEndedNoFrames(int $seq = 0): array
{
    $run = emQueued();
    $repo = app(ExecutionRepository::class);
    $replay = RunEndMarker::replay(streamId: $run['stream_id'], streaming: 'sse', seq: $seq);
    ExecutionRepository::withEndMarker($run['id'], $replay, fn () => $repo->failed($run['id'], 'node broke'));

    return $run + ['claim' => (string) emRow($run['id'])->end_claim];
}

function emAppend(array $run, int $seq, string $type): void
{
    app(StreamStoreInterface::class)->append(new StreamEventImpl($run['stream_id'], $run['id'], null, null, null, $type, [], $seq, null, new DateTimeImmutable));
}

it('writes the frames in failed() while this process holds the lease, and leaves the event to a later pass', function () {
    $run = emEndedNoFrames();
    $events = emEvents();

    $run['job']->failed(new RuntimeException('timed out'));

    expect(emTypes($run['stream_id']))->toBe(['graph_failed', 'execution_terminal'])
        ->and($events->getArrayCopy())->toBe([])
        ->and(emRow($run['id'])->end_claim)->toBe($run['claim'])
        ->and(emMarker($run['id'])[2])->toMatchArray(['frames' => false, 'event' => true]);
});

it('writes nothing in failed() while another process holds an active lease', function () {
    $run = emEndedNoFrames();
    RunEndMarker::reset(); // this is another process
    $before = emMarker($run['id']);

    $run['job']->failed(new RuntimeException('timed out'));

    expect(emTypes($run['stream_id']))->toBe([])->and(emMarker($run['id']))->toBe($before);
});

it('takes over in failed() when the lease has expired, writes the frames and fires nothing', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $run = emEndedNoFrames();
    RunEndMarker::reset();
    Carbon::setTestNow(now()->addSeconds(61));
    $events = emEvents();

    $run['job']->failed(new RuntimeException('timed out'));

    expect(emTypes($run['stream_id']))->toBe(['graph_failed', 'execution_terminal'])
        ->and($events->getArrayCopy())->toBe([])
        ->and(emRow($run['id'])->end_claim)->not->toBe($run['claim'])
        ->and(emMarker($run['id'])[2])->toMatchArray(['frames' => false, 'event' => true]);
});

it('clears the marker when failed() writes the frames that the live path could not', function () {
    Exceptions::fake();
    $events = emEvents();
    $store = emStoreDownAt('execution_terminal');
    $run = emQueued();
    rescue(fn () => $run['job']->failed(new RuntimeException('worker gave up')), report: false);
    expect(emMarker($run['id'])[2])->toMatchArray(['frames' => true, 'event' => false]);

    $store->before = null; // the store is back
    $run['job']->failed(new RuntimeException('worker gave up'));

    expect(emTypes($run['stream_id']))->toBe(['graph_failed', 'execution_terminal'])
        ->and(emMarker($run['id']))->toBe([null, null, null])
        ->and($events)->toHaveCount(1);
});

it('keeps the frames pending when failed() cannot store the terminal either', function () {
    $run = emEndedNoFrames();
    emStoreDownAt('execution_terminal');

    expect(fn () => $run['job']->failed(new RuntimeException('timed out')))->toThrow(RuntimeException::class, 'store down');

    expect(emMarker($run['id'])[2])->toMatchArray(['frames' => true, 'event' => true]);
});

it('writes no frames in failed() when the marker says they are done', function () {
    $run = emEndedNoFrames();
    RunEndMarker::framesDone($run['id']);

    $run['job']->failed(new RuntimeException('timed out'));

    expect(emTypes($run['stream_id']))->toBe([]);
});

it('adds only the terminal in failed() when the graph frame is stored', function () {
    $run = emEndedNoFrames();
    emAppend($run, 1, 'graph_failed');

    $run['job']->failed(new RuntimeException('timed out'));

    expect(emTypes($run['stream_id']))->toBe(['graph_failed', 'execution_terminal'])
        ->and(app(StreamStoreInterface::class)->lastSeq($run['stream_id']))->toBe(2);
});

it('writes the frames above the stored sequence floor in failed()', function () {
    $run = emEndedNoFrames(seq: 7);

    $run['job']->failed(new RuntimeException('timed out'));

    expect(app(StreamStoreInterface::class)->firstSeq($run['stream_id']))->toBe(8)
        ->and(app(StreamStoreInterface::class)->lastSeq($run['stream_id']))->toBe(9);
});

it('applies the run\'s event type filter to the graph frame that failed() writes late, and always writes the terminal', function () {
    emGraph();
    Bus::fake();
    $id = AgenticGraph::execute('em', new State, new ExecutionOptions(mode: ExecutionMode::ASYNC, streaming: StreamingMode::SSE, eventTypeFilter: ['node_complete']))->id();
    $job = Bus::dispatched(ExecuteGraphJob::class)->last();
    $repo = app(ExecutionRepository::class);
    ExecutionRepository::withEndMarker($id, RunEndMarker::replay(streamId: (string) emRow($id)->stream_id, streaming: 'sse'), fn () => $repo->failed($id, 'node broke'));

    $job->failed(new RuntimeException('timed out'));

    expect(emTypes((string) emRow($id)->stream_id))->toBe(['execution_terminal']);
});

it('guard: writes the frames in failed() as before for an ended run with no marker', function () {
    $run = emQueued();
    app(ExecutionRepository::class)->failed($run['id'], 'by hand');

    $run['job']->failed(new RuntimeException('timed out'));

    expect(emTypes($run['stream_id']))->toBe(['graph_failed', 'execution_terminal'])
        ->and(emMarker($run['id']))->toBe([null, null, null]);
});

// The repair pass of agenticgraph:executions:expire.

/**
 * Runs $end as a process that stops right after the commit of the end: no frame is written, no event fires, and the
 * marker stays. Another owner takes the lease just after the ending UPDATE; then this test is another process, later.
 */
function emCrash(Closure $end): mixed
{
    $armed = true;
    DB::listen(function (QueryExecuted $q) use (&$armed): void {
        if ($armed && array_filter($q->bindings, fn (mixed $b): bool => is_string($b) && str_contains($b, '"outcome":')) !== []) {
            $armed = false;
            Carbon::setTestNow(now()->addSeconds(31)); // past half the lease, so the next write renews it, and cannot
            DB::table('agenticgraph_executions')->whereNotNull('end_claim')->update(['end_claim' => str_repeat('z', 32)]);
        }
    });
    $result = $end();
    expect($armed)->toBeFalse();
    emLater();

    return $result;
}

/** This is another process, after every lease has expired. */
function emLater(int $seconds = 61): void
{
    RunEndMarker::reset();
    Carbon::setTestNow(now()->addSeconds($seconds));
}

/** One pass of agenticgraph:executions:expire, with its output. @param  array<string, mixed>  $options */
function emPass(array $options = []): string
{
    $output = new BufferedOutput; // Artisan::output() would give a nested pass's
    Artisan::call('agenticgraph:executions:expire', $options, $output);

    return trim($output->fetch());
}

/** @return ArrayObject<int, object> every run-ending event object */
function emEventObjects(): ArrayObject
{
    $seen = new ArrayObject;
    foreach ([GraphExecutionCompleted::class, GraphExecutionFailed::class, GraphExecutionSkipped::class, InterruptExpired::class] as $event) {
        Event::listen($event, fn (object $e) => $seen[] = $e);
    }

    return $seen;
}

/** @return list<StreamEvent> */
function emStored(string $id): array
{
    return iterator_to_array(app(StreamStoreInterface::class)->readFrom((string) emRow($id)->stream_id, 1, 200), false);
}

/** @return ArrayObject<int, array{0: string, 1: string}> every log line from now on, as [level, message] */
function emLogs(): ArrayObject
{
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, fn (MessageLogged $e) => $lines[] = [$e->level, $e->message]);

    return $lines;
}

/** @return list<string> */
function emRepairLogs(ArrayObject $lines, string $needle): array
{
    return array_values(array_column(array_filter($lines->getArrayCopy(), fn (array $l): bool => str_contains($l[1], $needle)), 1));
}

/** A run that completed and whose process stopped right after the commit. */
function emCrashedCompletion(StreamingMode $streaming = StreamingMode::SSE, array $state = []): string
{
    emGraph();
    emCrash(fn () => AgenticGraph::execute('em', new State($state), emOptions($streaming)));

    return emLastId();
}

/** Ends one run on $path with its process stopped after the commit, and returns the run id. */
function emCrashedPath(string $path, StreamingMode $streaming): string
{
    if ($path === 'completion') {
        return emCrashedCompletion($streaming);
    }
    if ($path === 'run failure') {
        emGraph();
        emCrash(fn () => rescue(fn () => AgenticGraph::execute('em', new State(['boom' => true]), emOptions($streaming)), report: false));

        return emLastId();
    }
    if ($path === 'interrupt expiry') {
        $id = emExpiredInterrupt($streaming);
        emCrash(fn () => Artisan::call('agenticgraph:interrupt:expire'));

        return $id;
    }
    $run = emQueued($streaming);
    if ($path === 'job failed()') {
        emCrash(fn () => $run['job']->failed(new RuntimeException('worker gave up')));
    }
    if ($path === 'skip') {
        AgenticGraph::skipQueuedRunsUsing(fn () => 'secret app reason');
        emCrash(fn () => app()->call([$run['job'], 'handle']));
        AgenticGraph::skipQueuedRunsUsing(null);
        // markEndedBySkip() is a second write: this process stopped before it too.
        $options = json_decode((string) emRow($run['id'])->execution_options, true);
        unset($options['ended_by'], $options['ended_reason']);
        DB::table('agenticgraph_executions')->where('id', $run['id'])->update(['execution_options' => json_encode($options)]);
    }
    if ($path === 'batch failure') {
        $batch = Mockery::mock(Batch::class);
        $batch->id = 'batch-1';
        emCrash(fn () => app(ParallelExecutionCoordinator::class)->handleBatchFailure($batch, $run['id'], new RuntimeException('branch broke'), 'em', 'span-1'));
    }

    return $run['id'];
}

it('repairs an end whose process stopped after the commit: frames, then the event, once', function (string $path, StreamingMode $streaming) {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $id = emCrashedPath($path, $streaming);
    $hasFrames = $streaming !== StreamingMode::NONE && $path !== 'batch failure';
    $graphFrames = fn () => array_values(array_intersect(emTypes((string) emRow($id)->stream_id), ['graph_complete', 'graph_failed']));
    expect($events->getArrayCopy())->toBe([])
        ->and($graphFrames())->toBe([])
        ->and(emMarker($id)[2])->toMatchArray(['event' => true]);

    $first = emPass();
    $second = emPass();

    $event = match ($path) {
        'completion' => 'GraphExecutionCompleted',
        'skip' => 'GraphExecutionSkipped',
        default => 'GraphExecutionFailed',
    };
    expect($first)->toBe("Expired 0 execution(s).\nRepaired 1 run end(s).")
        ->and($second)->toBe('Expired 0 execution(s).')
        ->and($events->getArrayCopy())->toBe($path === 'interrupt expiry' ? [[$event, $id], ['InterruptExpired', $id]] : [[$event, $id]])
        ->and(emMarker($id))->toBe([null, null, null]);
    if ($hasFrames) {
        expect(array_slice(emTypes((string) emRow($id)->stream_id), -2))
            ->toBe([$path === 'completion' ? 'graph_complete' : 'graph_failed', 'execution_terminal'])
            ->and($graphFrames())->toHaveCount(1);
    }
    if ($path === 'skip') {
        expect(app(ExecutionRepository::class)->endedBySkip($id))->toBeTrue();
    }
})->with(['completion', 'run failure', 'job failed()', 'skip', 'batch failure', 'interrupt expiry'])
    ->with(['non-streaming' => StreamingMode::NONE, 'sse' => StreamingMode::SSE]);

it('writes the frames as the live path would, with the client error and never the skip reason', function (string $path, bool $expose) {
    Carbon::setTestNow(now()->startOfSecond());
    config()->set('agenticgraph.streaming.expose_error_details', $expose);
    config()->set('agenticgraph.streaming.final_state.expose', true);
    $id = emCrashedPath($path, StreamingMode::SSE);

    emPass();

    [$graph, $terminal] = array_slice(emStored($id), -2);
    expect($terminal->seq())->toBe($graph->seq() + 1);
    if ($path === 'completion') {
        $duration = (float) emRow($id)->duration;
        expect($graph->payload())->toEqualWithDelta(['duration_ms' => $duration * 1000], 0.5)
            ->and($terminal->payload()['status'])->toBe('completed')
            ->and($terminal->payload()['final_state'])->toMatchArray(['done' => true])
            ->and($terminal->payload())->not->toHaveKey('meta');

        return;
    }
    $client = match (true) {
        $path === 'skip' => emClientError(new QueuedRunSkippedException($id)),
        $expose => ['error_type' => RuntimeException::class, 'message' => 'node broke'],
        default => ['error_type' => 'ExecutionFailed', 'message' => 'Execution failed'],
    };
    $reason = $path === 'skip' ? ['reason' => 'skipped'] : [];
    // toEqual: MySQL's json type does not keep the key order of the marker's client error.
    expect($graph->payload())->toEqual($client + $reason)
        ->and($terminal->payload()['status'])->toBe('failed')
        ->and($terminal->payload()['meta'])->toEqual($client + $reason)
        ->and(json_encode([$graph->payload(), $terminal->payload()]))->not->toContain('secret app reason');
})->with(['completion', 'run failure', 'skip'])->with(['generic errors' => false, 'exposed errors' => true]);

it('fires the event once during a store outage, and writes the frames later with no second event', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    emGraph();
    $events = emEvents();
    $store = emStoreDownAt('graph_complete', 'execution_terminal');
    $id = AgenticGraph::execute('em', new State, emOptions(StreamingMode::SSE))->id();
    expect($events->getArrayCopy())->toBe([['GraphExecutionCompleted', $id]])
        ->and(emMarker($id)[2])->toMatchArray(['frames' => true, 'event' => false]);

    emLater();
    $stillDown = emPass(); // the store is still down: the frames stay pending
    expect($stillDown)->toBe('Expired 0 execution(s).')->and(emMarker($id)[2])->toMatchArray(['frames' => true, 'event' => false]);

    $store->before = null;
    emLater();

    expect(emPass())->toBe("Expired 0 execution(s).\nRepaired 1 run end(s).")
        ->and(array_slice(emTypes((string) emRow($id)->stream_id), -2))->toBe(['graph_complete', 'execution_terminal'])
        ->and(emMarker($id))->toBe([null, null, null])
        ->and($events)->toHaveCount(1);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'store down'));
});

it('still fires the event in the pass whose frames fail', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $events = emEvents();
    $id = emCrashedCompletion();
    $store = emStoreDownAt('graph_complete');

    expect(emPass())->toBe("Expired 0 execution(s).\nRepaired 1 run end(s).")
        ->and($events->getArrayCopy())->toBe([['GraphExecutionCompleted', $id]])
        ->and(emMarker($id)[2])->toMatchArray(['frames' => true, 'event' => false]);

    $store->before = null;
    emLater();
    emPass();

    expect(array_slice(emTypes((string) emRow($id)->stream_id), -2))->toBe(['graph_complete', 'execution_terminal'])
        ->and(emMarker($id))->toBe([null, null, null])
        ->and($events)->toHaveCount(1);
});

it('adds only what the stored stream is missing', function (string $path, string $last, array $expected) {
    Carbon::setTestNow(now()->startOfSecond());
    $id = emCrashedPath($path, StreamingMode::SSE);
    $streamId = (string) emRow($id)->stream_id;
    $before = emTypes($streamId);
    $seq = (int) app(StreamStoreInterface::class)->lastSeq($streamId);
    $payload = $last === 'interrupted terminal' ? ['status' => 'interrupted'] : ['status' => 'completed'];
    $type = str_contains($last, 'terminal') ? 'execution_terminal' : $last;
    app(StreamStoreInterface::class)->append(new StreamEventImpl($streamId, $id, null, null, null, $type, $payload, $seq + 1, null, new DateTimeImmutable));

    emPass();

    expect(array_slice(emTypes($streamId), count($before) + 1))->toBe($expected)
        ->and(emMarker($id))->toBe([null, null, null]);
})->with([
    'graph_complete' => ['completion', 'graph_complete', ['execution_terminal']],
    'graph_failed' => ['run failure', 'graph_failed', ['execution_terminal']],
    'an interrupted terminal' => ['run failure', 'interrupted terminal', ['graph_failed', 'execution_terminal']],
    'a completed terminal' => ['completion', 'completed terminal', []],
]);

it('writes above the sequence floor when the store is empty', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $id = emCrashedCompletion();
    $floor = (int) emMarker($id)[2]['seq'];
    DB::table('stream_events')->delete();

    emPass();

    expect($floor)->toBeGreaterThan(0)
        ->and(app(StreamStoreInterface::class)->firstSeq((string) emRow($id)->stream_id))->toBe($floor + 1)
        ->and(app(StreamStoreInterface::class)->lastSeq((string) emRow($id)->stream_id))->toBe($floor + 2);
});

it('applies the run\'s event type filter to a repaired graph frame, and always writes the terminal', function () {
    Carbon::setTestNow(now()->startOfSecond());
    emGraph();
    emCrash(fn () => AgenticGraph::execute('em', new State, new ExecutionOptions(mode: ExecutionMode::SYNC, streaming: StreamingMode::SSE, eventTypeFilter: ['node_complete'])));

    emPass();

    expect(emTypes((string) emRow(emLastId())->stream_id))->toBe(['node_complete', 'execution_terminal']);
});

it('counts a rejected repair write as done when the end is stored after all', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $id = emCrashedCompletion();
    $inner = app(StreamStoreInterface::class);
    emHookStore(function (StreamEvent $e) use ($inner): void {
        if ($e->type() === 'execution_terminal') {
            $inner->append($e); // another writer got there, and this append is rejected
            throw new RuntimeException('duplicate id');
        }
    });

    emPass();

    expect(emMarker($id))->toBe([null, null, null]);
    Exceptions::assertNothingReported();
});

it('writes no more frames and fires nothing when the pass loses its lease', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $id = emCrashedCompletion();
    $before = emTypes((string) emRow($id)->stream_id);
    emHookStore(function (StreamEvent $e): void {
        if ($e->type() === 'graph_complete') {
            Carbon::setTestNow(now()->addSeconds(31));
            emStealLease($e->executionId());
        }
    });

    expect(emPass())->toBe('Expired 0 execution(s).')
        ->and(emTypes((string) emRow($id)->stream_id))->toBe([...$before, 'graph_complete'])
        ->and($events->getArrayCopy())->toBe([])
        ->and(emRow($id)->end_claim)->toBe(str_repeat('z', 32))
        ->and(emMarker($id)[2])->toMatchArray(['frames' => true, 'event' => true]);
});

it('leaves an end whose lease is active', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $run = emEndedNoFrames();
    RunEndMarker::reset();
    $before = emMarker($run['id']);

    expect(emPass())->toBe('Expired 0 execution(s).')
        ->and(emMarker($run['id']))->toBe($before)
        ->and(emTypes($run['stream_id']))->toBe([])
        ->and($events->getArrayCopy())->toBe([]);
});

it('gives one write and one event when two passes overlap', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $id = emCrashedCompletion();
    $second = null;
    DB::listen(function (QueryExecuted $q) use (&$second): void {
        // The whole second pass runs after the first one read its candidates.
        if ($second === null && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'end_pending_at')) {
            $second = false;
            $second = emPass();
        }
    });

    $first = emPass();

    expect($first)->toBe('Expired 0 execution(s).')
        ->and($second)->toBe("Expired 0 execution(s).\nRepaired 1 run end(s).")
        ->and(array_slice(emTypes((string) emRow($id)->stream_id), -2))->toBe(['graph_complete', 'execution_terminal'])
        ->and(array_count_values(emTypes((string) emRow($id)->stream_id))['graph_complete'])->toBe(1)
        ->and($events)->toHaveCount(1);
});

it('fires on a later pass an event whose claim query failed', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $events = emEvents();
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$broken): void {
        $set = str_starts_with($sql, 'update') ? (string) strstr($sql, ' where ', true) : '';
        if ($broken && str_contains($set, 'end_claim') && ! str_contains($set, 'status')) {
            throw new RuntimeException('database gone');
        }
    });
    emGraph();
    $id = AgenticGraph::execute('em', new State, emOptions(StreamingMode::SSE))->id();
    expect(emRow($id)->status)->toBe('completed')->and($events->getArrayCopy())->toBe([]);

    $broken = false;
    emLater();
    emPass();

    expect($events->getArrayCopy())->toBe([['GraphExecutionCompleted', $id]])
        ->and(emMarker($id))->toBe([null, null, null])
        ->and(array_count_values(emTypes((string) emRow($id)->stream_id))['execution_terminal'])->toBe(1);
});

it('gives a listener that throws on a replay no second call, and goes on to the next run', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $first = emCrashedCompletion();
    $second = emCrashedCompletion();
    $calls = new ArrayObject;
    Event::listen(GraphExecutionCompleted::class, function (GraphExecutionCompleted $e) use ($calls, $first): void {
        $calls[] = $e->executionId;
        if ($e->executionId === $first) {
            throw new RuntimeException('listener broke');
        }
    });

    $passes = [emPass()];
    emLater();
    $passes[] = emPass();

    expect($passes)->toBe(["Expired 0 execution(s).\nRepaired 2 run end(s).", 'Expired 0 execution(s).'])
        ->and($calls->getArrayCopy())->toEqualCanonicalizing([$first, $second])
        ->and(emMarker($first))->toBe([null, null, null]);
    Exceptions::assertReportedCount(1);
});

it('gives repairs their own --limit budget, and moves a failing end to the back', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $events = emEvents();
    $broken = emCrashedCompletion(StreamingMode::NONE);
    $healthy = emCrashedCompletion(StreamingMode::NONE);
    DB::table('agenticgraph_executions')->where('id', $broken)->update(['final_state' => '"not a state"']); // no event can be built
    $stale = emQueued(StreamingMode::NONE);
    emAge($stale['id']);

    $first = emPass(['--limit' => 1]); // the older end is the broken one
    expect($first)->toBe('Expired 1 execution(s).')
        ->and($events->getArrayCopy())->toBe([['GraphExecutionFailed', $stale['id']]]);

    emLater();

    expect(emPass(['--limit' => 1]))->toBe("Expired 0 execution(s).\nRepaired 1 run end(s).")
        ->and(emMarker($healthy))->toBe([null, null, null])
        ->and(emMarker($broken)[2])->toMatchArray(['event' => true]);
    Exceptions::assertReported(fn (TypeError $e) => true);
});

it('reports the error of one end and repairs the others in the same pass', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $broken = emCrashedCompletion(StreamingMode::NONE);
    $healthy = emCrashedCompletion(StreamingMode::NONE);
    DB::table('agenticgraph_executions')->where('id', $broken)->update(['final_state' => '"not a state"']);

    expect(emPass())->toBe("Expired 0 execution(s).\nRepaired 1 run end(s).")
        ->and(emMarker($healthy))->toBe([null, null, null]);
    Exceptions::assertReportedCount(1);
});

it('costs one query when there is nothing to repair', function () {
    app(ExecutionRepository::class)->hasEndMarker();
    $queries = emQueries();

    expect(emPass())->toBe('Expired 0 execution(s).')
        ->and(array_filter($queries->getArrayCopy(), fn (array $q): bool => str_contains($q['sql'], 'end_pending_at')))->toHaveCount(1);
});

// Age limits.

it('drops pending frames past the frames limit, and still replays the event', function (array $config, int $age, bool $frames) {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $id = emCrashedCompletion();
    foreach ($config as $key => $value) {
        config()->set($key, $value);
    }
    $before = emTypes((string) emRow($id)->stream_id);
    $data = emMarker($id)[2];
    DB::table('agenticgraph_executions')->where('id', $id)->update(['end_pending' => json_encode(['ended_at' => now()->getTimestamp() - $age] + $data)]);
    $logs = emLogs();

    emPass();

    expect(array_slice(emTypes((string) emRow($id)->stream_id), count($before)))->toBe($frames ? ['graph_complete', 'execution_terminal'] : [])
        ->and($events->getArrayCopy())->toBe([['GraphExecutionCompleted', $id]])
        ->and(emMarker($id))->toBe([null, null, null])
        ->and(emRepairLogs($logs, 'too old for its stream frames'))->toHaveCount($frames ? 0 : 1);
})->with([
    'database lifetime passed' => [['agenticgraph.streaming.retention.max_age_hours' => 1], 3601, false],
    'inside the database lifetime' => [['agenticgraph.streaming.retention.max_age_hours' => 1], 3599, true],
    'a database lifetime of 0 adds no limit' => [['agenticgraph.streaming.retention.max_age_hours' => 0], 7200, true],
    'the maximum age is the smaller limit' => [['agenticgraph.execution.end_repair_max_age' => 600, 'agenticgraph.streaming.retention.max_age_hours' => 1], 600, true],
]);

it('takes the frames limit from the Redis ttl', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $id = emCrashedCompletion();
    config()->set('agenticgraph.streaming.store.driver', 'redis');
    config()->set('agenticgraph.streaming.store.redis.ttl', 600);
    app()->instance(StreamStoreInterface::class, Mockery::mock(StreamStoreInterface::class)); // any call fails the test
    emLater(600);

    emPass();

    expect($events->getArrayCopy())->toBe([['GraphExecutionCompleted', $id]])->and(emMarker($id))->toBe([null, null, null]);
});

it('drops an end past the maximum age: nothing is written or fired, and one warning', function (?int $configured, int $age) {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEvents();
    $id = emCrashedCompletion();
    config()->set('agenticgraph.streaming.retention.max_age_hours', 0);
    if ($configured !== null) {
        config()->set('agenticgraph.execution.end_repair_max_age', $configured);
    } else {
        $execution = config('agenticgraph.execution'); // a published config file without the new key
        unset($execution['end_repair_max_age']);
        config()->set('agenticgraph.execution', $execution);
    }
    $before = emTypes((string) emRow($id)->stream_id);
    $data = emMarker($id)[2];
    DB::table('agenticgraph_executions')->where('id', $id)->update(['end_pending' => json_encode(['ended_at' => now()->getTimestamp() - $age] + $data)]);
    $logs = emLogs();

    $passes = [emPass()];
    emLater();
    $passes[] = emPass();

    expect($passes)->toBe(['Expired 0 execution(s).', 'Expired 0 execution(s).'])
        ->and(emTypes((string) emRow($id)->stream_id))->toBe($before)
        ->and($events->getArrayCopy())->toBe([])
        ->and(emMarker($id))->toBe([null, null, null])
        ->and(emRepairLogs($logs, 'too old to repair'))->toHaveCount(1);
})->with(['the default of one day' => [null, 86401], 'configured' => [3600, 3601], 'a minimum of 1 second' => [0, 2]]);

it('has the repair maximum age in the config file, next to the grace period, with a default of 86400', function () {
    $config = require __DIR__.'/../../config/agenticgraph.php';
    $keys = array_keys($config['execution']);

    expect($config['execution']['end_repair_max_age'] ?? null)->toBe(86400)
        ->and(array_search('end_repair_max_age', $keys, true))->toBe(array_search('end_repair_grace', $keys, true) + 1);
});

// What a listener sees on a replay.

it('replays a run failure with RecoveredRunEndException', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEventObjects();
    $id = emCrashedPath('run failure', StreamingMode::NONE);
    $span = emMarker($id)[2]['span'];

    emPass();

    $event = $events[0];
    $e = $event->exception;
    expect($e)->toBeInstanceOf(RecoveredRunEndException::class)
        ->and((new ReflectionClass($e))->isFinal())->toBeTrue()
        ->and($e)->toBeInstanceOf(RuntimeException::class)
        ->and([$e->executionId, $e->originalClass, $e->originalMessage])->toBe([$id, RuntimeException::class, 'node broke'])
        ->and([$e->getMessage(), $e->getCode(), $e->getPrevious()])->toBe(['node broke', 0, null])
        ->and([$event->graphName, $event->durationMs, $event->spanId, $event->reason])->toBe(['em', 0.0, $span, null])
        ->and($span)->toBeString()
        ->and($event->state::class)->toBe(State::class)
        ->and($event->state->toArray())->toBe(['boom' => true]); // the row has no state at the failure: the initial one
});

it('replays a completion with the row\'s state, duration and completion time', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $events = emEventObjects();
    $id = emCrashedCompletion(StreamingMode::NONE, ['in' => 1]);
    $span = emMarker($id)[2]['span'];
    $row = emRow($id);

    emPass();

    $event = $events[0];
    expect($event)->toBeInstanceOf(GraphExecutionCompleted::class)
        ->and($event->finalState::class)->toBe(State::class)
        ->and($event->finalState->toArray())->toBe(['in' => 1, 'done' => true])
        ->and($event->duration)->toBe((float) $row->duration)
        ->and($event->completedAt->format('Y-m-d H:i:s.u'))->toBe(substr((string) $row->completed_at, 0, 19).'.000000')
        ->and($event->statistics)->toBe([])
        ->and([$event->executionId, $event->graphName, $event->spanId])->toBe([$id, 'em', $span]);
});

it('replays a skip with the stored reason, after the run is marked as skipped', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $id = emCrashedPath('skip', StreamingMode::SSE);
    expect(app(ExecutionRepository::class)->endedBySkip($id))->toBeFalse();
    $seen = new ArrayObject;
    Event::listen(GraphExecutionSkipped::class, fn (GraphExecutionSkipped $e) => $seen[] = [$e->executionId, $e->graphName, $e->reason, app(ExecutionRepository::class)->endedForGood($e->executionId)]);

    emPass();

    expect($seen->getArrayCopy())->toBe([[$id, 'em', 'secret app reason', true]]);
});

it('replays an expiry with a rebuilt StaleExecutionException and its reason', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $run = emQueued();
    emAge($run['id']);
    emCrash(fn () => Artisan::call('agenticgraph:executions:expire'));
    $events = emEventObjects();

    emPass();

    $event = $events[0];
    expect($event->exception)->toBeInstanceOf(StaleExecutionException::class)
        ->and($event->exception->getMessage())->toBe((new StaleExecutionException($run['id'], 'stale_queued', 300))->getMessage())
        ->and([$event->exception->executionId, $event->exception->reason, $event->reason])->toBe([$run['id'], 'stale_queued', 'stale_queued'])
        ->and($event->spanId)->toBe($run['job']->rootSpanId);
});

it('replays an interrupt expiry: the failure, then InterruptExpired with the replay time', function (bool $listenerThrows) {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    $id = emCrashedPath('interrupt expiry', StreamingMode::NONE);
    $interrupt = InterruptRecord::query()->forExecution($id)->firstOrFail();
    $events = emEventObjects();
    if ($listenerThrows) {
        Event::listen(GraphExecutionFailed::class, fn () => throw new RuntimeException('listener broke'));
    }

    $started = new DateTimeImmutable;
    emPass();

    [$failed, $expired] = $events->getArrayCopy();
    expect($failed->exception)->toBeInstanceOf(InterruptExpiredException::class)
        ->and($failed->exception->interrupt->interruptId())->toBe($interrupt->interruptId())
        ->and($failed->reason)->toBe('interrupt_expired')
        ->and($expired)->toBeInstanceOf(InterruptExpired::class)
        ->and([$expired->interruptId, $expired->executionId, $expired->graphName, $expired->nodeName, $expired->checkpointId])
        ->toBe([$interrupt->interruptId(), $id, 'em-approval', 'step', $interrupt->checkpointId()])
        ->and($expired->expiresAt?->getTimestamp())->toBe($interrupt->expires_at->getTimestamp())
        ->and($expired->occurredAt)->toBeGreaterThanOrEqual($started)
        ->and($events)->toHaveCount(2)
        ->and(emMarker($id))->toBe([null, null, null]);
})->with(['listeners work' => false, 'the failure listener throws' => true]);

it('replays an interrupt expiry whose record is gone with RecoveredRunEndException, and no InterruptExpired', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $id = emCrashedPath('interrupt expiry', StreamingMode::NONE);
    InterruptRecord::query()->forExecution($id)->delete();
    $events = emEventObjects();

    emPass();

    expect($events)->toHaveCount(1)
        ->and($events[0]->exception)->toBeInstanceOf(RecoveredRunEndException::class)
        ->and($events[0]->exception->originalClass)->toBe(InterruptExpiredException::class)
        ->and($events[0]->reason)->toBe('interrupt_expired');
});

// The replay's trace segment.

/** Tracing on, with an exporter that keeps what it would send. */
function emTracing(): object
{
    config(['agenticgraph.tracing.enabled' => true, 'agenticgraph.tracing.endpoint' => 'https://api.example.com', 'agenticgraph.tracing.api_key' => 'test-key']);
    app()->forgetInstance('request');
    $exporter = new class extends PulseExporter
    {
        /** @var list<array<string, mixed>> */
        public array $sent = [];

        protected function send(array $payload): void
        {
            $this->sent[] = $payload;
        }
    };
    app()->instance(TracerExporter::class, $exporter);
    app()->instance(PulseExporter::class, $exporter);

    return $exporter;
}

it('replays a completion in a continued trace segment that ends when the run completed', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $id = emCrashedCompletion(StreamingMode::NONE);
    $span = emMarker($id)[2]['span'];
    DB::table('agenticgraph_executions')->where('id', $id)->update(['duration' => 2.5]);
    $completedAt = new DateTimeImmutable((string) emRow($id)->completed_at);
    $exporter = emTracing();
    emLater(600);

    emPass();

    expect($exporter->sent)->toHaveCount(1);
    $payload = $exporter->sent[0];
    $root = collect($payload['spans'])->firstWhere('id', $span);
    expect($payload['segment']['kind'])->toBe('continued')
        ->and($payload['segment']['started_at'])->toBe(TraceTime::format(TraceTime::addMs($completedAt, -2500)))
        ->and($payload['segment']['ended_at'])->toBe(TraceTime::format($completedAt))
        ->and([$root['started_at'], $root['ended_at'], $root['duration_ms']])
        ->toBe([$payload['segment']['started_at'], $payload['segment']['ended_at'], 2500.0]);
});

it('replays a failure in a segment opened at the replay, with a root span of almost no duration', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $id = emCrashedPath('run failure', StreamingMode::NONE);
    $span = emMarker($id)[2]['span'];
    $exporter = emTracing();
    $started = TraceTime::now();

    emPass();

    expect($exporter->sent)->toHaveCount(1);
    $root = collect($exporter->sent[0]['spans'])->firstWhere('id', $span);
    expect($exporter->sent[0]['segment']['kind'])->toBe('continued')
        ->and(TraceTime::parse($exporter->sent[0]['segment']['started_at']))->toBeGreaterThanOrEqual($started)
        ->and($root['status'])->toBe('failed')
        ->and($root['duration_ms'])->toBeLessThan(1000.0);
});

it('flushes the replay segment when a listener throws', function () {
    Carbon::setTestNow(now()->startOfSecond());
    Exceptions::fake();
    emCrashedPath('skip', StreamingMode::NONE);
    $exporter = emTracing();
    Event::listen(GraphExecutionSkipped::class, fn () => throw new RuntimeException('listener broke'));

    emPass();

    expect($exporter->sent)->toHaveCount(1)->and($exporter->sent[0]['segment']['kind'])->toBe('continued');
});

// An app that has not migrated.

it('warns on every pass of an app that has not migrated, and logs the warning once a day', function () {
    emUnmigrate();
    $logs = emLogs();
    $queries = emQueries();

    $passes = [emPass(), emPass()];

    expect($passes[0])->toContain('Expired 0 execution(s).')->toContain('end marker migration')
        ->and($passes[1])->toBe($passes[0])
        ->and(emRepairLogs($logs, 'end marker migration'))->toHaveCount(1)
        ->and(emSchemaChecks($queries))->toHaveCount(1);

    Carbon::setTestNow(now()->addDay()->addSecond());
    emPass();

    expect(emRepairLogs($logs, 'end marker migration'))->toHaveCount(2);
});

// Queued listeners of run ends and of failure events, with zend.exception_ignore_args=Off: the trace of an exception then
// holds the arguments of every frame, closures too, and PHP cannot serialize a closure.

/** A queued listener, as an app writes one: what it gets went through the queue payload. */
class EmQueuedListener implements ShouldQueue
{
    public string $connection = 'database';

    public string $queue = 'listeners';

    /** @var list<object> */
    public static array $received = [];

    public function handle(object $event): void
    {
        self::$received[] = $event;
    }
}

/** Throws an error whose trace surely holds a closure. */
class EmClosureTraceNode extends EmNode
{
    public static string $message = 'node broke';

    public function execute(StateContract $state): StateContract
    {
        self::$lastRun = app(ExecutionContext::class)->executionId;

        throw (fn (Closure $argument): RuntimeException => new RuntimeException(self::$message, 7))(fn () => null);
    }
}

/** A model call that the test makes fail. */
class EmLlmProbeNode extends PrismNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state;
    }

    public function call(): mixed
    {
        return $this->llm()->prompt('hi')->text();
    }
}

/**
 * A database queue for EmQueuedListener, behind a sync listener of $event.
 *
 * @return array{sync: ArrayObject<int, object>, errors: ArrayObject<int, string>}
 */
function emListenerQueue(string $event): array
{
    config()->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
    config()->set('queue.failed.driver', 'null');
    Schema::create('jobs', function (Blueprint $t) {
        $t->id();
        $t->string('queue')->index();
        $t->longText('payload');
        $t->unsignedTinyInteger('attempts');
        $t->unsignedInteger('reserved_at')->nullable();
        $t->unsignedInteger('available_at');
        $t->unsignedInteger('created_at');
    });
    EmQueuedListener::$received = [];
    $sync = new ArrayObject;
    Event::listen($event, fn (object $e) => $sync[] = $e); // first: Laravel stops at the first listener that throws
    Event::listen($event, EmQueuedListener::class);
    $errors = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $e) use ($errors): void {
        if ($e->message === 'AgenticGraph: run-ending event listener failed') {
            $errors[] = $e->context['message'];
        }
    });
    Exceptions::fake();
    Carbon::setTestNow(now()->startOfSecond());

    return ['sync' => $sync, 'errors' => $errors];
}

function emWorkListeners(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'listeners', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 2048]);
}

/**
 * Registers a sync listener, then the queued one, ends a run on $path (live, or crashed and then replayed by the repair
 * pass), and works the listener queue.
 *
 * @return array{sync: list<object>, queued: list<object>, errors: list<string>}
 */
function emListen(string $event, string $path, bool $replayed): array
{
    ['sync' => $sync, 'errors' => $errors] = emListenerQueue($event);
    $bus = Bus::getFacadeRoot();

    $end = match ($path) {
        'run failure' => function (): void {
            emGraph('em-closure', EmClosureTraceNode::class);
            rescue(fn () => AgenticGraph::execute('em-closure', new State, emOptions()), report: false);
        },
        'job failed()' => (function (): Closure {
            $run = emQueued();

            return fn () => $run['job']->failed((fn (Closure $argument) => new RuntimeException('worker gave up'))(fn () => null));
        })(),
        'batch failure' => (function (): Closure {
            $run = emQueued(StreamingMode::NONE);
            $batch = Mockery::mock(Batch::class);
            $batch->id = 'batch-1';

            return fn () => app(ParallelExecutionCoordinator::class)->handleBatchFailure($batch, $run['id'], (fn (Closure $argument) => new RuntimeException('branch broke'))(fn () => null), 'em', 'span-1');
        })(),
        'stale expiry' => (function (): Closure {
            emAge(emQueued()['id']);

            return fn () => Artisan::call('agenticgraph:executions:expire');
        })(),
        'interrupt expiry' => (function (): Closure {
            emExpiredInterrupt(StreamingMode::SSE);

            return fn () => Artisan::call('agenticgraph:interrupt:expire');
        })(),
    };
    if ($replayed) {
        emCrash($end);
        expect($sync->count())->toBe(0);
        emPass();
    } else {
        $end();
    }
    Bus::swap($bus); // emQueued() fakes the bus, and the worker runs a queued listener through it
    emWorkListeners();

    return ['sync' => $sync->getArrayCopy(), 'queued' => EmQueuedListener::$received, 'errors' => $errors->getArrayCopy()];
}

describe('queued listeners, with zend.exception_ignore_args=Off', function () {
    beforeEach(function () {
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        EmClosureTraceNode::$message = 'node broke';
    });
    afterEach(fn () => ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs));

    it('gives a queued GraphExecutionFailed listener a snapshot, and a sync listener the original', function (string $path, string $class, bool $replayed) {
        ['sync' => $sync, 'queued' => $queued, 'errors' => $errors] = emListen(GraphExecutionFailed::class, $path, $replayed);

        expect($sync)->toHaveCount(1);
        $original = $sync[0]->exception;
        $replacedByReplay = $replayed && $original instanceof RecoveredRunEndException;
        expect($original::class)->toBe($replayed && ! str_contains($path, 'expiry') ? RecoveredRunEndException::class : $class)
            ->and(fn () => serialize($original))->toThrow(Exception::class, 'is not allowed') // a closure, or a PDO handle met first
            ->and($errors)->toBe([])
            ->and($queued)->toHaveCount(1);

        $snapshot = $queued[0]->exception;
        expect($snapshot)->toBeInstanceOf(ExceptionSnapshot::class)
            ->and($snapshot->class)->toBe($original::class)
            ->and($snapshot->originalClass)->toBe($replacedByReplay ? $original->originalClass : $class)
            ->and([$snapshot->getMessage(), $snapshot->getCode(), $snapshot->getFile(), $snapshot->getLine()])
            ->toBe([$original->getMessage(), $original->getCode(), $original->getFile(), $original->getLine()])
            ->and($snapshot->getTrace())->toBe([])
            ->and($snapshot->getPrevious())->toBeNull()
            ->and([$queued[0]->executionId, $queued[0]->graphName, $queued[0]->durationMs, $queued[0]->spanId, $queued[0]->reason, $queued[0]->state->toArray()])
            ->toBe([$sync[0]->executionId, $sync[0]->graphName, $sync[0]->durationMs, $sync[0]->spanId, $sync[0]->reason, $sync[0]->state->toArray()]);
    })->with([
        'run failure' => ['run failure', RuntimeException::class],
        'job failed()' => ['job failed()', RuntimeException::class],
        'batch failure' => ['batch failure', RuntimeException::class],
        'stale expiry' => ['stale expiry', StaleExecutionException::class],
        'interrupt expiry' => ['interrupt expiry', InterruptExpiredException::class],
    ])->with(['live' => false, 'replayed' => true]);

    it('queues GraphExecutionFailed when the error message has invalid UTF-8', function () {
        EmClosureTraceNode::$message = "bad \xB1 byte";

        ['queued' => $queued, 'errors' => $errors] = emListen(GraphExecutionFailed::class, 'run failure', false);

        expect($errors)->toBe([])->and($queued)->toHaveCount(1)
            ->and($queued[0]->exception->getMessage())->toBe(mb_scrub("bad \xB1 byte", 'UTF-8'));
    });

    it('keeps the class names when a queued listener serializes the event again', function () {
        $event = new GraphExecutionFailed('id', 'em', new State, new PDOException('no table'), 1.0);
        (new ReflectionProperty(Exception::class, 'code'))->setValue($event->exception, '42S02'); // as PDO sets it

        $twice = unserialize(serialize(unserialize(serialize($event))));

        expect([$twice->exception->class, $twice->exception->originalClass, $twice->exception->getCode()])
            ->toBe([PDOException::class, PDOException::class, '42S02']);
    });

    it('gives a queued NodeExecutionFailed listener a snapshot, and keeps the node error', function (string $message) {
        EmClosureTraceNode::$message = $message;
        ['sync' => $sync, 'errors' => $errors] = emListenerQueue(NodeExecutionFailed::class);
        emGraph('em-closure', EmClosureTraceNode::class);

        $thrown = null;
        try {
            AgenticGraph::execute('em-closure', new State, emOptions());
        } catch (Throwable $e) {
            $thrown = $e;
        }
        emWorkListeners();

        expect([$thrown?->getMessage(), $thrown !== null ? $thrown::class : null])->toBe([$message, RuntimeException::class])
            ->and($sync->count())->toBeGreaterThan(0)
            ->and(EmQueuedListener::$received)->toHaveCount($sync->count());

        foreach (EmQueuedListener::$received as $i => $queued) {
            $original = $sync[$i]->exception;
            expect(fn () => serialize($original))->toThrow(Exception::class, 'is not allowed')
                ->and($queued->exception)->toBeInstanceOf(ExceptionSnapshot::class)
                ->and([$queued->exception->class, $queued->exception->originalClass, $queued->exception->getMessage(), $queued->exception->getCode(), $queued->exception->getFile(), $queued->exception->getLine()])
                ->toBe([RuntimeException::class, RuntimeException::class, mb_scrub($message, 'UTF-8'), 7, $original->getFile(), $original->getLine()])
                ->and($queued->exception->getTrace())->toBe([])
                ->and([$queued->executionId, $queued->spanId, $queued->nodeName, $queued->durationMs, $queued->retryAttempt, $queued->willRetry, $queued->nodeType, $queued->attemptOf, $queued->stage, $queued->parentSpanId, $queued->state->toArray()])
                ->toBe([$sync[$i]->executionId, $sync[$i]->spanId, $sync[$i]->nodeName, $sync[$i]->durationMs, $sync[$i]->retryAttempt, $sync[$i]->willRetry, $sync[$i]->nodeType, $sync[$i]->attemptOf, $sync[$i]->stage, $sync[$i]->parentSpanId, $sync[$i]->state->toArray()])
                ->and($queued->startedAt)->toEqual($sync[$i]->startedAt);
        }
        expect($errors->getArrayCopy())->toBe([]);
    })->with(['a closure in the trace' => 'node broke', 'invalid UTF-8 in the message' => "bad \xB1 byte"]);

    it('gives a queued LlmCallFailed listener a snapshot, and keeps the provider error', function (string $message) {
        ['sync' => $sync] = emListenerQueue(LlmCallFailed::class);
        Http::fake(function () use ($message): never {
            throw (fn (Closure $argument): PrismException => new PrismException($message))(fn () => null);
        });

        $thrown = null;
        try {
            (new EmLlmProbeNode)->call();
        } catch (Throwable $e) {
            $thrown = $e;
        }
        emWorkListeners();

        expect($sync->count())->toBe(1)
            ->and($thrown?->getMessage())->toBe($sync[0]->exception->getMessage())
            ->and($thrown)->toBe($sync[0]->exception)
            ->and(fn () => serialize($thrown))->toThrow(Exception::class, 'is not allowed')
            ->and(EmQueuedListener::$received)->toHaveCount(1);

        $queued = EmQueuedListener::$received[0];
        expect($queued->exception)->toBeInstanceOf(ExceptionSnapshot::class)
            ->and([$queued->exception->class, $queued->exception->originalClass, $queued->exception->getMessage(), $queued->exception->getFile(), $queued->exception->getLine()])
            ->toBe([$thrown::class, $thrown::class, mb_scrub($thrown->getMessage(), 'UTF-8'), $thrown->getFile(), $thrown->getLine()])
            ->and($queued->exception->getTrace())->toBe([]);
        // Every other property, also after a queued listener serializes the event again.
        $others = fn (object $event): array => array_diff_key(get_object_vars($event), ['exception' => true]);
        expect($others($queued))->toEqual($others($sync[0]))
            ->and($others(unserialize(serialize($queued))))->toEqual($others($sync[0]));
    })->with(['a closure in the trace' => 'provider down', 'invalid UTF-8 in the message' => "provider \xB1 down"]);

    it('queues an event with invalid UTF-8 in its error text', function (string $event, Closure $make, string $property) {
        ['sync' => $sync] = emListenerQueue($event);

        event($make("bad \xB1 byte"));
        emWorkListeners();

        expect(EmQueuedListener::$received)->toHaveCount(1)
            ->and([EmQueuedListener::$received[0]->$property, $sync[0]->$property])
            ->toBe(array_fill(0, 2, mb_scrub("bad \xB1 byte", 'UTF-8')))
            ->and($make(null)->$property)->toBeNull();
    })->with([
        'ToolCallCaptured' => [ToolCallCaptured::class, fn (?string $text) => new ToolCallCaptured('id', null, 'search', null, 'local', null, null, 1.0, new DateTimeImmutable, status: 'failed', errorType: 'tool_error', errorMessage: $text), 'errorMessage'],
        'RouteFellBack' => [RouteFellBack::class, fn (?string $text) => new RouteFellBack('Router', 'default', 'routing_failed', $text), 'error'],
    ]);

    // A guard, which passes without the fix too: this event carries no exception.
    it('gives a queued InterruptExpired listener the event', function (bool $replayed) {
        ['sync' => $sync, 'queued' => $queued, 'errors' => $errors] = emListen(InterruptExpired::class, 'interrupt expiry', $replayed);

        expect($errors)->toBe([])->and($sync)->toHaveCount(1)->and($queued)->toEqual($sync);
    })->with(['live' => false, 'replayed' => true]);
});
