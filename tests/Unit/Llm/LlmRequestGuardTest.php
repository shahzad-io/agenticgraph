<?php

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Llm\LlmRequest;
use Shahzad\AgenticGraph\Nodes\PrismNode;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

class GuardProbeNode extends PrismNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state;
    }

    public function call(Closure $build): mixed
    {
        return $build($this->llm());
    }
}

/** A tool that records its runs in $ran. */
function guardTool(array &$ran = [], string $name = 'lookup'): Tool
{
    return (new Tool)->as($name)->for('Look up a value')->withStringParameter('q', 'query')->using(function (string $q) use (&$ran, $name): string {
        $ran[] = $name.':'.$q;

        return "found {$q}";
    });
}

/** The model calls lookup(q: a) in step 1 and answers in step 2. */
function guardReplies(int $runs = 1): array
{
    $step = fn () => TextResponseFake::make()->withToolCalls([new ToolCall('c1', 'lookup', ['q' => 'a'])])->withFinishReason(FinishReason::ToolCalls);

    return array_merge(...array_map(fn () => [$step(), 'ok'], range(1, $runs)));
}

describe('guardTools()', function () {
    it('is immutable: it returns a new request, the original has no guard, and a guard does not stay on the node', function () {
        $ran = [];
        $tool = guardTool($ran);
        $node = new GuardProbeNode;
        [$base, $guarded] = $node->call(function (LlmRequest $llm) use ($tool): array {
            $base = $llm->prompt('Look it up')->maxSteps(3)->tools([$tool]);

            return [$base, $base->guardTools(new State, fn (): string => 'Not now.')];
        });
        Llm::fake(guardReplies(3));

        expect($guarded)->not->toBe($base);

        $guarded->run();
        expect($ran)->toBe([]);

        $base->run(); // the original request has no guard, and the guard of the last request is gone
        expect($ran)->toBe(['lookup:a']);

        $response = $guarded->run();
        expect($ran)->toBe(['lookup:a'])->and($response->toolResults[0]->error)->toBe('ERROR: Not now.');
    });

    it('lets a call through when the closure returns null', function () {
        $ran = [];
        $tool = guardTool($ran);
        Llm::fake(guardReplies());

        $response = (new GuardProbeNode)->call(fn (LlmRequest $llm) => $llm->prompt('Look it up')->maxSteps(3)->tools([$tool])->guardTools(new State, fn (): ?string => null)->run());

        expect($ran)->toBe(['lookup:a'])->and($response->toolResults[0]->error)->toBeNull();
    });

    it('throws in run() when a tool is concurrent(), whichever order the calls came in, and sends no request', function (Closure $build) {
        $fake = Llm::fake(['never sent']);
        $concurrent = guardTool()->concurrent();
        $guard = fn (): ?string => null;

        expect(fn () => (new GuardProbeNode)->call(fn (LlmRequest $llm) => $build($llm->prompt('x'), $concurrent, $guard)->run()))
            ->toThrow(LogicException::class, 'concurrent()');
        $fake->prism()->assertCallCount(0);
    })->with([
        'tools then guard' => [fn (LlmRequest $llm, Tool $tool, Closure $guard) => $llm->tools([$tool])->guardTools(new State, $guard)],
        'guard then tools' => [fn (LlmRequest $llm, Tool $tool, Closure $guard) => $llm->guardTools(new State, $guard)->tools([$tool])],
        'a tool that an MCP request lists' => [fn (LlmRequest $llm, Tool $tool, Closure $guard) => $llm->mcp('docs', ['tools' => [$tool]])->guardTools(new State, $guard)],
    ]);

    it('does not throw for a concurrent() tool when there is no guard', function () {
        config(['concurrency.default' => 'sync']); // the tool runs in this process
        Llm::fake(guardReplies());

        $response = (new GuardProbeNode)->call(fn (LlmRequest $llm) => $llm->prompt('x')->maxSteps(3)->tools([guardTool()->concurrent()])->run());

        expect($response->text)->toBe('ok');
    });

    it('throws when the request has no tools, because a guard that never runs protects nothing', function () {
        Llm::fake(['never sent']);

        expect(fn () => (new GuardProbeNode)->call(fn (LlmRequest $llm) => $llm->prompt('x')->guardTools(new State, fn (): ?string => null)->run()))
            ->toThrow(LogicException::class, 'guardTools() needs tools() or mcp()');
    });
});
