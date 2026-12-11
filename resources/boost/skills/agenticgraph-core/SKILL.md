---
name: agenticgraph-core
description: "Build AgenticGraph agent graphs in Laravel: GraphBuilder, nodes (AbstractNode, PrismNode), state, conversation state across runs (threads), tool state patches and tool guards, edges, routers, cyclic and parallel graphs, interrupts and checkpoints, MCP tools, middleware, lifecycle events, the CLI, and testing graphs and nodes."
---

# AgenticGraph Core

docs-sha: 9d40c37

Condensed from the AgenticGraph docs (`/docs/...` paths below) at that commit. When a detail here and the package source disagree, the source wins.

Other skills, use them when installed: `agenticgraph-streaming` for `stream()`, `broadcast()`, SSE and the JS clients. `agenticgraph-tracing` for traces, spans and AgenticPulse. `agenticgraph-vector` for retrieval and vector stores, if `agenticgraph/vector` is installed.

## Rules

1. Model and provider names live in config (`AGENTICGRAPH_PRISM_MODEL`) or in the node property `$model`. Names in this skill are examples, labelled as such. `->model()` on a call is an exception: say why in a comment.
2. Visitor text reaches a model only through `vars()` on a template, or through `history()`. Never put it in a template string, a `system()` string or `user()`.
3. Dynamic text (model output, JSON, user input) goes in `vars()`, never in the template string.
4. Chat replies: call `->withoutCache()`. Caching is off by default, and tool and MCP requests never cache.
5. A string passed to `prompt()` is a template. Never join or interpolate runtime values (visitor text, model output, retrieved content) into prompt text; pass them through `vars()` or `history()`. Write literal braces as `{{` and `}}`.
6. Two templates in one request throw. So do a schema with tools, and a request with only `system()`.
7. On reasoning models `$maxTokens` includes the reasoning tokens: a limit that suits a normal model can give an empty reply (streamed) or a `max tokens exceeded` error (OpenAI, not streamed and structured). A streamed call cut by the limit returns `length` with the real usage. Set the reasoning level on the node (`protected ?string $reasoning`, one of `off`, `low`, `medium`, `high`) or with `->reasoning()` on one request; never in config, and never through raw `$providerOptions` when a level covers it.
8. Test LLM nodes and routers with `Llm::fake()` (`Shahzad\AgenticGraph\Testing\Llm`), not `Prism::fake()`: it asserts what the node resolved (vars, settings with their sources, prompt file, history). Keep `Prism::fake()` for code that calls Prism directly.

## Task: install and configure

```bash
composer require agenticgraph/agenticgraph:^0.5
php artisan vendor:publish --tag=agenticgraph-config
php artisan vendor:publish --tag=agenticgraph-migrations
php artisan migrate
php artisan agenticgraph:list
```

- Migrations are required before the first run. Every run writes a row to `agenticgraph_executions`. They create `agenticgraph_executions`, `agenticgraph_checkpoints`, `agenticgraph_interrupts` and `stream_events`.
- Package discovery registers the provider and the `AgenticGraph` and `Trace` facades. Prism and Relay come with it.
- There is no `agenticgraph:install`.

Docs: `/docs/getting-started`

```dotenv
AGENTICGRAPH_PRISM_MODEL=openai:gpt-4o-mini   # example; pick your own provider:model
AGENTICGRAPH_STORAGE=database
AGENTICGRAPH_CHECKPOINT_ENABLED=true
AGENTICGRAPH_QUEUE_CONNECTION=database
AGENTICGRAPH_QUEUE_NAME=agenticgraph
```

- `AGENTICGRAPH_PRISM_MODEL` has no default. Set it, or `$model` on the node or router, as `provider:model`. A missing model or a model without a provider throws `MissingModelException` on the first Prism call. The provider key (`OPENAI_API_KEY`, `ANTHROPIC_API_KEY`) is Prism's env.
  Ollama: the model string is `ollama:<tag>`, `OLLAMA_URL=http://localhost:11434` (the server root, no `/v1`), and run `ollama pull <tag>` first. `reasoning()` maps to Ollama's thinking option. On a thinking model set a high `$maxTokens` or `reasoning('off')`, or thinking can use the whole budget and leave an empty answer.
- `AGENTICGRAPH_STORAGE`: `database` (default), `redis` or `file`. Same value in every environment, or resume cannot find snapshots.
- `AGENTICGRAPH_QUEUE_CONNECTION` defaults to `redis`. It matters only for async runs, async fan-out and async resume. Run a worker on the graph queue: `php artisan queue:work --queue=agenticgraph`. Schedule `agenticgraph:executions:expire` every minute (0.2.1), so an async run no worker took ends as `failed` instead of staying `queued`. Since core 0.5.0 it also repairs run ends, so schedule it also for sync-only apps, after the migration; see the `agenticgraph-streaming` skill.
- `AGENTICGRAPH_MAX_ITERATIONS` (1000) caps a run.
- Run data is kept until it is pruned. See "Task: keep or delete run data".

Docs: `/docs/getting-started`

## Task: build a graph

A graph in config is a class with a static `build()` that returns a `Graph`.

```php
namespace App\Graphs;

use App\Nodes\DraftNode;
use App\Nodes\PublishNode;
use App\Routers\QualityRouter;
use Shahzad\AgenticGraph\Graph\Graph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;

final class ContentGraph
{
    public static function build(): Graph
    {
        return GraphBuilder::create('content')
            ->description('Draft, review, publish')
            ->addNode('draft', DraftNode::class)
            ->addNode('publish', PublishNode::class)
            ->setEntryPoint('draft')
            ->addConditionalEdge('draft', QualityRouter::class)
            ->addExitPoint('publish')
            ->build();
    }
}
```

