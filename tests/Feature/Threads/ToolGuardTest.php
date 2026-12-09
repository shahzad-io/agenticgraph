<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\ToolCallCaptured;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

beforeEach(function () {
    FxToolNode::reset();
    config(['concurrency.default' => 'sync']);
    // The guard of the spec: a handover needs a team offer that is in the thread.
    FxToolNode::$guard = fn (ToolCall $call, StateContract $state): ?string => $call->name === 'handover' && $state->get('thread.pending.kind') !== 'team_offer'
        ? 'A handover needs a team offer that the visitor accepted.'
        : null;
});

it('refuses a call that the guard rejects: the handler does not run, the call has an error, the model sees it', function () {
    fxGraph('fx-tg-refuse', [FxToolNode::class], FxToolThread::class);
    $llm = Llm::fake([fxToolCalls('handover'), 'I need an offer first.']);

    $final = AgenticGraph::run('fx-tg-refuse', new State, thread: 'conv-1')->getFinalState();

    $result = FxToolNode::$last->toolResults[0];
    expect(FxToolNode::$ran)->toBe([])
        ->and($result->error)->toBe('ERROR: A handover needs a team offer that the visitor accepted.')
        ->and($result->result)->toBe('ERROR: A handover needs a team offer that the visitor accepted.')
        ->and(FxToolNode::$last->patches)->toBe([])
        ->and($final->get('reply'))->toBe('I need an offer first.')
        ->and(fxThreadRow('conv-1'))->toBeNull();
    $llm->prism()->assertRequest(function (array $requests) {
        expect($requests)->toHaveCount(2)
            ->and(json_encode($requests[1]->messages(), JSON_PARTIAL_OUTPUT_ON_ERROR))->toContain('ERROR: A handover needs a team offer');
    });
});

it('lets the call run when the loaded thread allows it', function () {
    fxGraph('fx-tg-allow', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('offer'), 'First.', fxToolCalls('handover'), 'Never sent.']);

    AgenticGraph::run('fx-tg-allow', new State, thread: 'conv-1'); // run 1 saves the offer
    FxToolNode::$ran = [];
    AgenticGraph::run('fx-tg-allow', new State, thread: 'conv-1');

    expect(FxToolNode::$ran)->toBe(['handover'])
        ->and(FxToolNode::$last->terminalTool)->toBe('handover')
        ->and(FxToolNode::$last->toolResults[0]->error)->toBeNull()
        ->and(fxThreadState('conv-1'))->toMatchArray(['goal' => 'ticket', 'ticket_ref' => 'T-1', 'pending' => null]);
});

it('shows the guard the patch of an earlier call of the same request, and only an earlier one', function () {
    fxGraph('fx-tg-earlier', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('offer', 'handover'), 'Done.', fxToolCalls('handover', 'push_a'), 'Done.']);

    AgenticGraph::run('fx-tg-earlier', new State, thread: 'conv-1');
    expect(FxToolNode::$ran)->toBe(['offer', 'handover']);

    // A new thread: the same two calls in the other order. The offer comes after the handover, so it is too late.
    FxToolNode::$ran = [];
    AgenticGraph::run('fx-tg-earlier', new State, thread: 'conv-2');
    expect(FxToolNode::$ran)->toBe(['push_a'])
        ->and(FxToolNode::$last->toolResults[0]->error)->toStartWith('ERROR: A handover needs');
});

it('keeps what the node wrote to the state it passed, and puts the patches of earlier calls on top', function () {
    fxGraph('fx-tg-view', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$before = fn (StateContract $state) => $state->set('thread.goal', 'refund');
    $seen = [];
    FxToolNode::$guard = function (ToolCall $call, StateContract $state) use (&$seen): ?string {
        $seen[$call->name] = [$state->get('thread.goal'), $state->get('thread.offers')];

        return null;
    };
    Llm::fake([fxToolCalls('push_a', 'push_b'), 'Done.']);

    AgenticGraph::run('fx-tg-view', new State, thread: 'conv-1');

    expect($seen)->toBe(['push_a' => ['refund', []], 'push_b' => ['refund', ['a']]])
        ->and(fxThreadState('conv-1'))->toMatchArray(['goal' => 'refund', 'offers' => ['a', 'b']]);
});

it('adds no patch for a refused call and keeps the patches of the others', function () {
    fxGraph('fx-tg-nopatch', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$guard = fn (ToolCall $call) => $call->name === 'offer' ? 'No offers today.' : null;
    Llm::fake([fxToolCalls('offer', 'bump'), 'Done.']);

    AgenticGraph::run('fx-tg-nopatch', new State, thread: 'conv-1');

    expect(FxToolNode::$ran)->toBe(['bump'])
        ->and(array_map(fn ($patch) => $patch->toArray(), FxToolNode::$last->patches))->toBe([[['op' => 'inc', 'path' => 'stall', 'value' => 1]]])
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'none', 'pending' => null, 'offers' => [], 'ticket_ref' => null, 'stall' => 1]);
});

