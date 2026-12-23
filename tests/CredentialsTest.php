<?php

declare(strict_types=1);

use Anthropic\Contracts\ClientContract;
use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Exceptions\AuthenticationException;
use Anthropic\Exceptions\InvalidArgumentException as ClientArgumentException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\Laravel\ClientBuilder;
use Anthropic\Laravel\Exceptions\ApiKeyIsMissing;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Support\About;
use Anthropic\Laravel\Support\CachedTokens;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\ValueObjects\AccessToken;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class);

// The rule, service account, workspace, organization, identity token and access token are the workload identity
// federation reference's examples, their trailing dots dropped; the expiry is composed.

/**
 * Binds a mock client for the token exchanges, answering with the reference's token, and keeps what it was sent.
 *
 * @param  array<int, array<string, mixed>>  $exchanges
 */
function bindExchange(array &$exchanges, int $answers = 1): void
{
    bindExchanges($exchanges, ...array_map(fn () => exchangeAnswer(), range(1, $answers)));
}

/**
 * Binds a mock client for the token exchanges, answering in turn, and keeps what it was sent.
 *
 * @param  array<int, array<string, mixed>>  $exchanges
 */
function bindExchanges(array &$exchanges, Response|Throwable ...$answers): void
{
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($exchanges));

    app()->instance(ClientBuilder::EXCHANGE_HTTP_CLIENT, new GuzzleClient(['handler' => $stack]));
}

/**
 * The token endpoint's answer.
 */
function exchangeAnswer(string $token = 'sk-ant-oat01-', int $expiresIn = 3600): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $expiresIn]));
}

/**
 * A profile directory of its own with the files given, removed after the test.
 *
 * @param  array<string, string>  $files
 */
function profileDirectory(array $files): string
{
    $directory = sys_get_temp_dir().'/anthropic-laravel-profiles-'.bin2hex(random_bytes(6));

    foreach ($files as $path => $contents) {
        is_dir(dirname("{$directory}/{$path}")) || mkdir(dirname("{$directory}/{$path}"), 0777, true);
        file_put_contents("{$directory}/{$path}", $contents);
        // the modes the client asks for, whatever this machine's umask gives a new file
        chmod("{$directory}/{$path}", str_starts_with($path, 'credentials/') ? 0600 : 0644);
    }

    $GLOBALS['anthropicProfileDirectories'][] = $directory;

    return $directory;
}

/**
 * The Authorization header of every request the fake recorded.
 *
 * @return list<string>
 */
function sentTokens(): array
{
    return Http::recorded()->map(fn (array $pair): string => $pair[0]->header('Authorization')[0] ?? '')->values()->all();
}

/**
 * The Messages call every test sends.
 *
 * @return array<string, mixed>
 */
function credentialsCall(): array
{
    return ['model' => 'claude-opus-5-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello, Claude']]];
}

/**
 * A token provider counting its calls, its n-th token `sk-ant-oat01-n`.
 */
function countingTokens(): TokenProviderContract
{
    return new class implements TokenProviderContract
    {
        public int $calls = 0;

        public function fetchToken(): AccessToken
        {
            $this->calls++;

            return new AccessToken("sk-ant-oat01-{$this->calls}", time() + 600);
        }
    };
}

/**
 * The provider's tokens kept in the array store, as each process sharing the store keeps them.
 */
function storedTokens(TokenProviderContract $provider): CachedTokens
{
    return new CachedTokens($provider, Cache::store('array'), fn () => app('encrypter'), 'anthropic:token:test');
}

afterEach(function () {
    foreach ($GLOBALS['anthropicProfileDirectories'] ?? [] as $directory) {
        foreach (['configs', 'credentials'] as $folder) {
            array_map(unlink(...), glob("{$directory}/{$folder}/*") ?: []);
            @rmdir("{$directory}/{$folder}");
        }

        @rmdir($directory);
    }

    $GLOBALS['anthropicProfileDirectories'] = [];
});

beforeEach(function () {
    config([
        // the token is kept in the cache, encrypted
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'anthropic.api_key' => null,
        'anthropic.workspace_id' => 'wrkspc_',
        'anthropic.http.laravel_client' => true,
        'anthropic.federation' => [
            'rule_id' => 'fdrl_',
            'organization_id' => '00000000-0000-0000-0000-000000000000',
            'service_account_id' => 'svac_',
            'identity_token' => 'eyJhbGciOiJSUzI1NiIs',
        ],
    ]);
});