```php
// config/agenticgraph.php
'graphs' => [
    'content' => \App\Graphs\ContentGraph::class,
],
```

- `build()` throws `InvalidGraphException` without an entry point or an exit, when a node is unreachable from the entry, or when no exit is reachable. Reachability follows each router's `getAvailableRoutes()`, so list every node a router can return.
- `AgenticGraph::register($name, $graph)` registers at runtime (tests, service providers). Config graphs are built on first use by `AgenticGraph::getOrBuild()`.
- Resume and async jobs rebuild graphs by name. Keep production graphs in config.
- Labels, descriptions, the run outcome and its headline are declared on the graph. See the Annotations section of the `agenticgraph-tracing` skill.

Docs: `/docs/graph`, `/docs/api/graph`

## Task: write a node

Use `AbstractNode` for deterministic work (validation, math, DB, HTTP). Use `PrismNode` when language is the point.

```php
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Nodes\AbstractNode;

final class ValidateOrderNode extends AbstractNode
{
    public function __construct(private \App\Services\Inventory $inventory) {}

    public function execute(StateContract $state): StateContract
    {
        $inStock = $this->inventory->has((string) $state->get('order.sku'));

        return $state->set('order.in_stock', $inStock);
    }
}
```

- Nodes are resolved from the container, so constructor injection works.
- `protected ?string $name` overrides the node name used in events and spans.
- Retries: `getRetryAttempts()` (3), `getRetryDelay()` (1000 ms), `shouldRetry($e)`. Override them on the node.
- Hooks: `onBefore`, `onAfter`, `onError`. Retries wrap `onBefore → execute → onAfter`.
- Nodes have no timeout setting. Bound a model call with `->timeout()`, a queued run with `AGENTICGRAPH_EXECUTION_TIMEOUT`.
- The execution id inside a node: `TraceContext::tryGet()?->getExecutionId()` (`Shahzad\AgenticGraph\Tracing\TraceContext`). The trace context is bound for every run, sync and queued, with tracing on or off, so it is `null` only outside a run (a node called directly in a test).

### Model calls in a PrismNode

Every model call starts with `$this->llm()`. Each builder method returns a new `LlmRequest`; the node is never changed.

```php
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Nodes\PrismNode;

final class SummaryNode extends PrismNode
{
    public function execute(StateContract $state): StateContract
    {
        $summary = $this->llm()
            ->system('You write two-sentence summaries.')
            ->prompt('Summarize: {text}')
            ->vars(['text' => (string) $state->get('text')])
            ->text();

        return $state->set('summary', $summary);
    }
}
```

| Helper | Returns | Use |
|---|---|---|
| `llm()` | `LlmRequest` | Every model call: text, chat, structured, tools, MCP. End with `text()`, `structured()` or `run()`. |
| `prism()` | `PendingTextRequest` | Raw Prism request with the node's settings. Not traced, cached or streamed. |
| `embeddingsFromInput`, `generateImage`, `audioToText`, `textToAudio` | Prism responses | Media |

