<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (security audit R-03)
|--------------------------------------------------------------------------
|
| Before this file existed, Laravel's built-in default applied, which lets ANY website call
| the API from a browser. Now only LeanTal's own sites can. Authentication is by Bearer token
| (no cookies), so this is defence in depth, not the only protection.
|
| Who calls the API from a browser:
|   - app.leantal.com  : the web app, including the Super Admin screens (same frontend build)
|   - jobs.leantal.com : the public careers pages and the application form
| The marketing website (leantal.com) does not call the API. Webhooks (Creem, Microsoft) are
| server-to-server calls, so CORS does not apply to them.
|
| The list can be changed WITHOUT code, with CORS_ALLOWED_ORIGINS in .env (comma separated).
| For local development, put the dev URL in your local .env, for example:
|   CORS_ALLOWED_ORIGINS=http://localhost:5173,http://localhost:3000
*/

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'https://app.leantal.com,https://jobs.leantal.com'))
    ))),

    'allowed_origins_patterns' => [],

    // The app only sends these three headers (apiClient.js and superAdminApiClient.js).
    'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'X-Requested-With'],

    // The frontend does not read any custom response header.
    'exposed_headers' => [],

    // Browsers may cache a preflight answer for 2 hours (7200 s is the longest Chrome honours; it saves one
    // round trip to the server the first time each API address is called in that time).
    'max_age' => 7200,

    // Tokens are sent in the Authorization header, never in cookies.
    'supports_credentials' => false,

];
