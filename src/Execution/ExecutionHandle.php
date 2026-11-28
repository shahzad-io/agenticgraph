<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Execution;

use Illuminate\Support\Facades\Route;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\GraphExecutionCompleted;
use Shahzad\AgenticGraph\Events\GraphExecutionFailed;
use Shahzad\AgenticGraph\Exceptions\ExecutionEndedException;
use Shahzad\AgenticGraph\Exceptions\InterruptExpiredException;
use Shahzad\AgenticGraph\Exceptions\InterruptPersistenceDisabledException;
use Shahzad\AgenticGraph\Jobs\ResumeExecutionJob;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Streaming\Sinks\BroadcastSink;
use Shahzad\AgenticGraph\Streaming\StreamDescriptor;
use Shahzad\AgenticGraph\Streaming\StreamHandle;
use Shahzad\AgenticGraph\Streaming\StreamOptions;
use Shahzad\AgenticGraph\Streaming\StreamResumption;
use Shahzad\AgenticGraph\Streaming\StreamToken;

final class ExecutionHandle
{
    use ResolvesFailedInterrupt;

    private ExecutionStatus $status;

    private ?StateContract $finalState;

    public function __construct(
        private readonly string $executionId,
        private readonly ExecutionOptions $options,
        private readonly GraphExecutor $executor,
        private readonly ExecutionStore $store,
        private readonly ExecutionStatusResolver $resolver,
        private readonly CheckpointManager $checkpoints,
        private readonly ?StreamHandle $streamHandle = null,
        ?ExecutionStatus $status = null,
        ?StateContract $finalState = null,
        private readonly ?string $streamId = null
    ) {
        $this->status = $status ?? ExecutionStatus::RUNNING;
        $this->finalState = $finalState;
    }

    public function id(): string
    {
        return $this->executionId;
    }

    public function streamId(): ?string
    {
        $streamId = $this->streamId;
        if ($streamId === null || $streamId === '') {
            $streamId = $this->streamHandle?->streamId();
        }

        if ($streamId === null || $streamId === '') {
            $record = $this->store->get($this->executionId);
            $streamId = $record?->streamId;
        }

        $interrupt = $this->pendingInterrupt();
        if ($interrupt !== null) {
            $metadata = $interrupt->metadata();
            $candidate = $metadata['stream_id'] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $streamId = $candidate;
            }
        }

        if ($streamId === null || $streamId === '') {
            return null;
        }

