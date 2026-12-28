<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Asks Cloudflare to forget its stored copy of a URL ("purge by URL"), so the next visitor gets a fresh page from the
 * server. Used for the public careers list, which Cloudflare keeps for a few minutes at its edge.
 *
 * It never throws and never returns the token: callers get ['ok' => bool, 'message' => string].
 * Needs CLOUDFLARE_ZONE_ID and CLOUDFLARE_PURGE_TOKEN (a token that can ONLY purge cache) in .env.
 */
class CloudflareCachePurger
{
    /** The one URL Cloudflare caches for a company: its plain careers list (job pages, filters and search are never cached). */
    public function purgeCareersPage(string $slug): array
    {
        $base = rtrim((string) config('services.cloudflare.careers_base_url'), '/');

        return $this->purgeFiles([$base.'/api/public/careers/'.rawurlencode($slug)]);
    }

    public function purgeFiles(array $urls): array
    {
        $zone = config('services.cloudflare.zone_id');
        $token = config('services.cloudflare.purge_token');

        if (!filled($zone) || !filled($token)) {
            return ['ok' => false, 'message' => 'CLOUDFLARE_ZONE_ID or CLOUDFLARE_PURGE_TOKEN is not set.'];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post("https://api.cloudflare.com/client/v4/zones/{$zone}/purge_cache", ['files' => array_values($urls)]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Could not reach Cloudflare: '.$e->getMessage()];
        }

        if ($response->successful() && $response->json('success') === true) {
            return ['ok' => true, 'message' => 'Purged '.count($urls).' URL(s): '.implode(', ', $urls)];
        }

        $errors = collect($response->json('errors') ?? [])->pluck('message')->filter()->implode('; ');

        return ['ok' => false, 'message' => "Cloudflare answered HTTP {$response->status()}".($errors !== '' ? ": {$errors}" : '.')];
    }
}
