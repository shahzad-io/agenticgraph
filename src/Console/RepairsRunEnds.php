<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Console;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\Events\GraphExecutionCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Events\GraphExecutionSkipped;
use Shahzad\AgenticGraph\Events\InterruptExpired;
use Shahzad\AgenticGraph\Exceptions\InterruptExpiredException;
use Shahzad\AgenticGraph\Exceptions\QueuedRunSkippedException;
use Shahzad\AgenticGraph\Exceptions\RecoveredRunEndException;
use Shahzad\AgenticGraph\Exceptions\StaleExecutionException;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\ExecutionRepository;
use Shahzad\AgenticGraph\Execution\InterruptRecord;
use Shahzad\AgenticGraph\Execution\RunEndEvent;
use Shahzad\AgenticGraph\Execution\RunEndMarker;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Streaming\StreamLifecycleEventTypes;
use Shahzad\AgenticGraph\Streaming\StreamTerminalStatus;
use Shahzad\AgenticGraph\Tracing\TraceTime;

/**
 * The repair pass of agenticgraph:executions:expire. It finishes what a run end left in its marker (RunEndMarker): the
 * stream frames that are not stored, then the run end event, claimed before it is dispatched, so it fires at most once.
 * For a class that also uses EndsFailedExecution, which writes the frames.
 *
 * @internal
 */
trait RepairsRunEnds
{
    private function repairRunEnds(int $limit): void
    {
        $repo = app(ExecutionRepository::class);
        if (! $repo->hasEndMarker()) {
            $this->warnThatNothingIsRepaired();

            return;
        }

        $repaired = 0;
        foreach ($repo->dueEnds($limit) as $due) {
            try {
                $repaired += (int) $this->repairRunEnd($repo, $due);
            } catch (\Throwable $e) {
                // Its lease runs out again, so a later pass retries it, after the others, until it is too old.
                Log::error('AgenticGraph: run end repair failed, left for a later pass', [
                    'execution_id' => $due->id,
                    'error_type' => $e::class,
                    'message' => $e->getMessage(),
                ]);
                RunEndEvent::report($e);
            }
        }

        if ($repaired > 0) {
            $this->info("Repaired {$repaired} run end(s).");
        }
    }

    private function warnThatNothingIsRepaired(): void
    {
        $message = 'AgenticGraph: run ends are not repaired. Publish and run the end marker migration, then restart your workers and scheduler.';
        $this->warn($message);
        if (rescue(fn () => Cache::add('agenticgraph:end-marker-warning', true, now()->addDay()), false, false)) {
            Log::warning($message);
        }
    }

    /**
     * @param  object{id: string, end_claim: string, end_pending: string}  $due
     * @return bool true when this pass fired the event, or finished an end that only had frames left
     */
    private function repairRunEnd(ExecutionRepository $repo, object $due): bool
    {
        $id = $due->id;
        $data = (array) json_decode($due->end_pending, true);
        // The takeover moves the lease forward, so a row that fails here goes to the back.
        if (! $repo->takeOverEnd($id, $due->end_claim, $data) || ($row = $repo->endRow($id)) === null) {
            return false;
        }
        if ($data['outcome'] === 'skipped') {
            $repo->markEndedBySkip($id); // A second write of the live skip: its process can stop before it.
        }

        $age = now()->getTimestamp() - (int) $data['ended_at'];
        $maxAge = max(1, (int) config('agenticgraph.execution.end_repair_max_age', 86400));
        if ($age > $maxAge) {
            RunEndMarker::drop($id);
            Log::warning('AgenticGraph: run end too old to repair, dropped with no stream frames and no event', ['execution_id' => $id, 'age_seconds' => $age]);

            return false;
        }

        if ($data['frames']) {
            if ($age > $this->framesLifetime($maxAge)) {
                RunEndMarker::framesStored($id); // none remain
                Log::warning('AgenticGraph: run end too old for its stream frames, which are dropped', ['execution_id' => $id, 'age_seconds' => $age]);
            } else {
                $this->repairEndFrames($row, $data);
            }
        }

        if ($data['event']) {
            return $this->replayRunEndEvent($row, $data);
        }

        return (RunEndMarker::data($id)['frames'] ?? true) === false && RunEndMarker::framesDone($id);
    }

    /** How old an end can be for its frames still to be written: the stream does not outlive the store's lifetime. */
    private function framesLifetime(int $maxAge): int
    {
        $defaultTtl = (int) config('agenticgraph.streaming.store.default_ttl_seconds', 0);
        $lifetime = match ((string) config('agenticgraph.streaming.store.driver', 'redis')) {
            'database' => (int) config('agenticgraph.streaming.retention.max_age_hours', 24) * 3600,
            'redis' => (int) config('agenticgraph.streaming.store.redis.ttl', $defaultTtl > 0 ? $defaultTtl : 86400),
            default => 0,
        };

        return $lifetime > 0 ? min($maxAge, $lifetime) : $maxAge;
    }

