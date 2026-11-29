<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Jobs;

use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\AgenticGraph;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\GraphExecutionSkipped;
use Shahzad\AgenticGraph\Events\InterruptExpired;
use Shahzad\AgenticGraph\Exceptions\QueuedRunSkippedException;
use Shahzad\AgenticGraph\Execution\ExecutionContext;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\ExecutionRepository;
use Shahzad\AgenticGraph\Execution\ExecutionStore;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\LoopMetadata;
use Shahzad\AgenticGraph\Execution\RunEndEvent;
use Shahzad\AgenticGraph\Execution\RunEndMarker;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Graph\Graph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Streaming\Events\StreamEventImpl;
use Shahzad\AgenticGraph\Streaming\StreamContext;
use Shahzad\AgenticGraph\Streaming\StreamEventEnvelope;
use Shahzad\AgenticGraph\Streaming\StreamLifecycleEventTypes;
use Shahzad\AgenticGraph\Streaming\StreamOptions;
use Shahzad\AgenticGraph\Streaming\StreamSession;
use Shahzad\AgenticGraph\Streaming\StreamSinkFactory;
use Shahzad\AgenticGraph\Streaming\StreamStatus;
use Shahzad\AgenticGraph\Streaming\StreamTerminalStatus;
use Shahzad\AgenticGraph\Tracing\Contracts\TracerExporter;
use Shahzad\AgenticGraph\Tracing\ExecutionClock;
use Shahzad\AgenticGraph\Tracing\Exporters\BufferedTraceExporter;
use Shahzad\AgenticGraph\Tracing\TraceContext;

/**
 * How a job or command ends a run from outside its coordinator: job failed() handling (ExecuteGraphJob,
 * ResumeExecutionJob), the expire commands, and the skip check of all four graph jobs. Each step is
 * idempotent: a failure the coordinator already handled (row failed, terminal written, event fired)
 * is left as it is.
 *
 * The order is fixed: the row's end is stored first, then the stream frames, then the event. No app listener runs
 * before the end is committed, so a listener that throws cannot undo it.
 */
trait EndsFailedExecution
{
    /**
     * Runs a job and then leaves the scope bindings as the job found them, on every path. A worker keeps instance()
     * bindings between jobs and has none before one, so all are forgotten: a leftover one gives a later run another
     * run's graph or loop counts. A job on the sync queue inside another run leaves that run its bindings.
     *
     * @param  \Closure(): void  $job
     */
    protected function withinJobScope(\Closure $job): void
    {
        $scope = [TraceContext::class, ExecutionClock::class, ExecutionContext::class, LoopMetadata::class, Graph::class, StreamContext::class];
        $before = [];
        foreach ($scope as $abstract) {
            if (app()->bound($abstract)) {
                $before[$abstract] = app($abstract);
            }
        }

        try {
            $job();
        } finally {
            foreach ($scope as $abstract) {
                isset($before[$abstract]) ? app()->instance($abstract, $before[$abstract]) : app()->forgetInstance($abstract);
            }
        }
    }

