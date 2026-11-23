<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Amazon SES (API v2)
    |--------------------------------------------------------------------------
    | Credentials and region are shared with config/services.php "ses".
    */
    'configuration_set' => env('SES_CONFIGURATION_SET'),

    // Messages per second. Amazon's current account limit is 14/s.
    'max_send_rate' => (int) env('SES_MAX_SEND_RATE', 14),

    // Optional ceiling of campaign emails per rolling 24 hours (0 = no extra cap,
    // only Amazon's own quota applies). Useful while warming up the domain.
    'daily_cap' => (int) env('SES_DAILY_CAP', 0),

    // Recipients handled by one queued job.
    'batch_size' => (int) env('EMAIL_BATCH_SIZE', 200),

    'queue' => env('EMAIL_QUEUE', 'email'),

    // A batch job stops after this many seconds and re-queues the rest, so it always
    // finishes well before queue.connections.database.retry_after (90s).
    'batch_time_budget' => (int) env('EMAIL_BATCH_TIME_BUDGET', 60),

    /*
    |--------------------------------------------------------------------------
    | Safety switches
    |--------------------------------------------------------------------------
    | bulk_sending_enabled: campaigns can only be sent/scheduled when true. Keep it
    | false on developer machines (the local database holds real contacts).
    | recipient_allowlist: when not empty, campaign emails go ONLY to these addresses
    | or @domains; everyone else is skipped. Use it to rehearse a full campaign.
    | require_async_queue: refuse to send while QUEUE_CONNECTION=sync (the request
    | would block for the whole campaign).
    */
    'bulk_sending_enabled' => filter_var(env('EMAIL_BULK_SENDING_ENABLED', false), FILTER_VALIDATE_BOOL),
    'recipient_allowlist' => array_values(array_filter(array_map(fn ($item) => mb_strtolower(trim($item)), explode(',', (string) env('EMAIL_RECIPIENT_ALLOWLIST', ''))))),
    'require_async_queue' => filter_var(env('EMAIL_REQUIRE_ASYNC_QUEUE', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Sender defaults
    |--------------------------------------------------------------------------
    */
    'from_email' => env('EMAIL_MARKETING_FROM_ADDRESS', 'no-reply@medcon-me.com'),
    'from_name' => env('EMAIL_MARKETING_FROM_NAME', 'Medcon'),
    // Fixed sender identity: campaigns always use these (the user cannot change them per campaign).
    'reply_to' => env('EMAIL_MARKETING_REPLY_TO', 'info@medcon-me.com'),

    // Sender addresses must belong to a domain verified in Amazon SES.
    'allowed_from_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('EMAIL_ALLOWED_FROM_DOMAINS', 'medcon-me.com'))))),

    /*
    |--------------------------------------------------------------------------
    | Unsubscribe
    |--------------------------------------------------------------------------
    | page_url: the public Next.js confirmation page (visible link in the email).
    | one_click_url: the public Laravel endpoint used by the List-Unsubscribe
    | header (Gmail / Outlook one-click button, RFC 8058 POST).
    | Both receive the recipient token appended as the last path segment.
    */
    'unsubscribe' => [
        'page_url' => env('EMAIL_UNSUBSCRIBE_PAGE_URL', 'https://database.medcon.ae/unsubscribe'),
        'one_click_url' => env('EMAIL_UNSUBSCRIBE_ONE_CLICK_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/email/unsubscribe'),
    ],

    // Shown in the automatic footer. Marketing law (e.g. CAN-SPAM) expects a postal address.
    'footer' => [
        'company' => env('EMAIL_FOOTER_COMPANY', 'Medcon'),
        'address' => env('EMAIL_FOOTER_ADDRESS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Transactional email API (other systems send through us with an API key)
    |--------------------------------------------------------------------------
    | enabled: master switch. Keep it false on developer machines.
    | queue: a separate queue so these messages never wait behind a big campaign. The worker
    | must listen to it FIRST: php artisan queue:work database --queue=email-priority,email,default
    | The recipient_allowlist above also applies here.
    */
    'transactional' => [
        'enabled' => filter_var(env('EMAIL_TRANSACTIONAL_ENABLED', false), FILTER_VALIDATE_BOOL),
        'queue' => env('EMAIL_TRANSACTIONAL_QUEUE', 'email-priority'),
        'max_attempts' => (int) env('EMAIL_TRANSACTIONAL_MAX_ATTEMPTS', 6),
        'max_cc' => 10,
        'max_attachments' => 10,
        // Total size of all files of one email (decoded). Amazon allows 40 MB for the whole message.
        'attachment_max_bytes' => (int) env('EMAIL_TRANSACTIONAL_ATTACHMENT_MAX_MB', 10) * 1024 * 1024,
    ],

    // A domain is paused automatically when, over the last `days`, at least `min_sent` emails went out and
    // the bounce or complaint rate is above the limits (Amazon reviews accounts at about 5% / 0.1%).
    'domain_health' => [
        'days' => (int) env('EMAIL_DOMAIN_HEALTH_DAYS', 7),
        'min_sent' => (int) env('EMAIL_DOMAIN_HEALTH_MIN_SENT', 100),
        'max_bounce_rate' => (float) env('EMAIL_DOMAIN_MAX_BOUNCE_RATE', 5.0),
        'max_complaint_rate' => (float) env('EMAIL_DOMAIN_MAX_COMPLAINT_RATE', 0.1),
    ],

    'test_subject_prefix' => '[TEST] ',

    // SNS topics allowed to post SES events to /api/webhooks/ses (comma separated ARNs).
    // Strongly recommended in production; when empty any validly signed topic is accepted.
    'sns_topic_arns' => array_values(array_filter(array_map('trim', explode(',', (string) env('SES_SNS_TOPIC_ARNS', ''))))),
];
