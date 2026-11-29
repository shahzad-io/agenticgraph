<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Execution;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamEvent;
use Shahzad\AgenticGraph\Streaming\Contracts\StreamStoreInterface;
use Shahzad\AgenticGraph\Streaming\StreamEventEnvelope;
use Shahzad\AgenticGraph\Streaming\StreamTerminalStatus;
use Shahzad\AgenticGraph\Tracing\InstrumentationGate;

/**
 * Owns the end marker columns of agenticgraph_executions. The UPDATE that ends a run also writes its marker:
 *  - end_pending_at: work is pending; another process can take it from this time (the end of the lease);
 *  - end_claim: a random token of the current owner;
 *  - end_pending: what a later pass needs, with the steps that remain (`frames`, `event`).
 * All three are null when nothing is left.
 *
 * Each change of owner or of the remaining steps is one UPDATE, conditional on the token, that changes a value: MySQL
 * counts only changed rows, so 0 rows always means "not mine".
 *
 * This process remembers the leases it holds, by execution id.
 *
 * @internal
 */
final class RunEndMarker
{
    private const COLUMNS = ['end_pending_at', 'end_claim', 'end_pending'];

    private const CLEARED = ['end_pending_at' => null, 'end_claim' => null, 'end_pending' => null];

    private static ?bool $available = null;

    /**
     * ponytail: a lease whose frames stay pending is kept for the life of the process, so that the job's failed() can
     * still write them; only failed stream writes leave one behind.
     *
     * @var array<string, array{claim: string, until: Carbon, data: array<string, mixed>, lost: bool, query: \Closure(): Builder}>
     */
    private static array $held = [];

    /** @var array<string, true> runs whose run end event this process was not given, until InterruptExpired asks */
    private static array $withheld = [];

