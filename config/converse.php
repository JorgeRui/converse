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
            'poll_timeout' => (int) env('TELEGRAM_POLL_TIMEOUT', 30),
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
    | Storage
    |--------------------------------------------------------------------------
    |
    | Converse persists durable state, including threads, complete transcripts,
    | and thread meta in your database. Each message also keeps its raw
    | platform payload alongside the normalized message record.
    |
    */

    'storage' => [
        'driver' => env('CONVERSE_STORAGE_DRIVER', 'database'),
        'connection' => env('CONVERSE_STORAGE_CONNECTION'),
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
    | Incoming messages are grouped into debounced turns, in milliseconds, and
    | each thread's work is then serialized using a cache lock. The values
    | below are seconds, including how long approvals await an answer.
    |
    */

    'processing' => [
        'debounce' => (int) env('CONVERSE_PROCESSING_DEBOUNCE', 1500),
        'lock_ttl' => (int) env('CONVERSE_PROCESSING_LOCK_TTL', 90),
        'lock_wait' => (int) env('CONVERSE_PROCESSING_LOCK_WAIT', 60),
        'approval_ttl' => (int) env('CONVERSE_PROCESSING_APPROVAL_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Context
    |--------------------------------------------------------------------------
    |
    | Remembering agents receive recent thread history when a conversation is
    | started, and Laravel AI memory carries every later turn. The value
    | below is how many of the newest messages that history may hold.
    |
    */

    'agent' => [
        'history_limit' => (int) env('CONVERSE_AGENT_HISTORY_LIMIT', 100),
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
        'interval' => (int) env('CONVERSE_STREAMING_INTERVAL', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Action Callback Webhooks
    |--------------------------------------------------------------------------
    |
    | Button callbacks are signed and delivered asynchronously using stable IDs.
    | Local environments may call private HTTP services, while production only
    | permits secure HTTPS destinations that are publicly available online.
    |
    */

    'callbacks' => [
        'signing_secret' => env('CONVERSE_CALLBACKS_SIGNING_SECRET', env('APP_KEY')),
        'ttl' => (int) env('CONVERSE_CALLBACKS_TTL', 60 * 60 * 24 * 30),
        'timeout' => (int) env('CONVERSE_CALLBACKS_TIMEOUT', 10),
        'tries' => (int) env('CONVERSE_CALLBACKS_TRIES', 3),
        'backoff' => [10, 60, 300],
        'allow_http' => (bool) env('CONVERSE_CALLBACKS_ALLOW_HTTP', app()->environment('local', 'testing')),
        'allow_private_networks' => (bool) env('CONVERSE_CALLBACKS_ALLOW_PRIVATE_NETWORKS', app()->environment('local', 'testing')),
        'queue' => [
            'connection' => env('CONVERSE_CALLBACKS_QUEUE_CONNECTION', env('CONVERSE_QUEUE_CONNECTION')),
            'name' => env('CONVERSE_CALLBACKS_QUEUE_NAME', env('CONVERSE_QUEUE_NAME')),
        ],
    ],

];