- Inputs: `prompt($stringOrPromptTemplate)` or `chat(ChatPromptTemplate)`, plus `vars()`. Templates interpolate; `system()`, `user()`, `assistant()` and `history()` are literal. Rules 2, 3 and 5 apply.
- `prompt()` with `history()` (0.2.1): the history messages come first, then the prompt as the latest user message; `system()` stays first and `explain()` shows the final order. History text is never interpolated. `user()` and `assistant()` append after `chat()` and throw with `prompt()`; use `chat()` for those. `attach($media)` adds media to the last user turn.
- Retrieved documents go through `context($items, as: 'context', format: ?PromptTemplate, separator: "\n\n")`, never through a hand-built string in `vars()`. `$items`: a list of `id`/`content`/`metadata`/`score` arrays, or any object with `toContextItems()` (a vector `SearchResult`; core never imports vector). `format:` renders each item from its metadata plus `id`, `content`, `score` (missing key throws). The joined text is a value for `{context}`, never interpolated; the same name in `vars()` throws. `run()->sources()` returns the items (`id`, `metadata`, `score`); the llm span gets `context.count` and `context.ids` (first 20); `explain()['context']` shows the text and count. Store `toContextItems()` (plain arrays) on state when retrieval and generation are separate nodes.
- `schema($schema)` then `structured(): array`; the root schema should be an `ObjectSchema`. A schema with tools throws. `->as(Dto::class)->data()` hydrates the reply into a class (reflection; `#[ListOf]` for lists; errors name the path). Constrain values in the schema first (enums, required fields; measured 3 of 20 calls retried without the enum, 0 of 20 with it); the retry (`agenticgraph.prism.structured.retries`, default `1`, error fed back; `->structuredRetries($n)` for one call) is a safety net. A reply that misses a key the schema requires (nested objects and array items too) is retried the same way, then throws `StructuredHydrationException` (core 0.4.0); a cached reply that misses one is a cache miss. Presence only: no types, enum values, extra keys, `anyOf` or `$ref`. List a key in `requiredFields` only when the reply must have it; a nullable required key must be present and may be null. `->structuredMode('json')` is OpenAI only and throws elsewhere. `run()->usage` sums every attempt and is null when one attempt's usage is unknown.
- `tools()`, `mcp($server)`, `toolChoice()`, `maxSteps()`: one step and Prism's tool choice by default. Raise `maxSteps` for a tool loop. `run()` returns an `LlmResponse` with the tool calls and results of every step and `steps` (each step's text, tool calls, results, usage, finish reason); `text` is the final step's.
- `terminalTools(['name'], holdStepText: false)`: when that tool returns without an error, the run ends with no further model call and `text` is the tool's text, word for word (also as `text_delta` in a streamed run). The steps keep the call and the result; `LlmResponse::$terminalTool` names the tool. A handler can return `TerminalResult::reply($text, $data)` (`Shahzad\AgenticGraph\Tools`) to add `$terminalData`; a third argument, a `StatePatch`, changes the thread (see Task: keep conversation state). Model text before the call in the same step stays in `steps[n]->text`; in a streamed run it has already been sent unless `holdStepText: true`, which holds each step's text until the step ends and drops it when the step calls a terminal tool. Supported providers: openai, anthropic, deepseek, gemini, groq, mistral, ollama, openrouter, xai, z; any other throws a `LogicException` before the request. An unknown tool name throws.
- Settings: config, then node properties (`$model`, `$maxTokens`, `$temperature`, `$providerOptions`, `$trackTokens`), then the call. Provider options have no config layer. `->temperature($value)` (0 to 2, else `InvalidArgumentException`) is over `$temperature` and `agenticgraph.prism.temperature` (default null: none sent), applies on every path and is in the cache key; it is not checked against the model: some reasoning models accept a temperature only with reasoning off, otherwise the provider rejects the call and it appears as a failed LLM call. `->timeout($seconds, $connectSeconds)` overrides `agenticgraph.api.timeout` / `connect_timeout` for one call (no node layer); each tool step and structured retry is its own HTTP request, and a streamed reply must finish within it. `reasoning()` (level or `budget:`) resolves node, then call, with no config layer; it throws when the provider cannot apply it (the DeepSeek provider, a budget on OpenAI or Ollama, Anthropic with a forced tool choice, an Anthropic level without `agenticgraph.prism.reasoning.budgets.*`, `off` on OpenAI without `agenticgraph.prism.reasoning.off.openai`, whose value is model-specific: `none`, `minimal`; for one node use raw `providerOptions(['reasoning' => ['effort' => ...]])`). `thoughtTokens` is null when the provider does not report it. `explain()` shows each setting with its source, the stream and cache decisions, the cache key and the `context()` text, without calling the model.
- Caching: off by default. Chat replies call `withoutCache()` (rule 4); `withCache($ttlMinutes)` turns it on for one request. Tool and MCP requests never cache.
- Streaming when the run streams: text and chat; `schema()` only with a Prism `Schema` and `prompt()`; tool runs (every step) and MCP. In a multi-step run `run()->text` (and the hooks' `finalText`) is the final step; `steps` (and the hooks' `text`) hold the narration. Decide in the app which to persist. A structured retry after a streamed attempt runs without streaming. `withoutStreaming()` keeps one request off the stream (no model events, full reply returned) while the run streams its other events: hold an answer until a check has run.
- `protected bool $trackTokens = false` stops `TokensUsed`. `protected array $providerOptions` takes the options your provider needs, for example `['use_tool_calling' => true]` where its structured output requires tool calling (check the Prism docs for your provider and model).
- Structured, tool loop and MCP examples: [references/prism-nodes.md](references/prism-nodes.md).

Docs: `/docs/nodes`, `/docs/api/nodes`

## Task: write prompts

- `{word}` is a placeholder. `{{` and `}}` are literal braces. `{user.name}` is not a path; flatten in PHP.
- A missing variable throws `TemplateException`.
- `PromptTemplate::create($template)->withDefaults([...])->withRequired([...])`, then `format($vars)`.
- `ChatPromptTemplate` keeps role messages. `formatAsString()` is for cache keys and logs, not the request.
- A long prompt goes in `resources/prompts/{dir}/{name}.md` and is loaded with `chat(Prompts::get('dir.name'))`. Front matter: `name` (the dotted path), `version`, optional `description`; never a model or settings (they stay on the node; it throws). Headings `## system`, `## user`, `## assistant`, `## messages: history`; `###` inside a message. The llm span records `prompt.name`, `prompt.version`, `prompt.hash`. Run `php artisan agenticgraph:prompts` in CI. Example: [references/prism-nodes.md](references/prism-nodes.md).

Docs: `/docs/prompts`, `/docs/guide-prompt-files`, `/docs/api/prompts`

## Task: manage state

```php
use Shahzad\AgenticGraph\State\State;

$state = new State(['topic' => 'Laravel']);
$state = $state->set('draft', $text);   // capture the return
$state->get('missing', 'default');
```

- `set()`, `forget()` and `merge()` return new instances. A discarded return is a lost write.
- `merge()` takes another `StateContract`, not an array. Lists replace, nested maps combine.
- `State` is `final`. Put structure in keys, not a subclass.
- Store plain data. Mutating objects in place breaks diffs and checkpoints.

Docs: `/docs/state`, `/docs/api/state`

## Task: keep conversation state

Core 0.6.0. A thread is the state of one conversation, kept between runs. It is opt in: a graph without `thread()` runs as before.

```php
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\Graph\GraphBuilder;
use Shahzad\AgenticGraph\State\State;
use Shahzad\AgenticGraph\Threads\ThreadSchema;

final class ChatThread extends ThreadSchema
{
    public static function defaults(): array   // every field, with its start value: the only top-level fields
    {
        return ['goal' => 'none', 'pending' => null, 'offers' => [], 'stall' => 0];
    }

    public static function rules(): array      // Laravel rules, with dot paths
    {
        return ['goal' => ['required', 'in:none,refund,ticket'], 'offers' => ['array', 'max:10'], 'stall' => ['integer', 'min:0', 'max:20']];
    }
}

$graph = GraphBuilder::create('chat')->thread(ChatThread::class)->addNode('agent', AgentNode::class)->setEntryPoint('agent')->addExitPoint('agent')->build();

AgenticGraph::run('chat', new State(['message' => $text]), thread: (string) $conversation->id);
```

