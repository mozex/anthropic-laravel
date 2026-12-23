<?php

declare(strict_types=1);

namespace Anthropic\Laravel;

use Anthropic\Client;
use Anthropic\Credentials\Credentials;
use Anthropic\Credentials\WorkloadIdentity;
use Anthropic\Factory;
use Anthropic\Laravel\Budgets\ResumeApprovals;
use Anthropic\Laravel\Exceptions\ApiKeyIsMissing;
use Anthropic\Laravel\Ledger\RecordsStreamUsage;
use Anthropic\Laravel\Middleware\AddsToContext;
use Anthropic\Laravel\Middleware\DispatchesEvents;
use Anthropic\Laravel\Middleware\RecordsInTelescope;
use Anthropic\Laravel\Support\CachedTokens;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use Anthropic\Platforms\Platform;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Context\Repository as Context;
use InvalidArgumentException;
use Laravel\Nightwatch\Core as Nightwatch;
use Laravel\Telescope\Telescope;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;

/**
 * Builds a client from one connection's settings: the top-level keys of `config/anthropic.php` for the default
 * connection, a named connection's merged over them for another.
 *
 * @internal
 */
class ClientBuilder
{
    /**
     * The container binding of the PSR-18 client the token exchanges go through, when an app binds one; else a plain
     * Guzzle client with the connection's timeouts, at most 20 seconds. Never the requests' own client: Laravel's HTTP
     * client and Telescope would record the identity token and the minted one.
     */
    public const EXCHANGE_HTTP_CLIENT = 'anthropic.credentials.http_client';

    /**
     * The longest an exchange may take: one process's holds the others off for a second more.
     */
    private const EXCHANGE_TIMEOUT = 20.0;

