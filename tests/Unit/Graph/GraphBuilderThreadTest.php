<?php

use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Graph\InvalidGraphException;
use Shahzad\AgenticGraph\Threads\ThreadSchema;

function gbtBuilder(): GraphBuilder
{
    return GraphBuilder::create('gbt')->addNode('a', FxTurnNode::class)->setEntryPoint('a')->addExitPoint('a');
}

it('refuses a class that is not a ThreadSchema', function (string $class) {
    expect(fn () => GraphBuilder::create('gbt')->thread($class))->toThrow(InvalidGraphException::class, 'ThreadSchema');
})->with([
    'a class that is not a schema' => [FxTurnNode::class],
    'a class that does not exist' => ['App\\Missing\\Thread'],
    'the abstract base' => [ThreadSchema::class],
]);

it('gives the graph its schema', function () {
    $graph = gbtBuilder()->thread(FxChatThread::class)->build();

    expect($graph->threadSchema)->toBe(FxChatThread::class);
});

it('gives a graph without thread() a null schema', function () {
    expect(gbtBuilder()->build()->threadSchema)->toBeNull();
});
