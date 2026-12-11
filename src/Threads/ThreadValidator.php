<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use JsonException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;

/**
 * Checks thread state against its schema, and loads a stored row into the current shape.
 *
 * @internal
 */
final class ThreadValidator
{
    private const DEFAULT_MAX_BYTES = 65536;

    /**
     * The state with every missing field filled from defaults(), in the order of defaults(). Throws
     * ThreadSchemaException for an unknown top-level key, a failed rule, or JSON over threads.max_bytes.
     *
     * @param  class-string<ThreadSchema>  $schema
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function validate(string $schema, string $threadId, array $data): array
    {
        $defaults = $schema::defaults();
        foreach (array_keys($data) as $key) {
            if (! array_key_exists($key, $defaults)) {
                throw new ThreadSchemaException($threadId, 'unknown_field', (string) $key);
            }
        }

        $state = array_merge($defaults, $data);
        $validator = Validator::make($state, $schema::rules());
        if ($validator->fails()) {
            throw new ThreadSchemaException($threadId, 'invalid', (string) array_key_first($validator->errors()->messages()), $validator->errors()->first());
        }

        $max = (int) config('agenticgraph.threads.max_bytes', self::DEFAULT_MAX_BYTES);
        $max = $max > 0 ? $max : self::DEFAULT_MAX_BYTES;
        $bytes = strlen(self::encode($threadId, $state));
        if ($bytes > $max) {
            throw new ThreadSchemaException($threadId, 'too_large', null, "{$bytes} bytes of JSON, the limit is {$max}.");
        }

        return $state;
    }

    /**
     * The state of a thread at the start of a run: the stored row brought to the current version, or the defaults with
     * seed() when there is no row. Throws when the row was saved by newer code.
     *
     * @param  class-string<ThreadSchema>  $schema
     * @return array<string, mixed>
     */
    public static function load(string $schema, string $threadId, ?ThreadSnapshot $stored): array
    {
        if ($stored === null) {
            return self::validate($schema, $threadId, $schema::seed($threadId));
        }

        $current = $schema::version();
        if ($stored->schemaVersion > $current) {
            throw new ThreadSchemaException($threadId, 'schema_newer', null, "The row has schema version {$stored->schemaVersion}, this code has {$current}.");
        }

        $data = $stored->state;
        for ($from = $stored->schemaVersion; $from < $current; $from++) {
            $data = $schema::upgrade($data, $from);
        }

        $unknown = array_diff_key($data, $schema::defaults());
        if ($unknown !== []) {
            if ((bool) config('agenticgraph.logging.enabled', true)) {
                Log::warning('AgenticGraph: the stored thread has fields that its schema does not list. They are dropped.', [
                    'thread_id' => $threadId,
                    'schema' => $schema,
                    'fields' => array_map(strval(...), array_keys($unknown)),
                ]);
            }
            $data = array_diff_key($data, $unknown);
        }

        return self::validate($schema, $threadId, $data);
    }

    /**
     * The top-level fields whose value differs. Key order does not count, list order does.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public static function changedFields(array $before, array $after): array
    {
        $changed = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (array_key_exists($key, $before) !== array_key_exists($key, $after)
                || json_encode(self::canonical($before[$key]), JSON_THROW_ON_ERROR) !== json_encode(self::canonical($after[$key]), JSON_THROW_ON_ERROR)) {
                $changed[] = (string) $key;
            }
        }

        return $changed;
    }

    /**
     * The JSON that is stored, and measured against threads.max_bytes.
     *
     * @param  array<string, mixed>  $state
     */
    public static function encode(string $threadId, array $state): string
    {
        try {
            return $state === [] ? '{}' : json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new ThreadSchemaException($threadId, 'invalid', null, 'The state is not JSON: '.$e->getMessage());
        }
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
