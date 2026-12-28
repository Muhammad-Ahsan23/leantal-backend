<?php

namespace App\Console\Commands;

use App\Services\CloudflareCachePurger;
use Illuminate\Console\Command;

/**
 * Clears Cloudflare's stored copy of one company's public careers list right now. Also the quickest way to test that the
 * Cloudflare token and zone id in .env work. It does not need CLOUDFLARE_PURGE_ENABLED, only the zone id and the token.
 *
 *   php artisan careers:purge remote-juniors
 */
class PurgeCareersCache extends Command
{
    protected $signature = 'careers:purge {slug : the company\'s careers address, e.g. remote-juniors}';

    protected $description = 'Clear Cloudflare\'s stored copy of one company\'s public careers list (also tests the purge token)';

    public function handle(CloudflareCachePurger $purger): int
    {
        $result = $purger->purgeCareersPage((string) $this->argument('slug'));

        $result['ok'] ? $this->info($result['message']) : $this->error($result['message']);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
