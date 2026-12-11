<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Execution\ExecutionCoordinator;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\ParallelExecutionCoordinator;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Nodes\AbstractNode;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadStore;

class FxPlainWriteOne extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('shared.a', 1);
    }
}

class FxPlainWriteTwo extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('shared.b', 2);
    }
}

beforeEach(fn () => FxHookNode::$before = null); // a static that other tests set; the fan-out graphs start with that node

function fxFreshExecutors(): void
{
    foreach ([ParallelExecutionCoordinator::class, ExecutionCoordinator::class, GraphExecutor::class] as $service) {
        app()->forgetInstance($service);
    }
}

it('merges branches that write different thread fields, and saves both', function () {
    fxFanOutGraph('fx-par-diff', FxGoalBranch::class, FxStallBranch::class);

    $handle = AgenticGraph::run('fx-par-diff', new State, thread: 'conv-1');

    $final = $handle->getFinalState();
    expect($final->get('thread'))->toBe(['goal' => 'refund', 'stall' => 2, 'pending' => null])
        ->and($final->get('seen_goal'))->toBe('refund')
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 2, 'pending' => null])
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1)
        ->and(DB::table('agenticgraph_executions')->where('id', $handle->id())->value('status'))->toBe('completed');
});

it('merges the same way when the branch that writes the later field comes first', function () {
    fxFanOutGraph('fx-par-rev', FxStallBranch::class, FxGoalBranch::class);

    AgenticGraph::run('fx-par-rev', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 2, 'pending' => null]);
});

it('keeps a field that no branch wrote, at the value the thread had before the fan-out', function () {
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'order', 'stall' => 5, 'pending' => null], 0);
    fxFanOutGraph('fx-par-keep', FxGoalBranch::class, FxGoalBranch::class);

    AgenticGraph::run('fx-par-keep', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'stall' => 5, 'pending' => null]);
});

it('lets the last branch win when two branches write one field, and logs the collision warning', function () {
    fxFanOutGraph('fx-par-same', FxGoalBranch::class, FxOtherGoalBranch::class);
    Log::spy();
    fxFreshExecutors();

    AgenticGraph::run('fx-par-same', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1')['goal'])->toBe('login');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'last-write-wins')
        && ($context['key'] ?? null) === 'thread.goal'
        && ($context['kept_branch'] ?? null) === 'b2'
        && ($context['colliding_branches'] ?? null) === ['b1', 'b2'])->once();
});

it('logs no collision warning when the branches write different thread fields', function () {
    fxFanOutGraph('fx-par-quiet', FxGoalBranch::class, FxStallBranch::class);
    Log::spy();
    fxFreshExecutors();

    AgenticGraph::run('fx-par-quiet', new State, thread: 'conv-1');

    Log::shouldNotHaveReceived('warning', fn (string $message) => str_contains($message, 'last-write-wins'));
});

it('treats a graph without a thread as before: a key that two branches write still collides on the key', function () {
    AgenticGraph::register('fx-par-plain', GraphBuilder::create('fx-par-plain')
        ->addNode('start', FxHookNode::class)
        ->addNode('b1', FxPlainWriteOne::class)
        ->addNode('b2', FxPlainWriteTwo::class)
        ->addNode('join', FxHookNode::class)
        ->addConditionalEdge('start', new FxFanOutRouter)
        ->addJoin(['b1', 'b2'], 'join')
        ->addEdge('b1', 'join')
        ->addEdge('b2', 'join')
        ->setEntryPoint('start')
        ->addExitPoint('join')
        ->build());

    $final = AgenticGraph::run('fx-par-plain', new State(['shared' => ['a' => 0, 'b' => 0]]))->getFinalState();

    // The old merge: the later branch carries the old value of 'a', so branch 1's write is lost. Not changed by 0.6.
    expect($final->get('shared'))->toBe(['a' => 0, 'b' => 2]);
});
