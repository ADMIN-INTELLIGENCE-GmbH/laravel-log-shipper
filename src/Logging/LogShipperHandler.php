<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Logging;

use AdminIntelligence\LogShipper\Buffer\LogBufferInterface;
use AdminIntelligence\LogShipper\Jobs\Concerns\ShipsLogs;
use AdminIntelligence\LogShipper\Jobs\ShipBatchJob;
use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Utils\IpObfuscator;
use AdminIntelligence\LogShipper\Utils\Sanitizer;
use BackedEnum;
use Closure;
use DateInterval;
use DatePeriod;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;
use JsonSerializable;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PDO;
use PDOException;
use PDOStatement;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Throwable;
use UnitEnum;
use WeakMap;

class LogShipperHandler extends AbstractProcessingHandler
{
    use ShipsLogs;

    /**
     * The log server's max: rules (characters) for string fields; longer values get a 422.
     */
    protected const FIELD_LIMITS = [
        'message' => 65535,
        'channel' => 255,
        'user_id' => 255,
        'ip_address' => 45,
        'user_agent' => 1024,
        'request_url' => 65535,
        'route_name' => 255,
        'controller_action' => 255,
        'app_env' => 50,
        'referrer' => 2048,
    ];

    /**
     * The log server only accepts these request methods; anything else gets a 422.
     */
    protected const REQUEST_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    protected const MAX_TRACE_FRAMES = 50;

    protected const MAX_PREVIOUS_DEPTH = 3;

    /**
     * Limits for converting a context. Anything near MAX_CONTEXT_BYTES is over max_payload_size anyway.
     */
    protected const MAX_DEPTH = 20;

    protected const MAX_ITEMS = 10000;

    protected const MAX_CONTEXT_BYTES = 4194304;

    protected const JOBS_NAMESPACE = 'AdminIntelligence\\LogShipper\\Jobs\\';

    protected static bool $paused = false;

    protected static bool $ownJobRunning = false;

    protected static bool $converting = false;

    /** Connections that already have the query guard */
    protected static ?WeakMap $guarded = null;

    protected int $items = 0;

    protected int $bytes = 0;

    /** @var array<string, string> Query exception messages found in the record => the same without values */
    protected array $sqlMessages = [];

