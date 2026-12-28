<?php

namespace App\Jobs;

use App\Models\Job;
use App\Services\CloudflareCachePurger;
use App\Services\RegionResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Clears Cloudflare's stored copies of ONE company's public careers pages: the job list and the detail page of every job
 * that could be stored there. Runs in the background (queue worker), so saving a job never waits for Cloudflare and never
 * fails because of it. If Cloudflare does not answer it is retried 3 times (5 s, then 30 s later); after that the old copies
 * simply expire by themselves within the edge TTL, and a warning is logged.
 *
 * Which job pages: every job that is published now, plus every job that left Published in the last 15 minutes (a paused
 * or closed job may still be stored at the edge, and must stop being served at once). Newest changes first, at most MAX_JOBS.
 *
 * Give the company id (the slug is looked up) or the slug itself.
 */
class PurgeCareersEdgeCache implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Jobs purged per run. A company with more published jobs than this: the rest expire by themselves at the edge TTL. */
    protected const MAX_JOBS = 300;

    protected const RECENT_MINUTES = 15;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public ?string $companyId = null, public ?string $slug = null)
    {
        $this->afterCommit(); // never run before the database change that caused it is saved
    }

    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(CloudflareCachePurger $purger): void
    {
        $result = $this->run($purger);

        if ($result !== null && !$result['ok']) {
            throw new \RuntimeException($result['message']);
        }
    }

    /** Does the purge. Returns null when the company has no careers page to clear. */
    public function run(CloudflareCachePurger $purger): ?array
    {
        $row = $this->companyRow();
        if (!$row) {
            return null; // the company is gone from the slug lookup: there is no page to clear
        }

        return $purger->purgeCareersPageAndJobs($row->company_slug, $this->jobIds($row));
    }

    protected function companyRow(): ?object
    {
        $query = DB::connection('routing_db')->table('company_region_lookup');

        if ($this->slug) {
            $query->where('company_slug', $this->slug);
        } elseif ($this->companyId) {
            $query->where('company_id', $this->companyId);
        } else {
            return null;
        }

        $row = $query->first();

        return $row && $row->company_slug ? $row : null;
    }

    protected function jobIds(object $row): array
    {
        try {
            return Job::on(RegionResolver::connectionFor($row->region))
                ->where('company_id', $row->company_id)
                ->whereNotNull('published_at')
                ->where(fn ($q) => $q->where('status', 'published')->orWhere('updated_at', '>=', now()->subMinutes(self::RECENT_MINUTES)))
                ->orderByDesc('updated_at')
                ->limit(self::MAX_JOBS)
                ->pluck('id')
                ->all();
        } catch (\Throwable $e) {
            report($e);

            return []; // still clear the list; the job pages expire by themselves
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('Careers edge cache purge failed (the old copies will expire by themselves): '.$e->getMessage());
    }
}
