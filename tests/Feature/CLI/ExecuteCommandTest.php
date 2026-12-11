<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Graph\Graph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Graph\GraphRegistry;
use Shahzad\AgenticGraph\Nodes\AbstractNode;

class ExecNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('done', true);
    }
}

it('executes graph via CLI', function () {
    $graph = GraphBuilder::create('cli-exec')
        ->addNode('start', ExecNode::class)
        ->setEntryPoint('start')
        ->addExitPoint('start')
        ->build();
    app(GraphRegistry::class)->register('cli-exec', $graph);
    $code = Artisan::call('agenticgraph:execute', ['name' => 'cli-exec', '--state' => json_encode(['foo' => 'bar'])]);
    expect($code)->toBe(0);
});

class ExecConfigGraph
{
    public static function build(): Graph
    {
        return GraphBuilder::create('cli-config')
            ->addNode('start', ExecNode::class)
            ->setEntryPoint('start')
            ->addExitPoint('start')
            ->build();
    }
}

it('executes a graph registered in config, not in the registry', function () {
    app(GraphRegistry::class)->clear();
    config()->set('agenticgraph.graphs.cli-config', ExecConfigGraph::class);

    $this->artisan('agenticgraph:execute', ['name' => 'cli-config'])
        ->expectsOutputToContain('"done": true')
        ->assertSuccessful();
});

it('finds a config graph from a fresh process through GraphRegistry::get()', function () {
    app(GraphRegistry::class)->clear();
    config()->set('agenticgraph.graphs.cli-config', ExecConfigGraph::class);

    expect(app(GraphRegistry::class)->get('cli-config'))->toBeInstanceOf(Graph::class)
        ->and(app(GraphRegistry::class)->get('cli-missing'))->toBeNull();
});

it('passes --thread to the run: the second call reads what the first one saved', function () {
    fxGraph('fx-cli-chat', [FxTurnNode::class]);

    $this->artisan('agenticgraph:execute', ['name' => 'fx-cli-chat', '--state' => '{"want":"refund"}', '--thread' => 'conv-1'])
        ->expectsOutputToContain('"seen_goal": "none"')
        ->assertSuccessful();
    $this->artisan('agenticgraph:execute', ['name' => 'fx-cli-chat', '--thread' => 'conv-1'])
        ->expectsOutputToContain('"seen_goal": "refund"')
        ->assertSuccessful();

    expect(fxThreadState('conv-1')['goal'])->toBe('refund')->and((int) fxThreadRow('conv-1')->version)->toBe(1);
});

it('refuses a thread graph without --thread, and --thread on a graph without a schema, before any row is written', function () {
    fxGraph('fx-cli-chat', [FxTurnNode::class]);
    fxGraph('fx-cli-plain', [FxTurnNode::class], schema: null);

    expect(fn () => Artisan::call('agenticgraph:execute', ['name' => 'fx-cli-chat']))->toThrow(LogicException::class, 'needs a thread id')
        ->and(fn () => Artisan::call('agenticgraph:execute', ['name' => 'fx-cli-plain', '--thread' => 'conv-1']))->toThrow(LogicException::class, 'has no thread schema')
        ->and(fn () => Artisan::call('agenticgraph:execute', ['name' => 'fx-cli-chat', '--thread' => '']))->toThrow(InvalidArgumentException::class, 'The thread id must be text')
        ->and(DB::table('agenticgraph_executions')->count())->toBe(0)
        ->and(DB::table('agenticgraph_threads')->count())->toBe(0);
});

it('runs a graph without a thread as before when --thread is not given', function () {
    fxGraph('fx-cli-plain', [FxTurnNode::class], schema: null);

    $this->artisan('agenticgraph:execute', ['name' => 'fx-cli-plain', '--state' => '{"want":"x"}'])->assertSuccessful();

    expect(DB::table('agenticgraph_threads')->count())->toBe(0);
});
