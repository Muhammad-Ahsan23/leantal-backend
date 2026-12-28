<?php

namespace App\Console\Commands;

use App\Jobs\PurgeCareersEdgeCache;
use App\Services\CloudflareCachePurger;
use Illuminate\Console\Command;

/**
 * Clears Cloudflare's stored copies of one company's public careers pages (the job list and the job detail pages) right
 * now. Also the quickest way to test that the Cloudflare token and zone id in .env work. It does not need
 * CLOUDFLARE_PURGE_ENABLED, only the zone id and the token.
 *
 *   php artisan careers:purge remote-juniors
 */
class PurgeCareersCache extends Command
{
    protected $signature = 'careers:purge {slug : the company\'s careers address, e.g. remote-juniors}';

    protected $description = 'Clear Cloudflare\'s stored copies of one company\'s public careers pages (list and job pages; also tests the purge token)';

    public function handle(CloudflareCachePurger $purger): int
    {
        $result = (new PurgeCareersEdgeCache(null, (string) $this->argument('slug')))->run($purger);

        if ($result === null) {
            $this->error('No company found with that careers address.');

            return self::FAILURE;
        }

        $result['ok'] ? $this->info($result['message']) : $this->error($result['message']);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
