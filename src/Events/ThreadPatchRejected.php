<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The core refused the state patch of a tool call. The call failed, and the model saw only `ERROR: state update refused`;
 * this event has the reason for the developer. $reason is `bad_path` (the path is not allowed, names a field that the
 * schema does not list, or the operation does not fit the value there), `schema` (the thread would break a rule),
 * `too_large` (it would pass threads.max_bytes) or `concurrent_tool` (a concurrent() tool cannot patch). $field is the
 * path or field that failed, when there is one. Not fired for a refused concurrent tool in a run with no thread.
 */
class ThreadPatchRejected implements ShouldQueue
{
    use SerializesModels;

    /** Bytes that are not valid UTF-8 are replaced: Laravel's queue payload refuses them. */
    public readonly string $message;

    public function __construct(
        public readonly string $executionId,
        public readonly string $threadId,
        public readonly string $node,
        public readonly string $tool,
        public readonly string $reason,
        public readonly ?string $field,
        string $message,
    ) {
        $this->message = mb_scrub($message, 'UTF-8');
    }
}