    /**
     * A job's failed(). An exception from the event's listener is reported, not thrown; the run stays ended.
     *
     * @param  array<string, mixed>  $stateData
     * @param  (\Closure(): mixed)|null  $onEnded  the caller's own part of the end, stored before the event fires
     */
    protected function endFailedExecution(
        \Throwable $e,
        string $executionId,
        string $graphName,
        array $stateData,
        ?string $streamId,
        ?StreamingMode $streaming,
        ?ExecutionOptions $executionOptions,
        ?string $rootSpanId = null,
        ?int $fallbackSeq = null,
        ?\Closure $onEnded = null,
    ): void {
        if (! app(ExecutionRepository::class)->exists($executionId)) {
            Log::info('AgenticGraph: failure not recorded, execution row is gone', ['execution_id' => $executionId]);
            $onEnded?->__invoke();

            return; // No row, stream event or failure event for a deleted run.
        }

        $hasFrames = $streamId !== null && $streaming !== null && $streaming !== StreamingMode::NONE;
        $replay = RunEndMarker::replay($rootSpanId, $e, $hasFrames ? $streamId : null, $streaming?->value, $fallbackSeq ?? 0);
        $changed = ExecutionRepository::withEndMarker($executionId, $replay, fn () => app(ExecutionRepository::class)->failed($executionId, $e->getMessage()));
        // The job failed after the run completed (a completion listener, or a timeout inside one): the run stays
        // completed, with no failed frames, and the caller's part of a failed end does not apply.
        if (! $changed && app(ExecutionRepository::class)->getStatus($executionId) === 'completed') {
            return;
        }
        $onEnded?->__invoke();

        // A frame error is kept until the event has fired, which no later call would do.
        $frameError = null;
        if ($hasFrames) {
            try {
                // For a run that had already ended, its end marker says whether this process writes the frames: never
                // while another one holds them. With no marker they are written as before.
                $marker = $changed ? null : app(ExecutionRepository::class)->claimEndFrames($executionId);
                if ($marker !== false) {
                    // A skipped run's frames are written as the skip path writes them.
                    $skipped = app(ExecutionRepository::class)->endedBySkip($executionId);
                    $stored = $this->appendFailedTerminalIfMissing(
                        $skipped ? new QueuedRunSkippedException($executionId) : $e,
                        $executionId, $stateData, $streamId, $streaming, $executionOptions ?? new ExecutionOptions, $fallbackSeq,
                        $skipped ? QueuedRunSkippedException::REASON : null,
                        reasonOnTerminal: $skipped,
                        late: $marker === true,
                    );
                    if ($stored && $marker === true) {
                        RunEndMarker::framesDone($executionId); // Frames only: a pending event is left to a later pass.
                    }
                }
            } catch (\Throwable $caught) {
                $frameError = $caught;
            }
        }

        if ($changed) {
            // The job has already failed with its own error: a second throw would take its place.
            $this->fireAndReport(new GraphExecutionFailed($executionId, $graphName, State::fromArray($stateData), $e, 0.0, $rootSpanId));
        }

        if ($frameError !== null) {
            throw $frameError;
        }
    }

    /**
     * For an error that left a run which is stored as ended, completed or failed: a retry would find the run ended and
     * succeed, so the job is failed now, whatever its tries. The caller then throws the error.
     */
    protected function failJobOfEndedRun(string $executionId, \Throwable $e): void
    {
        if (rescue(fn () => app(ExecutionRepository::class)->hasEnded($executionId), false, false)) {
            $this->failJob($e);
        }
    }

    /** What failed() throws here is reported: the caller throws the job's own error. */
    private function failJob(\Throwable $e): void
    {
        try {
            $this->fail($e);
        } catch (\Throwable $failedError) {
            RunEndEvent::report($failedError);
        }
    }

    /**
     * The stored part of an expiry, inside the command's transaction. True only for the call that changed the row;
     * ended_by commits with the status.
     */
    protected function failExpiredExecution(\Throwable $e, string $executionId, string $reason): bool
    {
        $repo = app(ExecutionRepository::class);
        $changed = $repo->failed($executionId, $e->getMessage());
        if ($changed) {
            $repo->markEndedByExpiry($executionId, $reason); // stale_queued, stale_running or interrupt_expired: final, see reopen().
        }

        return $changed;
    }

    /**
     * The rest of an expiry, after the commit and only for the call that changed the row: the trace segment is opened,
     * then the stream frames, then GraphExecutionFailed. The end is stored by now, so what throws here is reported once
     * and the command goes on.
     *
     * @param  array<string, mixed>  $stateData
     */
    protected function announceExpiredExecution(
        \Throwable $e,
        string $executionId,
        string $graphName,
        array $stateData,
        ?string $streamId,
        ?StreamingMode $streaming,
        ?ExecutionOptions $executionOptions,
        ?string $rootSpanId,
        ?int $fallbackSeq,
        string $reason,
    ): void {
        // One failed segment that continues the original trace: its root span id, the graph name, timestamps after
        // every earlier segment. Inside a caller's own transaction it is sent only after that commit.
        rescue(function () use ($executionId, $graphName): void {
            $exporter = $this->boundTraceExporter();
            if ($exporter?->isEnabled()) {
                $exporter->resumeTrace($executionId, $graphName, 'continued');
                if ($exporter instanceof BufferedTraceExporter) {
                    $exporter->sendAfterCommit($executionId);
                }
            }
        });

        if ($streamId !== null && $streaming !== null && $streaming !== StreamingMode::NONE) {
            rescue(fn () => $this->appendFailedTerminalIfMissing($e, $executionId, $stateData, $streamId, $streaming, $executionOptions ?? new ExecutionOptions, $fallbackSeq, $reason));
        }

        rescue(fn () => $this->fireAndReport(new GraphExecutionFailed($executionId, $graphName, State::fromArray($stateData), $e, 0.0, $rootSpanId, $reason)));
    }

