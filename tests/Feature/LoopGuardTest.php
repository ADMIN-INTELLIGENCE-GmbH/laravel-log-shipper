<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Tests\Feature;

use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Logging\CreateCustomLogger;
use AdminIntelligence\LogShipper\Tests\TestCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

class LoopGuardTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('log-shipper.queue_connection', 'database');
        $app['config']->set('log-shipper.backoff', [0]);
        $app['config']->set('log-shipper.circuit_breaker.enabled', false);
        $app['config']->set('logging.default', 'log_shipper');
        $app['config']->set('logging.channels.log_shipper', ['driver' => 'custom', 'via' => CreateCustomLogger::class, 'level' => 'debug']);
        $app['config']->set('logging.channels.with_shipper', ['driver' => 'stack', 'channels' => ['log_shipper']]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jobs', function ($table) {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        // Report worker exceptions the way a real app does
        $this->app->singleton(ExceptionHandler::class, Handler::class);
    }

    /** Work the queue until it is empty; returns the number of processed attempts. */
    protected function work(int $max = 20): int
    {
        $worker = $this->app->make('queue.worker');
        for ($i = 0; $i < $max && Queue::size('default') > 0; $i++) {
            $worker->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
        }

        return $i;
    }

    #[Test]
    public function log_content_cannot_stop_a_log_from_being_shipped(): void
    {
        Log::error('Login failed for user AdminIntelligence\LogShipper\Jobs\x');
        Log::critical('bad input', ['log_shipper_failure' => '1']);
        Log::error('wrapped', ['exception' => new \RuntimeException('AdminIntelligence\LogShipper\Jobs\ShipLogJob has been attempted too many times.')]);

        $this->assertSame(3, Queue::size('default'));
    }

    #[Test]
    public function job_failures_reported_by_the_worker_are_not_shipped(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        config(['log-shipper.fallback_channel' => 'with_shipper']);

        Log::error('boom');

        $this->assertSame(3, $this->work());
    }

    #[Test]
    public function an_expired_job_is_not_shipped(): void
    {
        Http::fake();
        Log::error('boom');
        $this->app['db']->table('jobs')->update(['attempts' => 5]);

        $this->assertSame(1, $this->work());
        Http::assertNothingSent();
    }

    #[Test]
    public function host_listeners_that_log_failed_jobs_do_not_loop(): void
    {
        Http::fake(['*' => Http::response('rejected', 422)]);
        Event::listen(JobFailed::class, fn ($event) => Log::error($event->job->resolveName() . ' failed: ' . $event->exception->getMessage()));

        Log::error('boom');

        $this->assertSame(1, $this->work());

        // The guard ends with the job
        Log::error('next');
        $this->assertSame(1, Queue::size('default'));
    }

    #[Test]
    public function fallback_on_a_channel_with_the_shipper_does_not_loop(): void
    {
        config(['log-shipper.fallback_channel' => 'with_shipper', 'log-shipper.queue_connection' => 'missing']);
        config(['queue.connections.missing' => ['driver' => 'does-not-exist']]);

        Log::error('boom');
        (new ShipLogJob(['level' => 'error', 'message' => 'x']))->failed(new \RuntimeException('down'));

        config(['log-shipper.queue_connection' => 'database']);
        $this->assertSame(0, Queue::size('default'));

        Log::error('next');
        $this->assertSame(1, Queue::size('default'));
    }

    #[Test]
    public function a_sync_job_never_leaves_the_guard_on(): void
    {
        Http::fake();
        Event::forget(JobAttempted::class);
        config(['log-shipper.queue_connection' => 'sync']);

        Log::error('one');
        Log::error('two');

        Http::assertSentCount(2);
    }

    #[Test]
    public function other_job_failures_are_shipped(): void
    {
        Queue::push(new HostJob);
        $this->app['db']->table('jobs')->update(['attempts' => 5]);

        $this->app->make('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));

        $this->assertSame(1, Queue::size('default'));
    }
}

class HostJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void {}
}
