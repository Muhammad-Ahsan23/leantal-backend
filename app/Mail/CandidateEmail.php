<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Generic mailable for candidate-facing emails (rejections, template-based
 * sends, etc.) — subject/body are DYNAMIC (come from an EmailTemplate or
 * free text), not fixed per email type, so this is one reusable Mailable
 * rather than a separate class per email kind.
 */
class CandidateEmail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $emailSubject,
        public string $htmlBody,
        // The name the candidate sees as the sender (the company's). The address stays our own no-reply one.
        public ?string $fromName = null,
    ) {}

    public function envelope()
    {
        // No line breaks or angle brackets in a display name: it goes into a mail header.
        $name = trim(preg_replace('/[\r\n<>"]+/', ' ', (string) $this->fromName));

        return new \Illuminate\Mail\Mailables\Envelope(
            from: $name !== '' ? new \Illuminate\Mail\Mailables\Address(config('mail.from.address'), $name) : null,
            subject: $this->emailSubject,
        );
    }

    public function content()
    {
        return new \Illuminate\Mail\Mailables\Content(
            htmlString: $this->htmlBody,
        );
    }
}