- `thread:` is the last parameter of `run()`, `dispatch()`, `stream()` and `broadcast()`. Also `ExecutionOptions::withThread($id)` and `agenticgraph:execute chat --thread=ID`. The id is a non-empty string of 255 characters or less. A graph with a schema and no id, or an id and no schema, throws `LogicException` before a row is written. The core never takes an id from HTTP: check that the visitor owns the thread before you pass it.
- A node reads and writes the slice with the normal State API: `$state->get('thread.goal')`, `$state->set('thread.goal', 'refund')`. The keys `thread` and `_thread` are reserved in a threaded graph; an input state that has them throws. A node must leave `_thread` as it got it.
- The run loads the thread when it starts and saves it with the run end, in one transaction. A run that fails, expires or is skipped saves nothing. A run that did not change the thread writes nothing. An interrupted run saves nothing while it waits; after the resume it saves against the version it first read.
- Checks: rules, unknown top-level fields and size (`threads.max_bytes`, env `AGENTICGRAPH_THREAD_MAX_BYTES`, default 65536), after each node attempt that changed `thread` and again at the commit. A bad thread throws `ThreadSchemaException`; it is never retried.
- Optimistic lock: a save needs the version the run read. When another run saved first, this run fails with `ThreadConflictException` and the other value stays. The core does not retry or merge. Serialize runs per thread id in the app (a queue rule keyed by the id, for example `WithoutOverlapping`): a streamed reply may be sent before the commit conflicts. With that rule a conflict is a bug signal.
- Parallel branches: the join merges `thread` field by field, and the last branch wins a field that two branches changed (a warning names it). Let one branch write a given field.
- A thread holds dialogue state (a goal, a pending question, counters), not the transcript. Messages stay in your tables, and so do business records that other code writes outside a run. Keep a thread small.
- Outside a run, `AgenticGraph::threads()->get($id)` returns a `ThreadSnapshot` or null, and `->forget($id)` deletes. In tests, `->put($id, ChatThread::class, $state)` writes a thread before the run: the schema checks the state and the version moves as a run's save moves it. Copies of the thread stay in `final_state` and checkpoints until the execution prune removes them.
- Change a shape with `version()` and `upgrade($data, $from)` (rename, split, type change). `seed($threadId)` fills a new thread from state that the app keeps elsewhere. A field that you only add or remove needs neither.
- Retention: `AGENTICGRAPH_THREAD_RETENTION_DAYS`, then schedule `agenticgraph:threads:prune` (`--days=`, `--limit=`). Off by default.
- `ThreadSaved` fires after a run that changed the thread: ids, versions, bytes and field names, never values.
- Upgrade: publish and run the migration (table `agenticgraph_threads`, same connection as `agenticgraph_executions`), and restart queue workers.
- Tracing: the root span has `thread.id`, `thread.version`, `thread.outcome` and, after a save, `thread.saved_version`, `thread.bytes`, `thread.changed`. The state capture settings treat the key `thread` like any other. With `AGENTICGRAPH_STREAM_EXPOSE_FINAL_STATE` on and no `AGENTICGRAPH_STREAM_FINAL_STATE_KEYS`, the browser gets `thread` and `_thread`: set the keys.

### Change the thread from a tool

A tool cannot read state, so it returns text for the model and a `StatePatch`:

```php
use Shahzad\AgenticGraph\Tools\StatePatch;
use Shahzad\AgenticGraph\Tools\TerminalResult;
use Shahzad\AgenticGraph\Tools\ToolReply;

ToolReply::text('The offer is recorded.', StatePatch::make()->set('pending', ['kind' => 'team_offer'])->push('offers', 'team')->inc('stall'));
TerminalResult::reply('I passed your chat to the team.', ['ticket' => $ref], StatePatch::make()->forget('pending')->set('goal', 'ticket'));
```

- Operations: `set`, `forget`, `push`, `inc`. Paths are relative to `thread` (`pending.kind`). A path that is empty or starts with `thread` or `_thread` is refused. `forget` of a top-level field resets it to its default. `push` needs a list or no value; `push('offers', $x, keepLast: 10)` keeps the newest 10, so a list with `max:10` does not refuse the 11th push. `inc` needs an integer or no value.
- The core checks the patch when the tool returns. It reaches the run state only when the node attempt ends well, so a failed or retried attempt leaves no patch and an `inc` is never counted twice. A tool that fails adds no patch. Make side effects of a tool idempotent: a retry runs them again.
- A bad patch (path, rule or size) fails the tool call as a whole. The model sees only `ERROR: state update refused`. You get `ThreadPatchRejected` (`reason`: `bad_path`, `schema`, `too_large`, `concurrent_tool`) and a log warning. A refused terminal tool does not end the run.
- Several calls in one step apply in call order. Two `set` on one path: the last wins and a warning is logged. A `concurrent()` tool cannot patch (a child process cannot hand it back).
- A node that runs the model again in one attempt (it refuses the first result) calls `$this->forgetToolPatches()` before the second run. The patches collected so far in the attempt are dropped; patches after the call still apply.
- `LlmResponse::$patches` lists the accepted patches of the request, also in a run with no thread, where they are not applied.
- The model never sees the patch. A tool that returns a string works as before.

