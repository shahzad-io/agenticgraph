<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Exceptions;

/**
 * A run tried to save a thread, but another run saved it first. Nothing was written. The app starts the turn again.
 * $foundVersion is the stored version, or null when the row is gone or its version was not read.
 */
final class ThreadConflictException extends ThreadException
{
    public function __construct(
        public readonly string $threadId,
        public readonly int $expectedVersion,
        public readonly ?int $foundVersion,
    ) {
        parent::__construct(sprintf(
            'Thread %s changed while the run was open: the run read version %d, the stored version is %s.',
            $threadId,
            $expectedVersion,
            $foundVersion === null ? 'not there' : (string) $foundVersion,
        ));
    }
}