    public function __construct(Level $level = Level::Error, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    /**
     * Monolog formats every record before write(). The result is not used here, and the default
     * formatter would run toArray()/__toString() of the context objects outside write()'s try.
     */
    protected function getDefaultFormatter(): FormatterInterface
    {
        return new class implements FormatterInterface
        {
            public function format(LogRecord $record): string
            {
                return '';
            }

            public function formatBatch(array $records): string
            {
                return '';
            }
        };
    }

    protected function write(LogRecord $record): void
    {
        if (self::$paused || self::$ownJobRunning) {
            return;
        }

        try {
            // Logs written while shipping (query or queue listeners) would recurse
            self::withoutShipping(fn () => $this->ship($record));
        } catch (Throwable) {
            // Logging must never throw into the host app. Never call Log:: here: it would recurse.
        } finally {
            // It was false above. A sync job inside ship() sets it, and must not leave it on
            self::$ownJobRunning = false;
        }
    }

    protected function ship(LogRecord $record): void
    {
        if (!config('log-shipper.enabled', true)) {
            return;
        }

        // Unconfigured app: the job would drop the log anyway, so skip the buffer and the queue
        if (empty(config('log-shipper.api_key')) || empty(config('log-shipper.api_endpoint'))) {
            return;
        }

        // Prevent infinite loops: Do not ship logs about the package's own jobs
        if ($this->isRecursiveLog($record)) {
            return;
        }

        $payload = $this->buildPayload($record);
        $sanitizedPayload = $this->sanitize($this->hideSqlValues($payload));

        // Breaker open: keep the log locally instead of dropping it
        if ($reason = $this->shippingPaused()) {
            $this->writeFallback($sanitizedPayload['level'], $sanitizedPayload['message'], $sanitizedPayload['context'], $reason);

            return;
        }

        // Clamp after sanitizing: URL redaction can make a query value longer ("a" -> "[REDACTED]")
        foreach (self::FIELD_LIMITS as $field => $max) {
            if (is_string($sanitizedPayload[$field] ?? null)) {
                $sanitizedPayload[$field] = mb_substr($sanitizedPayload[$field], 0, $max);
            }
        }

        // Replace invalid UTF-8 (and NAN/INF, which become 0) once, so the size check,
        // the buffer and the queue all get encodable data
        $jsonPayload = json_encode($sanitizedPayload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        // If json_encode fails, continue anyway (better to try sending than silently fail)
        if ($jsonPayload !== false) {
            $sanitizedPayload = json_decode($jsonPayload, true);
            $payloadSize = strlen($jsonPayload);

            // SECURITY: Prevent DoS by limiting payload size (default 1MB)
            if ($payloadSize > min((int) config('log-shipper.max_payload_size', 1048576), ShipBatchJob::MAX_BYTES)) {
                // Context must stay an array: the server validates it as nullable|array
                $sanitizedPayload['context'] = ['_truncated' => true, '_original_size' => $payloadSize];
                $sanitizedPayload['extra'] = ['_truncated' => true];
                $sanitizedPayload['_truncated'] = true;
                $sanitizedPayload['_original_size'] = $payloadSize;
            }
        }

        // One log counts at most once toward the circuit breaker
        $failureRecorded = false;

        // Batch Shipping
        if (config('log-shipper.batch.enabled', false)) {
            try {
                /** @var LogBufferInterface $buffer */
                $buffer = app(LogBufferInterface::class);
                $buffer->push($sanitizedPayload);

                return;
            } catch (Throwable $e) {
                // If buffer fails, fall back to direct shipping
                $this->recordFailure($e);
                $failureRecorded = true;
            }
        }

        $connection = config('log-shipper.queue_connection', 'default');
        $queue = config('log-shipper.queue_name', 'default');

        if ($connection === 'default') {
            $connection = config('queue.default');
        }

        try {
            ShipLogJob::dispatch($sanitizedPayload)
                ->onConnection($connection)
                ->onQueue($queue);
        } catch (Throwable $e) {
            // On a sync queue this is the job's own failure: the job already counted it
            // and its failed() already wrote it to the fallback channel.
            if (config("queue.connections.{$connection}.driver") === 'sync') {
                return;
            }

            // A dead queue trips the breaker too, so later logs skip it.
            if (!$failureRecorded) {
                $this->recordFailure($e);
            }

            // If dispatching fails, try the fallback channel
            $this->writeFallback('error', 'LogShipper failed to dispatch job', [
                'exception' => $e->getMessage(),
                'original_payload' => $sanitizedPayload,
            ], $e->getMessage());
        }
    }

    /**
     * Run the callback without shipping anything it logs, on any channel.
     */
    public static function withoutShipping(Closure $callback): mixed
    {
        $before = self::$paused;
        self::$paused = true;

        try {
            return $callback();
        } finally {
            self::$paused = $before;
        }
    }

    public static function ownJobRunning(bool $running): void
    {
        self::$ownJobRunning = $running;
    }

    public static function isOwnJob(?Job $job): bool
    {
        try {
            return $job !== null && str_starts_with($job->resolveName(), self::JOBS_NAMESPACE);
        } catch (Throwable) {
            // A foreign payload without a job name must not break the host's worker
            return false;
        }
    }

    /**
     * Refuse queries on this connection while a log context is being converted.
     */
    public static function guardConnection(ConnectionInterface $connection): void
    {
        if (!$connection instanceof Connection) {
            return;
        }

        self::$guarded ??= new WeakMap;

        if (!isset(self::$guarded[$connection])) {
            self::$guarded[$connection] = true;
            $connection->beforeExecuting(static function () {
                if (self::$converting) {
                    throw new RuntimeException('No queries while a log is being converted');
                }
            });
        }
    }

    /**
     * An exception thrown by one of the package's jobs, or by the queue about one. Looks only at the
     * exception objects: message and context can hold user input.
     */
    protected function isRecursiveLog(LogRecord $record): bool
    {
        $exception = $record->context['exception'] ?? null;
        $jobsDir = dirname((string) (new ReflectionClass(ShipLogJob::class))->getFileName()) . DIRECTORY_SEPARATOR;

        for ($e = $exception; $e instanceof Throwable; $e = $e->getPrevious()) {
            if ($e instanceof MaxAttemptsExceededException && $e->job instanceof Job && self::isOwnJob($e->job)) {
                return true;
            }

            foreach ([['file' => $e->getFile()], ...$e->getTrace()] as $frame) {
                if (str_starts_with($frame['file'] ?? '', $jobsDir) || str_starts_with($frame['class'] ?? '', self::JOBS_NAMESPACE)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function buildPayload(LogRecord $record): array
    {
        $contextConfig = config('log-shipper.send_context', []);

        $payload = [
            'level' => strtolower($record->level->name),
            'message' => $record->message,
            'context' => $this->filterSerializable($record->context),
            // UTC with offset: the server stores the wall time it parses, so a local time would shift
            'datetime' => $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'channel' => $record->channel,
            'extra' => $this->filterSerializable($record->extra),
        ];

        // The log server reads the stack frames from context['trace']
        $exception = $record->context['exception'] ?? null;
        if ($exception instanceof Throwable && !isset($payload['context']['trace'])) {
            $payload['context']['trace'] = $this->traceFrames($exception);
        }

        // Add request context if available and configured
        if ($this->shouldSendContext('user_id', $contextConfig)) {
            $payload['user_id'] = $this->safeGetUserId();
        }

        if ($this->shouldSendContext('ip_address', $contextConfig)) {
            $ip = $this->safeGetRequestData('ip');
            if ($ip !== null && config('log-shipper.ip_obfuscation.enabled', false)) {
                $method = config('log-shipper.ip_obfuscation.method', 'mask');
                $ip = IpObfuscator::obfuscate($ip, $method);
            }
            $payload['ip_address'] = $ip;
        }

        if ($this->shouldSendContext('user_agent', $contextConfig)) {
            $payload['user_agent'] = $this->safeGetRequestData('userAgent');
        }

        if ($this->shouldSendContext('request_method', $contextConfig)) {
            $method = $this->safeGetRequestData('method');
            $payload['request_method'] = in_array($method, self::REQUEST_METHODS, true) ? $method : null;
        }

        if ($this->shouldSendContext('request_url', $contextConfig)) {
            $payload['request_url'] = $this->safeGetRequestData('fullUrl');
        }

        if ($this->shouldSendContext('route_name', $contextConfig)) {
            $payload['route_name'] = $this->safeGetRouteData('name');
        }

        if ($this->shouldSendContext('controller_action', $contextConfig)) {
            $payload['controller_action'] = $this->safeGetRouteData('action');
        }

        if ($this->shouldSendContext('app_env', $contextConfig)) {
            $payload['app_env'] = config('app.env');
        }

        if ($this->shouldSendContext('app_debug', $contextConfig)) {
            $payload['app_debug'] = config('app.debug');
        }

        if ($this->shouldSendContext('referrer', $contextConfig)) {
            $payload['referrer'] = $this->safeGetRequestData('referrer');
        }

        return $payload;
    }

    protected function shouldSendContext(string $key, array $config): bool
    {
        return $config[$key] ?? false;
    }

    protected function safeGetUserId(): ?string
    {
        try {
            $id = Auth::id();

            return $id !== null ? (string) $id : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function safeGetRequestData(string $type): ?string
    {
        try {
            return match ($type) {
                'ip' => Request::ip(),
                'userAgent' => Request::userAgent(),
                'method' => Request::method(),
                'fullUrl' => Request::fullUrl(),
                'referrer' => Request::header('referer'),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    protected function safeGetRouteData(string $type): ?string
    {
        try {
            $route = Route::current();
            if (!$route) {
                return null;
            }

            return match ($type) {
                'name' => $route->getName(),
                'action' => $route->getActionName(),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Why logs go to the fallback right now, null when they can be shipped.
     */
    protected function shippingPaused(): ?string
    {
        if (!config('log-shipper.circuit_breaker.enabled', true)) {
            return null;
        }

        try {
            return Cache::has('log_shipper_dead_until') ? 'circuit breaker open' : null;
        } catch (Throwable) {
            return 'cache unavailable';
        }
    }

    /**
     * Replace the messages of query exceptions wherever they were copied to: the log message,
     * wrapping exceptions, dumped traces.
     */
    protected function hideSqlValues(array $payload): array
    {
        if ($this->sqlMessages !== []) {
            array_walk_recursive($payload, function (&$value) {
                if (is_string($value)) {
                    $value = str_replace(array_keys($this->sqlMessages), array_values($this->sqlMessages), $value);
                }
            });
            $this->sqlMessages = [];
        }

        return $payload;
    }

    protected function sanitize(array $data): array
    {
        return Sanitizer::sanitize($data, (array) config('log-shipper.sanitize_fields', []));
    }

    protected function normalizeThrowable(Throwable $e, int $depth = 0): array
    {
        // The whole chain, also below MAX_PREVIOUS_DEPTH: wrappers copy the message
        for ($cause = $depth === 0 ? $e : null; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $this->sqlMessages[$cause->getMessage()] = Sanitizer::queryExceptionMessage($cause);
            }
        }

        $lines = [];
        foreach ($this->traceFrames($e) as $i => $frame) {
            $lines[] = sprintf(
                '#%d %s:%s %s%s%s()',
                $i,
                $frame['file'] ?? '[internal]',
                $frame['line'] ?? '?',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'] ?? ''
            );
        }

        $data = [
            'class' => $e::class,
            'message' => $e instanceof PDOException && !$e instanceof QueryException ? Sanitizer::maskDriverError($e->getMessage()) : $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => implode("\n", $lines),
        ];

        if ($depth < self::MAX_PREVIOUS_DEPTH && $e->getPrevious() !== null) {
            $data['previous'] = $this->normalizeThrowable($e->getPrevious(), $depth + 1);
        }

        return $data;
    }

    /**
     * Stack frames without args: args can hold secrets and huge objects.
     */
    protected function traceFrames(Throwable $e): array
    {
        return array_map(
            fn (array $frame) => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'type', 'function'])),
            array_slice($e->getTrace(), 0, self::MAX_TRACE_FRAMES)
        );
    }

    /**
     * Turn a context into plain arrays and scalars, without running queries and within fixed limits.
     */
    protected function filterSerializable(array $data): array
    {
        $this->items = 0;
        $this->bytes = 0;
        $before = self::$converting;
        self::$converting = true;

        try {
            // Connections opened before the service provider booted
            if (app()->resolved('db')) {
                array_map(self::guardConnection(...), DB::getConnections());
            }

            return $this->normalizeArray($data, 0, []);
        } finally {
            self::$converting = $before;
        }
    }

    protected function normalizeArray(array $data, int $depth, array $parents): array
    {
        $filtered = [];

        foreach ($data as $key => $value) {
            if (++$this->items > self::MAX_ITEMS) {
                $filtered['_truncated'] = true;

                break;
            }

            $filtered[$key] = $this->normalize($value, $depth, $parents);
        }

        return $filtered;
    }

    /**
     * @param  object[]  $parents  The objects this value is inside of
     */
    protected function normalize(mixed $value, int $depth, array $parents): mixed
    {
        if (is_string($value)) {
            $this->bytes += strlen($value);

            return $this->bytes > self::MAX_CONTEXT_BYTES ? '[TRUNCATED]' : $value;
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        // Skip closures and resources
        if ($value instanceof Closure || (!is_array($value) && !is_object($value))) {
            return '[FILTERED: ' . gettype($value) . ']';
        }

        // SECURITY: Skip PDO and database connection objects to prevent credential leaks
        if ($value instanceof PDO || $value instanceof PDOStatement) {
            return '[FILTERED: Database Connection]';
        }

        if ($depth >= self::MAX_DEPTH) {
            return '[TRUNCATED: nested too deep]';
        }

        if (is_array($value)) {
            return $this->normalizeArray($value, $depth + 1, $parents);
        }

        // Skip Throwable objects to avoid serialization issues with stack traces
        if ($value instanceof Throwable) {
            return $this->normalizeThrowable($value);
        }

        if (in_array($value, $parents, true)) {
            return '[CYCLE: ' . get_class($value) . ']';
        }

        try {
            $fields = $this->objectFields($value);

            // Fields before __toString: only fields can be redacted by name
            if (is_array($fields) || is_object($fields)) {
                return $this->normalize($fields, $depth + 1, [...$parents, $value]);
            }

            if (method_exists($value, '__toString')) {
                return $this->normalize((string) $value, $depth, $parents);
            }

            return $fields ?? '[OBJECT: ' . get_class($value) . ']';
        } catch (Throwable) {
            return '[OBJECT: ' . get_class($value) . ']';
        }
    }

    protected function objectFields(object $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface, $value instanceof DateInterval, $value instanceof DatePeriod => null,
            // Headers, cookies, the raw body and files stay out
            $value instanceof HttpRequest => ['method' => $value->getMethod(), 'url' => $value->getUri(), 'input' => $value->input()],
            $value instanceof SymfonyRequest => ['method' => $value->getMethod(), 'url' => $value->getUri(), 'input' => $value->request->all() + $value->query->all()],
            // Not toArray(): accessors can run queries and casts decrypt
            $value instanceof Model => $this->modelFields($value),
            $value instanceof Collection => $value->all(),
            // A lazy collection can be a database cursor or endless
            $value instanceof Enumerable => null,
            $value instanceof AbstractPaginator, $value instanceof AbstractCursorPaginator => $value->items(),
            $value instanceof Arrayable => $value->toArray(),
            $value instanceof JsonSerializable => $value->jsonSerialize(),
            // Rows of the query builder
            $value instanceof stdClass => (array) $value,
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            default => null,
        };
    }

    /**
     * The stored attributes and the relations that are already loaded, without $hidden.
     */
    protected function modelFields(Model $model): array
    {
        $fields = [...$model->getAttributes(), ...$model->getRelations()];

        if ($model->getVisible() !== []) {
            $fields = array_intersect_key($fields, array_flip($model->getVisible()));
        }

        return array_diff_key($fields, array_flip($model->getHidden()));
    }
}
