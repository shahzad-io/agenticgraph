<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Golden files: a recorded result that a later version must reproduce. The files in tests/fixtures/golden were made
 * on 0.5.1 (main), before any 0.6 code. Record again only on purpose: AGENTICGRAPH_UPDATE_GOLDEN=1 vendor/bin/pest.
 *
 * @param  array<mixed>  $actual  JSON-safe data, with every id and time already replaced by the caller
 */
function expectGolden(string $name, array $actual): void
{
    $path = __DIR__.'/../fixtures/golden/'.$name.'.json';
    $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

    if (getenv('AGENTICGRAPH_UPDATE_GOLDEN') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $json);
    }

    expect(is_file($path))->toBeTrue("Golden file {$name}.json is missing: record it on main with AGENTICGRAPH_UPDATE_GOLDEN=1.");
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
    expect(json_encode(sortedKeys($actual), $flags))
        ->toBe(json_encode(sortedKeys(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)), $flags));
}

/**
 * The value with the keys of every JSON object sorted, and list order kept. MySQL stores a JSON object with its keys
 * sorted, so a compare of data read back from a JSON column must not count key order.
 */
function sortedKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    $value = array_map(sortedKeys(...), $value);
    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/**
 * Replaces what changes from run to run: ids, times and durations. A key that is not in the list stays as it is.
 *
 * @param  array<mixed>  $data
 * @return array<mixed>
 */
function goldenScrub(array $data, string $executionId): array
{
    $volatile = ['created_at', 'updated_at', 'started_at', 'completed_at', 'interrupted_at', 'duration', 'occurredAt', 'startedAt', 'durationMs', 'timestamp', 'start_time'];
    $out = [];
    foreach ($data as $key => $value) {
        if (is_string($key) && in_array($key, $volatile, true)) {
            $out[$key] = $value === null ? null : '<time>';

            continue;
        }
        if (is_array($value)) {
            $value = goldenScrub($value, $executionId);
        } elseif (is_string($value) && in_array($value[0] ?? '', ['{', '['], true) && is_array($decoded = json_decode($value, true))) {
            // A JSON column: compare it as data, so a time inside it is scrubbed too and the file reads well.
            $value = goldenScrub($decoded, $executionId);
        } elseif (is_string($value)) {
            $value = str_replace($executionId, '<execution>', $value);
            $value = preg_replace('/^span_[0-9a-f]+\.[0-9]+$/', '<span>', $value);
            $value = preg_replace('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', '<uuid>', $value);
            $value = preg_replace('/^[0-9A-HJKMNP-TV-Z]{26}$/', '<ulid>', $value);
        }
        $out[$key] = $value;
    }

    return $out;
}

/**
 * Runs a graph and records everything a guard test compares: the final state (or the error), every non-empty
 * agenticgraph table, and the scalar fields of every package event, in dispatch order. Ids and times are scrubbed.
 *
 * @param  Closure(): array<mixed>  $run  returns the final state as an array, or throws RuntimeException
 * @return array<string, mixed>
 */
function goldenRun(Closure $run): array
{
    $events = [];
    Event::listen('*', function (string $name, array $payload) use (&$events): void {
        if (! str_starts_with($name, 'Shahzad\\AgenticGraph\\Events\\') || ! is_object($payload[0] ?? null)) {
            return;
        }
        $plain = array_filter(get_object_vars($payload[0]), fn (mixed $v): bool => $v === null || is_scalar($v) || (is_array($v) && json_encode($v) !== false));
        $events[] = ['event' => class_basename($name)] + array_map(fn (mixed $v): mixed => $v instanceof DateTimeInterface ? '<time>' : $v, $plain);
    });

    $finalState = null;
    $error = null;
    try {
        $finalState = $run();
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    $tables = [];
    foreach (Schema::getTableListing() as $table) {
        $table = preg_replace('/^.*\./', '', $table);
        if (! str_starts_with($table, 'agenticgraph_') && $table !== 'stream_events') {
            continue;
        }
        $order = Schema::hasColumn($table, 'created_at') ? 'created_at' : 'id';
        $rows = DB::table($table)->orderBy($order)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        if ($table === 'agenticgraph_checkpoints') {
            // MySQL keeps created_at to the second and the id is a uuid, so two checkpoints tie: use their sequence.
            $sequence = fn (array $row): int => json_decode((string) $row['metadata'], true)['checkpoint_sequence'] ?? 0;
            usort($rows, fn (array $a, array $b): int => [$a['created_at'], $sequence($a)] <=> [$b['created_at'], $sequence($b)]);
        }
        if ($rows !== []) {
            $tables[$table] = $rows;
        }
    }
    ksort($tables);

    $executionId = (string) DB::table('agenticgraph_executions')->value('id');

    return goldenScrub(compact('finalState', 'error', 'tables', 'events'), $executionId);
}
