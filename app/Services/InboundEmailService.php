<?php

namespace App\Services;

use App\Mail\NewReplyNotice;
use App\Models\Candidate;
use App\Models\Email;
use App\Models\EmailReplyToken;
use App\Models\OAuthToken;
use App\Models\User;
use App\Support\FrontendUrl;
use App\Support\InboundEmailParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Turns one inbound email (a reply that arrived at reply+<token>@<inbound domain>) into a row in the right
 * user's private Inbox. This replaces reading the user's Gmail (the restricted gmail.readonly scope).
 *
 * The rules are exactly the old Gmail sync's (GmailSyncService): the sender must be a Candidate of the user's own
 * company, or an address this same user earlier composed an email to. Everything else is ignored — LeanTal has no
 * business storing other mail. The token in the address only says WHOSE Inbox; it is not a login.
 */
class InboundEmailService
{
    public function __construct(protected InboundEmailParser $parser) {}

    /**
     * @param  resource  $stream  the raw message
     * @return array{status: 'saved'|'ignored', reason: string}
     */
    public function handle($stream): array
    {
        $domain = strtolower(trim((string) config('inbound_email.domain')));
        if ($domain === '') {
            return $this->ignored('inbound email is switched off');
        }

        $mail = $this->parser->parse($stream, $domain);

        // SES's own scanning.
        if (($mail['spam'] ?? null) === 'FAIL' || ($mail['virus'] ?? null) === 'FAIL') {
            return $this->ignored('failed the spam or virus scan');
        }

        // The sender must really be who he says. A failed DMARC check is how forged mail looks.
        if (config('inbound_email.reject_dmarc_fail', true) && ($mail['dmarc'] ?? null) === 'fail') {
            return $this->ignored('failed the DMARC check');
        }

        if (!$mail['from_email']) {
            return $this->ignored('no usable sender address');
        }

        if (!$mail['tokens']) {
            return $this->ignored('no reply token in the address');
        }

        $saved = 0;
        $reason = 'token not known';

        foreach (array_slice($mail['tokens'], 0, 5) as $token) {
            [$connection, $user] = $this->findOwner($token);
            if (!$user) {
                continue;
            }

            $result = $this->store($mail, $user, $connection);
            if ($result === true) {
                $saved++;
            } else {
                $reason = $result;
            }
        }

        return $saved > 0
            ? ['status' => 'saved', 'reason' => "stored in {$saved} inbox(es)"]
            : $this->ignored($reason);
    }

    /** @return array{0: ?string, 1: ?User} the regional connection and the user a token belongs to */
    protected function findOwner(string $token): array
    {
        foreach ((array) config('inbound_email.connections', ['pgsql_us']) as $connection) {
            try {
                $row = EmailReplyToken::on($connection)->where('token', $token)->first();
                if (!$row) {
                    continue;
                }

                $user = User::on($connection)->find($row->user_id);
                if ($user && $user->status === 'active') {
                    return [$connection, $user];
                }

                return [null, null];
            } catch (\Throwable $e) {
                // A regional database that cannot be reached must not stop the others from being searched.
                Log::warning('Inbound email: token lookup failed', ['connection' => $connection, 'error' => $e->getMessage()]);
            }
        }

        return [null, null];
    }

    /** @return true|string true when stored, otherwise the reason it was not */
    protected function store(array $mail, User $user, string $connection): bool|string
    {
        $sender = $mail['from_email'];

        // The user's own addresses: a reply-all that includes the user himself is not a reply from someone else.
        $own = OAuthToken::on($connection)->where('user_id', $user->id)->pluck('provider_email')
            ->push($user->email)->filter()->map(fn ($a) => strtolower($a));
        if ($own->contains($sender)) {
            return 'sent by the user himself';
        }

        $candidate = Candidate::on($connection)
            ->where('company_id', $user->company_id)
            ->whereRaw('LOWER(email) = ?', [$sender])
            ->first();

        if (!$candidate && !Email::wasComposedTo($connection, $user->company_id, $user->id, $sender)) {
            return 'sender is neither a candidate nor someone this user wrote to';
        }

        $sentAt = $mail['sent_at'] ? now()->setTimestamp($mail['sent_at']->getTimestamp()) : now();

        // Same email arriving twice (the job stopped between saving and deleting it).
        $already = Email::on($connection)
            ->where('user_id', $user->id)
            ->where('direction', 'inbound')
            ->where('from_email', $sender)
            ->where('subject', $mail['subject'])
            ->where('sent_at', $sentAt)
            ->exists();
        if ($already) {
            return 'already stored';
        }

        Email::on($connection)->create([
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'candidate_id' => $candidate?->id,
            'from_email' => $sender,
            'direction' => 'inbound',
            'provider' => 'gmail',
            'thread_id' => null,
            'subject' => $mail['subject'],
            'body' => $mail['body'],
            'sent_at' => $sentAt,
        ]);

        $this->notify($user, $candidate?->name ?? $mail['from_name'] ?? $sender, $sender, $mail['subject']);

        return true;
    }

    /**
     * A short "you have a new reply" email from the system address, so the user knows to look in LeanTal now that
     * replies are no longer read out of his Gmail. Never carries the message itself, and never stops the reply from
     * being stored if it cannot be sent.
     */
    protected function notify(User $user, string $senderLabel, string $senderEmail, string $subject): void
    {
        if (!config('inbound_email.notify_recruiter', true)) {
            return;
        }

        // At most one notice per sender and user every 10 minutes (a candidate sending several messages in a row).
        if (!Cache::add('inbound-notice:'.$user->id.':'.sha1($senderEmail), true, now()->addMinutes(10))) {
            return;
        }

        // The sender's name and the subject are written by someone outside LeanTal: no line breaks or control
        // characters, and a sensible length, before they go into an email header and body.
        $clean = fn (string $text, int $max) => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text)), 0, $max);

        try {
            Mail::to($user->email)->send(new NewReplyNotice(
                $user->name,
                $clean($senderLabel, 80),
                $clean($subject, 150),
                FrontendUrl::to('/inbox'),
            ));
        } catch (\Throwable $e) {
            Log::warning('Inbound email: reply notice not sent', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{status: 'ignored', reason: string} */
    protected function ignored(string $reason): array
    {
        return ['status' => 'ignored', 'reason' => $reason];
    }
}
