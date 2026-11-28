<?php

use Illuminate\Bus\Batch;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\GraphExecutionCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\GraphExecutionSkipped;
use Shahzad\AgenticGraph\Events\InterruptExpired;
use Shahzad\AgenticGraph\Exceptions\InterruptExpiredException;
use Shahzad\AgenticGraph\Exceptions\QueuedRunSkippedException;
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
