<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\ThreadSaved;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Execution\RunEndEvent;
use Shahzad\AgenticGraph\Graph\Graph;

/**
 * The life of a thread inside one run: open() puts it in the state, check() guards it after each node attempt, and
 * commit() saves it with the run end. The state carries everything a later step needs, so a run that was interrupted or
 * failed and resumes in another process saves against the version it first read:
 *
 *   thread   the thread state, a normal state key that nodes read and write
 *   _thread  ['id', 'version' (read at open, 0 = no row), 'schema', 'loaded' (the state as it was read)]
 *
 * @internal
 */
final class ThreadSession
{
    private ?ThreadSaved $saved = null;

    /**
     * @param  class-string<ThreadSchema>  $schema
     * @param  array<string, mixed>  $loaded
     */
    private function __construct(
        private readonly string $executionId,
        private readonly string $graphName,
        private readonly string $threadId,
        private readonly string $schema,
        private readonly int $baseVersion,
        private readonly array $loaded,
        private readonly StateContract $state,
    ) {}

    /**
     * Checks what a run needs before it may start, and reads nothing. A queued run calls it when it is dispatched, so a
     * request that can never run is refused before a row is written or a job is sent; open() calls it again when the run
     * starts. Returns the schema class, or null for a graph without a thread and a run without an id.
     *
     * @return class-string<ThreadSchema>|null
     *
     * @throws InvalidArgumentException a bad id, or a state that has the reserved keys
     * @throws LogicException a thread graph without an id, or an id for a graph without a schema
     */
    public static function assertStartable(Graph $graph, StateContract $state, ?string $threadId): ?string
    {
        if ($threadId !== null) {
            self::checkId($threadId);
        }
        $schema = $graph->threadSchema;
        if ($schema === null && $threadId === null) {
            return null;
        }
        if ($schema === null) {
            throw new LogicException("A thread id was given, but graph '{$graph->name}' has no thread schema. Call GraphBuilder::thread() or leave the id out.");
        }
        if ($threadId === null) {
            throw new LogicException("Graph '{$graph->name}' has a thread schema, so a run needs a thread id. Pass it as the thread argument.");
        }
        foreach (['thread', '_thread'] as $key) {
            if ($state->has($key)) {
                throw new InvalidArgumentException("The state key '{$key}' is reserved for the thread of graph '{$graph->name}'. The core sets it.");
            }
        }

        return $schema;
    }

    /**
     * Starts a run: checks the thread id against the graph, reads the thread (the write connection, a late replica
     * would cause a false conflict) and returns the state with `thread` and `_thread` set. A graph without a schema and
     * a run without a thread id gives the state back as it is.
     *
     * @throws InvalidArgumentException a bad id, or a state that has the reserved keys
     * @throws LogicException a thread graph without an id, or an id for a graph without a schema
     * @throws ThreadSchemaException the stored thread does not fit the schema
     */
    public static function open(Graph $graph, StateContract $state, ?string $threadId): StateContract
    {
        $schema = self::assertStartable($graph, $state, $threadId);
        if ($schema === null || $threadId === null) {
            return $state;
        }

        $snapshot = app(ThreadStore::class)->get($threadId);
        $loaded = ThreadValidator::load($schema, $threadId, $snapshot);

        return $state
            ->set('thread', $loaded)
            ->set('_thread', ['id' => $threadId, 'version' => $snapshot->version ?? 0, 'schema' => $schema, 'loaded' => $loaded]);
    }

    /**
     * The end of a run: null for a graph without a schema. Else the session whose commit() the run end calls.
     *
     * @throws LogicException the graph has a schema, but the state has no thread (a run that started before thread() was added)
     */
    public static function forEnd(Graph $graph, StateContract $state, string $executionId): ?self
    {
        if ($graph->threadSchema === null) {
            return null;
        }
        $meta = $state->get('_thread');
        if (! is_array($meta) || ! is_string($meta['id'] ?? null) || ! is_int($meta['version'] ?? null) || ! is_array($meta['loaded'] ?? null)) {
            throw new LogicException("Graph '{$graph->name}' has a thread schema, but this run has no thread. Start the run with a thread id.");
        }

        return new self($executionId, $graph->name, $meta['id'], $graph->threadSchema, $meta['version'], $meta['loaded'], $state);
    }

    /**
     * Guards the thread after one node attempt. A node may write `thread`; it may not break the schema, drop the
     * thread, or touch `_thread`. Throws ThreadSchemaException, which the pipeline does not retry. Does nothing for a
     * state with no `_thread`.
     */
    public static function check(StateContract $before, StateContract $after): void
    {
        $meta = $before->get('_thread');
        if (! is_array($meta)) {
            return;
        }
        $id = (string) ($meta['id'] ?? '');
        if ($after->get('_thread') !== $meta) {
            throw new ThreadSchemaException($id, 'invalid', '_thread', 'A node must not change or drop the thread metadata.');
        }
        $thread = $after->get('thread');
        if (! is_array($thread)) {
            throw new ThreadSchemaException($id, 'invalid', 'thread', 'The thread state must be an array.');
        }
        $schema = $meta['schema'] ?? null;
        if (! is_string($schema) || ! is_subclass_of($schema, ThreadSchema::class)) {
            throw new ThreadSchemaException($id, 'invalid', '_thread.schema', 'The thread schema class is not there.');
        }
        if (ThreadValidator::changedFields((array) $before->get('thread'), $thread) !== []) {
            ThreadValidator::validate($schema, $id, $thread);
        }
    }