test('workload identity federation authenticates the client, the exchange kept off Laravel\'s HTTP client', function () {
    $exchanges = [];
    bindExchange($exchanges);
    Event::fake();
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());
    Anthropic::messages()->create(credentialsCall());

    $exchange = json_decode((string) $exchanges[0]['request']->getBody(), true);

    expect($exchanges)->toHaveCount(1)
        ->and($exchange)->toBe([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => 'eyJhbGciOiJSUzI1NiIs',
            'federation_rule_id' => 'fdrl_',
            'organization_id' => '00000000-0000-0000-0000-000000000000',
            'service_account_id' => 'svac_',
            'workspace_id' => 'wrkspc_',
        ]);

    // only the two API calls went through Laravel's client, with the minted token and not the workspace header
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer sk-ant-oat01-']
        && str_contains($request->header('anthropic-beta')[0] ?? '', 'oauth-2025-04-20')
        && ! $request->hasHeader('anthropic-workspace-id'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'oauth/token'));
});

test('federation wins over laravel/ai\'s key, and over an empty key line', function () {
    $exchanges = [];
    bindExchange($exchanges);
    // the empty line `anthropic:install` writes
    config(['anthropic.api_key' => '', 'ai.providers.anthropic.key' => 'sk-ant-laravel-ai']);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer sk-ant-oat01-'] && ! $request->hasHeader('x-api-key'));
    expect($exchanges)->toHaveCount(1);
});

test('a key wins over federation', function () {
    $exchanges = [];
    bindExchange($exchanges);
    config(['anthropic.api_key' => 'sk-ant-key']);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    Http::assertSent(fn (Request $request): bool => $request->header('x-api-key') === ['sk-ant-key'] && ! $request->hasHeader('Authorization'));
    expect($exchanges)->toBe([]);
});

