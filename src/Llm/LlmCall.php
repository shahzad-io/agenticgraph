<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Llm;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Shahzad\AgenticGraph\Contracts\StateContract;
use Shahzad\AgenticGraph\Prompts\MessageSerializer;

/**
 * One resolved request for {@see LlmExecutor}: templates are already formatted. Either $prompt is set (sent with
 * withPrompt, $system as the system prompt) or $messages is (system already prepended, media already attached).
 *
 * @internal Built by {@see LlmRequest} and PrismRouter.
 */
final readonly class LlmCall
{
    /**
     * @param  array<int, Media|Text>  $media  attachments for $prompt
     * @param  array<int, Message>  $messages
     * @param  array<int, mixed>  $tools
     * @param  list<array{server: string, options: array<string, mixed>}>  $mcp
     * @param  array<string, mixed>  $providerOptions  merged over the node's, call wins per key
     * @param  bool|null  $stream  false never streams (PrismRouter, withoutStreaming()); null follows the streaming matrix
     * @param  string|null  $reasoning  off, low, medium or high; this call's, wins over the node's
     * @param  string|null  $structuredMode  auto, json or structured (OpenAI only); this call's
     * @param  class-string|null  $dto  hydrate the structured reply into this class
     * @param  int|null  $structuredRetries  overrides config agenticgraph.prism.structured.retries (PrismRouter pins 0)
     * @param  float|null  $temperature  0 to 2; this call's, wins over the node's and config agenticgraph.prism.temperature
     * @param  list<string>  $terminalTools  tools that end the run when they return
     * @param  bool  $holdStepText  hold a step's text until the step ends; drop it when the step calls a terminal tool
     * @param  int|null  $timeout  seconds per provider request; overrides config agenticgraph.api.timeout
     * @param  int|null  $connectTimeout  overrides config agenticgraph.api.connect_timeout
     * @param  bool  $structuredTraceAsJson  TokensUsed response is the JSON of the structured data (PrismRouter parity)
     * @param  array{as: string, text: string, items: list<array{id: string|int, content: string, metadata: array<string, mixed>, score: float|null}>}|null  $context  set by context(): the variable, its text and the items
     * @param  array{name: string, version: string, hash: string}|null  $promptFile  set when chat() got a prompt file
     * @param  bool  $requireKeys  reject a structured reply, live or cached, that misses a key the schema requires (PrismRouter turns it off and checks route itself)
     * @param  (Closure(ToolCall, StateContract): ?string)|null  $guard  runs before each tool handler: null allows the call, a text refuses it
     * @param  StateContract|null  $guardState  the state the guard is given; with a thread run, plus the patches of the earlier calls of the request
     */
    public function __construct(
        public ?string $prompt = null,
        public array $media = [],
        public array $messages = [],
        public ?string $system = null,
        public mixed $schema = null,
        public array $tools = [],
        public array $mcp = [],
        public bool $toolRequest = false,
        public string|ToolChoice|null $toolChoice = null,
        public ?int $maxSteps = null,
        public ?string $model = null,
        public ?int $maxTokens = null,
        public ?float $temperature = null,
        public array $providerOptions = [],
        public ?bool $cache = null,
        public ?int $cacheTtl = null,
        public ?bool $stream = null,
        public bool $structuredTraceAsJson = false,
        public ?string $reasoning = null,
        public ?int $reasoningBudget = null,
        public ?string $structuredMode = null,
        public ?string $dto = null,
        public ?int $structuredRetries = null,
        public ?array $context = null,
        public ?array $promptFile = null,
        public ?int $timeout = null,
        public ?int $connectTimeout = null,
        public array $terminalTools = [],
        public bool $holdStepText = false,
        public bool $requireKeys = true,
        public ?Closure $guard = null,
        public ?StateContract $guardState = null,
    ) {}

    /**
     * @param  array<int, Message>  $messages
     */
    public function withMessages(array $messages): self
    {
        return new self(...[...get_object_vars($this), 'messages' => $messages]);
    }

    /**
     * The items context() used, without their content.
     *
     * @return list<array{id: string|int, metadata: array<string, mixed>, score: float|null}>
     */
    public function sources(): array
    {
        return array_map(fn (array $item): array => ['id' => $item['id'], 'metadata' => $item['metadata'], 'score' => $item['score']], $this->context['items'] ?? []);
    }

    /**
     * The canonical message list: what the cache key covers and the media check reads.
     *
     * @return array<int, Message>
     */
    public function keyMessages(): array
    {
        return $this->prompt !== null ? [new UserMessage($this->prompt, $this->media)] : $this->messages;
    }

    public function promptForTrace(): ?string
    {
        return $this->prompt ?? MessageSerializer::toText($this->messages);
    }

    /**
     * @return list<string>
     */
    public function toolNames(): array
    {
        return array_values(array_map(
            fn (mixed $tool): string => $tool instanceof Tool ? $tool->name() : get_debug_type($tool),
            $this->tools,
        ));
    }
}
