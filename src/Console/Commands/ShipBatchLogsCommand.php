<?php

namespace AdminIntelligence\LogShipper\Console\Commands;

use AdminIntelligence\LogShipper\Buffer\LogBufferInterface;
use AdminIntelligence\LogShipper\Jobs\ShipBatchJob;
use Illuminate\Console\Command;

class ShipBatchLogsCommand extends Command
{
    protected $signature = 'log-shipper:ship-batch';

    protected $description = 'Ship buffered logs in batches';

    public function handle(): void
    {
        if (!config('log-shipper.batch.enabled', false)) {
            $this->info('Batch shipping is disabled.');

            return;
        }

        // The log server accepts at most 100 entries per batch; 0 or less would never empty the buffer
        $size = (int) config('log-shipper.batch.size', ShipBatchJob::MAX_LOGS);
        $size = $size < 1 ? ShipBatchJob::MAX_LOGS : min($size, ShipBatchJob::MAX_LOGS);

        try {
            /** @var LogBufferInterface $buffer */
            $buffer = app(LogBufferInterface::class);
        } catch (\Throwable $e) {
            $this->error('Could not resolve LogBufferInterface: ' . $e->getMessage());

            return;
        }

        // Run for up to 55 seconds to avoid overlapping with the next minute's schedule
        $endTime = now()->addSeconds(55);
        $batchesProcessed = 0;

        while (now() < $endTime) {
            $batch = $buffer->popBatch($size);

            if (empty($batch)) {
                // Buffer is empty, we can stop
                break;
            }

            $batchesProcessed += $this->dispatchBatch($batch);
        }

        $this->info("Processed {$batchesProcessed} batches.");
    }

    /**
     * Dispatch the logs in as many jobs as the server limits need. They are no longer in the buffer,
     * so a failing dispatch must not stop the others.
     */
    protected function dispatchBatch(array $logs): int
    {
        $connection = config('log-shipper.queue_connection', 'default');
        $queue = config('log-shipper.queue_name', 'default');

        if ($connection === 'default') {
            $connection = config('queue.default');
        }

        $error = null;
        $batches = ShipBatchJob::split($logs);

        foreach ($batches as $batch) {
            try {
                ShipBatchJob::dispatch($batch)
                    ->onConnection($connection)
                    ->onQueue($queue);
            } catch (\Throwable $e) {
                $error = $e;

                // On a sync queue the job's own failed() already kept the logs
                if (config("queue.connections.{$connection}.driver") !== 'sync') {
                    (new ShipBatchJob($batch))->failed($e);
                }
            }
        }

        if ($error !== null) {
            throw $error;
        }

        return count($batches);
    }
}
