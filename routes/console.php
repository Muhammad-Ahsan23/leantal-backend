<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// PRD Section 10 — trial expiry (billing.trial_days, 14 by default): moves companies to read_only.
Schedule::command('trial:enforce')->hourly();

// Reminder emails to the Owner: trial ends in 3 days, and again the day before. Once per company and reminder.
Schedule::command('trial:remind')->dailyAt('09:00');

// PRD Section 57 — Gmail watch registrations expire after 7 days;
// renew any expiring within 24 hours so reply-sync never silently stops.
Schedule::command('gmail:renew-watches')->daily();

// PRD Section 57 — Microsoft Graph subscriptions expire much sooner
// (~3 days) — runs more frequently than the Gmail equivalent.
Schedule::command('microsoft:renew-subscriptions')->everySixHours();

// Activity Log retention: entries older than activity.retention_days (90) are deleted every night.
Schedule::command('activity:prune')->dailyAt('03:30')->withoutOverlapping();

// Replies to emails sent from a user's own Gmail (no gmail.readonly scope): Amazon SES leaves each reply in S3 and this
// collects them into the right Inbox. Does nothing while INBOUND_EMAIL_DOMAIN is empty.
Schedule::command('inbound:pull')->everyMinute()->withoutOverlapping(10);
