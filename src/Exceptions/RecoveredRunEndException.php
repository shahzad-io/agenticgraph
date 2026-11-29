<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Exceptions;

use RuntimeException;

/**
 * The exception of a GraphExecutionFailed that agenticgraph:executions:expire replays: the process that ended the run
 * stopped before it fired the event, so only the class name and message of its error are known. getMessage() is the
 * original message. An instanceof check for the original class does not match; compare $originalClass. A queued
 * listener gets a snapshot of this exception, which has the same $originalClass.
 */
final class RecoveredRunEndException extends RuntimeException
{
    public function __construct(
        public readonly string $executionId,
        public readonly string $originalClass,
        public readonly string $originalMessage,
    ) {
        parent::__construct($originalMessage);
    }
}
