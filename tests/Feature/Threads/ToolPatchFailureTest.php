<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Shahzad\AgenticGraph\Events\ThreadPatchRejected;
use Shahzad\AgenticGraph\Events\ToolCallCaptured;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

beforeEach(function () {
    FxToolNode::reset();
    config(['concurrency.default' => 'sync']); // a concurrent() tool runs in this process, so the test can see it
});

it('saves nothing when the provider fails in a later step, and the run is failed', function () {
    fxGraph('fx-tpf-provider', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('offer'), new RuntimeException('provider down')]);

    expect(fn () => AgenticGraph::run('fx-tpf-provider', new State, thread: 'conv-1'))->toThrow(RuntimeException::class, 'provider down');

    expect(fxThreadRow('conv-1'))->toBeNull()
        ->and(DB::table('agenticgraph_executions')->where('graph_name', 'fx-tpf-provider')->value('status'))->toBe('failed');
});

it('never counts an inc twice when the node retries', function () {
    fxGraph('fx-tpf-retry', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$retries = 2;
    Llm::fake([fxToolCalls('bump', 'push_a'), new RuntimeException('timeout'), fxToolCalls('bump', 'push_a'), 'Done.']);

    AgenticGraph::run('fx-tpf-retry', new State, thread: 'conv-1');

    expect(FxToolNode::$attempts)->toBe(2)
        ->and(fxThreadState('conv-1'))->toMatchArray(['offers' => ['a'], 'stall' => 1])
        ->and(count(FxToolNode::$last->patches))->toBe(2);
});

it('starts each attempt from the input state: a patch of a failed attempt is not in the next one', function () {
    fxGraph('fx-tpf-retry-state', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$retries = 1;
    // Attempt 1 patches and then fails. Attempt 2 patches another field only.
    Llm::fake([fxToolCalls('offer'), new RuntimeException('timeout'), fxToolCalls('goal_refund'), 'Done.']);

    AgenticGraph::run('fx-tpf-retry-state', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toBe(['goal' => 'refund', 'pending' => null, 'offers' => [], 'ticket_ref' => null, 'stall' => 0]);
});

it('does not retry a schema error at the end of the attempt', function (string $break) {
    fxGraph('fx-tpf-schema', [FxToolNode::class], FxToolThread::class);
    FxToolNode::$retries = 2;
    FxToolNode::$after = fn ($state) => $state->set('thread.stall', $break === 'type' ? 'not a number' : 20);
    Llm::fake([fxToolCalls('bump'), 'Done.', fxToolCalls('bump'), 'Done.', fxToolCalls('bump'), 'Done.']);

    expect(fn () => AgenticGraph::run('fx-tpf-schema', new State, thread: 'conv-1'))->toThrow(ThreadSchemaException::class);

    expect(FxToolNode::$attempts)->toBe(1)->and(fxThreadRow('conv-1'))->toBeNull();
})->with([
    'the node broke the field that the patch adds to' => ['type'],
    'the patch takes a field over its limit' => ['limit'],
]);

it('refuses the patch of a concurrent tool, because a child process cannot hand it back', function () {
    fxGraph('fx-tpf-concurrent', [FxToolNode::class], FxToolThread::class);
    Event::fake([ThreadPatchRejected::class]);
    Llm::fake([fxToolCalls('concurrent_bump', 'bump'), 'Done.']);

    AgenticGraph::run('fx-tpf-concurrent', new State, thread: 'conv-1');

    $result = FxToolNode::$last->toolResults[0];
    expect($result->toolName)->toBe('concurrent_bump')
        ->and($result->result)->toBe('ERROR: state update refused')
        ->and($result->error)->toBe('ERROR: state update refused')
        ->and(fxThreadState('conv-1')['stall'])->toBe(1); // only the other tool's patch
    Event::assertDispatched(ThreadPatchRejected::class, fn (ThreadPatchRejected $e) => $e->reason === 'concurrent_tool' && $e->tool === 'concurrent_bump' && $e->field === null);
});

it('fires ThreadPatchRejected with the details, and the model sees only ERROR: state update refused', function (string $tool, string $reason, ?string $field) {
    config(['agenticgraph.threads.max_bytes' => 200]);
    fxGraph('fx-tpf-rejected', [FxToolNode::class], FxToolThread::class);
    Event::fake([ThreadPatchRejected::class, ToolCallCaptured::class]);
    Llm::fake([fxToolCalls($tool), 'I could not do that.']);

    $final = AgenticGraph::run('fx-tpf-rejected', new State, thread: 'conv-1')->getFinalState();

    $result = FxToolNode::$last->toolResults[0];
    expect($result->result)->toBe('ERROR: state update refused')
        ->and($result->error)->toBe('ERROR: state update refused')
        ->and($final->get('reply'))->toBe('I could not do that.') // a refused patch does not fail the step
        ->and(FxToolNode::$last->patches)->toBe([])
        ->and(fxThreadRow('conv-1'))->toBeNull();
    $runId = DB::table('agenticgraph_executions')->where('graph_name', 'fx-tpf-rejected')->value('id');
    Event::assertDispatchedTimes(ThreadPatchRejected::class, 1);
    Event::assertDispatched(ThreadPatchRejected::class, function (ThreadPatchRejected $e) use ($runId, $tool, $reason, $field) {
        return $e->executionId === $runId && $e->threadId === 'conv-1' && $e->node === 'n0' && $e->tool === $tool
            && $e->reason === $reason && $e->field === $field && $e->message !== '' && $e->message !== 'ERROR: state update refused';
    });
    Event::assertDispatched(ToolCallCaptured::class, fn (ToolCallCaptured $e) => $e->toolName === $tool && $e->status === 'failed' && $e->errorType === 'thread_patch' && $e->errorMessage === 'ERROR: state update refused');
})->with([
    'a rule fails' => ['bad_schema', 'schema', 'goal'],
    'a path in the reserved key' => ['bad_path', 'bad_path', 'thread.goal'],
    'a field the schema does not list' => ['bad_field', 'bad_path', 'nope'],
    'push on a field that is not a list' => ['bad_push', 'bad_path', 'stall'],
    'the thread would be too large' => ['too_big', 'too_large', null],
]);

it('drops the whole patch of a call when one operation of it is refused, and keeps the patches of other calls', function () {
    fxGraph('fx-tpf-whole', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('bump', 'half_bad', 'push_a'), 'Done.']);

    AgenticGraph::run('fx-tpf-whole', new State, thread: 'conv-1');

    expect(fxThreadState('conv-1'))->toMatchArray(['offers' => ['a'], 'stall' => 1, 'goal' => 'none']);
});

it('writes the reason of a refused patch to the log', function () {
    fxGraph('fx-tpf-log', [FxToolNode::class], FxToolThread::class);
    Llm::fake([fxToolCalls('bad_schema'), 'Done.']);
    Log::spy();

    AgenticGraph::run('fx-tpf-log', new State, thread: 'conv-1');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'tool patch')
        && ($context['reason'] ?? null) === 'schema' && ($context['field'] ?? null) === 'goal' && ($context['tool'] ?? null) === 'bad_schema' && ($context['thread_id'] ?? null) === 'conv-1')->once();
});

it('does not let a listener that throws change the refusal', function () {
    fxGraph('fx-tpf-listener', [FxToolNode::class], FxToolThread::class);
    Event::listen(ThreadPatchRejected::class, fn () => throw new RuntimeException('listener failed'));
    Llm::fake([fxToolCalls('bad_schema'), 'Done.']);

    AgenticGraph::run('fx-tpf-listener', new State, thread: 'conv-1');

    expect(FxToolNode::$last->toolResults[0]->result)->toBe('ERROR: state update refused');
});

it('refuses the patch of a concurrent tool in a run with no thread, with no event', function () {
    fxGraph('fx-tpf-concurrent-nothread', [FxToolNode::class], null);
    Event::fake([ThreadPatchRejected::class]);
    Llm::fake([fxToolCalls('concurrent_bump'), 'Done.']);

    AgenticGraph::run('fx-tpf-concurrent-nothread', new State);

    expect(FxToolNode::$last->toolResults[0]->result)->toBe('ERROR: state update refused')
        ->and(FxToolNode::$last->patches)->toBe([]);
    Event::assertNotDispatched(ThreadPatchRejected::class);
});
