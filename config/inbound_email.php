<?php

// Replies to emails sent from a user's own Gmail come back through an inbound mailbox on this domain
// (instead of LeanTal reading the user's Gmail with the restricted gmail.readonly scope).
//
// INBOUND_EMAIL_DOMAIN empty (the default) = the whole feature is OFF: emails go out exactly as before and
// the inbound:pull command does nothing.
//
// Amazon SES receives the replies on that domain and leaves each one in an S3 bucket. The php artisan inbound:pull
// command (scheduled every minute) collects them. INBOUND_AWS_* belong to a separate IAM user that can only read
// and delete in that one bucket; they are NOT the AWS_SES_* keys used for sending.
return [
    'domain' => env('INBOUND_EMAIL_DOMAIN'), // e.g. inbound.leantal.com

    // Databases searched for a reply token (same list the other scheduled commands use).
    'connections' => ['pgsql_us', 'pgsql_eu', 'pgsql_uk'],

    // Drop a reply that fails the DMARC check (forged sender). Set INBOUND_EMAIL_REJECT_DMARC_FAIL=false to store it anyway.
    'reject_dmarc_fail' => env('INBOUND_EMAIL_REJECT_DMARC_FAIL', true),

    // Short "new reply" email to the user (from the system address) when a reply arrives in his Inbox.
    'notify_recruiter' => env('INBOUND_EMAIL_NOTIFY', true),

    's3' => [
        'bucket' => env('INBOUND_S3_BUCKET'),
        'region' => env('INBOUND_AWS_REGION', 'ap-southeast-2'),
        'key' => env('INBOUND_AWS_ACCESS_KEY_ID'),
        'secret' => env('INBOUND_AWS_SECRET_ACCESS_KEY'),
        'prefix' => 'inbound/',
        'batch' => 25, // emails handled per run
        'max_bytes' => 41943040, // 40 MB, the largest email SES accepts
    ],
];
