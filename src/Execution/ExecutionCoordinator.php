<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Execution;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;
use Shahzad\AgenticGraph\Contracts\InterruptServiceInterface;
use Shahzad\AgenticGraph\Contracts\NodeInterface;
use Shahzad\AgenticGraph\Contracts\ParallelExecutorInterface;
use Shahzad\AgenticGraph\Contracts\RouterResolverInterface;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\CycleCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\GraphExecutionStarted;
use Shahzad\AgenticGraph\Events\NodeExecutionCompleted;
use Shahzad\AgenticGraph\Events\NodeExecutionStarted;
use Shahzad\AgenticGraph\Exceptions\ExecutionEndedException;
use Shahzad\AgenticGraph\Graph\Graph;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\Jobs\ExecuteGraphJob;
use Shahzad\AgenticGraph\Middleware\LoggingMiddleware;
use Shahzad\AgenticGraph\Middleware\TimingMiddleware;
use Shahzad\AgenticGraph\Middleware\ValidationMiddleware;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\AsyncStreamCoordinator;
use Shahzad\AgenticGraph\Streaming\StreamContext;
use Shahzad\AgenticGraph\Streaming\StreamHandle;
use Shahzad\AgenticGraph\Streaming\StreamingExecutionCoordinator;
use Shahzad\AgenticGraph\Streaming\StreamOptions;
use Shahzad\AgenticGraph\Streaming\StreamResumePayload;
use Shahzad\AgenticGraph\Threads\ThreadSession;
use Shahzad\AgenticGraph\Tracing\Instrumentation\HttpClientInstrumentation;
use Shahzad\AgenticGraph\Tracing\TraceContext;
use Shahzad\AgenticGraph\Tracing\TraceTime;

class ExecutionCoordinator
{
    /**
     * @var array<int, class-string|object>
     */
    private array $globalMiddleware;

    private LoopGuard $loopGuard;

    public function __construct(
        private readonly Dispatcher $events,
        private readonly CacheManager $cache,
        private readonly LoggerInterface $logger,
        private readonly ExecutionRepository $repo,
        private readonly RouterResolverInterface $routerResolver,
        private readonly ParallelExecutorInterface $parallelExecutor,
        private readonly StreamingExecutionCoordinator $streamingCoordinator,
        private readonly AsyncStreamCoordinator $asyncStreamCoordinator,
        private readonly ?HttpClientInstrumentation $httpClientInstrumentation,
        private readonly InterruptServiceInterface $interrupts,
        private readonly ExecutionContextManager $contextManager,
        private readonly GraphRegistry $graphRegistry,
        private readonly ExecutionStore $store,
        private readonly ExecutionStatusResolver $statusResolver,
        private readonly CheckpointManager $checkpoints,
        private readonly Container $container
    ) {
        $this->globalMiddleware = config('agenticgraph.middleware.global', [
            LoggingMiddleware::class,
            TimingMiddleware::class,
            ValidationMiddleware::class,
        ]);
        $loopConfig = config('agenticgraph.execution.loop', []);
        $this->loopGuard = new LoopGuard(
            maxGlobalIterations: $loopConfig['max_iterations'] ?? 1000,
            maxCycleIterations: $loopConfig['max_cycle_iterations'] ?? null,
            timeoutSeconds: $loopConfig['timeout_seconds'] ?? null,
            enabled: $loopConfig['enabled'] ?? false,
        );
    }

    public static function fromContainer(
        ?Dispatcher $events = null,
        ?CacheManager $cache = null,
        ?LoggerInterface $logger = null,
        ?ExecutionRepository $repo = null,
        ?RouterResolverInterface $routerResolver = null,
        ?ParallelExecutorInterface $parallelExecutor = null,
        ?StreamingExecutionCoordinator $streamingCoordinator = null,
        ?AsyncStreamCoordinator $asyncStreamCoordinator = null,
        ?HttpClientInstrumentation $httpClientInstrumentation = null,
        ?InterruptServiceInterface $interrupts = null,
        ?ExecutionContextManager $contextManager = null
    ): self {
        $container = app();
        $router = $routerResolver
            ?? ($container->bound(RouterResolverInterface::class)
                ? $container->make(RouterResolverInterface::class)
                : new RoutingEngine($container));

        return new self(
            events: $events ?? $container->make(Dispatcher::class),
            cache: $cache ?? $container->make(CacheManager::class),
            logger: $logger ?? $container->make(LoggerInterface::class),
            repo: $repo ?? $container->make(ExecutionRepository::class),
            routerResolver: $router,
            parallelExecutor: $parallelExecutor ?? $container->make(ParallelExecutorInterface::class),
            streamingCoordinator: $streamingCoordinator ?? $container->make(StreamingExecutionCoordinator::class),
            asyncStreamCoordinator: $asyncStreamCoordinator ?? $container->make(AsyncStreamCoordinator::class),
            httpClientInstrumentation: $httpClientInstrumentation
                ?? ($container->bound(HttpClientInstrumentation::class) ? $container->make(HttpClientInstrumentation::class) : null),
            interrupts: $interrupts ?? $container->make(InterruptServiceInterface::class),
            contextManager: $contextManager ?? $container->make(ExecutionContextManager::class),
            graphRegistry: $container->make(GraphRegistry::class),
            store: $container->make(ExecutionStore::class),
            statusResolver: $container->make(ExecutionStatusResolver::class),
            checkpoints: $container->make(CheckpointManager::class),
            container: $container
        );
    }

