<?php

namespace AdminIntelligence\LogShipper\Tests\Unit;

use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Logging\LogShipperHandler;
use AdminIntelligence\LogShipper\Tests\TestCase;
use DateTimeImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Queue;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;

class InfiniteLoopPreventionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    #[Test]
    public function it_ships_logs_with_a_log_shipper_failure_context_key()
    {
        config(['log-shipper.enabled' => true]);

        $handler = new LogShipperHandler(Level::Error);

        // Context keys can come from user input
        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test-channel',
            level: Level::Error,
            message: 'Something went wrong',
            context: ['log_shipper_failure' => 'Connection refused'],
            extra: [],
        );

        $handler->handle($record);

        Queue::assertPushed(ShipLogJob::class);
    }

    #[Test]
    public function it_ignores_expired_job_exceptions_of_the_package()
    {
        config(['log-shipper.enabled' => true]);

        $handler = new LogShipperHandler(Level::Error);

        // What the queue worker reports for a job that ran out of attempts: no job code in the trace
        $job = \Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn(ShipLogJob::class);
        $exception = MaxAttemptsExceededException::forJob($job);

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test-channel',
            level: Level::Error,
            message: $exception->getMessage(),
            context: ['exception' => $exception],
            extra: [],
        );

        $handler->handle($record);

        // Should NOT push a new job
        Queue::assertNotPushed(ShipLogJob::class);
    }

    #[Test]
    public function it_processes_normal_logs()
    {
        config(['log-shipper.enabled' => true]);

        $handler = new LogShipperHandler(Level::Error);

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test-channel',
            level: Level::Error,
            message: 'Normal error',
            context: ['user_id' => 1],
            extra: [],
        );

        $handler->handle($record);

        // Should push a new job
        Queue::assertPushed(ShipLogJob::class);
    }
}
