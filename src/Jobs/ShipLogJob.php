<?php

namespace AdminIntelligence\LogShipper\Jobs;

use AdminIntelligence\LogShipper\Jobs\Concerns\ShipsLogs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ShipLogJob implements ShouldQueue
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
     * The job may be attempted for up to 15 seconds.
     */
    public int $timeout = 15;

    /**
     * HTTP request timeout in seconds, connection included.
     * Short, because on a sync queue the host app's request waits for it.
     */
    protected int $httpTimeout = 3;

    public function __construct(
        protected array $payload
    ) {}

    public function handle(): void
    {
        $this->send($this->payload, $this->httpTimeout);
    }

    /**
     * Handle a job failure: keep the log in the fallback channel.
     */
    public function failed(?\Throwable $exception): void
    {
        ['level' => $level, 'message' => $message, 'context' => $context] = $this->payload + ['level' => null, 'message' => null, 'context' => null];

        $this->writeFallback(
            is_string($level) ? $level : 'error',
            is_string($message) ? $message : 'Unknown error',
            [...(is_array($context) ? $context : []), 'original_payload' => $this->payload],
            $exception?->getMessage() ?? 'job failed'
        );
    }
}
