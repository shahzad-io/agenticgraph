<?php

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Nodes\PrismNode;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;
use Shahzad\AgenticGraph\Tools\TerminalResult;

/**
 * Guard for 0.6: a graph with tools and terminal tools, with no thread and no guard, gives the same steps,
 * toolResults, terminalData, rows and events as 0.5.1. The golden file was recorded on main before any 0.6 code.
 * It must pass before and after.
 */
class NtoolsAgentNode extends PrismNode
{
    public function execute(StateContract $state): StateContract
    {
        $tool = fn (string $name, Closure $handler): Tool => (new Tool)->as($name)->for($name)->withStringParameter('q', 'query')->using($handler);
        $request = $this->llm()->prompt('Where is the order?')->maxSteps(4)->tools([
            $tool('lookup', fn (string $q): string => "found {$q}"),
            $tool('explode', fn (string $q): string => throw new RuntimeException('db down')),
            $tool('finish', fn (string $q): TerminalResult => TerminalResult::reply("Order {$q} ships today.", ['order' => $q])),
        ]);
        if ($state->get('terminal') !== []) {
            $request = $request->terminalTools($state->get('terminal'));
        }
        $response = $request->run();

        return $state->set('reply', $response->text)->set('llm', $response->toArray())->set('terminal_data', $response->terminalData);
    }
}

function ntoolsCalls(string ...$names): TextResponseFake
{
    $calls = array_map(fn (int $i, string $name) => new ToolCall("c{$i}", $name, ['q' => 'A1']), array_keys($names), $names);

    return TextResponseFake::make()->withToolCalls($calls)->withFinishReason(FinishReason::ToolCalls);
}

it('guard: a graph with tools and terminal tools keeps its steps, tool results and terminal data', function (string $scenario, array $terminal, array $responses) {
    $llm = Llm::fake($responses);
    AgenticGraph::register("ntools-{$scenario}", GraphBuilder::create("ntools-{$scenario}")
        ->addNode('agent', NtoolsAgentNode::class)->setEntryPoint('agent')->addExitPoint('agent')->build());

    $golden = goldenRun(fn (): array => [...AgenticGraph::run("ntools-{$scenario}", new State(['terminal' => $terminal]))->getFinalState()->toArray(), 'sent' => count($llm->recorded())]);

    expectGolden("node-tools-{$scenario}", $golden);
})->with([
    'tool loop, one tool fails' => ['loop', [], fn () => [ntoolsCalls('lookup', 'explode'), 'All done.']],
    'terminal tool ends the run' => ['terminal', ['finish'], fn () => [ntoolsCalls('lookup', 'finish'), 'Never sent.']],
    'failed terminal tool does not end it' => ['terminal-failed', ['explode'], fn () => [ntoolsCalls('explode'), 'Sorry, I could not look that up.']],
]);