test('a named connection with a credential of its own takes none of the top level\'s', function () {
    $exchanges = [];
    bindExchange($exchanges);
    config([
        'anthropic.api_key' => 'sk-ant-key',
        'anthropic.connections.wif' => ['federation' => config('anthropic.federation')],
        'anthropic.federation' => [],
    ]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    // the top-level key would win over the connection's federation if the connection inherited it
    Anthropic::connection('wif')->messages()->create(credentialsCall());

    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer sk-ant-oat01-'] && ! $request->hasHeader('x-api-key'));
    expect($exchanges)->toHaveCount(1);
});

test('the token is kept in the cache, so a connection built again exchanges no more', function () {
    $exchanges = [];
    bindExchange($exchanges, 2);
    config(['anthropic.connections.wif' => ['federation' => config('anthropic.federation')]]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection('wif')->messages()->create(credentialsCall());
    // a queue worker forgets its named connections between jobs
    Anthropic::forgetConnection('wif');
    Anthropic::connection('wif')->messages()->create(credentialsCall());

    expect($exchanges)->toHaveCount(1);
});

test('connections with one federation block share one token, and another workspace has its own', function () {
    $exchanges = [];
    bindExchanges($exchanges, exchangeAnswer('sk-ant-oat01-shared'), exchangeAnswer('sk-ant-oat01-other'));
    config(['anthropic.connections' => [
        'long' => ['request_timeout' => 120],
        'own' => ['federation' => config('anthropic.federation'), 'profile_directory' => ''],
        'other' => ['workspace_id' => 'wrkspc_other'],
    ]]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    foreach (['long', 'own', 'other'] as $connection) {
        Anthropic::connection($connection)->messages()->create(credentialsCall());
    }

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-shared', 'Bearer sk-ant-oat01-shared', 'Bearer sk-ant-oat01-shared', 'Bearer sk-ant-oat01-other'])
        ->and($exchanges)->toHaveCount(2)
        ->and(json_decode((string) $exchanges[1]['request']->getBody(), true)['workspace_id'])->toBe('wrkspc_other');
});

test('connections with one federation profile share its token, each directory and profile with its own', function () {
    $exchanges = [];
    $profile = fn (string $workspace): string => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => 'fdrl_', 'identity_token' => ['source' => 'literal', 'token' => 'eyJhbGciOiJSUzI1NiIs']], 'organization_id' => '00000000-0000-0000-0000-000000000000', 'workspace_id' => $workspace]);
    $directory = profileDirectory(['configs/ci.json' => $profile('wrkspc_ci'), 'configs/deploy.json' => $profile('wrkspc_deploy')]);
    $other = profileDirectory(['configs/ci.json' => $profile('wrkspc_elsewhere')]);
    bindExchanges($exchanges, exchangeAnswer('sk-ant-oat01-ci'), exchangeAnswer('sk-ant-oat01-deploy'), exchangeAnswer('sk-ant-oat01-elsewhere'));
    config(['anthropic.connections' => [
        'ci' => ['profile' => 'ci', 'profile_directory' => $directory],
        // the connection's workspace, which a federation profile's token never takes
        'same' => ['profile' => 'ci', 'profile_directory' => $directory, 'workspace_id' => 'wrkspc_connection'],
        'deploy' => ['profile' => 'deploy', 'profile_directory' => $directory],
        'elsewhere' => ['profile' => 'ci', 'profile_directory' => $other],
    ]]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    foreach (['ci', 'same', 'deploy', 'elsewhere'] as $connection) {
        Anthropic::connection($connection)->messages()->create(credentialsCall());
    }

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-ci', 'Bearer sk-ant-oat01-ci', 'Bearer sk-ant-oat01-deploy', 'Bearer sk-ant-oat01-elsewhere'])
        ->and($exchanges)->toHaveCount(3);
});

test('a store that can\'t write leaves other processes a token that works', function () {
    $store = new class extends ArrayStore
    {
        public bool $full = false;

        public function put($key, $value, $seconds): bool
        {
            return $this->full ? throw new RuntimeException('OOM command not allowed') : parent::put($key, $value, $seconds);
        }
    };
    $provider = countingTokens();
    $process = fn (): CachedTokens => new CachedTokens($provider, Cache::repository($store), fn () => app('encrypter'), 'anthropic:token:test');
    $process()->fetchToken();
    // past the advisory point, one process's new token isn't stored
    $this->travel(500)->seconds();
    $store->full = true;
    $refreshed = $process()->fetchToken()->token();
    $stored = $store->get('anthropic:token:test');

    expect($refreshed)->toBe('sk-ant-oat01-2')
        ->and(app('encrypter')->decrypt($stored)['token'])->toBe('sk-ant-oat01-1');
});

test('a store that can\'t write doesn\'t give a replaced token back', function () {
    // Redis over its memory limit: it reads and deletes, and refuses a write
    $store = new class extends ArrayStore
    {
        public bool $full = false;

        public function put($key, $value, $seconds): bool
        {
            return $this->full ? throw new RuntimeException('OOM command not allowed') : parent::put($key, $value, $seconds);
        }
    };
    $tokens = new CachedTokens(countingTokens(), Cache::repository($store), fn () => app('encrypter'), 'anthropic:token:test');
    $refused = $tokens->fetchToken();
    $store->full = true;

    expect($tokens->renew($refused))->toBeTrue()
        ->and($tokens->fetchToken()->token())->toBe('sk-ant-oat01-2');
});

test('a dropped token is dropped for every process', function () {
    $provider = countingTokens();
    storedTokens($provider)->fetchToken();
    storedTokens($provider)->invalidate();

    expect(storedTokens($provider)->fetchToken()->token())->toBe('sk-ant-oat01-2');
});

test('a 401 whose exchange is refused leaves the token for every process, and throws the API\'s own error', function () {
    $exchanges = [];
    // the identity token was good for one exchange
    $reused = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"Authentication failed"}}');
    bindExchanges($exchanges, exchangeAnswer('sk-ant-oat01-first'), $reused);
    config(['anthropic.connections.wif' => ['request_timeout' => 30]]);
    // the errors page: a 401 that "is not a problem with your credential"
    Http::fake(['*' => Http::sequence()
        ->push(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'CORS requests are not allowed for this Organization because of its settings']], 401)
        ->push(CreateResponse::fake()->toArray())]);

    expect(fn () => Anthropic::connection('wif')->messages()->create(credentialsCall()))->toThrow(AuthenticationException::class, 'CORS requests are not allowed for this Organization');

    // another process
    Anthropic::forgetConnection('wif');
    Anthropic::connection('wif')->messages()->create(credentialsCall());

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-first', 'Bearer sk-ant-oat01-first'])
        ->and($exchanges)->toHaveCount(2);
});

