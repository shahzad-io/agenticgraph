<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

/**
 * The shape of the state that one kind of conversation keeps between runs. Extend it, and attach it to a graph:
 *
 *     final class ChatThread extends ThreadSchema
 *     {
 *         public static function defaults(): array { return ['goal' => 'none', 'stall' => 0]; }
 *         public static function rules(): array { return ['goal' => ['required', 'string'], 'stall' => ['integer', 'min:0']]; }
 *     }
 *
 * The keys of defaults() are the only top-level fields. rules() are Laravel validation rules with dot paths.
 * Raise version() and write upgrade() when you rename, split or retype a field. Adding or removing a field needs
 * neither: a new field is filled from defaults(), a removed one is dropped when the thread loads.
 */
abstract class ThreadSchema
{
    /**
     * Every field with its value for a new thread. Use null for a field that has no value yet.
     *
     * @return array<string, mixed>
     */
    abstract public static function defaults(): array;

    /**
     * @return array<string, mixed> Laravel rules, with dot paths
     */
    abstract public static function rules(): array;

    /** The version of this shape. A row stores the version that saved it. */
    public static function version(): int
    {
        return 1;
    }

    /**
     * Moves stored data one version up: $data has version $from, the result has version $from + 1. The core calls it
     * once for each version between the stored one and version(), in order.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function upgrade(array $data, int $from): array
    {
        return $data;
    }

    /**
     * The start state of a thread that has no row yet, merged over defaults(). Use it to move state that the app keeps
     * elsewhere: the thread then moves on its next run.
     *
     * @return array<string, mixed>
     */
    public static function seed(string $threadId): array
    {
        return [];
    }
}
