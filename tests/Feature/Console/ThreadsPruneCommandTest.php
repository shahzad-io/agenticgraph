<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * agenticgraph:threads:prune deletes threads that no run has touched for threads.retention_days. It is off by default.
 */
function pruneThread(string $id, int $idleDays): void
{
    DB::table('agenticgraph_threads')->insert([
        'id' => $id, 'schema' => 'App\\ChatThread', 'schema_version' => 1, 'version' => 1,
        'state' => '{}', 'bytes' => 2, 'last_execution_id' => null,
        'created_at' => now()->subDays(30), 'updated_at' => now()->subDays($idleDays),
    ]);
}

/** @return list<string> */
function remainingThreads(): array
{
    return DB::table('agenticgraph_threads')->orderBy('id')->pluck('id')->all();
}

it('is off by default and says how to turn it on', function () {
    pruneThread('old', 400);

    expect(Artisan::call('agenticgraph:threads:prune'))->toBe(0)
        ->and(Artisan::output())->toContain('Retention is off')->toContain('agenticgraph.threads.retention_days')
        ->and(remainingThreads())->toBe(['old']);
});

it('stays off for retention_days 0 and an empty value', function (mixed $configured) {
    pruneThread('old', 400);
    config()->set('agenticgraph.threads.retention_days', $configured);

    expect(Artisan::call('agenticgraph:threads:prune'))->toBe(0)->and(remainingThreads())->toBe(['old']);
})->with([0, '0', '']);

it('deletes only the threads that were idle longer than --days', function () {
    pruneThread('idle-10', 10);
    pruneThread('idle-3', 3);
    pruneThread('idle-0', 0);

    expect(Artisan::call('agenticgraph:threads:prune', ['--days' => 5]))->toBe(0)
        ->and(Artisan::output())->toContain('Pruned 1 thread(s).')
        ->and(remainingThreads())->toBe(['idle-0', 'idle-3']);
});

it('reads the days from the config when --days is not given', function () {
    pruneThread('idle-10', 10);
    pruneThread('idle-3', 3);
    config()->set('agenticgraph.threads.retention_days', 5);

    Artisan::call('agenticgraph:threads:prune');

    expect(remainingThreads())->toBe(['idle-3']);
});

it('keeps a thread that a run touched after the pass selected it', function () {
    pruneThread('touched', 10);
    pruneThread('idle', 10);
    $touched = false;
    DB::listen(function ($query) use (&$touched) {
        if (! $touched && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'agenticgraph_threads')) {
            $touched = true;
            DB::table('agenticgraph_threads')->where('id', 'touched')->update(['updated_at' => now()]);
        }
    });

    Artisan::call('agenticgraph:threads:prune', ['--days' => 5]);

    expect($touched)->toBeTrue()
        ->and(Artisan::output())->toContain('Pruned 1 thread(s).')
        ->and(remainingThreads())->toBe(['touched']);
});

it('stops the pass at --limit, oldest first', function () {
    foreach ([10, 11, 12, 13, 14] as $idle) {
        pruneThread("idle-{$idle}", $idle);
    }

    Artisan::call('agenticgraph:threads:prune', ['--days' => 5, '--limit' => 2]);

    expect(Artisan::output())->toContain('Pruned 2 thread(s).')
        ->and(remainingThreads())->toBe(['idle-10', 'idle-11', 'idle-12']);
});

it('refuses days that are not a whole number of 1 or more, and deletes nothing', function (string $days) {
    pruneThread('old', 400);

    expect(Artisan::call('agenticgraph:threads:prune', ['--days' => $days]))->toBe(1)
        ->and(Artisan::output())->toContain('whole number of 1 or more')
        ->and(remainingThreads())->toBe(['old']);
})->with(['abc', '0', '-3', '1.5']);

it('fails, logs, and goes on to the next thread when a delete fails', function () {
    pruneThread('a-old', 10);
    pruneThread('b-old', 10);
    Log::spy();
    $failures = 0;
    DB::connection()->beforeExecuting(function (string $query) use (&$failures) {
        if (str_starts_with(strtolower($query), 'delete') && $failures++ === 0) {
            throw new RuntimeException('disk full');
        }
    });

    expect(Artisan::call('agenticgraph:threads:prune', ['--days' => 5]))->toBe(1)
        ->and(Artisan::output())->toContain('Pruned 1 thread(s).')->toContain('1 thread(s) could not be pruned')
        ->and(remainingThreads())->toBe(['a-old']);
    Log::shouldHaveReceived('error')->once();
});
