<?php

use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

beforeEach(fn () => FxToolNode::reset());

it('applies the patches of the tools of one step in the order of the calls', function (array $calls, array $offers) {
    fxGraph('fx-tpp-order', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls(...$calls), 'Done.']);

    AgenticGraph::run('fx-tpp-order', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['offers' => $offers, 'stall' => 1]);
})->with([
    'a, bump, b' => [['push_a', 'bump', 'push_b'], ['a', 'b']],
    'b, bump, a' => [['push_b', 'bump', 'push_a'], ['b', 'a']],
]);

it('adds no patch for a tool that failed, and keeps the patches of the other tools', function () {
    fxGraph('fx-tpp-failed', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('explode', 'failed_with_patch', 'bump', 'push_a'), 'Done.']);

    AgenticGraph::run('fx-tpp-failed', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['offers' => ['a'], 'stall' => 1])
        ->and(array_map(fn ($result) => $result->error !== null, FxToolNode::$last->toolResults))->toBe([true, true, false, false])
        ->and(count(FxToolNode::$last->patches))->toBe(2);
});

it('lets the last of two set operations on one path win, and logs one warning', function () {
    fxGraph('fx-tpp-collide', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('goal_refund', 'goal_login'), 'Done.']);
    Log::spy();

    AgenticGraph::run('fx-tpp-collide', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1')['goal'])->toBe('login');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'last-write-wins') && ($context['path'] ?? null) === 'goal')->once();
});

it('logs no warning when the patches add up (inc and push) or set different paths', function () {
    fxGraph('fx-tpp-quiet', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('goal_refund', 'bump', 'push_a', 'push_b', 'offer'), 'Done.']);
    Log::spy();

    AgenticGraph::run('fx-tpp-quiet', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['goal' => 'refund', 'offers' => ['a', 'b', 'team'], 'stall' => 2]);
    Log::shouldNotHaveReceived('warning', fn (string $message) => str_contains($message, 'last-write-wins'));
});

it('applies the patches of a terminal tool and of a normal tool in one step', function () {
    fxGraph('fx-tpp-mixed', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('bump', 'handover', 'push_a'), 'Never sent.']);

    AgenticGraph::run('fx-tpp-mixed', new State, thread: 'conv-1');

    expect(FxToolNode::$last->terminalTool)->toBe('handover')
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'ticket', 'pending' => null, 'offers' => ['a'], 'ticket_ref' => 'T-1', 'stall' => 1]);
});

it('applies the patches of two terminal tools of one step, and the first one gives the reply', function () {
    fxGraph('fx-tpp-two', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover', 'handover_two'];
    Llm::fake([fxToolCalls('handover', 'handover_two'), 'Never sent.']);

    AgenticGraph::run('fx-tpp-two', new State, thread: 'conv-1');

    expect(FxToolNode::$last->terminalTool)->toBe('handover')
        ->and(FxToolNode::$last->text)->toBe('I passed your chat to the team.')
        ->and(FxToolNode::$last->terminalData)->toBe(['ticket' => 'T-1'])
        ->and(FxToolNode::$ran)->toBe(['handover', 'handover_two'])
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'ticket', 'pending' => null, 'offers' => ['two'], 'ticket_ref' => 'T-1', 'stall' => 1]);
});

it('applies the patches of the steps of one request in order', function () {
    fxGraph('fx-tpp-steps', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('push_a'), fxToolCalls('push_b', 'bump'), 'Done.']);

    AgenticGraph::run('fx-tpp-steps', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['offers' => ['a', 'b'], 'stall' => 1]);
});