test('a 401 sends once more with another token, kept for every process', function (bool $encrypted) {
    $exchanges = [];
    bindExchanges($exchanges, exchangeAnswer('sk-ant-oat01-first'), exchangeAnswer('sk-ant-oat01-second'));
    $encrypted || config(['app.key' => null]);
    Event::fake([KeyWritten::class]);
    Http::fake(['*' => Http::sequence()
        ->push(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)
        ->push(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-first', 'Bearer sk-ant-oat01-second'])
        ->and($exchanges)->toHaveCount(2)
        ->and(Event::dispatched(KeyWritten::class, fn (KeyWritten $event): bool => preg_match('/^anthropic:token:[0-9a-f]+$/', $event->key) === 1)->count())->toBe($encrypted ? 2 : 0);
})->with(['in the app\'s cache' => true, 'in the process, without APP_KEY' => false]);

test('a token in the cache serves a new process past its advisory point while the endpoint is out of reach', function () {
    $exchanges = [];
    $refused = new ConnectException('Connection refused', new GuzzleRequest('POST', 'https://api.anthropic.com/v1/oauth/token'));
    bindExchanges($exchanges, exchangeAnswer('sk-ant-oat01-first', 600), $refused, exchangeAnswer('sk-ant-oat01-second'));
    config(['anthropic.connections.wif' => ['federation' => config('anthropic.federation')]]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection('wif')->messages()->create(credentialsCall());
    // two minutes before it expires: another process, the endpoint out of reach
    $this->travel(500)->seconds();
    Anthropic::forgetConnection('wif');
    Anthropic::connection('wif')->messages()->create(credentialsCall());
    // another process within 10 seconds doesn't try again
    $this->travel(5)->seconds();
    Anthropic::forgetConnection('wif');
    Anthropic::connection('wif')->messages()->create(credentialsCall());
    $tried = count($exchanges);
    // one after does
    $this->travel(10)->seconds();
    Anthropic::forgetConnection('wif');
    Anthropic::connection('wif')->messages()->create(credentialsCall());

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-first', 'Bearer sk-ant-oat01-first', 'Bearer sk-ant-oat01-first', 'Bearer sk-ant-oat01-second'])
        ->and($tried)->toBe(2)
        ->and($exchanges)->toHaveCount(3);
});

test('while another process refreshes the token, the one in the cache goes on', function () {
    $provider = countingTokens();

    storedTokens($provider)->fetchToken();
    $this->travel(500)->seconds();
    $lock = Cache::store('array')->lock('anthropic:token:test:refresh', 30);
    $lock->get();
    $held = storedTokens($provider)->fetchToken()->token();
    $lock->release();
    $refreshed = storedTokens($provider)->fetchToken()->token();
    $kept = storedTokens($provider)->fetchToken()->token();

    expect([$held, $refreshed, $kept, $provider->calls])->toBe(['sk-ant-oat01-1', 'sk-ant-oat01-2', 'sk-ant-oat01-2', 2])
        // and let go of the lock
        ->and(Cache::store('array')->lock('anthropic:token:test:refresh', 30)->get())->toBeTrue();
});

test('a process without a token waits for another one\'s exchange and takes its token', function () {
    Sleep::fake(syncWithCarbon: true);
    $tokens = fn (string $name): TokenProviderContract => new class($name) implements TokenProviderContract
    {
        public int $calls = 0;

        public function __construct(private readonly string $name) {}

        public function fetchToken(): AccessToken
        {
            $this->calls++;

            return new AccessToken("sk-ant-oat01-{$this->name}", time() + 600);
        }
    };
    $ours = $tokens('ours');
    $theirs = $tokens('theirs');
    $held = Cache::store('array')->lock('anthropic:token:test:refresh', 30);
    $held->get();
    // the other process finishes its exchange while this one waits
    Sleep::whenFakingSleep(function () use (&$held, $theirs): void {
        if ($held !== null) {
            $held->release();
            $held = null;
            storedTokens($theirs)->fetchToken();
        }
    });

    $token = storedTokens($ours)->fetchToken();

    expect($token->token())->toBe('sk-ant-oat01-theirs')
        ->and([$ours->calls, $theirs->calls])->toBe([0, 1])
        ->and(Cache::store('array')->lock('anthropic:token:test:refresh', 30)->get())->toBeTrue();
});

test('a process without a token waits longer than 5 seconds only while an exchange is seen to run', function (bool $exchanging, int $least, int $most) {
    Sleep::fake(syncWithCarbon: true);
    $started = now();
    $held = Cache::store('array')->lock('anthropic:token:test:refresh', 60);
    $held->get();
    // without it, a lock that can't be had is a store that fails without saying so
    $exchanging && Cache::store('array')->put('anthropic:token:test:exchanging', true, 60);

    $token = storedTokens(countingTokens())->fetchToken();

    expect($token->token())->toBe('sk-ant-oat01-1')
        ->and($started->diffInSeconds(now()))->toBeGreaterThan($least)->toBeLessThanOrEqual($most);
})->with(['an exchange' => [true, 24, 26], 'a lock alone' => [false, 4, 6]]);

test('a slow exchange is seen by the processes waiting for it, and its token taken', function () {
    Sleep::fake(syncWithCarbon: true);
    $started = now();
    $ours = countingTokens();
    // composed: an exchange that ends after 7 seconds
    $theirs = new class implements TokenProviderContract
    {
        public ?bool $marked = null;

        public function fetchToken(): AccessToken
        {
            $this->marked = Cache::store('array')->has('anthropic:token:test:exchanging');

            return new AccessToken('sk-ant-oat01-theirs', time() + 600);
        }
    };
    $held = Cache::store('array')->lock('anthropic:token:test:refresh', 30);
    $held->get();
    Cache::store('array')->put('anthropic:token:test:exchanging', true, 30);
    Sleep::whenFakingSleep(function () use (&$held, $theirs, $started): void {
        if ($held !== null && $started->diffInSeconds(now()) >= 7) {
            Cache::store('array')->forget('anthropic:token:test:exchanging');
            $held->release();
            $held = null;
            storedTokens($theirs)->fetchToken();
        }
    });

    expect(storedTokens($ours)->fetchToken()->token())->toBe('sk-ant-oat01-theirs')
        ->and($ours->calls)->toBe(0)
        // an exchange marks itself as it runs, and takes the mark away
        ->and($theirs->marked)->toBeTrue()
        ->and(Cache::store('array')->has('anthropic:token:test:exchanging'))->toBeFalse();
});

/**
 * Holds the exchange's lock and mark as another process does, and runs the callback once the seconds given have passed.
 */
function anotherExchange(float $seconds, Closure $then): void
{
    $started = now();
    $held = Cache::store('array')->lock('anthropic:token:test:refresh', 60);
    $held->get();
    Cache::store('array')->put('anthropic:token:test:exchanging', $held->owner(), 60);

    Sleep::whenFakingSleep(function () use (&$held, $started, $seconds, $then): void {
        if ($held !== null && $started->diffInSeconds(now()) >= $seconds) {
            [$lock, $held] = [$held, null];
            $then(function () use ($lock): void {
                Cache::store('array')->forget('anthropic:token:test:exchanging');
                $lock->release();
            });
        }
    });
}

test('the processes that waited for an exchange share its failure, and the next one asks again', function (int $status, bool $text) {
    Sleep::fake(syncWithCarbon: true);
    // Redis keeps a number as text and gives it back so
    $text && Cache::extend('array', fn () => Cache::repository(new class extends ArrayStore
    {
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) ? (string) $value : $value;
        }
    }));
    $failing = new class($status) implements TokenProviderContract
    {
        public function __construct(private readonly int $status) {}

        public function fetchToken(): AccessToken
        {
            throw new OAuthException($this->status, 'Token exchange failed');
        }
    };
    anotherExchange(7, function (Closure $release) use ($failing): void {
        $release();
        rescue(fn () => storedTokens($failing)->fetchToken(), report: false);
    });
    $ours = countingTokens();

    expect(fn () => storedTokens($ours)->fetchToken())->toThrow(fn (OAuthException $exception) => expect($exception->statusCode)->toBe($status)->and($exception->getMessage())->toContain("another process's, failed with status {$status}"))
        ->and($ours->calls)->toBe(0)
        // one that needn't wait tries for itself
        ->and(storedTokens($ours)->fetchToken()->token())->toBe('sk-ant-oat01-1');
})->with(['no answer' => 0, 'refused' => 401, 'to try later' => 503])->with(['a store that keeps types' => false, 'one that keeps text' => true]);

test('a token stored while a process waits ends its wait, whoever holds the lock', function () {
    Sleep::fake(syncWithCarbon: true);
    $started = now();
    anotherExchange(3, function (): void {
        Cache::store('array')->put('anthropic:token:test', app('encrypter')->encrypt(['token' => 'sk-ant-oat01-theirs', 'expires_at' => time() + 600, 'fetched_at' => time()]), 570);
    });
    $ours = countingTokens();

    expect(storedTokens($ours)->fetchToken()->token())->toBe('sk-ant-oat01-theirs')
        ->and($ours->calls)->toBe(0)
        ->and($started->diffInSeconds(now()))->toBeLessThan(5);
});

test('an exchange holds the others off for as long as it can take', function (?int $timeout, int $seconds) {
    $exchanges = [];
    // a client of the app's own, whose timeout only the app knows
    $timeout === null && bindExchange($exchanges);
    config(['anthropic.request_timeout' => $timeout]);
    $tokens = (new ReflectionMethod(ClientBuilder::class, 'credentials'))->invoke(null, app(), config('anthropic'), 'default')->provider();

    expect($tokens)->toBeInstanceOf(CachedTokens::class)
        ->and((new ReflectionProperty(CachedTokens::class, 'exchangeSeconds'))->getValue($tokens))->toBe($seconds);
})->with(['a short timeout' => [5, 6], 'a long one' => [600, 21], 'a client the app bound' => [null, 30]]);

test('the lock of an exchange that died ends before its mark, and a late one leaves the next one\'s mark alone', function () {
    // the processes waiting then take the lock one at a time
    $died = new class implements TokenProviderContract
    {
        /**
         * @var list<bool>
         */
        public array $seen = [];

        public function fetchToken(): AccessToken
        {
            $store = Cache::store('array');
            $this->seen = [$store->lock('anthropic:token:test:refresh', 30)->get()];
            test()->travel(22)->seconds();
            array_push($this->seen, $store->has('anthropic:token:test:exchanging'), $store->lock('anthropic:token:test:refresh', 30)->get());
            $store->put('anthropic:token:test:exchanging', 'the next process', 30);

            return new AccessToken('sk-ant-oat01-late', time() + 600);
        }
    };
    storedTokens($died)->fetchToken();

    expect($died->seen)->toBe([false, true, true])
        ->and(Cache::store('array')->get('anthropic:token:test:exchanging'))->toBe('the next process');
});

test('an exchange refused beside another process\'s gives that one\'s token', function () {
    $racing = new class implements TokenProviderContract
    {
        public function fetchToken(): AccessToken
        {
            // the other process, waiting no longer, spent the identity token first
            Cache::store('array')->put('anthropic:token:test', app('encrypter')->encrypt(['token' => 'sk-ant-oat01-theirs', 'expires_at' => time() + 600, 'fetched_at' => time()]), 570);

            throw new OAuthException(401, 'Token exchange failed with status 401');
        }
    };

    expect(storedTokens($racing)->fetchToken()->token())->toBe('sk-ant-oat01-theirs');
});

test('after a refused exchange, no process asks again in that token\'s place for 10 seconds', function (int $status, int $calls) {
    Sleep::fake(syncWithCarbon: true);
    $provider = new class($status) implements TokenProviderContract
    {
        public int $calls = 0;

        public function __construct(private readonly int $status) {}

        public function fetchToken(): AccessToken
        {
            return $this->calls++ === 0 ? new AccessToken('sk-ant-oat01-1', time() + 600) : throw new OAuthException($this->status, 'Token exchange failed');
        }
    };
    $refused = storedTokens($provider)->fetchToken();
    $renew = function () use ($provider, $refused): bool {
        try {
            return storedTokens($provider)->renew($refused);
        } catch (OAuthException) {
            // one to try later
            return false;
        }
    };
    // a process waiting for the lock while another one's exchange is refused
    $held = Cache::store('array')->lock('anthropic:token:test:refresh', 30);
    $held->get();
    Sleep::whenFakingSleep(function () use (&$held, $renew): void {
        if ($held !== null) {
            $held->release();
            $held = null;
            $renew();
        }
    });

    $results = [$renew(), $renew()];
    $asked = $provider->calls;
    // another token's 401 is its own
    Cache::store('array')->forget('anthropic:token:test');
    $other = rescue(fn (): bool => storedTokens($provider)->renew(new AccessToken('sk-ant-oat01-other')), false, false);
    $this->travel(11)->seconds();
    $results[] = $renew();

    expect([...$results, $other])->toBe([false, false, false, false])
        ->and($asked)->toBe($calls)
        ->and($provider->calls)->toBe($calls + 2);
})->with([
    'refused' => [401, 2],
    // the first call, one for the two that ran at once, and the next one
    'to try later' => [503, 3],
]);

test('the token is stored encrypted, and not past the last 30 seconds of its life', function () {
    storedTokens(countingTokens())->fetchToken();
    $stored = Cache::store('array')->get('anthropic:token:test');
    $this->travel(569)->seconds();
    $kept = Cache::store('array')->has('anthropic:token:test');
    $this->travel(2)->seconds();

    expect($stored)->toBeString()->not->toContain('sk-ant-oat01-1')
        ->and(app('encrypter')->decrypt($stored)['token'])->toBe('sk-ant-oat01-1')
        ->and($kept)->toBeTrue()
        ->and(Cache::store('array')->has('anthropic:token:test'))->toBeFalse();
});

test('the token goes to the store the config names, out of a rolled back transaction\'s reach', function () {
    $exchanges = [];
    bindExchange($exchanges, 2);
    config([
        'cache.stores.tokens' => ['driver' => 'array'],
        // a connection's own
        'anthropic.connections.other' => ['token_store' => 'other-tokens'],
        'cache.stores.other-tokens' => ['driver' => 'array'],
        'anthropic.token_store' => 'tokens',
    ]);
    $written = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        if (preg_match('/^anthropic:token:[0-9a-f]+$/', $event->key) === 1) {
            $written[] = $event->storeName;
        }
    });
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());
    Anthropic::connection('other')->messages()->create(credentialsCall());

    expect($written)->toBe(['tokens', 'other-tokens']);
});

