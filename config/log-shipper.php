<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enable Log Shipping
    |--------------------------------------------------------------------------
    |
    | Toggle this to false if you want the package to do absolutely nothing.
    | Which, honestly, might be for the best sometimes.
    |
    */
    'enabled' => env('LOG_SHIPPER_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Central Server Endpoint
    |--------------------------------------------------------------------------
    |
    | The URL where your logs will be sent to meet their fate.
    |
    */
    'api_endpoint' => env('LOG_SHIPPER_ENDPOINT', ''),

    /*
    |--------------------------------------------------------------------------
    | API Key (Project Identifier)
    |--------------------------------------------------------------------------
    |
    | The magic key that identifies this project. Guard it well.
    |
    */
    'api_key' => env('LOG_SHIPPER_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Queue Connection
    |--------------------------------------------------------------------------
    |
    | Which queue connection to use for shipping logs.
    | Use 'sync' if you want to feel the pain immediately.
    |
    */
    'queue_connection' => env('LOG_SHIPPER_QUEUE', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Queue Name
    |--------------------------------------------------------------------------
    |
    | The specific queue name to dispatch jobs to.
    |
    */
    'queue_name' => env('LOG_SHIPPER_QUEUE_NAME', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Job Retries & Backoff
    |--------------------------------------------------------------------------
    |
    | Configure how many times the job should be attempted and the wait time
    | between attempts.
    |
    */
    'retries' => 3,
    'backoff' => [2, 5, 10], // Seconds to wait between retries

    /*
    |--------------------------------------------------------------------------
    | Fallback Channel
    |--------------------------------------------------------------------------
    |
    | Logs that cannot be shipped are written to this local channel.
    | null uses the package's own daily file, kept for 14 days:
    | storage/logs/log-shipper-fallback-YYYY-MM-DD.log
    | Set to false (LOG_SHIPPER_FALLBACK=false) to disable fallback logging.
    |
    */
    'fallback_channel' => env('LOG_SHIPPER_FALLBACK', null),

    /*
    |--------------------------------------------------------------------------
    | Max Payload Size
    |--------------------------------------------------------------------------
    |
    | Bytes of JSON per log entry. Larger entries are sent with their context
    | replaced by a truncation marker. Values above 4900000 have no effect, the
    | log server takes at most 5 MB per request.
    |
    */
    'max_payload_size' => env('LOG_SHIPPER_MAX_PAYLOAD_SIZE', 1048576),

    /*
    |--------------------------------------------------------------------------
    | Circuit Breaker
    |--------------------------------------------------------------------------
    |
    | Prevent the application from repeatedly trying to ship logs when the
    | log server is down.
    |
    */
    'circuit_breaker' => [
        'enabled' => true,
        'failure_threshold' => 5, // Number of failures before opening the circuit
        'duration' => 300, // Seconds to keep the circuit open (5 minutes)
    ],

    /*
    |--------------------------------------------------------------------------
    | Batch Shipping
    |--------------------------------------------------------------------------
    |
    | Buffer logs and ship them in batches to reduce queue pressure.
    | Use the 'redis' driver. The 'cache' driver is for development or
    | low traffic only: it takes a lock and rewrites the whole buffer on
    | every log line. The buffer keeps at most max_buffer_size entries
    | and drops the oldest ones when full.
    |
    */
    'batch' => [
        'enabled' => env('LOG_SHIPPER_BATCH_ENABLED', false),
        'driver' => env('LOG_SHIPPER_BATCH_DRIVER', 'redis'), // 'redis' (recommended) or 'cache' (dev/low traffic only)
        'size' => env('LOG_SHIPPER_BATCH_SIZE', 100), // Number of logs to ship at once, 1-100
        'buffer_key' => env('LOG_SHIPPER_BATCH_KEY', 'log_shipper_buffer'),
        'connection' => env('LOG_SHIPPER_BATCH_CONNECTION', 'default'), // Redis connection or Cache store
        'interval' => env('LOG_SHIPPER_BATCH_INTERVAL', 1), // Minutes between batch runs
        'max_buffer_size' => env('LOG_SHIPPER_BATCH_MAX_BUFFER', 10000), // Redis driver only, oldest entries dropped beyond this
    ],

    /*
    |--------------------------------------------------------------------------
    | Fields to Sanitize
    |--------------------------------------------------------------------------
    |
    | The values of these fields will be replaced with [REDACTED] to protect
    | sensitive data. Add more as needed. The package adds further names in
    | code (see "Data Sanitization" in the README), so a published list does
    | not need them.
    |
    */
    'sanitize_fields' => [
        'password',
        'password_confirmation',
        'credit_card',
        'card_number',
        'cvv',
        'api_key',
        'secret',
        'token',
        'authorization',
        'cookie',
        'session',
        'x-xsrf-token',
        'private_key',
    ],

    /*
    |--------------------------------------------------------------------------
    | Context Data to Include
    |--------------------------------------------------------------------------
    |
    | Toggle which contextual data should be attached to each log entry.
    |
    */
    'send_context' => [
        'user_id' => true,
        'ip_address' => true,
        'user_agent' => true,
        'route_name' => true,
        'controller_action' => true,
        'request_method' => true,
        'request_url' => true,
        'app_env' => true,
        'app_debug' => true,
        'referrer' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | IP Address Obfuscation
    |--------------------------------------------------------------------------
    |
    | Obfuscate IP addresses in logs for privacy protection.
    |
    */
    'ip_obfuscation' => [
        'enabled' => env('LOG_SHIPPER_IP_OBFUSCATION_ENABLED', false),

        // 'mask' - Mask last octets (e.g., 192.168.1.100 becomes 192.168.1.0)
        // 'hash' - One-way hash for privacy while maintaining consistency
        'method' => env('LOG_SHIPPER_IP_OBFUSCATION_METHOD', 'mask'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Status Push Configuration
    |--------------------------------------------------------------------------
    |
    | Configure the automatic status pushing to your log server.
    |
    */
    'status' => [
        'enabled' => env('LOG_SHIPPER_STATUS_ENABLED', false),

        // The endpoint to send status to.
        'endpoint' => env('LOG_SHIPPER_STATUS_ENDPOINT', null),

        'interval' => env('LOG_SHIPPER_STATUS_INTERVAL', 5), // minutes

        'queue_connection' => env('LOG_SHIPPER_STATUS_QUEUE', 'default'),
        'queue_name' => env('LOG_SHIPPER_STATUS_QUEUE_NAME', 'default'),

        // Minutes the dependency_checks / security_audits results are reused
        // between pushes. A changed composer.lock / package-lock.json starts
        // fresh. 0 runs the commands on every push.
        'dependency_cache_ttl' => env('LOG_SHIPPER_DEPENDENCY_CACHE_TTL', 60),

        'metrics' => [
            'system' => true,
            'queue' => true,
            'database' => true,
            'filesize' => true,
            'foldersize' => true,
            // Optional: Node.js and npm versions (requires node/npm installed)
            'node_npm' => true,
            // Optional: Check for outdated dependencies (can be slow, ~10-30s)
            'dependency_checks' => false,
            // Optional: Security audit checks (can be slow, ~10-30s)
            'security_audits' => false,
            // Operating system identity: distribution, version, kernel, architecture.
            // Cheap - a single file read on Linux, no shell commands.
            'os' => true,
            // Host runtime details: hostname, app URL, timezone, locale,
            // web server, PHP SAPI and loaded extensions. Pure PHP.
            'host' => true,
            // Pending OS package updates via apt/dnf/yum/apk/pacman/brew.
            // Shells out, so it stays opt-in.
            'system_updates' => false,
        ],

        /*
        |----------------------------------------------------------------------
        | Pending Update Scanning
        |----------------------------------------------------------------------
        |
        | Applies when the 'system_updates' metric is enabled. The scan is
        | strictly read-only: it reads whatever package metadata the host
        | already has. It never refreshes metadata, never touches the network
        | and never needs root, so counts are only as fresh as the host's last
        | `apt-get update` (reported back as 'last_refresh').
        |
        */
        'updates' => [
            // Send the names/versions of upgradable packages, not just counts.
            // Disable if you would rather not tell the log server which
            // software this host has installed.
            'include_packages' => true,

            // Cap on how many packages are listed. The full count is still
            // reported in 'total_count' and 'truncated' flags the cut.
            'max_packages' => 50,

            // Seconds any single package manager command may take.
            'timeout' => 15,
        ],

        'monitored_disk_path' => env('LOG_SHIPPER_DISK_PATH', '/'),

        'monitored_files' => [
            storage_path('logs/laravel.log'),
        ],

        'monitored_folders' => [
            // storage_path('app/uploads'),
            // storage_path('framework/cache'),
        ],
    ],
];