it('hands the closure the call and the state it was given', function () {
    fxGraph('fx-tg-args', [FxToolNode::class], FxToolThread::class);
    $calls = [];
    FxToolNode::$guard = function (ToolCall $call, StateContract $state) use (&$calls): ?string {
        $calls[] = [$call->name, $call->arguments(), $state->get('mode'), $state->get('thread.goal')];

        return null;
    };
    Llm::fake([fxToolCalls('plain'), 'Done.']);

    AgenticGraph::run('fx-tg-args', new State(['mode' => 'open']), thread: 'conv-1');

    expect($calls)->toBe([['plain', ['q' => 'A1'], 'open', 'none']])
        ->and(FxToolNode::$ran)->toBe(['plain']);
});

it('fails closed when the guard throws: the call is refused, the handler does not run, the error is logged', function () {
    fxGraph('fx-tg-throws', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$guard = fn () => throw new RuntimeException('guard bug');
    Llm::fake([fxToolCalls('plain', 'bump'), 'Done.']);
    Log::spy();

    $final = AgenticGraph::run('fx-tg-throws', new State, thread: 'conv-1')->getFinalState();

    expect(FxToolNode::$ran)->toBe([])
        ->and(FxToolNode::$last->toolResults[0]->result)->toBe('ERROR: tool not allowed')
        ->and(FxToolNode::$last->toolResults[0]->error)->toBe('ERROR: tool not allowed')
        ->and(FxToolNode::$last->toolResults[1]->error)->toBe('ERROR: tool not allowed')
        ->and($final->get('reply'))->toBe('Done.')
        ->and(fxThreadRow('conv-1'))->toBeNull();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'guard')
        && ($context['tool'] ?? null) === 'plain' && str_contains((string) ($context['error'] ?? ''), 'guard bug'))->once();
});

it('does not end the run when the call that the guard refuses is a terminal tool', function () {
    fxGraph('fx-tg-terminal', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('handover'), 'I need an offer first.']);

    $final = AgenticGraph::run('fx-tg-terminal', new State, thread: 'conv-1')->getFinalState();

    $response = FxToolNode::$last;
    expect(FxToolNode::$ran)->toBe([])
        ->and($response->terminalTool)->toBeNull()
        ->and($response->terminalData)->toBe([])
        ->and($response->steps)->toHaveCount(2)
        ->and($final->get('reply'))->toBe('I need an offer first.')
        ->and(fxThreadRow('conv-1'))->toBeNull();
});

it('reports a refused call as failed with the error type guard, and an allowed one as a success', function () {
    fxGraph('fx-tg-event', [FxToolNode::class], FxToolThread::class);
    Event::fake([ToolCallCaptured::class]);
    Llm::fake([fxToolCalls('handover', 'plain'), 'Done.']);

    AgenticGraph::run('fx-tg-event', new State, thread: 'conv-1');

    Event::assertDispatched(ToolCallCaptured::class, fn (ToolCallCaptured $e) => $e->toolName === 'handover' && $e->status === 'failed'
        && $e->errorType === 'guard' && str_starts_with((string) $e->errorMessage, 'ERROR: A handover needs'));
    Event::assertDispatched(ToolCallCaptured::class, fn (ToolCallCaptured $e) => $e->toolName === 'plain' && $e->status === 'success' && $e->errorType === null);
});

it('guards a run with no thread, with the state it was given', function () {
    fxGraph('fx-tg-nothread', [FxToolNode::class], null);
    FxToolNode::$guard = fn (ToolCall $call, StateContract $state) => $state->get('mode') === 'closed' ? 'The desk is closed.' : null;
    Llm::fake([fxToolCalls('plain'), 'Done.', fxToolCalls('plain'), 'Done.']);

    AgenticGraph::run('fx-tg-nothread', new State(['mode' => 'closed']));
    expect(FxToolNode::$ran)->toBe([])->and(FxToolNode::$last->toolResults[0]->error)->toBe('ERROR: The desk is closed.');

    AgenticGraph::run('fx-tg-nothread', new State(['mode' => 'open']));
    expect(FxToolNode::$ran)->toBe(['plain']);
});

it('guards a streamed run', function () {
    fxGraph('fx-tg-stream', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('handover'), 'I need an offer first.']);

    AgenticGraph::stream('fx-tg-stream', new State, inline: true, thread: 'conv-1');

    expect(FxToolNode::$ran)->toBe([])
        ->and(FxToolNode::$last->toolResults[0]->error)->toStartWith('ERROR: A handover needs');
});
