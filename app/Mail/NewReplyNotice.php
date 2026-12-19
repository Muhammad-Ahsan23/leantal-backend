<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to a user when a reply to one of his emails has reached his LeanTal Inbox. It is only a pointer ("a reply
 * arrived, open LeanTal"): the message itself stays in the Inbox and is never put in this email.
 */
class NewReplyNotice extends Mailable
{
    public function __construct(
        public string $userName,
        public string $senderLabel,
        public string $subjectLine,
        public string $inboxUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "New reply from {$this->senderLabel} in LeanTal");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.new_reply');
    }
}
