<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Execution\ExecutionContextManager;
use Shahzad\AgenticGraph\Execution\ExecutionCoordinator;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\InterruptManager;
use Shahzad\AgenticGraph\Execution\ParallelExecutionCoordinator;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;
use Shahzad\AgenticGraph\Threads\ThreadStore;
use Shahzad\AgenticGraph\Tracing\Contracts\TracerExporter;
use Shahzad\AgenticGraph\Tracing\PulseExporter;

class ThreadTraceExporter extends PulseExporter
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    protected function send(array $payload): void
    {
        $this->sent[] = $payload;
    }
}

function ttExporter(string $captureState = 'keys'): ThreadTraceExporter
{
    config([
        'agenticgraph.tracing.enabled' => true,
        'agenticgraph.tracing.endpoint' => 'https://api.example.com',
        'agenticgraph.tracing.api_key' => 'test-key',
        'agenticgraph.tracing.capture.state' => $captureState,
        'agenticgraph.checkpoint.enabled' => true,
    ]);
    app()->forgetInstance('request'); // console context: flush sends at once
    $exporter = new ThreadTraceExporter;
    app()->instance(TracerExporter::class, $exporter);
    app()->instance(PulseExporter::class, $exporter);
    foreach ([ExecutionContextManager::class, InterruptManager::class, ParallelExecutionCoordinator::class, ExecutionCoordinator::class, GraphExecutor::class] as $service) {
        app()->forgetInstance($service);
    }

    return $exporter;
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function ttRoot(array $payload): array
{
    $roots = array_values(array_filter($payload['spans'], fn (array $span): bool => ($span['parent_id'] ?? null) === null && $span['span_type'] === 'graph'));
    expect($roots)->toHaveCount(1);

    return $roots[0];
}

afterEach(fn () => FxHookNode::$before = null);

beforeEach(function () {
    FxHookNode::$before = null;
    fxGraph('fx-chat', [FxTurnNode::class]);
});

afterEach(fn () => Cache::flush());

it('puts the thread attributes on the root span of a run that saved', function () {
    $exporter = ttExporter();

    AgenticGraph::run('fx-chat', new State(['want' => 'refund', 'stall_to' => 3]), thread: 'conv-1');

    expect($exporter->sent)->toHaveCount(1);
    expect(ttRoot($exporter->sent[0])['attributes'])->toBe([
        'thread.id' => 'conv-1',
        'thread.version' => 0,
        'thread.outcome' => 'saved',
        'thread.saved_version' => 1,
        'thread.bytes' => strlen('{"goal":"refund","stall":3,"pending":null}'),
        'thread.changed' => 'goal,stall',
    ]);
});

it('reads the version at open: the second saving run says 1 and saves 2', function () {
    $exporter = ttExporter();
    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    AgenticGraph::run('fx-chat', new State(['stall_to' => 1]), thread: 'conv-1');

    $attributes = ttRoot($exporter->sent[1])['attributes'];
    expect($attributes['thread.version'])->toBe(1)->and($attributes['thread.saved_version'])->toBe(2)->and($attributes['thread.changed'])->toBe('stall');
});

it('says unchanged for a run that did not change the thread, and sends no saved_version, bytes or changed', function () {
    $exporter = ttExporter();
    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    AgenticGraph::run('fx-chat', new State, thread: 'conv-1');

    expect(ttRoot($exporter->sent[1])['attributes'])->toBe(['thread.id' => 'conv-1', 'thread.version' => 1, 'thread.outcome' => 'unchanged']);
});

it('says conflict when another run saved the thread first', function () {
    $exporter = ttExporter();
    app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'none', 'stall' => 0, 'pending' => null], ['goal' => 'login', 'stall' => 0, 'pending' => null], 0);
    fxGraph('fx-a', [FxTurnNode::class, FxHookNode::class]);
    FxHookNode::$before = fn () => app(ThreadStore::class)->save('conv-1', FxChatThread::class, ['goal' => 'login', 'stall' => 0, 'pending' => null], ['goal' => 'ticket', 'stall' => 0, 'pending' => null], 1, 'other-run');

    expect(fn () => AgenticGraph::run('fx-a', new State(['want' => 'refund']), thread: 'conv-1'))->toThrow(ThreadConflictException::class);

    $root = ttRoot($exporter->sent[0]);
    expect($root['status'])->toBe('failed')
        ->and($root['attributes'])->toBe(['thread.id' => 'conv-1', 'thread.version' => 1, 'thread.outcome' => 'conflict']);
});

