<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph;

use Illuminate\Http\Request;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Exceptions\InterruptExpiredException;
use Shahzad\AgenticGraph\Exceptions\InterruptPersistenceDisabledException;
use Shahzad\AgenticGraph\Execution\CheckpointManager;
use Shahzad\AgenticGraph\Execution\ExecutionHandle;
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\ExecutionStatus;
use Shahzad\AgenticGraph\Execution\ExecutionStatusResolver;
use Shahzad\AgenticGraph\Execution\ExecutionStore;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\InterruptRecord;
use Shahzad\AgenticGraph\Execution\InterruptStatus;
use Shahzad\AgenticGraph\Execution\ResumeResult;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Graph\Graph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\Threads\ThreadStore;

class AgenticGraph
{
    public const STREAM_AUTHORIZER = 'agenticgraph.streams.authorizer';

    public const QUEUED_RUN_SKIPPER = 'agenticgraph.queued_runs.skipper';

    /**
     * Adds an app check to the three stream routes. It runs after the stream token check, never instead of it, and
     * returns false to deny (403 `stream_forbidden`). Null removes it.
     *
     * @param  (\Closure(Request, string, ?string): bool)|null  $callback
     */
    public function authorizeStreamsUsing(?\Closure $callback): void
    {
        app()->instance(self::STREAM_AUTHORIZER, $callback);
    }

    /**
     * Asks the app before a queued job runs: all four graph jobs call it after they know the run exists and has not
     * ended. Null runs the job; a string is the reason to skip it, and the run ends as failed with ended_by=skip. Any
     * other value throws. If the callback throws, the job fails as usual. It runs on the worker, with no request or
     * tenant bound. Null removes it.
     *
     * @param  (\Closure(StateContract, string, string): ?string)|null  $callback  state, graph name, execution id
     */
    public function skipQueuedRunsUsing(?\Closure $callback): void
    {
        app()->instance(self::QUEUED_RUN_SKIPPER, $callback);
    }

    public function registry(): GraphRegistry
    {
        return app(GraphRegistry::class);
    }

    /**
     * Read and delete conversation threads outside a run: get($id) and forget($id). put($id, $schema, $state) writes one, for tests.
     */
    public function threads(): ThreadStore
    {
        return app(ThreadStore::class);
    }

    public function executor(): GraphExecutor
    {
        return app(GraphExecutor::class);
    }

    public function create(string $name): GraphBuilder
    {
        return GraphBuilder::create($name);
    }

    public function register(string $name, Graph $graph): void
    {
        app(GraphRegistry::class)->register($name, $graph);
    }

    public function get(string $name): ?Graph
    {
        return app(GraphRegistry::class)->get($name);
    }

    public function execute(string $name, StateContract $state, ExecutionOptions $options = new ExecutionOptions): ExecutionHandle
    {
        $graph = $this->registry()->getOrBuild($name);

        if ($graph === null) {
            throw new \RuntimeException(
                "Graph '{$name}' not found in registry or config. ".
                "Please register the graph manually or add it to config/agenticgraph.php 'graphs' array."
            );
        }

        return $this->executor()->executeWithOptions($graph, $state, $options);
    }

    /**
     * @param  string|null  $thread  the conversation thread to load and save, for a graph that has GraphBuilder::thread().
     *                               The app must check that the visitor owns it: the core never takes an id from HTTP.
     */
    public function run(string $name, StateContract $state, ?string $thread = null): ExecutionHandle
    {
        return $this->execute($name, $state, new ExecutionOptions(
            mode: ExecutionMode::SYNC,
            streaming: StreamingMode::NONE,
            thread: $thread,
        ));
    }

    /**
     * @param  string|null  $thread  as for run(). The id and the graph are checked now; the thread is read when the job starts.
     */
    public function dispatch(string $name, StateContract $state, ?string $thread = null): ExecutionHandle
    {
        return $this->execute($name, $state, new ExecutionOptions(
            mode: ExecutionMode::ASYNC,
            streaming: StreamingMode::NONE,
            thread: $thread,
        ));
    }

    /**
     * @param  list<string>|null  $nodes
     * @param  list<string>|null  $events
     * @param  string|null  $thread  as for run(). With $inline false the thread is read when the job starts.
     */
    public function stream(
        string $name,
        StateContract $state,
        ?array $nodes = null,
        ?array $events = null,
        bool $inline = false,
        ?string $thread = null,
    ): ExecutionHandle {
        $options = new ExecutionOptions(
            mode: $inline ? ExecutionMode::SYNC : ExecutionMode::ASYNC,
            streaming: $inline ? StreamingMode::ITERATOR : StreamingMode::SSE,
            thread: $thread,
        );

        if ($nodes !== null) {
            $options = $options->withNodeFilter($nodes);
        }
        if ($events !== null) {
            $options = $options->withEventTypeFilter($events);
        }

        return $this->execute($name, $state, $options);
    }

