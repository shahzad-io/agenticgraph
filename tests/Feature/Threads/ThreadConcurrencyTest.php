<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadStore;

beforeEach(function () {
    FxHookNode::$before = null;
    // Run A reads the thread, then its hook node runs another whole run B on the same thread, then A ends.
    fxGraph('fx-a', [FxTurnNode::class, FxHookNode::class]);
    fxGraph('fx-b', [FxTurnNode::class]);
});

afterEach(fn () => Carbon::setTestNow());

it('lets the first of two runs save, and fails the second, when both read version N and both change it', function () {
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    $b = null;
    FxHookNode::$before = function () use (&$b) {
        $b = AgenticGraph::run('fx-b', new State(['want' => 'ticket']), thread: 'conv-1');
    };

    try {
        AgenticGraph::run('fx-a', new State(['want' => 'refund']), thread: 'conv-1');
        $this->fail('Run A must fail.');
    } catch (ThreadConflictException $e) {
        expect($e->expectedVersion)->toBe(1)->and($e->foundVersion)->toBe(2);
    }

    $row = fxThreadRow('conv-1');
    $runA = DB::table('agenticgraph_executions')->where('graph_name', 'fx-a')->first();
    expect(fxThreadState('conv-1')['goal'])->toBe('ticket')
        ->and((int) $row->version)->toBe(2)
        ->and($row->last_execution_id)->toBe($b->id())
        ->and($runA->status)->toBe('failed')
        ->and($runA->final_state)->toBeNull()
        ->and(DB::table('agenticgraph_executions')->where('id', $b->id())->value('status'))->toBe('completed');
});

it('lets a second run save when it starts after the first one ended', function () {
    AgenticGraph::run('fx-b', new State(['want' => 'login']), thread: 'conv-1');
    $second = AgenticGraph::run('fx-b', new State(['want' => 'order']), thread: 'conv-1');

    $row = fxThreadRow('conv-1');
    expect($second->getFinalState()->get('seen_goal'))->toBe('login')
        ->and($second->getFinalState()->get('seen_version'))->toBe(1)
        ->and(fxThreadState('conv-1')['goal'])->toBe('order')
        ->and((int) $row->version)->toBe(2)
        ->and($row->last_execution_id)->toBe($second->id());
});

it('fails the second of two runs that both read no row, and keeps the first insert', function () {
    $b = null;
    FxHookNode::$before = function () use (&$b) {
        $b = AgenticGraph::run('fx-b', new State(['want' => 'ticket']), thread: 'conv-new');
    };

    try {
        AgenticGraph::run('fx-a', new State(['want' => 'refund']), thread: 'conv-new');
        $this->fail('Run A must fail.');
    } catch (ThreadConflictException $e) {
        // The insert race has no version to report: it is not read, because on PostgreSQL the failed INSERT leaves the
        // transaction unusable.
        expect($e->expectedVersion)->toBe(0)->and($e->foundVersion)->toBeNull();
    }

    $runA = DB::table('agenticgraph_executions')->where('graph_name', 'fx-a')->first();
    expect(fxThreadState('conv-new')['goal'])->toBe('ticket')
        ->and((int) fxThreadRow('conv-new')->version)->toBe(1)
        ->and(fxThreadRow('conv-new')->last_execution_id)->toBe($b->id())
        ->and($runA->status)->toBe('failed')
        ->and($runA->final_state)->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
});

it('lets a run that changed nothing end, also when another run saved the thread in between', function () {
    Carbon::setTestNow('2026-03-01 10:00:00');
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    FxHookNode::$before = function () {
        Carbon::setTestNow('2026-03-02 10:00:00');
        AgenticGraph::run('fx-b', new State(['want' => 'ticket']), thread: 'conv-1');
        Carbon::setTestNow('2026-03-03 10:00:00');
    };

    // Run A only reads. It never writes, so it never conflicts.
    $a = AgenticGraph::run('fx-a', new State, thread: 'conv-1');

    $row = fxThreadRow('conv-1');
    expect(DB::table('agenticgraph_executions')->where('id', $a->id())->value('status'))->toBe('completed')
        ->and(fxThreadState('conv-1')['goal'])->toBe('ticket')
        ->and((int) $row->version)->toBe(2)
        ->and(Carbon::parse($row->updated_at)->toDateTimeString())->toBe('2026-03-03 10:00:00');
});

it('also ends a conflicted run as failed when the app has an open transaction, as RefreshDatabase has', function () {
    // The run end is then a savepoint. On PostgreSQL the failed INSERT of the lost race must not poison the outer one.
    $b = null;
    FxHookNode::$before = function () use (&$b) {
        $b = AgenticGraph::run('fx-b', new State(['want' => 'ticket']), thread: 'conv-new');
    };

    DB::transaction(function () {
        try {
            AgenticGraph::run('fx-a', new State(['want' => 'refund']), thread: 'conv-new');
            $this->fail('Run A must fail.');
        } catch (ThreadConflictException $e) {
            expect($e->foundVersion)->toBeNull();
        }

        // Still inside the outer transaction, and still usable.
        $runA = DB::table('agenticgraph_executions')->where('graph_name', 'fx-a')->first();
        expect(DB::transactionLevel())->toBe(1)
            ->and($runA->status)->toBe('failed')
            ->and($runA->final_state)->toBeNull()
            ->and(fxThreadState('conv-new')['goal'])->toBe('ticket');
    });

    expect(DB::transactionLevel())->toBe(0);
});
