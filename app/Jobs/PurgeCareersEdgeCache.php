<?php

namespace App\Jobs;

use App\Services\CloudflareCachePurger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Clears Cloudflare's stored copy of ONE company's public careers list. Runs in the background (queue worker), so saving
 * a job never waits for Cloudflare and never fails because of it. If Cloudflare does not answer it is retried 3 times
 * (5 s, then 30 s later); after that the old copy simply expires by itself within the edge TTL, and a warning is logged.
 *
 * Give the company id (the slug is looked up) or the slug itself.
 */
class PurgeCareersEdgeCache implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 20;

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
        $slug = $this->slug ?: $this->slugForCompany();
        if (!$slug) {
            return; // the company is gone from the slug lookup: there is no page to clear
        }

        $result = $purger->purgeCareersPage($slug);
        if (!$result['ok']) {
            throw new \RuntimeException($result['message']);
        }
    }

    protected function slugForCompany(): ?string
    {
        if (!$this->companyId) {
            return null;
        }

        $slug = DB::connection('routing_db')->table('company_region_lookup')
            ->where('company_id', $this->companyId)
            ->value('company_slug');

        return $slug ?: null;
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('Careers edge cache purge failed (the old copy will expire by itself): '.$e->getMessage());
    }
}
