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
            'token' => env('TELEGRAM_BOT_TOKEN'),
            'username' => env('TELEGRAM_BOT_USERNAME'),
            'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET_TOKEN'),
        ],

        'discord' => [
            'driver' => 'discord',
            'bot_token' => env('DISCORD_BOT_TOKEN'),
            'public_key' => env('DISCORD_PUBLIC_KEY'),
            'application_id' => env('DISCORD_APPLICATION_ID'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Store
    |--------------------------------------------------------------------------
    |
    | Converse keeps all of its own state, including every thread subscription,
    | locks, dedupe markers, and Telegram history, inside your cache store.
    | When null, your application's own default cache store will be used.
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
        'queue' => env('CONVERSE_QUEUE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Streaming Edit Interval
    |--------------------------------------------------------------------------
    |
    | While streaming a response, Converse first posts a placeholder message and
    | edits it in place as the new text arrives. This value is the minimum
    | number of milliseconds that Converse will wait between those edits.
    |
    */

    'streaming' => [
        'interval' => env('CONVERSE_STREAM_INTERVAL', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Attachments
    |--------------------------------------------------------------------------
    |
    | Incoming attachments are downloaded lazily, the first time your bot reads
    | their contents or forwards them to an agent. These values bound every
    | one of those downloads regardless of the size the platform claims.
    |
    */

    'attachments' => [
        'max_size' => env('CONVERSE_ATTACHMENT_MAX_SIZE', 20 * 1024 * 1024),
        'timeout' => env('CONVERSE_ATTACHMENT_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Emoji
    |--------------------------------------------------------------------------
    |
    | Workspace emoji that the Emoji enum does not cover may be mapped to their
    | per platform formats here, keyed by any name you like. Reaction handlers
    | registered under that name then match every platform your bot serves.
    |
    */

    'emoji' => [
        // 'unicorn' => ['slack' => 'unicorn_face', 'unicode' => '🦄'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Thread Processing
    |--------------------------------------------------------------------------
    |
    | Incoming messages may be queued or grouped into a debounced burst while the
    | thread work is serialized with a cache lock. Approval requests expire
    | automatically when nobody ever responds to any of their action cards.
    |
    */

    'processing' => [
        'concurrency' => [
            'strategy' => env('CONVERSE_CONCURRENCY', 'queue'),
            'debounce' => env('CONVERSE_DEBOUNCE', 1500),
            'lock_seconds' => env('CONVERSE_LOCK_SECONDS', 90),
            'wait_seconds' => env('CONVERSE_LOCK_WAIT_SECONDS', 60),
        ],
        'approval_ttl' => env('CONVERSE_APPROVAL_TTL', 3600),
    ],

];
