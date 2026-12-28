<?php

namespace App\Services;

use App\Jobs\PurgeCareersEdgeCache;
use Illuminate\Support\Facades\Cache;

/**
 * The one entry point for "a company's public careers list changed, clear Cloudflare's copy".
 *
 * Does nothing unless CLOUDFLARE_PURGE_ENABLED=true and the zone id + purge token are set, so the code is safe to deploy
 * before Cloudflare is configured. It never throws: a problem here must never stop a job, department or company from
 * being saved.
 *
 * Several changes in a row (editing a job, moving candidates, a bulk action) would each ask for a purge, so they are
 * merged: the first change queues ONE purge that runs DELAY_SECONDS later, and every change in the next COALESCE_SECONDS
 * is covered by that same purge (it runs after all of them). A change after that window queues its own purge.
 */
class CareersEdgeCache
{
    protected const COALESCE_SECONDS = 1;

    protected const DELAY_SECONDS = 2;

    public static function enabled(): bool
    {
        return (bool) config('services.cloudflare.purge_enabled')
            && filled(config('services.cloudflare.zone_id'))
            && filled(config('services.cloudflare.purge_token'));
    }

    public static function purgeCompany(string $companyId): void
    {
        self::queue("company:{$companyId}", fn () => new PurgeCareersEdgeCache($companyId, null));
    }

    protected static function queue(string $lockName, \Closure $makeJob): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            if (!Cache::add("careers_purge_queued:{$lockName}", 1, self::COALESCE_SECONDS)) {
                return; // a purge for this company is already waiting and will run after this change too
            }

            dispatch($makeJob())->delay(now()->addSeconds(self::DELAY_SECONDS));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
