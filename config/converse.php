<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Chat Platform Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure credentials for every chat platform connection your
    | bots use. Each entry names a connection along with its own credentials,
    | and a single platform may appear multiple times with its own tokens.
    |
    */

    'connections' => [
        'slack' => [
            'driver' => 'slack',
            'bot_token' => env('SLACK_BOT_TOKEN'),
            'signing_secret' => env('SLACK_SIGNING_SECRET'),
        ],

        'telegram' => [
            'driver' => 'telegram',
            'bot_token' => env('TELEGRAM_BOT_TOKEN'),
            'bot_username' => env('TELEGRAM_BOT_USERNAME'),
            'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
            'poll_timeout' => env('TELEGRAM_POLL_TIMEOUT', 30),
        ],

        'whatsapp' => [
            'driver' => 'whatsapp',
            'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
            'app_secret' => env('WHATSAPP_APP_SECRET'),
            'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
            'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
            'api_version' => env('WHATSAPP_API_VERSION', 'v25.0'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Store
    |--------------------------------------------------------------------------
    |
    | Converse stores ephemeral coordination, including locks and deduplication
    | markers and per-thread scheduling flags, in the configured cache store.
    | When null, the default application cache store will be used instead.
    |
    */

    'cache' => [
        'store' => env('CONVERSE_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Connection
    |--------------------------------------------------------------------------
    |
    | Webhook requests are acknowledged immediately and the real work then runs
    | on your queue. Here you may choose the queue connection and the queue
    | name used for that work. When null, your own defaults will be used.
    |
    */

    'queue' => [
        'connection' => env('CONVERSE_QUEUE_CONNECTION'),
        'name' => env('CONVERSE_QUEUE_NAME'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Thread Processing
    |--------------------------------------------------------------------------
    |
    | Each thread's work is serialized using a cache lock. The newest message
    | drives the turn and the ones it passed over ride along with it. Values
    | below are given in seconds.
    |
    */

    'processing' => [
        'debounce' => env('CONVERSE_PROCESSING_DEBOUNCE', 0),
        'timeout' => env('CONVERSE_PROCESSING_TIMEOUT', 60),
        'lock_ttl' => env('CONVERSE_PROCESSING_LOCK_TTL', 90),
        'lock_wait' => env('CONVERSE_PROCESSING_LOCK_WAIT', 60),
        'approval_ttl' => env('CONVERSE_PROCESSING_APPROVAL_TTL', 3600),
    ],

];