    public function setDelegate(ExecutionLoopDelegate $delegate): void
    {
        $this->streamingCoordinator->setDelegate($delegate);
    }

    public function execute(
        Graph $graph,
        StateContract $state,
        ExecutionOptions $options = new ExecutionOptions,
        bool $useBatch = false,
        ?string $executionId = null
    ): StateContract {
        $state->validate();
        $state = ThreadSession::open($graph, $state, $options->thread); // before any row is written

        $executionId = ExecutionId::resolve($executionId);
        // The scope takes over a trace the caller has bound, and its exit forgets it.
        $callerTrace = $this->container->bound(TraceContext::class) ? $this->container->make(TraceContext::class) : null;
        $scope = $this->enterScope($executionId, $graph, $options);
        $traceContext = $scope->traceContext;
        $executionContext = $scope->context;

        try {
            if (! $this->repo->get($executionId)) {
                $this->repo->queued($executionId, $graph->name, State::toStoragePayload($state), null, $options);
            }
            if (! $this->repo->started($executionId, $graph->name, State::toStoragePayload($state), null, $options)) {
                throw new ExecutionEndedException($executionId); // Ended elsewhere: write nothing.
            }
            $rootSpanId = $traceContext->getRootSpanId();
            $executionStartTime = microtime(true);
            $executionStartDt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $executionStartTime)) ?: new \DateTimeImmutable;
        } catch (\Throwable $e) {
            $this->contextManager->exitWithException($scope, $e);
            if ($callerTrace !== null) {
                $this->container->instance(TraceContext::class, $callerTrace);
            }

            throw $e;
        }
        $current = $graph->entryPoint;
        $start = $executionStartTime;
        $interrupted = false;
        $exitState = null;
        $failure = null;
        $completionError = null;
        $startDispatched = false;

        try {
            // The row is running now, so a start listener that throws ends the run as failed.
            $this->events->dispatch(new GraphExecutionStarted($executionId, $graph->name, $state, $executionStartDt, $rootSpanId));
            $startDispatched = true;

            while (true) {
                $lockTimeout = (int) config('agenticgraph.lock.timeout', 10);
                $lockBlockTimeout = (int) config('agenticgraph.lock.block_timeout', 5);
                $lock = $this->cache->lock('agenticgraph:execution:'.$executionId, $lockTimeout);
                try {
                    if (! $lock->block($lockBlockTimeout)) {
                        throw new \RuntimeException(
                            "Failed to acquire lock for execution {$executionId} after {$lockBlockTimeout} seconds. ".
                            'Another process may be holding the lock.'
                        );
                    }

                    ExecutionRepository::stopIfDeletedQueuedRun($executionId);
                    $executionContext = $this->enterNode($graph, $executionId, $current, $executionContext, $traceContext);

                    $node = $graph->getNode($current);
                    if ($options->interrupts && $this->shouldInterrupt($node, $state)) {
                        $state = $this->handleInterrupt($executionId, $graph->name, $current, $state);
                        $interrupted = true;
                        $lock->release();
                        break;
                    }

                    $nodeResult = $this->executeNode($graph, $executionId, $current, $state);
                    $state = $nodeResult['state'];
                    $spanId = $nodeResult['spanId'];
                    $this->checkpoint($graph, $executionId, $current, $state, $executionContext);

                    $this->events->dispatch(new NodeExecutionCompleted(
                        $executionId,
                        $current,
                        $nodeResult['inputState'],
                        $state,
                        $nodeResult['duration'],
                        ['node_type' => $nodeResult['node']::class, 'attempt' => $nodeResult['attempt'], 'attempt_of' => $nodeResult['attemptOf'], ...$nodeResult['metadata']],
                        $spanId,
                        $nodeResult['startedAt'],
                        $nodeResult['parentSpanId'] ?? null
                    ));

                    if (in_array($current, $graph->exitPoints, true)) {
                        $traceContext->endSpan();
                        break;
                    }
                    $next = $this->determineNext($graph, $current, $state);
                    if ($next === null) {
                        $traceContext->endSpan();
                        break;
                    }
                    if (is_array($next)) {
                        if ((bool) config('agenticgraph.logging.enabled', true)) {
                            $this->logger->debug('Parallel execution detected', [
                                'execution_id' => $executionId,
                                'current_node' => $current,
                                'next_nodes' => $next,
                                'use_batch' => $useBatch,
                            ]);
                        }
                        if ($useBatch) {
                            if ((bool) config('agenticgraph.logging.enabled', true)) {
                                $this->logger->debug('Dispatching parallel batch jobs', [
                                    'execution_id' => $executionId,
                                    'workers' => $next,
                                ]);
                            }
                            $this->parallelExecutor->executeParallelViaBatch(
                                $graph,
                                $next,
                                $state,
                                $executionId
                            );

                            $traceContext->endSpan();

                            return $state;
                        }
                        $result = $this->parallelExecutor->executeParallel(
                            $graph,
                            $next,
                            $state,
                            $executionId
                        );
                        $state = $result->state;
                        $current = $result->nextNode;
                        // The branches recorded their visits in the bound loop context.
                        $executionContext = $this->container->make(ExecutionContext::class);
                    } else {
                        $current = $next;
                    }
                    $traceContext->endSpan();
                } catch (LockTimeoutException $e) {
                    throw new \RuntimeException('Execution locked by another process: Lock timeout: '.$e->getMessage(), 0, $e);
                } finally {
                    optional($lock)->release();
                }
            }

            $duration = microtime(true) - $start;
            if (! $interrupted && ! $state->hasInterrupt()) {
                $this->storeCompletion($graph, $executionId, $state, $duration, $traceContext);
                $completedAt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true))) ?: new \DateTimeImmutable;
                $completionError = RunEndEvent::fire(new GraphExecutionCompleted($executionId, $graph->name, $state, $completedAt, $duration, [], $traceContext->getRootSpanId()), $this->events);
            }

            $exitState = ($interrupted || $state->hasInterrupt()) ? null : $state;
        } catch (\Throwable $e) {
            $failure = $e;
            // An execution that ended elsewhere keeps the status and events it already has.
            if ($e instanceof ExecutionEndedException || (! ExecutionRepository::withEndMarker($executionId, RunEndMarker::replay($traceContext->getRootSpanId(), $e), fn () => $this->repo->failed($executionId, $e->getMessage())) && ($this->repo->hasEnded($executionId) || $this->repo->isDeletedQueuedRun($executionId)))) {
                throw $e instanceof ExecutionEndedException ? $e : new ExecutionEndedException($executionId, $e);
            }

            $duration = microtime(true) - $start;
            $listenerError = RunEndEvent::fire(new GraphExecutionFailed($executionId, $graph->name, $state, $e, $duration * 1000, $traceContext->getRootSpanId()), $this->events);
            if ($listenerError !== null) {
                RunEndEvent::report($listenerError); // The caller gets the run's own error.
            }
            throw $e;
        } finally {
            // After the listeners: the tracing listener needs the open trace.
            $failure === null
                ? $this->contextManager->exit($scope, $exitState)
                : $this->contextManager->exitWithException($scope, $failure);
            // A run that never got past its start leaves the caller's trace bound.
            if (! $startDispatched && $callerTrace !== null) {
                $this->container->instance(TraceContext::class, $callerTrace);
            }
        }

        if ($completionError !== null) {
            throw $completionError;
        }

        return $state;
    }

    public function executeWithOptions(Graph $graph, StateContract $state, ExecutionOptions $options, ?string $executionId = null): ExecutionHandle
    {
        $options = $options->withStreaming($this->resolveStreamingMode($options));

        if ($options->mode === ExecutionMode::SYNC) {
            $executionId = ExecutionId::resolve($executionId);
            if ($options->streaming === StreamingMode::NONE) {
                $finalState = $this->execute($graph, $state, $options, executionId: $executionId);
                $status = $finalState->hasInterrupt()
                    ? ExecutionStatus::INTERRUPTED
                    : ExecutionStatus::COMPLETED;

                return new ExecutionHandle(
                    executionId: $executionId,
                    options: $options,
                    executor: $this->container->make(GraphExecutor::class),
                    store: $this->store,
                    resolver: $this->statusResolver,
                    checkpoints: $this->checkpoints,
                    status: $status,
                    finalState: $finalState
                );
            }

            $streamOptions = StreamOptions::fromExecution(
                $options,
                delivery: $options->streaming->value,
            );
            $streamHandle = $this->executeWithStreaming($graph->name, $state, $streamOptions, $executionId, $options);
            $finalState = $streamHandle->getFinalState();
            $status = $finalState->hasInterrupt()
                ? ExecutionStatus::INTERRUPTED
                : ExecutionStatus::COMPLETED;

            return new ExecutionHandle(
                executionId: $streamHandle->executionId(),
                options: $options,
                executor: $this->container->make(GraphExecutor::class),
                store: $this->store,
                resolver: $this->statusResolver,
                checkpoints: $this->checkpoints,
                streamHandle: $streamHandle,
                status: $status,
                finalState: $finalState,
                streamId: $streamHandle->streamId()
            );
        }

        if ($options->streaming === StreamingMode::NONE) {
            $asyncExecutionId = $this->executeAsync($graph, $state, $options);
            $record = $this->store->get($asyncExecutionId);

            return new ExecutionHandle(
                executionId: $asyncExecutionId,
                options: $options,
                executor: $this->container->make(GraphExecutor::class),
                store: $this->store,
                resolver: $this->statusResolver,
                checkpoints: $this->checkpoints,
                status: $record === null ? ExecutionStatus::QUEUED : $record->status
            );
        }

        $result = $this->asyncStreamCoordinator->streamAsyncWorkflow($graph->name, $state, $options);
        $record = $this->store->get($result['executionId']);

        return new ExecutionHandle(
            executionId: $result['executionId'],
            options: $options,
            executor: $this->container->make(GraphExecutor::class),
            store: $this->store,
            resolver: $this->statusResolver,
            checkpoints: $this->checkpoints,
            status: $record === null ? ExecutionStatus::QUEUED : $record->status,
            streamId: $result['streamId']
        );
    }

    public function executeWithStreaming(
        string $name,
        StateContract $state,
        StreamOptions $options,
        ?string $executionId = null,
        ?ExecutionOptions $executionOptions = null
    ): StreamHandle {
        $graph = $this->graphRegistry->getOrBuild($name);
        if ($graph === null) {
            throw new \RuntimeException(
                "Graph '{$name}' not found in registry or config. ".
                "Please register the graph manually or add it to config/agenticgraph.php 'graphs' array."
            );
        }

        $executionId = ExecutionId::resolve($executionId);

        return $this->streamingCoordinator->execute($graph, $state, $options, $executionId, $executionOptions);
    }

    public function executeWithStreamingFromNode(
        Graph $graph,
        StateContract $state,
        string $startNode,
        string $executionId,
        StreamOptions $options,
        ?LoopMetadata $loopMetadata = null,
        ?StreamResumePayload $resumePayload = null
    ): StreamHandle {
        return $this->streamingCoordinator->executeFromNodeWithResume(
            $graph,
            $state,
            $startNode,
            $options,
            $executionId,
            $loopMetadata,
            $resumePayload
        );
    }

    public function resolveStreamingMode(ExecutionOptions $options): StreamingMode
    {
        if ($options->streaming !== StreamingMode::AUTO) {
            return $options->streaming;
        }

        $sseEnabled = (bool) config('agenticgraph.streaming.sse.enabled', true);
        $forceAboveSeconds = (int) config('agenticgraph.streaming.broadcast.force_above_seconds', 0);
        $estimated = $options->estimatedDurationSeconds;

        if (! $sseEnabled) {
            return StreamingMode::BROADCAST;
        }

        if ($estimated !== null && $forceAboveSeconds > 0 && $estimated >= $forceAboveSeconds) {
            return StreamingMode::BROADCAST;
        }

        return StreamingMode::SSE;
    }

    public function executeAsync(
        Graph $graph,
        StateContract $state,
        ExecutionOptions $options = new ExecutionOptions(ExecutionMode::ASYNC, StreamingMode::NONE)
    ): string {
        $state->validate();
        ThreadSession::assertStartable($graph, $state, $options->thread); // the thread itself is read when the job starts

        $executionId = ExecutionId::generate();
        $scope = $this->contextManager->enter($executionId, $graph->name, $options, null, $graph);
        $traceContext = $scope->traceContext;
        $rootSpanId = $traceContext->getRootSpanId();

        $this->repo->queued($executionId, $graph->name, State::toStoragePayload($state), null, $options, $rootSpanId);

        $this->contextManager->exit($scope);
        if ($this->httpClientInstrumentation) {
            $this->httpClientInstrumentation->cleanupExecution($executionId);
        }

        dispatch(new ExecuteGraphJob(
            graphName: $graph->name,
            executionId: $executionId,
            stateData: $state->toArray(),
            checkpointId: null,
            rootSpanId: $rootSpanId,
            executionOptions: $options,
        ))->afterCommit(); // A worker must not take the job before the row it needs is committed.

        return $executionId;
    }

    public function resume(string $checkpointId): StateContract
    {
        return $this->interrupts->resume($checkpointId);
    }

    public function resumeWithInput(string $checkpointId, mixed $humanInput): StateContract
    {
        return $this->interrupts->resumeWithInput($checkpointId, $humanInput);
    }

    public function shouldInterrupt(NodeInterface $node, StateContract $state): bool
    {
        return $this->interrupts->shouldInterrupt($node, $state);
    }

    public function handleInterrupt(
        string $executionId,
        string $graphName,
        string $nodeName,
        StateContract $state,
        ?StreamContext $streamContext = null
    ): StateContract {
        return $this->interrupts
            ->handle($executionId, $graphName, $nodeName, $state, $streamContext)
            ->state;
    }

    /**
     * Records a node visit in the loop context: cycle detection, loop guard, visit count and
     * iteration, then binds the new context.
     */
    private function enterNode(Graph $graph, string $executionId, string $current, ExecutionContext $executionContext, TraceContext $traceContext): ExecutionContext
    {
        [$executionContext, $cycle] = $executionContext->detectAndRecordCycle($current);
        $executionContext = $executionContext->pushNode($current);

        try {
            $this->loopGuard->check($executionContext, $cycle);
            $this->loopGuard->checkCyclicSafetyNet($executionContext, $graph->hasCycles());
        } catch (LoopLimitExceededException $e) {
            throw $e;
        }

        $executionContext = $executionContext->incrementIteration();
        $this->container->instance(ExecutionContext::class, $executionContext);

        if ($cycle !== null) {
            $this->events->dispatch(new CycleCompleted(
                executionId: $executionId,
                cycleHash: $cycle->cycleHash,
                cyclePath: $cycle->cyclePath,
                completionCount: $cycle->completionCount,
                globalIterations: $executionContext->globalIterations,
                completedAt: new \DateTimeImmutable,
                spanId: $traceContext->getSpanId(),
            ));

            if ((bool) config('agenticgraph.logging.enabled', true)) {
                $this->logger->debug('Cycle completed', [
                    'execution_id' => $executionId,
                    'cycle_hash' => $cycle->cycleHash,
                    'cycle_path' => $cycle->cyclePath,
                    'completion_count' => $cycle->completionCount,
                    'global_iterations' => $executionContext->globalIterations,
                    'node_visit_count' => $executionContext->nodeVisitCounts[$current] ?? 0,
                ]);
            }
        }

        return $executionContext;
    }

    /**
     * @return string|array<int, string>|null
     */
    public function determineNext(Graph $graph, string $current, StateContract $state): string|array|null
    {
        return $this->routerResolver->determineNext($graph, $current, $state);
    }

    public function executeFromNode(
        Graph $graph,
        StateContract $state,
        string $startNode,
        string $executionId,
        bool $useBatch = false,
        ?LoopMetadata $loopMetadata = null,
        bool $skipInterruptGateForEntry = false
    ): StateContract {
        $this->repo->reopen($executionId, includeExpired: true); // An explicit new run, even of an expired execution.
        $options = new ExecutionOptions;
        $segmentStart = microtime(true);
        $scope = $this->enterScope($executionId, $graph, $options, $loopMetadata);
        $traceContext = $scope->traceContext;
        $executionContext = $scope->context;
        // An interrupted node was counted before it paused; its restored loop context keeps that visit.
        $entryAlreadyCounted = $skipInterruptGateForEntry && $loopMetadata !== null;

        $current = $startNode;
        $visited = [];
        $maxIterations = config('agenticgraph.execution.max_iterations', 1000);
        $iterations = 0;
        $skipEntryInterruptGate = $skipInterruptGateForEntry;
        $interrupted = false;
        $exitState = null;
        $failure = null;
        $completionError = null;

        try {
            do {
                $iterations++;
                if ($iterations > $maxIterations) {
                    throw new \RuntimeException(
                        "Graph execution exceeded maximum iterations ({$maxIterations}). ".
                        'Possible infinite loop detected. Visited nodes: '.implode(', ', $visited)
                    );
                }

                $visited[] = $current;

                $lockTimeout = (int) config('agenticgraph.lock.timeout', 10);
                $lockBlockTimeout = (int) config('agenticgraph.lock.block_timeout', 5);
                $lock = $this->cache->lock('agenticgraph:execution:'.$executionId, $lockTimeout);
                try {
                    if (! $lock->block($lockBlockTimeout)) {
                        throw new \RuntimeException("Failed to acquire lock for execution {$executionId}");
                    }

                    ExecutionRepository::stopIfDeletedQueuedRun($executionId);
                    $currentStatus = $this->repo->getStatus($executionId);
                    if ($currentStatus === 'queued' || $currentStatus === 'interrupted') {
                        if (! $this->repo->started($executionId, $graph->name, State::toStoragePayload($state)) && $this->repo->isDeletedQueuedRun($executionId)) {
                            throw new ExecutionEndedException($executionId);
                        }
                    }

                    if ($entryAlreadyCounted) {
                        $entryAlreadyCounted = false;
                    } else {
                        $executionContext = $this->enterNode($graph, $executionId, $current, $executionContext, $traceContext);
                    }

                    $node = $graph->getNode($current);
                    if (! $skipEntryInterruptGate && $options->interrupts && $this->shouldInterrupt($node, $state)) {
                        $state = $this->handleInterrupt($executionId, $graph->name, $current, $state);
                        $interrupted = true;
                        $lock->release();
                        break;
                    }
                    $skipEntryInterruptGate = false;

                    $nodeResult = $this->executeNode($graph, $executionId, $current, $state);
                    $state = $nodeResult['state'];
                    $this->checkpoint($graph, $executionId, $current, $state, $executionContext);
                    $this->events->dispatch(new NodeExecutionCompleted(
                        $executionId,
                        $current,
                        $nodeResult['inputState'],
                        $state,
                        $nodeResult['duration'],
                        ['node_type' => $nodeResult['node']::class, 'attempt' => $nodeResult['attempt'], 'attempt_of' => $nodeResult['attemptOf'], ...$nodeResult['metadata']],
                        $nodeResult['spanId'],
                        $nodeResult['startedAt'],
                        $nodeResult['parentSpanId'] ?? null
                    ));

                    if (in_array($current, $graph->exitPoints, true)) {
                        $traceContext->endSpan();
                        break;
                    }

                    $next = $this->determineNext($graph, $current, $state);
                    if ($next === null) {
                        $traceContext->endSpan();
                        break;
                    }

                    if (is_array($next)) {
                        if ($useBatch) {
                            $this->parallelExecutor->executeParallelViaBatch(
                                $graph,
                                $next,
                                $state,
                                $executionId
                            );

                            $traceContext->endSpan();

                            return $state;
                        }
                        $result = $this->parallelExecutor->executeParallel(
                            $graph,
                            $next,
                            $state,
                            $executionId
                        );
                        $state = $result->state;
                        $current = $result->nextNode;
                        // The branches recorded their visits in the bound loop context.
                        $executionContext = $this->container->make(ExecutionContext::class);
                    } else {
                        $current = $next;
                    }
                    $traceContext->endSpan();
                } catch (LockTimeoutException $e) {
                    throw new \RuntimeException('Execution locked by another process: Lock timeout: '.$e->getMessage(), 0, $e);
                } finally {
                    optional($lock)->release();
                }
            } while (true);

            if (! $interrupted && ! $state->hasInterrupt()) {
                $segmentEnd = microtime(true);
                $duration = $segmentEnd - $segmentStart;
                $this->storeCompletion($graph, $executionId, $state, $duration, $traceContext);
                $completionError = RunEndEvent::fire(new GraphExecutionCompleted($executionId, $graph->name, $state, TraceTime::fromMicrotime($segmentEnd), $duration, [], $traceContext->getRootSpanId()), $this->events);
            }

            $exitState = ($interrupted || $state->hasInterrupt()) ? null : $state;
        } catch (\Throwable $e) {
            $failure = $e;
            // An execution that ended elsewhere keeps the status and events it already has.
            if ($e instanceof ExecutionEndedException || (! ExecutionRepository::withEndMarker($executionId, RunEndMarker::replay($traceContext->getRootSpanId(), $e), fn () => $this->repo->failed($executionId, $e->getMessage())) && ($this->repo->hasEnded($executionId) || $this->repo->isDeletedQueuedRun($executionId)))) {
                throw $e instanceof ExecutionEndedException ? $e : new ExecutionEndedException($executionId, $e);
            }

            $duration = microtime(true) - $segmentStart;
            $listenerError = RunEndEvent::fire(new GraphExecutionFailed($executionId, $graph->name, $state, $e, $duration * 1000, $traceContext->getRootSpanId()), $this->events);
            if ($listenerError !== null) {
                RunEndEvent::report($listenerError); // The caller gets the run's own error.
            }
            throw $e;
        } finally {
            // After the listeners: the tracing listener needs the open trace.
            $failure === null
                ? $this->contextManager->exit($scope, $exitState)
                : $this->contextManager->exitWithException($scope, $failure);
        }

        if ($completionError !== null) {
            throw $completionError;
        }

        return $state;
    }

    /**
     * @return array{executionId: string, checkpointId: string|null}
     */
    public function executeUntil(Graph $graph, StateContract $state, callable $predicate): array
    {
        if ($graph->threadSchema !== null) {
            throw new \LogicException("executeUntil() cannot run graph '{$graph->name}': it has a thread schema, and this method never ends the run, so the thread could not be saved. Use run().");
        }
        $state->validate();

        $executionId = ExecutionId::generate();
        $this->repo->queued($executionId, $graph->name, State::toStoragePayload($state), null, new ExecutionOptions);
        $this->repo->started($executionId, $graph->name, State::toStoragePayload($state), null, new ExecutionOptions);

        $scope = $this->enterScope($executionId, $graph, new ExecutionOptions);
        $traceContext = $scope->traceContext;
        $current = $graph->entryPoint;
        $lastCheckpointId = null;
        try {
            while (! in_array($current, $graph->exitPoints, true)) {
                $lockTimeout = (int) config('agenticgraph.lock.timeout', 10);
                $lockBlockTimeout = (int) config('agenticgraph.lock.block_timeout', 5);
                $lock = $this->cache->lock('agenticgraph:execution:'.$executionId, $lockTimeout);
                try {
                    $lock->block($lockBlockTimeout);
                    $nodeResult = $this->executeNode($graph, $executionId, $current, $state);
                    $state = $nodeResult['state'];
                    $this->events->dispatch(new NodeExecutionCompleted(
                        $executionId,
                        $current,
                        $nodeResult['inputState'],
                        $state,
                        $nodeResult['duration'],
                        ['node_type' => $nodeResult['node']::class, 'attempt' => $nodeResult['attempt'], 'attempt_of' => $nodeResult['attemptOf'], ...$nodeResult['metadata']],
                        $nodeResult['spanId'],
                        $nodeResult['startedAt'],
                        $nodeResult['parentSpanId'] ?? null
                    ));
                    $next = $this->determineNext($graph, $current, $state);
                    if ($predicate($state)) {
                        $nextNode = is_array($next) ? ($next[0] ?? $current) : ($next ?? $current);
                        $checkpoint = new Checkpoint;
                        $checkpoint->graphName = $graph->name;
                        $checkpoint->executionId = $executionId;
                        $checkpoint->state = $state;
                        $checkpoint->currentNode = $nextNode;
                        $checkpoint->createdAt = new \DateTimeImmutable;
                        $lastCheckpointId = $this->checkpoints->save($executionId, $checkpoint);
                        $traceContext->endSpan();
                        break;
                    }
                    if ($next === null) {
                        $traceContext->endSpan();
                        break;
                    }
                    if (is_array($next)) {
                        $result = $this->parallelExecutor->executeParallel(
                            $graph,
                            $next,
                            $state,
                            $executionId
                        );
                        $state = $result->state;
                        $current = $result->nextNode;
                    } else {
                        $current = $next;
                    }
                    $traceContext->endSpan();
                } finally {
                    $lock->release();
                }
            }

            $this->contextManager->exit($scope);

            return ['executionId' => $executionId, 'checkpointId' => $lastCheckpointId];
        } catch (\Throwable $e) {
            $this->repo->failed($executionId, $e->getMessage());
            $this->contextManager->exitWithException($scope, $e);
            throw $e;
        }
    }

    public function checkpoint(Graph $graph, string $executionId, string $currentNode, StateContract $state, ?ExecutionContext $executionContext = null): void
    {
        if (! config('agenticgraph.checkpoint.enabled')) {
            return;
        }
        $checkpoint = new Checkpoint;
        $checkpoint->graphName = $graph->name;
        $checkpoint->executionId = $executionId;
        $checkpoint->state = $state;
        $checkpoint->currentNode = $currentNode;
        $checkpoint->createdAt = new \DateTimeImmutable;

        if ($executionContext !== null) {
            $loopMetadata = LoopMetadata::fromExecutionContext($executionContext);
            $checkpoint->metadata['loop'] = $loopMetadata->toArray();
        }
        $streamContext = $this->streamingCoordinator->streamContext();
        if ($streamContext) {
            $session = $streamContext->session();
            $checkpoint->metadata['stream_id'] = $session->streamId;
            $checkpoint->metadata['last_seq'] = $session->seq;
            $checkpoint->metadata['stream_cursor'] = $session->seq;
        }

        $this->checkpoints->save($executionId, $checkpoint);
    }

    /**
     * @return array{
     *     state: StateContract,
     *     spanId: string|null,
     *     inputState: StateContract,
     *     node: NodeInterface,
     *     duration: float,
     *     startedAt: \DateTimeImmutable,
     *     parentSpanId: string|null,
     *     attempt: int,
     *     attemptOf: string|null,
     *     metadata: array{patched?: int}
     * }
     */
    public function executeNode(Graph $graph, string $executionId, string $nodeName, StateContract $state, ?string $parentSpanId = null): array
    {
        $traceContext = $this->container->make(TraceContext::class);
        $spanId = $traceContext->startSpan($nodeName);
        $effectiveParentSpanId = $parentSpanId ?? $traceContext->getParentSpanId();
        $node = $graph->getNode($nodeName);
        $nodeStartTime = microtime(true);
        $inputState = $state;

        $this->events->dispatch(new NodeExecutionStarted(
            $executionId,
            $nodeName,
            $state,
            TraceTime::fromMicrotime($nodeStartTime),
            $spanId,
            $effectiveParentSpanId
        ));

        $pipeline = new NodeMiddlewarePipeline(
            $this->container,
            $this->events,
            $this->globalMiddleware,
            static fn (): ?TraceContext => app()->bound(TraceContext::class) ? app(TraceContext::class) : null,
        );
        $state = $pipeline->execute($state, $node, $executionId, $nodeName, $spanId);
        // After retries, the completed span describes the successful attempt only.
        $attempt = $pipeline->lastAttempt();
        $attemptStart = $attempt['startedAt'] ?? $nodeStartTime;

        return [
            'state' => $state,
            'spanId' => $attempt['spanId'] ?? $spanId,
            'inputState' => $inputState,
            'node' => $node,
            'duration' => microtime(true) - $attemptStart,
            'startedAt' => TraceTime::fromMicrotime($attemptStart),
            'parentSpanId' => $effectiveParentSpanId,
            'attempt' => $attempt['attempt'] ?? 1,
            'attemptOf' => $attempt['attemptOf'] ?? $spanId,
            'metadata' => $pipeline->completionMetadata(),
        ];
    }

    public function streamContext(): ?StreamContext
    {
        return $this->streamingCoordinator->streamContext();
    }

    /**
     * Stores the end of a run that ended well. For a graph with a thread schema the thread is saved in the same
     * transaction: a conflict or a schema error throws from here, the run row stays running, and the caller's catch ends
     * the run as failed. ThreadSaved goes out after the commit.
     *
     * @throws ExecutionEndedException when the run ended elsewhere (the thread is not saved then)
     */
    private function storeCompletion(Graph $graph, string $executionId, StateContract $state, float $duration, TraceContext $traceContext): void
    {
        $thread = ThreadSession::forEnd($graph, $state, $executionId);
        $commit = $thread === null ? null : $thread->commit(...);
        if (! ExecutionRepository::withEndMarker($executionId, RunEndMarker::replay($traceContext->getRootSpanId()), fn () => $this->repo->completed($executionId, State::toStoragePayload($state), $duration, $commit))) {
            throw new ExecutionEndedException($executionId); // Ended elsewhere, for example expired.
        }
        $thread?->announce($this->events);
    }

    private function enterScope(
        string $executionId,
        Graph $graph,
        ExecutionOptions $options,
        ?LoopMetadata $loopMetadata = null
    ): ExecutionScope {
        if ($this->container->bound(TraceContext::class)) {
            $traceContext = $this->container->make(TraceContext::class);

            return $this->contextManager->enterWithTrace(
                $executionId,
                $graph->name,
                $options,
                $traceContext,
                $loopMetadata,
                $graph
            );
        }

        return $this->contextManager->enter($executionId, $graph->name, $options, $loopMetadata, $graph);
    }
}
