# Laravel Log Shipper

[![Tests](https://github.com/ADMIN-INTELLIGENCE-GmbH/laravel-log-shipper/actions/workflows/tests.yml/badge.svg)](https://github.com/ADMIN-INTELLIGENCE-GmbH/laravel-log-shipper/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/adminintelligence/laravel-log-shipper.svg)](https://packagist.org/packages/adminintelligence/laravel-log-shipper)
[![License](https://img.shields.io/packagist/l/adminintelligence/laravel-log-shipper.svg)](https://packagist.org/packages/adminintelligence/laravel-log-shipper)

A Laravel package that ships your application logs to a central server.

## Companion Service: Logger

This package is designed to work with [**Logger**](https://github.com/ADMIN-INTELLIGENCE-GmbH/logger) — a centralized log aggregation service built with Laravel.

**Logger provides:**
- **Web Dashboard** — Search, filter, and browse logs with pagination
- **Multi-Project Support** — Manage logs from multiple applications with isolated project keys
- **Failing Controllers Report** — Identify error hotspots by controller
- **Retention Policies** — Configurable per-project log retention (7, 14, 30, 90 days, or infinite)
- **Webhook Notifications** — Slack/Discord/Mattermost-compatible alerts for errors and critical events
- **Dark Mode** — Full dark theme support

> **Note:** You can also use this package with any HTTP endpoint that accepts JSON log payloads.

## Requirements

- PHP 8.2 or higher
- Laravel 12 or 13
- A queue driver (recommended: Redis, database, or SQS)

## Installation

```bash
composer require adminintelligence/laravel-log-shipper
```

Upgrading from `1.4.x` to `1.5.0` adds the optional `os`, `host` and `updates` status blocks. See [Upgrading Configuration](#upgrading-configuration) — existing published config files need the new keys added before those metrics are collected.

## Configuration

Publish the configuration file:

```bash
php artisan vendor:publish --tag=log-shipper-config
```

Add the following to your `.env` file:

```
LOG_SHIPPER_ENABLED=true
LOG_SHIPPER_ENDPOINT=https://your-log-server.com/api/ingest
LOG_SHIPPER_KEY=your-project-api-key
LOG_SHIPPER_QUEUE=redis
LOG_SHIPPER_QUEUE_NAME=logs
```

### Upgrading Configuration

If you're upgrading from a previous version and want to use the new features (IP obfuscation, enhanced status metrics, etc.), republish the configuration file:

```bash
php artisan vendor:publish --tag=log-shipper-config --force
```

> **⚠️ Warning:** This will overwrite your existing `config/log-shipper.php` file. Make sure to back up any custom configurations first, or manually merge the new options from the [published config](https://github.com/ADMIN-INTELLIGENCE-GmbH/laravel-log-shipper/blob/main/config/log-shipper.php).

> **Note for `1.5.0`:** the new `os`, `host` and `system_updates` metrics only apply if their config keys are present. Laravel merges package config at the top level only, so a published `config/log-shipper.php` replaces the entire `status` array and never receives the new keys — the metrics stay off until you add them or republish with `--force`. Installs that never published the config get `os` and `host` on by default; `system_updates` stays opt-in everywhere.

> **Note for the next release:** the code fallbacks now match the shipped config. A published config that lacks a nested key gets the shipped default, so `os`, `host`, `node_npm` and the circuit breaker switch on unless your config sets them to `false`. `dependency_checks` and `security_audits` now default to `false`.

**New configuration options in recent versions:**
- `ip_obfuscation` - Privacy-compliant IP address obfuscation
- `max_payload_size` - Payload size limiting for security
- `batch.max_buffer_size` - Cap on the Redis batch buffer
- `status.metrics.foldersize` - Folder size monitoring
- `status.metrics.node_npm` - Node.js and npm version detection
- `status.metrics.dependency_checks` - Outdated package detection
- `status.metrics.security_audits` - Security vulnerability scanning
- `status.dependency_cache_ttl` - Minutes the dependency/audit results are reused between pushes (default 60, `0` = every push)
- `status.monitored_folders` - Folders to monitor for size metrics
- `status.metrics.os` - Operating system identity (distribution, version, kernel, architecture)
- `status.metrics.host` - Host runtime details (hostname, timezone, PHP SAPI, extensions)
- `status.metrics.system_updates` - Pending OS package updates and pending-reboot state
- `status.updates` - Package list size and timeout for the update scan

## Usage

Add the log shipper channel to your `config/logging.php`:

```php
'channels' => [
    'stack' => [
        'driver' => 'stack',
        'channels' => ['daily', 'log_shipper'],
        'ignore_exceptions' => false,
    ],

    'log_shipper' => [
        'driver' => 'custom',
        'via' => \AdminIntelligence\LogShipper\Logging\CreateCustomLogger::class,
        'level' => 'error', // Only ship errors and above
    ],
    
    // ... other channels
],
```

Now any log at the configured level or above will be shipped to your central server:

```php
Log::error('Something went wrong', ['order_id' => 123]);
```

## Configuration Options

| Option | Description | Default |
|--------|-------------|---------|
| `enabled` | Enable/disable log shipping | `true` |
| `api_endpoint` | The URL of your log server | - |
| `api_key` | Your project's API key | - |
| `queue_connection` | Queue connection to use | `default` |
| `queue_name` | Queue name for log jobs | `default` |
| `retries` | Number of attempts before failing | `3` |
| `backoff` | Wait time between retries (seconds) | `[2, 5, 10]` |
| `circuit_breaker` | Circuit breaker configuration | `enabled` |
| `fallback_channel` | Local channel for logs that cannot be shipped; `null` = the package's own daily file, `false` = off | `null` |
| `ip_obfuscation` | IP address obfuscation settings | `disabled` |
| `max_payload_size` | Max payload size in bytes (at most 4900000) | `1048576` |
| `sanitize_fields` | Fields to redact from logs | See config |
| `send_context` | Context data to include | See config |

## Log Payload

When a log event is shipped, the following data is sent:

### Core Log Data (Always Sent)

| Field | Type | Description |
|-------|------|-------------|
| `level` | string | Log level (error, warning, info, debug, etc.) |
| `message` | string | The log message |
| `context` | array | Any context array passed to the log call. Objects are sent as described in [Data Sanitization](#data-sanitization). Exceptions are sent with a stack trace (max 50 frames, no call arguments, up to 3 previous exceptions); their frames are also sent as `context.trace` for the log server |
| `datetime` | string | Timestamp in UTC, `Y-m-d\TH:i:s.uP` format (ISO 8601 with offset) |
| `channel` | string | The logging channel name |
| `extra` | array | Additional Monolog processor data |

### Optional Context Data

These fields can be toggled via the `send_context` configuration:

| Field | Type | Default | Description |
|-------|------|---------|-------------|
| `user_id` | int\|null | enabled | Authenticated user's ID |
| `ip_address` | string\|null | enabled | Client IP address |
| `user_agent` | string\|null | enabled | Browser/client user agent string |
| `request_method` | string\|null | enabled | HTTP method (GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS); other methods are sent as null |
| `request_url` | string\|null | enabled | Full request URL including query string |
| `route_name` | string\|null | enabled | Laravel route name |
| `controller_action` | string\|null | enabled | Controller and action handling the request |
| `app_env` | string\|null | enabled | Application environment (local, staging, production) |
| `app_debug` | bool\|null | enabled | Whether debug mode is enabled |
| `referrer` | string\|null | enabled | HTTP Referer header |

To disable specific context fields, update your `config/log-shipper.php`:

```php
'send_context' => [
    'user_id' => true,
    'ip_address' => true,
    'user_agent' => false, // disabled
    // ...
],
```

### Example Log Payload

Here is an example of the JSON payload sent for a log event:

```json
{
    "level": "error",
    "message": "Order processing failed",
    "context": {
        "order_id": 12345,
        "reason": "Payment declined"
    },
    "datetime": "2025-12-11T14:30:45.123456+00:00",
    "channel": "local",
    "extra": {},
    "user_id": "1",
    "ip_address": "127.0.0.1",
    "user_agent": "Mozilla/5.0...",
    "request_method": "POST",
    "request_url": "https://api.example.com/orders",
    "route_name": "orders.store",
    "controller_action": "App\\Http\\Controllers\\OrderController@store",
    "app_env": "production",
    "app_debug": false
}
```

## Status Monitoring

The package can automatically push system health metrics to your log server on a configurable interval. This helps you monitor the health of your application instances.

### Enable Status Push

Add the following to your `.env` file:

```env
LOG_SHIPPER_STATUS_ENABLED=true
LOG_SHIPPER_STATUS_ENDPOINT=https://your-log-server.com/api/stats
LOG_SHIPPER_STATUS_INTERVAL=5 # minutes (default: 5)
LOG_SHIPPER_DEPENDENCY_CACHE_TTL=60 # minutes dependency/audit results are reused (default: 60, 0 = every push)
```

You can also configure the disk path to monitor:

```env
LOG_SHIPPER_DISK_PATH=/
```

#### Interval Configuration

The `LOG_SHIPPER_STATUS_INTERVAL` setting supports flexible scheduling:

| Interval | Behavior | Example |
|----------|----------|---------|
| 1-59 | Every N minutes | `5` = Every 5 minutes |
| 60-1439 | Every N hours | `120` = Every 2 hours, `180` = Every 3 hours |
| 1440+ | Daily | `1440` = Daily at midnight |

The scheduler automatically selects the appropriate cron expression based on your interval value.

### Collected Metrics

> **Note:** Status pushing relies on Laravel's scheduler. Ensure you have the scheduler running:
> `* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1`

### Example Status Payload

Here is an example of the JSON payload sent for a status update:

```json
{
    "timestamp": "2025-12-18T16:53:12+00:00",
    "app_name": "ticket",
    "app_env": "local",
    "app_debug": true,
    "instance_id": "Boxxy",
    "log_shipper_version": "1.4.1",
    "system": {
        "memory_usage": 33554432,
        "memory_peak": 33554432,
        "server_memory": {
            "total": 26841100288,
            "free": 23864168448,
            "used": 2976931840,
            "percent_used": 11.09
        },
        "cpu_usage": 0.18,
        "php_version": "8.4.15",
        "laravel_version": "12.42.0",
        "uptime": 25162,
        "disk_space": {
            "total": 269490393088,
            "free": 239698132992,
            "used": 29792260096,
            "percent_used": 11.06,
            "disks": [
                {
                    "path": "/",
                    "total": 269490393088,
                    "free": 239698132992,
                    "used": 29792260096,
                    "percent_used": 11.06
                },
                {
                    "path": "/boot/efi",
                    "total": 536870912,
                    "free": 499122176,
                    "used": 37748736,
                    "percent_used": 7.03
                }
            ]
        },
        "node_version": "v24.11.1",
        "npm_version": "11.6.2",
        "composer_outdated": 6,
        "npm_outdated": 9,
        "composer_audit": 0,
        "npm_audit": 0
    },
    "queue": {
        "error": "Could not fetch queue metrics"
    },
    "database": {
        "status": "connected",
        "latency_ms": 8.51
    },
    "filesize": [],
    "foldersize": {
        "upload": -1,
        "cache": 523732,
        "email-assets": -1
    },
    "os": {
        "family": "Linux",
        "name": "Ubuntu 24.04.1 LTS",
        "version": "24.04",
        "distro_id": "ubuntu",
        "kernel": "6.8.0-51-generic",
        "architecture": "x86_64"
    },
    "host": {
        "hostname": "web-01",
        "app_url": "https://app.example.com",
        "timezone": "UTC",
        "locale": "en",
        "server_software": "nginx/1.24.0",
        "php_sapi": "fpm-fcgi",
        "php_extensions": ["curl", "json", "mbstring", "pdo_mysql", "redis"]
    },
    "updates": {
        "manager": "apt",
        "supported": true,
        "total_count": 12,
        "security_count": 3,
        "packages": [
            {
                "name": "openssl",
                "current_version": "3.0.13-0ubuntu3.4",
                "available_version": "3.0.13-0ubuntu3.5",
                "security": true
            }
        ],
        "truncated": false,
        "reboot_required": true,
        "last_refresh": "2026-07-28T04:12:03+00:00",
        "error": null
    }
}
```

### System Metrics Details

The status payload includes the following system metrics:

#### Core Status Data
| Field | Type | Description |
|-------|------|-------------|
| `timestamp` | string | ISO-8601 timestamp of the report |
| `app_name` | string | Application name from `config('app.name')` |
| `app_env` | string | Application environment (local, production, etc.) |
| `app_debug` | bool | Whether debug mode is enabled |
| `instance_id` | string | Hostname of the server |
| `log_shipper_version` | string | Version of the log shipper package |

#### System Object
| Field | Type | Description |
|-------|------|-------------|
| `memory_usage` | int | Current memory usage of the PHP process (bytes) |
| `memory_peak` | int | Peak memory usage of the PHP process (bytes) |
| `server_memory` | object | Server-level RAM metrics (see below) |
| `cpu_usage` | float\|null | CPU usage percentage or load average |
| `php_version` | string | PHP version |
| `laravel_version` | string | Laravel framework version |
| `uptime` | int\|null | System uptime in seconds (null if unavailable) |
| `disk_space` | object | Primary disk metrics + `disks` array of all mounted filesystems |
| `node_version` | string\|null | Node.js version (if enabled) |
| `npm_version` | string\|null | npm version (if enabled) |
| `composer_outdated` | int\|null | Count of outdated Composer packages (if enabled), null when the check could not run |
| `npm_outdated` | int\|null | Count of outdated npm packages (if enabled), null when the check could not run |
| `composer_audit` | int\|null | Count of Composer security advisories (if enabled), null when the check could not run |
| `npm_audit` | int\|null | Count of npm security vulnerabilities (if enabled), null when the check could not run |

#### Server Memory Object
| Field | Type | Description |
|-------|------|-------------|
| `total` | int\|null | Total system RAM (bytes) |
| `free` | int\|null | Available system RAM (bytes) |
| `used` | int\|null | Used system RAM (bytes) |
| `percent_used` | float\|null | Percentage of RAM in use |

> **Note on macOS:** The `percent_used` includes filesystem cache. This is normal macOS behavior and does not indicate memory pressure.

#### Disk Space Object
| Field | Type | Description |
|-------|------|-------------|
| `total` | int\|null | Total size of the primary disk (bytes) |
| `free` | int\|null | Free space on the primary disk (bytes) |
| `used` | int\|null | Used space on the primary disk (bytes) |
| `percent_used` | float\|null | Percentage of primary disk in use |
| `disks` | array | One entry per mounted filesystem (see below) |

Each entry in `disks` contains:
| Field | Type | Description |
|-------|------|-------------|
| `path` | string | Mount point (e.g. `/`, `/boot/efi`, `C:`) |
| `total` | float | Total size of the filesystem (bytes) |
| `free` | float | Free space on the filesystem (bytes) |
| `used` | float | Used space on the filesystem (bytes) |
| `percent_used` | float | Percentage of the filesystem in use |

#### OS Object

Sent when `status.metrics.os` is enabled. On Linux this is a single read of `/etc/os-release` — no shell commands.

| Field | Type | Description |
|-------|------|-------------|
| `family` | string | `Linux`, `Darwin`, `Windows` or `BSD` |
| `name` | string\|null | Distribution name (`PRETTY_NAME`, falling back to `NAME` + `VERSION`); `sw_vers -productName` on macOS |
| `version` | string\|null | `VERSION_ID` (falling back to `VERSION`); `sw_vers -productVersion` on macOS |
| `distro_id` | string\|null | Machine-readable distribution id (`ubuntu`, `debian`, `almalinux`, `macos`, `windows`) |
| `kernel` | string\|null | Kernel release (`php_uname('r')`) |
| `architecture` | string\|null | CPU architecture (`x86_64`, `arm64`, …) |

Unknown fields are `null` rather than missing, so the key set is identical on every platform.

#### Host Object

Sent when `status.metrics.host` is enabled. Pure PHP — no shell commands and no DNS lookups.

| Field | Type | Description |
|-------|------|-------------|
| `hostname` | string\|null | `gethostname()` |
| `app_url` | string\|null | `config('app.url')` |
| `timezone` | string\|null | `config('app.timezone')`, falling back to the runtime default |
| `locale` | string\|null | Active application locale |
| `server_software` | string\|null | `$_SERVER['SERVER_SOFTWARE']`; `null` when the status job runs from CLI or a queue worker |
| `php_sapi` | string | `PHP_SAPI` (`fpm-fcgi`, `cli`, …) |
| `php_extensions` | array | Loaded extension names, sorted |

#### Updates Object

Sent when `status.metrics.system_updates` is enabled. Supports apt, dnf, yum, apk, pacman and Homebrew; the first package manager found on `PATH` wins, in that order.

| Field | Type | Description |
|-------|------|-------------|
| `manager` | string\|null | Detected package manager, or `null` when none is available |
| `supported` | bool | Whether a supported package manager was found on this host. `true` does not mean the scan succeeded — a detected manager that fails still reports `true` with a null `total_count` and a populated `error` |
| `total_count` | int\|null | Pending updates; `null` when the check failed |
| `security_count` | int\|null | Pending security updates; `null` where the package manager cannot distinguish them (apk, pacman, brew) |
| `packages` | array | Upgradable packages — `name`, `current_version`, `available_version`, `security` |
| `truncated` | bool | `true` when `packages` was cut at `updates.max_packages` |
| `reboot_required` | bool\|null | `/var/run/reboot-required` on Debian/Ubuntu, `needs-restarting -r` on RHEL; `null` when unknowable |
| `last_refresh` | string\|null | When the host last refreshed its package metadata |
| `error` | string\|null | Why the check failed, when it did |

> **⚠️ Read-only by design:** the scan reads whatever package metadata the host already has. It never runs `apt-get update`, never touches the network and never needs root — so counts are only as fresh as the host's last metadata refresh. That is what `last_refresh` is for: if it is old (or `null`), treat the counts as stale. Keep refreshing metadata to the host's own cron/unattended-upgrades setup.

> **Note:** `packages` tells your log server which software versions this host runs. Set `updates.include_packages` to `false` to send counts only.

#### Queue Object
- **Size**: Queue jobs count (excluding the status job itself)
- **Connection**: Active queue connection

#### Database Object
- **Status**: Connection status (`connected` or `disconnected`)
- **Latency**: Query latency in milliseconds

#### Filesize Object
- **Files**: Sizes of specific monitored files (configurable)

#### Foldersize Object
- **Folders**: Total sizes of specific monitored folders, including all nested files (configurable)

To configure which metrics are sent or to monitor specific files/folders, publish the config and update the `status` section:

```php
'status' => [
    'metrics' => [
        'system' => true,
        'queue' => true,
        'database' => true,
        'filesize' => true,
        'foldersize' => true,
        
        // Node.js and npm versions (enabled by default, two cheap version commands)
        'node_npm' => true,

        // Optional expensive metrics (disabled by default)
        'dependency_checks' => false,     // Outdated package counts
        'security_audits' => false,       // Security vulnerability counts

        // Host and OS reporting
        'os' => true,                     // Distribution, version, kernel, architecture
        'host' => true,                   // Hostname, timezone, PHP SAPI, extensions
        'system_updates' => false,        // Pending OS package updates
    ],

    // Applies when 'system_updates' is enabled
    'updates' => [
        'include_packages' => true,       // Send package names, not just counts
        'max_packages' => 50,             // Cap on the listed packages
        'timeout' => 15,                  // Seconds per package manager command
    ],

    'monitored_files' => [
        storage_path('logs/laravel.log'),
        storage_path('logs/worker.log'),
    ],
    
    'monitored_folders' => [
        storage_path('logs'),
        storage_path('app/cache'),
    ],
],
```

> **Performance Note:** The optional metrics (`dependency_checks`, `security_audits`, `system_updates`) can be slow as they execute shell commands. Enable these only if you need them and have increased the job timeout accordingly (default: 120 seconds). The `dependency_checks` and `security_audits` results are cached for `status.dependency_cache_ttl` minutes (default 60), so only one push per hour pays for them, or the first push after the lock file changes. `os` and `host` are cheap — a file read and pure PHP respectively.

> **Note:** Status pushing relies on Laravel's scheduler. Ensure you have the scheduler running:
> `* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1`

## Data Sanitization

The package automatically redacts sensitive fields from your logs. The following field patterns are redacted by default:

| Field Pattern | Examples |
|---------------|----------|
| `password` | password, user_password, password_hash |
| `password_confirmation` | password_confirmation |
| `credit_card` | credit_card, credit_card_number |
| `card_number` | card_number |
| `cvv` | cvv, card_cvv |
| `api_key` | api_key, stripe_api_key, apiKey, x-api-key |
| `secret` | secret, client_secret |
| `token` | token, access_token, refreshToken |
| `authorization` | authorization |
| `cookie` | cookie, set_cookie |
| `session` | session, session_id |
| `x-xsrf-token` | x-xsrf-token, X-XSRF-TOKEN |
| `private_key` | private_key, privateKey |

These names are built in and always apply, also when a published config has a shorter `sanitize_fields` list: `cookie`, `session`, `xsrf`, `csrf`, `private_key`, `signature`, `passwd`, `pwd`, `passphrase`, `passcode`, `otp`, `jwt`, `recovery_code`, `access_key`, `app_key`, `encryption_key`, `access_token`, `refresh_token`. `auth`, `pass` and `pin` only count as the whole field name. `key`, `code`, `status_code` and similar fields are not redacted.

Array keys are matched by name. A list value is not a field name: `['fields' => ['password', 'token']]` ships as-is. Nested arrays inside a list are still sanitized, so `['changes' => [['user' => 'alice', 'password' => 'x']]]` redacts the password.

Field names match as whole words in any key style (camelCase, snake_case, kebab-case), so `apiKey`, `x-api-key` and `API_KEY` all match `api_key`, while `secretary` does not match `secret`. A sensitive key holding an array (e.g. request headers) is redacted whole.

### Text

Every string (message, exception messages, context, extra, URLs) is checked for known patterns:

- `Bearer` and `Basic` tokens, and `Authorization`, `Cookie`, `Set-Cookie` and `X-Api-Key` lines
- `name=value`, `name: value` and `'name' => 'value'` with a sensitive name
- sensitive query and fragment parameters of any URL (`?token=[REDACTED]&page=2`), including `signature` and `key`
- `user:password@` in URLs and the token in password reset paths
- JSON strings: redacted by field name, still sent as a string

Random-looking strings such as hashes and UUIDs are kept. A secret in free text without a name next to it is not recognised.

### Objects

- **Models** are sent as their stored attributes and already loaded relations, without `$hidden`. Accessors and casts do not run.
- **Collections, `Arrayable` and `JsonSerializable` objects** are converted to fields, then redacted by name.
- **Request objects** are sent as method, URL and input. Headers, cookies, the raw body and files are left out.

Converting runs no database queries. It stops at 20 levels and 10000 items; an object that fails to convert is sent as `[OBJECT: class]`.

### Database errors

Query exceptions are sent with the SQL and its `?` placeholders. The bound values are not sent, and values quoted by the database driver are masked; table, column and key names and the SQLSTATE stay. If only the text of such an error is logged, without the exception, the SQL is cut after its first words.

### Own fields

Add additional fields to sanitize in the config file:

```php
'sanitize_fields' => [
    'password',
    'credit_card',
    'cookie',
    'session',
    'x-xsrf-token',
    'private_key',
    'ssn', // add your own
    // ...
],
```

## IP Address Obfuscation

For privacy compliance (GDPR, CCPA), you can enable IP address obfuscation to anonymize client IP addresses before they are logged.

### Enable IP Obfuscation

Add the following to your `.env` file:

```env
LOG_SHIPPER_IP_OBFUSCATION_ENABLED=true
LOG_SHIPPER_IP_OBFUSCATION_METHOD=mask # or 'hash'
```

### Obfuscation Methods

#### Mask (Default)
Zeroes out the last octet of IPv4 addresses and the last 64 bits of IPv6 addresses:

- **IPv4:** `192.168.1.100` → `192.168.1.0`
- **IPv6:** `2001:db8:85a3::8a2e:370:7334` → `2001:db8:85a3::`

This method preserves geographic information while protecting individual privacy.

#### Hash
Generates a one-way hash of the IP address:

- **IPv4:** `192.168.1.100` → `ip_a3f5c8e91d2b4f67`
- **IPv6:** `2001:db8:85a3::8a2e:370:7334` → `ip_b9e4d1c72a8f3e56`

This method provides maximum privacy while maintaining consistency (the same IP always produces the same hash).

### Configuration

```php
// config/log-shipper.php
'ip_obfuscation' => [
    'enabled' => env('LOG_SHIPPER_IP_OBFUSCATION_ENABLED', false),
    'method' => env('LOG_SHIPPER_IP_OBFUSCATION_METHOD', 'mask'), // 'mask' or 'hash'
],
```

## Security Features

### HTTPS Enforcement

In production environments, the package **automatically enforces HTTPS** for the API endpoint. HTTP endpoints will be rejected to prevent credential leaks.

```env
# Accepted in production
LOG_SHIPPER_ENDPOINT=https://secure.example.com/api/ingest

# Rejected in production (only allowed in local/staging/testing)
LOG_SHIPPER_ENDPOINT=http://insecure.example.com/api/ingest
```

The same rule covers the status endpoint (`LOG_SHIPPER_STATUS_ENDPOINT` or the `/stats` URL derived from `LOG_SHIPPER_ENDPOINT`). A refused status push writes a local warning instead of sending.

### Payload Size Limits

To prevent denial-of-service attacks via oversized log payloads, the package limits the maximum payload size:

```php
// config/log-shipper.php
'max_payload_size' => env('LOG_SHIPPER_MAX_PAYLOAD_SIZE', 1048576), // 1MB default
```

If a payload exceeds this limit, its `context` is replaced by `{"_truncated": true, "_original_size": <bytes>}`, a large `extra` by `{"_truncated": true}`, and the payload carries top-level `_truncated` / `_original_size` markers.

## Sync Mode

By default, logs are shipped via queued jobs for better performance. If you prefer synchronous shipping (useful for debugging or simple setups), set:

```env
LOG_SHIPPER_QUEUE=sync
```

`LOG_SHIPPER_QUEUE=default` follows the app's `QUEUE_CONNECTION`, so an app running on `sync` ships every log inline in the request. Set `LOG_SHIPPER_QUEUE` explicitly (e.g. `redis`) to avoid that.

> **Note:** Sync mode will block your application until the HTTP request completes. Use queued mode in production for better performance.

## Batch Shipping

For high-traffic applications, dispatching a job for every log event can create significant queue pressure. You can enable batch shipping to buffer logs in Redis and ship them in chunks.

### Enable Batch Shipping

Add the following to your `.env` file:

```env
LOG_SHIPPER_BATCH_ENABLED=true
LOG_SHIPPER_BATCH_SIZE=100 # Values above 100 are clamped to 100 (server limit)
LOG_SHIPPER_BATCH_INTERVAL=1 # Run every minute
LOG_SHIPPER_BATCH_MAX_BUFFER=10000 # Max buffered logs; oldest are dropped when full
```

### Requirements

- Redis connection (configured in `config/database.php`)
- `LOG_SHIPPER_BATCH_DRIVER=cache` exists for development or low traffic only: it locks and rewrites the whole buffer on every log line, and is capped at 1000 entries.
- Laravel Scheduler running

### How it Works

1. Logs are pushed to a Redis list (`log_shipper_buffer`) instead of dispatching a job immediately. The list is capped at `LOG_SHIPPER_BATCH_MAX_BUFFER` entries; if the scheduler falls behind, the oldest are dropped.
2. A scheduled command (`log-shipper:ship-batch`) runs every minute.
3. The command pops logs in batches (default: 100) and dispatches a job per batch. A batch over 5 MB is split into several jobs.
4. The job ships the batch to the log server in a single HTTP request.

## Reliability & Fault Tolerance

This package includes built-in mechanisms to ensure your application remains stable even if the log server is down.

### Retries & Backoff

If the log server returns a 5xx or 429 error or is unreachable, the job will automatically retry based on your configuration. After a 429 the job waits as long as the `Retry-After` header asks, 5 minutes at most. Any other 4xx and any redirect fails the job at once without retries and goes to the fallback channel: 401, 403, 404 (wrong key or endpoint) and redirects count toward the circuit breaker, 413 and 422 (payload rejected) do not. Redirects are never followed, so set the final URL as endpoint.

A single log waits at most 3 seconds for the server, a batch 20 seconds.

```php
// config/log-shipper.php
'retries' => 3,
'backoff' => [2, 5, 10], // Wait 2s, then 5s, then 10s
```

### Circuit Breaker

To prevent your queue from being flooded with failing jobs during an outage, the Circuit Breaker will temporarily stop dispatching new log jobs.

```php
// config/log-shipper.php
'circuit_breaker' => [
    'enabled' => true,
    'failure_threshold' => 5, // Open circuit after 5 failures within `duration` seconds
    'duration' => 300, // Keep circuit open for 5 minutes
],
```

Failed HTTP requests, an unreachable queue and a failing batch buffer all count as failures; a 429 does not. When the circuit is open, logs are written to the fallback channel instead of being shipped, to protect your application's performance.

## Fallback Channel

Logs that cannot be shipped (retries exhausted, rejected by the server, circuit breaker open, queue unreachable) are written to a local file, sanitized: `storage/logs/log-shipper-fallback-YYYY-MM-DD.log`. Files are kept for 14 days. No channel has to be defined for this, and a published config with `'fallback_channel' => null` uses it too.

To use one of your own channels instead:

```env
LOG_SHIPPER_FALLBACK=daily
```

To switch the fallback off, so that these logs are dropped:

```env
LOG_SHIPPER_FALLBACK=false
```

When a failure occurs, the original log payload will be written to the fallback, along with failure details in the context.

> **Important:** Do not set the fallback channel to `log_shipper` itself: nothing is written then. A stack that contains `log_shipper` works, the shipper skips fallback entries.

## Changelog

Please see [CHANGELOG.md](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING.md](CONTRIBUTING.md) for details.

## Security

If you discover a security vulnerability, please see [SECURITY.md](SECURITY.md) for reporting instructions.

## License

The MIT License (MIT). Please see [LICENSE](LICENSE) for more information.