test('an exchange takes at most 20 seconds, less than its lock', function (mixed $timeout, float $seconds) {
    $client = (new ReflectionMethod(ClientBuilder::class, 'exchangeClient'))->invoke(null, app(), ['request_timeout' => $timeout]);

    expect((new ReflectionProperty(GuzzleClient::class, 'config'))->getValue($client)['timeout'])->toBe($seconds);
})->with(['a long request timeout' => [600, 20.0], 'none' => [0, 20.0], 'a short one' => [5, 5.0]]);

test('a refused token another process replaced already is sent again with that one\'s', function () {
    $provider = countingTokens();
    $refusing = storedTokens($provider);
    $refused = $refusing->fetchToken();
    // another process refreshed past its advisory point before this one's 401
    $this->travel(500)->seconds();
    storedTokens($provider)->fetchToken();

    expect($refusing->renew($refused))->toBeTrue()
        ->and($refusing->fetchToken()->token())->toBe('sk-ant-oat01-2')
        ->and($provider->calls)->toBe(2);
});

test('a refused token is replaced once by processes refused together', function () {
    Sleep::fake(syncWithCarbon: true);
    $provider = countingTokens();
    $refused = storedTokens($provider)->fetchToken();
    $held = Cache::store('array')->lock('anthropic:token:test:refresh', 30);
    $held->get();
    // the other process finishes its exchange while this one waits, the refused token stored till then
    Sleep::whenFakingSleep(function () use (&$held, $provider, $refused): void {
        if ($held !== null) {
            $held->release();
            $held = null;
            storedTokens($provider)->renew($refused);
        }
    });

    $waiting = storedTokens($provider);

    expect($waiting->renew($refused))->toBeTrue()
        ->and($waiting->fetchToken()->token())->toBe('sk-ant-oat01-2')
        ->and($provider->calls)->toBe(2);
});

