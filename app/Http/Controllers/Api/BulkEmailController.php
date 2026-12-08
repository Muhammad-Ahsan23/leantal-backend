<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Emails\BulkSendEmailRequest;
use App\Http\Requests\Emails\ComposeEmailRequest;
use App\Jobs\SendBulkEmailJob;
use App\Models\Application;
use App\Models\EmailTemplate;
use App\Models\OAuthToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BulkEmailController extends Controller
{
    // The only {{variables}} a bulk send can fill for every recipient. ({{interview.date}} / {{meeting_link}} need a specific interview.)
    public const VARIABLES = ['candidate.first_name', 'job.title', 'company.name', 'recruiter.name'];

    // Seconds between two emails of one batch: a personal inbox is paced gently (about 20 a minute), our own SMTP faster.
    private const SPACING = ['send_personal' => 3, 'send_system' => 1];

    /**
     * POST /applications/bulk-email. Checks everything that can be checked up front (so a mistake is one clear error, not
     * 100 failures later), skips what cannot be sent, then queues one SendBulkEmailJob per candidate and answers at once.
     */
    public function store(BulkSendEmailRequest $request)
    {
        $user = $request->user();
        $connection = $user->getConnectionName();
        $data = $request->validated();

        // 1) The message itself: a template of this company, or the typed subject + body. Unknown / unavailable variables are refused now.
        $subject = $data['subject'] ?? null;
        $body = $data['body'] ?? null;
        if (!empty($data['template_id'])) {
            $template = EmailTemplate::on($connection)->where('company_id', $user->company_id)->find($data['template_id']);
            if (!$template) {
                return response()->json(['message' => 'Email template not found.'], 422);
            }
            $subject = $template->subject;
            $body = $template->body;
        }
        preg_match_all('/\{\{([a-zA-Z0-9_.]+)\}\}/', ($subject ?? '').' '.($body ?? ''), $found);
        $unknown = array_values(array_diff(array_unique($found[1] ?? []), self::VARIABLES));
        if ($unknown) {
            return response()->json(['message' => 'These variables are not available in a bulk email: '.implode(', ', $unknown).'. You can use: '.implode(', ', self::VARIABLES).'.'], 422);
        }

        // 2) Sending from the user's own inbox needs one connected.
        // Attachments: same rules as a single email. The system (no-reply) address has no way to carry files.
        $files = $request->file('attachments') ?? [];
        if ($files) {
            if ($data['mode'] !== 'send_personal') {
                return response()->json(['message' => 'Files can only be attached to an email sent from your own mailbox.'], 422);
            }
            if (array_sum(array_map(fn ($f) => $f->getSize(), $files)) > ComposeEmailRequest::MAX_KB * 1024) {
                return response()->json(['message' => 'The files together must be 3 MB or smaller.', 'errors' => ['attachments' => ['The files together must be 3 MB or smaller.']]], 422);
            }
        }

        if ($data['mode'] === 'send_personal') {
            $connected = OAuthToken::on($connection)->where('user_id', $user->id)->whereIn('provider', ['google', 'microsoft'])->whereNull('disconnected_at')->exists();
            if (!$connected) {
                return response()->json(['message' => 'Connect your Gmail or Outlook account first (Settings > Integrations) to send from your own inbox, or choose the system address.'], 422);
            }
        }

        // 3) Who can actually be emailed: found, allowed, has an address, and only once per person.
        $applications = Application::on($connection)->with('candidate')->whereIn('id', $data['application_ids'])->get()->keyBy('id');
        $skipped = [];
        $seen = [];
        $toQueue = [];
        foreach ($data['application_ids'] as $id) {
            $application = $applications->get($id);
            $candidate = $application?->candidate;
            if (!$application || !$candidate) {
                $skipped[] = ['id' => $id, 'name' => null, 'message' => 'Application not found.'];
            } elseif (!$user->can('update', $candidate)) {
                $skipped[] = ['id' => $id, 'name' => $candidate->name, 'message' => 'You do not have permission to email this candidate.'];
            } elseif (!$candidate->email) {
                $skipped[] = ['id' => $id, 'name' => $candidate->name, 'message' => 'This candidate has no email address.'];
            } elseif (isset($seen[$candidate->id])) {
                $skipped[] = ['id' => $id, 'name' => $candidate->name, 'message' => 'Already included once in this send.'];
            } else {
                $seen[$candidate->id] = true;
                $toQueue[] = $id;
            }
        }

        // 4) One queued job per candidate, spaced out.
        $batchId = (string) Str::uuid();
        $step = self::SPACING[$data['mode']];

        // The jobs run later, in a worker, where the uploaded temp files no longer exist: keep ONE private copy for the
        // whole batch (never inside the queue payload). The last job to finish deletes it; a leftover is pruned after a day.
        $stored = [];
        if ($files && $toQueue) {
            $this->pruneOldAttachments();
            foreach ($files as $file) {
                $stored[] = [
                    'path' => $file->storeAs('bulk-email/'.$batchId, (string) Str::uuid(), ['disk' => 'local']),
                    'name' => preg_replace('#[\x00-\x1F"\\\\/]+#', '_', $file->getClientOriginalName()) ?: 'attachment',
                    'mime' => $file->getMimeType() ?: 'application/octet-stream',
                ];
            }
            Cache::put('bulk-email-left:'.$batchId, count($toQueue), now()->addDay());
        }
        foreach ($toQueue as $i => $applicationId) {
            SendBulkEmailJob::dispatch(
                $connection, $batchId, $applicationId, $user->id, $data['mode'],
                $data['template_id'] ?? null, $data['template_id'] ?? null ? null : $subject, $data['template_id'] ?? null ? null : $body,
                $stored
            )->delay(now()->addSeconds($i * $step));
        }

        return response()->json([
            'batch_id' => $batchId,
            'queued' => count($toQueue),
            'skipped' => $skipped,
            // Roughly how long the last email will wait, so the app can say "about 2 minutes".
            'estimated_seconds' => max(0, (count($toQueue) - 1) * $step),
        ], 202);
    }

    /** Batches whose files were never cleaned up (a worker that died mid-batch): anything older than a day is removed. */
    protected function pruneOldAttachments(): void
    {
        try {
            $disk = Storage::disk('local');
            foreach ($disk->directories('bulk-email') as $dir) {
                if ($disk->lastModified($dir) < now()->subDay()->getTimestamp()) {
                    $disk->deleteDirectory($dir);
                }
            }
        } catch (\Throwable $e) {
            report($e); // housekeeping must never stop a send
        }
    }
}