    /** For a caller that goes on: what a listener throws is reported. */
    protected function fireAndReport(GraphExecutionFailed|InterruptExpired $event): void
    {
        $listenerError = RunEndEvent::fire($event);
        if ($listenerError !== null) {
            RunEndEvent::report($listenerError);
        }
    }

    private function boundTraceExporter(): ?TracerExporter
    {
        return app()->bound(TracerExporter::class) ? app(TracerExporter::class) : null;
    }

    /**
     * Asks the skipQueuedRunsUsing() callback. True: it skipped the run, which now ends as failed with ended_by=skip,
     * with the usual failed frames (reason `skipped`) and no GraphExecutionFailed, and GraphExecutionSkipped fires once,
     * from the call that changed the row. The caller stops. The stream values of the job are used where the row has none.
     *
     * @param  (\Closure(): mixed)|null  $onEnded  the caller's own part of the end, stored before the event fires
     */
    protected function skipQueuedRun(
        StateContract $state,
        string $graphName,
        string $executionId,
        ?string $streamId = null,
        ?StreamingMode $streaming = null,
        ?int $fallbackSeq = null,
        ?\Closure $onEnded = null,
    ): bool {
        $callback = app()->bound(AgenticGraph::QUEUED_RUN_SKIPPER) ? app(AgenticGraph::QUEUED_RUN_SKIPPER) : null;
        $reason = $callback instanceof \Closure ? $callback($state, $graphName, $executionId) : null;
        if ($reason === null) {
            return false;
        }
        if (! is_string($reason)) {
            throw new \UnexpectedValueException('The skipQueuedRunsUsing() callback must return null or a string reason, got '.get_debug_type($reason).'.');
        }

        $repo = app(ExecutionRepository::class);
        // Read before the update: the marker it writes needs the stream values.
        $record = app(ExecutionStore::class)->get($executionId);
        $options = $record !== null ? $record->executionOptions ?? new ExecutionOptions : new ExecutionOptions;
        $streaming ??= $options->streaming;
        if ($streaming === StreamingMode::AUTO) {
            $streaming = app(GraphExecutor::class)->resolveStreamingMode($options);
        }
        $streamId = $record->streamId ?? $streamId;
        $skipError = new QueuedRunSkippedException($executionId);
        $replay = RunEndMarker::replay(error: $skipError, streamId: $streamId, streaming: $streaming->value, seq: $fallbackSeq ?? 0, reason: $reason);

        $changed = ExecutionRepository::withEndMarker($executionId, $replay, fn () => $repo->skipped($executionId, $reason));
        $onEnded?->__invoke(); // The caller's own part of the end, stored before the event fires.
        $frameError = null;
        if ($changed) {
            if ($streamId !== null && $streaming !== StreamingMode::NONE) {
                try {
                    $this->appendFailedTerminalIfMissing($skipError, $executionId, State::toStoragePayload($state), $streamId, $streaming, $options, $fallbackSeq, QueuedRunSkippedException::REASON, reasonOnTerminal: true);
                } catch (\Throwable $caught) {
                    $frameError = $caught;
                }
            }
        } elseif ($repo->getStatus($executionId) === 'failed') {
            $repo->markEndedBySkip($executionId); // Crash recovery of a failed run: it keeps its error and terminal.
        }

        Log::info('AgenticGraph: queued run skipped', ['execution_id' => $executionId, 'graph_name' => $graphName, 'reason' => $reason]);

        if ($changed) {
            // After the row update and the stream frames. A frame or listener error fails the job, also with tries left:
            // a retry would find the run ended and succeed.
            $listenerError = RunEndEvent::fire(new GraphExecutionSkipped($executionId, $graphName, $reason));
            if ($frameError !== null && $listenerError !== null) {
                RunEndEvent::report($listenerError);
            }
            $error = $frameError ?? $listenerError;
            if ($error !== null) {
                $this->failJob($error);

                throw $error;
            }
        }

        return true;
    }

