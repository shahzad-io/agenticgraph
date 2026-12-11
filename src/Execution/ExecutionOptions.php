<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Execution;

final class ExecutionOptions
{
    /**
     * @param  list<string>|null  $nodeFilter
     * @param  list<string>|null  $eventTypeFilter
     */
    public function __construct(
        public readonly ExecutionMode $mode = ExecutionMode::SYNC,
        public readonly StreamingMode $streaming = StreamingMode::NONE,
        public readonly bool $interrupts = true,
        public readonly ?int $estimatedDurationSeconds = null,
        public readonly ?array $nodeFilter = null,
        public readonly ?array $eventTypeFilter = null,
        public readonly ?string $thread = null,
    ) {}

    /** The id of the conversation thread the run loads at its start and saves at its end. Null: no thread. */
    public function withThread(?string $thread): self
    {
        return new self(
            mode: $this->mode,
            streaming: $this->streaming,
            interrupts: $this->interrupts,
            estimatedDurationSeconds: $this->estimatedDurationSeconds,
            nodeFilter: $this->nodeFilter,
            eventTypeFilter: $this->eventTypeFilter,
            thread: $thread,
        );
    }

    public function withStreaming(StreamingMode $streaming): self
    {
        return new self(
            mode: $this->mode,
            streaming: $streaming,
            interrupts: $this->interrupts,
            estimatedDurationSeconds: $this->estimatedDurationSeconds,
            nodeFilter: $this->nodeFilter,
            eventTypeFilter: $this->eventTypeFilter,
            thread: $this->thread,
        );
    }

    /**
     * @param  list<string>|null  $nodeFilter
     */
    public function withNodeFilter(?array $nodeFilter): self
    {
        return new self(
            mode: $this->mode,
            streaming: $this->streaming,
            interrupts: $this->interrupts,
            estimatedDurationSeconds: $this->estimatedDurationSeconds,
            nodeFilter: self::normalizeStringListFromMixed($nodeFilter),
            eventTypeFilter: $this->eventTypeFilter,
            thread: $this->thread,
        );
    }

    /**
     * @param  list<string>|null  $eventTypeFilter
     */
    public function withEventTypeFilter(?array $eventTypeFilter): self
    {
        return new self(
            mode: $this->mode,
            streaming: $this->streaming,
            interrupts: $this->interrupts,
            estimatedDurationSeconds: $this->estimatedDurationSeconds,
            nodeFilter: $this->nodeFilter,
            eventTypeFilter: self::normalizeStringListFromMixed($eventTypeFilter),
            thread: $this->thread,
        );
    }

    /**
     * @return array{
     *     mode: string,
     *     streaming: string,
     *     interrupts: bool,
     *     estimated_duration_seconds: int|null,
     *     node_filter: list<string>|null,
     *     event_type_filter: list<string>|null,
     *     thread?: string
     * }
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode->value,
            'streaming' => $this->streaming->value,
            'interrupts' => $this->interrupts,
            'estimated_duration_seconds' => $this->estimatedDurationSeconds,
            'node_filter' => $this->nodeFilter,
            'event_type_filter' => $this->eventTypeFilter,
        ] + ($this->thread === null ? [] : ['thread' => $this->thread]); // absent without a thread: the stored row is the one 0.5 wrote
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $estimated = $data['estimated_duration_seconds'] ?? null;

        return new self(
            mode: ExecutionMode::from((string) $data['mode']),
            streaming: StreamingMode::from((string) $data['streaming']),
            interrupts: (bool) ($data['interrupts'] ?? true),
            estimatedDurationSeconds: $estimated === null ? null : (int) $estimated,
            nodeFilter: self::parseStringList($data['node_filter'] ?? null),
            eventTypeFilter: self::parseStringList($data['event_type_filter'] ?? null),
            thread: isset($data['thread']) && is_string($data['thread']) ? $data['thread'] : null,
        );
    }

    public static function fromStored(?string $json): self
    {
        if ($json === null || trim($json) === '') {
            return new self;
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new self;
        }

        if (! is_array($data) || ! isset($data['mode'], $data['streaming'])) {
            return new self;
        }

        return self::fromArray($data);
    }

    /**
     * @param  array<int, mixed>|null  $value
     * @return list<string>|null
     */
    private static function normalizeStringListFromMixed(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $filtered = array_values(array_filter(
            $value,
            static fn (mixed $item): bool => is_string($item) && $item !== ''
        ));

        return $filtered === [] ? null : $filtered;
    }

    /**
     * @return list<string>|null
     */
    private static function parseStringList(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            return null;
        }

        return self::normalizeStringListFromMixed($value);
    }
}
