<?php

use Illuminate\Support\Facades\DB;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Execution\ExecutionStatus;
use Shahzad\AgenticGraph\Execution\ExecutionStore;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadStore;

beforeEach(function () {
    config()->set('agenticgraph.checkpoint.enabled', true);
    // The turn node changes the thread, then the gate node asks for approval.
    fxGraph('fx-gated', [FxTurnNode::class, FxGateNode::class]);
});

function startGated(string $thread, array $input): array
{
    $handle = AgenticGraph::run('fx-gated', new State($input), thread: $thread);

    return [$handle, $handle->getFinalState()->getInterruptCheckpointId()];
}

it('saves nothing while a run waits for approval', function () {
    [$handle, $checkpointId] = startGated('conv-1', ['want' => 'refund']);

    expect(app(ExecutionStore::class)->get($handle->id())->status)->toBe(ExecutionStatus::INTERRUPTED)
        ->and($checkpointId)->not->toBeNull()
        ->and(fxThreadRow('conv-1'))->toBeNull();
});

it('saves the thread when the run ends after the resume', function () {
    [$handle, $checkpointId] = startGated('conv-1', ['want' => 'refund']);

    $final = app(GraphExecutor::class)->resumeWithInput($checkpointId, ['ok' => true]);

    $row = fxThreadRow('conv-1');
    expect($final->get('gate_passed'))->toBeTrue()
        ->and(fxThreadState('conv-1')['goal'])->toBe('refund')
        ->and((int) $row->version)->toBe(1)
        ->and($row->last_execution_id)->toBe($handle->id())
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('completed');
});

it('saves a resumed run against the version it first read', function () {
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    [, $checkpointId] = startGated('conv-1', ['want' => 'refund']);

    app(GraphExecutor::class)->resumeWithInput($checkpointId, ['ok' => true]);

    expect(fxThreadState('conv-1')['goal'])->toBe('refund')->and((int) fxThreadRow('conv-1')->version)->toBe(2);
});

it('fails the resume with a conflict when another run saved the thread in between', function () {
    $store = app(ThreadStore::class);
    $store->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    [$handle, $checkpointId] = startGated('conv-1', ['want' => 'refund']);
    $store->save('conv-1', FxChatThread::class, ['goal' => 'login', 'stall' => 0, 'pending' => null], ['goal' => 'ticket', 'stall' => 0, 'pending' => null], 1, 'other-run');

    try {
        app(GraphExecutor::class)->resumeWithInput($checkpointId, ['ok' => true]);
        $this->fail('The resume must fail.');
    } catch (ThreadConflictException $e) {
        expect($e->expectedVersion)->toBe(1)->and($e->foundVersion)->toBe(2);
    }

    $run = DB::table('agenticgraph_executions')->where('id', $handle->id())->first();
    expect($run->status)->toBe('failed')
        ->and(fxThreadState('conv-1')['goal'])->toBe('ticket')
        ->and(fxThreadRow('conv-1')->last_execution_id)->toBe('other-run');
});
