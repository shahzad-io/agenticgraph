<?php

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Llm\LlmResponse;
use Shahzad\AgenticGraph\Nodes\PrismNode;
use Shahzad\AgenticGraph\Threads\ThreadSchema;
use Shahzad\AgenticGraph\Tools\StatePatch;
use Shahzad\AgenticGraph\Tools\TerminalResult;
use Shahzad\AgenticGraph\Tools\ToolReply;

/**
 * Fixtures of the tool patch tests (tests/Feature/Threads/ToolPatch*): a schema with a list, a nested object and a
 * counter, a node that runs a request with a fixed set of tools, and the model reply that calls some of them.
 * Every name starts with Fx, because test classes share one namespace.
 */
class FxToolThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return ['goal' => 'none', 'pending' => null, 'offers' => [], 'ticket_ref' => null, 'stall' => 0];
    }

    public static function rules(): array
    {
        return [
            'goal' => ['required', 'in:none,refund,login,ticket'],
            'pending' => ['nullable', 'array'],
            'pending.kind' => ['required_with:pending', 'in:team_offer,email'],
            'offers' => ['array', 'max:5'],
            'offers.*' => ['string', 'max:20'],
            'ticket_ref' => ['nullable', 'string', 'max:64'],
            'stall' => ['integer', 'min:0', 'max:20'],
        ];
    }
}

/**
 * Runs one request with the tools of fxPatchTools(). The statics are the test's knobs and probes: the terminal tools,
 * the retry budget, a closure that changes the state after the request, the last response, and the handlers that ran.
 */
class FxToolNode extends PrismNode
{
    /** @var list<string> */
    public static array $terminal = [];

    public static int $retries = 0;

    public static int $attempts = 0;

    public static ?LlmResponse $last = null;

    /** @var list<string> */
    public static array $ran = [];

    /** @var (Closure(StateContract): StateContract)|null */
    public static ?Closure $after = null;

    /** @var (Closure(StateContract): StateContract)|null changes the state before the request, as a node's own write does */
    public static ?Closure $before = null;

    /** @var (Closure(ToolCall, StateContract): ?string)|null the guard of the request (guardTools), set by the guard tests */
    public static ?Closure $guard = null;

    public static function reset(): void
    {
        [self::$terminal, self::$retries, self::$attempts, self::$last, self::$ran, self::$after, self::$guard, self::$before] = [[], 0, 0, null, [], null, null, null];
    }

    public function execute(StateContract $state): StateContract
    {
        self::$attempts++;
        if (self::$before !== null) {
            $state = (self::$before)($state);
        }
        // A guarded request cannot hold a concurrent() tool (guardTools() throws), so the guard tests leave it out.
        $tools = self::$guard === null ? fxPatchTools() : array_values(array_filter(fxPatchTools(), fn (Tool $tool): bool => ! $tool->isConcurrent()));
        $request = $this->llm()->prompt('Help the visitor.')->maxSteps(5)->tools($tools);
        if (self::$terminal !== []) {
            $request = $request->terminalTools(self::$terminal);
        }
        if (self::$guard !== null) {
            $request = $request->guardTools($state, self::$guard);
        }
        self::$last = $response = $request->run();
        $state = $state->set('reply', $response->text);

        return self::$after !== null ? (self::$after)($state) : $state;
    }

    public function getRetryAttempts(): int
    {
        return self::$retries;
    }

    public function getRetryDelay(): int
    {
        return 0;
    }
}

/** @return list<Tool> */
function fxPatchTools(): array
{
    $tool = function (string $name, Closure $handler, bool $concurrent = false): Tool {
        $tool = (new Tool)->as($name)->for($name)->withStringParameter('q', 'query')->using(function (string $q) use ($name, $handler) {
            FxToolNode::$ran[] = $name;

            return $handler();
        });

        return $concurrent ? $tool->concurrent() : $tool;
    };
    $patch = StatePatch::make(...);

    return [
        $tool('offer', fn () => ToolReply::text('Offer recorded.', $patch()->set('pending', ['kind' => 'team_offer'])->push('offers', 'team')->inc('stall'))),
        $tool('bump', fn () => ToolReply::text('Bumped.', $patch()->inc('stall'))),
        $tool('push_a', fn () => ToolReply::text('Pushed a.', $patch()->push('offers', 'a'))),
        $tool('push_b', fn () => ToolReply::text('Pushed b.', $patch()->push('offers', 'b'))),
        $tool('goal_refund', fn () => ToolReply::text('Goal refund.', $patch()->set('goal', 'refund'))),
        $tool('goal_login', fn () => ToolReply::text('Goal login.', $patch()->set('goal', 'login'))),
        $tool('plain', fn () => 'Plain text.'),
        $tool('reply_no_patch', fn () => ToolReply::text('No patch here.')),
        $tool('explode', fn () => throw new RuntimeException('db down')),
        $tool('failed_with_patch', fn () => ToolReply::text('ERROR: upstream down', $patch()->inc('stall'))),
        // A patch the core refuses, one for each reason.
        $tool('half_bad', fn () => ToolReply::text('Never seen.', $patch()->inc('stall')->set('goal', 'nonsense'))),
        $tool('bad_schema', fn () => ToolReply::text('Never seen.', $patch()->set('goal', 'nonsense'))),
        $tool('bad_path', fn () => ToolReply::text('Never seen.', $patch()->set('thread.goal', 'refund'))),
        $tool('bad_field', fn () => ToolReply::text('Never seen.', $patch()->set('nope', 1))),
        $tool('bad_push', fn () => ToolReply::text('Never seen.', $patch()->push('stall', 1))),
        $tool('too_big', fn () => ToolReply::text('Never seen.', $patch()->set('pending', ['kind' => 'email', 'blob' => str_repeat('x', 400)]))),
        $tool('concurrent_bump', fn () => ToolReply::text('Never seen.', $patch()->inc('stall')), concurrent: true),
        // Terminal tools: the run ends after the step in which one of them returns, when it is in terminalTools().
        $tool('handover', fn () => TerminalResult::reply('I passed your chat to the team.', ['ticket' => 'T-1'], $patch()->forget('pending')->set('ticket_ref', 'T-1')->set('goal', 'ticket'))),
        $tool('handover_two', fn () => TerminalResult::reply('A second reply.', ['ticket' => 'T-2'], $patch()->inc('stall')->push('offers', 'two'))),
        $tool('handover_bad', fn () => TerminalResult::reply('Never seen.', ['ticket' => 'T-3'], $patch()->set('goal', 'nonsense'))),
    ];
}

/** A model reply that calls the tools, in this order, in one step. */
function fxToolCalls(string ...$names): TextResponseFake
{
    $calls = array_map(fn (int $i, string $name) => new ToolCall("c{$i}", $name, ['q' => 'A1']), array_keys($names), $names);

    return TextResponseFake::make()->withToolCalls($calls)->withFinishReason(FinishReason::ToolCalls);
}
