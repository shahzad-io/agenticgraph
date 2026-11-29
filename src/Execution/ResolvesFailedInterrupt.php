<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Execution;

use Shahzad\AgenticGraph\Contracts\InterruptHandlerInterface;

/**
 * How a resume, queued or sync, resolves its interrupt when it fails and tells the interrupt handler.
 *
 * @internal
 */
trait ResolvesFailedInterrupt
{
    private function resolveAsFailed(InterruptRecord $interrupt, \Throwable $e): void
    {
        if ($interrupt->status() === 'resolved') {
            return;
        }
        $metadata = $interrupt->metadata();
        $details = $this->errorDetails($e);
        $interrupt->update(['metadata' => array_merge(is_array($metadata) ? $metadata : [], ['resume_error' => $details, 'last_error' => $details])]);
        $interrupt->resolve(['outcome' => 'failed']);
    }

    private function resolveInterruptHandler(): ?InterruptHandlerInterface
    {
        $handler = config('agenticgraph.interrupts.handler', null);
        if (! $handler) {
            return null;
        }

        $instance = is_string($handler) ? app($handler) : $handler;

        return $instance instanceof InterruptHandlerInterface ? $instance : null;
    }

    /** The resume succeeded, so what the handler throws is reported. */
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

    /** What the handler throws is reported: the caller throws the run's own error. */
    private function tellHandlerFailed(InterruptRecord $interrupt, \Throwable $e): void
    {
        try {
            $this->resolveInterruptHandler()?->failed($interrupt, [
                'error_type' => $e::class,
                'message' => $e->getMessage(),
            ]);
        } catch (\Throwable $handlerError) {
            RunEndEvent::report($handlerError);
        }
    }

    /**
     * @return array{type: string, message: string, occurred_at: string}
     */
    private function errorDetails(\Throwable $e): array
    {
        return ['type' => $e::class, 'message' => $e->getMessage(), 'occurred_at' => now()->toIsoString()];
    }
}
