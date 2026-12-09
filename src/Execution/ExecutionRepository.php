<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Execution;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Shahzad\AgenticGraph\Exceptions\ExecutionEndedException;
use Shahzad\AgenticGraph\Tracing\InstrumentationGate;

class ExecutionRepository implements ExecutionStore
{
    private DatabaseManager $db;

    private LoggerInterface $logger;

    public const ROOT_SPAN_KEY = 'trace_root_span_id';

    /** Kept in execution_options (no migration): `expiry` (agenticgraph:*:expire) or `skip`. Either end is final. */
    public const ENDED_BY_KEY = 'ended_by';

    public const ENDED_REASON_KEY = 'ended_reason';

    protected string $table = 'agenticgraph_executions';

    private const BATCH_RESULTS_TABLE = 'agenticgraph_batch_results';

    /** @var array<string, true> the queued runs this process is executing now, see asQueuedRun() */
    private static array $queuedRuns = [];

    /** @var array<string, array<string, mixed>> the replay data of the ends being stored now, see withEndMarker() */
    private static array $endReplays = [];

    /**
     * Valid state transitions for execution lifecycle
     *
     * @var array<string, array<int, string>>
     */
    protected array $validTransitions = [
        'queued' => ['running', 'failed', 'interrupted'],
        'running' => ['completed', 'failed', 'interrupted'],
        'interrupted' => ['running', 'failed', 'completed'],
        'completed' => [],
        'failed' => [],
    ];

    public function __construct(?DatabaseManager $db = null, ?LoggerInterface $logger = null)
    {
        $this->db = $db ?? app(DatabaseManager::class);
        $this->logger = $logger ?? app(LoggerInterface::class);
    }

    /**
     * Runs a queued job's execution. Its row was written at dispatch, so while $run runs a missing row of $id is a
     * deleted run: queued() and started() create nothing for it. Synchronous runs keep creating their rows.
     *
     * @internal Only the queued jobs call this.
     *
     * @param  \Closure(): mixed  $run
     */
    public static function asQueuedRun(string $id, \Closure $run): mixed
    {
        $nested = isset(self::$queuedRuns[$id]);
        self::$queuedRuns[$id] = true;
        try {
            return $run();
        } finally {
            if (! $nested) {
                unset(self::$queuedRuns[$id]);
            }
        }
    }

    /**
     * While $end runs, the UPDATE of completed(), failed() or skipped() that ends $id also writes the end marker, with
     * $replay (RunEndMarker::replay()). Only for an end whose run end event the caller fires. Without the marker columns
     * nothing is added.
     *
     * @internal
     *
     * @template TResult
     *
     * @param  array<string, mixed>  $replay
     * @param  \Closure(): TResult  $end
     * @return TResult
     */
    public static function withEndMarker(string $id, array $replay, \Closure $end): mixed
    {
        $previous = self::$endReplays[$id] ?? null;
        self::$endReplays[$id] = $replay;
        try {
            return $end();
        } finally {
            if ($previous !== null) {
                self::$endReplays[$id] = $previous;
            } else {
                unset(self::$endReplays[$id]);
            }
        }
    }

    /**
     * True when the end marker columns exist. Call it before a transaction that ends a run.
     *
     * @internal
     */
    public function hasEndMarker(): bool
    {
        return RunEndMarker::available($this->db, $this->table);
    }

    /**
     * Takes over the expired lease of an ended run's marker, see RunEndMarker::takeOver().
     *
     * @internal
     *
     * @param  array<string, mixed>  $data
     */
    public function takeOverEnd(string $id, string $seen, array $data): bool
    {
        return RunEndMarker::takeOver($id, $seen, $data, $this->executionsQuery(...));
    }

    /**
     * Asks the marker who writes the frames of an ended run, see RunEndMarker::claimFrames(). Null also without the
     * marker columns.
     *
     * @internal
     */
    public function claimEndFrames(string $id): ?bool
    {
        return $this->hasEndMarker() ? RunEndMarker::claimFrames($id, $this->executionsQuery(...)) : null;
    }

