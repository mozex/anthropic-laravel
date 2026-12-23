<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException as PlatformArgumentException;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Models\ListResponse;
use Anthropic\Testing\ClientFake;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

// The resource, region, project and workspace are the platform pages' examples; the keys and tokens are composed.

class PlatformGoogleToken
{
    public function __invoke(): string
    {
        return 'google-token';
    }
}

class PlatformEntraToken
{
    public function __invoke(): string
    {
        return 'entra-token';
    }
}

class PlatformTokenNotInvokable {}

class PlatformTokenArray
{
    /**
     * @return array<string, string>
     */
    public function __invoke(): array
    {
        return ['access_token' => 'google-token'];
    }
}

beforeEach(function () {
    config([
        // the first-party settings a platform's connection must never take
        'anthropic.api_key' => 'sk-ant-first-party',
        'anthropic.workspace_id' => 'wrkspc_first_party',
        'anthropic.fallback_models' => ['claude-sonnet-5-5'],
        'anthropic.http.laravel_client' => true,
        'anthropic.connections' => [
            'azure' => ['driver' => 'foundry', 'api_key' => 'azure-key', 'resource' => 'example-resource'],
            'azure-entra' => ['driver' => 'foundry', 'auth_token' => 'entra-token', 'base_url' => 'https://example-resource.services.ai.azure.com/anthropic'],
            'azure-provider' => ['driver' => 'Foundry', 'token_provider' => PlatformEntraToken::class, 'resource' => 'example-resource'],
            'aws' => ['driver' => 'aws', 'api_key' => 'aws-key', 'workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2'],
            'google' => ['driver' => 'google-cloud', 'project' => 'my-project-id', 'workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'token_provider' => PlatformGoogleToken::class],
            'bedrock' => ['driver' => 'bedrock-mantle', 'api_key' => 'bedrock-token', 'region' => 'us-east-1'],
            'bedrock-legacy' => ['driver' => 'bedrock', 'api_key' => 'bedrock-token', 'region' => 'us-west-2'],
            'vertex' => ['driver' => 'vertex', 'region' => 'global', 'project' => 'MY_PROJECT_ID', 'token_provider' => PlatformGoogleToken::class],
        ],
    ]);
});

afterEach(fn () => Facade::clearResolvedInstances());

/**
 * The Messages call every platform test sends.
 *
 * @return array<string, mixed>
 */
function platformCall(): array
{
    return ['model' => 'claude-opus-5-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello, Claude']]];
}

test('a platform connection sends to its host with its own credential, never the first-party one', function (string $connection, string $url, array $headers, array $absent) {
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection($connection)->messages()->create(platformCall());

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($url, $headers, $absent): bool {
        foreach ($headers as $name => $value) {
            if ($request->header($name) !== [$value]) {
                return false;
            }
        }

        foreach ($absent as $name) {
            if ($request->hasHeader($name)) {
                return false;
            }
        }

        return $request->url() === $url;
    });
})->with([
    'Foundry with a key' => ['azure', 'https://example-resource.services.ai.azure.com/anthropic/v1/messages', ['x-api-key' => 'azure-key'], ['Authorization', 'anthropic-workspace-id']],
    'Foundry with a token' => ['azure-entra', 'https://example-resource.services.ai.azure.com/anthropic/v1/messages', ['Authorization' => 'Bearer entra-token'], ['x-api-key', 'anthropic-workspace-id']],
    'Foundry with a token provider' => ['azure-provider', 'https://example-resource.services.ai.azure.com/anthropic/v1/messages', ['Authorization' => 'Bearer entra-token'], ['x-api-key', 'anthropic-workspace-id']],
    'Claude Platform on AWS' => ['aws', 'https://aws-external-anthropic.us-west-2.api.aws/v1/messages', ['Authorization' => 'Bearer aws-key', 'anthropic-workspace-id' => 'wrkspc_01AbCdEf23GhIj'], ['x-api-key']],
    'Claude Models on Google Cloud' => ['google', 'https://claude.googleapis.com/v1/projects/my-project-id/locations/global/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1/messages', ['Authorization' => 'Bearer google-token'], ['x-api-key', 'anthropic-workspace-id']],
    'Claude in Amazon Bedrock' => ['bedrock', 'https://bedrock-mantle.us-east-1.api.aws/anthropic/v1/messages', ['x-api-key' => 'bedrock-token'], ['Authorization', 'anthropic-workspace-id']],
    'Claude on Amazon Bedrock' => ['bedrock-legacy', 'https://bedrock-runtime.us-west-2.amazonaws.com/model/claude-opus-5-5/invoke', ['Authorization' => 'Bearer bedrock-token'], ['x-api-key', 'anthropic-workspace-id', 'anthropic-version']],
    'Claude Models on Google Cloud (Google managed)' => ['vertex', 'https://aiplatform.googleapis.com/v1/projects/MY_PROJECT_ID/locations/global/publishers/anthropic/models/claude-opus-5-5:rawPredict', ['Authorization' => 'Bearer google-token'], ['x-api-key', 'anthropic-workspace-id', 'anthropic-version']],
]);

