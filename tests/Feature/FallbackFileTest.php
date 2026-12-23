<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Tests\Feature;

use AdminIntelligence\LogShipper\Jobs\ShipBatchJob;
use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Logging\LogShipperHandler;
use AdminIntelligence\LogShipper\Tests\TestCase;
use DateTimeImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;

class FallbackFileTest extends TestCase
{
    protected string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/log-shipper-' . uniqid();
        mkdir($this->dir);
        $this->app->useStoragePath($this->dir);
        // Published configs hold this value
        config(['log-shipper.fallback_channel' => null]);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    protected function log(string $message, array $context = []): void
    {
        (new LogShipperHandler(Level::Error))->handle(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $message, $context));
    }

    /** @return string[] */
    protected function lines(): array
    {
        $file = $this->dir . '/logs/log-shipper-fallback-' . date('Y-m-d') . '.log';

        return is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
    }

    #[Test]
    public function open_breaker_keeps_logs_in_the_default_file_sanitized(): void
    {
        Cache::put('log_shipper_dead_until', now()->addMinutes(5));
        Log::shareContext(['password' => 'SECRET']);

        $this->log("order failed token=SECRET\nline two", ['order_id' => 7, 'password' => 'SECRET']);

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('ERROR: order failed token=[REDACTED]', $lines[0]);
        $this->assertStringContainsString('"order_id":7', $lines[0]);
        $this->assertStringContainsString('circuit breaker open', $lines[0]);
        $this->assertStringNotContainsString('SECRET', $lines[0]);
    }

    #[Test]
    public function every_way_to_fail_writes_one_entry_per_log(): void
    {
        config(['log-shipper.queue_connection' => 'sync']);

        foreach ([500, 429, 422, 413, 302] as $i => $status) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response('no token=SECRET', $status, ['Retry-After' => '5'])]);
            Cache::flush();

            $this->log("status {$status}");

            $this->assertCount($i + 1, $this->lines(), "status {$status}");
        }
        $this->assertStringNotContainsString('SECRET', implode('', $this->lines()));
    }

    #[Test]
    public function failed_jobs_and_a_dead_queue_write_to_the_default_file(): void
    {
        (new ShipBatchJob([['message' => 'a', 'level' => 'error'], ['message' => 'b', 'level' => 'info']]))->failed(new \Exception('down'));
        $this->assertCount(2, $this->lines());

        config(['queue.connections.missing' => ['driver' => 'does-not-exist'], 'log-shipper.queue_connection' => 'missing']);
        $this->log('c');
        $this->assertCount(3, $this->lines());
    }

    #[Test]
    public function a_refused_endpoint_writes_to_the_default_file(): void
    {
        Http::fake();
        config(['app.env' => 'production', 'log-shipper.api_endpoint' => 'http://logs.example.com/api/ingest']);

        $this->log('x');

        Http::assertNothingSent();
        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function a_failing_cache_does_not_lose_the_log(): void
    {
        Cache::shouldReceive('has')->andThrow(new \RuntimeException('cache down'));

        $this->log('x');

        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function false_switches_the_fallback_off(): void
    {
        config(['log-shipper.fallback_channel' => false]);

        (new ShipLogJob(['level' => 'error', 'message' => 'x']))->failed(new \Exception('down'));

        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function old_files_are_removed_after_14_days(): void
    {
        mkdir($this->dir . '/logs');
        for ($i = 1; $i <= 20; $i++) {
            touch($this->dir . '/logs/log-shipper-fallback-' . date('Y-m-d', strtotime("-{$i} days")) . '.log');
        }

        (new ShipLogJob(['level' => 'error', 'message' => 'x']))->failed(new \Exception('down'));

        $this->assertCount(14, glob($this->dir . '/logs/*.log'));
    }

    #[Test]
    public function an_unwritable_disk_never_throws(): void
    {
        file_put_contents($this->dir . '/logs', 'a file, not a directory');
        Cache::put('log_shipper_dead_until', now()->addMinutes(5));

        $this->log('x');
        (new ShipLogJob(['level' => 'error', 'message' => 'x']))->failed(new \Exception('down'));
        (new ShipBatchJob([['level' => 'error', 'message' => 'x']]))->failed(null);

        $this->assertSame([], $this->lines());
    }
}
