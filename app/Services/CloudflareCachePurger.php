<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Asks Cloudflare to forget its stored copy of a URL ("purge by URL"), so the next visitor gets a fresh page from the
 * server. Used for the public careers list and the public job pages, which Cloudflare keeps for a few minutes at its edge.
 *
 * It never throws and never returns the token: callers get ['ok' => bool, 'message' => string].
 * Needs CLOUDFLARE_ZONE_ID and CLOUDFLARE_PURGE_TOKEN (a token that can ONLY purge cache) in .env.
 */
class CloudflareCachePurger
{
    /** Cloudflare accepts at most 30 URLs in one purge call (Free plan). */
    protected const URLS_PER_CALL = 30;

    /**
     * The company's careers list (job filters and search are never cached).
     *
     * Cloudflare keeps that copy under the request header Origin: https://jobs.leantal.com (the careers site), and a
     * purge of the bare URL does NOT remove it (tested: it still answered HIT). So the purge names that header too.
     */
    public function purgeCareersPage(string $slug): array
    {
        return $this->purgeCareersPageAndJobs($slug, []);
    }

    /** The careers list plus the detail page of each given job id. */
    public function purgeCareersPageAndJobs(string $slug, array $jobIds): array
    {
        $base = rtrim((string) config('services.cloudflare.careers_base_url'), '/');
        $origin = rtrim((string) config('services.cloudflare.careers_origin'), '/');
        $listUrl = $base.'/api/public/careers/'.rawurlencode($slug);

        $urls = [$listUrl];
        foreach (array_values(array_unique($jobIds)) as $jobId) {
            $urls[] = $listUrl.'/jobs/'.rawurlencode((string) $jobId);
        }

        $files = array_map(
            fn (string $url) => $origin !== '' ? ['url' => $url, 'headers' => ['Origin' => $origin]] : $url,
            $urls
        );

        return $this->purgeFiles($files);
    }

    /** Each entry is a URL string, or ['url' => ..., 'headers' => [...]] to purge the copy stored for those request headers. */
    public function purgeFiles(array $files): array
    {
        $zone = config('services.cloudflare.zone_id');
        $token = config('services.cloudflare.purge_token');

        if (!filled($zone) || !filled($token)) {
            return ['ok' => false, 'message' => 'CLOUDFLARE_ZONE_ID or CLOUDFLARE_PURGE_TOKEN is not set.'];
        }

        foreach (array_chunk(array_values($files), self::URLS_PER_CALL) as $chunk) {
            try {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(10)
                    ->post("https://api.cloudflare.com/client/v4/zones/{$zone}/purge_cache", ['files' => $chunk]);
            } catch (\Throwable $e) {
                return ['ok' => false, 'message' => 'Could not reach Cloudflare: '.$e->getMessage()];
            }

            if (!($response->successful() && $response->json('success') === true)) {
                $errors = collect($response->json('errors') ?? [])->pluck('message')->filter()->implode('; ');

                return ['ok' => false, 'message' => "Cloudflare answered HTTP {$response->status()}".($errors !== '' ? ": {$errors}" : '.')];
            }
        }

        $first = $files[0] ?? null;
        $firstUrl = is_array($first) ? $first['url'] : (string) $first;

        return ['ok' => true, 'message' => 'Purged '.count($files).' URL(s), the first is '.$firstUrl];
    }
}
