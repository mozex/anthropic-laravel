<?php

declare(strict_types=1);

arch('it will not use debugging functions')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'die', 'var_dump', 'print_r'])
    ->each->not->toBeUsed();

arch('it uses strict types')
    ->expect('Anthropic\Laravel')
    ->toUseStrictTypes();

arch('exceptions')
    ->expect('Anthropic\Laravel\Exceptions')
    ->toOnlyUse('Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException');

arch('facades')
    ->expect('Anthropic\Laravel\Facades\Anthropic')
    ->toOnlyUse([
        'Illuminate\Foundation\Application',
        'Illuminate\Support\Facades\Facade',
        'Anthropic\Contracts\ClientContract',
        'Anthropic\Contracts\ResponseContract',
        'Anthropic\Contracts\ResponseStreamContract',
        'Anthropic\Laravel\AnthropicManager',
        'Anthropic\Laravel\ClientBuilder',
        'Anthropic\Laravel\Testing\AnthropicFake',
        'Anthropic\Testing\Recorder',
        'RuntimeException',
        'Anthropic\Responses\Completions\StreamResponse',
        'Anthropic\Responses\Messages\StreamResponse',
        'Anthropic\Responses\Raw\RawResponse',
    ]);

arch('events')
    ->expect('Anthropic\Laravel\Events')
    ->toOnlyUse([
        // WebhookReceived's event
        'Anthropic\Webhooks\WebhookEvent',
    ]);

arch('middleware')
    ->expect('Anthropic\Laravel\Middleware')
    ->toOnlyUse([
        'Anthropic\Exceptions\ConnectionException',
        // an answer's request ID
        'Anthropic\Exceptions\ErrorException',
        'Anthropic\Exceptions\TimeoutException',
        'Anthropic\Laravel\Events',
        'Http\Discovery\Psr17Factory',
        'Illuminate\Support\Testing\Fakes\Fake',
        'Anthropic\Responses\Meta\MetaInformation',
        'Illuminate\Contracts\Events\Dispatcher',
        'Illuminate\Http\Client',
        'Illuminate\Log\Context\Repository',
        'Illuminate\Support\Arr',
        'Illuminate\Support\Facades\Date',
        'Laravel\Telescope\IncomingEntry',
        'Laravel\Telescope\Telescope',
        'Psr\Http\Message',
        'RuntimeException',
        'Anthropic\Laravel\Ledger\Attribution',
        'Anthropic\Laravel\Ledger\Tokens',
        'Anthropic\Laravel\Budgets\Budget',

        // helpers...
        'report',
    ]);

arch('service providers')
    ->expect(['Anthropic\Laravel\ServiceProvider', 'Anthropic\Laravel\AnthropicServiceProvider'])
    ->toOnlyUse([
        'Illuminate\Contracts\Container\Container',
        'Illuminate\Contracts\Events\Dispatcher',
        'Illuminate\Contracts\Foundation\Application',
        'Illuminate\Foundation\Console\AboutCommand',
        'Illuminate\Queue\Events\Looping',
        // the anthropicWebhooks route macro
        'Illuminate\Routing\Route',
        'Illuminate\Routing\Router',
        'Illuminate\Support\ServiceProvider',
        'Anthropic\Laravel',
        'Anthropic\Client',
        'Anthropic\Contracts\ClientContract',
        'Illuminate\Contracts\Support\DeferrableProvider',

        // helpers...
        'config',
        'config_path',
        'database_path',
    ]);

arch('the connection manager')
    ->expect('Anthropic\Laravel\AnthropicManager')
    ->toOnlyUse([
        'Anthropic\Contracts\ClientContract',
        'Anthropic\Contracts\Resources\OrganizationContract',
        'Anthropic\Laravel',
        'Illuminate\Support\MultipleInstanceManager',
        'Illuminate\Support\Traits\Macroable',
        'Illuminate\Database\Eloquent\Model',
        'InvalidArgumentException',
        // Anthropic::tool()
        'Anthropic\Tools\Tool',
        'Closure',
        'Illuminate\JsonSchema\Types\Type',
        // the platform drivers
        'Anthropic\Platforms',
        'Anthropic\Exceptions\InvalidArgumentException',
        // Anthropic::mcpTools() and Anthropic::mcpServer()
        'Anthropic\Tools\Mcp',
        'Laravel\Mcp',
        'Illuminate\Support\Facades\Log',
        'RuntimeException',
    ]);

arch('the client builder')
    ->expect('Anthropic\Laravel\ClientBuilder')
    ->toOnlyUse([
        'Anthropic\Client',
        'Anthropic\Factory',
        'Anthropic\Laravel',
        'Anthropic\Middleware\RefusalFallbackMiddleware',
        'Anthropic\Platforms\Platform',
        // what the enforced budgets judge before a turn is resumed
        'Anthropic\Resumption\PausedTurn',
        'Anthropic\Credentials\Credentials',
        'Anthropic\Credentials\WorkloadIdentity',
        'Psr\Http\Client\ClientInterface',
        'GuzzleHttp\Client',
        'GuzzleHttp\HandlerStack',
        'Illuminate\Contracts\Cache\Factory',
        'Illuminate\Contracts\Container\Container',
        'Illuminate\Contracts\Encryption\Encrypter',
        'Illuminate\Contracts\Events\Dispatcher',
        'Illuminate\Http\Client\Factory',
        'Illuminate\Log\Context\Repository',
        'InvalidArgumentException',
        'Laravel\Nightwatch\Core',
        'Laravel\Telescope\Telescope',
        'Psr\Http\Message\RequestInterface',

        // helpers...
        'config',
    ]);

test('every test file ends in Test.php', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));
    $skipped = [];

    foreach ($files as $file) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(__DIR__) + 1));

        if ($file->getExtension() === 'php' && ! str_ends_with($path, 'Test.php') && ! in_array($path, ['Pest.php', 'TestCase.php'], true)) {
            $skipped[] = $path;
        }
    }

    expect($skipped)->toBe([]);
});