### Check a call before it runs

```php
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;

$run = $this->llm()
    ->prompt('{message}')
    ->vars(['message' => $state->get('message')])
    ->tools([$search, $offerTeam, $handover])
    ->terminalTools(['request_handover'])
    ->guardTools($state, function (ToolCall $call, StateContract $state): ?string {
        $needsOffer = $call->name === 'request_handover' && $state->get('thread.pending.kind') !== 'team_offer';

        return $needsOffer ? 'A handover needs a team offer that the visitor accepted.' : null;
    })
    ->maxSteps(5)
    ->run();
```

- `null` allows the call. A text refuses it: the handler does not run, no patch is added, the model sees `ERROR: ` and the text, and the tool result has that `error`. A refused terminal tool does not end the run.
- The closure gets the `$state` you passed. In a thread run the patches of the earlier calls of the same request are on its `thread`, so a guard can rely on what a tool changed a moment ago. Your own earlier writes to `thread` stay.
- A guard that throws, or returns anything but null or a text, fails closed: the call is refused with `ERROR: tool not allowed` and the error is logged.
- `guardTools()` needs `tools()` or `mcp()`, and `run()` throws `LogicException` when a tool is `concurrent()`. A second call replaces the first. The tool span has `tool.guard` (`allowed` or `refused`) and, for an accepted patch, `tool.patch` (the number of operations). `ToolCallCaptured` has `errorType` `guard`.
- To leave a tool out for the whole request, build the list in PHP before `tools()`. A guard is for what can change inside the request.

Examples: [references/threads.md](references/threads.md)

Docs: `/docs/threads`, `/docs/nodes`

## Task: route between nodes

- `addEdge($from, $to)`: a fixed next hop. Only the first outgoing edge of a node is used, so two `addEdge` calls are not a fork.
- `addConditionalEdge($from, $router)`: a `RouterInterface` instance or class name. A closure is not accepted.
- One decision per node. Put a second decision on a later node.
- Every route key must be a node id. `build()` follows `getAvailableRoutes()` to decide which nodes are reachable.

```php
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Routers\AbstractRouter;

final class QualityRouter extends AbstractRouter
{
    protected array $routes = [
        'publish' => 'Good enough',
        'draft' => 'Needs another pass',
    ];

    protected ?string $defaultRoute = 'draft';

    public function route(StateContract $state): string|array
    {
        return $state->get('score', 0) >= 80 ? 'publish' : 'draft';
    }
}
```

- `$routes` is `node id => description`, not a list of names.
- `$defaultRoute` is taken when `route()` returns an empty route or a node the graph does not have (a warning and `RouteFellBack`). Without one, or for a fan-out naming an unknown node, the run throws `RoutingException`.
- `PrismRouter` asks the model to pick one route from the descriptions. It never fans out. To add rules, override `buildPrompt()`, not `route()`. A versioned routing prompt: pass `prompt: Prompts::get('dir.name')` to the constructor and override `routingVars()` (defaults `routes`, `state`).
- More router shapes (PrismRouter subclass, loop-aware, fan-out): [references/routers.md](references/routers.md).

Docs: `/docs/edges`, `/docs/routing`

### Cyclic graphs

- A loop is an edge or route that points back.
- The exit must be a separate node the router can name. Do not mark the looping node as the exit: after it runs, the graph ends.
- Count iterations in state, or implement `LoopAwareRouterInterface` and read `$context->getNodeVisitCount('draft')` in `routeWithContext()`.
- Without a cap the loop runs until the iteration limit throws, and the run fails.
- `cycle_detection=error` rejects cycles at `build()`. Leave it `silent` for graphs meant to loop.

Docs: `/docs/cyclic`

### Parallel execution

- A router returns an array of node ids to fan out. Then `addJoin(['write', 'seo'], 'merge')` waits for all of them.
- Without `addJoin`, nothing waits for every branch.
- Each branch starts from the same snapshot. Write unique keys per branch. Colliding scalar keys are last-write-wins, with a warning.
- Sync (`run()`, `stream(inline: true)`) runs branches one after another in this process, in the order the router returned them. Async (`dispatch()`) sends one job per branch on the graph queue: they run at the same time only with one worker per branch. A streamed async run (`stream()`, `broadcast()`) runs the branches one after another in one worker.
- Branch results of an async fan-out are stored in the `agenticgraph_batch_results` table until the batch ends. A missing result fails the execution (`GraphExecutionFailed`).

Docs: `/docs/parallel`

## Task: run a graph

```php
use Shahzad\AgenticGraph\Execution\ExecutionMode;
use Shahzad\AgenticGraph\Execution\ExecutionOptions;
use Shahzad\AgenticGraph\Facades\AgenticGraph;
use Shahzad\AgenticGraph\State\State;

$handle = AgenticGraph::run('content', new State(['topic' => 'Laravel']));   // sync
$final = $handle->getFinalState();

$handle = AgenticGraph::dispatch('content', new State(['topic' => 'Laravel'])); // async ticket
$handle = AgenticGraph::execute('content', new State, new ExecutionOptions(mode: ExecutionMode::ASYNC, interrupts: false));
```

- `interrupts` defaults to `true`. A graph with a gate pauses unless you pass `interrupts: false`.
- An async handle is a ticket. `getFinalState()` throws `NotYetCompleteException` until it finishes. Use `wait()`, or `AgenticGraph::getExecution($id)` later.
- Handle: `id()`, `status()` (`ExecutionStatus`), `isCompleted()`, `isInterrupted()`, `isFailed()`, `error()`, `latestState()`, `refresh()`.
- There is no timeout on `ExecutionOptions`. Limits live in config.
- Streaming presets and `StreamingMode`: use the `agenticgraph-streaming` skill.

