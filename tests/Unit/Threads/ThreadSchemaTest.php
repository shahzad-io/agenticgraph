<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Shahzad\AgenticGraph\Exceptions\ThreadSchemaException;
use Shahzad\AgenticGraph\Threads\ThreadSchema;
use Shahzad\AgenticGraph\Threads\ThreadSnapshot;
use Shahzad\AgenticGraph\Threads\ThreadValidator;

class TsChatThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return ['goal' => 'none', 'pending' => null, 'offers' => [], 'stall' => 0];
    }

    public static function rules(): array
    {
        return [
            'goal' => ['required', Rule::in(['none', 'refund', 'login'])],
            'pending' => ['nullable', 'array'],
            'pending.kind' => ['required_with:pending', Rule::in(['team_offer', 'email'])],
            'offers' => ['array', 'max:3'],
            'offers.*' => ['string', 'max:10'],
            'stall' => ['integer', 'min:0', 'max:20'],
        ];
    }
}

/** Version 3 of the schema. Version 1 stored the goal as `topic`. */
class TsVersionedThread extends TsChatThread
{
    /** @var list<int> */
    public static array $upgraded = [];

    /** @var list<string> */
    public static array $seeded = [];

    public static function version(): int
    {
        return 3;
    }

    public static function upgrade(array $data, int $from): array
    {
        self::$upgraded[] = $from;
        if ($from === 1) {
            $data['goal'] = $data['topic'] ?? 'none';
            unset($data['topic']);
        }

        return $data;
    }

    public static function seed(string $threadId): array
    {
        self::$seeded[] = $threadId;

        return ['goal' => 'refund'];
    }
}

function tsSnapshot(array $state, int $schemaVersion = 1, string $schema = TsVersionedThread::class): ThreadSnapshot
{
    return new ThreadSnapshot('t1', 4, $state, $schema, $schemaVersion, new DateTimeImmutable, new DateTimeImmutable);
}

function tsFails(Closure $run): ThreadSchemaException
{
    try {
        $run();
    } catch (ThreadSchemaException $e) {
        return $e;
    }
    throw new RuntimeException('Expected ThreadSchemaException.');
}

beforeEach(function () {
    TsVersionedThread::$upgraded = [];
    TsVersionedThread::$seeded = [];
});

it('gives a schema version 1, no upgrade and no seed unless the app says so', function () {
    expect(TsChatThread::version())->toBe(1)
        ->and(TsChatThread::upgrade(['a' => 1], 1))->toBe(['a' => 1])
        ->and(TsChatThread::seed('t1'))->toBe([]);
});

it('fills every missing field from the defaults, in the order of defaults()', function () {
    $state = ThreadValidator::validate(TsChatThread::class, 't1', ['stall' => 2, 'goal' => 'refund']);

    expect($state)->toBe(['goal' => 'refund', 'pending' => null, 'offers' => [], 'stall' => 2]);
});

it('rejects a top-level key that is not in defaults()', function () {
    $e = tsFails(fn () => ThreadValidator::validate(TsChatThread::class, 't1', ['mood' => 'happy']));

    expect($e->reason)->toBe('unknown_field')->and($e->field)->toBe('mood')->and($e->threadId)->toBe('t1');
});

it('names the field of a rule error, also a nested one', function () {
    $top = tsFails(fn () => ThreadValidator::validate(TsChatThread::class, 't1', ['stall' => 99]));
    $nested = tsFails(fn () => ThreadValidator::validate(TsChatThread::class, 't1', ['pending' => ['kind' => 'fax']]));

    expect($top->reason)->toBe('invalid')->and($top->field)->toBe('stall')
        ->and($nested->reason)->toBe('invalid')->and($nested->field)->toBe('pending.kind');
});

it('throws when the JSON is over threads.max_bytes, and counts the default 65536 when the key is missing', function () {
    config()->set('agenticgraph.threads.max_bytes', 60);
    $e = tsFails(fn () => ThreadValidator::validate(TsChatThread::class, 't1', ['offers' => ['aaaaaaaaaa', 'bbbbbbbbbb', 'cccccccccc']]));
    expect($e->reason)->toBe('too_large')->and($e->field)->toBeNull();

    config()->set('agenticgraph.threads', null);
    expect(ThreadValidator::validate(TsChatThread::class, 't1', ['offers' => ['aaaaaaaaaa']]))->toHaveKey('offers');
    $e = tsFails(fn () => ThreadValidator::validate(TsChatThread::class, 't1', ['pending' => ['kind' => 'email', 'text' => str_repeat('x', 66000)]]));
    expect($e->reason)->toBe('too_large');
});

it('runs upgrade() once for each older version, in order, then validates the result', function () {
    $state = ThreadValidator::load(TsVersionedThread::class, 't1', tsSnapshot(['topic' => 'login', 'stall' => 1]));

    expect(TsVersionedThread::$upgraded)->toBe([1, 2])
        ->and($state)->toBe(['goal' => 'login', 'pending' => null, 'offers' => [], 'stall' => 1]);
});

it('does not upgrade a row that has the current version', function () {
    ThreadValidator::load(TsVersionedThread::class, 't1', tsSnapshot(['goal' => 'login'], schemaVersion: 3));

    expect(TsVersionedThread::$upgraded)->toBe([]);
});

it('throws when the stored version is newer than the code', function () {
    $e = tsFails(fn () => ThreadValidator::load(TsVersionedThread::class, 't1', tsSnapshot(['goal' => 'login'], schemaVersion: 4)));

    expect($e->reason)->toBe('schema_newer')->and($e->threadId)->toBe('t1');
});

it('runs seed() only when there is no row', function () {
    $fresh = ThreadValidator::load(TsVersionedThread::class, 'new-thread', null);
    expect(TsVersionedThread::$seeded)->toBe(['new-thread'])
        ->and($fresh)->toBe(['goal' => 'refund', 'pending' => null, 'offers' => [], 'stall' => 0]);

    ThreadValidator::load(TsVersionedThread::class, 't1', tsSnapshot(['goal' => 'none'], schemaVersion: 3));
    expect(TsVersionedThread::$seeded)->toBe(['new-thread']);
});

it('fills a field added since the last save and drops a removed one with a warning', function () {
    Log::spy();

    $state = ThreadValidator::load(TsVersionedThread::class, 't1', tsSnapshot(['goal' => 'login', 'old_field' => 'x'], schemaVersion: 3));

    expect($state)->toBe(['goal' => 'login', 'pending' => null, 'offers' => [], 'stall' => 0]);
    Log::shouldHaveReceived('warning')->once();
});

it('refuses a stored row that no longer matches the rules', function () {
    $e = tsFails(fn () => ThreadValidator::load(TsVersionedThread::class, 't1', tsSnapshot(['stall' => 500], schemaVersion: 3)));

    expect($e->reason)->toBe('invalid')->and($e->field)->toBe('stall');
});

it('lists the top-level fields that changed, and ignores key order', function () {
    $before = ['a' => 1, 'b' => ['x' => 1, 'y' => 2], 'c' => [1, 2]];

    expect(ThreadValidator::changedFields($before, ['c' => [1, 2], 'b' => ['y' => 2, 'x' => 1], 'a' => 1]))->toBe([])
        ->and(ThreadValidator::changedFields($before, ['a' => 1, 'b' => ['x' => 1, 'y' => 3], 'c' => [2, 1]]))->toBe(['b', 'c'])
        ->and(ThreadValidator::changedFields($before, ['a' => 1, 'b' => $before['b'], 'd' => 4]))->toBe(['c', 'd']);
});
