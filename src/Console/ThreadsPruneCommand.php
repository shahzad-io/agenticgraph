<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deletes threads that no run has touched for the retention limit. A run that ends well on a thread moves its
 * updated_at, also when the state did not change, so a thread in use stays. A thread that a run touches after this
 * pass selected it stays too: the delete checks updated_at again.
 *
 * --limit is the most threads one pass deletes. A thread that fails to delete stays and is logged, and the pass goes
 * on to the next one.
 */
class ThreadsPruneCommand extends Command
{
    protected $signature = 'agenticgraph:threads:prune
        {--days= : Delete threads idle for more than this many days (default: agenticgraph.threads.retention_days)}
        {--limit=500 : Most threads to select in one pass}';

    protected $description = 'Delete conversation threads that no run has touched for the retention limit';

    public function handle(): int
    {
        $option = $this->option('days');
        $configured = $option ?? config('agenticgraph.threads.retention_days');
        if ($option === null && in_array($configured, [null, '', 0, '0'], true)) {
            $this->info('Retention is off: set agenticgraph.threads.retention_days (AGENTICGRAPH_THREAD_RETENTION_DAYS) or pass --days.');

            return self::SUCCESS;
        }
        $days = filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('The retention days must be a whole number of 1 or more. Nothing was deleted.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $due = DB::table('agenticgraph_threads')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        // ponytail: one select per pass, so a thread that cannot be deleted is tried once and never loops.
        $pruned = $failed = 0;
        foreach ($due as $id) {
            try {
                $pruned += DB::table('agenticgraph_threads')->where('id', $id)->where('updated_at', '<', $cutoff)->delete();
            } catch (\Throwable $e) {
                $failed++;
                Log::error('AgenticGraph: thread prune failed, the thread stays for the next pass', [
                    'thread_id' => (string) $id,
                    'error_type' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Pruned {$pruned} thread(s).");
        if ($failed > 0) {
            $this->error("{$failed} thread(s) could not be pruned and stay for the next pass; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
