<?php

namespace App\Support;

use ZBateson\MailMimeParser\MailMimeParser;

/**
 * Reads one raw email (as Amazon SES stored it in S3) into the few facts LeanTal needs.
 * No database, no Laravel services: it only reads the message, so it can be tested on its own.
 *
 * Which headers are trusted: SES puts its OWN headers (Received, X-SES-Spam-Verdict, X-SES-Virus-Verdict,
 * Authentication-Results) at the very TOP of the message, above anything the sender wrote. Only the FIRST
 * occurrence of each is read, and Authentication-Results only when it starts with "amazonses.com", so a sender
 * who adds his own fake "X-SES-Spam-Verdict: PASS" lower down cannot pass it off as SES's verdict.
 */
class InboundEmailParser
{
    /** Longest body stored. The emails table has a full-text index, and PostgreSQL refuses a text of ~1 MB or more there. */
    protected const MAX_BODY_BYTES = 400000;

    /**
     * @param  resource  $stream  the raw message, opened for reading
     * @param  string  $domain  the inbound domain, e.g. inbound.leantal.com
     * @return array{
     *     message_id: ?string, from_email: ?string, from_name: ?string, subject: string, body: string,
     *     sent_at: ?\DateTimeInterface, tokens: string[], spam: ?string, virus: ?string,
     *     spf: ?string, dkim: ?string, dmarc: ?string
     * }
     */
    public function parse($stream, string $domain): array
    {
        $message = (new MailMimeParser())->parse($stream, true);

        // [[name, raw value], ...] in the order they appear in the message (SES's own headers first).
        $headers = [];
        foreach ($message->getRawHeaders() as $pair) {
            $headers[] = [strtolower((string) $pair[0]), trim((string) preg_replace('/\s+/', ' ', (string) $pair[1]))];
        }

        $spam = $this->first($headers, 'x-ses-spam-verdict');
        $virus = $this->first($headers, 'x-ses-virus-verdict');

        $auth = $this->first($headers, 'authentication-results', fn ($v) => stripos($v, 'amazonses.com') === 0);

        $sesReceived = $this->first($headers, 'received', fn ($v) => (bool) preg_match('/inbound-smtp\.[a-z0-9-]+\.amazonaws\.com/i', $v));

        // The address the email was really delivered to ("for reply+...@inbound...") is in SES's own Received line;
        // To/Cc are only a fallback because the sender writes those.
        $tokens = $this->tokens($sesReceived ?? '', $domain);
        if (!$tokens) {
            $written = [];
            foreach ($headers as [$name, $value]) {
                if (in_array($name, ['to', 'cc', 'delivered-to', 'x-original-to'], true)) {
                    $written[] = $value;
                }
            }
            $tokens = $this->tokens(implode(' ', $written), $domain);
        }

        $from = $message->getHeader('From');
        $fromEmail = $from && method_exists($from, 'getEmail') ? $from->getEmail() : null;
        $fromName = $from && method_exists($from, 'getPersonName') ? $from->getPersonName() : null;
        $fromEmail = $fromEmail && filter_var(trim($fromEmail), FILTER_VALIDATE_EMAIL) ? strtolower(trim($fromEmail)) : null;

        $subject = trim((string) $message->getSubject());
        $subject = $subject === '' ? '(no subject)' : mb_substr($subject, 0, 255);

        $sentAt = null;
        $date = $message->getHeader('Date');
        if ($date && method_exists($date, 'getDateTime')) {
            $sentAt = $date->getDateTime();
        }

        $messageId = trim((string) $message->getHeaderValue('Message-ID'));

        $result = [
            'message_id' => $messageId !== '' ? $messageId : null,
            'from_email' => $fromEmail,
            'from_name' => $fromName !== null && trim($fromName) !== '' ? trim($fromName) : null,
            'subject' => $subject,
            'body' => $this->body($message->getHtmlContent(), $message->getTextContent()),
            'sent_at' => $sentAt,
            'tokens' => $tokens,
            'spam' => $spam !== null ? strtoupper($spam) : null,
            'virus' => $virus !== null ? strtoupper($virus) : null,
            'spf' => $this->verdict($auth, 'spf'),
            'dkim' => $this->verdict($auth, 'dkim'),
            'dmarc' => $this->verdict($auth, 'dmarc'),
        ];

        unset($message); // closes the stream

        return $result;
    }

    /** First header with this name (optionally also passing $accept), or null. */
    protected function first(array $headers, string $name, ?callable $accept = null): ?string
    {
        foreach ($headers as [$headerName, $value]) {
            if ($headerName === $name && ($accept === null || $accept($value))) {
                return $value;
            }
        }

        return null;
    }

    /** "dmarc=pass header.from=x.com" -> "pass" */
    protected function verdict(?string $authResults, string $mechanism): ?string
    {
        if ($authResults !== null && preg_match('/(?:^|[\s;])'.$mechanism.'=([a-z]+)/i', $authResults, $m)) {
            return strtolower($m[1]);
        }

        return null;
    }

    /** @return string[] the token of every reply+<token>@<domain> address in the text */
    protected function tokens(string $text, string $domain): array
    {
        $domain = strtolower(trim($domain));
        if ($text === '' || $domain === '') {
            return [];
        }

        // Tokens are exactly 20 lowercase hex characters (EmailReplyToken). Anything else is ignored.
        preg_match_all('/reply\+([a-f0-9]{20})@'.preg_quote($domain, '/').'(?![a-z0-9.\-])/i', $text, $m);

        return array_values(array_unique(array_map('strtolower', $m[1])));
    }

    /**
     * Same choice the old Gmail sync made: the HTML part when there is one (our own sent emails are HTML, so both
     * directions render the same), otherwise the plain text turned into HTML.
     */
    protected function body(?string $html, ?string $text): string
    {
        $html = (string) $html;
        $text = (string) $text;

        if (trim($html) !== '') {
            if (strlen($html) <= self::MAX_BODY_BYTES) {
                return $html;
            }
            // Huge HTML (usually inlined images or a very long quoted thread): keep the readable text instead.
            if (trim($text) === '') {
                return mb_strcut($html, 0, self::MAX_BODY_BYTES);
            }
        }

        if (trim($text) !== '') {
            return nl2br(htmlspecialchars(mb_strcut($text, 0, self::MAX_BODY_BYTES), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }

        return '';
    }
}
