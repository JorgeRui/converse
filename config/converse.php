<?php

return [

    /*
    |--------------------------------------------------------------------------
 | Chat Platform Connections
    |--------------------------------------------------------------------------
    |
 | Here you may configure credentials for every chat platform connection your
 | bots use. Each entry names a connection along with its secrets,
    | and a platform may appear multiple times with its own tokens.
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
    | Converse keeps all of its state, including conversation subscriptions,
    | locks, dedupe markers, and Telegram history, inside a cache store.
    | When null, your application's default cache store will be used.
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
    | Webhook requests are acknowledged immediately and the real work runs
    | on your queue. Here you may choose the connection and the queue
    | name used for that work. When null, your defaults are used.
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
    | While streaming a response, Converse posts a placeholder message and
    | edits it in place as new text arrives. This value is the minimum
    | number of milliseconds Converse waits between those edits.
    |
    */

    'streaming' => [
        'interval' => env('CONVERSE_STREAM_INTERVAL', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversation Processing
    |--------------------------------------------------------------------------
    |
    | Events for one conversation are serialized with a cache lock. Approval
    | continuations expire automatically if nobody responds to their cards.
    |
    */

    'processing' => [
        'lock_seconds' => env('CONVERSE_LOCK_SECONDS', 90),
        'wait_seconds' => env('CONVERSE_LOCK_WAIT_SECONDS', 60),
        'approval_ttl' => env('CONVERSE_APPROVAL_TTL', 3600),
    ],

];
