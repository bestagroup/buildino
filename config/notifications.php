<?php

return [
    'queue' => env('NOTIFICATION_QUEUE', 'notifications'),

    'processing_stale_seconds' => (int) env(
        'NOTIFICATION_PROCESSING_STALE_SECONDS',
        90
    ),

    'sms_provider' => env('SMS_PROVIDER', 'log'),
    'melipayamak' => [
        'username' => env('MELIPAYAMAK_USERNAME'),
        'password' => env('MELIPAYAMAK_PASSWORD'),
        'templates' => [
            'auth' => ['otp' => env('MELIPAYAMAK_BODY_ID_AUTH_OTP', 604158)],
            'unit' => ['invitation' => env('MELIPAYAMAK_BODY_ID_UNIT_INVITATION', 604154)],
            'charge' => ['notice' => env('MELIPAYAMAK_BODY_ID_CHARGE_NOTICE', 604116)],
        ],
    ],
    'failover' => [
        'primary_per_minute' => (int) env('SMS_PRIMARY_PER_MINUTE', 60),
        'fallback_per_minute' => (int) env('SMS_FALLBACK_PER_MINUTE', 60),
        'cooldown_seconds' => (int) env('SMS_CIRCUIT_COOLDOWN_SECONDS', 60),
        'on_ambiguous' => (bool) env('SMS_FAILOVER_ON_AMBIGUOUS', false),
    ],
    'push_provider' => env('PUSH_PROVIDER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging HTTP v1
    |--------------------------------------------------------------------------
    |
    | Credentials can be supplied either by absolute file path or as
    | base64-encoded service-account JSON. Never commit the credentials file.
    |
    */
    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials_path' => env('FCM_CREDENTIALS_PATH', env('GOOGLE_APPLICATION_CREDENTIALS')),
        'credentials_json_base64' => env('FCM_CREDENTIALS_JSON_BASE64'),
        'timeout' => (int) env('FCM_TIMEOUT', 15),
        'android_priority' => env('FCM_ANDROID_PRIORITY', 'high'),
        'apns_priority' => env('FCM_APNS_PRIORITY', '10'),
    ],

    'http_sms' => [
        'endpoint' => env('SMS_HTTP_ENDPOINT'),
        'token' => env('SMS_HTTP_TOKEN'),
        'token_header' => env('SMS_HTTP_TOKEN_HEADER', 'Authorization'),
        'token_prefix' => env('SMS_HTTP_TOKEN_PREFIX', 'Bearer '),
        'sender' => env('SMS_HTTP_SENDER'),
        'timeout' => (int) env('SMS_HTTP_TIMEOUT', 15),
        'message_id_path' => env('SMS_HTTP_MESSAGE_ID_PATH', 'id'),
    ],

    'ghasedak' => [
        'endpoint' => env(
            'GHASEDAK_ENDPOINT',
            'https://api.ghasedaksms.com/v2/send/verify'
        ),
        'api_key' => env('GHASEDAK_API_KEY'),
        'type' => (int) env('GHASEDAK_TYPE', 1),
        'timeout' => (int) env('GHASEDAK_TIMEOUT', 30),
        'message_id_path' => env(
            'GHASEDAK_MESSAGE_ID_PATH',
            'items.0'
        ),
    ],

    // Add new purposes only with an approved template and an explicit parameter mapping.
    'sms_templates' => [
        'charge' => ['notice' => [
            'template' => env('SMS_TEMPLATE_CHARGE_NOTICE'),
            'parameters' => ['param1', 'param2', 'param3'],
        ]],
        'auth' => ['otp' => [
            'template' => env('SMS_TEMPLATE_AUTH_OTP', 'buildinoverify'),
            'parameters' => ['param1'],
        ]],
        'unit' => ['invitation' => [
            'template' => env('SMS_TEMPLATE_UNIT_INVITATION', 'buildinoinvitation'),
            'parameters' => ['param1', 'param2', 'param3'],
        ]],
    ],

    'http_push' => [
        'endpoint' => env('PUSH_HTTP_ENDPOINT'),
        'token' => env('PUSH_HTTP_TOKEN'),
        'token_header' => env('PUSH_HTTP_TOKEN_HEADER', 'Authorization'),
        'token_prefix' => env('PUSH_HTTP_TOKEN_PREFIX', 'Bearer '),
        'timeout' => (int) env('PUSH_HTTP_TIMEOUT', 15),
        'message_id_path' => env('PUSH_HTTP_MESSAGE_ID_PATH', 'id'),
    ],
];
