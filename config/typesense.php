<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Standalone Connection
    |--------------------------------------------------------------------------
    |
    | The connection used when you call the standalone client without naming
    | one. Standalone Typesense access is independent of Laravel Scout.
    |
    */

    'default' => env('TYPESENSE_CONNECTION', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | Each connection is passed to the Typesense PHP client. Any value left
    | null (and an empty `nodes`/`nearest_node`) on the `default` connection
    | falls back to `scout.typesense.client-settings`, so existing apps need
    | no new configuration. Named connections must be fully specified.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting (HTTP 429)
    |--------------------------------------------------------------------------
    |
    | Requests rejected with HTTP 429 are retried after the wait the server asks
    | for (Retry-After). If it asks for more than max_wait_seconds, the error is
    | raised at once instead of blocking the worker. Applies to the Scout client,
    | scoped searches and every standalone connection.
    |
    */

    'rate_limit' => [
        'retry' => env('TYPESENSE_RETRY_RATE_LIMITED', true),
        'max_retries' => env('TYPESENSE_RATE_LIMIT_MAX_RETRIES', 2),
        'max_wait_seconds' => env('TYPESENSE_RATE_LIMIT_MAX_WAIT_SECONDS', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Request Logging
    |--------------------------------------------------------------------------
    |
    | Logs each Typesense HTTP request (method, path, status, duration, retries)
    | to its own channel. API keys, query strings and bodies are never logged.
    | Failed requests log as warning (4xx) or error (5xx / network errors).
    |
    */

    'logging' => [
        'enabled' => env('TYPESENSE_LOG_ENABLED', false),
        'channel' => env('TYPESENSE_LOG_CHANNEL'),
        'level' => env('TYPESENSE_LOG_LEVEL', 'debug'),
        'log_requests' => env('TYPESENSE_LOG_REQUESTS', true),
        'log_errors' => env('TYPESENSE_LOG_ERRORS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Collection Handle Cache TTL
    |--------------------------------------------------------------------------
    |
    | The Scout engine remembers which collections exist for the life of the
    | PHP process. In long-running workers (queues, Octane), set a TTL in
    | seconds so a collection dropped and recreated elsewhere is looked up
    | again. Null keeps handles for the whole process.
    |
    */

    'collection_cache_ttl' => env('TYPESENSE_COLLECTION_CACHE_TTL'),

    /*
    |--------------------------------------------------------------------------
    | Search Audit Log
    |--------------------------------------------------------------------------
    |
    | Logs every Scout search (collection, q, query_by, filter_by, page,
    | found, user id, duration) to a channel. Off by default: search terms can
    | hold personal data, so match the channel's retention to your policy.
    |
    */

    'audit' => [
        'enabled' => env('TYPESENSE_AUDIT_ENABLED', false),
        'channel' => env('TYPESENSE_AUDIT_CHANNEL'),
    ],

    'connections' => [

        'default' => [
            'api_key' => env('TYPESENSE_API_KEY'),
            // Read the key from a file instead (see scout.php); `api_key` wins.
            'api_key_file' => env('TYPESENSE_API_KEY_FILE'),
            'nodes' => array_values(array_filter([
                [
                    'host' => env('TYPESENSE_HOST'),
                    'port' => env('TYPESENSE_PORT'),
                    'path' => env('TYPESENSE_PATH', ''),
                    'protocol' => env('TYPESENSE_PROTOCOL'),
                ],
            ], static fn (array $node): bool => ! empty($node['host']))),
            'nearest_node' => null,
            // Where browsers reach this cluster with a scoped key (often a CDN or
            // proxy host). Used by browserCredentials(); an empty host falls back
            // to the first node above.
            'public' => [
                'host' => env('TYPESENSE_PUBLIC_HOST'),
                'port' => env('TYPESENSE_PUBLIC_PORT'),
                'path' => env('TYPESENSE_PUBLIC_PATH', ''),
                'protocol' => env('TYPESENSE_PUBLIC_PROTOCOL'),
            ],
            // Left null by default so an unset env genuinely inherits the value
            // from scout.typesense.client-settings; set the env var to override.
            'connection_timeout_seconds' => env('TYPESENSE_CONNECTION_TIMEOUT_SECONDS'),
            'request_timeout_seconds' => env('TYPESENSE_REQUEST_TIMEOUT_SECONDS'),
            'healthcheck_interval_seconds' => env('TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS'),
            'num_retries' => env('TYPESENSE_NUM_RETRIES'),
            'retry_interval_seconds' => env('TYPESENSE_RETRY_INTERVAL_SECONDS'),
        ],

    ],
];
