<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Shahzad\AgenticGraph\Exceptions\ThreadConflictException;
use Shahzad\AgenticGraph\Execution\ExecutionContextManager;
use Shahzad\AgenticGraph\Execution\ExecutionCoordinator;
use Shahzad\AgenticGraph\Execution\GraphExecutor;
use Shahzad\AgenticGraph\Execution\InterruptManager;
use Shahzad\AgenticGraph\Execution\ParallelExecutionCoordinator;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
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