    /**
     * Saves the thread. ExecutionRepository::completed() calls it in the transaction of the run end, after the run row
     * was updated: a conflict, a size error or a database error throws, the transaction rolls back, and the run is
     * not completed.
     *
     * @throws ThreadSchemaException
     * @throws ThreadConflictException
     */
    public function commit(): void
    {
        $thread = $this->state->get('thread');
        if (! is_array($thread)) {
            throw new ThreadSchemaException($this->threadId, 'invalid', 'thread', 'The thread state must be an array.');
        }
        $final = ThreadValidator::validate($this->schema, $this->threadId, $thread);
        $changed = ThreadValidator::changedFields($this->loaded, $final);

        $to = app(ThreadStore::class)->save($this->threadId, $this->schema, $this->loaded, $final, $this->baseVersion, $this->executionId);

        $this->saved = $changed === [] ? null : new ThreadSaved(
            executionId: $this->executionId,
            graphName: $this->graphName,
            threadId: $this->threadId,
            fromVersion: $this->baseVersion,
            toVersion: $to,
            bytes: strlen(ThreadValidator::encode($this->threadId, $final)),
            changedFields: $changed,
            occurredAt: new \DateTimeImmutable,
        );
    }

    /**
     * The thread attributes of the root span of a run that ended, from the state it ended with. Empty for a run with no
     * thread. Names, versions and sizes only: a thread value never goes in an attribute. The outcome is read from the
     * state, as commit() decides it, so the trace needs no state of its own across events:
     *
     *   saved      the run completed and the thread differs from the one it loaded (commit() wrote it)
     *   unchanged  the run completed and the thread is as it was loaded
     *   conflict   the run failed with a ThreadConflictException
     *   not_saved  the run failed for another reason
     *
     * @return array<string, string|int>
     */
    public static function traceAttributes(StateContract $final, ?\Throwable $failure = null): array
    {
        $meta = $final->get('_thread');
        if (! is_array($meta) || ! is_string($meta['id'] ?? null) || ! is_int($meta['version'] ?? null)) {
            return [];
        }
        $attributes = ['thread.id' => $meta['id'], 'thread.version' => $meta['version']];
        if ($failure !== null) {
            return $attributes + ['thread.outcome' => $failure instanceof ThreadConflictException ? 'conflict' : 'not_saved'];
        }

        try {
            $thread = $final->get('thread');
            $schema = $meta['schema'] ?? null;
            if (! is_array($thread) || ! is_array($meta['loaded'] ?? null) || ! is_string($schema) || ! is_subclass_of($schema, ThreadSchema::class)) {
                return $attributes;
            }
            $thread = ThreadValidator::validate($schema, $meta['id'], $thread);
            $changed = ThreadValidator::changedFields($meta['loaded'], $thread);
            if ($changed === []) {
                return $attributes + ['thread.outcome' => 'unchanged'];
            }

            return $attributes + [
                'thread.outcome' => 'saved',
                'thread.saved_version' => $meta['version'] + 1,
                'thread.bytes' => strlen(ThreadValidator::encode($meta['id'], $thread)),
                'thread.changed' => implode(',', $changed),
            ];
        } catch (\Throwable) {
            return $attributes; // A trace must never break a run: the id and the version are all it knows.
        }
    }

    /**
     * Tells listeners that the thread was saved. Call it once the run end is stored. A listener that throws is
     * reported and logged: the run stays completed and the thread stays saved.
     */
    public function announce(Dispatcher $events): void
    {
        if ($this->saved === null) {
            return;
        }
        try {
            $events->dispatch($this->saved);
        } catch (\Throwable $error) {
            try {
                Log::error('AgenticGraph: ThreadSaved listener failed', [
                    'execution_id' => $this->executionId,
                    'thread_id' => $this->threadId,
                    'error_type' => $error::class,
                    'message' => $error->getMessage(),
                ]);
            } catch (\Throwable) {
                // A logger that is down must not stop the end of the run.
            }
            RunEndEvent::report($error);
        }
    }

    /** A thread id is text of 1 to 255 characters with no control character. */
    private static function checkId(string $id): void
    {
        if ($id === '' || mb_strlen($id, 'UTF-8') > 255 || ! mb_check_encoding($id, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $id) === 1) {
            throw new InvalidArgumentException('The thread id must be text of 1 to 255 characters, with no control character.');
        }
    }
}
