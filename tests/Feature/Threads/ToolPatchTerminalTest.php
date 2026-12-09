<?php

use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

beforeEach(fn () => FxToolNode::reset());

it('ends the run with the text of a terminal tool, hands over its data, and saves its patch', function () {
    fxGraph('fx-tpt-ok', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('offer', 'handover'), 'Never sent.']);

    $final = AgenticGraph::run('fx-tpt-ok', new State, thread: 'conv-1')->getFinalState();

    $response = FxToolNode::$last;
    expect($response->text)->toBe('I passed your chat to the team.')
        ->and($response->terminalTool)->toBe('handover')
        ->and($response->terminalData)->toBe(['ticket' => 'T-1'])
        ->and($response->steps)->toHaveCount(1)
        ->and(array_map(fn ($patch) => $patch->toArray()[0]['op'], $response->patches))->toBe(['set', 'forget'])
        ->and($final->get('reply'))->toBe('I passed your chat to the team.')
        ->and(fxThreadState('conv-1'))->toBe(['goal' => 'ticket', 'pending' => null, 'offers' => ['team'], 'ticket_ref' => 'T-1', 'stall' => 1]);
});

it('saves the patch of a terminal tool that is the only tool of the step', function () {
    fxGraph('fx-tpt-only', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('handover'), 'Never sent.']);

    AgenticGraph::run('fx-tpt-only', new State, thread: 'conv-1');

    expect(FxToolNode::$ran)->toBe(['handover'])
        ->and(fxThreadState('conv-1'))->toMatchArray(['goal' => 'ticket', 'ticket_ref' => 'T-1'])
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1);
});

it('saves the patch of a terminal tool in a streamed run, where the run ends with the step', function () {
    fxGraph('fx-tpt-stream', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('handover'), 'Never sent.']);

    AgenticGraph::stream('fx-tpt-stream', new State, inline: true, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['goal' => 'ticket', 'ticket_ref' => 'T-1']);
});

it('keeps the run going when the patch of a terminal tool is refused, and the model sees the error', function () {
    fxGraph('fx-tpt-refused', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$terminal = ['handover_bad'];
    Llm::fake([fxToolCalls('handover_bad'), 'Sorry, I could not do that.']);

    $final = AgenticGraph::run('fx-tpt-refused', new State, thread: 'conv-1')->getFinalState();

    $response = FxToolNode::$last;
    expect($response->terminalTool)->toBeNull()
        ->and($response->terminalData)->toBe([])
        ->and($response->text)->toBe('Sorry, I could not do that.')
        ->and($response->toolResults[0]->result)->toBe('ERROR: state update refused')
        ->and($response->toolResults[0]->error)->toBe('ERROR: state update refused')
        ->and($response->patches)->toBe([])
        ->and($final->get('reply'))->toBe('Sorry, I could not do that.')
        ->and(fxThreadRow('conv-1'))->toBeNull();
});

it('lets a terminal tool run without a thread: the reply and the data are as before, the patch is listed', function () {
    fxGraph('fx-tpt-nothread', [FxToolNode::class], null);
    FxToolNode::$terminal = ['handover'];
    Llm::fake([fxToolCalls('handover'), 'Never sent.']);

    AgenticGraph::run('fx-tpt-nothread', new State);

    expect(FxToolNode::$last->terminalTool)->toBe('handover')
        ->and(FxToolNode::$last->terminalData)->toBe(['ticket' => 'T-1'])
        ->and(FxToolNode::$last->patches)->toHaveCount(1);
});