test('a cache store that keeps nothing leaves the token in the process', function () {
    $exchanges = [];
    bindExchange($exchanges);
    config(['cache.stores.nothing' => ['driver' => 'null'], 'cache.default' => 'nothing']);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());
    Anthropic::messages()->create(credentialsCall());

    expect($exchanges)->toHaveCount(1);
});

test('a login profile\'s token stays in its credentials file, and the connection names its workspace', function () {
    $directory = profileDirectory([
        'configs/ci.json' => json_encode(['authentication' => ['type' => 'user_oauth']]),
        'credentials/ci.json' => json_encode(['access_token' => 'sk-ant-oat01-first', 'expires_at' => time() + 3600]),
    ]);
    config(['anthropic.connections.ci' => ['profile' => 'ci', 'profile_directory' => $directory, 'workspace_id' => 'wrkspc_ci']]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection('ci')->messages()->create(credentialsCall());
    // `ant auth login` again
    file_put_contents("{$directory}/credentials/ci.json", json_encode(['access_token' => 'sk-ant-oat01-second', 'expires_at' => time() + 3600]));
    Anthropic::forgetConnection('ci');
    Anthropic::connection('ci')->messages()->create(credentialsCall());

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-first', 'Bearer sk-ant-oat01-second']);
    Http::assertSent(fn (Request $request): bool => $request->header('anthropic-workspace-id') === ['wrkspc_ci']);
});

test('a cache store out of reach keeps the token in the process', function () {
    $exchanges = [];
    bindExchange($exchanges);
    Cache::extend('unreachable', fn () => Cache::repository(new class extends ArrayStore
    {
        public function get($key): mixed
        {
            throw new RuntimeException('Connection refused');
        }

        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('Connection refused');
        }

        public function forget($key): bool
        {
            throw new RuntimeException('Connection refused');
        }

        public function lock($name, $seconds = 0, $owner = null): Lock
        {
            throw new RuntimeException('Connection refused');
        }
    }));
    config(['cache.stores.unreachable' => ['driver' => 'unreachable'], 'cache.default' => 'unreachable']);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());
    Anthropic::messages()->create(credentialsCall());

    expect(sentTokens())->toBe(['Bearer sk-ant-oat01-', 'Bearer sk-ant-oat01-'])
        ->and($exchanges)->toHaveCount(1);
});

