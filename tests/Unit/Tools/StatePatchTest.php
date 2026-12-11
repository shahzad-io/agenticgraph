<?php

use Prism\Prism\ValueObjects\ToolOutput;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Tools\StatePatch;
use Shahzad\AgenticGraph\Tools\TerminalResult;
use Shahzad\AgenticGraph\Tools\ToolReply;

/** @param array<string, mixed> $over */
function spThread(array $over = []): array
{
    return [...FxToolThread::defaults(), ...$over];
}

function spApply(StatePatch $patch, array $thread): array
{
    return $patch->apply(FxToolThread::class, 'conv-1', $thread);
}

it('keeps the operations in order and gives a JSON safe list', function () {
    $patch = StatePatch::make()->set('goal', 'refund')->push('offers', 'team')->inc('stall')->inc('stall', 3)->forget('pending');

    expect($patch->toArray())->toBe([
        ['op' => 'set', 'path' => 'goal', 'value' => 'refund'],
        ['op' => 'push', 'path' => 'offers', 'value' => 'team'],
        ['op' => 'inc', 'path' => 'stall', 'value' => 1],
        ['op' => 'inc', 'path' => 'stall', 'value' => 3],
        ['op' => 'forget', 'path' => 'pending', 'value' => null],
    ])->and(json_encode($patch->toArray()))->toBeString();
});

it('is immutable: a builder method returns a new patch', function () {
    $empty = StatePatch::make();
    $one = $empty->set('goal', 'refund');

    expect($empty->toArray())->toBe([])->and($one)->not->toBe($empty)->and($one->toArray())->toHaveCount(1);
});

it('applies the operations in order', function () {
    $out = spApply(StatePatch::make()->set('goal', 'refund')->push('offers', 'a')->push('offers', 'b')->inc('stall')->inc('stall', 2)->set('goal', 'login'), spThread());

    expect($out)->toBe(spThread(['goal' => 'login', 'offers' => ['a', 'b'], 'stall' => 3]));
});

it('does not change the array it was given', function () {
    $thread = spThread(['stall' => 1]);
    spApply(StatePatch::make()->inc('stall'), $thread);

    expect($thread)->toBe(spThread(['stall' => 1]));
});

it('resets a top-level field to its default with forget', function () {
    $thread = spThread(['goal' => 'refund', 'stall' => 5, 'offers' => ['a'], 'pending' => ['kind' => 'email']]);

    expect(spApply(StatePatch::make()->forget('goal')->forget('stall')->forget('offers')->forget('pending'), $thread))->toBe(spThread());
});

it('removes a nested key with forget, and ignores a key that is not there', function () {
    $thread = spThread(['pending' => ['kind' => 'email', 'asked_text' => 'Which one?']]);

    expect(spApply(StatePatch::make()->forget('pending.asked_text'), $thread)['pending'])->toBe(['kind' => 'email'])
        ->and(spApply(StatePatch::make()->forget('pending.nope'), $thread))->toBe($thread);
});

it('sets a nested path, and creates the parent when it is null', function () {
    expect(spApply(StatePatch::make()->set('pending.kind', 'email'), spThread())['pending'])->toBe(['kind' => 'email'])
        ->and(spApply(StatePatch::make()->set('pending.kind', 'team_offer'), spThread(['pending' => ['kind' => 'email', 'asked_text' => 'x']]))['pending'])->toBe(['kind' => 'team_offer', 'asked_text' => 'x']);
});

it('pushes to a list, or to a field that has no value yet', function () {
    expect(spApply(StatePatch::make()->push('offers', 'b'), spThread(['offers' => ['a']]))['offers'])->toBe(['a', 'b'])
        ->and(spApply(StatePatch::make()->push('offers', 'a'), spThread(['offers' => null]))['offers'])->toBe(['a'])
        ->and(spApply(StatePatch::make()->push('pending.queue', 'a'), spThread())['pending'])->toBe(['queue' => ['a']]);
});

it('adds to an integer, or to a field that has no value yet', function () {
    expect(spApply(StatePatch::make()->inc('stall', 2), spThread(['stall' => 3]))['stall'])->toBe(5)
        ->and(spApply(StatePatch::make()->inc('stall', -1), spThread(['stall' => 3]))['stall'])->toBe(2)
        ->and(spApply(StatePatch::make()->inc('pending.tries'), spThread())['pending'])->toBe(['tries' => 1]);
});

