<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A run ended well and changed its conversation thread: the new version is stored. Not fired for a run that left the
 * thread as it was. A listener that throws does not change the run: it stays completed and the thread stays saved.
 */
class ThreadSaved implements ShouldQueue
{
    use SerializesModels;

    /**
     * @param  list<string>  $changedFields  top-level field names, never values
     */
    public function __construct(
        public readonly string $executionId,
        public readonly string $graphName,
        public readonly string $threadId,
        public readonly int $fromVersion,
        public readonly int $toVersion,
        public readonly int $bytes,
        public readonly array $changedFields,
        public readonly \DateTimeImmutable $occurredAt,
    ) {}
}
