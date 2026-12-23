<?php

namespace AdminIntelligence\LogShipper\Jobs;

use AdminIntelligence\LogShipper\Jobs\Concerns\ShipsLogs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ShipBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ShipsLogs;

    /**
     * The number of times the job may be attempted.
     */
    public function tries(): int
    {
        $tries = config('log-shipper.retries');

        return $tries ? (int) $tries : 3;
    }

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        $backoff = config('log-shipper.backoff');

        return is_array($backoff) ? $backoff : [2, 5, 10];
    }

    /**
     * The job may be attempted for up to 30 seconds (longer for batches).
     */
    public int $timeout = 30;

    /**
     * HTTP request timeout in seconds.
     */
    protected int $httpTimeout = 20;

    /**
     * The log server takes at most 100 logs and 5 MB per request; the margin covers encoding differences.
     */
    public const MAX_LOGS = 100;

    public const MAX_BYTES = 4900000;

    public function __construct(
        protected array $batch
    ) {}

    /**
     * Split logs, in order, into batches the log server accepts.
     *
     * @return array<int, array>
     */
    public static function split(array $logs): array
    {
        $batches = [];
        $count = self::MAX_LOGS;
        $bytes = 0;

        foreach ($logs as $log) {
            // Encoded the way the HTTP client does it, plus the comma
            $size = strlen(json_encode($log, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '') + 1;

            if ($count >= self::MAX_LOGS || $bytes + $size > self::MAX_BYTES) {
                $batches[] = [];
                $count = $bytes = 0;
            }

            $batches[array_key_last($batches)][] = $log;
            $count++;
            $bytes += $size;
        }

        return $batches;
    }

    public function handle(): void
    {
        $this->send($this->batch, $this->httpTimeout);
    }

    /**
     * Handle a job failure: keep every log of the batch in the fallback channel.
     */
    public function failed(?\Throwable $exception): void
    {
        foreach ($this->batch as $payload) {
            // One bad entry must not cost the rest of the batch
            (new ShipLogJob(is_array($payload) ? $payload : []))->failed($exception ?? new \RuntimeException('batch failed'));
        }
    }
}
