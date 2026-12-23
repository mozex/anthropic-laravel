<?php

declare(strict_types=1);

namespace Anthropic\Laravel;

use Anthropic\Contracts\ClientContract;
use Anthropic\Contracts\Resources\OrganizationContract;
use Anthropic\Exceptions\InvalidArgumentException as PlatformArgumentException;
use Anthropic\Laravel\Budgets\Budget;
use Anthropic\Laravel\Exceptions\ApiKeyIsMissing;
use Anthropic\Laravel\Ledger\Attribution;
use Anthropic\Laravel\Schema\Schema;
use Anthropic\Laravel\Testing\AnthropicFake;
use Anthropic\Platforms\Aws;
use Anthropic\Platforms\Bedrock;
use Anthropic\Platforms\BedrockMantle;
use Anthropic\Platforms\Foundry;
use Anthropic\Platforms\GoogleCloud;
use Anthropic\Platforms\Platform;
use Anthropic\Platforms\Vertex;
use Anthropic\Tools\Mcp\Mcp;
use Anthropic\Tools\Mcp\McpServer;
use Anthropic\Tools\Mcp\McpTool;
use Anthropic\Tools\Tool;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MultipleInstanceManager;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Laravel\Mcp\Client as McpClient;
use Laravel\Mcp\Client\Primitives\Tool as McpClientTool;
use Laravel\Mcp\Exceptions\ClientException as McpClientException;
use Laravel\Mcp\Facades\Mcp as LaravelMcp;
use RuntimeException;
use SensitiveParameter;

/**
 * The facade's root: the default connection (the top-level keys of `config/anthropic.php`), the named ones under
 * `connections`, each inheriting what it doesn't set, and clients for a key of the app's choosing. Each connection is a
 * `Connection`: the PHP client plus Laravel's methods, such as `batch()`. Calls it doesn't know go to the default
 * connection.
 *
 * @mixin Connection
 */
class AnthropicManager extends MultipleInstanceManager
{
    use Macroable {
        __call as macroCall;
    }

    /**
     * The name of the connection the top-level keys configure.
     */
    public const DEFAULT = 'default';

    /**
     * The drivers that send a connection to a cloud platform.
     */
    public const PLATFORM_DRIVERS = ['foundry', 'aws', 'bedrock-mantle', 'bedrock', 'google-cloud', 'vertex'];

    /**
     * The names of the manager's own clients, which `connections` can't use.
     */
    private const RESERVED = ['organization', 'enterprise', 'compliance'];

    /**
     * The fake every connection answers from, once `Anthropic::fake()` hands it over.
     */
    private ?AnthropicFake $fake = null;

    /**
     * The organization, enterprise and compliance clients, by name.
     *
     * @var array<string, ClientContract>
     */
    private array $keyed = [];

    private string $default = self::DEFAULT;

    /**
     * The named connection's client; the default one without a name.
     */
    public function connection(?string $name = null): Connection
    {
        /** @var Connection */
        return $this->instance($name);
    }

    /**
     * The named connection's client, from the fake once `Anthropic::fake()` handed it over.
     *
     * @param  string|null  $name
     */
    public function instance($name = null): mixed
    {
        $name = $name ?: $this->getDefaultInstance();

        if (in_array($name, self::RESERVED, true)) {
            throw new InvalidArgumentException("[{$name}] is the manager's own client: call Anthropic::{$name}(), not Anthropic::connection('{$name}').");
        }

        if ($this->fake instanceof AnthropicFake) {
            // A name the config doesn't hold throws under the fake too, so a typo can't pass in tests.
            if ($this->getInstanceConfig($name) === null) {
                throw new InvalidArgumentException("Instance [{$name}] is not defined.");
            }

            return new Connection($this->fake->onConnection($name), $name);
        }

        return parent::instance($name);
    }

