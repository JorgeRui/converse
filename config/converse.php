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
    | Storage
    |--------------------------------------------------------------------------
    |
    | Converse persists durable state, including threads, complete transcripts,
    | and thread state in your database. Each message keeps its raw platform
    | payload, while transcript retention may be bounded to a day count.
    |
    */

    'storage' => [
        'driver' => env('CONVERSE_STORAGE_DRIVER', 'database'),
        'connection' => env('CONVERSE_STORAGE_CONNECTION'),
        'retention_days' => (int) env('CONVERSE_STORAGE_RETENTION_DAYS', 0),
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
        'queue' => env('CONVERSE_QUEUE'),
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
        'signing_secret' => env('CONVERSE_CALLBACK_SECRET', env('APP_KEY')),
        'ttl' => (int) env('CONVERSE_CALLBACK_TTL', 60 * 60 * 24 * 30),
        'timeout' => (int) env('CONVERSE_CALLBACK_TIMEOUT', 10),
        'tries' => (int) env('CONVERSE_CALLBACK_TRIES', 3),
        'backoff' => [10, 60, 300],
        'allow_http' => (bool) env('CONVERSE_CALLBACK_ALLOW_HTTP', app()->environment('local', 'testing')),
        'allow_private_networks' => (bool) env('CONVERSE_CALLBACK_ALLOW_PRIVATE_NETWORKS', app()->environment('local', 'testing')),
        'queue' => [
            'connection' => env('CONVERSE_CALLBACK_QUEUE_CONNECTION', env('CONVERSE_QUEUE_CONNECTION')),
            'queue' => env('CONVERSE_CALLBACK_QUEUE', env('CONVERSE_QUEUE')),
        ],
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
        'interval' => (int) env('CONVERSE_STREAM_INTERVAL', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Attachments
    |--------------------------------------------------------------------------
    |
    | Incoming attachments are downloaded lazily, the first time your bot reads
    | their contents or forwards them to an agent. Naming a disk stores every
    | attachment there instead, while the remaining values bound downloads.
    |
    */

    'attachments' => [
        'disk' => env('CONVERSE_ATTACHMENT_DISK'),
        'directory' => env('CONVERSE_ATTACHMENT_DIRECTORY', 'converse'),
        'max_size' => (int) env('CONVERSE_ATTACHMENT_MAX_SIZE', 20 * 1024 * 1024),
        'timeout' => (int) env('CONVERSE_ATTACHMENT_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Thread Processing
    |--------------------------------------------------------------------------
    |
    | Incoming messages are grouped into debounced turns while each thread's work
    | is serialized with a cache lock. Pending approval requests will expire
    | when nobody responds to action cards before their expiration time.
    |
    */

    'processing' => [
        'concurrency' => [
            'debounce' => (int) env('CONVERSE_DEBOUNCE', 1500),
            'lock_seconds' => (int) env('CONVERSE_LOCK_SECONDS', 90),
            'wait_seconds' => (int) env('CONVERSE_LOCK_WAIT_SECONDS', 60),
        ],
        'approval_ttl' => (int) env('CONVERSE_APPROVAL_TTL', 3600),
    ],

];
