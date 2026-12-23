<?php

namespace AdminIntelligence\LogShipper\Jobs\Concerns;

use AdminIntelligence\LogShipper\Logging\LogShipperHandler;
use AdminIntelligence\LogShipper\Utils\Sanitizer;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;

trait ShipsLogs
{
    /**
     * POST the data to the log server and handle its answer. $timeout includes the connection.
     */
    protected function send(array $data, int $timeout): void
    {
        $endpoint = config('log-shipper.api_endpoint');
        $apiKey = config('log-shipper.api_key');

        if (empty($apiKey) || empty($endpoint)) {
            return;
        }

        if (!$this->validateEndpoint($endpoint)) {
            $this->failed(new \RuntimeException('endpoint refused, https required in production'));

            return;
        }

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($timeout)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-Project-Key' => $apiKey,
                ])
                ->post($endpoint, $data);
        } catch (\Throwable $e) {
            $this->recordFailure($e);
            throw $e;
        }

        if ($response->successful()) {
            $this->resetCircuitBreaker();

            return;
        }

        $exception = new RequestException($response);

        // The server is up and only asks to slow down: no breaker count
        if ($response->status() === 429) {
            $delay = $this->retryAfter($response);

            // A sync job cannot be released, and a release on the last attempt would only expire
            if ($delay === null || !$this->job || $this->job instanceof SyncJob || $this->attempts() >= $this->tries()) {
                throw $exception;
            }

            $this->release($delay);

            return;
        }

        // Payload errors (413/422...) stay out of the breaker. A bad key or endpoint (401/403/404, a redirect)
        // and server errors hit every log: let it trip.
        if (!$response->clientError() || in_array($response->status(), [401, 403, 404], true)) {
            $this->recordFailure($exception);
        }

        if ($response->serverError()) {
            throw $exception;
        }

        // A rejected request stays rejected: fail at once (failed() still runs), no retry
        $this->fail($exception);
    }

    /**
     * Seconds to wait from a Retry-After header (seconds or HTTP date), 5 minutes at most.
     */
    protected function retryAfter(Response $response): ?int
    {
        $header = trim($response->header('Retry-After'));
        $seconds = ctype_digit($header) ? (int) $header : (strtotime($header) ?: 0) - time();

        return $seconds > 0 ? min($seconds, 300) : null;
    }

    /**
     * Keep a log that cannot be shipped: in fallback_channel, or in the package's own daily file when
     * none is set. The handler ships nothing written here (no loop). Never throws.
     */
    protected function writeFallback(string $level, string $message, array $context, string $reason): void
    {
        $channel = config('log-shipper.fallback_channel');

        // false switches it off; the shipper itself cannot be its own fallback
        if ($channel === false || $channel === 'log_shipper') {
            return;
        }

        try {
            $fields = (array) config('log-shipper.sanitize_fields', []);
            $context['log_shipper_failure'] = $reason;
            $context = Sanitizer::sanitize($context, $fields);
            $message = Sanitizer::sanitizeText($message, $fields);

            LogShipperHandler::withoutShipping(function () use ($channel, $level, $message, $context) {
                // Built here and not through Log: that would add shared context after sanitizing
                $logger = empty($channel)
                    ? new Logger('log-shipper', [new RotatingFileHandler(storage_path('logs/log-shipper-fallback.log'), 14)])
                    : Log::channel($channel);

                $logger->log($level, $message, $context);
            });
        } catch (\Throwable) {
            // If the fallback fails too, there is nothing left to do
        }
    }

    /**
     * Record a failure for circuit breaker tracking.
     */
    protected function recordFailure(\Throwable $e): void
    {
        if (!config('log-shipper.circuit_breaker.enabled', true)) {
            return;
        }

        try {
            $duration = config('log-shipper.circuit_breaker.duration', 300);

            // TTL on the counter: failures from an old outage expire instead of adding up forever
            Cache::add('log_shipper_failures', 0, $duration);
            $failures = Cache::increment('log_shipper_failures');
            $threshold = config('log-shipper.circuit_breaker.failure_threshold', 5);

            if ($failures >= $threshold) {
                Cache::put('log_shipper_dead_until', now()->addSeconds($duration), $duration);
            }
        } catch (\Throwable) {
            // If the cache is down, we can't record the failure.
            // But we shouldn't crash the job because of it.
        }
    }

    /**
     * Validate and sanitize the API endpoint.
     */
    protected function validateEndpoint(?string $endpoint): bool
    {
        if (empty($endpoint)) {
            return false;
        }

        // SECURITY: Enforce HTTPS in production environments
        if (config('app.env') === 'production' && !str_starts_with($endpoint, 'https://')) {
            return false;
        }

        return true;
    }

    /**
     * Reset circuit breaker on successful request.
     */
    protected function resetCircuitBreaker(): void
    {
        if (config('log-shipper.circuit_breaker.enabled', true)) {
            Cache::forget('log_shipper_failures');
        }
    }
}
