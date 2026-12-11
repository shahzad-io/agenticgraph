<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Shahzad\AgenticGraph\Execution\ExecutionRepository;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadSchema;
use Shahzad\AgenticGraph\Threads\ThreadSession;
use Shahzad\AgenticGraph\Threads\ThreadStore;

/**
 * A queued job's missing-row check reads the write connection: a replica that has not caught up must not make a job
 * skip a run that was just committed. Here the replica is an empty SQLite file, so any read sent to it fails.
 */
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ag-split-'.bin2hex(random_bytes(6));
    mkdir($this->dir);
    touch($this->dir.'/write.sqlite');
    touch($this->dir.'/read.sqlite');

    config()->set('database.connections.writer', ['driver' => 'sqlite', 'database' => $this->dir.'/write.sqlite', 'prefix' => '']);
    config()->set('database.default', 'writer');
    foreach (File::allFiles(__DIR__.'/../../database/migrations') as $migration) {
        (include $migration->getRealPath())->up();
    }

    config()->set('database.connections.split', [
        'driver' => 'sqlite',
        'prefix' => '',
        'read' => ['database' => $this->dir.'/read.sqlite'],
        'write' => ['database' => $this->dir.'/write.sqlite'],
    ]);
    config()->set('database.default', 'split');
});

afterEach(function () {
    DB::purge('split');
    DB::purge('writer');
    config()->set('database.default', 'testing');
    File::deleteDirectory($this->dir);
});

it('finds the row through the write connection when the read connection is empty', function () {
    $repo = app(ExecutionRepository::class);
    $repo->queued('exec-split', 'split-graph');

    // Control: the split is in force, a plain read goes to the empty file.
    expect(fn () => DB::table('agenticgraph_executions')->where('id', 'exec-split')->exists())
        ->toThrow(QueryException::class, 'no such table')
        ->and($repo->exists('exec-split'))->toBeTrue()
        ->and($repo->exists('exec-never-written'))->toBeFalse();
});

class SplitThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return ['goal' => 'none'];
    }

    public static function rules(): array
    {
        return ['goal' => ['required', 'string']];
    }
}

it('reads a thread through the write connection when the read connection is empty', function () {
    $store = app(ThreadStore::class);
    $store->save('t-split', SplitThread::class, ['goal' => 'none'], ['goal' => 'refund'], 0);

    // Control: a plain read goes to the empty file. The store must not use it: a late replica would show an old
    // version, and a run that saved against it would fail with a false conflict.
    expect(fn () => DB::table('agenticgraph_threads')->where('id', 't-split')->exists())
        ->toThrow(QueryException::class, 'no such table')
        ->and($store->get('t-split')?->state)->toBe(['goal' => 'refund'])
        ->and($store->get('t-never-written'))->toBeNull();
});

it('opens a thread through the write connection when the read connection is empty', function () {
    $graph = GraphBuilder::create('split-chat')
        ->thread(SplitThread::class)->addNode('a', FxTurnNode::class)->setEntryPoint('a')->addExitPoint('a')->build();
    app(ThreadStore::class)->save('t-open', SplitThread::class, ['goal' => 'none'], ['goal' => 'refund'], 0);

    // A late replica would show no row: the run would then start from the defaults and fail its save with a conflict.
    $opened = ThreadSession::open($graph, new State, 't-open');

    expect($opened->get('thread'))->toBe(['goal' => 'refund'])
        ->and($opened->get('_thread.version'))->toBe(1)
        ->and($opened->get('_thread.id'))->toBe('t-open');
});
