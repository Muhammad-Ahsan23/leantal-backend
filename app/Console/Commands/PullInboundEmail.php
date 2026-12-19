<?php

namespace App\Console\Commands;

use App\Services\InboundEmailService;
use Aws\S3\S3Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PullInboundEmail extends Command
{
    protected $signature = 'inbound:pull {--list : Only list what is waiting in the bucket; process and delete nothing}';

    protected $description = 'Reply-sync without gmail.readonly: collect the replies Amazon SES left in S3 and store them in the right Inbox. Runs every minute.';

    /** An email that keeps failing is left alone after this many attempts (the bucket empties itself after 7 days). */
    protected const MAX_ATTEMPTS = 5;

    /** Stay well inside the one-minute schedule. */
    protected const MAX_SECONDS = 45;

    public function handle(InboundEmailService $inbound): int
    {
        if (trim((string) config('inbound_email.domain')) === '') {
            $this->info('Inbound email is switched off (INBOUND_EMAIL_DOMAIN is empty).');

            return self::SUCCESS;
        }

        $cfg = (array) config('inbound_email.s3');
        foreach (['bucket', 'region', 'key', 'secret'] as $required) {
            if (empty($cfg[$required])) {
                $this->error("Inbound email: INBOUND_* S3 setting '{$required}' is missing in .env.");

                return self::FAILURE;
            }
        }

        $s3 = new S3Client([
            'version' => 'latest',
            'region' => $cfg['region'],
            'credentials' => ['key' => $cfg['key'], 'secret' => $cfg['secret']],
        ]);

        $prefix = (string) ($cfg['prefix'] ?? 'inbound/');
        $listing = $s3->listObjectsV2([
            'Bucket' => $cfg['bucket'],
            'Prefix' => $prefix,
            'MaxKeys' => (int) ($cfg['batch'] ?? 25),
        ]);
        $objects = $listing['Contents'] ?? [];

        if ($this->option('list')) {
            foreach ($objects as $object) {
                $this->line($object['Key'].'  ('.$object['Size'].' bytes, '.$object['LastModified']->format('Y-m-d H:i:s').' UTC)');
            }
            $this->info(count($objects).' object(s) waiting.');

            return self::SUCCESS;
        }

        $started = time();
        $saved = $ignored = $failed = 0;

        foreach ($objects as $object) {
            if (time() - $started > self::MAX_SECONDS) {
                break;
            }

            $key = $object['Key'];

            // The "folder" itself, or SES's one-time setup note: nothing to read.
            if ($key === $prefix || str_ends_with($key, '/') || str_ends_with($key, 'AMAZON_SES_SETUP_NOTIFICATION')) {
                if ($key !== $prefix && !str_ends_with($key, '/')) {
                    $this->delete($s3, $cfg['bucket'], $key);
                }
                continue;
            }

            $attemptsKey = 'inbound-attempts:'.sha1($key);
            if ((int) Cache::get($attemptsKey, 0) >= self::MAX_ATTEMPTS) {
                continue;
            }

            if ((int) $object['Size'] > (int) ($cfg['max_bytes'] ?? 41943040)) {
                Log::warning('Inbound email: object too large, discarded', ['key' => $key, 'bytes' => $object['Size']]);
                $this->delete($s3, $cfg['bucket'], $key);
                $ignored++;
                continue;
            }

            $tmp = tempnam(sys_get_temp_dir(), 'inbound');

            try {
                $s3->getObject(['Bucket' => $cfg['bucket'], 'Key' => $key, 'SaveAs' => $tmp]);

                $stream = fopen($tmp, 'rb');
                $result = $inbound->handle($stream);

                // The parser closes the stream it was given; this only matters if it failed before doing so.
                if (is_resource($stream)) {
                    fclose($stream);
                }

                // Stored, or deliberately ignored: either way it is finished and leaves the bucket.
                $this->delete($s3, $cfg['bucket'], $key);
                Cache::forget($attemptsKey);

                if ($result['status'] === 'saved') {
                    $saved++;
                } else {
                    $ignored++;
                    Log::info('Inbound email ignored', ['key' => $key, 'reason' => $result['reason']]);
                }
            } catch (\Throwable $e) {
                // Left in the bucket on purpose: the next run tries again (a database that was briefly down, say).
                $failed++;
                Cache::add($attemptsKey, 0, now()->addDay());
                Cache::increment($attemptsKey);
                Log::error('Inbound email: could not process', ['key' => $key, 'error' => $e->getMessage()]);
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }

        $this->info("Inbound email: {$saved} stored, {$ignored} ignored, {$failed} failed.");

        return self::SUCCESS;
    }

    protected function delete(S3Client $s3, string $bucket, string $key): void
    {
        $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
    }
}