    /**
     * Writes the missing end frames. A failure is reported and the frames stay pending; the event is still replayed.
     *
     * @param  array<string, mixed>  $data  the marker's end_pending
     */
    private function repairEndFrames(\stdClass $row, array $data): void
    {
        $streamId = (string) $data['stream_id'];
        $completed = $data['outcome'] === 'completed';
        if ($completed) {
            $graphPayload = ['duration_ms' => (float) $row->duration * 1000];
            $meta = null;
        } else {
            // A skip's stored reason is the app's own text, which a browser never sees.
            $skipped = $data['outcome'] === 'skipped';
            $reason = $skipped ? QueuedRunSkippedException::REASON : $data['reason'];
            $graphPayload = (array) $data['client'] + ($reason !== null ? ['reason' => $reason] : []);
            $meta = $skipped ? $graphPayload : (array) $data['client'];
        }

        try {
            $this->appendEndIfMissing(
                $row->id,
                $streamId,
                StreamingMode::from((string) $data['streaming']),
                ExecutionOptions::fromStored($row->execution_options ?? null),
                null,
                true,
                $completed ? StreamLifecycleEventTypes::GRAPH_COMPLETE : StreamLifecycleEventTypes::GRAPH_FAILED,
                $graphPayload,
                $completed ? StreamTerminalStatus::COMPLETED : StreamTerminalStatus::FAILED,
                $this->storedState($row),
                $meta,
            );
        } catch (\Throwable $e) {
            // A rejected write can mean that another writer stored the end.
            $stored = rescue(function () use ($streamId): bool {
                $store = app(StreamStoreInterface::class);

                return RunEndMarker::endsStream(RunEndMarker::lastEvent($store, $streamId, $store->lastSeq($streamId)));
            }, false, false);
            $stored ? RunEndMarker::framesStored($row->id) : RunEndEvent::report($e);
        }
    }

    /**
     * Fires the run end event again, from the row and the marker, in a continued trace segment.
     *
     * @param  array<string, mixed>  $data  the marker's end_pending
     * @return bool false when the event was not claimed
     */
    private function replayRunEndEvent(\stdClass $row, array $data): bool
    {
        // Built before the claim: what throws here leaves the event for a later pass.
        [$event, $interruptExpired] = $this->replayedEvents($row, $data);

        $exporter = $this->boundTraceExporter();
        $traced = (bool) rescue(fn () => $exporter?->isEnabled(), false);
        if ($traced) {
            // A completion's segment starts where its run did, so the root span ends when the run completed.
            $startedAt = $event instanceof GraphExecutionCompleted ? TraceTime::addMs($event->completedAt, -$event->duration * 1000) : null;
            rescue(fn () => $exporter->resumeTrace($row->id, $row->graph_name, 'continued', $startedAt));
        }

        try {
            $listenerError = RunEndEvent::fire($event);
            if ($listenerError !== null) {
                RunEndEvent::report($listenerError);
            }
            $claimed = ! RunEndMarker::withheld($row->id);
            if ($interruptExpired !== null) {
                $this->fireAndReport($interruptExpired); // under the failure's claim: held back with it
            }

            return $claimed;
        } finally {
            if ($traced) {
                rescue(fn () => $exporter->flush($row->id));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data  the marker's end_pending
     * @return array{0: GraphExecutionCompleted|GraphExecutionFailed|GraphExecutionSkipped, 1: InterruptExpired|null}
     */
    private function replayedEvents(\stdClass $row, array $data): array
    {
        if ($data['outcome'] === 'skipped') {
            return [new GraphExecutionSkipped($row->id, $row->graph_name, (string) $data['reason']), null];
        }
        $state = State::fromArray($this->storedState($row));
        if ($data['outcome'] === 'completed') {
            return [new GraphExecutionCompleted($row->id, $row->graph_name, $state, new \DateTimeImmutable((string) $row->completed_at), (float) $row->duration, [], $data['span']), null];
        }

        $reason = $data['reason'];
        $interrupt = $data['interrupt_id'] !== null ? InterruptRecord::query()->find($data['interrupt_id']) : null;
        $error = match (true) {
            in_array($reason, [StaleExecutionException::REASON_QUEUED, StaleExecutionException::REASON_RUNNING], true) => new StaleExecutionException($row->id, $reason, (int) $data['stale_seconds']),
            $reason === InterruptExpiredException::REASON && $interrupt instanceof InterruptRecord => new InterruptExpiredException($interrupt),
            default => new RecoveredRunEndException($row->id, (string) ($data['error']['class'] ?? ''), (string) ($data['error']['message'] ?? '')),
        };

        $expiresAt = $interrupt?->getAttribute('expires_at');

        return [
            new GraphExecutionFailed($row->id, $row->graph_name, $state, $error, 0.0, $data['span'], $reason),
            $interrupt instanceof InterruptRecord ? new InterruptExpired(
                interruptId: (int) $interrupt->interruptId(),
                executionId: $row->id,
                graphName: (string) $interrupt->graphName(),
                nodeName: (string) $interrupt->nodeName(),
                checkpointId: (string) $interrupt->checkpointId(),
                expiresAt: $expiresAt instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($expiresAt) : null,
                occurredAt: new \DateTimeImmutable,
            ) : null,
        ];
    }

    /** @return array<string, mixed> the row's final state, else its initial state, as stored */
    private function storedState(\stdClass $row): array
    {
        return json_decode((string) ($row->final_state ?? $row->initial_state ?? '[]'), true) ?? [];
    }
}