    /**
     * How long an exchange through a client the app bound holds the others off, its timeout being the app's.
     */
    private const BOUND_CLIENT_SECONDS = 30;

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function make(Container $app, #[SensitiveParameter] array $config, string $connection = 'default', ?Platform $platform = null): Client
    {
        $apiKey = $config['api_key'] ?? null;
        $authToken = self::nonBlankString($config['auth_token'] ?? null);
        $baseUri = self::nonBlankString($config['base_uri'] ?? null);
        // A platform brings its own credential, and a key or token wins over OAuth credentials; an empty key line, as
        // `anthropic:install` writes one, is no key.
        $credentials = $platform === null && self::nonBlankString($apiKey) === null && $authToken === null ? self::credentials($app, $config, $connection) : null;

        if (! is_string($apiKey) && $authToken === null && $platform === null && $credentials === null) {
            throw ApiKeyIsMissing::create();
        }

        if (self::maxResumes($config) > 0 && self::fallbackModels($config) !== []) {
            throw new InvalidArgumentException("The Anthropic [{$connection}] connection has both max_resumes and fallback_models, which can't be combined: turn one off (a connection of its own can set max_resumes to 0 or fallback_models to []), or send the `fallbacks` parameter for refusals.");
        }

        $approvals = new ResumeApprovals;
        $factory = (new Factory)->withConfig([
            'api_key' => $apiKey,
            'auth_token' => $authToken,
            // OAuth credentials carry their workspace, when one goes as the header (credentials())
            'workspace_id' => $credentials === null ? ($config['workspace_id'] ?? null) : null,
            'api_version' => $config['api_version'] ?? null,
            // laravel/ai's URL (withLaravelAi()) is the full API root, /v1 included; ANTHROPIC_BASE_URL leaves it out.
            'base_uri' => $baseUri,
            'base_url' => $baseUri === null ? ($config['base_url'] ?? null) : null,
            'betas' => self::betas($config['beta'] ?? []),
            'max_retries' => $config['max_retries'] ?? null,
            'max_resumes' => $config['max_resumes'] ?? null,
            'middleware' => self::middleware($app, $config, $connection, $approvals),
            'http_client' => self::httpClient($app, $config),
            // Applied last, so a header set here wins over the ones the keys above produce.
            'headers' => $config['headers'] ?? [],
        ])->withStreamCompletionHandler(self::streamUsage($app, $config, $connection)(...));

        // the config's limit again (validated above), with the enforced budgets' say before each resume
        if (($resumes = self::maxResumes($config)) > 0) {
            $factory = $factory->withAutoResume($resumes, $approvals->allows(...));
        }

        if ($platform !== null) {
            $factory = $factory->withPlatform($platform);
        }

        if ($credentials !== null) {
            $factory = $factory->withCredentials($credentials);
        }

        return $factory->make();
    }

    /**
     * The default connection's settings with laravel/ai's Anthropic key and URL, as a pair, when this package has no
     * credential of its own; the settings as they are otherwise. Only the default connection's settings go through
     * it, so a named connection without a key never takes the app's.
     *
     * @param  array<array-key, mixed>  $config
     * @return array<array-key, mixed>
     */
    public static function withLaravelAi(#[SensitiveParameter] array $config): array
    {
        // half a federation block is a mistake to name, never a reason to take another key
        if (self::hasCredential($config) || self::missingFederation($config) !== []) {
            return $config;
        }

        $laravelAi = config('ai.providers.anthropic');

        if (! is_array($laravelAi) || self::nonBlankString($laravelAi['key'] ?? null) === null) {
            return $config;
        }

        return [...$config, 'api_key' => $laravelAi['key'], 'base_uri' => self::nonBlankString($laravelAi['url'] ?? null)];
    }

    /**
     * The request timeout in seconds: `request_timeout`, or 30 when it's missing, blank (an empty
     * `ANTHROPIC_REQUEST_TIMEOUT=` line) or not a number. 0 is Guzzle's "no timeout".
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function requestTimeout(#[SensitiveParameter] array $config): float
    {
        return is_numeric($config['request_timeout'] ?? null) ? (float) $config['request_timeout'] : 30.0;
    }

    /**
     * The `max_resumes` limit, 0 for none; a value that isn't a whole number is the client's to refuse.
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function maxResumes(#[SensitiveParameter] array $config): int
    {
        $resumes = $config['max_resumes'] ?? null;

        return is_int($resumes) || (is_string($resumes) && ctype_digit(trim($resumes))) ? max(0, (int) $resumes) : 0;
    }

    /**
     * The `fallback_models` list, trimmed, without blank entries.
     *
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    public static function fallbackModels(#[SensitiveParameter] array $config): array
    {
        $models = $config['fallback_models'] ?? [];

        // A config written by hand as env('ANTHROPIC_FALLBACK_MODELS') gives the comma-separated string itself.
        if (is_string($models)) {
            $models = explode(',', $models);
        }

        return array_values(array_filter(array_map(
            static fn (mixed $model): string => is_string($model) ? trim($model) : '',
            is_array($models) ? $models : [],
        )));
    }

    /**
     * Whether the settings carry a credential of any kind `credentialKind()` names. An empty `ANTHROPIC_API_KEY=`
     * line, as `anthropic:install` writes one, is no credential.
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function hasCredential(#[SensitiveParameter] array $config): bool
    {
        return self::credentialKind($config) !== null;
    }

    /**
     * The OAuth credentials the settings name: the `profile` (from `profile_directory`, else the client's own
     * places), else workload identity federation with the rule, the organization and an identity token (the service
     * account when it's set); null without either. A named profile that's missing throws, and so does half a federation
     * block. A federation token is kept in the app's cache (the store `token_store` names, else the default one), so every
     * request, job and worker shares it, and is scoped to its workspace when it's minted, so no workspace goes as the
     * header; a login profile's token is in the credentials file every process reads already, and its workspace, else the
     * connection's, goes as the header.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function credentials(Container $app, #[SensitiveParameter] array $config, string $connection): ?Credentials
    {
        $profile = self::nonBlankString($config['profile'] ?? null);
        $federation = self::federation($config);
        $workspace = self::nonBlankString($config['workspace_id'] ?? null);

        if ($profile === null && $federation === null) {
            $missing = self::missingFederation($config);

            return $missing === [] ? null : throw ApiKeyIsMissing::forFederation($connection, $missing);
        }

        $exchange = self::exchangeClient($app, $config);
        $credentials = $profile !== null
            ? Credentials::fromProfile($profile, self::nonBlankString($config['profile_directory'] ?? null), $exchange)
            : Credentials::workloadIdentity(
                federationRuleId: $federation['rule_id'],
                organizationId: $federation['organization_id'],
                serviceAccountId: $federation['service_account_id'],
                identityTokenFile: $federation['identity_token_file'],
                identityToken: $federation['identity_token_file'] === null ? $federation['identity_token'] : null,
                workspaceId: $workspace,
                httpClient: $exchange,
            );

        if ($credentials === null) {
            return null;
        }

        $provider = $credentials->provider()->provider();

        if (! $provider instanceof WorkloadIdentity) {
            return $workspace === null || array_key_exists('anthropic-workspace-id', $credentials->headers())
                ? $credentials
                : Credentials::token($credentials->provider(), [...$credentials->headers(), 'anthropic-workspace-id' => $workspace], $credentials->baseUrl());
        }

        // the key names what the token is for, never the identity token itself: not the connection either, since those with
        // the same block share the token, and an identity token can be good for one exchange; nor the connection's workspace
        // beside a profile, whose token never takes it
        $key = 'anthropic:token:'.hash('sha256', (string) json_encode([$profile, self::nonBlankString($config['profile_directory'] ?? null), $federation === null ? null : [...$federation, 'identity_token' => hash('sha256', (string) $federation['identity_token'])], $profile === null ? $workspace : null]));

        return Credentials::token(new CachedTokens($provider, $app->make(CacheFactory::class)->store(self::nonBlankString($config['token_store'] ?? null)), fn (): Encrypter => $app->make(Encrypter::class), $key, $app->bound(self::EXCHANGE_HTTP_CLIENT) ? self::BOUND_CLIENT_SECONDS : (int) ceil(self::exchangeTimeout($config)) + 1), $credentials->headers(), $credentials->baseUrl());
    }

    /**
     * The client the token exchanges go through: one bound under `EXCHANGE_HTTP_CLIENT`, else a plain Guzzle client
     * with the connection's timeouts, at most 20 seconds (0, no timeout, is 20 too).
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function exchangeClient(Container $app, #[SensitiveParameter] array $config): ClientInterface
    {
        if ($app->bound(self::EXCHANGE_HTTP_CLIENT)) {
            $client = $app->make(self::EXCHANGE_HTTP_CLIENT);

            return $client instanceof ClientInterface ? $client : throw new InvalidArgumentException('The ['.self::EXCHANGE_HTTP_CLIENT.'] binding is the PSR-18 client the token exchanges go through: bind a Psr\\Http\\Client\\ClientInterface.');
        }

        $options = ['timeout' => self::exchangeTimeout($config)];
        $connectTimeout = $config['connect_timeout'] ?? null;

        if (is_numeric($connectTimeout) && (float) $connectTimeout > 0) {
            $options['connect_timeout'] = (float) $connectTimeout;
        }

        return new GuzzleClient($options);
    }

    /**
     * The longest an exchange takes: the request timeout, at most 20 seconds.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function exchangeTimeout(#[SensitiveParameter] array $config): float
    {
        $timeout = self::requestTimeout($config);

        return $timeout > 0 ? min($timeout, self::EXCHANGE_TIMEOUT) : self::EXCHANGE_TIMEOUT;
    }

    /**
     * What authenticates the settings, for `about` and the doctor: a key, a token, a profile, workload identity
     * federation; null without any.
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function credentialKind(#[SensitiveParameter] array $config): ?string
    {
        return match (true) {
            self::nonBlankString($config['api_key'] ?? null) !== null => 'API key',
            self::nonBlankString($config['auth_token'] ?? null) !== null => 'auth token',
            self::nonBlankString($config['profile'] ?? null) !== null => 'profile',
            self::federation($config) !== null => 'workload identity federation',
            default => null,
        };
    }

    /**
     * The keys a `federation` block that's partly filled still needs; none when it's empty or complete.
     *
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    public static function missingFederation(#[SensitiveParameter] array $config): array
    {
        $federation = is_array($config['federation'] ?? null) ? $config['federation'] : [];
        $set = array_filter(['rule_id', 'organization_id', 'service_account_id', 'identity_token_file', 'identity_token'], fn (string $key): bool => self::nonBlankString($federation[$key] ?? null) !== null);

        if ($set === []) {
            return [];
        }

        $missing = array_values(array_diff(['rule_id', 'organization_id'], $set));

        if (array_intersect(['identity_token_file', 'identity_token'], $set) === []) {
            $missing[] = 'identity_token_file or identity_token';
        }

        return $missing;
    }

    /**
     * The `federation` block when it's complete, its blank values as null.
     *
     * @param  array<array-key, mixed>  $config
     * @return array{rule_id: string, organization_id: string, service_account_id: ?string, identity_token_file: ?string, identity_token: ?string}|null
     */
    private static function federation(#[SensitiveParameter] array $config): ?array
    {
        $federation = is_array($config['federation'] ?? null) ? $config['federation'] : [];
        $rule = self::nonBlankString($federation['rule_id'] ?? null);
        $organization = self::nonBlankString($federation['organization_id'] ?? null);
        $serviceAccount = self::nonBlankString($federation['service_account_id'] ?? null);
        $file = self::nonBlankString($federation['identity_token_file'] ?? null);
        $token = self::nonBlankString($federation['identity_token'] ?? null);

        if ($rule === null || $organization === null || ($file === null && $token === null)) {
            return null;
        }

        return ['rule_id' => $rule, 'organization_id' => $organization, 'service_account_id' => $serviceAccount, 'identity_token_file' => $file, 'identity_token' => $token];
    }

    /**
     * The client's middleware: the refusal fallback, then the events (so each fallback attempt is an event of its
     * own), Context (with `context`) and Telescope (with `http.telescope`), then the connection's own `middleware`,
     * class names the container resolves or callables.
     *
     * @param  array<array-key, mixed>  $config
     * @return list<callable>
     */
    private static function middleware(Container $app, #[SensitiveParameter] array $config, string $connection, ResumeApprovals $approvals): array
    {
        $middleware = [];
        $fallbackModels = self::fallbackModels($config);

        if ($fallbackModels !== []) {
            // No shared FallbackState: a worker's singleton would pin every user to a fallback after one refusal.
            $middleware[] = new RefusalFallbackMiddleware($fallbackModels);
        }

        $http = is_array($config['http'] ?? null) ? $config['http'] : [];

        if ($app->bound(Dispatcher::class)) {
            $middleware[] = new DispatchesEvents(static fn (): Dispatcher => $app->make(Dispatcher::class), $connection, ($http['laravel_events'] ?? null) === true, $approvals);
        }

        // Inside the fallback, like the events, so each attempt and each fallback hop is recorded on its own.
        if (($config['context'] ?? null) === true) {
            $middleware[] = new AddsToContext(static fn (): Context => $app->make(Context::class));
        }

        if (($http['telescope'] ?? null) === true && class_exists(Telescope::class)) {
            $middleware[] = new RecordsInTelescope;
        }

        return [
            ...$middleware,
            ...self::resolveMiddleware($app, $config['middleware'] ?? [], 'Each anthropic.middleware entry must be a client middleware: an invokable class name or a callable.'),
        ];
    }

    /**
     * What a stream used, recorded once it ends or is dropped.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function streamUsage(Container $app, #[SensitiveParameter] array $config, string $connection): RecordsStreamUsage
    {
        return new RecordsStreamUsage(
            static fn (): ?Dispatcher => $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
            $connection,
            ($config['context'] ?? null) === true ? static fn (): Context => $app->make(Context::class) : null,
        );
    }

    /**
     * The Guzzle client, with the connection's timeouts and `http` settings.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function httpClient(Container $app, #[SensitiveParameter] array $config): GuzzleClient
    {
        $options = ['timeout' => self::requestTimeout($config)];
        $connectTimeout = $config['connect_timeout'] ?? null;

        if (is_numeric($connectTimeout) && (float) $connectTimeout > 0) {
            $options['connect_timeout'] = (float) $connectTimeout;
        }

        $http = is_array($config['http'] ?? null) ? $config['http'] : [];
        $laravelClient = ($http['laravel_client'] ?? null) === true;
        $stack = HandlerStack::create();

        foreach (self::resolveMiddleware($app, $http['middleware'] ?? [], 'Each anthropic.http.middleware entry must be a Guzzle middleware: an invokable class name or a callable.') as $middleware) {
            $stack->push($middleware);
        }

        // Nightwatch records Laravel's HTTP client through its global middleware, which laravel_client already runs,
        // so it's attached here only without it. Its Core is bound once its provider is registered, enabled or not.
        // Resolved on each attempt, as Laravel's own client does: Guzzle keeps the stack it resolved, and Nightwatch
        // decides there whether it's paused by Nightwatch::ignore().
        if (! $laravelClient && ($http['nightwatch'] ?? true) !== false && class_exists(Nightwatch::class)
            && $app->bound(Nightwatch::class) && config('nightwatch.enabled', true) !== false) {
            $stack->unshift(static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($app, $handler) {
                $nightwatch = new HandlerStack($handler);
                $nightwatch->push($app->make(Nightwatch::class)->guzzleMiddleware());

                return $nightwatch($request, $options);
            });
        }

        if ($laravelClient) {
            // Innermost, and built on each attempt from the HTTP factory of that moment, so an Http::fake() or
            // Http::preventStrayRequests() set after the client was built still applies, and the app's own
            // middleware runs before the fake answers. Laravel's own events come from DispatchesEvents, in pairs.
            $stack->push(static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($app, $handler) {
                $http = $app->make(HttpFactory::class);
                $pending = $http->createPendingRequest();
                $laravel = new HandlerStack($handler);

                foreach ($http->getGlobalMiddleware() as $global) {
                    if (is_callable($global)) {
                        $laravel->push($global);
                    }
                }

                $laravel->push($pending->buildRecorderHandler());
                $laravel->push($pending->buildStubHandler());

                // A GET's parameters, which Http::assertSent() reads as the request's data; a JSON body is read as sent.
                parse_str($request->getMethod() === 'GET' ? $request->getUri()->getQuery() : '', $data);

                // Two options every request of Laravel's own client carries, which Laravel 12 reads without a default
                // (its recorder and stub handlers the data, Http::fake()'s answer the stats callback); 13.30 has defaults.
                return $laravel($request, $options + ['laravel_data' => $data, 'on_stats' => static function (): void {}]);
            });
        }

        $options['handler'] = $stack;

        return new GuzzleClient($options);
    }

    /**
     * The `beta` list without the entries that aren't strings, which the package has always skipped (the client's
     * `withConfig()` throws on them).
     */
    private static function betas(mixed $beta): mixed
    {
        return is_array($beta) ? array_filter($beta, is_string(...)) : $beta;
    }

    /**
     * A config list of middleware, class names resolved from the container; one class name alone counts as a list.
     * An entry that resolves to no callable throws the given message.
     *
     * @return list<callable>
     */
    private static function resolveMiddleware(Container $app, mixed $entries, string $error): array
    {
        if (is_string($entries)) {
            $entries = [$entries];
        }

        $middleware = [];

        foreach (is_array($entries) ? $entries : [] as $entry) {
            $resolved = is_string($entry) ? $app->make($entry) : $entry;

            if (! is_callable($resolved)) {
                throw new InvalidArgumentException($error);
            }

            $middleware[] = $resolved;
        }

        return $middleware;
    }

    /**
     * A config value that is a non-blank string, trimmed, or null.
     */
    private static function nonBlankString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
