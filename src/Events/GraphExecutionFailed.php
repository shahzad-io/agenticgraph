<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Exceptions\ExceptionSnapshot;

/**
 * Dispatched when a graph execution fails. A sync listener gets the run's exception. A queued listener gets a snapshot
 * of it (class, originalClass, message, code, file, line), so an instanceof check for its class does not match there.
 */
class GraphExecutionFailed implements ShouldQueue
{
    use SerializesModels {
        __serialize as private serializeProperties;
    }

    public function __construct(
        public readonly string $executionId,
        public readonly string $graphName,
        public readonly StateContract $state,
        public readonly \Throwable $exception,
        public readonly float $durationMs,
        public readonly ?string $spanId = null,
        /** interrupt_expired, stale_queued or stale_running when agenticgraph:*:expire ended the execution; null otherwise. */
        public readonly ?string $reason = null,
    ) {}

    /**
     * The exception goes into a queue payload as a snapshot: with zend.exception_ignore_args=Off its trace holds the
     * arguments of every frame, and a closure there stops the whole event from being queued.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return ['exception' => ExceptionSnapshot::of($this->exception)] + $this->serializeProperties();
    }
}
