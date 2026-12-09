<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Nodes\AbstractNode;
use Shahzad\AgenticGraph\State\State;

/**
 * Guard for 0.6: a graph without thread() gives the same final state, the same rows and the same events as 0.5.1.
 * The golden file was recorded on main before any 0.6 code. It must pass before and after.
 */
class NtuFirstNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('visited', ['first'])->set('count', 1)->set('nested.a', 'x');
    }
}

class NtuSecondNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('visited', [...$state->get('visited', []), 'second'])->set('count', $state->get('count') + 1);
    }
}

class NtuFailingNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        throw new RuntimeException('golden failure');
    }
}

/** @return array<string, mixed> */
function ntuRun(string $scenario): array
{
    $builder = GraphBuilder::create("ntu-{$scenario}")->addNode('first', NtuFirstNode::class);
    $builder = $scenario === 'completed'
        ? $builder->addNode('second', NtuSecondNode::class)->addEdge('first', 'second')->setEntryPoint('first')->addExitPoint('second')
        : $builder->addNode('boom', NtuFailingNode::class)->addEdge('first', 'boom')->setEntryPoint('first')->addExitPoint('boom');
    AgenticGraph::register("ntu-{$scenario}", $builder->build());

    return goldenRun(fn (): array => AgenticGraph::run("ntu-{$scenario}", new State(['message' => 'hello']))->getFinalState()->toArray());
}

it('guard: a graph without thread() keeps its final state, rows and events', function (string $scenario) {
    expectGolden("no-thread-{$scenario}", ntuRun($scenario));
})->with(['completed', 'failed']);

it('guard: a graph without thread() writes no thread row', function () {
    ntuRun('completed');

    expect(Schema::hasTable('agenticgraph_threads') ? DB::table('agenticgraph_threads')->count() : 0)->toBe(0);
});
