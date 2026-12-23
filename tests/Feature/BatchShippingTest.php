<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Tests\Feature;

use AdminIntelligence\LogShipper\Jobs\ShipBatchJob;
use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Logging\CreateCustomLogger;
use AdminIntelligence\LogShipper\Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery;

class BatchShippingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::set('log-shipper.batch.enabled', true);
        Config::set('log-shipper.batch.buffer_key', 'test_buffer');

        // Configure logging to use our channel
        Config::set('logging.default', 'stack');
        Config::set('logging.channels.stack', [
            'driver' => 'stack',
            'channels' => ['log_shipper'],
            'ignore_exceptions' => false,
        ]);
        Config::set('logging.channels.log_shipper', [
            'driver' => 'custom',
            'via' => CreateCustomLogger::class,
            'level' => 'debug',
        ]);
    }

    public function test_logs_are_pushed_to_redis_when_batch_enabled_with_redis_driver()
    {
        Config::set('log-shipper.batch.driver', 'redis');

        Redis::shouldReceive('connection')
            ->with('default')
            ->andReturnSelf();

        $pipe = Mockery::mock();
        $pipe->shouldReceive('rpush')
            ->once()
            ->with('test_buffer', Mockery::on(function ($arg) {
                $json = json_decode($arg, true);

                return $json['message'] === 'Test batch log';
            }));
        $pipe->shouldReceive('ltrim')->once()->with('test_buffer', -10000, -1);

        Redis::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(fn (callable $callback) => $callback($pipe));

        Log::error('Test batch log');
    }

    public function test_logs_are_pushed_to_cache_when_batch_enabled_with_cache_driver()
    {
        Config::set('log-shipper.batch.driver', 'cache');
        Config::set('log-shipper.batch.connection', 'array'); // Use array driver for testing

        // We can't easily mock Cache facade with locks in a simple way without partial mocks,
        // so we'll rely on the real array cache driver behavior.

        Log::error('Test batch log');

        $buffer = Cache::store('array')->get('test_buffer');
        $this->assertIsArray($buffer);
        $this->assertCount(1, $buffer);
        $this->assertEquals('Test batch log', $buffer[0]['message']);
    }

    public function test_command_dispatches_batch_job_redis()
    {
        Config::set('log-shipper.batch.driver', 'redis');
        Queue::fake();

        Redis::shouldReceive('connection')
            ->andReturnSelf();

        // Mock popping 2 logs then null
        Redis::shouldReceive('lpop')
            ->with('test_buffer')
            ->times(4) // Called 4 times: Log1, Log2, null (end of batch), null (end of loop)
            ->andReturn(
                json_encode(['message' => 'Log 1']),
                json_encode(['message' => 'Log 2']),
                null,
                null
            );

        $this->artisan('log-shipper:ship-batch')
            ->assertExitCode(0);

        Queue::assertPushed(ShipBatchJob::class, 1);
    }

    public function test_command_dispatches_batch_job_cache()
    {
        Config::set('log-shipper.batch.driver', 'cache');
        Config::set('log-shipper.batch.connection', 'array');
        Queue::fake();

        // Seed the cache
        Cache::store('array')->put('test_buffer', [
            ['message' => 'Log 1'],
            ['message' => 'Log 2'],
        ]);

        $this->artisan('log-shipper:ship-batch')
            ->assertExitCode(0);

        Queue::assertPushed(ShipBatchJob::class, 1);

        // Verify buffer is empty
        $this->assertEmpty(Cache::store('array')->get('test_buffer'));
    }

    public function test_command_clamps_batch_size_to_server_limit()
    {
        Config::set('log-shipper.batch.driver', 'cache');
        Config::set('log-shipper.batch.connection', 'array');
        Config::set('log-shipper.batch.size', 500);
        Queue::fake();

        Cache::store('array')->put('test_buffer', array_fill(0, 150, ['message' => 'Log']));

        $this->artisan('log-shipper:ship-batch')
            ->assertExitCode(0);

        // The server rejects batches over 100 entries with a 422
        Queue::assertPushed(ShipBatchJob::class, 2);
        Queue::assertPushed(ShipBatchJob::class, function (ShipBatchJob $job) {
            return count((new \ReflectionClass($job))->getProperty('batch')->getValue($job)) <= 100;
        });
    }

    protected function shipBuffer(array $logs, mixed $size): array
    {
        Config::set('log-shipper.batch.driver', 'cache');
        Config::set('log-shipper.batch.connection', 'array');
        Config::set('log-shipper.batch.size', $size);
        Queue::fake();
        Cache::store('array')->put('test_buffer', $logs);

        $this->artisan('log-shipper:ship-batch')->assertExitCode(0);

        return Queue::pushed(ShipBatchJob::class)
            ->map(fn ($job) => (new \ReflectionProperty($job, 'batch'))->getValue($job))
            ->all();
    }

    public function test_batches_stay_under_the_server_limits_without_loss_or_duplicates()
    {
        // 30 logs of about 1 MB (umlauts take 6 bytes in the request) and 170 small ones
        $logs = [];
        for ($i = 0; $i < 200; $i++) {
            $logs[] = ['message' => "log {$i}", 'context' => ['x' => $i < 30 ? str_repeat('ä', 170000) : 'small']];
        }

        foreach ([100, 100000, 0, -5, 'abc'] as $size) {
            $batches = $this->shipBuffer($logs, $size);

            foreach ($batches as $batch) {
                $this->assertLessThanOrEqual(100, count($batch));
                $this->assertLessThan(5000000, strlen(json_encode($batch)));
            }
            $this->assertSame(array_column($logs, 'message'), array_column(array_merge(...$batches), 'message'));
        }
    }

    public function test_a_failing_dispatch_keeps_every_popped_log()
    {
        Config::set('log-shipper.batch.driver', 'cache');
        Config::set('log-shipper.batch.connection', 'array');
        Config::set('log-shipper.fallback_channel', 'single');
        Config::set('queue.connections.missing', ['driver' => 'does-not-exist']);
        Config::set('log-shipper.queue_connection', 'missing');
        Cache::store('array')->put('test_buffer', [
            ['message' => 'a', 'level' => 'error', 'context' => ['x' => str_repeat('a', 3000000)]],
            ['message' => 'b', 'level' => 'error', 'context' => ['x' => str_repeat('b', 3000000)]],
        ]);
        $kept = [];
        Log::shouldReceive('channel')->with('single')->andReturnSelf();
        Log::shouldReceive('log')->twice()->with('error', Mockery::on(function ($message) use (&$kept) {
            $kept[] = $message;

            return true;
        }), Mockery::any());

        try {
            $this->artisan('log-shipper:ship-batch')->run();
            $this->fail('Expected the queue error');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame(['a', 'b'], array_values(array_unique($kept)));
    }

    public function test_one_log_is_never_larger_than_a_request()
    {
        Config::set('log-shipper.batch.enabled', false);
        Config::set('log-shipper.max_payload_size', 50000000);
        Queue::fake();

        Log::error('big', array_fill(0, 8, str_repeat('ä', 250000)));

        Queue::assertPushed(ShipLogJob::class, fn ($job) => strlen(json_encode((new \ReflectionProperty($job, 'payload'))->getValue($job))) < 5000000);
    }
}
