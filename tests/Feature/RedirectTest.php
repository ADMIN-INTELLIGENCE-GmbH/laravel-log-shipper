<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Tests\Feature;

use AdminIntelligence\LogShipper\Jobs\ShipBatchJob;
use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Jobs\ShipStatusJob;
use AdminIntelligence\LogShipper\Tests\TestCase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;

class RedirectTest extends TestCase
{
    /** @var resource */
    protected $server;

    protected string $hits;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->hits = tempnam(sys_get_temp_dir(), 'log-shipper-hits');
        $this->base = "http://{$address}";
        $this->server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/../fixtures/redirect-router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['HITS_FILE' => $this->hits]
        );

        for ($i = 0; $i < 100 && !($up = @stream_socket_client("tcp://{$address}")); $i++) {
            usleep(50000);
        }
        $this->assertNotFalse($up, 'test server did not start');
        fclose($up);

        config([
            'log-shipper.api_endpoint' => $this->base . '/redirect',
            'log-shipper.status.endpoint' => $this->base . '/redirect',
            'log-shipper.status.enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        unlink($this->hits);

        parent::tearDown();
    }

    #[Test]
    public function log_jobs_treat_a_redirect_as_a_failure(): void
    {
        foreach ([new ShipLogJob(['message' => 'x']), new ShipBatchJob([['message' => 'x']])] as $i => $job) {
            $job->withFakeQueueInteractions();
            $job->handle();

            $job->assertFailedWith(RequestException::class);
            $this->assertSame(307, $job->job->failedWith->getCode());
            $this->assertSame($i + 1, Cache::get('log_shipper_failures'));
        }

        $this->assertSame('', file_get_contents($this->hits));
    }

    #[Test]
    public function status_job_reports_a_redirect_and_does_not_follow_it(): void
    {
        Log::shouldReceive('warning')->once()->with('[Log Shipper] Status push failed: HTTP 307', \Mockery::any());

        config(['log-shipper.status.metrics' => array_fill_keys(['system', 'queue', 'database', 'filesize', 'foldersize', 'os', 'host'], false)]);
        (new ShipStatusJob)->handle();

        $this->assertSame('', file_get_contents($this->hits));
    }

    #[Test]
    public function a_direct_endpoint_still_receives_the_log(): void
    {
        config(['log-shipper.api_endpoint' => $this->base . '/api/ingest']);

        (new ShipLogJob(['message' => 'x']))->handle();

        $this->assertSame("POST /api/ingest\n", file_get_contents($this->hits));
    }
}
