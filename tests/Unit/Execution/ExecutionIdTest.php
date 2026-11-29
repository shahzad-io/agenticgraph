<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Shahzad\AgenticGraph\Exceptions\InvalidExecutionIdException;
use Shahzad\AgenticGraph\Execution\ExecutionCoordinator;
use Shahzad\AgenticGraph\Execution\ExecutionId;
use Shahzad\AgenticGraph\Tracing\TraceContext;

const EXEC_ID_PATTERN = '/^exec_\d{10}\.\d{6}_[0-9a-f]{16}$/';

it('generates exec_{time}.{6 digits}_{16 hex}, unique, at most 200 characters', function () {
    $ids = array_map(fn () => ExecutionId::generate(), range(1, 500));

    expect($ids[0])->toMatch(EXEC_ID_PATTERN)
        ->and(array_unique($ids))->toHaveCount(500)
        ->and(max(array_map('strlen', $ids)))->toBeLessThanOrEqual(200);
});

it('sorts ids in creation order, whatever the digits of the time', function (string $earlier, string $later) {
    $at = fn (string $time): string => $this->travelTo(Carbon::createFromFormat('U.u', $time), fn () => ExecutionId::generate());
    [$first, $second] = [$at($earlier), $at($later)];

    expect(strcmp($first, $second))->toBeLessThan(0, "{$first} must sort before {$second}");
})->with([
    '.0999 then .1' => ['1793538511.099900', '1793538511.100000'],
    '.1 then .1001' => ['1793538511.100000', '1793538511.100100'],
    '.12 then .1201' => ['1793538511.120000', '1793538511.120100'],
    'a whole second then .0001' => ['1793538511.000000', '1793538511.000100'],
    'one microsecond apart' => ['1793538511.100000', '1793538511.100001'],
    'the end of a second then the next' => ['1793538511.999999', '1793538512.000000'],
]);

it('writes the time with 10 and 6 digits, trailing zeros kept', function () {
    $this->travelTo(Carbon::createFromFormat('U.u', '1793538511.000000'));

    expect(ExecutionId::generate())->toStartWith('exec_1793538511.000000_');
});

it('resolve keeps a given id up to 200 characters, generates for null, refuses longer', function () {
    expect(ExecutionId::resolve('my-id'))->toBe('my-id')
        ->and(ExecutionId::resolve(str_repeat('a', 200)))->toHaveLength(200)
        ->and(ExecutionId::resolve(null))->toMatch(EXEC_ID_PATTERN);

    expect(fn () => ExecutionId::resolve(str_repeat('a', 201)))
        ->toThrow(InvalidExecutionIdException::class, '200');
});

it('the TraceContext fallback uses the shared generator, not uniqid', function () {
    expect(TraceContext::fromArray([])->getExecutionId())->toMatch(EXEC_ID_PATTERN);
});

it('execute() rejects a caller-supplied id over 200 characters before running', function () {
    $coordinator = ExecutionCoordinator::fromContainer();

    expect(fn () => $coordinator->execute(createSimpleGraph(), createTestState(), executionId: str_repeat('a', 201)))
        ->toThrow(InvalidExecutionIdException::class);
});
