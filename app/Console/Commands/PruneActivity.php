<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneActivity extends Command
{
    protected $signature = 'activity:prune {--dry-run : Only count the rows that would be deleted}';

    protected $description = 'Delete Activity Log entries older than activity.retention_days (90 days). Nothing else is touched.';

    /** Rows deleted per statement, so a large backlog never holds a long lock. */
    protected const CHUNK = 5000;

    public function handle(): int
    {
        $days = (int) config('activity.retention_days', 90);

        // A zero or negative value would wipe the whole log, so refuse to run.
        if ($days < 1) {
            $this->error("activity.retention_days must be at least 1 (got {$days}). Nothing was deleted.");

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[dry run] ' : '').'Activity older than '.$cutoff->toDateTimeString().' ('.$days.' days).');

        $total = 0;
        $failed = false;
        $seen = [];

        foreach (['pgsql_us', 'pgsql_eu', 'pgsql_uk'] as $connection) {
            // The regions can point at one database; do not process the same database twice.
            $cfg = config("database.connections.{$connection}", []);
            $key = ($cfg['host'] ?? '').':'.($cfg['port'] ?? '').'/'.($cfg['database'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            try {
                $db = DB::connection($connection);

                if ($dry) {
                    $count = $db->table('activity')->where('created_at', '<', $cutoff)->count();
                    $this->line("{$connection}: {$count} row(s) would be deleted.");
                    $total += $count;

                    continue;
                }

                $deleted = 0;
                do {
                    $n = $db->table('activity')
                        ->whereIn('id', fn ($q) => $q->select('id')->from('activity')->where('created_at', '<', $cutoff)->limit(self::CHUNK))
                        ->delete();
                    $deleted += $n;
                    if ($n === self::CHUNK) {
                        usleep(100000); // short pause between chunks
                    }
                } while ($n === self::CHUNK);

                $this->line("{$connection}: {$deleted} row(s) deleted.");
                $total += $deleted;
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("{$connection}: failed - ".$e->getMessage());
            }
        }

        $this->info(($dry ? 'Would delete ' : 'Deleted ').$total.' row(s) in total.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
