<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Tests\Unit;

use AdminIntelligence\LogShipper\Jobs\ShipLogJob;
use AdminIntelligence\LogShipper\Logging\LogShipperHandler;
use AdminIntelligence\LogShipper\Tests\TestCase;
use AdminIntelligence\LogShipper\Utils\Sanitizer;
use ArrayObject;
use DateTimeImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use JsonSerializable;
use Monolog\Level;
use Monolog\LogRecord;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

class SecretRedactionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
        // What an app that published the config with an old release still has
        $app['config']->set('log-shipper.sanitize_fields', [
            'password', 'password_confirmation', 'credit_card', 'card_number', 'cvv', 'api_key', 'secret', 'token', 'authorization',
        ]);
    }

    protected function ship(string $message, array $context = [], array $extra = []): array
    {
        Queue::fake();
        (new LogShipperHandler(Level::Error))->handle(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $message, $context, $extra));

        $payload = null;
        Queue::assertPushed(ShipLogJob::class, function ($job) use (&$payload) {
            $payload = (new ReflectionProperty($job, 'payload'))->getValue($job);

            return true;
        });

        return $payload;
    }

    protected function assertNoSecret(array $payload): void
    {
        $this->assertStringNotContainsString('SECRET', json_encode($payload, JSON_UNESCAPED_SLASHES));
    }

    // --- Objects ---

    #[Test]
    public function request_objects_ship_method_url_and_input_only(): void
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer AUTH-SECRET-2',
            'HTTP_COOKIE' => 'laravel_session=COOKIE-SECRET-3',
            'CONTENT_TYPE' => 'application/json',
        ];
        $body = '{"email":"a@b.c","password":"PW-SECRET-1"}';

        foreach ([Request::class, SymfonyRequest::class] as $class) {
            $payload = $this->ship('login failed', ['request' => $class::create('https://app.test/login?token=T-SECRET&page=2', 'POST', ['email' => 'a@b.c', 'password' => 'PW-SECRET-1'], [], [], $server, $body)]);

            $this->assertNoSecret($payload);
            $request = $payload['context']['request'];
            $this->assertSame(['method', 'url', 'input'], array_keys($request));
            $this->assertSame('POST', $request['method']);
            $this->assertStringContainsString('page=2', $request['url']);
            $this->assertSame('a@b.c', $request['input']['email']);
            $this->assertSame('[REDACTED]', $request['input']['password']);
        }
    }

    #[Test]
    public function uploaded_file_contents_are_not_shipped(): void
    {
        $file = UploadedFile::fake()->createWithContent('cv.txt', 'FILE-SECRET');

        $this->assertNoSecret($this->ship('x', ['request' => Request::create('https://app.test/', 'POST', ['a' => 1], [], ['cv' => $file]), 'all' => ['cv' => $file]]));
    }

    #[Test]
    public function collections_and_serializable_objects_are_redacted_by_key(): void
    {
        $fields = ['email' => 'a@b.c', 'api_token' => 'SECRET-6', 'password' => 'SECRET-7'];
        $json = new class($fields) implements JsonSerializable
        {
            public function __construct(private array $fields) {}

            public function jsonSerialize(): mixed
            {
                return $this->fields;
            }

            public function __toString(): string
            {
                return implode(' ', $this->fields);
            }
        };
        $arrayable = new class($fields) implements Arrayable
        {
            public function __construct(private array $fields) {}

            public function toArray(): array
            {
                return $this->fields;
            }
        };

        $payload = $this->ship('x', [
            'collection' => collect($fields),
            'json' => $json,
            'arrayable' => $arrayable,
            'page' => new LengthAwarePaginator([$fields], 1, 10),
            'json_string' => json_encode($fields),
            'nested' => ['list' => [collect(['inner' => $arrayable])]],
        ], ['extra' => collect($fields)]);

        $this->assertNoSecret($payload);
        foreach (['collection', 'json', 'arrayable'] as $key) {
            $this->assertSame('a@b.c', $payload['context'][$key]['email'], $key);
        }
        $this->assertSame('a@b.c', $payload['context']['nested']['list'][0]['inner']['email']);
        $this->assertSame('{"email":"a@b.c","api_token":"[REDACTED]","password":"[REDACTED]"}', $payload['context']['json_string']);
    }

    #[Test]
    public function models_ship_fields_without_hidden_ones_and_without_queries(): void
    {
        Schema::create('redaction_users', function ($table) {
            $table->id();
            $table->string('email');
            $table->string('api_token');
            $table->string('ssn');
            $table->string('meta');
        });
        DB::table('redaction_users')->insert(['email' => 'a@b.c', 'api_token' => 'SECRET-1', 'ssn' => 'SECRET-2', 'meta' => '{"theme":"dark","password":"SECRET-3"}']);
        $user = RedactionUser::first();
        $parent = RedactionUser::first();
        $user->setRelation('parent', $parent);
        $parent->setRelation('child', $user);

        DB::enableQueryLog();
        $payload = $this->ship('x', ['user' => $user, 'users' => collect([$user]), 'lazy' => new class($user) implements Arrayable
        {
            public function __construct(private RedactionUser $user) {}

            public function toArray(): array
            {
                return ['children' => $this->user->children];
            }
        }]);

        $this->assertSame([], DB::getQueryLog());
        $this->assertFalse($user->relationLoaded('children'));
        $this->assertNoSecret($payload);
        $shipped = $payload['context']['user'];
        $this->assertSame('a@b.c', $shipped['email']);
        $this->assertSame('[REDACTED]', $shipped['api_token']);
        $this->assertArrayNotHasKey('ssn', $shipped);
        $this->assertSame('{"theme":"dark","password":"[REDACTED]"}', $shipped['meta']);
        $this->assertSame('a@b.c', $shipped['parent']['email']);
        $this->assertStringContainsString('CYCLE', $shipped['parent']['child']);
        $this->assertSame('a@b.c', $payload['context']['users'][0]['email']);
        $this->assertStringStartsWith('[OBJECT:', $payload['context']['lazy']);

        // Queries work again afterwards
        $this->assertCount(0, $user->children);
    }

    #[Test]
    public function query_builder_rows_and_enums_keep_their_fields(): void
    {
        $payload = $this->ship('x', [
            'rows' => collect([(object) ['id' => 1, 'password' => 'SECRET', 'meta' => (object) ['a' => 1]]]),
            'level' => Level::Error,
        ]);

        $this->assertSame([['id' => 1, 'password' => '[REDACTED]', 'meta' => ['a' => 1]]], $payload['context']['rows']);
        $this->assertSame(400, $payload['context']['level']);
    }

    #[Test]
    public function api_resources_ship_only_what_the_resource_returns(): void
    {
        $resource = new class((new RedactionUser)->forceFill(['email' => 'a@b.c', 'iban' => 'SECRET'])) extends JsonResource
        {
            public function toArray($request): array
            {
                return ['email' => $this->email];
            }
        };

        $this->assertSame(['email' => 'a@b.c'], $this->ship('x', ['user' => $resource])['context']['user']);
    }

    #[Test]
    public function call_arguments_in_dumped_traces_are_dropped(): void
    {
        $before = ini_set('zend.exception_ignore_args', '0');
        // php.ini-production shows every argument as '...'
        $lengthBefore = ini_set('zend.exception_string_param_max_len', '15');

        try {
            $e = (fn (string $email, string $password) => new RuntimeException('boom'))('SECRET-1', 'SECRET-2');
        } finally {
            ini_set('zend.exception_ignore_args', $before);
        }
        // The length applies when the trace is written as text
        $trace = $e->getTraceAsString();
        $text = (string) $e;
        ini_set('zend.exception_string_param_max_len', $lengthBefore);
        $this->assertStringContainsString('SECRET', $trace);

        $payload = $this->ship($text, ['trace' => $trace]);

        $this->assertNoSecret($payload);
        $this->assertStringContainsString('SecretRedactionTest.php(', $payload['context']['trace']);
        $this->assertStringContainsString('->runTest()', $payload['context']['trace']);
    }

    #[Test]
    public function driver_text_without_sqlstate_is_masked(): void
    {
        $payload = $this->ship('x', ['mysql' => ['23000', 1062, "Duplicate entry 'SECRET' for key 'users.email'"], 'pgsql' => 'DETAIL:  Key (email)=(SECRET) already exists.', 'strict' => "Incorrect datetime value: 'SECRET' for column 'born' at row 1"]);

        $this->assertNoSecret($payload);
        $this->assertStringContainsString("for key 'users.email'", $payload['context']['mysql'][2]);
        $this->assertStringContainsString('Key (email)=([REDACTED]) already exists.', $payload['context']['pgsql']);
    }

    #[Test]
    public function large_valid_json_is_checked_within_a_normal_memory_limit(): void
    {
        foreach (['{"a":1}', '"a ="', '[]', '{"password":"SECRET"}'] as $item) {
            $json = '[' . implode(',', array_fill(0, intdiv(1000000, strlen($item) + 1), $item)) . ']';

            memory_reset_peak_usage();
            $before = memory_get_usage();
            $clean = Sanitizer::sanitizeText($json, ['password']);

            $this->assertStringNotContainsString('SECRET', $clean);
            $this->assertLessThan(40000000, memory_get_peak_usage() - $before, $item);
        }
    }

    #[Test]
    public function converting_never_throws_and_is_bounded(): void
    {
        $loop = [];
        $loop['self'] = &$loop;
        $deep = 'bottom';
        for ($i = 0; $i < 200; $i++) {
            $deep = [$deep];
        }

        $payload = $this->ship('x', [
            'throws' => new class implements JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    throw new RuntimeException('no');
                }
            },
            'loop' => $loop,
            'deep' => $deep,
            'many' => range(1, 50000),
            'endless' => LazyCollection::make(function () {
                while (true) {
                    yield 1;
                }
            }),
            'after' => 'kept?',
        ]);

        $this->assertStringStartsWith('[OBJECT:', $payload['context']['throws']);
        $this->assertStringStartsWith('[OBJECT:', $payload['context']['endless'] ?? '[OBJECT:');
        $this->assertLessThan(200000, strlen(json_encode($payload)));
    }

    #[Test]
    public function dates_and_string_objects_stay_strings(): void
    {
        $date = Carbon::parse('2026-01-02 03:04:05');

        $payload = $this->ship('x', ['at' => $date, 'name' => Str::of('Jane'), 'object' => new ArrayObject]);

        $this->assertSame('2026-01-02 03:04:05', $payload['context']['at']);
        $this->assertSame('Jane', $payload['context']['name']);
        $this->assertSame('[OBJECT: ArrayObject]', $payload['context']['object']);
    }

    // --- SQL errors ---

    protected function queryException(string $driverMessage = "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'a@SECRET.c' for key 'users.users_email_unique'"): QueryException
    {
        return new QueryException(
            'mysql',
            'insert into `users` (`email`, `password`, `api_token`) values (?, ?, ?)',
            ['a@SECRET.c', 'HASH-SECRET-4', 'TOKEN-SECRET-5'],
            new PDOException($driverMessage),
            ['driver' => 'mysql', 'host' => 'db1', 'port' => 3306, 'database' => 'shop']
        );
    }

    #[Test]
    public function query_exceptions_ship_sql_with_placeholders(): void
    {
        $e = $this->queryException();
        $payload = $this->ship($e->getMessage(), ['exception' => $e]);

        $this->assertNoSecret($payload);
        foreach ([$payload['message'], $payload['context']['exception']['message']] as $message) {
            $this->assertStringContainsString('SQL: insert into `users` (`email`, `password`, `api_token`) values (?, ?, ?)', $message);
            $this->assertStringContainsString('SQLSTATE[23000]', $message);
            $this->assertStringContainsString("for key 'users.users_email_unique'", $message);
            // Early Laravel 12 releases have no host in the message
            $this->assertSame(str_contains($e->getMessage(), 'Host: db1'), str_contains($message, 'Host: db1'));
        }
        $this->assertStringContainsString('users_email_unique', $payload['context']['exception']['previous']['message']);
    }

    #[Test]
    public function query_exceptions_are_cleaned_in_wrappers_and_traces(): void
    {
        $e = $this->queryException();
        $wrapped = $e;
        for ($i = 0; $i < 6; $i++) {
            $wrapped = new RuntimeException("Import {$i} failed: " . $e->getMessage(), 0, $wrapped);
        }

        $payload = $this->ship('Import: ' . $e->getMessage(), ['exception' => $wrapped, 'dump' => (string) $e, 'error' => ['nested' => $e]]);

        $this->assertNoSecret($payload);
        $this->assertStringContainsString('values (?, ?, ?)', $payload['context']['exception']['message']);
    }

    #[Test]
    public function sql_error_text_without_the_exception_drops_the_bound_sql(): void
    {
        $e = $this->queryException();
        $payload = $this->ship($e->getMessage(), ['error' => $e->getMessage(), 'dump' => (string) $e]);

        $this->assertNoSecret($payload);
        $this->assertStringContainsString('SQL: insert into `users` [REDACTED]', $payload['message']);
        $this->assertStringContainsString('Stack trace:', $payload['context']['dump']);
    }

    #[Test]
    public function literals_in_raw_sql_are_masked_and_quoted_names_stay(): void
    {
        $e = new QueryException('pgsql', 'select "token" from "users" where "token" = ? and name = \'SECRET\'', ['SECRET'], new PDOException('SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "users" does not exist'));
        $payload = $this->ship($e->getMessage(), ['exception' => $e]);

        $this->assertNoSecret($payload);
        $this->assertStringContainsString('select "token" from "users" where "token" = ? and name = ?', $payload['message']);
        $this->assertStringContainsString('relation "users" does not exist', $payload['message']);
    }

    public static function driverMessages(): array
    {
        return [
            ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'O'SECRET' for key 'x' SECRET' for key 'users.email_unique'", "for key 'users.email_unique'"],
            ["SQLSTATE[22007]: Invalid datetime format: 1292 Incorrect datetime value: 'SECRET' for column 'born_at' at row 1", "for column 'born_at' at row 1"],
            ["SQLSTATE[HY000]: General error: 1366 Incorrect string value: '\\xF0SECRET' for column `shop`.`users`.`name` at row 1", '`shop`.`users`.`name`'],
            ["SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; near ''SECRET' and x = 'SECRET' at line 1", 'at line 1'],
            ["SQLSTATE[42S22]: Column not found: 1054 Unknown column 'foo' in 'where clause'", "Unknown column 'foo' in 'where clause'"],
            ["SQLSTATE[HY000]: General error: 1364 Field 'name' doesn't have a default value", "Field 'name' doesn't have a default value"],
            ["SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (lower(email::text))=(SECRET) already exists) SECRET) already exists.", 'Key (lower(email::text))=('],
            ["SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"name\" of relation \"users\" violates not-null constraint\nDETAIL:  Failing row contains (1, SECRET (x). SECRET, null).", 'column "name" of relation "users"'],
            ['SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "SECRET"' . "\nCONTEXT:  unnamed portal parameter $1 = 'SECRET'", 'invalid input syntax for type integer'],
            ["SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"SECRET\"\nLINE 1: select SECRET from x where y = SECRET\n               ^", 'syntax error'],
            ["SQLSTATE[23000]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Violation of UNIQUE KEY constraint 'uq_mail'. Cannot insert duplicate key in object 'dbo.users'. The duplicate key value is (SECRET).", "in object 'dbo.users'"],
            ['SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email', 'UNIQUE constraint failed: users.email'],
        ];
    }

    #[Test]
    #[DataProvider('driverMessages')]
    public function driver_errors_keep_names_and_lose_values(string $message, string $kept): void
    {
        $e = $this->queryException($message);

        foreach ([$this->ship($e->getMessage(), ['exception' => $e]), $this->ship('x: ' . $message), $this->ship($message, ['exception' => new PDOException($message)])] as $payload) {
            $this->assertNoSecret($payload);
            $this->assertStringContainsString($kept, $payload['message']);
            $this->assertStringContainsString(substr($message, 0, 14), $payload['message']);
        }
    }

    // --- Text ---

    #[Test]
    public function secrets_in_urls_and_header_lists_are_redacted(): void
    {
        $this->app->instance('request', Request::create('https://app.test/reset-password/SECRET-8?expires=1&signature=SECRET-9', 'GET'));

        $payload = $this->ship('x', ['url' => 'https://api.vendor.test/v1?api_key=SECRET-10&page=2', 'headers' => ['Authorization: Bearer SECRET-11', 'Accept: text/html']]);

        $this->assertNoSecret($payload);
        $this->assertSame('https://app.test/reset-password/[REDACTED]?expires=1&signature=[REDACTED]', $payload['request_url']);
        $this->assertSame('https://api.vendor.test/v1?api_key=[REDACTED]&page=2', $payload['context']['url']);
        $this->assertSame(['Authorization: [REDACTED]', 'Accept: text/html'], $payload['context']['headers']);
    }

    public static function secretTexts(): array
    {
        return array_map(fn ($text) => [$text], [
            'Bearer SECRET',
            'curl -H "Authorization: Basic SECRET"',
            'token=SECRET',
            'sent Basic SECRET123= to host',
            "> Cookie: a=SECRET; b=SECRET\r\n> Accept: x",
            'Set-Cookie: laravel_session=SECRET; path=/',
            'X-Api-Key: SECRET',
            'authorization=Bearer SECRET',
            'login failed password=SECRET user=5',
            'login failed password: SECRET',
            'Invalid API key: SECRET',
            'password="two SECRET words"',
            "'password' => 'SECRET',",
            "[password] => my SECRET pass\n[user] => 1",
            'body {"user":"a","token":"SECRET","x"',
            'body {\"user\":\"a\",\"token\":\"SECRET\"',
            'user[password]=SECRET&a=1',
            'user%5Bpassword%5D=SECRET',
            'password=ab,SECRET',
            'password=ab#SECRET',
            'mysql://root:SECRET@db/shop',
            'redis://:SECRET@cache:6379',
            'https://SECRET@github.com/x/y',
            'Client error: GET https://h.test/dl?expires=5&signature=SECRET resulted in 403',
            'https://maps.test/geo?key=SECRET',
            '/login?next=https%3A%2F%2Fx.test%2F%3Ftoken%3DSECRET%26a%3D1',
            'GET /password/reset/SECRET',
            'client_secret=SECRET',
            'otp: SECRET',
            'APP_KEY=base64:SECRET',
            '{"a":"password=SECRET"}',
            '{"password":"SECRET","password":"x"}',
        ]);
    }

    #[Test]
    #[DataProvider('secretTexts')]
    public function known_patterns_are_redacted_in_every_string(string $text): void
    {
        $payload = $this->ship($text, ['a' => ['b' => $text], 'e' => new RuntimeException($text)], ['x' => $text]);

        $this->assertNoSecret($payload);
        $this->assertStringContainsString('[REDACTED]', $payload['message']);
    }

    #[Test]
    public function built_in_names_apply_on_top_of_a_published_list(): void
    {
        $names = ['signature', 'passwd', 'db_pwd', 'passphrase', 'otp', 'pin', 'auth', 'cookie', 'session_id', 'xsrf-token', 'csrf', 'private_key', 'jwt', 'recovery_codes', 'accesstoken'];

        $this->assertNoSecret($this->ship('x', array_fill_keys($names, 'SECRET')));
    }

    #[Test]
    public function useful_fields_and_ordinary_text_are_unchanged(): void
    {
        $context = [
            'status_code' => 500, 'code' => 'E42', 'exit_code' => 1, 'cache_key' => 'users.1', 'primary_key' => 'id',
            'foreign_key' => 'user_id', 'key' => 'users.1', 'author' => 'Jane', 'authenticated' => true, 'shipping' => 'x',
            'secretary' => 'Jo', 'float' => 1.5, 'none' => null, 'list' => [1, 'two'],
            'sha' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'json' => '{ "code": 1,  "name": "J\u00e4n", "o": {} }',
            'url' => 'https://user.test/a?code=1&page=2#top',
            'texts' => [
                'Undefined variable $token in /app/Http/Middleware/VerifyCsrfToken.php:45',
                '/app/Session.php:12 App\Models\Token::find()',
                'CSRF token mismatch.',
                'Basic authentication required',
                'Bearer token missing',
                'WWW-Authenticate: Bearer realm="api"',
                'syntax error, unexpected token "=", expecting ":"',
                'Route [password.reset] not defined.',
                'status code: 404, exit code=3, cache key: users.1',
                'mail to jane@example.com at 12:30:01',
                'https://example.com/@jane/post?x=a@b.c',
                'resources/views/auth/reset-password/index.blade.php',
                "It's 5 o'clock, SQL: is a language",
                'Müller über {"a":1}',
                'connect failed (using password: YES)',
                'Illuminate\\Session\\TokenMismatchException: CSRF token mismatch.',
                'PasswordResetException: User not found',
                'App\\Token: failed',
            ],
        ];

        $payload = $this->ship('Order 5 failed: timeout after 30s', $context, ['memory' => '5 MB']);

        unset($payload['context']['trace']);
        $this->assertSame($context, $payload['context']);
        $this->assertSame('Order 5 failed: timeout after 30s', $payload['message']);
        $this->assertSame(['memory' => '5 MB'], $payload['extra']);
    }

    public static function largeInputs(): array
    {
        return array_map(fn ($unit) => [$unit], [
            'a', 'a ', '=', ':', '"', "'", " 'a", '\\', '\\"', '[', '{"a":', 'token=', 'token="', 'token: ', '&a', '&a=', ',a', '//', 'a://', 'a@', '%3D', '%26a', "\n", ' ', "\xC3", 'Bearer ', 'Basic a',
            'SQLSTATE[', "SQLSTATE[1] Duplicate entry '", 'SQLSTATE[1] Key (', ', SQL: ', '/password/reset/', 'Cookie:', 'api ', 'array(', ') in ',
        ]);
    }

    #[Test]
    #[DataProvider('largeInputs')]
    public function one_megabyte_of_text_is_handled_quickly(string $unit): void
    {
        $text = 'SQLSTATE[1] ' . substr(str_repeat($unit, intdiv(1000000, strlen($unit))), 0, 1000000) . ' password=SECRET';

        $start = microtime(true);
        $payload = $this->ship($text, ['exception' => new RuntimeException($text)]);

        $this->assertNoSecret($payload);
        $this->assertLessThan(3, microtime(true) - $start);
    }

    #[Test]
    #[DataProvider('secretTexts')]
    public function sanitizing_twice_changes_nothing(string $text): void
    {
        $once = Sanitizer::sanitizeText($text, ['password', 'token', 'secret']);

        $this->assertSame($once, Sanitizer::sanitizeText($once, ['password', 'token', 'secret']));
    }

    #[Test]
    public function sanitizing_twice_keeps_the_sql_of_query_exceptions(): void
    {
        $e = $this->queryException();
        $payload = $this->ship($e->getMessage(), ['exception' => $e]);

        $this->assertSame($payload, Sanitizer::sanitize($payload, []));
    }

    #[Test]
    public function a_failing_regex_redacts_the_text(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1');
        $jit = ini_set('pcre.jit', '0');

        try {
            $payload = $this->ship('login failed: password=SECRET', ['user_password' => 'SECRET']);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }

        $this->assertNoSecret($payload);
    }
}

class RedactionUser extends Model
{
    protected $table = 'redaction_users';

    public $timestamps = false;

    protected $hidden = ['ssn'];

    protected $appends = ['child_count'];

    protected function childCount(): Attribute
    {
        return Attribute::get(fn () => $this->children()->count());
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'id', 'email');
    }
}
