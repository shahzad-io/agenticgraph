<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Exceptions\ExceptionSnapshot;

/**
 * Dispatched when a node execution fails (before retry or final failure). A sync listener gets the node's exception. A
 * queued listener gets a snapshot of it (class, originalClass, message, code, file, line), so an instanceof check for
 * its class does not match there.
 */
class NodeExecutionFailed implements ShouldQueue
{
    use SerializesModels {
        __serialize as private serializeProperties;
    }

    public function __construct(
        public readonly string $executionId,
        public readonly ?string $spanId,
        public readonly string $nodeName,
        public readonly StateContract $state,
        public readonly \Throwable $exception,
        public readonly float $durationMs,
        public readonly int $retryAttempt,
        public readonly bool $willRetry,
        public readonly ?\DateTimeImmutable $startedAt = null,
        public readonly ?string $parentSpanId = null,
        public readonly ?string $nodeType = null,
        // Span id of attempt 1 of this step; shared by every attempt.
        public readonly ?string $attemptOf = null,
        // Where it failed: middleware_before, node or middleware_after.
        public readonly ?string $stage = null,
    ) {}

    /**
     * The exception goes into a queue payload as a snapshot: its trace can hold closures.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return ['exception' => ExceptionSnapshot::of($this->exception)] + $this->serializeProperties();
    }
}