    /**
     * True when the app has run the end marker migration. Checked once per process, so workers must be restarted after
     * a migration or a rollback. A check that throws counts as "not migrated" for this call only.
     */
    public static function available(DatabaseManager $db, string $table): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }

        try {
            return self::$available = (bool) InstrumentationGate::internal(
                fn () => $db->connection()->getSchemaBuilder()->hasColumns($table, self::COLUMNS)
            );
        } catch (\Throwable $e) {
            RunEndEvent::report($e);

            return false;
        }
    }

    /** Forgets what this process knows. For tests. */
    public static function reset(): void
    {
        self::$available = null;
        self::$held = [];
        self::$withheld = [];
    }

    /**
     * What a later pass needs to finish the end of a run, taken when the end is stored. Pass a stream id only for a run
     * that has end frames to write: a streaming run with the stream store enabled.
     *
     * @return array<string, mixed>
     */
    public static function replay(
        ?string $rootSpanId = null,
        ?\Throwable $error = null,
        ?string $streamId = null,
        ?string $streaming = null,
        int $seq = 0,
        ?string $reason = null,
        ?int $staleSeconds = null,
        ?int $interruptId = null,
    ): array {
        $frames = $streamId !== null && $streaming !== null && $streaming !== StreamingMode::NONE->value;

        return [
            'frames' => $frames,
            'event' => true,
            'stream_id' => $frames ? $streamId : null,
            'streaming' => $frames ? $streaming : null,
            'seq' => $frames ? $seq : 0, // the lowest seq a later frame can follow
            'client' => $frames && $error !== null ? StreamEventEnvelope::clientError($error) : null,
            'span' => $rootSpanId,
            'reason' => $reason,
            'error' => $error !== null ? ['class' => $error::class, 'message' => $error->getMessage()] : null,
            'stale_seconds' => $staleSeconds,
            'interrupt_id' => $interruptId,
        ];
    }

    /**
     * The columns of a new marker, for the UPDATE that ends the run. Give the same array to hold() when that UPDATE
     * changed the row.
     *
     * @param  array<string, mixed>  $replay
     * @return array{end_claim: string, end_pending_at: Carbon, end_pending: string}
     */
    public static function create(array $replay, string $outcome): array
    {
        return self::lease() + ['end_pending' => self::encode(['v' => 1, 'outcome' => $outcome, 'ended_at' => now()->getTimestamp()] + $replay)];
    }

    /**
     * @param  array{end_claim: string, end_pending_at: Carbon, end_pending: string}  $columns
     * @param  \Closure(): Builder  $query  of the executions table
     */
    public static function hold(string $executionId, array $columns, \Closure $query): void
    {
        self::$held[$executionId] = [
            'claim' => $columns['end_claim'],
            'until' => $columns['end_pending_at'],
            'data' => (array) json_decode($columns['end_pending'], true),
            'lost' => false,
            'query' => $query,
        ];
    }

    /** @return array<string, null> the columns of a run that has no marker */
    public static function cleared(): array
    {
        return self::CLEARED;
    }

    /** The run starts again, or its row is written again: what this process held of an earlier end is gone. */
    public static function forget(string $executionId): void
    {
        unset(self::$held[$executionId], self::$withheld[$executionId]);
    }

    /** @return array<string, mixed>|null the end_pending of the lease this process holds */
    public static function data(string $executionId): ?array
    {
        return self::$held[$executionId]['data'] ?? null;
    }

    /**
     * Asked before each write of an end frame, to the stream store or to the broadcaster. With no lease the write is
     * allowed. A lease with less than half the grace period left is renewed first; when another owner has taken it,
     * nothing more is written. A renewal that throws is reported and also refuses this write.
     *
     * @phpstan-impure
     */
    public static function mayWrite(string $executionId): bool
    {
        $lease = self::$held[$executionId] ?? null;
        if ($lease === null) {
            return true;
        }
        if ($lease['lost']) {
            return false;
        }
        if ($lease['until']->getTimestampMs() - Carbon::instance(now())->getTimestampMs() >= self::grace() * 500) {
            return true;
        }

        try {
            return self::renew($executionId);
        } catch (\Throwable $e) {
            RunEndEvent::report($e);

            return false;
        }
    }

    /**
     * For a job's failed() on a run that had already ended. Null: the run has no marker. False: write no frames, they
     * are done or another process owns them. True: write them; this process holds the lease, taken over if it had
     * expired.
     *
     * @param  \Closure(): Builder  $query
     */
    public static function claimFrames(string $executionId, \Closure $query): ?bool
    {
        $row = InstrumentationGate::internal(fn () => $query()->useWritePdo()->where('id', $executionId)->first(self::COLUMNS));
        if ($row === null || $row->end_claim === null) {
            return null;
        }
        $data = (array) json_decode((string) $row->end_pending, true);
        if (! ($data['frames'] ?? false)) {
            return false;
        }
        $lease = self::$held[$executionId] ?? null;
        if ($lease !== null && ! $lease['lost'] && $lease['claim'] === $row->end_claim) {
            return self::mayWrite($executionId);
        }

        return self::takeOver($executionId, (string) $row->end_claim, $data, $query);
    }

    /** True for the execution_terminal that ends a stream. An `interrupted` one ends only the run before a resume. */
    public static function endsStream(?StreamEvent $event): bool
    {
        if ($event === null || $event->type() !== StreamEventEnvelope::TYPE_EXECUTION_TERMINAL) {
            return false;
        }
        $payload = $event->payload();

        return (is_array($payload) ? ($payload['status'] ?? null) : null) !== StreamTerminalStatus::INTERRUPTED->value;
    }

    /** The last stored event of a stream. */
    public static function lastEvent(StreamStoreInterface $store, string $streamId, ?int $lastSeq): ?StreamEvent
    {
        if ($lastSeq !== null) {
            foreach ($store->readFrom($streamId, $lastSeq, 1) as $last) {
                return $last;
            }
        }

        return null;
    }

    /** A new token and a new lease. False when this process holds none, or another owner has taken it. */
    public static function renew(string $executionId): bool
    {
        $lease = self::$held[$executionId] ?? null;
        if ($lease === null || $lease['lost']) {
            return false;
        }

        $next = self::lease();
        if (self::updateOwn($executionId, $next) === 0) {
            self::$held[$executionId]['lost'] = true;

            return false;
        }
        self::$held[$executionId]['claim'] = $next['end_claim'];
        self::$held[$executionId]['until'] = $next['end_pending_at'];

        return true;
    }

    /**
     * Takes the marker of an ended run whose lease has expired, from the owner whose token was read.
     *
     * @param  array<string, mixed>  $data  the end_pending read with that token
     * @param  \Closure(): Builder  $query
     */
    public static function takeOver(string $executionId, string $seen, array $data, \Closure $query): bool
    {
        $next = self::lease();
        $taken = InstrumentationGate::internal(fn () => $query()
            ->where('id', $executionId)
            ->where('end_claim', $seen)
            ->where('end_pending_at', '<=', now())
            ->whereIn('status', ['completed', 'failed'])
            ->update($next));
        if ($taken === 0) {
            return false;
        }
        self::hold($executionId, $next + ['end_pending' => self::encode($data)], $query);

        return true;
    }

    /**
     * The ends the repair pass can take now, oldest lease first.
     *
     * @param  \Closure(): Builder  $query
     * @return array<int, object{id: string, end_claim: string, end_pending: string}>
     */
    public static function due(\Closure $query, int $limit): array
    {
        return InstrumentationGate::internal(fn () => $query()
            ->useWritePdo()
            ->where('end_pending_at', '<=', now())
            ->whereIn('status', ['completed', 'failed'])
            ->orderBy('end_pending_at')
            ->limit($limit)
            ->get(['id', 'end_claim', 'end_pending'])
            ->all());
    }

    /** Gives up what is left of an end this process holds: the marker is cleared. */
    public static function drop(string $executionId): void
    {
        $lease = self::$held[$executionId] ?? null;
        if ($lease !== null && ! $lease['lost']) {
            self::finish($executionId, ['frames' => false, 'event' => false] + $lease['data']);
        }
    }

    /** No end frames remain: they are stored, or dropped by their age. No statement: the event claim that follows writes it. */
    public static function framesStored(string $executionId): void
    {
        if (isset(self::$held[$executionId])) {
            self::$held[$executionId]['data']['frames'] = false;
        }
    }

    /** The end frames are stored and no event claim of this process follows. */
    public static function framesDone(string $executionId): bool
    {
        $lease = self::$held[$executionId] ?? null;
        if ($lease === null || $lease['lost']) {
            return false;
        }

        return self::finish($executionId, ['frames' => false] + $lease['data']);
    }

    /**
     * Just before a run end event is dispatched: true when this process may dispatch it. With no lease (not migrated,
     * or a run with no row) that is always so. False when another owner has the end, or when the claim query fails: the
     * error is reported and the marker stays, so a run that ended stays as it ended.
     */
    public static function claimEvent(string $executionId): bool
    {
        unset(self::$withheld[$executionId]);
        if (self::mayDispatch($executionId)) {
            return true;
        }
        self::$withheld[$executionId] = true;

        return false;
    }

    /** True when claimEvent() refused this run's event. Unlike takeWithheld(), it keeps the answer. */
    public static function withheld(string $executionId): bool
    {
        return isset(self::$withheld[$executionId]);
    }

    /**
     * True once when claimEvent() refused this run's event: whatever is fired with that event, InterruptExpired, stays
     * with it and is not fired either.
     */
    public static function takeWithheld(string $executionId): bool
    {
        $withheld = isset(self::$withheld[$executionId]);
        unset(self::$withheld[$executionId]);

        return $withheld;
    }

    private static function mayDispatch(string $executionId): bool
    {
        $lease = self::$held[$executionId] ?? null;
        if ($lease === null || ! $lease['data']['event']) {
            return true;
        }
        if ($lease['lost']) {
            unset(self::$held[$executionId]);

            return false;
        }

        try {
            $claimed = self::finish($executionId, ['event' => false] + $lease['data']);
        } catch (\Throwable $e) {
            RunEndEvent::report($e);

            return false;
        }
        if (! $claimed) {
            unset(self::$held[$executionId]);
        }

        return $claimed;
    }

    /**
     * Stores what remains of the end, or clears the marker when nothing does.
     *
     * @param  array<string, mixed>  $data
     */
    private static function finish(string $executionId, array $data): bool
    {
        $remains = $data['frames'] || $data['event'];
        if (self::updateOwn($executionId, $remains ? ['end_pending' => self::encode($data)] : self::CLEARED) === 0) {
            self::$held[$executionId]['lost'] = true;

            return false;
        }
        if ($remains) {
            self::$held[$executionId]['data'] = $data;
        } else {
            unset(self::$held[$executionId]);
        }

        return true;
    }

    /** @param  array<string, mixed>  $changes */
    private static function updateOwn(string $executionId, array $changes): int
    {
        $lease = self::$held[$executionId];

        return (int) InstrumentationGate::internal(fn () => ($lease['query'])()
            ->where('id', $executionId)
            ->where('end_claim', $lease['claim'])
            ->update($changes));
    }

    /** @return array{end_claim: string, end_pending_at: Carbon} */
    private static function lease(): array
    {
        // Whole seconds, as the column stores them.
        return ['end_claim' => Str::random(32), 'end_pending_at' => Carbon::instance(now())->addSeconds(self::grace())->startOfSecond()];
    }

    /** Seconds a lease lasts. */
    private static function grace(): int
    {
        return max(10, (int) config('agenticgraph.execution.end_repair_grace', 60));
    }

    /** @param  array<string, mixed>  $data */
    private static function encode(array $data): string
    {
        // A bad byte in an error message must never fail the end of a run.
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
