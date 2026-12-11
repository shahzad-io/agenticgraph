<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Tools\StatePatch;

/**
 * The tool patches of one node attempt. The pipeline binds it in the container when an attempt starts (only for a state
 * that has `_thread`) and removes it in a `finally`, as ExecutionContext and StreamContext are bound. A retry gets a new
 * scope, so a failed attempt leaves nothing behind and an inc is never counted twice.
 *
 * Two moments, as the spec says:
 *
 *   accept()  when a tool returns: the patch is applied to the working copy and checked. A bad patch is refused.
 *   replay()  when the attempt ends well: the accepted patches are applied, in order, to the thread of the node's own
 *             output, on top of what the node wrote itself. This is the change that reaches the run.
 *
 * The working copy starts as the thread of the node's input state. It exists so that the check sees the patches of
 * earlier tool calls; the node's own writes are not in it.
 *
 * @internal
 */
final class ThreadScope
{
    /** @var list<StatePatch> */
    private array $patches = [];

    /** @var array<string, string> the JSON of the value that a patch last set to each path, for the collision warning */
    private array $written = [];

    private ?self $outer = null;

    /** @var array<string, mixed> the thread of the node's input state, where the working copy starts */
    private readonly array $start;

    /**
     * @param  class-string<ThreadSchema>  $schema
     * @param  array<string, mixed>  $thread
     */
    private function __construct(
        public readonly string $executionId,
        public readonly string $node,
        public readonly string $threadId,
        private readonly string $schema,
        private array $thread,
    ) {
        $this->start = $thread;
    }

    /** The scope of the attempt that is running, or null outside a thread run. */
    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    /**
     * Starts the scope of an attempt and binds it. Null (and nothing is bound) when the state has no thread.
     */
    public static function enter(StateContract $state, string $executionId, string $node): ?self
    {
        $meta = $state->get('_thread');
        $thread = $state->get('thread');
        $schema = is_array($meta) ? ($meta['schema'] ?? null) : null;
        if (! is_array($thread) || ! is_array($meta) || ! is_string($meta['id'] ?? null) || ! is_string($schema) || ! is_subclass_of($schema, ThreadSchema::class)) {
            return null;
        }

        $scope = new self($executionId, $node, $meta['id'], $schema, $thread);
        $scope->outer = self::current(); // an attempt inside an attempt puts the outer scope back when it ends
        app()->instance(self::class, $scope);

        return $scope;
    }

    public function leave(): void
    {
        $this->outer === null ? app()->forgetInstance(self::class) : app()->instance(self::class, $this->outer);
    }

    /**
     * Checks a patch against the working copy, and keeps it when it is good.
     *
     * @throws PatchRefused with the reason `bad_path`, `schema` or `too_large`
     */
    public function accept(StatePatch $patch): void
    {
        try {
            $next = $patch->apply($this->schema, $this->threadId, $this->thread);
        } catch (ThreadSchemaException $e) {
            throw new PatchRefused('bad_path', $e->field, $e->getMessage());
        }
        try {
            $next = ThreadValidator::validate($this->schema, $this->threadId, $next);
        } catch (ThreadSchemaException $e) {
            throw new PatchRefused($e->reason === 'too_large' ? 'too_large' : 'schema', $e->field, $e->getMessage());
        }

        $this->warnWhenSetTwice($patch);
        $this->thread = $next;
        $this->patches[] = $patch;
    }

    /**
     * Drops the patches accepted so far in this attempt (AbstractNode::forgetToolPatches()). The working copy goes back
     * to the thread of the node's input state. Patches accepted after this still apply.
     */
    public function forget(): void
    {
        [$this->patches, $this->written, $this->thread] = [[], [], $this->start];
    }

    /**
     * The output of the attempt with the accepted patches applied to its thread. A thread that is not an array is left
     * for ThreadSession::check(), which fails the attempt.
     *
     * @throws ThreadSchemaException an operation does not fit what the node wrote
     */
    public function replay(StateContract $output): StateContract
    {
        $thread = $output->get('thread');
        if ($this->patches === [] || ! is_array($thread)) {
            return $output;
        }
        foreach ($this->patches as $patch) {
            $thread = $patch->apply($this->schema, $this->threadId, $thread);
        }

        return $output->set('thread', $thread);
    }

    /** The number of operations in the accepted patches: the `thread.patched` attribute of the node span. */
    public function operations(): int
    {
        return array_sum(array_map(fn (StatePatch $patch): int => count($patch->toArray()), $this->patches));
    }

    /**
     * Two tools that set one path to different values: the last wins, and the developer hears of it once for each
     * collision. The wrapper cannot see where a model step ends, so this counts the whole attempt.
     */
    private function warnWhenSetTwice(StatePatch $patch): void
    {
        foreach ($patch->toArray() as ['op' => $op, 'path' => $path, 'value' => $value]) {
            if ($op !== 'set') {
                continue;
            }
            $json = (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (isset($this->written[$path]) && $this->written[$path] !== $json && (bool) config('agenticgraph.logging.enabled', true)) {
                Log::warning('AgenticGraph: two tool patches set one thread path to different values; last-write-wins kept the later one. Let one tool own a path.', [
                    'execution_id' => $this->executionId,
                    'thread_id' => $this->threadId,
                    'node' => $this->node,
                    'path' => $path,
                ]);
            }
            $this->written[$path] = $json;
        }
    }
}
