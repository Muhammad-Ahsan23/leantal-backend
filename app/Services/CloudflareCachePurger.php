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
    /**
     * The one URL Cloudflare caches for a company: its plain careers list (job pages, filters and search are never cached).
     *
     * Cloudflare keeps that copy under the request header Origin: https://jobs.leantal.com (the careers site), and a
     * purge of the bare URL does NOT remove it (tested: it still answered HIT). So the purge names that header too.
     */
    public function purgeCareersPage(string $slug): array
    {
        $base = rtrim((string) config('services.cloudflare.careers_base_url'), '/');
        $origin = rtrim((string) config('services.cloudflare.careers_origin'), '/');
        $url = $base.'/api/public/careers/'.rawurlencode($slug);

        return $this->purgeFiles([
            $origin !== '' ? ['url' => $url, 'headers' => ['Origin' => $origin]] : $url,
        ]);
    }

    /** Each entry is a URL string, or ['url' => ..., 'headers' => [...]] to purge the copy stored for those request headers. */
    public function purgeFiles(array $files): array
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
                ->post("https://api.cloudflare.com/client/v4/zones/{$zone}/purge_cache", ['files' => array_values($files)]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Could not reach Cloudflare: '.$e->getMessage()];
        }

        if ($response->successful() && $response->json('success') === true) {
            $names = collect($files)->map(fn ($f) => is_array($f) ? $f['url'].' (Origin '.($f['headers']['Origin'] ?? '-').')' : $f)->implode(', ');

            return ['ok' => true, 'message' => 'Purged '.count($files).' URL(s): '.$names];
        }

        $errors = collect($response->json('errors') ?? [])->pluck('message')->filter()->implode('; ');

        return ['ok' => false, 'message' => "Cloudflare answered HTTP {$response->status()}".($errors !== '' ? ": {$errors}" : '.')];
    }
}
