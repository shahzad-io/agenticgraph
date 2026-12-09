<?php

use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\StreamingMode;

it('keeps the thread through every with*() copy', function () {
    $options = (new ExecutionOptions(mode: ExecutionMode::ASYNC, interrupts: false, estimatedDurationSeconds: 9))->withThread('conv-1');

    expect($options->thread)->toBe('conv-1')
        ->and($options->withStreaming(StreamingMode::SSE)->thread)->toBe('conv-1')
        ->and($options->withNodeFilter(['a'])->thread)->toBe('conv-1')
        ->and($options->withEventTypeFilter(['text_delta'])->thread)->toBe('conv-1')
        // The copies keep the other fields too.
        ->and($options->withStreaming(StreamingMode::SSE)->estimatedDurationSeconds)->toBe(9)
        ->and($options->withThread(null)->thread)->toBeNull()
        ->and($options->thread)->toBe('conv-1'); // immutable
});

it('round-trips the thread through JSON', function () {
    $options = (new ExecutionOptions)->withThread('conv-1');

    $array = $options->toArray();
    $restored = ExecutionOptions::fromStored(json_encode($array));

    expect($array['thread'])->toBe('conv-1')
        ->and($restored->thread)->toBe('conv-1')
        ->and($restored)->toEqual($options);
});

it('reads JSON stored before 0.6, without a thread, as no thread', function () {
    $old = json_encode([
        'mode' => 'async',
        'streaming' => 'none',
        'interrupts' => true,
        'estimated_duration_seconds' => null,
        'node_filter' => null,
        'event_type_filter' => null,
    ]);

    expect(ExecutionOptions::fromStored($old)->thread)->toBeNull()
        ->and((new ExecutionOptions)->thread)->toBeNull();
});

it('leaves the thread key out of toArray() when there is no thread, so the stored row is the one 0.5 wrote', function () {
    expect((new ExecutionOptions)->toArray())->not->toHaveKey('thread')
        ->and((new ExecutionOptions)->withThread('conv-1')->toArray())->toHaveKey('thread', 'conv-1')
        ->and((new ExecutionOptions)->withThread('conv-1')->withThread(null)->toArray())->not->toHaveKey('thread');
});
