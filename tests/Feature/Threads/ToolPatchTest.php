<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Events\ThreadSaved;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

beforeEach(fn () => FxToolNode::reset());

it('saves the patch of a tool in the thread', function () {
    fxGraph('fx-tp-save', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('offer'), 'Done.']);
    Event::fake([ThreadSaved::class]);

    $final = AgenticGraph::run('fx-tp-save', new State, thread: 'conv-1')->getFinalState();

    $expected = ['goal' => 'none', 'pending' => ['kind' => 'team_offer'], 'offers' => ['team'], 'ticket_ref' => null, 'stall' => 1];
    expect(fxThreadState('conv-1'))->toBe($expected)
        ->and((int) fxThreadRow('conv-1')->version)->toBe(1)
        ->and($final->get('thread'))->toBe($expected)
        ->and($final->get('reply'))->toBe('Done.');
    Event::assertDispatched(ThreadSaved::class, fn (ThreadSaved $event) => $event->changedFields === ['pending', 'offers', 'stall'] && $event->toVersion === 1);
});

it('adds the patch to a thread that an earlier run saved', function () {
    fxGraph('fx-tp-twice', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('offer'), 'First.', fxToolCalls('bump', 'push_a'), 'Second.']);

    AgenticGraph::run('fx-tp-twice', new State, thread: 'conv-1');
    AgenticGraph::run('fx-tp-twice', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['offers' => ['team', 'a'], 'stall' => 2])
        ->and((int) fxThreadRow('conv-1')->version)->toBe(2);
});

it('lets the model see the text of the tool and nothing of the patch', function () {
    fxGraph('fx-tp-text', [FxToolNode::class], FxToolThread::class);
    $llm = Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::run('fx-tp-text', new State, thread: 'conv-1');

    $result = FxToolNode::$last->toolResults[0];
    expect($result->result)->toBe('Offer recorded.')->and($result->error)->toBeNull();
    $llm->prism()->assertRequest(function (array $requests) {
        $messages = json_encode($requests[1]->messages(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        expect($requests)->toHaveCount(2)
            ->and($messages)->toContain('Offer recorded.')
            ->and($messages)->not->toContain('team_offer');
    });
    // The patch is state, not reply data: the stored form of the response is the one it was in 0.5.
    expect(array_keys(FxToolNode::$last->toArray()))->not->toContain('patches');
});

it('lists the accepted patches of the request in LlmResponse::$patches, in call order', function () {
    fxGraph('fx-tp-list', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('bump', 'push_a', 'plain', 'explode', 'push_b'), 'Done.']);

    AgenticGraph::run('fx-tp-list', new State, thread: 'conv-1');

    expect(array_map(fn ($patch) => $patch->toArray(), FxToolNode::$last->patches))->toBe([
        [['op' => 'inc', 'path' => 'stall', 'value' => 1]],
        [['op' => 'push', 'path' => 'offers', 'value' => 'a']],
        [['op' => 'push', 'path' => 'offers', 'value' => 'b']],
    ]);
});

it('has no patches in a response of a request that used none', function () {
    fxGraph('fx-tp-none', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('plain', 'reply_no_patch'), 'Done.']);

    AgenticGraph::run('fx-tp-none', new State, thread: 'conv-1');

    expect(FxToolNode::$last->patches)->toBe([])->and(fxThreadRow('conv-1'))->toBeNull();
});

it('lists the patch and does not apply it in a run with no thread', function () {
    fxGraph('fx-tp-nothread', [FxToolNode::class], null);
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    $final = AgenticGraph::run('fx-tp-nothread', new State)->getFinalState();

    expect(FxToolNode::$last->toolResults[0]->result)->toBe('Offer recorded.')
        ->and(FxToolNode::$last->toolResults[0]->error)->toBeNull()
        ->and(array_map(fn ($patch) => $patch->toArray(), FxToolNode::$last->patches))->toHaveCount(1)
        ->and($final->has('thread'))->toBeFalse()
        ->and(DB::table('agenticgraph_threads')->count())->toBe(0);
});

it('applies the patch on top of what the node wrote itself', function () {
    fxGraph('fx-tp-node-write', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$after = fn ($state) => $state->set('thread.goal', 'refund')->set('thread.offers', ['mine']);
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::run('fx-tp-node-write', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'pending' => ['kind' => 'team_offer'], 'offers' => ['mine', 'team'], 'ticket_ref' => null, 'stall' => 1]);
});

it('does not apply the patch of a node that does not complete', function () {
    fxGraph('fx-tp-throws', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$after = fn () => throw new RuntimeException('after the request');
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    expect(fn () => AgenticGraph::run('fx-tp-throws', new State, thread: 'conv-1'))->toThrow(RuntimeException::class, 'after the request');

    expect(fxThreadRow('conv-1'))->toBeNull();
});

it('saves the patch of a streamed run', function () {
    fxGraph('fx-tp-stream', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::stream('fx-tp-stream', new State, inline: true, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['offers' => ['team'], 'stall' => 1]);
});

/** Runs the model twice in one attempt and drops the patches of the first run, as a node that refuses a result does. */
class FxRerunNode extends FxToolNode
{
    public function execute(StateContract $state): StateContract
    {
        $request = $this->llm()->prompt('Help the visitor.')->maxSteps(5)->tools(fxPatchTools());
        $request->run();
        $this->forgetToolPatches();
        self::$last = $response = $request->run();

        return $state->set('reply', $response->text);
    }
}

it('drops the patches of a first model run with forgetToolPatches() and applies the later ones', function () {
    fxGraph('fx-tp-rerun', [FxRerunNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('offer'), 'Refused.', fxToolCalls('push_a'), 'Kept.']);

    $final = AgenticGraph::run('fx-tp-rerun', new State, thread: 'conv-1')->getFinalState();

    expect(sortedKeys(fxThreadState('conv-1')))->toBe(sortedKeys(['goal' => 'none', 'pending' => null, 'offers' => ['a'], 'ticket_ref' => null, 'stall' => 0]))
        ->and($final->get('reply'))->toBe('Kept.');
});

it('does nothing on forgetToolPatches() in a run with no thread', function () {
    fxGraph('fx-tp-rerun-nothread', [FxRerunNode::class], null);
    Llm::fake([fxToolCalls('offer'), 'Refused.', 'Kept.']);

    expect(AgenticGraph::run('fx-tp-rerun-nothread', new State)->getFinalState()->get('reply'))->toBe('Kept.');
});
