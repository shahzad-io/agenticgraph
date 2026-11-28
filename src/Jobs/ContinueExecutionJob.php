<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\Exceptions\ExecutionEndedException;
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\ExecutionRepository;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\LoopMetadata;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\StreamContext;
use Shahzad\AgenticGraph\Streaming\StreamOptions;
use Shahzad\AgenticGraph\Streaming\StreamResumePayload;
use Shahzad\AgenticGraph\Streaming\StreamSession;
use Shahzad\AgenticGraph\Tracing\Contracts\TracerExporter;
use Shahzad\AgenticGraph\Tracing\TraceContext;

class ContinueExecutionJob implements ShouldQueue
{
    use Dispatchable, EndsFailedExecution, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $stateData
     * @param  array<string, mixed>|null  $loopMetadata
     */
    public function __construct(
        public readonly string $graphName,
        public readonly string $executionId,
        public readonly array $stateData,  // ✅ Plain array instead of StateContract
        public readonly string $startNode,
        public readonly ?array $loopMetadata = null,  // Loop context for resume
        public readonly ?ExecutionOptions $executionOptions = null,
        public readonly ?string $streamId = null,
        public readonly ?int $streamSeq = null,
        public readonly ?StreamResumePayload $resumePayload = null,
        public readonly ?string $rootSpanId = null,
    ) {
        $this->onConnection(config('agenticgraph.execution.queue_connection', 'redis'));
        $this->onQueue(config('agenticgraph.execution.queue_name', 'agenticgraph'));
    }

    public function handle(GraphExecutor $executor, GraphRegistry $registry): void
    {
        $this->withinJobScope(fn () => $this->run($executor, $registry));
    }

    private function run(GraphExecutor $executor, GraphRegistry $registry): void
    {
        // An execution that already ended (expired, skipped, or failed by another branch) stays ended: nothing runs and
        // nothing is written. Otherwise this is progress, so the expire command leaves the run alone.
        $repo = app(ExecutionRepository::class);
        if (! $repo->exists($this->executionId)) {
            Log::info('AgenticGraph: job skipped, execution row is gone', ['execution_id' => $this->executionId]);

            return;
        }
        // Deliberate crash recovery (a resume payload from a checkpoint) continues a failed run; any other job on an
        // ended execution, for example a branch that outlived an expiry, stays out.
        $recovers = $this->recovers($repo);
        if (! $recovers && $repo->hasEnded($this->executionId)) {
            Log::info('AgenticGraph: job skipped, execution already ended', ['execution_id' => $this->executionId]);

            return;
        }
        // Before reopen(): a skipped run must not come back to running.
        if ($this->skipQueuedRun(State::fromArray($this->stateData), $this->graphName, $this->executionId, $this->streamId, $this->executionOptions?->streaming, $this->streamSeq)) {
            return;
        }
        if ($recovers) {
            $repo->reopen($this->executionId);
        }
        if (! $repo->touch($this->executionId)) {
            Log::info('AgenticGraph: job skipped, execution already ended', ['execution_id' => $this->executionId]);

            return;
        }

        // Auto-build graph from config if not cached (supports async workflows)
        $graph = $registry->getOrBuild($this->graphName);

        if (! $graph) {
            throw new \RuntimeException(
                "Graph '{$this->graphName}' not found in registry or config. ".
                'Ensure the graph is registered or added to config/agenticgraph.php graphs array.'
            );
        }

        // Reconstruct State from array
        $state = State::fromArray($this->stateData);

        // Restore loop metadata if available
        $loopMeta = $this->loopMetadata !== null
            ? LoopMetadata::fromArray($this->loopMetadata)
            : null;

        // Keep the trace's root graph span id. Jobs queued before this property existed leave it
        // uninitialized; ?? reads that as null and a fresh root is minted as before.
        $rootSpanId = $this->rootSpanId ?? null;
        if ($rootSpanId !== null) {
            app()->instance(TraceContext::class, new TraceContext($this->executionId, $rootSpanId));
        }

        // The rest of the run is a continued segment of the same trace, never a new initial one.
        if (app()->bound(TracerExporter::class) && ($exporter = app(TracerExporter::class))->isEnabled()) {
            $exporter->resumeTrace($this->executionId, $this->graphName, 'continued');
        }

        try {
            $options = $this->executionOptions ?? new ExecutionOptions(ExecutionMode::ASYNC, StreamingMode::NONE);
            $options = $options->withStreaming($executor->resolveStreamingMode($options));
            if ($options->streaming !== StreamingMode::NONE) {
                $streamOptions = StreamOptions::fromExecution(
                    $options,
                    delivery: $options->streaming->value,
                );
                $session = new StreamSession(
                    streamId: $this->streamId ?? StreamSession::newId(),
                    executionId: $this->executionId,
                    options: $streamOptions,
                    startedAtUnix: time(),
                    seq: $this->streamSeq ?? 0
                );
                app()->instance(StreamContext::class, new StreamContext($session));

                ExecutionRepository::asQueuedRun($this->executionId, fn () => $executor->executeWithStreamingFromNode(
                    $graph,
                    $state,
                    $this->startNode,
                    $this->executionId,
                    $streamOptions,
                    $loopMeta,
                    $this->resumePayload
                ));
            } else {
                ExecutionRepository::asQueuedRun($this->executionId, fn () => $executor->executeFromNode($graph, $state, $this->startNode, $this->executionId, useBatch: true, loopMetadata: $loopMeta));
            }
        } catch (ExecutionEndedException) {
            // Ended elsewhere while this worker ran it: nothing more to write, not a failure.
            Log::info('AgenticGraph: worker stopped, execution already ended', ['execution_id' => $this->executionId]);
        } catch (\Throwable $e) {
            // Not while this job can recover the run: its retry reopens a failed run, so the worker decides.
            if (! rescue(fn () => $this->recovers($repo), true, false)) {
                $this->failJobOfEndedRun($this->executionId, $e);
            }

            throw $e;
        }
    }

    /** True for a resume payload on a run that failed and was not ended for good. */
    private function recovers(ExecutionRepository $repo): bool
    {
        return $this->resumePayload !== null && $repo->getStatus($this->executionId) === 'failed' && ! $repo->endedForGood($this->executionId);
    }
}
