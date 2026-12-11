<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Tools;

use Closure;
use InvalidArgumentException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Threads\ThreadSchema;

/**
 * A change to the conversation thread that a tool asks for. A tool cannot read state, so the operations are relative
 * to `thread` and fit what a tool knows: `set`, `forget`, `push` (add to a list) and `inc` (add to an integer).
 * Return it with the text for the model:
 *
 *     ToolReply::text('The offer is recorded.', StatePatch::make()->set('pending', ['kind' => 'team_offer'])->push('offers', 'team')->inc('stall'))
 *
 * Paths are dot paths below `thread`: `pending.kind` is `thread.pending.kind`. A path that is empty, has an empty
 * part, or starts with `thread` or `_thread` is refused. `forget` of a top-level field resets it to its default; of a
 * nested path it removes the key. `push` needs a list, or a field that has no value (null); `inc` needs an integer, or
 * a field that has no value. `push($path, $value, keepLast: 10)` then keeps only the newest 10 items, so a list with a
 * `max` rule does not grow past it. The core checks a patch when the tool returns, and applies it when the node attempt ends
 * well (see ToolReply). A patch that breaks a rule, a path or the size limit is refused as a whole.
 *
 * Immutable: every builder method returns a new patch.
 */
final class StatePatch
{
    /**
     * @param  list<array{op: 'set'|'forget'|'push'|'inc', path: string, value: mixed, keepLast?: positive-int}>  $operations
     */
    private function __construct(private readonly array $operations) {}

    public static function make(): self
    {
        return new self([]);
    }

    public function set(string $path, mixed $value): self
    {
        return $this->with('set', $path, $value);
    }

    public function forget(string $path): self
    {
        return $this->with('forget', $path, null);
    }

    /**
     * Adds $value to the end of the list. With $keepLast, the list then keeps only its newest $keepLast items.
     */
    public function push(string $path, mixed $value, ?int $keepLast = null): self
    {
        if ($keepLast === null) {
            return $this->with('push', $path, $value);
        }
        if ($keepLast < 1) {
            throw new InvalidArgumentException('keepLast must be 1 or more.');
        }

        return new self([...$this->operations, ['op' => 'push', 'path' => $path, 'value' => $value, 'keepLast' => $keepLast]]);
    }

    public function inc(string $path, int $by = 1): self
    {
        return $this->with('inc', $path, $by);
    }

    /**
     * The operations in order, safe for JSON. A push with a limit also has `keepLast`.
     *
     * @return list<array{op: 'set'|'forget'|'push'|'inc', path: string, value: mixed, keepLast?: positive-int}>
     */
    public function toArray(): array
    {
        return $this->operations;
    }

    /**
     * The thread with the operations applied, in order. Throws ThreadSchemaException for a path that is not allowed,
     * a field that the schema does not list (`unknown_field`), or an operation that does not fit the value there
     * (`invalid`, with the path as the field). It does not run the rules of the schema: the caller validates the result.
     *
     * @param  class-string<ThreadSchema>  $schema
     * @param  array<string, mixed>  $thread
     * @return array<string, mixed>
     *
     * @internal
     */
    public function apply(string $schema, string $threadId, array $thread): array
    {
        foreach ($this->operations as $operation) {
            ['op' => $op, 'path' => $path, 'value' => $value] = $operation;
            $keepLast = $operation['keepLast'] ?? null;
            $keys = self::keys($schema, $threadId, $path);
            $fail = fn (string $detail): ThreadSchemaException => new ThreadSchemaException($threadId, 'invalid', $path, $detail);

            // Assign, never spread: a spread would renumber the integer keys of the array.
            $thread = match ($op) {
                'set' => self::update($thread, $keys, true, function (array $node, string $key) use ($value): array {
                    $node[$key] = $value;

                    return $node;
                }, $fail),
                'forget' => self::update($thread, $keys, false, function (array $node, string $key) use ($keys, $schema): array {
                    if (count($keys) === 1) {
                        $node[$key] = $schema::defaults()[$key];
                    } else {
                        unset($node[$key]);
                    }

                    return $node;
                }, $fail),
                'push' => self::update($thread, $keys, true, function (array $node, string $key) use ($value, $keepLast, $fail): array {
                    $list = $node[$key] ?? [];
                    if (! is_array($list) || ! array_is_list($list)) {
                        throw $fail('push needs a list or a field that has no value.');
                    }
                    $list[] = $value;
                    $node[$key] = $keepLast === null ? $list : array_slice($list, -$keepLast);

                    return $node;
                }, $fail),
                'inc' => self::update($thread, $keys, true, function (array $node, string $key) use ($value, $fail): array {
                    $number = $node[$key] ?? 0;
                    if (! is_int($number)) {
                        throw $fail('inc needs an integer or a field that has no value.');
                    }
                    $node[$key] = $number + (int) $value;

                    return $node;
                }, $fail),
            };
        }

        return $thread;
    }

    /**
     * @param  'set'|'forget'|'push'|'inc'  $op
     */
    private function with(string $op, string $path, mixed $value): self
    {
        return new self([...$this->operations, ['op' => $op, 'path' => $path, 'value' => $value]]);
    }

    /**
     * The parts of a path that may be changed.
     *
     * @param  class-string<ThreadSchema>  $schema
     * @return non-empty-list<string>
     */
    private static function keys(string $schema, string $threadId, string $path): array
    {
        $keys = explode('.', $path);
        if (in_array('', $keys, true) || in_array($keys[0], ['thread', '_thread'], true)) {
            throw new ThreadSchemaException($threadId, 'invalid', $path === '' ? null : $path, 'The path is empty, has an empty part, or starts with a reserved key. Paths are relative to thread.');
        }
        if (! array_key_exists($keys[0], $schema::defaults())) {
            throw new ThreadSchemaException($threadId, 'unknown_field', $keys[0]);
        }

        return $keys;
    }

    /**
     * Walks to the object that holds the last part and lets $leaf change it. A missing or null object on the way is
     * created ($create), or left alone (a forget that has nothing to remove); a value that is not an object is an error.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $keys
     * @param  Closure(array<array-key, mixed>, string): array<array-key, mixed>  $leaf
     * @param  Closure(string): ThreadSchemaException  $fail
     * @return array<array-key, mixed>
     */
    private static function update(array $node, array $keys, bool $create, Closure $leaf, Closure $fail): array
    {
        $key = array_shift($keys);
        if ($keys === []) {
            return $leaf($node, $key);
        }
        $child = $node[$key] ?? null;
        if ($child === null && ! $create) {
            return $node;
        }
        if ($child !== null && ! is_array($child)) {
            throw $fail("'{$key}' does not hold an object.");
        }
        $node[$key] = self::update($child ?? [], $keys, $create, $leaf, $fail);

        return $node;
    }
}