    /**
     * A client of the default connection's settings with another API key, such as a tenant's. A new one on every call,
     * never cached, so a key never outlives the request or job it was meant for; a batch sent through it keeps the key,
     * encrypted, in its poll job until the batch ends. It sends no `workspace_id`: the default one belongs to the app's
     * key, and the API answers another key sent with it with a 404.
     */
    public function withApiKey(#[SensitiveParameter] string $apiKey): Connection
    {
        // A tenant's empty key column would otherwise build a client that sends no credential at all.
        if (trim($apiKey) === '') {
            throw ApiKeyIsMissing::forTenant();
        }

        $client = $this->fake instanceof AnthropicFake
            ? $this->fake->onConnection(self::DEFAULT)
            : ClientBuilder::make($this->app, [...$this->defaultSettings(), 'api_key' => $apiKey, 'auth_token' => null, 'workspace_id' => null], self::DEFAULT);

        // The connection keeps the key, so a batch sent through it is polled with it too.
        return new Connection($client, self::DEFAULT, $apiKey);
    }

    /**
     * Bills the calls after this one, in this request or job and the jobs it dispatches, to `$billable`, tagged with
     * `$feature`, in the usage ledger and `UsageRecorded`: `Anthropic::for($user, feature: 'summaries')->messages()`.
     * Kept in hidden Context, so it stays out of the logs; `Anthropic::for(null)` clears it.
     */
    public function for(?Model $billable, ?string $feature = null): static
    {
        Attribution::set($billable, $feature);

        return $this;
    }

    /**
     * A token budget under this key: `Anthropic::budget('user:'.$user->id)->perDay(200_000)->enforce()`.
     */
    public function budget(string $key): Budget
    {
        return new Budget($key);
    }

    /**
     * A tool Claude can call: a class name resolved from the container (so its constructor gets its dependencies, and a
     * test can swap it while the definition stays the class's), an invokable object, or a closure with its name.
     * `Anthropic::tool(GetWeather::class)->toArray()` goes in the request's `tools`, and `->result($block)` answers its
     * `tool_use`. An `input_schema` option can be an array or `Type` that `Schema::of()` takes (a schema, property
     * types, rules), not a class: a tool class's input comes from its `__invoke()`.
     *
     * @param  class-string|object  $tool
     * @param  array<string, mixed>  $options  any other key of the definition, as `Tool::make()` takes them
     */
    public function tool(string|object $tool, ?string $name = null, ?string $description = null, array $options = []): Tool
    {
        $inputSchema = $options['input_schema'] ?? null;

        if (is_array($inputSchema) || $inputSchema instanceof Type) {
            $options['input_schema'] = Schema::of($inputSchema);
        }

        if ($tool instanceof Closure) {
            if ($name === null) {
                throw new InvalidArgumentException("A closure tool needs its name: Anthropic::tool(\$closure, name: 'get_weather').");
            }

            return Tool::make($name, $tool, $description, $options);
        }

        if (is_object($tool)) {
            return Tool::fromClass($tool, $name, $description, $options);
        }

        $instance = $this->app->make($tool);

        // a container binding can resolve a name to anything
        if (! is_object($instance)) {
            throw new InvalidArgumentException("The container resolved the tool [{$tool}] to ".get_debug_type($instance).', not an object.');
        }

        // a binding's alias (`weather.tool`) names no class to read the definition from: the instance's class is it
        $definition = class_exists($tool) || interface_exists($tool) ? $tool : $instance;

        return Tool::fromClass($definition, $name, $description, $options, $instance);
    }

    /**
     * Tools for the tool runner from a laravel/mcp client, or the name it's registered or configured under: each tool
     * the client lists and allows, its calls made through the client, so its auth and its mirrored parameters go with
     * each one. The client connects to its server here, to list the tools. A tool the API would refuse (its name, or a
     * schema that isn't an object's) is left out with a warning in the log, since a server can add one any day and it
     * would fail every request.
     *
     * @param  array<string, mixed>  $options  every tool's other definition keys, as `Mcp::tool()` takes them
     * @param  string  $prefix  put before each tool's name for Claude (`github_`): the API takes a name once, and two
     *                          servers can share one
     * @return list<McpTool>
     */
    public function mcpTools(McpClient|string $client, array $options = [], string $prefix = ''): array
    {
        if (! class_exists(McpClient::class)) {
            throw new InvalidArgumentException('Anthropic::mcpTools() reads an MCP client of laravel/mcp: composer require laravel/mcp.');
        }

        $client = is_string($client) ? LaravelMcp::client($client) : $client;
        $tools = [];

        foreach ($client->tools() as $tool) {
            $refused = match (true) {
                preg_match(Tool::NAME, $prefix.$tool->name) !== 1 => 'the API takes a tool name of 1 to 128 letters, digits, underscores and hyphens',
                ($tool->inputSchema['type'] ?? null) !== 'object' => 'its inputSchema is no object schema',
                default => null,
            };

            if ($refused !== null) {
                Log::warning("Anthropic::mcpTools() left out the [{$prefix}{$tool->name}] MCP tool: {$refused}.");

                continue;
            }

            $tools[] = Mcp::tool(
                ['name' => $tool->name, 'description' => $tool->description, 'inputSchema' => $tool->inputSchema],
                fn (string $name, array $arguments): array => self::callMcpTool($tool, $arguments),
                $options,
                $prefix,
            );
        }

        return $tools;
    }

    /**
     * An MCP server for Claude's MCP connector, which calls it from Anthropic's side: a path of this app's (the route
     * given to laravel/mcp's `Mcp::web()`, such as `/mcp/weather`) on `APP_URL`, never on the request's host, which the
     * client sends and the token would go to; or a full URL. It must be public over https. The name is the path's last
     * part unless given; the token, such as a short-lived Sanctum token, goes as the server's `authorization_token`.
     */
    public function mcpServer(string $server, #[SensitiveParameter] ?string $token = null, ?string $name = null): McpServer
    {
        $base = $this->config->get('app.url');
        $base = is_string($base) ? $base : '';
        $url = str_contains($server, '://') ? $server : rtrim($base, '/').'/'.ltrim($server, '/');

        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new InvalidArgumentException("The MCP connector reaches a server only at a public https:// URL, and [{$server}] isn't one: set APP_URL to the app's public https address, or pass the full https URL.");
        }

        // a name given blank is the client's to refuse
        $name ??= basename((string) parse_url($url, PHP_URL_PATH)) ?: throw new InvalidArgumentException("The MCP server at [{$server}] has no path to name it by: pass its name with name:.");

        return new McpServer($url, $name, $token);
    }

    /**
     * Calls an MCP tool through its client, and hands the result over in MCP's shape. A client's failure names the
     * server's URL, which can hold a key, and Claude reads what a tool throws, so it's rethrown without it.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function callMcpTool(McpClientTool $tool, array $arguments): array
    {
        try {
            $result = $tool->call($arguments);
        } catch (McpClientException $exception) {
            throw new RuntimeException("The [{$tool->name}] MCP tool's server failed the call.", previous: $exception);
        }

        return ['content' => $result->content, 'isError' => $result->isError, 'structuredContent' => $result->structuredContent];
    }

    /**
     * The Admin API, with the Admin API key (`admin_key`): the organization, its members, workspaces, invites, API keys,
     * rate limits, external keys, compliance settings, usage and cost, read as the official SDKs' `client.organization`.
     * A raw request or a per-call API version with that key goes through a named connection holding it.
     */
    public function organization(): OrganizationContract
    {
        return $this->keyed('organization', 'admin_key', 'ANTHROPIC_ADMIN_KEY', bearer: false)->organization();
    }

    /**
     * The client of the Enterprise API key (`enterprise_key`).
     */
    public function enterprise(): ClientContract
    {
        return $this->keyed('enterprise', 'enterprise_key', 'ANTHROPIC_ENTERPRISE_KEY', bearer: false);
    }

    /**
     * The client of the Compliance API key (`compliance_key`), sent as a bearer token.
     */
    public function compliance(): ClientContract
    {
        return $this->keyed('compliance', 'compliance_key', 'ANTHROPIC_COMPLIANCE_API_KEY', bearer: true);
    }

    /**
     * Forgets a connection's client, so the next call builds it from the config again; every named connection and the
     * manager's own clients without a name. The queue worker and Octane call it between jobs and requests. The default
     * connection is the container's `ClientContract`, which stays as it was resolved.
     */
    public function forgetConnection(?string $name = null): static
    {
        if ($name === null) {
            $this->instances = [];
            $this->keyed = [];

            return $this;
        }

        $this->forgetInstance($name);
        unset($this->keyed[$name]);

        return $this;
    }

    /**
     * Hands every connection the fake, from `Anthropic::fake()`; null takes it back, as `Anthropic::record()` does.
     *
     * @internal
     */
    public function useFake(?AnthropicFake $fake): void
    {
        $this->fake = $fake;
    }

    public function getDefaultInstance(): string
    {
        return $this->default;
    }

    /**
     * @param  string  $name
     */
    public function setDefaultInstance($name): void
    {
        $this->default = $name;
    }

    /**
     * The connection's settings with its driver, or null for a name `connections` doesn't hold.
     *
     * @param  string  $name
     * @return array<array-key, mixed>|null
     */
    public function getInstanceConfig($name): ?array
    {
        $connections = $this->config->get('anthropic.connections');
        $connection = is_array($connections) ? ($connections[$name] ?? null) : null;

        if ($name !== self::DEFAULT && ! is_array($connection)) {
            return null;
        }

        return ['driver' => 'anthropic', ...$this->settings($name), 'name' => $name];
    }

    /**
     * The default connection is the container's binding, so an app's `extend(ClientContract::class, ...)` reaches
     * `Anthropic::` too; a named one is built from its settings.
     *
     * @param  string  $name
     */
    protected function resolve($name): mixed
    {
        /** @var ClientContract $client */
        $client = $name === self::DEFAULT ? $this->app->make(ClientContract::class) : parent::resolve($name);

        return $client instanceof Connection ? $client : new Connection($client, $name);
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    protected function createAnthropicDriver(#[SensitiveParameter] array $config): ClientContract
    {
        $name = is_string($config['name'] ?? null) ? $config['name'] : self::DEFAULT;

        if (! ClientBuilder::hasCredential($config)) {
            $missing = ClientBuilder::missingFederation($config);

            throw $missing === [] ? ApiKeyIsMissing::forConnection($name) : ApiKeyIsMissing::forFederation($name, $missing);
        }

        return ClientBuilder::make($this->app, $config, $name);
    }

    /**
     * A connection to Claude in Microsoft Foundry: one of `api_key` (the Azure key), `auth_token` (an Entra ID token)
     * and `token_provider`, and `resource` or `base_url`.
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function createFoundryDriver(#[SensitiveParameter] array $config): ClientContract
    {
        return $this->platformClient($config, fn (): Platform => new Foundry(
            apiKey: self::configString($config, 'api_key'),
            authToken: self::configString($config, 'auth_token'),
            resource: self::configString($config, 'resource'),
            baseUrl: self::configString($config, 'base_url'),
            tokenProvider: $this->tokenProvider($config),
        ));
    }

    /**
     * A connection to Claude Platform on AWS: `workspace_id`, `region` or `base_url`, and `api_key` or the AWS
     * credentials that sign (`aws_access_key_id` and `aws_secret_access_key`, `aws_session_token`, `aws_profile`, else
     * the AWS SDK's default chain).
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function createAwsDriver(#[SensitiveParameter] array $config): ClientContract
    {
        return $this->platformClient($config, fn (): Platform => new Aws(
            apiKey: self::configString($config, 'api_key'),
            workspaceId: self::configString($config, 'workspace_id'),
            region: self::configString($config, 'region'),
            baseUrl: self::configString($config, 'base_url'),
            awsAccessKey: self::configString($config, 'aws_access_key_id'),
            awsSecretAccessKey: self::configString($config, 'aws_secret_access_key'),
            awsSessionToken: self::configString($config, 'aws_session_token'),
            awsProfile: self::configString($config, 'aws_profile'),
        ));
    }

    /**
     * A connection to Claude in Amazon Bedrock (its Messages endpoint): `region` or `base_url`, and `api_key` (a Bedrock
     * bearer token) or the AWS credentials that sign, as `aws` takes them.
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function createBedrockMantleDriver(#[SensitiveParameter] array $config): ClientContract
    {
        return $this->platformClient($config, fn (): Platform => new BedrockMantle(
            apiKey: self::configString($config, 'api_key'),
            region: self::configString($config, 'region'),
            baseUrl: self::configString($config, 'base_url'),
            awsAccessKey: self::configString($config, 'aws_access_key_id'),
            awsSecretAccessKey: self::configString($config, 'aws_secret_access_key'),
            awsSessionToken: self::configString($config, 'aws_session_token'),
            awsProfile: self::configString($config, 'aws_profile'),
        ));
    }

    /**
     * A connection to Claude on Amazon Bedrock through InvokeModel: `region` (else `us-east-1`) or `base_url`, and
     * `api_key` (a Bedrock bearer token) or the AWS credentials that sign, as `aws` takes them.
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function createBedrockDriver(#[SensitiveParameter] array $config): ClientContract
    {
        return $this->platformClient($config, fn (): Platform => new Bedrock(
            apiKey: self::configString($config, 'api_key'),
            region: self::configString($config, 'region'),
            baseUrl: self::configString($config, 'base_url'),
            awsAccessKey: self::configString($config, 'aws_access_key_id'),
            awsSecretAccessKey: self::configString($config, 'aws_secret_access_key'),
            awsSessionToken: self::configString($config, 'aws_session_token'),
            awsProfile: self::configString($config, 'aws_profile'),
        ));
    }

    /**
     * A connection to Claude Models on Google Cloud (Anthropic managed): `project`, `location`, `workspace_id` or
     * `base_url`, and the token from `token_provider`, else `google/auth`'s application default credentials.
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function createGoogleCloudDriver(#[SensitiveParameter] array $config): ClientContract
    {
        return $this->platformClient($config, fn (): Platform => new GoogleCloud(
            project: self::configString($config, 'project'),
            location: self::configString($config, 'location'),
            workspaceId: self::configString($config, 'workspace_id'),
            baseUrl: self::configString($config, 'base_url'),
            tokenProvider: $this->tokenProvider($config),
        ));
    }

    /**
     * A connection to Claude Models on Google Cloud (Google managed, Vertex): `region`, `project` and `base_url`, and the
     * token from `token_provider`, else `google/auth`'s application default credentials.
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function createVertexDriver(#[SensitiveParameter] array $config): ClientContract
    {
        return $this->platformClient($config, fn (): Platform => new Vertex(
            region: self::configString($config, 'region'),
            project: self::configString($config, 'project'),
            baseUrl: self::configString($config, 'base_url'),
            tokenProvider: $this->tokenProvider($config),
        ));
    }

    /**
     * Whether the connection's settings send it to a cloud platform.
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function isPlatform(#[SensitiveParameter] array $config): bool
    {
        return self::platformDriver($config) !== null;
    }

    /**
     * The platform driver the connection names, as `PLATFORM_DRIVERS` spells it, in any spelling the manager resolves
     * to the same method (`bedrock_mantle`, `BedrockMantle`, `aws` with a stray line break): it tries
     * `create{Driver}Driver`, then the studly form, and PHP's method names ignore case, so case, `-`, `_` and whitespace
     * don't matter. Null for the first-party API or a custom driver.
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function platformDriver(#[SensitiveParameter] array $config): ?string
    {
        if (! is_string($config['driver'] ?? null)) {
            return null;
        }

        // `Str::studly()` drops `-`, `_` and every whitespace character, Unicode's too, as this pattern does
        $driver = preg_replace('/[\s_-]+/u', '', strtolower($config['driver'])) ?? '';

        foreach (self::PLATFORM_DRIVERS as $platform) {
            if (str_replace('-', '', $platform) === $driver) {
                return $platform;
            }
        }

        return null;
    }

    /**
     * The platform's client; a configuration error, or a suggested package the platform needs and can't find
     * (`aws/aws-sdk-php`, `google/auth`), rethrown naming the connection (the client's messages name the environment
     * variables `fromEnvironment()` reads, which a connection never does).
     *
     * @param  array<array-key, mixed>  $config
     * @param  Closure(): Platform  $build
     */
    private function platformClient(#[SensitiveParameter] array $config, Closure $build): ClientContract
    {
        $name = is_string($config['name'] ?? null) ? $config['name'] : self::DEFAULT;

        try {
            $platform = $build();
        } catch (PlatformArgumentException $e) {
            throw new InvalidArgumentException("The Anthropic [{$name}] connection: {$e->getMessage()}", previous: $e);
        } catch (RuntimeException $e) {
            // only the client's own: a missing package. A subclass (a network failure reaching the metadata server for
            // the project) goes on as it is, so a catch for it still matches.
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            throw new RuntimeException("The Anthropic [{$name}] connection: {$e->getMessage()}", previous: $e);
        }

        return ClientBuilder::make($this->app, $config, $name, $platform);
    }

    /**
     * `token_provider`: an invokable class the container builds, asked for a token on every request. A closure or a
     * callable array can't sit in a cached config, so anything but a class name (or a container binding) throws as the
     * connection is built, a missing class or one without `__invoke()` too.
     *
     * @param  array<array-key, mixed>  $config
     * @return (Closure(): string)|null
     */
    private function tokenProvider(#[SensitiveParameter] array $config): ?Closure
    {
        $provider = $config['token_provider'] ?? null;
        $provider = is_string($provider) ? trim($provider) : $provider;

        // blank reads as unset, as the drivers read every key
        if ($provider === null || $provider === '') {
            return null;
        }

        $name = is_string($config['name'] ?? null) ? $config['name'] : self::DEFAULT;

        if (! is_string($provider)) {
            throw new InvalidArgumentException("The Anthropic [{$name}] connection's token_provider is an invokable class name: a closure or a callable array can't be cached with the config.");
        }

        if (! $this->app->bound($provider) && ! (class_exists($provider) && method_exists($provider, '__invoke'))) {
            throw new InvalidArgumentException("The Anthropic [{$name}] connection's token_provider [{$provider}] isn't an invokable class: give it an __invoke() returning the access token.");
        }

        return function () use ($provider): string {
            $resolved = $this->app->make($provider);

            if (! is_callable($resolved)) {
                throw new InvalidArgumentException("The token_provider [{$provider}] isn't invokable: give it an __invoke() returning the access token.");
            }

            $token = $resolved();

            if (! is_string($token)) {
                throw new InvalidArgumentException("The token_provider [{$provider}] returned ".get_debug_type($token).', not an access token.');
            }

            return $token;
        };
    }

    /**
     * Whether a platform's connection can authenticate, asked by the doctor before it builds one: Foundry with a key,
     * a token or a provider; the AWS three with `api_key`, or the AWS SDK installed to sign; the Google two with a
     * `token_provider`, or `google/auth` installed for the application default credentials.
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function platformHasCredential(#[SensitiveParameter] array $config): bool
    {
        // a blank string reads as unset, as the drivers read it; any other value is the build's to judge
        $filled = fn (string $key): bool => is_string($config[$key] ?? null) ? trim($config[$key]) !== '' : ($config[$key] ?? null) !== null;

        return match (self::platformDriver($config)) {
            'foundry' => $filled('api_key') || $filled('auth_token') || $filled('token_provider'),
            'aws', 'bedrock-mantle', 'bedrock' => $filled('api_key') || class_exists('Aws\\Signature\\SignatureV4'),
            'google-cloud', 'vertex' => $filled('token_provider') || interface_exists('Google\\Auth\\FetchAuthTokenInterface'),
            default => true,
        };
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private static function configString(#[SensitiveParameter] array $config, string $key): ?string
    {
        return is_string($config[$key] ?? null) && trim($config[$key]) !== '' ? trim($config[$key]) : null;
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call($method, #[SensitiveParameter] $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return $this->connection()->{$method}(...$parameters);
    }

    /**
     * The settings of a connection: the top-level keys without `connections`, with a named connection's over them.
     * A shallow merge: a connection's `beta` or `headers` replaces the top level's rather than adding to it, and a
     * connection that sets a credential of any kind (a key, a token, a profile, a federation block) inherits none.
     *
     * @return array<array-key, mixed>
     */
    private function settings(string $name): array
    {
        $config = $this->config->get('anthropic', []);
        $config = is_array($config) ? $config : [];
        $connections = is_array($config['connections'] ?? null) ? $config['connections'] : [];
        unset($config['connections']);

        $own = $name === self::DEFAULT ? [] : ($connections[$name] ?? []);
        $own = is_array($own) ? $own : [];

        // a connection's driver is its own: the default is always the first-party API's
        unset($config['driver']);

        // one credential per connection: one it sets of any kind leaves the top level's behind
        if (array_intersect_key($own, array_flip(['api_key', 'auth_token', 'profile', 'federation'])) !== []) {
            unset($config['api_key'], $config['auth_token'], $config['profile'], $config['federation']);
        }

        // A driver of the app's own (`extend()`) runs in place of the package's, so it still takes the top level.
        $custom = is_string($own['driver'] ?? null) && isset($this->customCreators[$own['driver']]);
        $platform = $custom ? null : self::platformDriver($own);

        // A platform's connection takes none of the first-party API's: its key, token, workspace, URL or headers (a
        // gateway's credential among them) would go to the platform's host, and the refusal fallback's first-party
        // models mean nothing there.
        if ($platform !== null) {
            unset($config['api_key'], $config['auth_token'], $config['profile'], $config['federation'], $config['workspace_id'], $config['base_url'], $config['base_uri'], $config['headers'], $config['fallback_models']);
        }

        // InvokeModel's ARN-versioned models refuse the newer API versions, so a `bedrock` connection takes only its own
        if ($platform === 'bedrock') {
            unset($config['api_version']);
        }

        return array_replace($config, $own);
    }

    /**
     * The default connection's settings, with laravel/ai's key and URL when this package has no credential.
     *
     * @return array<array-key, mixed>
     */
    private function defaultSettings(): array
    {
        return ClientBuilder::withLaravelAi($this->settings(self::DEFAULT));
    }

    /**
     * A client of the default settings with another key from the config, cached until the connections are forgotten.
     * The default connection's workspace stays behind: these keys belong to the organization, not a workspace.
     */
    private function keyed(string $name, string $key, string $env, bool $bearer): ClientContract
    {
        if ($this->fake instanceof AnthropicFake) {
            return $this->fake->onConnection($name);
        }

        if (isset($this->keyed[$name])) {
            return $this->keyed[$name];
        }

        // Never laravel/ai's URL, which comes with laravel/ai's key: this key is this package's own.
        $settings = $this->settings(self::DEFAULT);
        $value = $settings[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw ApiKeyIsMissing::forKey($key, $env);
        }

        $credential = $bearer ? ['api_key' => null, 'auth_token' => $value] : ['api_key' => $value, 'auth_token' => null];

        return $this->keyed[$name] = ClientBuilder::make($this->app, [...$settings, ...$credential, 'workspace_id' => null], $name);
    }
}