test('a federation profile sends no workspace header, the connection\'s neither', function () {
    $exchanges = [];
    bindExchange($exchanges);
    $directory = profileDirectory([
        // the reference's federation profile, its identity token given literally
        'configs/ci.json' => json_encode([
            'version' => '1.0',
            'authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => 'fdrl_', 'service_account_id' => 'svac_', 'identity_token' => ['source' => 'literal', 'token' => 'eyJhbGciOiJSUzI1NiIs']],
            'organization_id' => '00000000-0000-0000-0000-000000000000',
            'workspace_id' => 'wrkspc_profile',
        ]),
    ]);
    config(['anthropic.federation' => [], 'anthropic.profile' => 'ci', 'anthropic.profile_directory' => $directory]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    expect(json_decode((string) $exchanges[0]['request']->getBody(), true)['workspace_id'])->toBe('wrkspc_profile');
    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer sk-ant-oat01-'] && ! $request->hasHeader('anthropic-workspace-id'));
});

test('half a federation block names what it lacks, and the exchange client must be one', function () {
    config(['anthropic.federation.identity_token' => null]);

    expect(fn () => Anthropic::messages())->toThrow(ApiKeyIsMissing::class, '[federation] block lacks identity_token_file or identity_token');

    // a named connection says so too
    config(['anthropic.connections.half' => ['federation' => ['rule_id' => 'fdrl_']]]);

    expect(fn () => Anthropic::connection('half'))->toThrow(ApiKeyIsMissing::class, 'The Anthropic [half] connection\'s [federation] block lacks organization_id, identity_token_file or identity_token');

    // laravel/ai's key doesn't stand in for it
    config(['ai.providers.anthropic.key' => 'sk-ant-laravel-ai']);
    app()->forgetInstance(ClientContract::class);

    expect(fn () => Anthropic::connection('default')->messages())->toThrow(ApiKeyIsMissing::class, '[federation] block lacks identity_token_file or identity_token');

    config(['anthropic.federation' => ['rule_id' => 'fdrl_', 'organization_id' => '00000000-0000-0000-0000-000000000000', 'service_account_id' => 'svac_', 'identity_token' => 'eyJhbGciOiJSUzI1NiIs']]);
    app()->instance(ClientBuilder::EXCHANGE_HTTP_CLIENT, 'not a client');
    app()->forgetInstance(ClientContract::class);

    expect(fn () => Anthropic::connection('default')->messages())->toThrow(InvalidArgumentException::class, 'bind a Psr');
});

test('about names the credential\'s kind', function () {
    config(['anthropic.profile' => 'ci', 'anthropic.federation' => []]);
    expect(About::data(app())['Credential'])->toBe('profile');

    config(['anthropic.profile' => null, 'anthropic.federation' => ['rule_id' => 'fdrl_', 'organization_id' => '00000000-0000-0000-0000-000000000000', 'service_account_id' => 'svac_', 'identity_token_file' => '/var/run/secrets/anthropic.com/token']]);
    expect(About::data(app())['Credential'])->toBe('workload identity federation');
});

test('a profile authenticates the client, and a named profile that\'s missing throws', function () {
    $directory = profileDirectory([
        'configs/ci.json' => json_encode(['authentication' => ['type' => 'user_oauth'], 'workspace_id' => 'wrkspc_profile']),
        'credentials/ci.json' => json_encode(['access_token' => 'sk-ant-oat01-']),
    ]);
    // the directory from the config, as a cached config keeps it
    config(['anthropic.federation' => [], 'anthropic.profile' => 'ci', 'anthropic.profile_directory' => $directory]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    // a login profile names its own workspace on every request, not the config's
    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer sk-ant-oat01-'] && $request->header('anthropic-workspace-id') === ['wrkspc_profile']);

    config(['anthropic.connections.missing' => ['profile' => 'production']]);

    expect(fn () => Anthropic::connection('missing')->messages())->toThrow(ClientArgumentException::class, 'The profile production is missing');
});

test('federation needs no service account, since the rule names it', function () {
    $exchanges = [];
    bindExchange($exchanges);
    // the unset variable's value
    config(['anthropic.federation.service_account_id' => null]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(credentialsCall());

    expect(json_decode((string) $exchanges[0]['request']->getBody(), true))->not->toHaveKey('service_account_id');
});

test('half a federation block is no credential', function (string $missing) {
    config(["anthropic.federation.{$missing}" => null]);

    expect(ClientBuilder::hasCredential(config('anthropic')))->toBeFalse();
})->with(['rule_id', 'organization_id', 'identity_token']);