    /**
     * The ends the repair pass can take now, see RunEndMarker::due(). None without the marker columns.
     *
     * @internal
     *
     * @return array<int, object{id: string, end_claim: string, end_pending: string}>
     */
    public function dueEnds(int $limit): array
    {
        return $this->hasEndMarker() ? RunEndMarker::due($this->executionsQuery(...), $limit) : [];
    }

    /**
     * The row of a run, as the repair pass reads it after it took over the end.
     *
     * @internal
     */
    public function endRow(string $id): ?\stdClass
    {
        return InstrumentationGate::internal(fn () => $this->executionsQuery()->useWritePdo()->where('id', $id)->first());
    }

    private function executionsQuery(): Builder
    {
        return $this->db->table($this->table);
    }

    /** @return array{}|array{end_claim: string, end_pending_at: Carbon, end_pending: string} for the UPDATE that ends $id */
    private function newEndMarker(string $id, string $outcome): array
    {
        $replay = self::$endReplays[$id] ?? null;

        return $replay !== null && $this->hasEndMarker() ? RunEndMarker::create($replay, $outcome) : [];
    }

    /** @param  array{}|array{end_claim: string, end_pending_at: Carbon, end_pending: string}  $marker */
    private function holdEndMarker(string $id, array $marker): void
    {
        if ($marker !== []) {
            RunEndMarker::hold($id, $marker, $this->executionsQuery(...));
        }
    }

    /** @return array<string, null> what an UPDATE that brings a run back adds to drop an earlier end's marker */
    private function noEndMarker(): array
    {
        return $this->hasEndMarker() ? RunEndMarker::cleared() : [];
    }

    /**
     * True inside asQueuedRun() when the row is gone: the coordinator stops and writes nothing.
     *
     * @internal
     */
    public function isDeletedQueuedRun(string $id): bool
    {
        return isset(self::$queuedRuns[$id]) && ! $this->exists($id);
    }

    /**
     * Stops a queued run whose row was deleted while it executes. Called before each node and again when the node
     * returns or throws, so nothing is written after the running node. Does nothing outside asQueuedRun().
     *
     * @internal
     *
     * @throws ExecutionEndedException
     */
    public static function stopIfDeletedQueuedRun(string $id): void
    {
        if (isset(self::$queuedRuns[$id]) && app(self::class)->isDeletedQueuedRun($id)) {
            throw new ExecutionEndedException($id);
        }
    }

