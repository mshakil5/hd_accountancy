<?php

// App update metadata served by GET /api/app/version.
// Read these through config(), not env() directly: env() returns defaults
// once the configuration is cached with `php artisan config:cache`.
return [
    'ios' => [
        'version' => env('IOS_APP_VERSION', '1.0.0'),
        'build' => (int) env('IOS_APP_BUILD', 0),
        'store_url' => env('IOS_APP_STORE_URL', ''),
    ],

    'android' => [
        'version' => env('ANDROID_APP_VERSION', '1.0.0'),
        'build' => (int) env('ANDROID_APP_BUILD', 0),
        'store_url' => env('ANDROID_STORE_URL', ''),
    ],

    'required' => env('UPDATE_REQUIRED', false),
    'remind_later_hours' => 24,
];