Docs: `/docs/execution`, `/docs/api/execution`

## Task: control queued runs

Core 0.4.0. `GraphExecutionSkipped`: core 0.4.1.

- A graph job leaves no scope binding (current graph, loop counts, trace, stream) behind on the worker, however it ends (core 0.4.3). Up to 0.4.2 a failure listener that threw could give a later run on that worker another graph or old loop counts.
- A deleted run stays deleted: a queued job whose run row is gone runs nothing and writes nothing. A graph job built by hand needs the row first: `app(ExecutionRepository::class)->queued($executionId, $graphName)` (`Shahzad\AgenticGraph\Execution\ExecutionRepository`). `execute()` and `dispatch()` write it.
- A queued run deleted while a worker runs it stops: a node that is already running finishes its own work; nothing runs after it.
- The first job of an async run is dispatched `afterCommit()`: inside a transaction it reaches the queue after the commit, never after a rollback.
- Skip a queued run that must not run any more. Register once, in a service provider:

```php
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Facades\AgenticGraph;

AgenticGraph::skipQueuedRunsUsing(function (StateContract $state, string $graphName, string $executionId): ?string {
    return \App\Models\Brand::whereKey($state->get('brand_id'))->exists() ? null : 'brand deleted';
});
```

- Null runs the job; a string skips it; any other value throws. All four graph jobs ask it, before they run. Sync runs and `agenticgraph:executions:expire` do not. It runs on the worker with no request or tenant bound. A resume gets the state of the interrupt checkpoint.
- A skipped run is `failed` with error `Skipped: {reason}`, cannot be reopened by a worker, and fires no `GraphExecutionFailed`. It fires `GraphExecutionSkipped` (`executionId`, `graphName`, `reason`, the string your callback returned) once per run, after the row update: listen to it to react to a skip, for example to close your own record. It is server side only: not broadcast. `isFailed()` and `getStats()` count it as a failure. A streamed run ends with `reason` `skipped`; your reason text is not sent to the browser. A skipped resume resolves the interrupt as skipped without calling the interrupt handler. Since core 0.4.3, a skip whose stream write fails still fires `GraphExecutionSkipped` once, and the job is recorded as failed with that error.

- Since core 0.5.0 a queued job whose run is stored as `completed` or `failed` and that ends with an error is recorded as a failed job, also when it has tries left (`$this->fail()`): a retry would find the run ended and succeed. One exception: a `ContinueExecutionJob` that your app dispatches with a resume payload, whose run failed and was not ended by an expiry or a skip, is retried, and the retry reopens the run. A job whose error leaves the run open is retried as before.
- Since core 0.5.0 a `GraphExecutionStarted` listener that throws ends the run as `failed` in every mode, `GraphExecutionFailed` fires once, and the caller gets the listener error. A queued job does not run the graph again.

Docs: `/docs/execution`, `/docs/parallel`

## Task: keep or delete run data

- `php artisan agenticgraph:executions:prune` (core 0.4.0) is the only way to delete runs. It deletes `completed` and `failed` runs older than `AGENTICGRAPH_EXECUTION_RETENTION_DAYS` (`execution.retention_days`) with their stream events, interrupts, batch results and checkpoints. Off by default; `--days=` wins over config. A published config must have the `retention_days` key.
- `--limit` (500) is the most runs one pass deletes. A run that cannot be deleted stays, is logged, does not count, and the command exits with a failure. Redis stream events are left to their TTL.
- Schedule it:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('agenticgraph:executions:prune')->daily();
```

Docs: `/docs/execution`

## Task: pause for a human

- A gate is a `PrismNode` that overrides `shouldInterrupt()`. It is checked before `execute()`, so the gate pauses on data earlier nodes wrote. `AbstractNode` gates are never asked.
- The run stops with status `INTERRUPTED`, which is not a failure. Override `getInterruptReason()` and `getInterruptPayload()` for the reviewer, and `onResume($state, $humanInput)` to apply the answer. `handleApproval()` writes `approved` and `approval_comments`.
- Same request: `$handle->resume($input)`. Later request: `AgenticGraph::resume($executionId, $input)`, which returns a `ResumeResult` (`->handle`, `->interrupt`). It needs interrupt persistence (on by default) and throws without it.
- `AgenticGraph::interruptDetails($executionId)` returns the pending interrupt and latest state for your UI.
- Gate and controller example: [references/interrupts.md](references/interrupts.md).

An interrupt handler (`InterruptHandlerInterface`, `config('agenticgraph.interrupts.handler')`) hears about the end of a resume. Since core 0.5.0 sync and queued resumes call it by the same rule:

- `resolved($interrupt, $resolution)` after a resume that succeeded, once, also when the run pauses again and when a completion listener throws. `$resolution` has the key `input`.
- `failed($interrupt, $context)` after a resume that failed, with the keys `error_type` and `message`. The interrupt is `resolved` as `failed` when the run ended, and `pending` with `last_error` when the resume failed before the run started. No call for a completed run, an expired interrupt, a skip or `ExecutionEndedException`.
- **Sync:** it runs in the caller's process, often an HTTP request. `auth()` and `request()` have values, queue middleware did not run, slow work delays the response, and your database transaction can roll its writes back. An error from `resolved()` or `failed()` goes to `report()`: the caller gets the handle, or the run's own error. If your controller also handles the resume error, you can notify twice.
- **Queued:** an error from `failed()` goes to `report()` and the job keeps the run's error. An error from `resolved()` fails the job when the resume completed the run. When the run paused again, it goes to `report()`.
- A direct `GraphExecutor::resumeWithInput()` calls no handler and resolves no interrupt. The repair pass does not call `resolved()` either.

Docs: `/docs/interrupts`

## Task: use checkpoints

- The coordinator writes a snapshot after each node (`checkpoint.frequency`) and before a gate. Nodes never call it.
- `checkpoint.enabled` (snapshots) and `interrupts.persistence_enabled` (resume in a later request) are separate settings.
- `$handle->checkpoint()` returns the latest `Checkpoint`. `StateManager::rollback($executionId, $checkpointId)` returns that snapshot's `State`; the graph does not walk backwards.
- A worker restart retries the job. It does not load the latest checkpoint by itself.

Docs: `/docs/checkpoints`

## Task: call MCP tools

```php
use Prism\Prism\Enums\ToolChoice;

