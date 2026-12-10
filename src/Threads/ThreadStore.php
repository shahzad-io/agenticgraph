<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;

/**
 * The table of threads. Outside a run an app reads and deletes a thread here (AgenticGraph::threads()); a run saves
 * through save() with the version it read, so two runs never overwrite each other (optimistic locking).
 *
 * Every read uses the write connection: a replica that is late would show an old version, and a run that saved
 * against it would fail with a false conflict. ponytail: reads never go to a replica; add a flag if a hot read path needs it.
 */
final class ThreadStore
{
    private const TABLE = 'agenticgraph_threads';

    public function get(string $id): ?ThreadSnapshot
    {
        $row = DB::table(self::TABLE)->useWritePdo()->where('id', $id)->first();
        if ($row === null) {
            return null;
        }

        try {
            $state = json_decode((string) $row->state, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ThreadSchemaException($id, 'invalid', null, 'The stored state is not JSON: '.$e->getMessage());
        }
        if (! is_array($state)) {
            throw new ThreadSchemaException($id, 'invalid', null, 'The stored state is not a JSON object.');
        }

        return new ThreadSnapshot(
            id: (string) $row->id,
            version: (int) $row->version,
            state: $state,
            schema: (string) $row->schema,
            schemaVersion: (int) $row->schema_version,
            createdAt: Carbon::parse((string) $row->created_at)->toImmutable(),
            updatedAt: Carbon::parse((string) $row->updated_at)->toImmutable(),
        );
    }

    /**
     * Writes a thread outside a run, for tests and fixtures: the state is filled from defaults() and checked against
     * the schema, and the version moves as a run's save moves it (1 for a new thread, +1 for a change, the same for no
     * change). It overwrites what is stored; a run that loaded the thread before fails its save with a conflict.
     *
     * @param  class-string<ThreadSchema>  $schema
     * @param  array<string, mixed>  $state
     *
     * @throws ThreadSchemaException the state does not fit the schema
     */
    public function put(string $id, string $schema, array $state): ThreadSnapshot
    {
        if (! is_subclass_of($schema, ThreadSchema::class)) {
            throw new InvalidArgumentException("{$schema} is not a ThreadSchema.");
        }
        $state = ThreadValidator::validate($schema, $id, $state);
        $stored = $this->get($id);
        $this->save($id, $schema, $stored === null ? [] : $stored->state, $state, $stored === null ? 0 : $stored->version);

        return $this->get($id) ?? throw new ThreadSchemaException($id, 'invalid', null, 'The thread was not stored.');
    }

    /**
     * Deletes the thread. Copies of its state in run data (final_state, checkpoints) stay until the execution prune.
     */
    public function forget(string $id): bool
    {
        return DB::table(self::TABLE)->where('id', $id)->delete() > 0;
    }

    /**
     * Saves what a run did to a thread, and returns the stored version afterwards.
     *
     * $loaded is the state the run read, $baseVersion its version (0: there was no row). With no change the version
     * stays, only updated_at moves (a thread in use is not pruned), and no row is created. A change is saved only if the
     * stored version is still $baseVersion, else ThreadConflictException is thrown and nothing is written.
     *
     * The caller validates $state first. The save is one statement, so a run that ends in a transaction can call it there.
     *
     * @param  class-string<ThreadSchema>  $schema
     * @param  array<string, mixed>  $loaded
     * @param  array<string, mixed>  $state
     */
    public function save(string $id, string $schema, array $loaded, array $state, int $baseVersion, ?string $executionId = null): int
    {
        if (! is_subclass_of($schema, ThreadSchema::class)) {
            throw new InvalidArgumentException("{$schema} is not a ThreadSchema.");
        }

        if (ThreadValidator::changedFields($loaded, $state) === []) {
            DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);

            return $baseVersion;
        }

        $json = ThreadValidator::encode($id, $state);
        $values = [
            'schema' => $schema,
            'schema_version' => $schema::version(),
            'version' => $baseVersion + 1,
            'state' => $json,
            'bytes' => strlen($json),
            'last_execution_id' => $executionId,
            'updated_at' => now(),
        ];

        if ($baseVersion === 0) {
            try {
                DB::table(self::TABLE)->insert(['id' => $id, 'created_at' => now()] + $values);
            } catch (UniqueConstraintViolationException) {
                // The row was inserted after this run read "no row". Its version is not read: on PostgreSQL a failed
                // statement leaves the surrounding transaction unusable.
                throw new ThreadConflictException($id, 0, null);
            }

            return 1;
        }

        if (DB::table(self::TABLE)->where('id', $id)->where('version', $baseVersion)->update($values) === 0) {
            $found = DB::table(self::TABLE)->useWritePdo()->where('id', $id)->value('version');

            throw new ThreadConflictException($id, $baseVersion, $found === null ? null : (int) $found);
        }

        return $baseVersion + 1;
    }
}