it('says not_saved when the run failed for another reason', function (string $node) {
    $exporter = ttExporter();
    fxGraph('fx-fail', [FxTurnNode::class, $node]);

    try {
        AgenticGraph::run('fx-fail', new State(['want' => 'refund']), thread: 'conv-1');
    } catch (Throwable) {
    }

    expect(ttRoot($exporter->sent[0])['attributes'])->toBe(['thread.id' => 'conv-1', 'thread.version' => 0, 'thread.outcome' => 'not_saved'])
        ->and(fxThreadRow('conv-1'))->toBeNull();
})->with([
    'a node that throws' => FxPlainFailNode::class,
    'a node that breaks the schema' => FxBadFieldNode::class,
]);

it('sends the thread attributes of a run that was interrupted and then resumed, on the final root span', function () {
    $exporter = ttExporter();
    fxGraph('fx-gated', [FxTurnNode::class, FxGateNode::class]);
    $handle = AgenticGraph::run('fx-gated', new State(['want' => 'refund']), thread: 'conv-1');

    $interruptRoot = ttRoot(end($exporter->sent));
    expect($interruptRoot['status'])->toBe('interrupted')->and($interruptRoot)->not->toHaveKey('attributes');

    app(GraphExecutor::class)->resumeWithInput($handle->getFinalState()->getInterruptCheckpointId(), ['ok' => true]);

    $root = ttRoot(end($exporter->sent));
    expect($root['status'])->toBe('success')
        ->and($root['attributes']['thread.outcome'])->toBe('saved')
        ->and($root['attributes']['thread.version'])->toBe(0)
        ->and($root['attributes']['thread.saved_version'])->toBe(1);
});

it('leaves the root span of a graph without a thread exactly as 0.5 sent it', function () {
    $exporter = ttExporter();
    fxGraph('fx-plain', [FxTurnNode::class], schema: null);

    AgenticGraph::run('fx-plain', new State(['want' => 'refund']));

    expect(ttRoot($exporter->sent[0]))->not->toHaveKey('attributes');
});

it('sends no thread value in keys mode, only names and types', function () {
    $exporter = ttExporter('keys');

    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    $json = json_encode($exporter->sent);
    expect($json)->not->toContain('refund');
    $node = collect($exporter->sent[0]['spans'])->firstWhere('span_type', 'node');
    expect($node['state_diff']['values']['thread'])->toBe(['type' => 'changed', 'value_type' => 'array']);
});

it('sends thread values in diff mode, as it does for any state key (a documented capture setting)', function () {
    $exporter = ttExporter('diff');

    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    expect(json_encode($exporter->sent))->toContain('refund');
});

it('never puts a thread value in an attribute, in any capture mode', function (string $mode) {
    $exporter = ttExporter($mode);

    AgenticGraph::run('fx-chat', new State(['want' => 'refund']), thread: 'conv-1');

    $attributes = ttRoot($exporter->sent[0])['attributes'];
    expect(json_encode($attributes))->not->toContain('refund');
})->with(['none', 'keys', 'diff', 'full', 'error_only']);

/**
 * @return Collection<int, array<string, mixed>>
 */
function ttSpans(ThreadTraceExporter $exporter, string $type): Collection
{
    return collect($exporter->sent[0]['spans'])->where('span_type', $type)->values();
}