$response = $this->llm()
    ->system($systemPrompt)
    ->prompt('{question}')
    ->vars(['question' => $question])
    ->mcp('context7')
    ->toolChoice(ToolChoice::Any)
    ->maxSteps(5)
    ->run();

return $state->set('answer', $response->text)->set('tool_calls', $response->toArray()['tool_calls']);
```

- The server name is a key in `config/relay.php` (`vendor:publish --tag=relay-config`).
- `mcp()` uses one step and Prism's tool choice, like `tools()`. Without `maxSteps` the model cannot call a tool and then answer; pass `ToolChoice::Any` to force a tool call.
- MCP requests never stream and never cache. `TokensUsed` carries `call_type` `mcp`.
- On servers, set `RELAY_NPX_PATH` and `PATH` in the env.

Docs: `/docs/mcp`, `/docs/api/mcp`

## Task: add middleware

- Configured only in `config('agenticgraph.middleware.global')`, never on `GraphBuilder`. The first entry is outermost.
- No interface. A class with `handle(StateContract $state, NodeInterface $node, Closure $next): StateContract`. Not Laravel HTTP middleware.
- The defaults are logging, timing and validation. `ValidationMiddleware` calls `$state->validate()` before and after each node.
- `CachingMiddleware` and `CircuitBreakerMiddleware` are opt-in and apply to every node name. Nodes without `isCacheable()` get cached, including LLM nodes. The circuit breaker is per node name, process-wide.
- Retries loop inside `$next`. Your `handle()` runs once per node, not once per attempt.

Docs: `/docs/guide-middleware`

## Task: listen to lifecycle events

Ordinary Laravel events in `Shahzad\AgenticGraph\Events`. Not stream events, not spans.

- The ones to listen for: `GraphExecutionFailed` (`exception`), `TokensUsed` (`model`, `inputTokens()`, `completionTokens`, `callType`), `InterruptPending` (`interruptId`, `checkpointId`, `payload`).
- Also: `GraphExecutionSkipped` (`executionId`, `graphName`, `reason`), `GraphExecutionStarted`, `GraphExecutionCompleted`, `NodeExecutionStarted`, `NodeExecutionCompleted`, `NodeExecutionFailed` (each attempt), `NodeInterrupted`, `NodeResumed`, `CheckpointCreated`, `RouteDecided`, `ToolCallCaptured`, `CycleCompleted`, `LlmCallFailed` (`node`, `model`, `exception`).
- `TokensUsed::$totalTokens` is `promptTokens + completionTokens` and leaves out cached input. Full usage is `inputTokens() + completionTokens` (`inputTokens()` adds `cacheReadTokens` and `cacheWriteTokens` to `promptTokens`). With a repeated long prompt most input is cached, so `totalTokens` can be a small part of it.
- Listeners run in the process that dispatched the event. To queue one, put `ShouldQueue` on the listener; on the event class it does nothing.
- A queued listener of `GraphExecutionFailed`, `NodeExecutionFailed` or `LlmCallFailed` (also on the `sync` queue driver) gets a snapshot of the exception, since core 0.5.0: `instanceof` does not match your class, or `StaleExecutionException`, `InterruptExpiredException` or `RecoveredRunEndException`. Compare `$event->exception->originalClass` (a string; on a replayed run failure it names your class too, and `$event->exception->class` is `RecoveredRunEndException`). It keeps `getMessage()`, `getCode()`, `getFile()` and `getLine()`; it has no trace, no previous exception and no other property of the original. To act on those, use a sync listener. Up to 0.4.3, with `zend.exception_ignore_args=Off`, such a queued listener could silently never run, and for `NodeExecutionFailed` and `LlmCallFailed` the queuing error replaced the node's or provider's error.
- A state that a queued listener receives must not hold closures, or anything else PHP cannot serialize (a PDO connection): the snapshot replaces only the exception, so the listener job is not queued.
- A run's end is stored before `GraphExecutionFailed`, `GraphExecutionSkipped`, `GraphExecutionCompleted` or `InterruptExpired` fires, so a listener cannot undo it. Each fires at most once: a listener that throws gets no retry, and Laravel stops at the first listener that throws, so later listeners of that event do not run. Do not use these events as the only way to do work that must not be lost.
- Since core 0.5.0 (after its migration) `agenticgraph:executions:expire` fires an event that the process that ended the run never fired, for sync runs too. The listener then runs in the scheduler. The state is a plain `State` from the row (for a failure often the initial state), `statistics` is `[]` and `durationMs` is 0.0. A replayed run failure carries `Shahzad\AgenticGraph\Exceptions\RecoveredRunEndException` in place of your exception: `instanceof` your class does not match, so compare `$originalClass` (a string) and read `$originalMessage` (a queued listener has `originalClass` on the snapshot, and the message in `getMessage()`). A replayed expiry carries `StaleExecutionException` or `InterruptExpiredException`, with `reason` (a queued listener gets the snapshot of these too). If the event claim is lost or its query fails, the live event is delayed or not fired by that process.
- What a throwing listener does (core 0.4.3). After a completion or a skip, the caller gets the listener error; a job is recorded as failed, also when it has tries left. On a failed run, a coordinator passes the listener error to `report()` and the caller gets the run's own error. In a job's `failed()`, a parallel batch failure and the two expire commands it is passed to `report()` and the work goes on. Up to 0.4.2 a completion listener that threw in a queued job was lost: the job succeeded.
- Each listener error of these four events is also logged as `AgenticGraph: run-ending event listener failed` (`execution_id`, `graph_name`, `event`, `error_type`, `message`), on the default logger, also with `agenticgraph.logging.enabled` off. Laravel's `report()` skips some exceptions, such as `ModelNotFoundException`, so this line can be the only record.
- On a resume, the interrupt is resolved before these listeners run: with the input when the run completed, as `failed` when the resumed run failed. Sync and queued resumes both call the interrupt handler (core 0.5.0; see "Task: pause for a human"). A queued resume of a run that has ended never goes back to `pending`.
- Write a listener that is safe on a worker or in the scheduler: find your record by `executionId`, expect no request, user or tenant to be bound, and return, do not throw, when the record is missing.
- `InterruptPending` needs interrupt persistence. `AGENTICGRAPH_INTERRUPT_BROADCAST` only toggles whether it is dispatched. It is not Echo.
- Do not add `broadcastOn()` to package events. Broadcast from your listener.

Docs: `/docs/guide-events`

## Task: use the CLI

| Command | Notes |
|---|---|
| `agenticgraph:list` | Builds config graphs (`getOrBuild`) and lists them |
| `agenticgraph:execute {name} --state='{...}'` | Sync. Prints the final state as JSON. Uses `get`, so a never-built config graph is "not found". Bad JSON becomes `[]`. |
| `agenticgraph:visualize {name} --output=` | Mermaid only. `--format` is ignored. |
| `agenticgraph:executions --graph= --status= --limit=` | Recent runs |
| `agenticgraph:executions:expire --limit=` | Fails async runs no worker is running, then repairs run ends (0.5.0; its own `--limit`). Schedule every minute. |
| `agenticgraph:executions:prune --days= --limit=` | Deletes old completed and failed runs with all their data. Off until retention is set. |
| `agenticgraph:checkpoint:list`, `:delete {id}`, `:cleanup --days=30` | Snapshots |
| `agenticgraph:checkpoint:resume {id}` | Replays from a snapshot. Not human-in-the-loop resume. |
| `agenticgraph:pricing:sync` | Rewrites package model pricing. Not a daily command. |

Docs: `/docs/guide-cli`

## Task: test a graph or a node

- Test node logic by calling `execute()` on the node with a `State`. No graph needed.
- Fake the model: `$llm = Llm::fake(['reply', ['route' => 'billing'], new RuntimeException('timeout')])`. One entry per provider request, in order: text, structured data, a failure, or a Prism response fake (tool runs). Assert with `assertPrompted(fn)`, `assertNotInterpolated($var)`, `assertSettings([...])`, `assertSentCount($n)`, `assertNothingSent()`.
- Test a graph with `AgenticGraph::run()`. Assert `status()` and `getFinalState()`. `GraphExecutor::execute()` returns `State`, not a handle.
- Interrupts: sync run, assert `isInterrupted()` and `interruptedAtNode()`, then `$handle->resume([...])`.
- Async: `Bus::fake()`, `AgenticGraph::dispatch()`, assert the job. `Event::fake()` swallows every listener.
- Examples: [references/testing.md](references/testing.md). Trace tests: use the `agenticgraph-tracing` skill.

Docs: `/docs/guide-testing`

## Troubleshooting

| Symptom | Cause |
|---|---|
| `no such table: agenticgraph_executions` | Migrations not run |
| `Graph '...' not found in registry or config` | Not in `config('agenticgraph.graphs')`, or the class has no static `build()` |
| Run stops with `Max iterations reached` | A loop has no reachable exit or no cap |
| One parallel branch's output missing | Same key written by two branches |
| Async run never finishes | No worker on the graph queue and connection |
| `executions:expire` warns that run ends are not repaired | The 0.5.0 migration is not run, or the scheduler was not restarted after it |
| A run end listener ran later, from the scheduler | The repair pass: the process that ended the run stopped before it fired the event |
| Hand-built graph job does nothing | No run row. Call `ExecutionRepository`'s `queued()` first |
| `the required key [...] is missing` | The reply or the `Llm::fake()` reply lacks a key the schema requires |
| Resume finds nothing after deploy | Different `AGENTICGRAPH_STORAGE`, or persistence off |
| `ThreadConflictException` | Two runs of one thread overlapped. Serialize runs per thread id in the app |
| `ThreadSchemaException` | A node or a tool wrote a field that breaks `rules()`, an unknown top-level field, or too many bytes |
| The model says `ERROR: state update refused` | The core refused a tool patch. The reason is in `ThreadPatchRejected` and the log |
| The model says `ERROR: tool not allowed` | A `guardTools()` closure threw. See the log |

Docs: `/docs/guide-troubleshooting`
