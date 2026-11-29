<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Execution\StreamingMode;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Nodes\AbstractNode;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamEvent;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Streaming\Events\StreamEventImpl;
use Shahzad\AgenticGraph\Streaming\Store\RedisStreamStore;
use Shahzad\AgenticGraph\Streaming\StreamContext;

/*
 * The Redis stream store on a real, disposable Redis (it is flushed), with phpredis and with predis. A key prefix is
 * set, as Laravel sets one by default.
 */

/** Puts an entry far ahead into the run's stream, so Redis rejects every later XADD of the run. */
class RssBlockStreamNode extends AbstractNode
{
    public function getRetryAttempts(): int
    {
        return 1;
    }

    public function execute(StateContract $state): StateContract
    {
        app(StreamStoreInterface::class)->append(rssEvent(app(StreamContext::class)->session()->streamId, 999999999));

        return $state;
    }
}

/**
 * @param  array<string, mixed>  $connectionOptions
 */
function rssStore(string $client, string $prefix = 'ag-test-', array $connectionOptions = []): RedisStreamStore
{
    $port = getenv('AGENTICGRAPH_TEST_REDIS_PORT');
    if ($port === false) {
        test()->markTestSkipped('Set AGENTICGRAPH_TEST_REDIS_PORT to the port of a disposable Redis.');
    }
    config()->set('database.redis.client', $client);
    config()->set('database.redis.options.prefix', $prefix);
    config()->set('database.redis.default.port', (int) $port);
    config()->set('database.redis.default.options', $connectionOptions);
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');
    Redis::flushdb();
    config()->set('agenticgraph.streaming.store.driver', 'redis');
    app()->forgetInstance(StreamStoreInterface::class);

    return new RedisStreamStore;
}

function rssEvent(string $streamId, int $seq, ?string $node = null): StreamEventImpl
{
    return new StreamEventImpl($streamId, 'exec-1', $node, null, null, 'custom', ['n' => $seq, 'url' => 'a/b'], $seq, null, new DateTimeImmutable);
}

/** @return list<array{0: int, 1: string|null, 2: mixed}> */
function rssRead(RedisStreamStore $store, string $streamId, int $from = 1): array
{
    return array_map(fn (StreamEvent $e) => [$e->seq(), $e->nodeName(), $e->payload()], iterator_to_array($store->readFrom($streamId, $from), false));
}

dataset('redis clients', ['phpredis', 'predis']);

it('appends and reads events', function (string $client, int $maxLen) {
    config()->set('agenticgraph.streaming.store.redis.max_len', $maxLen);
    $store = rssStore($client);

    $store->append(rssEvent('s1', 1, 'step'));
    $store->append(rssEvent('s1', 2));

    expect(rssRead($store, 's1'))->toBe([[1, 'step', ['n' => 1, 'url' => 'a/b']], [2, null, ['n' => 2, 'url' => 'a/b']]])
        ->and(rssRead($store, 's1', 2))->toHaveCount(1)
        ->and($store->firstSeq('s1'))->toBe(1)
        ->and($store->lastSeq('s1'))->toBe(2)
        ->and($store->lastSeq('none'))->toBeNull();
})->with('redis clients')->with(['with max_len' => 10000, 'without max_len' => 0]);

it('trims to max_len', function (string $client) {
    config()->set('agenticgraph.streaming.store.redis.max_len', 2);
    $store = rssStore($client);

    foreach ([1, 2, 3] as $seq) {
        $store->append(rssEvent('s1', $seq));
    }

    expect($store->firstSeq('s1'))->toBe(2)->and($store->lastSeq('s1'))->toBe(3);
})->with('redis clients');

it('truncates with one XTRIM that Redis accepts', function (string $client) {
    $store = rssStore($client);
    foreach (range(1, 6) as $seq) {
        $store->append(rssEvent('s1', $seq));
    }
    // The store's connection was resolved before events were on, so the listener goes on that instance.
    $connection = Redis::connection();
    $connection->setEventDispatcher(app('events'));
    $commands = new ArrayObject;
    Event::listen(CommandExecuted::class, fn (CommandExecuted $e) => $commands[] = $e->command);

    $store->truncate('s1', 4);

    expect($commands->getArrayCopy())->toBe(['xtrim']) // no XRANGE and XDEL fallback
        ->and(array_column(rssRead($store, 's1'), 0))->toBe([4, 5, 6]);
    if ($client === 'phpredis') {
        expect($connection->client()->getLastError())->toBeNull();
    }
})->with('redis clients');

it('reads with a blocking read, and waits when there is nothing new', function (string $client, string $prefix) {
    config()->set('agenticgraph.streaming.sse.use_blocking_reads', true);
    config()->set('agenticgraph.streaming.sse.poll_interval_ms', 300);
    $store = rssStore($client, $prefix);
    $store->append(rssEvent('s1', 1, 'step'));
    $store->append(rssEvent('s1', 2));

    expect(rssRead($store, 's1'))->toBe([[1, 'step', ['n' => 1, 'url' => 'a/b']], [2, null, ['n' => 2, 'url' => 'a/b']]])
        ->and(rssRead($store, 's1', 2))->toHaveCount(1);

    $started = microtime(true);
    expect(rssRead($store, 's1', 3))->toBe([])
        ->and(microtime(true) - $started)->toBeGreaterThan(0.25);
})->with('redis clients')->with(['with a key prefix' => 'ag-test-', 'without a prefix' => '']);

it('throws when Redis rejects the XADD of a duplicate id, and stores the next event', function (string $client) {
    $store = rssStore($client);
    $store->append(rssEvent('s1', 5));

    expect(fn () => $store->append(rssEvent('s1', 5)))->toThrow(Exception::class, 'equal or smaller');

    $store->append(rssEvent('s1', 6)); // an error of an earlier command must not fail this one

    expect(array_column(rssRead($store, 's1'), 0))->toBe([5, 6]);
})->with('redis clients');

it('throws for a rejected XADD when predis returns the error instead of throwing it', function () {
    $store = rssStore('predis', connectionOptions: ['exceptions' => false]);
    $store->append(rssEvent('s1', 5));

    expect(fn () => $store->append(rssEvent('s1', 5)))->toThrow(RuntimeException::class, 'equal or smaller');
});

function rssRun(): string
{
    AgenticGraph::register('rss-run', GraphBuilder::create('rss-run')
        ->addNode('step', RssBlockStreamNode::class)
        ->setEntryPoint('step')
        ->addExitPoint('step')
        ->build());

    return AgenticGraph::execute('rss-run', new State, new ExecutionOptions(mode: ExecutionMode::SYNC, streaming: StreamingMode::SSE))->id();
}

it('logs a warning and completes the run for a rejected XADD with store_fatal false', function (string $client) {
    rssStore($client);
    config()->set('agenticgraph.streaming.errors.store_fatal', false);
    $warnings = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $e) use ($warnings): void {
        if ($e->message === 'Non-fatal stream store write failed') {
            $warnings[] = $e->context;
        }
    });

    $id = rssRun();

    expect(DB::table('agenticgraph_executions')->where('id', $id)->value('status'))->toBe('completed')
        ->and(count($warnings))->toBeGreaterThan(0)
        ->and($warnings[0]['message'])->toContain('equal or smaller');
})->with('redis clients');

it('fails the run for a rejected XADD with store_fatal true', function (string $client) {
    rssStore($client);
    config()->set('agenticgraph.streaming.errors.store_fatal', true);

    expect(fn () => rssRun())->toThrow(Exception::class, 'equal or smaller')
        ->and(DB::table('agenticgraph_executions')->value('status'))->toBe('failed');
})->with('redis clients');