    /**
     * @param  array<string, mixed>  $initialState
     */
    public function queued(
        string $id,
        string $graphName,
        array $initialState = [],
        ?string $streamId = null,
        ?ExecutionOptions $executionOptions = null,
        ?string $rootSpanId = null
    ): void {
        if (isset(self::$queuedRuns[$id])) {
            return; // The dispatch wrote this row; a missing one was deleted and stays deleted.
        }

        $noEndMarker = $this->noEndMarker(); // before the transaction

        InstrumentationGate::internal(fn () => $this->db->transaction(function () use ($id, $graphName, $initialState, $streamId, $executionOptions, $rootSpanId, $noEndMarker) {
            $payload = [
                'graph_name' => $graphName,
                'status' => 'queued',
                'initial_state' => json_encode($initialState),
                'started_at' => null,
                'completed_at' => null,
                'duration' => null,
                'error' => null,
                'stream_id' => $streamId,
                'updated_at' => now(),
                'created_at' => now(),
            ] + $noEndMarker;
            if ($executionOptions !== null) {
                // The trace's root span id rides along in the options JSON, so a run that never finishes can still
                // end its trace on the original root (agenticgraph:executions:expire). fromStored() ignores it.
                $payload['execution_options'] = json_encode(
                    $executionOptions->toArray() + ($rootSpanId !== null ? [self::ROOT_SPAN_KEY => $rootSpanId] : []),
                    JSON_UNESCAPED_SLASHES
                );
            }
            $this->db->table($this->table)->updateOrInsert(['id' => $id], $payload);
        }));
        RunEndMarker::forget($id);

        if ((bool) config('agenticgraph.logging.enabled', true)) {
            $this->logger->debug('Execution queued', [
                'execution_id' => $id,
                'graph_name' => $graphName,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $initialState
     */
    public function started(
        string $id,
        string $graphName,
        array $initialState = [],
        ?string $streamId = null,
        ?ExecutionOptions $executionOptions = null
    ): bool {
        $started = InstrumentationGate::internal(fn () => $this->db->transaction(function () use ($id, $graphName, $initialState, $streamId, $executionOptions): bool {
            // Verify the record exists and get current status with lock
            $current = $this->db->table($this->table)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if (! $current && isset(self::$queuedRuns[$id])) {
                if ((bool) config('agenticgraph.logging.enabled', true)) {
                    $this->logger->info('Execution row is gone, not started', ['execution_id' => $id]);
                }

                return false;
            }

            if (! $current) {
                // If record doesn't exist, create it first (shouldn't happen in normal flow)
                if ((bool) config('agenticgraph.logging.enabled', true)) {
                    $this->logger->warning('Execution record not found when starting, creating new record', [
                        'execution_id' => $id,
                        'graph_name' => $graphName,
                    ]);
                }
                $this->queued($id, $graphName, $initialState, $streamId, $executionOptions);
                $current = (object) ['status' => 'queued'];
            } else {
                // An ended execution stays ended: a retried or late job (for example after
                // agenticgraph:executions:expire) must not bring it back to running.
                if (in_array($current->status, ['completed', 'failed'], true)) {
                    if ((bool) config('agenticgraph.logging.enabled', true)) {
                        $this->logger->info('Execution already ended, not started again', [
                            'execution_id' => $id,
                            'current_status' => $current->status,
                        ]);
                    }

                    return false;
                }

                // Validate state transition
                if (! $this->canTransitionTo($id, 'running')) {
                    if ((bool) config('agenticgraph.logging.enabled', true)) {
                        $this->logger->warning('Invalid state transition attempted', [
                            'execution_id' => $id,
                            'current_status' => $current->status,
                            'attempted_status' => 'running',
                        ]);
                    }
                }
            }

            // Update to running status
            $update = [
                'status' => 'running',
                'started_at' => now(),
                'stream_id' => $streamId,
                'updated_at' => now(),
            ];
            if ($executionOptions !== null) {
                $stored = is_string($current->execution_options ?? null) ? json_decode($current->execution_options, true) : null;
                $rootSpanId = is_array($stored) ? ($stored[self::ROOT_SPAN_KEY] ?? null) : null;
                $update['execution_options'] = json_encode(
                    $executionOptions->toArray() + (is_string($rootSpanId) ? [self::ROOT_SPAN_KEY => $rootSpanId] : []),
                    JSON_UNESCAPED_SLASHES
                );
            }
            $this->db->table($this->table)->where('id', $id)->update($update);

            if ((bool) config('agenticgraph.logging.enabled', true)) {
                $this->logger->debug('Execution started', [
                    'execution_id' => $id,
                    'graph_name' => $graphName,
                    'previous_status' => $current->status ?? 'new',
                ]);
            }

            return true;
        })) === true;
        if ($started) {
            RunEndMarker::forget($id);
        }

        return $started;
    }

    /**
     * Marks a running or interrupted execution completed. Returns false, and changes nothing, when the row is
     * missing or already ended (for example failed by agenticgraph:executions:expire while its worker still ran).
     *
     * @param  array<string, mixed>  $finalState
     * @param  (\Closure(): mixed)|null  $inTransaction  what must be stored with the run end, for example the thread save. It
     *                                                   runs only when this call ended the run.
     */
    public function completed(string $id, array $finalState, float $duration, ?\Closure $inTransaction = null): bool
    {
        $current = $this->getStatus($id);
        $marker = $this->newEndMarker($id, 'completed');
        $end = fn (): bool => $this->db->table($this->table)
            ->where('id', $id)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update([
                'status' => 'completed',
                'final_state' => json_encode($finalState),
                'duration' => $duration,
                'completed_at' => now(),
                'updated_at' => now(),
            ] + $marker) > 0;
        // With a closure (the thread save) the run end and the closure are one transaction. The closure runs only when this
        // call ended the run; if it throws, the run row stays as it was and the exception leaves here unchanged.
        $updated = InstrumentationGate::internal(fn () => $inTransaction === null
            ? $end()
            : $this->db->transaction(function () use ($end, $inTransaction): bool {
                $updated = $end();
                if ($updated) {
                    $inTransaction();
                }

                return $updated;
            }));
        if ($updated) {
            $this->holdEndMarker($id, $marker); // after the commit
        }
        // A row that does not exist has nothing to protect (a handle-only run); only an ended row, or the deleted row
        // of a queued run, is refused. A run with a thread save is refused too: with no row the closure did not run,
        // and a run must not report success with its thread unsaved.
        $ok = $updated || ($current === null && ! isset(self::$queuedRuns[$id]) && $inTransaction === null);

        if ((bool) config('agenticgraph.logging.enabled', true)) {
            $ok
                ? $this->logger->debug('Execution completed', ['execution_id' => $id, 'duration' => $duration])
                : $this->logger->warning('Execution not completed: already ended', ['execution_id' => $id, 'current_status' => $current]);
        }

        return $ok;
    }

    /**
     * Marks the execution failed. Returns false when the row is missing or already terminal.
     */
    public function failed(string $id, string $error): bool
    {
        $marker = $this->newEndMarker($id, 'failed'); // before the transaction

        $updated = InstrumentationGate::internal(fn () => $this->db->transaction(function () use ($id, $error, $marker) {
            $current = $this->db->table($this->table)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($current === null) {
                if ((bool) config('agenticgraph.logging.enabled', true)) {
                    $this->logger->warning('Execution record not found when marking failed', [
                        'execution_id' => $id,
                    ]);
                }

                return false;
            }

            if (in_array($current->status, ['completed', 'failed'], true)) {
                return false;
            }

            $allowedTransitions = $this->validTransitions[$current->status] ?? [];
            if (! in_array('failed', $allowedTransitions, true)) {
                if ((bool) config('agenticgraph.logging.enabled', true)) {
                    $this->logger->warning('Invalid state transition to failed', [
                        'execution_id' => $id,
                        'current_status' => $current->status,
                    ]);
                }

                return false;
            }

            // Conditional too: a database that ignores lockForUpdate() (SQLite) still lets only one call end the run.
            return $this->db->table($this->table)->where('id', $id)->whereNotIn('status', ['completed', 'failed'])->update([
                'status' => 'failed',
                'error' => mb_scrub($error, 'UTF-8'), // MySQL and PostgreSQL refuse a bad byte, and the run would not end
                'updated_at' => now(),
            ] + $marker) > 0;
        }));
        if ($updated === true) {
            $this->holdEndMarker($id, $marker);
        }

        if ($updated && (bool) config('agenticgraph.logging.enabled', true)) {
            $this->logger->error('Execution failed', [
                'execution_id' => $id,
                'error' => $error,
            ]);
        }

        return $updated === true;
    }

    /**
     * Check if a state transition is valid
     */
    public function canTransitionTo(string $id, string $newStatus): bool
    {
        $current = InstrumentationGate::internal(fn () => $this->db->table($this->table)->where('id', $id)->value('status'));

        if (! $current) {
            // New execution can transition to any valid status
            return isset($this->validTransitions[$newStatus]);
        }

        $allowedTransitions = $this->validTransitions[$current] ?? [];

        return in_array($newStatus, $allowedTransitions);
    }

    /**
     * Progress report from a worker: a running execution that completes a node or streams is alive, so
     * agenticgraph:executions:expire leaves it alone. Only a running row is touched. Returns false only when the
     * execution has ended (completed or failed), so the worker can stop. Never throws.
     */
    public function touch(string $id): bool
    {
        try {
            $touched = InstrumentationGate::internal(fn () => $this->db->table($this->table)
                ->where('id', $id)
                ->where('status', 'running')
                ->update(['updated_at' => now()]));

            // MySQL counts only changed rows, so 0 can also mean "same second": read the status to tell.
            return $touched > 0 || ! $this->hasEnded($id);
        } catch (\Throwable) {
            // Progress is best effort; it must never fail a run.
            return true;
        }
    }

    /**
     * Records that an expiry command ended the execution (reason stale_queued, stale_running or interrupt_expired).
     * An execution that ended this way is final: only an explicit new run (executeFromNode) reopens it.
     */
    public function markEndedByExpiry(string $id, string $reason): void
    {
        $this->mergeOptions($id, [self::ENDED_BY_KEY => 'expiry', self::ENDED_REASON_KEY => $reason]);
    }

    public function endedByExpiry(string $id): bool
    {
        return ($this->storedOptions($id)[self::ENDED_BY_KEY] ?? null) === 'expiry';
    }

    /** @internal */
    public function endedBySkip(string $id): bool
    {
        return ($this->storedOptions($id)[self::ENDED_BY_KEY] ?? null) === 'skip';
    }

    /**
     * Fails a run the skipQueuedRunsUsing() callback skipped. Returns false, and changes nothing, when the row is
     * missing or already ended. Not failed(): a skip is not an error, so it logs nothing here.
     *
     * @internal
     */
    public function skipped(string $id, string $reason): bool
    {
        $marker = $this->newEndMarker($id, 'skipped');
        $updated = InstrumentationGate::internal(fn () => $this->db->table($this->table)
            ->where('id', $id)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update(['status' => 'failed', 'error' => mb_scrub('Skipped: '.$reason, 'UTF-8'), 'updated_at' => now()] + $marker)) > 0;
        if ($updated) {
            $this->holdEndMarker($id, $marker);
            $this->markEndedBySkip($id);
        }

        return $updated;
    }

    /** @internal */
    public function markEndedBySkip(string $id): void
    {
        $this->mergeOptions($id, [self::ENDED_BY_KEY => 'skip', self::ENDED_REASON_KEY => 'skipped']);
    }

    /**
     * True when an expiry command or a skip ended the run: no worker or recovery job reopens it.
     *
     * @internal
     */
    public function endedForGood(string $id): bool
    {
        return in_array($this->storedOptions($id)[self::ENDED_BY_KEY] ?? null, ['expiry', 'skip'], true);
    }

    /**
     * Brings an ended execution back to running. A worker or recovery job passes nothing and cannot reopen an
     * execution an expiry command or a skip ended; executeFromNode() is an explicit new run and passes
     * `$includeExpired`.
     */
    public function reopen(string $id, bool $includeExpired = false): bool
    {
        if (! $includeExpired && $this->endedForGood($id)) {
            return false;
        }

        $noEndMarker = $this->noEndMarker(); // a pending end of the old run is dropped
        $reopened = InstrumentationGate::internal(fn () => $this->db->table($this->table)
            ->where('id', $id)
            ->whereIn('status', ['completed', 'failed'])
            ->update(['status' => 'running', 'error' => null, 'completed_at' => null, 'updated_at' => now()] + $noEndMarker)) > 0;
        if ($reopened) {
            RunEndMarker::forget($id);
            $this->mergeOptions($id, [self::ENDED_BY_KEY => null, self::ENDED_REASON_KEY => null]);
        }

        return $reopened;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedOptions(string $id): array
    {
        $json = InstrumentationGate::internal(fn () => $this->db->table($this->table)->where('id', $id)->value('execution_options'));
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $changes  a null value removes the key
     */
    private function mergeOptions(string $id, array $changes): void
    {
        $options = $this->storedOptions($id);
        foreach ($changes as $key => $value) {
            $value === null ? $options = array_diff_key($options, [$key => true]) : $options[$key] = $value;
        }
        InstrumentationGate::internal(fn () => $this->db->table($this->table)->where('id', $id)
            ->update(['execution_options' => json_encode($options, JSON_UNESCAPED_SLASHES)]));
    }

    /**
     * True when the run has a row. Reads the write connection: replica lag must not make a queued job skip a run that
     * was just committed.
     *
     * @internal
     *
     * @phpstan-impure
     */
    public function exists(string $id): bool
    {
        return InstrumentationGate::internal(fn () => $this->db->table($this->table)->useWritePdo()->where('id', $id)->exists());
    }

    /**
     * True when the execution already completed or failed (for example expired while its job waited in the queue).
     */
    public function hasEnded(string $id): bool
    {
        return in_array($this->getStatus($id), ['completed', 'failed'], true);
    }

    /**
     * Get current status of an execution
     */
    public function getStatus(string $id): ?string
    {
        return InstrumentationGate::internal(fn () => $this->db->table($this->table)->useWritePdo()->where('id', $id)->value('status'));
    }

    public function getCheckpointNodeCount(string $executionId): int
    {
        $count = InstrumentationGate::internal(fn () => $this->db->table($this->table)
            ->where('id', $executionId)
            ->value('checkpoint_node_count'));

        return (int) ($count ?? 0);
    }

    public function setCheckpointNodeCount(string $executionId, int $count): void
    {
        InstrumentationGate::internal(fn () => $this->db->table($this->table)
            ->where('id', $executionId)
            ->update([
                'checkpoint_node_count' => $count,
                'updated_at' => now(),
            ]));
    }

    public function resetCheckpointNodeCount(string $executionId): void
    {
        $this->setCheckpointNodeCount($executionId, 0);
    }

    public function get(string $executionId): ?ExecutionRecord
    {
        $row = InstrumentationGate::internal(fn () => $this->db->table($this->table)->where('id', $executionId)->first());
        if (! $row) {
            return null;
        }

        return new ExecutionRecord(
            executionId: $row->id,
            graphName: $row->graph_name,
            status: ExecutionStatus::from($row->status),
            initialState: json_decode($row->initial_state ?? '[]', true),
            finalState: $row->final_state ? json_decode($row->final_state, true) : null,
            streamId: $row->stream_id ?? null,
            executionOptions: ExecutionOptions::fromStored($row->execution_options ?? null),
            interruptedAt: $row->interrupted_at ? new \DateTimeImmutable($row->interrupted_at) : null,
            completedAt: $row->completed_at ? new \DateTimeImmutable($row->completed_at) : null,
            error: $row->error ?? null
        );
    }

    /**
     * Get execution history (all state transitions)
     *
     * @return array{}|array{
     *     id: string,
     *     graph_name: string,
     *     status: string,
     *     created_at: mixed,
     *     started_at: mixed,
     *     completed_at: mixed,
     *     duration: float|int|null,
     *     error: string|null
     * }
     */
    public function getHistory(string $id): array
    {
        // Single query to get execution record - no N+1 issue here as we only fetch one record
        $execution = $this->db->table($this->table)
            ->where('id', $id)
            ->select([
                'id',
                'graph_name',
                'status',
                'created_at',
                'started_at',
                'completed_at',
                'duration',
                'error',
            ])
            ->first();

        if (! $execution) {
            return [];
        }

        return [
            'id' => $execution->id,
            'graph_name' => $execution->graph_name,
            'status' => $execution->status,
            'created_at' => $execution->created_at,
            'started_at' => $execution->started_at,
            'completed_at' => $execution->completed_at,
            'duration' => $execution->duration,
            'error' => $execution->error,
        ];
    }

    public function store(ExecutionRecord $record): void
    {
        InstrumentationGate::internal(fn () => $this->db->table($this->table)->updateOrInsert(
            ['id' => $record->executionId],
            [
                'graph_name' => $record->graphName,
                'status' => $record->status->value,
                'initial_state' => $record->initialState ? json_encode($record->initialState) : null,
                'final_state' => $record->finalState ? json_encode($record->finalState) : null,
                'stream_id' => $record->streamId,
                'interrupted_at' => $record->interruptedAt?->format('Y-m-d H:i:s'),
                'completed_at' => $record->completedAt?->format('Y-m-d H:i:s'),
                'error' => $record->error,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        ));
    }

    public function updateStatus(string $executionId, ExecutionStatus $status, mixed $finalState = null): void
    {
        $payload = [
            'status' => $status->value,
            'updated_at' => now(),
        ];
        if ($finalState !== null) {
            $payload['final_state'] = json_encode($finalState);
        }
        if ($status === ExecutionStatus::COMPLETED) {
            $payload['completed_at'] = now();
        }
        if ($status === ExecutionStatus::INTERRUPTED) {
            $payload['interrupted_at'] = now();
        }
        InstrumentationGate::internal(fn () => $this->db->table($this->table)->where('id', $executionId)->update($payload));
    }

    public function interrupted(string $id): void
    {
        $this->updateStatus($id, ExecutionStatus::INTERRUPTED);
    }

    /**
     * Get execution history for multiple IDs efficiently
     *
     * @param  array<int, string>  $ids
     * @return array<string, array<string, mixed>>
     */
    public function getHistoryBatch(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $executions = $this->db->table($this->table)
            ->whereIn('id', $ids)
            ->select([
                'id',
                'graph_name',
                'status',
                'created_at',
                'started_at',
                'completed_at',
                'duration',
                'error',
            ])
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($executions as $id => $execution) {
            $result[$id] = [
                'id' => $execution->id,
                'graph_name' => $execution->graph_name,
                'status' => $execution->status,
                'created_at' => $execution->created_at,
                'started_at' => $execution->started_at,
                'completed_at' => $execution->completed_at,
                'duration' => $execution->duration,
                'error' => $execution->error,
            ];
        }

        return $result;
    }

    /**
     * Stores one branch result of an async fan-out until the batch ends. A branch that runs again in the same
     * execution (a loop, a retried job) replaces its row.
     *
     * @param  array<string, mixed>  $state
     */
    public function putBatchResult(string $executionId, string $nodeName, array $state): void
    {
        InstrumentationGate::internal(fn () => $this->db->table(self::BATCH_RESULTS_TABLE)->upsert(
            [['execution_id' => $executionId, 'node_name' => $nodeName, 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'created_at' => now()]],
            ['execution_id', 'node_name'],
            ['state', 'created_at'],
        ));
    }

    /**
     * @return array<string, array<string, mixed>> the stored results of the execution, by node name
     */
    public function batchResults(string $executionId): array
    {
        $rows = InstrumentationGate::internal(fn () => $this->db->table(self::BATCH_RESULTS_TABLE)->where('execution_id', $executionId)->pluck('state', 'node_name')->all());

        return array_map(fn (string $state): array => (array) json_decode($state, true, flags: JSON_THROW_ON_ERROR), $rows);
    }

    public function deleteBatchResults(string $executionId): void
    {
        InstrumentationGate::internal(fn () => $this->db->table(self::BATCH_RESULTS_TABLE)->where('execution_id', $executionId)->delete());
    }

    /**
     * Get execution statistics
     *
     * @return array<string, object>
     */
    public function getStats(string $graphName, int $days = 7): array
    {
        $since = now()->subDays($days);

        return $this->db->table($this->table)
            ->where('graph_name', $graphName)
            ->where('created_at', '>=', $since)
            ->selectRaw('
                status,
                COUNT(*) as count,
                AVG(duration) as avg_duration,
                MAX(duration) as max_duration,
                MIN(duration) as min_duration
            ')
            ->groupBy('status')
            ->get()
            ->keyBy('status')
            ->toArray();
    }

    /**
     * Find stuck executions (running for too long)
     *
     * @return array<int, object>
     */
    public function findStuckExecutions(int $olderThanMinutes = 60): array
    {
        $threshold = now()->subMinutes($olderThanMinutes);

        // Single query with proper index usage - no N+1 issue
        return $this->db->table($this->table)
            ->where('status', 'running')
            ->where('started_at', '<', $threshold)
            ->select([
                'id',
                'graph_name',
                'status',
                'started_at',
                'created_at',
            ])
            ->get()
            ->toArray();
    }

    /**
     * Find and mark stuck executions as failed
     *
     * @return array<int, string> Array of execution IDs that were marked as failed
     */
    public function markStuckExecutionsAsFailed(int $olderThanMinutes = 60): array
    {
        $threshold = now()->subMinutes($olderThanMinutes);

        return $this->db->transaction(function () use ($threshold, $olderThanMinutes) {
            // Find stuck executions with lock
            $stuckIds = $this->db->table($this->table)
                ->where('status', 'running')
                ->where('started_at', '<', $threshold)
                ->lockForUpdate()
                ->pluck('id')
                ->toArray();

            if (empty($stuckIds)) {
                return [];
            }

            // Mark as failed
            $this->db->table($this->table)
                ->whereIn('id', $stuckIds)
                ->update([
                    'status' => 'failed',
                    'error' => "Execution marked as failed after being stuck for more than {$olderThanMinutes} minutes",
                    'updated_at' => now(),
                ]);

            foreach ($stuckIds as $id) {
                if ((bool) config('agenticgraph.logging.enabled', true)) {
                    $this->logger->warning('Execution marked as failed due to being stuck', [
                        'execution_id' => $id,
                        'threshold_minutes' => $olderThanMinutes,
                    ]);
                }
            }

            return $stuckIds;
        });
    }
}
