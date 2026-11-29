<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Exceptions;

/**
 * What a queued listener gets in place of the exception of an event (GraphExecutionFailed, NodeExecutionFailed,
 * LlmCallFailed): its class names, message, code, file and line. It has no trace and no previous exception, so it can
 * always be serialized. A trace can hold closures and open connections, and Laravel's queue payload refuses a message
 * with invalid UTF-8.
 *
 * @internal created by the event when it is serialized
 */
final class ExceptionSnapshot extends \Exception
{
    /** The class of the exception that a sync listener gets. */
    public readonly string $class;

    /** The class of the run's own error: $class, or for a replayed run failure RecoveredRunEndException::$originalClass. */
    public readonly string $originalClass;

    private function __construct(\Throwable $e)
    {
        parent::__construct(mb_scrub($e->getMessage(), 'UTF-8'));

        $this->class = $e::class;
        $this->originalClass = $e instanceof RecoveredRunEndException ? $e->originalClass : $e::class;
        $this->code = $e->getCode(); // a string for a PDOException, which the constructor does not take
        $this->file = $e->getFile();
        $this->line = $e->getLine();
        // PHP gave this object the trace of the code that serializes the event.
        (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($this, []);
    }

    /** PHP's Exception::__wakeup() unsets a code that is not an int, so a PDOException code would be lost on the worker. */
    public function __wakeup(): void {}

    /** A snapshot is returned as it is: a queued listener can serialize its event again. */
    public static function of(\Throwable $e): self
    {
        return $e instanceof self ? $e : new self($e);
    }
}