        return $streamId;
    }

    public function status(): ExecutionStatus
    {
        return $this->status;
    }

    public function isSync(): bool
    {
        return $this->options->mode === ExecutionMode::SYNC;
    }

    public function isAsync(): bool
    {
        return $this->options->mode === ExecutionMode::ASYNC;
    }

    public function refresh(): ExecutionHandle
    {
        $resolved = $this->resolver->resolve($this->executionId);
        if ($resolved !== null) {
            $this->status = $resolved;
        }
        if (in_array($this->status, [ExecutionStatus::COMPLETED, ExecutionStatus::INTERRUPTED], true) && $this->finalState === null) {
            $this->finalState = $this->loadPersistedFinalState();
        }

        return $this;
    }

    public function wait(?int $timeout = null): ExecutionHandle
    {
        if ($this->isSync()) {
            return $this;
        }

        $start = microtime(true);
        while (true) {
            $this->refresh();
            if (in_array($this->status, [ExecutionStatus::COMPLETED, ExecutionStatus::FAILED, ExecutionStatus::INTERRUPTED], true)) {
                return $this;
            }
            if ($timeout !== null && (microtime(true) - $start) >= $timeout) {
                return $this;
            }
            usleep(100000);
        }
    }

    public function stream(): StreamDescriptor
    {
        $mode = $this->options->streaming;

        if ($mode === StreamingMode::NONE) {
            return StreamDescriptor::none();
        }

        if ($this->options->mode === ExecutionMode::SYNC && $mode === StreamingMode::ITERATOR) {
            return new StreamDescriptor(
                streamId: $this->streamId(),
                streamUrl: null,
                inline: $this->streamHandle?->getIterator(),
                mode: $mode,
            );
        }

        // Sync or async: a sync run with SSE or broadcast has a stored stream too, the replay and SSE routes read it.
        $streamId = $this->resolveStreamId();
        $token = $streamId === null ? null : $this->tokenFor($streamId);
        $routes = $streamId !== null && config('agenticgraph.streaming.routes.enabled', true) && Route::has(StreamDescriptor::ROUTE_NAME);

        return new StreamDescriptor(
            streamId: $streamId,
            // execution_id lets the route send final_state on replay_unavailable.
            streamUrl: $routes ? route(StreamDescriptor::ROUTE_NAME, ['streamId' => $streamId, 'execution_id' => $this->id(), 'token' => $token]) : null,
            inline: null,
            mode: $mode,
            token: $token,
            replayUrl: $routes ? route(StreamDescriptor::REPLAY_ROUTE_NAME, ['streamId' => $streamId, 'token' => $token]) : null,
            authUrl: $routes ? route(StreamDescriptor::AUTH_ROUTE_NAME, ['streamId' => $streamId]) : null,
            channel: $this->broadcastChannel(),
        );
    }

    private function resolveStreamId(): ?string
    {
        return $this->streamId();
    }

    /**
     * A fresh stream token for this handle's stream, for the SSE, replay and channel auth routes. Call it again to
     * refresh (on page load, or on resume after an interrupt). Null when the handle has no stream.
     */
    public function streamToken(): ?string
    {
        $streamId = $this->streamId();

        return $streamId === null ? null : $this->tokenFor($streamId);
    }

    private function tokenFor(string $streamId): ?string
    {
        return StreamToken::issue($streamId, $this->id(), (int) config('agenticgraph.streaming.token.ttl', 3600));
    }

    public function getFinalState(): StateContract
    {
        if (! in_array($this->status, [ExecutionStatus::COMPLETED, ExecutionStatus::INTERRUPTED], true)) {
            throw new NotYetCompleteException('Execution is not complete.');
        }
        if ($this->finalState !== null) {
            return $this->finalState;
        }

        $finalState = $this->loadPersistedFinalState();
        if ($finalState !== null) {
            return $finalState;
        }

        throw new \RuntimeException('Final state is unavailable.');
    }

    public function latestState(): ?StateContract
    {
        if ($this->finalState !== null) {
            return $this->finalState;
        }

        return $this->loadPersistedFinalState();
    }

    public function checkpoint(): ?Checkpoint
    {
        return $this->checkpoints->getLatestForExecution($this->executionId);
    }

    public function replayFrom(int $cursor, int $limit = 100): \Iterator
    {
        $streamId = $this->streamId();
        if ($streamId === null) {
            return new \ArrayIterator([]);
        }

        $fromSeq = max(1, $cursor + 1);

        return app(StreamStoreInterface::class)->readFrom($streamId, $fromSeq, $limit);
    }

    public function error(): ?string
    {
        if (! $this->isFailed()) {
            return null;
        }

        return $this->store->get($this->executionId)?->error;
    }

    public function broadcastChannel(): ?string
    {
        if ($this->options->streaming !== StreamingMode::BROADCAST) {
            return null;
        }

        $streamId = $this->streamId();
        if ($streamId === null || $streamId === '') {
            return null;
        }

        return BroadcastSink::channelName($streamId);
    }

    public function isInterrupted(): bool
    {
        return $this->status === ExecutionStatus::INTERRUPTED;
    }

    public function isCompleted(): bool
    {
        return $this->status === ExecutionStatus::COMPLETED;
    }

    public function isFailed(): bool
    {
        return $this->status === ExecutionStatus::FAILED;
    }

    public function isRunning(): bool
    {
        return $this->status === ExecutionStatus::RUNNING;
    }

    public function isQueued(): bool
    {
        return $this->status === ExecutionStatus::QUEUED;
    }

    public function pendingInterrupt(): ?InterruptRecord
    {
        return InterruptRecord::query()
            ->forExecution($this->executionId)
            ->pending()
            ->latest('id')
            ->first();
    }

    public function interruptReason(): ?string
    {
        if (! $this->isInterrupted()) {
            return null;
        }

        $pending = $this->pendingInterrupt();
        if ($pending !== null) {
            return $pending->reason();
        }

        $checkpoint = $this->interruptAnchorCheckpoint();

        return is_string($checkpoint?->metadata['interrupt_reason'] ?? null)
            ? $checkpoint->metadata['interrupt_reason']
            : null;
    }

    public function checkpointId(): ?string
    {
        if (! $this->isInterrupted()) {
            return null;
        }

        return $this->resumeAnchorCheckpointId();
    }

    public function interruptedAtNode(): ?string
    {
        if (! $this->isInterrupted()) {
            return null;
        }

        $pending = $this->pendingInterrupt();
        if ($pending !== null) {
            return $pending->nodeName();
        }

        return $this->interruptAnchorCheckpoint()?->currentNode;
    }

    public function resume(mixed $input): ExecutionHandle
    {
        if ($this->isAsync()) {
            if (! (bool) config('agenticgraph.interrupts.persistence_enabled', true)) {
                throw new InterruptPersistenceDisabledException;
            }

            $interrupt = $this->pendingInterrupt();
            if ($interrupt === null || ! $interrupt->markResolving()) {
                InterruptExpiredException::throwIfExpired($this->resumeAnchorCheckpointId() ?? $interrupt?->checkpointId(), $this->executionId);

                return $this->refresh();
            }

            $interruptId = $interrupt->interruptId();
            if ($interruptId === null) {
                throw new \RuntimeException('Interrupt id is missing.');
            }
            dispatch(new ResumeExecutionJob($interruptId, $input));

            return new self(
                executionId: $this->executionId,
                options: $this->options,
                executor: $this->executor,
                store: $this->store,
                resolver: $this->resolver,
                checkpoints: $this->checkpoints,
                status: ExecutionStatus::RUNNING,
                streamId: $this->streamId(),
            );
        }

        $checkpointId = $this->resumeAnchorCheckpointId();
        InterruptExpiredException::throwIfExpired($checkpointId, $this->executionId);

        $checkpoint = $checkpointId !== null
            ? $this->checkpoints->load($checkpointId)
            : $this->checkpoints->getLatestForExecution($this->executionId);
        if ($checkpoint === null) {
            throw new \RuntimeException('No interrupt checkpoint found for execution.');
        }

        // Found before the run: a failed or finished resume tells the interrupt handler about this record.
        $resumed = $this->openInterruptForCheckpoint($checkpoint->id);
        $completed = false; // This resume completed the run: set before its completion listeners run.

        // The run's end is stored with its interrupt before any listener of that end runs, as in a queued resume.
        $resolveBeforeListeners = function (GraphExecutionCompleted|GraphExecutionFailed $event) use ($checkpoint, $input, &$completed): void {
            if ($event instanceof GraphExecutionCompleted) {
                $completed = true;
                $this->resolvePendingInterruptForCheckpoint($checkpoint->id, $input);

                return;
            }
            $interrupt = $this->openInterruptForCheckpoint($checkpoint->id);
            if ($interrupt !== null) {
                $this->resolveAsFailed($interrupt, $event->exception);
            }
        };

        $handle = null;
        try {
            if ($this->options->streaming === StreamingMode::NONE) {
                $state = RunEndEvent::beforeListeners($checkpoint->executionId, $resolveBeforeListeners, fn () => $this->executor->resumeWithInput($checkpoint->id, $input));
            } else {
                $streamOptions = StreamOptions::fromExecution(
                    $this->options,
                    delivery: $this->options->streaming->value,
                );
                $handle = RunEndEvent::beforeListeners($checkpoint->executionId, $resolveBeforeListeners, fn () => app(StreamResumption::class)->resumeStream($checkpoint->id, $input, $streamOptions));
                $state = $handle->getFinalState();
            }
        } catch (\Throwable $e) {
            $this->endFailedSyncResume($resumed, $checkpoint->id, $input, $completed, $e);

            throw $e;
        }

        $this->resolvePendingInterruptForCheckpoint($checkpoint->id, $input);
        $this->tellHandlerResolved($resumed, $input);

        if ($handle === null) {
            $status = $state->hasInterrupt() ? ExecutionStatus::INTERRUPTED : ExecutionStatus::COMPLETED;

            return new self(
                executionId: $checkpoint->executionId,
                options: $this->options,
                executor: $this->executor,
                store: $this->store,
                resolver: $this->resolver,
                checkpoints: $this->checkpoints,
                status: $status,
                finalState: $status === ExecutionStatus::COMPLETED ? $state : null
            );
        }

        $status = $state->hasInterrupt() ? ExecutionStatus::INTERRUPTED : ExecutionStatus::COMPLETED;

        return new self(
            executionId: $handle->executionId(),
            options: $this->options,
            executor: $this->executor,
            store: $this->store,
            resolver: $this->resolver,
            checkpoints: $this->checkpoints,
            streamHandle: $handle,
            status: $status,
            finalState: $status === ExecutionStatus::COMPLETED ? $state : null,
            streamId: $handle->streamId()
        );
    }

    /**
     * The interrupt of a sync resume that threw, by the rule of ResumeExecutionJob. Nothing here replaces the run's
     * error, which the caller throws.
     */
    private function endFailedSyncResume(?InterruptRecord $interrupt, string $checkpointId, mixed $input, bool $completed, \Throwable $e): void
    {
        if ($interrupt === null || $e instanceof ExecutionEndedException || $e instanceof InterruptExpiredException) {
            return;
        }

        try {
            $interrupt->refresh();
            $status = app(ExecutionRepository::class)->getStatus((string) $interrupt->executionId());
            if ($status === 'completed') {
                // What failed came after the end, for example a completion listener: the resume itself succeeded.
                if ($completed) {
                    $this->resolvePendingInterruptForCheckpoint($checkpointId, $input);
                    $this->tellHandlerResolved($interrupt, $input);
                }

                return;
            }
            if ($status === 'failed') {
                $this->resolveAsFailed($interrupt, $e);
            } elseif ($interrupt->status() === 'pending') {
                $interrupt->markPending(['last_error' => $this->errorDetails($e)]);
            }
            $this->tellHandlerFailed($interrupt, $e);
        } catch (\Throwable $bookkeepingError) {
            RunEndEvent::report($bookkeepingError);
        }
    }

    /** The resume succeeded, so what the handler throws is reported and the caller still gets the handle. */
    private function tellHandlerResolved(?InterruptRecord $interrupt, mixed $input): void
    {
        if ($interrupt === null) {
            return;
        }

        try {
            $this->resolveInterruptHandler()?->resolved($interrupt->refresh(), ['input' => $input]);
        } catch (\Throwable $handlerError) {
            RunEndEvent::report($handlerError);
        }
    }

    private function resumeAnchorCheckpointId(): ?string
    {
        $pending = $this->pendingInterrupt();
        if ($pending?->checkpointId() !== null) {
            return $pending->checkpointId();
        }

        if ($this->finalState !== null && $this->finalState->hasInterrupt()) {
            return $this->finalState->getInterruptCheckpointId();
        }

        $state = $this->latestState();
        if ($state?->hasInterrupt()) {
            return $state->getInterruptCheckpointId();
        }

        return null;
    }

    private function interruptAnchorCheckpoint(): ?Checkpoint
    {
        $checkpointId = $this->resumeAnchorCheckpointId();
        if ($checkpointId === null) {
            return null;
        }

        return $this->checkpoints->load($checkpointId);
    }

    private function resolvePendingInterruptForCheckpoint(string $checkpointId, mixed $input): void
    {
        $interrupt = $this->openInterruptForCheckpoint($checkpointId);

        if ($interrupt === null) {
            return;
        }

        $metadata = $interrupt->metadata();
        $interrupt->resolve(['input' => $input], $metadata['user_id'] ?? null);
    }

    private function openInterruptForCheckpoint(string $checkpointId): ?InterruptRecord
    {
        return InterruptRecord::query()
            ->where('checkpoint_id', $checkpointId)
            ->whereIn('status', ['pending', 'resolving'])
            ->latest('id')
            ->first();
    }

    private function loadPersistedFinalState(): ?StateContract
    {
        $record = $this->store->get($this->executionId);
        if ($record?->finalState !== null) {
            return State::fromArray($record->finalState);
        }

        if ($this->status !== ExecutionStatus::INTERRUPTED) {
            return null;
        }

        $pending = $this->pendingInterrupt();
        if ($pending?->checkpointId() !== null) {
            $checkpoint = $this->checkpoints->load($pending->checkpointId());
            if ($checkpoint !== null) {
                $state = $checkpoint->state;
                if ($state->hasInterrupt()) {
                    return $state;
                }

                $reason = $pending->reason() ?? $checkpoint->metadata['interrupt_reason'] ?? 'Interrupted';

                return $state->setInterrupt($reason, $checkpoint->id);
            }
        }

        $checkpoint = $this->checkpoints->getLatestForExecution($this->executionId);
        if ($checkpoint === null) {
            return null;
        }

        $state = $checkpoint->state;
        if ($state->hasInterrupt()) {
            return $state;
        }

        $reason = $checkpoint->metadata['interrupt_reason'] ?? 'Interrupted';

        return $state->setInterrupt($reason, $checkpoint->id);
    }
}
