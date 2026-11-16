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

    /*
    |--------------------------------------------------------------------------
    | Sender defaults
    |--------------------------------------------------------------------------
    */
    'from_email' => env('EMAIL_MARKETING_FROM_ADDRESS', 'no-reply@medcon-me.com'),
    'from_name' => env('EMAIL_MARKETING_FROM_NAME', 'Medcon'),
    'reply_to' => env('EMAIL_MARKETING_REPLY_TO'),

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

    'test_subject_prefix' => '[TEST] ',
];
