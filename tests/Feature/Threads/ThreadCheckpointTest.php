<?php

use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Execution\Checkpoint;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Storage\DatabaseStorage;
use Shahzad\AgenticGraph\Threads\ThreadStore;

beforeEach(function () {
    config()->set('agenticgraph.checkpoint.enabled', true);
    FxFlakyNode::$fail = true;
    fxGraph('fx-flaky', [FxTurnNode::class, FxFlakyNode::class]);
});

/** The checkpoint after the first node of the failed run. */
function checkpointAfterTurn(): Checkpoint
{
    $storage = new DatabaseStorage;
    $row = collect($storage->list('fx-flaky'))->firstWhere('current_node', 'n0');

    return $storage->load($row['id']);
}

it('holds thread and _thread in a checkpoint', function () {
    expect(fn () => AgenticGraph::run('fx-flaky', new State(['want' => 'refund']), thread: 'conv-1'))->toThrow(RuntimeException::class, 'flaky');

    $state = checkpointAfterTurn()->state;
    expect($state->get('thread'))->toBe(['goal' => 'refund', 'stall' => 0, 'pending' => null])
        ->and($state->get('_thread.id'))->toBe('conv-1')
        ->and($state->get('_thread.version'))->toBe(0)
        ->and($state->get('_thread.schema'))->toBe(FxChatThread::class);
});

it('continues a resume from a checkpoint with the thread, and saves it at the end', function () {
    expect(fn () => AgenticGraph::run('fx-flaky', new State(['want' => 'refund']), thread: 'conv-1'))->toThrow(RuntimeException::class);
    expect(fxThreadRow('conv-1'))->toBeNull(); // the failed run saved nothing
    FxFlakyNode::$fail = false;

    $final = app(GraphExecutor::class)->resume(checkpointAfterTurn()->id);

    $row = fxThreadRow('conv-1');
    expect($final->get('flaky_done'))->toBeTrue()
        ->and($final->get('thread.goal'))->toBe('refund')
        ->and(fxThreadState('conv-1')['goal'])->toBe('refund')
        ->and((int) $row->version)->toBe(1);
});

it('saves a reopened run against the base version in its checkpoint', function () {
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    expect(fn () => AgenticGraph::run('fx-flaky', new State(['want' => 'refund']), thread: 'conv-1'))->toThrow(RuntimeException::class);
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'login', 'stall' => 0, 'pending' => null], ['goal' => 'ticket', 'stall' => 0, 'pending' => null], 1, 'other-run');
    FxFlakyNode::$fail = false;

    expect(fn () => app(GraphExecutor::class)->resume(checkpointAfterTurn()->id))->toThrow(ThreadConflictException::class);

    expect(fxThreadState('conv-1')['goal'])->toBe('ticket');
});