it('puts thread.patched on the node span that applied tool patches, and on no other', function () {
    $exporter = ttExporter();
    fxGraph('fx-tr-patched', [FxTurnNode::class, FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::run('fx-tr-patched', new State, thread: 'conv-1');

    $nodes = ttSpans($exporter, 'node')->keyBy('node_name');
    expect($nodes['n1']['attributes'])->toBe(['thread.patched' => 3]) // set, push, inc
        ->and($nodes['n0'])->not->toHaveKey('attributes');
});

it('counts the operations of the accepted patches only, and of the attempt that completed', function () {
    $exporter = ttExporter();
    fxGraph('fx-tr-count', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    FxToolNode::$retries = 1;
    // Attempt 1 patches three operations and fails. Attempt 2 has one accepted patch (1 operation) and one refused.
    Llm::fake([fxToolCalls('offer'), new RuntimeException('timeout'), fxToolCalls('bump', 'bad_schema'), 'Done.']);

    AgenticGraph::run('fx-tr-count', new State, thread: 'conv-1');

    $completed = ttSpans($exporter, 'node')->where('status', 'success')->values();
    expect($completed)->toHaveCount(1)->and($completed[0]['attributes'])->toBe(['thread.patched' => 1]);
});

it('sends no attributes key on the node span of a run without a thread, or of a node that patched nothing', function () {
    $exporter = ttExporter();
    fxGraph('fx-tr-plain', [FxToolNode::class], null);
    FxToolNode::reset();
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::run('fx-tr-plain', new State);

    expect(ttSpans($exporter, 'node')[0])->not->toHaveKey('attributes');
});

it('maps ThreadPatchRejected to a child span of the tool span, with names and no value', function (string $tool, string $reason, ?string $field) {
    config(['agenticgraph.threads.max_bytes' => 200, 'concurrency.default' => 'sync']);
    $exporter = ttExporter('keys');
    fxGraph('fx-tr-rejected', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    Llm::fake([fxToolCalls($tool), 'Done.']);

    AgenticGraph::run('fx-tr-rejected', new State, thread: 'conv-1');

    $toolSpan = ttSpans($exporter, 'tool')[0];
    $rejected = collect($exporter->sent[0]['spans'])->firstWhere('node_name', 'thread.patch_rejected');
    expect($rejected['span_type'])->toBe('custom')
        ->and($rejected['parent_id'])->toBe($toolSpan['id'])
        ->and($rejected['status'])->toBe('failed')
        ->and($rejected['status_code'])->toBe('ERROR')
        ->and($rejected['attributes'])->toBe(['thread.id' => 'conv-1', 'thread.patch.tool' => $tool, 'thread.patch.reason' => $reason] + ($field === null ? [] : ['thread.patch.field' => $field]))
        ->and($toolSpan['status'])->toBe('failed')
        ->and(json_encode($exporter->sent))->not->toContain('nonsense');
})->with([
    'a rule fails' => ['bad_schema', 'schema', 'goal'],
    'a concurrent tool' => ['concurrent_bump', 'concurrent_tool', null],
]);

it('sends no thread value from a tool patch in an attribute, in any capture mode', function (string $mode) {
    $exporter = ttExporter($mode);
    fxGraph('fx-tr-values', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::run('fx-tr-values', new State, thread: 'conv-1');

    $attributes = collect($exporter->sent[0]['spans'])->pluck('attributes')->filter()->all();
    expect(json_encode($attributes))->not->toContain('team_offer')->and(json_encode($attributes))->toContain('thread.patched');
})->with(['none', 'keys', 'diff', 'full', 'error_only']);

it('puts tool.patch on the tool span of an accepted patch: the number of operations, no value', function () {
    $exporter = ttExporter('keys');
    fxGraph('fx-tr-toolpatch', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    Llm::fake([fxToolCalls('offer', 'plain', 'reply_no_patch', 'bad_schema', 'explode', 'failed_with_patch'), 'Done.']);

    AgenticGraph::run('fx-tr-toolpatch', new State, thread: 'conv-1');

    $tools = ttSpans($exporter, 'tool')->keyBy('node_name');
    expect($tools['offer']['attributes']['tool.patch'])->toBe(3) // set, push, inc
        ->and($tools['plain']['attributes'])->not->toHaveKey('tool.patch')
        ->and($tools['reply_no_patch']['attributes'])->not->toHaveKey('tool.patch')
        ->and($tools['bad_schema']['attributes'])->not->toHaveKey('tool.patch') // refused
        ->and($tools['explode']['attributes'])->not->toHaveKey('tool.patch')
        ->and($tools['failed_with_patch']['attributes'])->not->toHaveKey('tool.patch')
        ->and(json_encode(collect($tools)->pluck('attributes')))->not->toContain('team_offer');
});

it('puts no tool.patch on the tool span of a run with no thread: the patch is listed, not applied', function () {
    $exporter = ttExporter('keys');
    fxGraph('fx-tr-toolpatch-none', [FxToolNode::class], null);
    FxToolNode::reset();
    Llm::fake([fxToolCalls('offer'), 'Done.']);

    AgenticGraph::run('fx-tr-toolpatch-none', new State);

    expect(ttSpans($exporter, 'tool')[0]['attributes'])->not->toHaveKey('tool.patch');
});

it('puts tool.guard on the tool span when the request has a guard: allowed or refused, and the refused span fails', function () {
    $exporter = ttExporter('keys');
    fxGraph('fx-tr-guard', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    FxToolNode::$guard = fn ($call) => $call->name === 'handover' ? 'A handover needs a team offer.' : null;
    Llm::fake([fxToolCalls('plain', 'handover', 'bump'), 'Done.']);

    AgenticGraph::run('fx-tr-guard', new State, thread: 'conv-1');

    $tools = ttSpans($exporter, 'tool')->keyBy('node_name');
    expect($tools['plain']['attributes']['tool.guard'])->toBe('allowed')
        ->and($tools['plain']['status'])->toBe('success')
        ->and($tools['bump']['attributes']['tool.guard'])->toBe('allowed')
        ->and($tools['bump']['attributes']['tool.patch'])->toBe(1)
        ->and($tools['handover']['attributes']['tool.guard'])->toBe('refused')
        ->and($tools['handover']['attributes'])->not->toHaveKey('tool.patch')
        ->and($tools['handover']['status'])->toBe('failed')
        ->and($tools['handover']['status_code'])->toBe('ERROR');
});

it('says refused for a call that a throwing guard refused', function () {
    $exporter = ttExporter('keys');
    fxGraph('fx-tr-guard-throws', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    FxToolNode::$guard = fn () => throw new RuntimeException('guard bug');
    Llm::fake([fxToolCalls('plain'), 'Done.']);

    AgenticGraph::run('fx-tr-guard-throws', new State, thread: 'conv-1');

    $tool = ttSpans($exporter, 'tool')[0];
    expect($tool['attributes']['tool.guard'])->toBe('refused')->and($tool['status'])->toBe('failed');
});

it('sends no tool.guard on a request without a guard, and no tool.patch on a tool that returned a string', function () {
    $exporter = ttExporter('keys');
    fxGraph('fx-tr-noguard', [FxToolNode::class], FxToolThread::class);
    FxToolNode::reset();
    Llm::fake([fxToolCalls('plain', 'bump'), 'Done.']);

    AgenticGraph::run('fx-tr-noguard', new State, thread: 'conv-1');

    $tools = ttSpans($exporter, 'tool')->keyBy('node_name');
    expect($tools['plain']['attributes'])->not->toHaveKey('tool.guard')->not->toHaveKey('tool.patch')
        ->and($tools['bump']['attributes'])->not->toHaveKey('tool.guard')->and($tools['bump']['attributes']['tool.patch'])->toBe(1);
});
