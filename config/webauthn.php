<?php

/** Re-verification (fingerprint / laptop password) for the Contacts pages. */
return [
    // The site's own domain, as typed in the browser (no port, no https://). "localhost" works for development over http.
    'rp_id' => env('WEBAUTHN_RP_ID', 'localhost'),
    'rp_name' => env('WEBAUTHN_RP_NAME', 'Medcon Database'),

    // How long a successful verification lasts, and how many failed attempts log the user out.
    'reauth_minutes' => (int) env('REAUTH_MINUTES', 5),
    'max_failures' => (int) env('REAUTH_MAX_FAILURES', 2),

    // When true the API itself refuses Contacts requests that are not freshly verified (not only the screen).
    'enforce' => (bool) env('REAUTH_ENFORCE', true),

    // API paths (without /api/) that need a fresh verification. The plain lists `contacts` and `tags` stay open
    // because the Email and WhatsApp audience pickers read them from pages that have no lock screen.
    'protected_paths' => [
        'contacts/*', 'tags/*', 'upload-csv', 'upload-csv/*', 'query-row', 'update-row', 'delete-row',
        'get_data', 'undelete', 'export-data', 'export-count',
    ],
];
