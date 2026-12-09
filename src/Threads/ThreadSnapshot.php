<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Threads;

use DateTimeImmutable;

/**
 * A thread as it is stored now: what ThreadStore::get() returns.
 */
final readonly class ThreadSnapshot
{
    /**
     * @param  array<string, mixed>  $state
     * @param  class-string<ThreadSchema>|string  $schema  the schema class that saved it
     */
    public function __construct(
        public string $id,
        public int $version,
        public array $state,
        public string $schema,
        public int $schemaVersion,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
