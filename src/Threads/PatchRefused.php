<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

use RuntimeException;

/**
 * A tool patch that the core refused. The message is what the model sees; the reason, the field and the detail are
 * for the developer (ThreadPatchRejected and the log). Reasons: `bad_path`, `schema`, `too_large`, `concurrent_tool`.
 *
 * @internal
 */
final class PatchRefused extends RuntimeException
{
    public const MESSAGE = 'ERROR: state update refused';

    public function __construct(public readonly string $reason, public readonly ?string $field, public readonly string $detail)
    {
        parent::__construct(self::MESSAGE);
    }
}
