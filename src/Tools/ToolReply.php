<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Tools;

use Prism\Prism\ValueObjects\ToolOutput;

/**
 * What a tool returns when it has text for the model and a change to the conversation thread:
 *
 *     ->using(fn (): ToolReply => ToolReply::text('The offer is recorded.', StatePatch::make()->push('offers', 'team')))
 *
 * The model sees the text and never the patch. The core checks the patch when the tool returns: a patch that breaks the
 * thread schema, a path or the size limit fails the tool call, and the model sees `ERROR: state update refused`. An
 * accepted patch reaches the run state when the node attempt ends well, so a failed or retried attempt leaves no patch
 * behind. A tool that fails (it throws, or returns an ERROR text) adds no patch. In a run with no thread the text goes
 * to the model and the patch is only listed in LlmResponse::$patches. A tool that returns a plain string works as before.
 */
final readonly class ToolReply extends ToolOutput
{
    private function __construct(string $text, public ?StatePatch $patch)
    {
        parent::__construct($text);
    }

    public static function text(string $text, ?StatePatch $patch = null): self
    {
        return new self($text, $patch);
    }
}
