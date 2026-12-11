<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Tools;

use RuntimeException;

/**
 * A tool call that the guard of the request refused (LlmRequest::guardTools()). The tool handler did not run. The message is
 * what the model sees: `ERROR: ` and the text of the guard, or {@see self::FAILED_CLOSED} when the guard itself threw.
 *
 * @internal
 */
final class GuardRefused extends RuntimeException
{
    public const FAILED_CLOSED = 'ERROR: tool not allowed';

    public static function because(string $reason): self
    {
        return new self('ERROR: '.$reason);
    }

    public static function failedClosed(): self
    {
        return new self(self::FAILED_CLOSED);
    }
}