    /**
     * @param  list<string>|null  $nodes
     * @param  list<string>|null  $events
     * @param  string|null  $thread  as for run(). With $async true the thread is read when the job starts.
     */
    public function broadcast(
        string $name,
        StateContract $state,
        ?array $nodes = null,
        ?array $events = null,
        bool $async = true,
        ?string $thread = null,
    ): ExecutionHandle {
        $options = new ExecutionOptions(
            mode: $async ? ExecutionMode::ASYNC : ExecutionMode::SYNC,
            streaming: StreamingMode::BROADCAST,
            thread: $thread,
        );

        if ($nodes !== null) {
            $options = $options->withNodeFilter($nodes);
        }
        if ($events !== null) {
            $options = $options->withEventTypeFilter($events);
        }

        return $this->execute($name, $state, $options);
    }

    public function getExecution(string $executionId): ExecutionHandle
    {
        $store = app(ExecutionStore::class);
        $resolver = app(ExecutionStatusResolver::class);
        $checkpoints = app(CheckpointManager::class);
        $record = $store->get($executionId);
        $options = $record->executionOptions ?? new ExecutionOptions;

        return new ExecutionHandle(
            executionId: $executionId,
            options: $options,
            executor: $this->executor(),
            store: $store,
            resolver: $resolver,
            checkpoints: $checkpoints,
            status: $record?->status,
            streamId: $record?->streamId,
        );
    }

    public function resume(string $executionId, mixed $humanInput): ResumeResult
    {
        if (! (bool) config('agenticgraph.interrupts.persistence_enabled', true)) {
            throw new InterruptPersistenceDisabledException;
        }

        $handle = $this->getExecution($executionId)->refresh();
        $streamId = $this->resolveResumeStreamId($executionId);

        $pending = $handle->pendingInterrupt();

        if ($pending === null) {
            $latest = InterruptRecord::query()->forExecution($executionId)->latest('id')->first();
            if ($latest?->status() === 'expired') {
                return $this->expiredResult($handle, $latest, $streamId);
            }

            $resolved = InterruptRecord::query()
                ->forExecution($executionId)
                ->resolved()
                ->latest('id')
                ->first();
            if ($resolved) {
                $metadata = $resolved->metadata();
                $candidate = $metadata['stream_id'] ?? null;
                if (is_string($candidate) && $candidate !== '') {
                    $streamId = $candidate;
                }
            }

            return new ResumeResult(
                handle: $handle,
                interrupt: $resolved,
                alreadyResolved: $resolved !== null,
                streamId: $streamId
            );
        }

        try {
            $resumed = $handle->resume($humanInput);
        } catch (InterruptExpiredException $e) {
            // Expired between the lookup above and the claim.
            return $this->expiredResult($handle->refresh(), $e->interrupt, $streamId);
        }

        $interrupt = InterruptRecord::query()
            ->forExecution($executionId)
            ->whereIn('status', ['pending', 'resolving'])
            ->latest('id')
            ->first();

        return new ResumeResult(
            handle: $resumed,
            interrupt: $interrupt ?? $pending,
            alreadyResolved: false,
            streamId: $streamId ?? $resumed->streamId()
        );
    }

    private function expiredResult(ExecutionHandle $handle, InterruptRecord $interrupt, ?string $streamId): ResumeResult
    {
        return new ResumeResult(handle: $handle, interrupt: $interrupt, alreadyResolved: false, streamId: $streamId, expired: true);
    }

    private function resolveResumeStreamId(string $executionId): ?string
    {
        $record = app(ExecutionStore::class)->get($executionId);
        $streamId = $record?->streamId;
        $interrupt = InterruptRecord::query()
            ->forExecution($executionId)
            ->pending()
            ->latest('id')
            ->first();

        if ($interrupt) {
            $metadata = $interrupt->metadata();
            $candidate = $metadata['stream_id'] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $streamId = $candidate;
            }
        }

        return $streamId;
    }

    public function interruptDetails(string $executionId): InterruptStatus
    {
        $handle = $this->getExecution($executionId)->refresh();
        $interrupt = $handle->pendingInterrupt();
        $status = $handle->status();

        if ($interrupt) {
            $status = ExecutionStatus::INTERRUPTED;
        }

        return new InterruptStatus(
            status: $status,
            interrupt: $interrupt,
            streamId: $handle->streamId(),
            latestState: $handle->latestState()
        );
    }

    /**
     * Get or build a graph by name (auto-builds from config if not cached).
     *
     * @param  string  $name  The graph name
     * @return Graph|null The graph instance, or null if not found
     */
    public function getOrBuild(string $name): ?Graph
    {
        return $this->registry()->getOrBuild($name);
    }
}
