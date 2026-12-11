<?php

use Illuminate\Support\Facades\DB;
use Shahzad\AgenticGraph\Contracts\RouterInterface;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Execution\ExecutionContext;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\Nodes\AbstractNode;
use Shahzad\AgenticGraph\Nodes\PrismNode;
use Shahzad\AgenticGraph\Threads\ThreadSchema;

/**
 * Fixtures of the 0.6 thread tests (tests/Feature/Threads): one schema, a few nodes, and helpers that build a graph
 * and read the table. Every name starts with Fx, because test classes share one namespace.
 */
class FxChatThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return ['goal' => 'none', 'stall' => 0, 'pending' => null];
    }

    public static function rules(): array
    {
        return [
            'goal' => ['required', 'in:none,refund,login,order,ticket'],
            'stall' => ['integer', 'min:0', 'max:20'],
            'pending' => ['nullable', 'array'],
        ];
    }
}

/** Reads thread.goal and the version it was read at, then sets goal and stall when the input state asks for it. */
class FxTurnNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        $state = $state->set('seen_goal', $state->get('thread.goal'))->set('seen_version', $state->get('_thread.version'));
        if ($state->has('want')) {
            $state = $state->set('thread.goal', $state->get('want'));
        }
        if ($state->has('stall_to')) {
            $state = $state->set('thread.stall', $state->get('stall_to'));
        }

        return $state;
    }
}

/** Counts its attempts, has a retry budget, and sets a thread field to a value that breaks the schema. */
class FxBadFieldNode extends AbstractNode
{
    public static int $attempts = 0;

    public function execute(StateContract $state): StateContract
    {
        self::$attempts++;

        return $state->set('thread.stall', 'not a number');
    }

    public function getRetryAttempts(): int
    {
        return 2;
    }

    public function getRetryDelay(): int
    {
        return 0;
    }
}

/** The control of FxBadFieldNode: the same budget, and an error that is not a thread error. */
class FxPlainFailNode extends AbstractNode
{
    public static int $attempts = 0;

    public function execute(StateContract $state): StateContract
    {
        self::$attempts++;

        throw new RuntimeException('plain failure');
    }

    public function getRetryAttempts(): int
    {
        return 2;
    }

    public function getRetryDelay(): int
    {
        return 0;
    }
}

/** Runs the closure in $before while the run is open, for example another run that saves the same thread. */
class FxHookNode extends AbstractNode
{
    /** @var (Closure(StateContract): void)|null */
    public static ?Closure $before = null;

    public function execute(StateContract $state): StateContract
    {
        if (self::$before !== null) {
            (self::$before)($state);
        }

        return $state;
    }

    public function getRetryAttempts(): int
    {
        return 0;
    }
}

/** Interrupts before it runs until the input says approved, as a human approval does. */
class FxGateNode extends PrismNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('gate_passed', true);
    }

    public function shouldInterrupt(StateContract $state): bool
    {
        return ! $state->get('approved', false);
    }

    public function getInterruptReason(StateContract $state): string
    {
        return 'Needs approval';
    }

    public function onResume(StateContract $state, mixed $humanInput): StateContract
    {
        return $state->set('approved', true);
    }
}

/** Fails until FxFlakyNode::$fail is false: a run that can be resumed from a checkpoint. */
class FxFlakyNode extends AbstractNode
{
    public static bool $fail = true;

    public function execute(StateContract $state): StateContract
    {
        if (self::$fail) {
            throw new RuntimeException('flaky');
        }

        return $state->set('flaky_done', true);
    }

    public function getRetryAttempts(): int
    {
        return 0;
    }
}

/** Sets a top-level thread field that the schema does not list. */
class FxUnknownFieldNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('thread.nope', 1);
    }

    public function getRetryAttempts(): int
    {
        return 0;
    }
}

/** Returns a state that is not the input state: it drops the thread keys. */
class FxDropThreadNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->forget('_thread');
    }

    public function getRetryAttempts(): int
    {
        return 0;
    }
}

/** A parallel branch that writes one thread field: goal (input key branch_goal, default refund). */
class FxGoalBranch extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('thread.goal', $state->get('branch_goal', 'refund'));
    }
}

/** A parallel branch that writes one thread field: stall. */
class FxStallBranch extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('thread.stall', 2);
    }
}

/** A parallel branch that writes another goal than FxGoalBranch does. */
class FxOtherGoalBranch extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        return $state->set('thread.goal', 'login');
    }
}

class FxFanOutRouter implements RouterInterface
{
    public function route(StateContract $state): string|array
    {
        return ['b1', 'b2'];
    }

    public function getAvailableRoutes(): array
    {
        return ['b1', 'b2'];
    }

    public function getDefaultRoute(): ?string
    {
        return null;
    }

    public function validateRoute(string $route): bool
    {
        return in_array($route, ['b1', 'b2'], true);
    }
}

/**
 * start -> (b1, b2 in parallel) -> join, a thread graph. The join node reads the thread after the merge.
 *
 * @param  class-string  $b1
 * @param  class-string  $b2
 */
function fxFanOutGraph(string $name, string $b1, string $b2): void
{
    AgenticGraph::register($name, GraphBuilder::create($name)
        ->thread(FxChatThread::class)
        ->addNode('start', FxHookNode::class)
        ->addNode('b1', $b1)
        ->addNode('b2', $b2)
        ->addNode('join', FxTurnNode::class)
        ->addConditionalEdge('start', new FxFanOutRouter)
        ->addJoin(['b1', 'b2'], 'join')
        ->addEdge('b1', 'join')
        ->addEdge('b2', 'join')
        ->setEntryPoint('start')
        ->addExitPoint('join')
        ->build());
}

/**
 * A linear graph of the node classes, registered under $name. $schema null builds a graph without thread().
 *
 * @param  list<class-string>  $nodes
 * @param  class-string<ThreadSchema>|null  $schema
 */
function fxGraph(string $name, array $nodes, ?string $schema = FxChatThread::class): void
{
    $builder = GraphBuilder::create($name);
    if ($schema !== null) {
        $builder->thread($schema);
    }
    foreach ($nodes as $i => $class) {
        $builder->addNode("n{$i}", $class);
        if ($i > 0) {
            $builder->addEdge('n'.($i - 1), "n{$i}");
        }
    }
    AgenticGraph::register($name, $builder->setEntryPoint('n0')->addExitPoint('n'.(count($nodes) - 1))->build());
}

/** @return object{id: string, schema: string, schema_version: int|string, version: int|string, state: string, bytes: int|string, last_execution_id: ?string, created_at: string, updated_at: string}|null */
function fxThreadRow(string $id): ?object
{
    return DB::table('agenticgraph_threads')->where('id', $id)->first();
}

/** @return array<string, mixed> the stored state of a thread in the order of its schema defaults, or [] when there is no row */
function fxThreadState(string $id): array
{
    $row = fxThreadRow($id);
    if ($row === null) {
        return [];
    }
    // MySQL stores a JSON object with its keys sorted, so the order of the defaults is put back.
    $state = json_decode($row->state, true);

    return array_replace(array_intersect_key($row->schema::defaults(), $state), $state);
}

/** The id of the run that a node is part of. */
function fxRunId(): string
{
    return app(ExecutionContext::class)->executionId;
}
