<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Columns, indexes and foreign keys of the package tables, in a stable order.
 *
 * @return array<string, mixed>
 */
function agenticgraphSchema(): array
{
    $schema = [];

    foreach (['agenticgraph_executions', 'agenticgraph_checkpoints', 'stream_events', 'agenticgraph_interrupts', 'agenticgraph_threads'] as $table) {
        $columns = array_map(fn (array $column): array => array_intersect_key($column, array_flip(['name', 'type', 'nullable', 'default'])), Schema::getColumns($table));
        $indexes = array_map(fn (array $index): array => [$index['columns'], $index['unique']], Schema::getIndexes($table));
        $foreignKeys = array_map(fn (array $key): array => [$key['columns'], $key['foreign_table'], $key['on_delete']], Schema::getForeignKeys($table));
        sort($columns);
        sort($indexes);
        sort($foreignKeys);
        $schema[$table] = compact('columns', 'indexes', 'foreignKeys');
    }

    return $schema;
}

/**
 * The tables TestCase created, so `migrate` starts from an empty app database.
 */
function dropAgenticgraphTables(): void
{
    Schema::disableForeignKeyConstraints();

    foreach (['agenticgraph_checkpoints', 'agenticgraph_executions', 'stream_events', 'agenticgraph_interrupts', 'agenticgraph_batch_results', 'agenticgraph_threads', 'migrations'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::enableForeignKeyConstraints();
}

/**
 * The provider names published files when it boots (keeping the name of a file the app already has), so each
 * publish step boots a new application, like a new `php artisan` process. ponytail: the files go to the testbench
 * skeleton's migrations folder, shared by concurrent runs of this suite; a temp database path if that ever bites.
 */
function publishAndMigrate(): void
{
    test()->refreshApplication();
    dropAgenticgraphTables();
    Artisan::call('vendor:publish', ['--tag' => 'agenticgraph-migrations']);
    Artisan::call('migrate');
}

function clearPublishedMigrations(): void
{
    File::delete(File::glob(database_path('migrations/*agenticgraph*.php')));
}

beforeEach(fn () => clearPublishedMigrations());

afterEach(fn () => clearPublishedMigrations());

it('brings an app that published the v0.1.0 migrations to the fresh install schema', function () {
    publishAndMigrate();
    $fresh = agenticgraphSchema();

    clearPublishedMigrations();
    File::copyDirectory(__DIR__.'/../fixtures/migrations-v0.1.0', database_path('migrations'));
    publishAndMigrate();

    expect(agenticgraphSchema())->toBe($fresh);
});

it('guard: rolls every batch back and migrates again, on a fresh install and on an upgraded app', function (bool $upgrade) {
    if ($upgrade) {
        File::copyDirectory(__DIR__.'/../fixtures/migrations-v0.1.0', database_path('migrations'));
    }

    publishAndMigrate();
    $migrated = agenticgraphSchema();

    expect(Artisan::call('migrate:reset'))->toBe(0)
        ->and(Schema::hasTable('agenticgraph_executions'))->toBeFalse()
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(agenticgraphSchema())->toBe($migrated);
})->with(['fresh install' => false, 'upgraded from 0.1.0' => true]);

it('rolls the upgrade migrations back when their columns are already gone', function () {
    foreach (['zzzz_add_checkpoint_node_count_to_agenticgraph_executions_table', 'zzzz_add_execution_options_to_agenticgraph_executions_table', 'zzzz_add_stream_columns_to_agenticgraph_executions_table'] as $name) {
        $migration = include __DIR__."/../../database/migrations/{$name}.php";
        $migration->down();
        $migration->down();
    }

    expect(Schema::hasColumns('agenticgraph_executions', ['checkpoint_node_count', 'execution_options', 'stream_id', 'interrupted_at']))->toBeFalse();
});

const END_MARKER_MIGRATION = 'zzzz_add_end_marker_to_agenticgraph_executions_table';

/** @return list<list<string>> the columns of every index that names an end marker column */
function endMarkerIndexes(): array
{
    return array_values(array_filter(
        array_column(Schema::getIndexes('agenticgraph_executions'), 'columns'),
        fn (array $columns): bool => array_intersect($columns, ['end_pending_at', 'end_claim', 'end_pending']) !== [],
    ));
}

/** @return array<string, bool> column => nullable, for the end marker columns that exist */
function endMarkerColumns(): array
{
    $columns = array_column(Schema::getColumns('agenticgraph_executions'), 'nullable', 'name');
    $columns = array_intersect_key($columns, array_flip(['end_pending_at', 'end_claim', 'end_pending']));
    ksort($columns);

    return $columns;
}

it('creates the three end marker columns and one index on a fresh install', function () {
    publishAndMigrate();

    expect(endMarkerColumns())->toBe(['end_claim' => true, 'end_pending' => true, 'end_pending_at' => true])
        ->and(endMarkerIndexes())->toBe([['end_pending_at']]);
});

it('adds the end marker to a 0.4.x app with runs, and rolls it back alone', function () {
    publishAndMigrate();
    $fresh = agenticgraphSchema();
    clearPublishedMigrations();

    // A 0.4.x app: every migration but the new one.
    test()->refreshApplication();
    dropAgenticgraphTables();
    Artisan::call('vendor:publish', ['--tag' => 'agenticgraph-migrations']);
    File::delete(File::glob(database_path('migrations/*'.END_MARKER_MIGRATION.'.php')));
    Artisan::call('migrate');
    $before = agenticgraphSchema();
    DB::table('agenticgraph_executions')->insert(['id' => 'old-run', 'graph_name' => 'g', 'status' => 'completed']);
    expect(endMarkerColumns())->toBe([]);

    // Upgrade: publish again (the app keeps its files) and migrate.
    File::copy(__DIR__.'/../../database/migrations/'.END_MARKER_MIGRATION.'.php', database_path('migrations/2099_01_01_000000_'.END_MARKER_MIGRATION.'.php'));
    expect(Artisan::call('migrate'))->toBe(0)
        ->and(agenticgraphSchema())->toBe($fresh)
        ->and(DB::table('agenticgraph_executions')->where('id', 'old-run')->value('end_claim'))->toBeNull();

    expect(Artisan::call('migrate:rollback', ['--step' => 1]))->toBe(0)
        ->and(agenticgraphSchema())->toBe($before)
        ->and(DB::table('agenticgraph_executions')->value('id'))->toBe('old-run');

    expect(Artisan::call('migrate'))->toBe(0)->and(agenticgraphSchema())->toBe($fresh);
});

it('guards the end marker migration both ways', function () {
    $migration = include __DIR__.'/../../database/migrations/'.END_MARKER_MIGRATION.'.php';

    $migration->up(); // TestCase already ran it
    $migration->down();
    $migration->down();
    expect(endMarkerColumns())->toBe([])->and(endMarkerIndexes())->toBe([]);

    $migration->up();
    $migration->up();
    expect(endMarkerColumns())->toHaveCount(3)->and(endMarkerIndexes())->toBe([['end_pending_at']]);
});

const THREADS_COLUMNS = ['bytes', 'created_at', 'id', 'last_execution_id', 'schema', 'schema_version', 'state', 'updated_at', 'version'];

it('creates the threads table, with an index on updated_at, on a fresh install and on an app upgraded from 0.1.0', function (bool $upgrade) {
    if ($upgrade) {
        File::copyDirectory(__DIR__.'/../fixtures/migrations-v0.1.0', database_path('migrations'));
    }

    publishAndMigrate();

    $columns = array_column(Schema::getColumns('agenticgraph_threads'), 'nullable', 'name');
    ksort($columns);
    expect(Schema::hasTable('agenticgraph_threads'))->toBeTrue()
        ->and(array_keys($columns))->toBe(THREADS_COLUMNS)
        ->and($columns['last_execution_id'])->toBeTrue()
        ->and($columns['state'])->toBeFalse()
        ->and(array_column(Schema::getIndexes('agenticgraph_threads'), 'columns'))->toContain(['updated_at'])
        ->and(Schema::getForeignKeys('agenticgraph_threads'))->toBe([]);
})->with(['fresh install' => false, 'upgraded from 0.1.0' => true]);

it('guards the threads migration both ways, and leaves the other tables alone', function () {
    $before = agenticgraphSchema();
    $migration = include __DIR__.'/../../database/migrations/zzzz_create_agenticgraph_threads_table.php';

    $migration->up(); // TestCase already ran it
    expect(agenticgraphSchema())->toBe($before);

    $migration->down();
    $migration->down();
    expect(Schema::hasTable('agenticgraph_threads'))->toBeFalse()
        ->and(Schema::hasTable('agenticgraph_executions'))->toBeTrue();

    $migration->up();
    expect(agenticgraphSchema())->toBe($before);
});