test('an AWS connection without a key goes to signing, which asks for the AWS SDK, the connection named', function (string $connection, array $config, string $message) {
    config(["anthropic.connections.{$connection}" => $config]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    // the top-level key isn't inherited: with it, the platform would send it rather than sign
    expect(fn () => Anthropic::connection($connection)->messages())->toThrow(RuntimeException::class, $message);
    Http::assertNothingSent();
})->with([
    'Claude Platform on AWS' => ['aws', ['driver' => 'aws', 'workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2'], 'The Anthropic [aws] connection: Claude Platform on AWS needs the aws/aws-sdk-php package'],
    'Claude in Amazon Bedrock' => ['bedrock', ['driver' => 'bedrock-mantle', 'region' => 'us-east-1', 'aws_profile' => 'my-profile'], 'The Anthropic [bedrock] connection: Claude in Amazon Bedrock needs the aws/aws-sdk-php package'],
    'Claude on Amazon Bedrock' => ['bedrock-legacy', ['driver' => 'bedrock', 'region' => 'us-west-2'], 'The Anthropic [bedrock-legacy] connection: Claude on Amazon Bedrock needs the aws/aws-sdk-php package'],
    // the manager resolves these spellings to the same drivers, so they keep off the top level's settings too
    'bedrock_mantle' => ['bedrock', ['driver' => 'bedrock_mantle', 'region' => 'us-east-1'], 'Claude in Amazon Bedrock needs the aws/aws-sdk-php package'],
    'BedrockMantle' => ['bedrock', ['driver' => 'BedrockMantle', 'region' => 'us-east-1'], 'Claude in Amazon Bedrock needs the aws/aws-sdk-php package'],
    'a stray whitespace' => ['aws', ['driver' => "aws\r", 'workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2'], 'Claude Platform on AWS needs the aws/aws-sdk-php package'],
]);

test('a Google connection without a token provider asks for google/auth, the connection named', function () {
    config(['anthropic.connections.vertex' => ['driver' => 'vertex', 'region' => 'global', 'project' => 'MY_PROJECT_ID']]);

    expect(fn () => Anthropic::connection('vertex')->messages())->toThrow(RuntimeException::class, 'The Anthropic [vertex] connection: Claude Models on Google Cloud needs the google/auth package');
});

test('a driver of the app\'s own keeps the top level, whatever its name', function () {
    $seen = null;
    Anthropic::extend('vertex', function ($app, array $config) use (&$seen) {
        $seen = $config;

        return new ClientFake;
    });

    Anthropic::connection('vertex');

    expect($seen['api_key'] ?? null)->toBe('sk-ant-first-party')
        ->and($seen['fallback_models'] ?? null)->toBe(['claude-sonnet-5-5']);
});

test('an AWS connection\'s key pair reaches the platform, which wants both halves', function (array $keys) {
    config(['anthropic.connections.aws' => ['driver' => 'aws', 'workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2', ...$keys]]);

    expect(fn () => Anthropic::connection('aws')->messages())->toThrow(InvalidArgumentException::class, 'The Anthropic [aws] connection: Pass Claude Platform on AWS both an AWS access key ID and its secret access key.');
})->with([
    'the access key ID alone' => [['aws_access_key_id' => 'AKIDEXAMPLE']],
    'the secret alone' => [['aws_secret_access_key' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY']],
]);

test('a bedrock connection takes no top-level API version, which its ARN-versioned models refuse, but keeps its own', function () {
    config(['anthropic.api_version' => '2026-10-21']);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection('bedrock-legacy')->messages()->create(platformCall());

    Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['anthropic_version'] === 'bedrock-2023-05-31');

    config(['anthropic.connections.bedrock-legacy.api_version' => '2026-10-21']);
    Anthropic::forgetConnection('bedrock-legacy');
    Anthropic::connection('bedrock-legacy')->messages()->create(platformCall());

    Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['anthropic_version'] === '2026-10-21');
});

test('a platform connection takes no top-level URL, token or header', function () {
    // composed: a gateway in front of the first-party API, with its own credential header
    config([
        'anthropic.base_url' => 'https://gateway.example.com/anthropic',
        'anthropic.auth_token' => 'first-party-token',
        'anthropic.headers' => ['cf-aig-authorization' => 'Bearer gateway-secret'],
    ]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection('aws')->messages()->create(platformCall());
    // an inherited base URL beside the resource would throw "not both"
    Anthropic::connection('azure')->messages()->create(platformCall());

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'gateway.example.com') || $request->hasHeader('cf-aig-authorization'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://aws-external-anthropic.us-west-2.api.aws/v1/messages');

    // nor the top-level token as a Foundry credential
    config(['anthropic.connections.azure' => ['driver' => 'foundry', 'resource' => 'example-resource']]);
    Anthropic::forgetConnection('azure');

    expect(fn () => Anthropic::connection('azure')->messages())->toThrow(InvalidArgumentException::class, 'The Anthropic [azure] connection: Pass Foundry an API key, an auth token or a token provider');
});

test('a platform connection takes no top-level workspace or fallback models', function () {
    // a refusal the first-party fallback models would answer
    Http::fake(['*' => Http::response(['id' => 'msg_01XFUDYJgAACzvnptvVoYEL', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-fable-5', 'content' => [], 'stop_reason' => 'refusal', 'stop_details' => ['type' => 'refusal', 'category' => 'cyber', 'explanation' => 'This request was declined because it could enable cyber harm.'], 'usage' => ['input_tokens' => 412, 'output_tokens' => 0]])]);

    $reply = Anthropic::connection('aws')->messages()->create(platformCall());

    Http::assertSentCount(1);
    expect($reply->stop_reason)->toBe('refusal');

    // the top-level workspace would route a Google connection without its own (the key gone, as a null would win)
    config(['anthropic.connections.google' => ['driver' => 'google-cloud', 'project' => 'my-project-id', 'token_provider' => PlatformGoogleToken::class]]);
    Anthropic::forgetConnection('google');

    expect(fn () => Anthropic::connection('google')->messages()->create(platformCall()))->toThrow(PlatformArgumentException::class, 'Pass Claude Models on Google Cloud a workspace ID');
});

test('a platform connection takes no top-level credential of any kind', function () {
    config(['anthropic.profile' => 'ci', 'anthropic.federation' => ['rule_id' => 'fdrl_', 'organization_id' => '00000000-0000-0000-0000-000000000000', 'identity_token' => 'eyJhbGciOiJSUzI1NiIs']]);

    // a connection without a key of its own, which would already leave the others out
    $config = app(AnthropicManager::class)->getInstanceConfig('google');

    expect(array_intersect_key($config, array_flip(['api_key', 'auth_token', 'profile', 'federation'])))->toBe([]);
});

test('a top-level driver is ignored: the default and a connection without its own stay first-party', function () {
    config(['anthropic.driver' => 'foundry', 'anthropic.connections.support' => ['api_key' => 'sk-ant-support']]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::messages()->create(platformCall());
    Anthropic::connection('support')->messages()->create(platformCall());

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.anthropic.com/v1/messages' && $request->header('x-api-key') === ['sk-ant-first-party']);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.anthropic.com/v1/messages' && $request->header('x-api-key') === ['sk-ant-support']);
});

test('a token provider is an invokable class returning a string, or it says what is wrong', function (mixed $provider, string $message) {
    config(['anthropic.connections.google.token_provider' => $provider]);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    expect(fn () => Anthropic::connection('google')->messages()->create(platformCall()))->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    'a callable array' => [[PlatformGoogleToken::class, '__invoke'], 'The Anthropic [google] connection\'s token_provider is an invokable class name'],
    'a class that isn\'t invokable' => [PlatformTokenNotInvokable::class, 'token_provider [PlatformTokenNotInvokable] isn\'t an invokable class'],
    'a class that doesn\'t exist' => ['App\\Anthropic\\GoogleTokn', 'token_provider [App\\Anthropic\\GoogleTokn] isn\'t an invokable class'],
    'a token that isn\'t a string' => [PlatformTokenArray::class, 'returned array, not an access token'],
]);

test('a blank token provider reads as none', function () {
    config(['anthropic.connections.azure.token_provider' => '  ']);
    Http::fake(['*' => Http::response(CreateResponse::fake()->toArray())]);

    Anthropic::connection('azure')->messages()->create(platformCall());

    Http::assertSent(fn (Request $request): bool => $request->header('x-api-key') === ['azure-key']);
});

test('the doctor checks a platform connection without a first-party key, and skips the API check on Foundry', function () {
    Http::fake(['*' => Http::response(ListResponse::fake()->toArray())]);

    $this->artisan('anthropic:doctor', ['--connection' => 'google'])
        ->expectsOutputToContain('set (token_provider)')
        ->expectsOutputToContain('https://claude.googleapis.com/v1/projects/my-project-id/locations/global/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1')
        ->expectsOutputToContain('reachable')
        ->doesntExpectOutputToContain('google-token')
        ->assertSuccessful();

    $this->artisan('anthropic:doctor', ['--connection' => 'azure'])
        ->expectsOutputToContain('Claude in Microsoft Foundry serves no Models API')
        ->doesntExpectOutputToContain('azure-key')
        ->assertSuccessful();

    $this->artisan('anthropic:doctor', ['--connection' => 'vertex'])
        ->expectsOutputToContain('Claude Models on Google Cloud (Google managed) serves no Models API')
        ->assertSuccessful();

    $this->artisan('anthropic:doctor', ['--connection' => 'bedrock'])
        ->expectsOutputToContain('Claude in Amazon Bedrock serves no Models API')
        ->assertSuccessful();

    $this->artisan('anthropic:doctor', ['--connection' => 'bedrock-legacy'])
        ->expectsOutputToContain('Claude on Amazon Bedrock serves no Models API')
        ->assertSuccessful();

    Http::assertSentCount(1);
});

test('the doctor only warns offline about a platform connection without its credential, and keeps the default first-party', function () {
    // a blank key reads as none, as the driver reads it
    config(['anthropic.connections.azure.api_key' => '  ', 'anthropic.driver' => 'foundry']);
    Http::fake(['*' => Http::response(ListResponse::fake()->toArray())]);

    $this->artisan('anthropic:doctor', ['--connection' => 'azure', '--offline' => true])
        ->expectsOutputToContain('has no credential for its platform')
        ->expectsOutputToContain('retry_after')
        ->assertSuccessful();

    $this->artisan('anthropic:doctor', ['--connection' => 'azure'])
        ->expectsOutputToContain('has no credential for its platform')
        ->assertFailed();

    // an AWS connection without a key, with no AWS SDK here to sign
    config(['anthropic.connections.aws' => ['driver' => 'aws', 'workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2']]);

    $this->artisan('anthropic:doctor', ['--connection' => 'aws', '--offline' => true])
        ->expectsOutputToContain('composer require aws/aws-sdk-php')
        ->expectsOutputToContain('retry_after')
        ->assertSuccessful();

    $this->artisan('anthropic:doctor', ['--connection' => 'aws'])
        ->expectsOutputToContain('composer require aws/aws-sdk-php')
        ->assertFailed();

    // a Google connection without a token provider, with no google/auth here
    config(['anthropic.connections.vertex' => ['driver' => 'vertex', 'region' => 'global', 'project' => 'MY_PROJECT_ID']]);

    $this->artisan('anthropic:doctor', ['--connection' => 'vertex', '--offline' => true])
        ->expectsOutputToContain('composer require google/auth')
        ->expectsOutputToContain('retry_after')
        ->assertSuccessful();

    // a top-level driver doesn't make the default a platform's (its fallback models' check left out: the fake answers a list)
    config(['anthropic.fallback_models' => []]);

    $this->artisan('anthropic:doctor')
        ->expectsOutputToContain('https://api.anthropic.com/v1')
        ->expectsOutputToContain('reachable')
        ->assertSuccessful();
});
