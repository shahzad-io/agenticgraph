# Thread examples

Docs: `/docs/threads`, `/docs/nodes`, `/docs/guide-testing`

## A chat graph with a thread

The schema lists every field with its start value. A new field needs no version change: it is filled from `defaults()` when an old thread loads.

```php
namespace App\Chat;

use Shahzad\AgenticGraph\Threads\ThreadSchema;

final class ChatThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return [
            'goal' => 'none',
            'pending' => null,   // ['kind' => 'team_offer', 'asked_text' => '...']
            'offers' => [],
            'ticket_ref' => null,
            'stall' => 0,
        ];
    }

    public static function rules(): array
    {
        return [
            'goal' => ['required', 'in:none,refund,login,ticket'],
            'pending' => ['nullable', 'array'],
            'pending.kind' => ['required_with:pending', 'in:team_offer,email'],
            'pending.asked_text' => ['required_with:pending', 'string', 'max:500'],
            'offers' => ['array', 'max:10'],
            'offers.*' => ['string', 'max:40'],
            'ticket_ref' => ['nullable', 'string', 'max:64'],
            'stall' => ['integer', 'min:0', 'max:20'],
        ];
    }
}
```

A controller starts a turn. The controller checks that the visitor owns the conversation, then passes its id.

```php
use App\Chat\ChatThread;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\State\State;

$graph = GraphBuilder::create('chat')
    ->thread(ChatThread::class)
    ->addNode('agent', AgentNode::class)
    ->setEntryPoint('agent')
    ->addExitPoint('agent')
    ->build();

$handle = AgenticGraph::run('chat', new State(['message' => $text]), thread: (string) $conversation->id);
$reply = $handle->getFinalState()->get('reply');
```

## Serialize the runs of one thread

Two runs that overlap on one thread make the second one fail with `ThreadConflictException`. A streamed reply may already be sent by then. Give the job a lock keyed by the thread id, and send each turn through it:

```php
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;

final class ChatTurnJob implements ShouldQueue
{
    use InteractsWithQueue; // release(): WithoutOverlapping calls it when the lock is held
    use Queueable;

    public int $tries = 0; // a released turn does not fail; it waits up to retryUntil()

    public int $maxExceptions = 1; // a turn that throws fails once and does not run again

    public function __construct(public string $conversationId, public string $text) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->conversationId))->releaseAfter(2)->expireAfter(300)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(5);
    }

    public function handle(): void
    {
        AgenticGraph::run('chat', new State(['message' => $this->text]), thread: $this->conversationId);
    }
}
```

Without `InteractsWithQueue` the job fails with "Call to undefined method release()". Without `$tries = 0` and `retryUntil()` a turn that waits for the lock fails after its tries.

## Read and write in a node

```php
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Nodes\AbstractNode;

final class IntakeNode extends AbstractNode
{
    public function execute(StateContract $state): StateContract
    {
        if ($state->get('thread.goal') === 'none' && $state->has('intent')) {
            $state = $state->set('thread.goal', $state->get('intent'));
        }

        return $state->set('thread.stall', 0);
    }
}
```

## A tool that patches the thread

The tool returns text for the model and a patch. The core checks the patch when the tool returns and applies it when the node attempt ends well.

```php
use Prism\Prism\Tool;
use Shahzad\AgenticGraph\Tools\StatePatch;
use Shahzad\AgenticGraph\Tools\TerminalResult;
use Shahzad\AgenticGraph\Tools\ToolReply;

$offerTeam = (new Tool)->as('offer_team')
    ->for('Offer to pass the chat to the support team.')
    ->using(fn (): ToolReply => ToolReply::text(
        'The offer is recorded. Ask the visitor if the team may contact them.',
        StatePatch::make()
            ->set('pending', ['kind' => 'team_offer', 'asked_text' => 'May the team contact you?'])
            ->push('offers', 'team')
            ->inc('stall'),
    ));

$handover = (new Tool)->as('request_handover')
    ->for('Pass the chat to the team. Only after the visitor accepted a team offer.')
    ->using(function () use ($tickets): TerminalResult {
        $ref = $tickets->open();

        return TerminalResult::reply(
            'I passed your chat to the team. They will contact you by email.',
            ['ticket' => $ref],
            StatePatch::make()->forget('pending')->set('ticket_ref', $ref)->set('goal', 'ticket'),
        );
    });
```

`push('offers', 'team', keepLast: 10)` keeps the newest 10 items, so a list with a `max:10` rule does not refuse the patch on the 11th push.

A node that runs the model a second time in one attempt, because it refused the first result, drops the patches of the first run before it asks again:

```php
$first = $request->run();
if (! $this->acceptable($first)) {
    $this->forgetToolPatches();   // the patches of $first do not reach the thread
    $second = $request->run();    // the patches of this run still apply
}
```

## A guard on the request

The guard runs before each handler. It sees the state you pass, and in a thread run the patches that the earlier calls of the same request made. A refused call runs no handler and adds no patch.

```php
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Nodes\PrismNode;

final class AgentNode extends PrismNode
{
    public function execute(StateContract $state): StateContract
    {
        $run = $this->llm()
            ->prompt('{message}')
            ->vars(['message' => (string) $state->get('message')])
            ->withoutCache()
            ->tools($this->chatTools())
            ->terminalTools(['request_handover'])
            ->guardTools($state, function (ToolCall $call, StateContract $state): ?string {
                $needsOffer = $call->name === 'request_handover' && $state->get('thread.pending.kind') !== 'team_offer';

                return $needsOffer ? 'A handover needs a team offer that the visitor accepted.' : null;
            })
            ->maxSteps(5)
            ->run();

        return $state->set('reply', $run->text);
    }

    /** @return list<Tool> search, offer_team and request_handover: the tools of the examples above */
    private function chatTools(): array
    {
        return [];
    }
}
```

## Test a threaded graph

Run with a thread id, fake the model, and assert the saved row. A conflict is a failed run.

```php
use Illuminate\Support\Facades\DB;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Testing\Llm;

it('saves the offer in the thread', function () {
    Llm::fake([$modelReplyThatCallsOfferTeam, 'May the team contact you?']);

    AgenticGraph::run('chat', new State(['message' => 'I want a refund']), thread: 'conv-1');

    $snapshot = AgenticGraph::threads()->get('conv-1');
    expect($snapshot->version)->toBe(1)
        ->and($snapshot->state['pending']['kind'])->toBe('team_offer')
        ->and($snapshot->state['offers'])->toBe(['team']);
});
```

To start from a stored thread, write it with `AgenticGraph::threads()->put('conv-1', ChatThread::class, ['offers' => ['team']])` before the run. The schema checks the state (defaults fill the rest) and the version is 1 for a new thread, as after a run's save. Do not write the table or call `save()` yourself.

`$run->patches` (an `LlmResponse` property) lists the accepted patches of a request, so a unit test of a node can assert them without a database.