function spThrown(StatePatch $patch, array $thread): ?ThreadSchemaException
{
    try {
        spApply($patch, $thread);
    } catch (ThreadSchemaException $e) {
        return $e;
    }

    return null;
}

it('refuses an operation that does not fit the value, and names the path', function (string $op, string $path, array $thread) {
    $thrown = spThrown(StatePatch::make()->$op($path, 1), spThread($thread));

    expect($thrown)->toBeInstanceOf(ThreadSchemaException::class)
        ->and($thrown->threadId)->toBe('conv-1')
        ->and($thrown->reason)->toBe('invalid')
        ->and($thrown->field)->toBe($path);
})->with([
    'push on a string' => ['push', 'goal', []],
    'push on an object' => ['push', 'pending', ['pending' => ['kind' => 'email']]],
    'push on a number' => ['push', 'stall', []],
    'inc on a string' => ['inc', 'goal', []],
    'inc on a float' => ['inc', 'stall', ['stall' => 1.5]],
    'inc on a list' => ['inc', 'offers', []],
    'set under a scalar' => ['set', 'goal.sub', []],
]);

it('refuses a path that is empty, reserved or not a path', function (string $path) {
    expect(spThrown(StatePatch::make()->set($path, 'x'), spThread()))->toBeInstanceOf(ThreadSchemaException::class);
})->with(['empty' => [''], 'thread' => ['thread'], 'thread child' => ['thread.goal'], '_thread' => ['_thread'], '_thread child' => ['_thread.id'], 'empty segment' => ['pending..kind'], 'trailing dot' => ['pending.']]);

it('refuses a field that the schema does not list, as unknown_field', function (string $op, string $path) {
    $thrown = spThrown(StatePatch::make()->$op($path, 1), spThread());

    expect($thrown)->toBeInstanceOf(ThreadSchemaException::class)->and($thrown->reason)->toBe('unknown_field')->and($thrown->field)->toBe('nope');
})->with([
    'set' => ['set', 'nope'],
    'set nested' => ['set', 'nope.deep'],
    'push' => ['push', 'nope'],
    'inc' => ['inc', 'nope'],
    'forget' => ['forget', 'nope'],
]);

it('is carried by a tool reply and by a terminal result, and both stay Prism tool outputs', function () {
    $patch = StatePatch::make()->inc('stall');
    $reply = ToolReply::text('Done.', $patch);
    $terminal = TerminalResult::reply('Bye.', ['a' => 1], $patch);

    expect($reply->result)->toBe('Done.')->and($reply->patch)->toBe($patch)
        ->and($terminal->result)->toBe('Bye.')->and($terminal->data)->toBe(['a' => 1])->and($terminal->patch)->toBe($patch)
        ->and(ToolReply::text('No patch.')->patch)->toBeNull()
        ->and(TerminalResult::reply('No patch.')->patch)->toBeNull()
        ->and($reply)->toBeInstanceOf(ToolOutput::class);
});

it('keeps the newest items of a list with push keepLast', function () {
    $patch = StatePatch::make()->push('offers', 'f', keepLast: 3);

    expect(spApply($patch, spThread(['offers' => ['a', 'b', 'c', 'd', 'e']])))->toBe(spThread(['offers' => ['d', 'e', 'f']]))
        ->and(spApply($patch, spThread(['offers' => ['a']])))->toBe(spThread(['offers' => ['a', 'f']]))
        ->and(spApply($patch, spThread()))->toBe(spThread(['offers' => ['f']]))
        ->and($patch->toArray())->toBe([['op' => 'push', 'path' => 'offers', 'value' => 'f', 'keepLast' => 3]]);
});

it('keeps every item of a list with push and no keepLast', function () {
    expect(spApply(StatePatch::make()->push('offers', 'f'), spThread(['offers' => ['a', 'b', 'c', 'd', 'e', 'x']])))
        ->toBe(spThread(['offers' => ['a', 'b', 'c', 'd', 'e', 'x', 'f']]));
});

it('refuses a keepLast below 1', function () {
    expect(fn () => StatePatch::make()->push('offers', 'f', keepLast: 0))->toThrow(InvalidArgumentException::class);
});