    /**
     * Writes graph_failed and the failed terminal, unless the stream has its end. Each write is made only while this
     * process owns the run's end (RunEndMarker). True when the stored stream has its end; the marker is told so.
     *
     * @param  array<string, mixed>  $stateData
     * @param  bool  $late  writing for an end that was stored earlier: a stored graph frame is not written again, and the
     *                      run's event type filter applies to it, as it did live. The terminal is always written.
     */
    private function appendFailedTerminalIfMissing(
        \Throwable $e,
        string $executionId,
        array $stateData,
        string $streamId,
        StreamingMode $streaming,
        ExecutionOptions $executionOptions,
        ?int $fallbackSeq,
        ?string $reason = null,
        bool $reasonOnTerminal = false,
        bool $late = false,
    ): bool {
        $error = StreamEventEnvelope::clientError($e);
        $withReason = $reason !== null ? $error + ['reason' => $reason] : $error; // reason is optional, e.g. interrupt_expired

        // A skip also names itself on the terminal and stream_close: a broadcast client gets no graph_failed live.
        return $this->appendEndIfMissing(
            $executionId, $streamId, $streaming, $executionOptions, $fallbackSeq, $late,
            StreamLifecycleEventTypes::GRAPH_FAILED, $withReason,
            StreamTerminalStatus::FAILED, $stateData, $reasonOnTerminal ? $withReason : $error,
        );
    }

    /**
     * The end frames of a run whose end is stored: the graph frame and the execution_terminal, of what the stream does
     * not have yet. See appendFailedTerminalIfMissing(), which says when each write is made and what true means.
     *
     * @param  array<string, mixed>  $graphPayload
     * @param  array<string, mixed>  $stateData
     * @param  array<string, mixed>|null  $meta  of the terminal and of stream_close
     */
    private function appendEndIfMissing(
        string $executionId,
        string $streamId,
        StreamingMode $streaming,
        ExecutionOptions $executionOptions,
        ?int $fallbackSeq,
        bool $late,
        string $graphType,
        array $graphPayload,
        StreamTerminalStatus $status,
        array $stateData,
        ?array $meta,
    ): bool {
        // execution_terminal is always the last stored event, so checking the last one is enough.
        $store = app(StreamStoreInterface::class);
        $lastSeq = $store->lastSeq($streamId);
        $last = RunEndMarker::lastEvent($store, $streamId, $lastSeq);
        if (RunEndMarker::endsStream($last)) {
            RunEndMarker::framesStored($executionId);

            return true;
        }

        $floor = (int) (RunEndMarker::data($executionId)['seq'] ?? 0); // an empty or trimmed store must not restart lower
        $session = new StreamSession(
            streamId: $streamId,
            executionId: $executionId,
            options: StreamOptions::fromExecution($executionOptions, delivery: $streaming->value),
            startedAtUnix: time(),
            seq: max($lastSeq ?? $fallbackSeq ?? 0, $floor),
        );

        $filter = $executionOptions->eventTypeFilter;
        $graphFrame = ! $late || ! (
            in_array($last?->type(), [StreamLifecycleEventTypes::GRAPH_COMPLETE, StreamLifecycleEventTypes::GRAPH_FAILED], true)
            || (is_array($filter) && ! in_array($graphType, $filter, true))
        );
        if ($graphFrame) {
            if (! RunEndMarker::mayWrite($executionId)) {
                return false;
            }
            $store->append(new StreamEventImpl(
                $streamId,
                $executionId,
                null,
                null,
                null,
                $graphType,
                $graphPayload,
                ++$session->seq,
                null,
                new \DateTimeImmutable,
            ));
        }
        $terminal = StreamEventEnvelope::executionTerminal($session, $status, $stateData, $meta)->toStreamEvent();
        if (! RunEndMarker::mayWrite($executionId)) {
            return false;
        }
        $store->append($terminal);
        RunEndMarker::framesStored($executionId);

        // The terminal is stored; the live terminal and close are best effort, so a broadcaster that is down
        // (for example Reverb) does not stop the end from being recorded.
        if ($streaming === StreamingMode::BROADCAST) {
            try {
                $sink = app(StreamSinkFactory::class)->broadcastSink($streamId);
                if (RunEndMarker::mayWrite($executionId)) {
                    $sink->emit($terminal);
                }
                if (RunEndMarker::mayWrite($executionId)) {
                    $sink->close(
                        $status === StreamTerminalStatus::COMPLETED ? StreamStatus::SUCCESS : StreamStatus::ERROR,
                        ($meta ?? []) + ['final_state' => $stateData],
                    );
                }
            } catch (\Throwable $broadcastError) {
                Log::warning('AgenticGraph: stream close broadcast failed', [
                    'execution_id' => $executionId,
                    'stream_id' => $streamId,
                    'error_type' => $broadcastError::class,
                    'message' => $broadcastError->getMessage(),
                ]);
            }
        }

        return true;
    }
}
