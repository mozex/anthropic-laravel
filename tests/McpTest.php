<?php

declare(strict_types=1);

use Anthropic\Laravel\Events\ToolCalled;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Tools\Mcp\McpServer;
use Anthropic\Tools\Mcp\McpTool;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Contracts\Transport;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\McpServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

// an app discovers laravel/mcp's provider; the package's tests register it
beforeEach(fn () => $this->app->register(McpServiceProvider::class));

/**
 * An MCP server over a fake transport: it answers `initialize`, `tools/list` and `tools/call` as the MCP specification's
 * examples do, and keeps every frame the client sent.
 */
class McpTestTransport implements Transport
{
    /**
     * @var list<array<string, mixed>>
     */
    public array $sent = [];

    /**
     * The frames as they went, before decoding.
     *
     * @var list<string>
     */
    public array $raw = [];

    /**
     * @var list<string>
     */
    private array $answers = [];

    /**
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, mixed>|Throwable  $result  what a `tools/call` answers (a JSON-RPC `error` under `error`),
     *                                                  or throws
     */
    public function __construct(private readonly array $tools, private readonly array|Throwable $result) {}

    public function connect(): void {}

    public function disconnect(): void {}

    public function send(string $message, array $headers = []): void
    {
        /** @var array<string, mixed> $frame */
        $frame = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
        $this->sent[] = $frame;
        $this->raw[] = $message;

        if (! array_key_exists('id', $frame)) {
            return;
        }

        if ($frame['method'] === 'tools/call' && $this->result instanceof Throwable) {
            throw $this->result;
        }

        $result = match ($frame['method']) {
            'initialize' => ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => ['listChanged' => true]], 'serverInfo' => ['name' => 'Weather Server', 'version' => '1.0.0']],
            'tools/list' => ['tools' => $this->tools],
            'tools/call' => $this->result,
            default => [],
        };

        $answer = is_array($result['error'] ?? null) ? ['error' => $result['error']] : ['result' => $result];
        $this->answers[] = (string) json_encode(['jsonrpc' => '2.0', 'id' => $frame['id'], ...$answer]);
    }

    public function receive(): string
    {
        return array_shift($this->answers) ?? throw new RuntimeException('No answer queued.');
    }

    public function setTimeoutSeconds(float $seconds): void {}

    public function recipe(): array
    {
        return ['driver' => 'test'];
    }

    /**
     * The params of each `tools/call` the client sent, as the server reads them.
     *
     * @return list<mixed>
     */
    public function calls(): array
    {
        return array_values(array_map(fn (array $frame): mixed => $frame['params'] ?? null, array_filter($this->sent, fn (array $frame): bool => $frame['method'] === 'tools/call')));
    }
}

/**
 * The MCP specification's get_weather tool, decoded as the client decodes it.
 *
 * @return array<string, mixed>
 */
function mcpWeatherTool(): array
{
    /** @var array<string, mixed> */
    return json_decode('{"name": "get_weather", "title": "Weather Information Provider", "description": "Get current weather information for a location", "inputSchema": {"type": "object", "properties": {"location": {"type": "string", "description": "City name or zip code"}}, "required": ["location"]}}', true);
}

function mcpClient(McpTestTransport $transport): Client
{
    // pinned, so the client goes straight to the initialize handshake
    return (new Client($transport))->withProtocolVersion(ProtocolVersion::V2025_11_25);
}

/**
 * The MCP specification's tools/call result example.
 *
 * @return array<string, mixed>
 */
function mcpWeatherResult(): array
{
    return ['content' => [['type' => 'text', 'text' => "Current weather in New York:\nTemperature: 72°F\nConditions: Partly cloudy"]], 'isError' => false];
}

test('a laravel/mcp client\'s tools run through the facade\'s runner, each call sent to the server', function () {
    Event::fake([ToolCalled::class]);

    // the MCP specification's tools/call example, Claude's replies composed in the default fake's envelope
    $fake = Anthropic::fake([
        CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [
            Blocks::toolUse('get_weather', ['location' => 'New York'], 'toolu_01A09q90qw90lq917835lq9'),
        ]]),
        CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'content' => [Blocks::text('It is 72°F and partly cloudy in New York.')]]),
    ]);
    $transport = new McpTestTransport([mcpWeatherTool()], mcpWeatherResult());
    $tools = Anthropic::mcpTools(mcpClient($transport));

    $final = Anthropic::messages()->toolRunner(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => "What's the weather like in New York?"]]], $tools)->runUntilDone();
    [$first, $second] = $fake->sent(Messages::class);

    expect($tools)->toHaveCount(1)->each->toBeInstanceOf(McpTool::class)
        ->and($final->content[0]->text)->toBe('It is 72°F and partly cloudy in New York.')
        ->and($first->args()[0]['tools'])->toBe([[
            'name' => 'get_weather',
            'description' => 'Get current weather information for a location',
            'input_schema' => ['type' => 'object', 'properties' => ['location' => ['type' => 'string', 'description' => 'City name or zip code']], 'required' => ['location']],
        ]])
        ->and($transport->calls())->toBe([['name' => 'get_weather', 'arguments' => ['location' => 'New York']]])
        ->and($second->args()[0]['messages'][0]['content'][0])->toBe([
            'type' => 'tool_result',
            'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
            'content' => [['type' => 'text', 'text' => "Current weather in New York:\nTemperature: 72°F\nConditions: Partly cloudy"]],
        ]);

    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->name === 'get_weather' && $event->input === ['location' => 'New York'] && ! $event->isError);
});

test('a call without arguments reaches the server as an empty object, and a server error answers with is_error', function () {
    // the MCP specification's get_current_time tool and its error example
    $tool = json_decode('{"name": "get_current_time", "description": "Returns the current server time", "inputSchema": {"type": "object", "additionalProperties": false}}', true);
    $transport = new McpTestTransport([$tool], ['content' => [['type' => 'text', 'text' => 'Invalid departure date: must be in the future. Current date is 08/08/2025.']], 'isError' => true]);

    $result = Anthropic::mcpTools(mcpClient($transport))[0]->result(['id' => 'toolu_01A09q90qw90lq917835lq9', 'input' => []]);
    $frame = $transport->raw[array_search('tools/call', array_column($transport->sent, 'method'), true)];

    expect($result)->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => [['type' => 'text', 'text' => 'Invalid departure date: must be in the future. Current date is 08/08/2025.']], 'is_error' => true])
        ->and($frame)->toContain('"arguments":{}');
});

test('a client registered by name is built by laravel/mcp, its own filter applied, and a name the API refuses left out with a warning', function () {
    Log::spy();
    // the MCP specification's dotted name, with a composed schema
    $dotted = ['name' => 'admin.tools.list', 'description' => 'List the admin tools', 'inputSchema' => ['type' => 'object']];
    // composed: a tool without an object schema, which laravel/mcp reads as an empty one
    $schemaless = ['name' => 'get_time', 'description' => 'Returns the current server time'];
    Mcp::registerClient('weather', fn (): Client => mcpClient(new McpTestTransport([mcpWeatherTool(), $dotted], mcpWeatherResult()))->exceptTools(['get_weather']));

    $tools = Anthropic::mcpTools(mcpClient(new McpTestTransport([mcpWeatherTool(), $dotted, $schemaless], mcpWeatherResult())), ['defer_loading' => true]);

    expect(array_map(fn (McpTool $tool): mixed => $tool->toArray()['name'], $tools))->toBe(['get_weather'])
        ->and($tools[0]->toArray()['defer_loading'])->toBeTrue()
        ->and(Anthropic::mcpTools('weather'))->toBe([]);

    Log::shouldHaveReceived('warning')->with('Anthropic::mcpTools() left out the [admin.tools.list] MCP tool: the API takes a tool name of 1 to 128 letters, digits, underscores and hyphens.')->twice();
    Log::shouldHaveReceived('warning')->with('Anthropic::mcpTools() left out the [get_time] MCP tool: its inputSchema is no object schema.')->once();
});

test('a prefix keeps two servers\' tools of one name apart, each call going by the server\'s own name', function () {
    Log::spy();
    $transport = new McpTestTransport([mcpWeatherTool()], mcpWeatherResult());
    [$tool] = Anthropic::mcpTools(mcpClient($transport), prefix: 'west_');
    $tool->result(['id' => 'toolu_01A09q90qw90lq917835lq9', 'input' => ['location' => 'New York']]);

    expect($tool->toArray()['name'])->toBe('west_get_weather')
        ->and($transport->calls())->toBe([['name' => 'get_weather', 'arguments' => ['location' => 'New York']]])
        // a prefix that makes the name one the API refuses leaves the tool out
        ->and(Anthropic::mcpTools(mcpClient(new McpTestTransport([mcpWeatherTool()], mcpWeatherResult())), prefix: 'west.'))->toBe([]);

    Log::shouldHaveReceived('warning')->with('Anthropic::mcpTools() left out the [west.get_weather] MCP tool: the API takes a tool name of 1 to 128 letters, digits, underscores and hyphens.')->once();
});

test('a server\'s JSON-RPC error reaches Claude with its own text', function () {
    // the MCP specification's tools/call error example
    $tool = Anthropic::mcpTools(mcpClient(new McpTestTransport([mcpWeatherTool()], ['error' => ['code' => -32602, 'message' => 'Unknown tool: invalid_tool_name']])))[0];

    expect(fn () => $tool->result(['id' => 'toolu_01A09q90qw90lq917835lq9', 'input' => ['location' => 'New York']]))
        ->toThrow(JsonRpcException::class, 'Unknown tool: invalid_tool_name');
});

test('structured content goes back as its JSON, and a client failure reaches Claude without the server\'s URL', function () {
    // the MCP specification's structured result without its text copy, which a server may leave out (composed)
    $structured = Anthropic::mcpTools(mcpClient(new McpTestTransport([mcpWeatherTool()], ['content' => [], 'structuredContent' => ['temperature' => 22.5, 'conditions' => 'Partly cloudy', 'humidity' => 65]])))[0];
    // composed: the transport's failure for a URL with a key in it
    $failure = new TransportException('The endpoint [https://mcp.example.com/k3y] rejected the request with HTTP status [500].');
    $failing = Anthropic::mcpTools(mcpClient(new McpTestTransport([mcpWeatherTool()], $failure)))[0];

    expect($structured->result(['id' => 'toolu_01A09q90qw90lq917835lq9', 'input' => ['location' => 'New York']])['content'])
        ->toBe('{"temperature":22.5,"conditions":"Partly cloudy","humidity":65}');

    try {
        $failing->result(['id' => 'toolu_01A09q90qw90lq917835lq9', 'input' => ['location' => 'New York']]);
        $this->fail('The call should fail.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe("The [get_weather] MCP tool's server failed the call.")
            ->and($exception->getPrevious())->toBe($failure);
    }
});

test('an app\'s MCP route becomes the connector\'s server on APP_URL, never the request\'s host, named by its last part', function () {
    config(['app.url' => 'https://example.com/']);
    // a request's host, which a client sets
    URL::forceRootUrl('https://evil.test');

    $server = Anthropic::mcpServer('/mcp/weather', token: 'YOUR_TOKEN');
    $orders = Anthropic::mcpServer('mcp/orders/', name: 'orders');
    // an app served from a subdirectory
    config(['app.url' => 'https://example.com/app']);
    $nested = Anthropic::mcpServer('/mcp/weather');

    expect($server)->toBeInstanceOf(McpServer::class)
        ->and($server->toArray())->toBe(['type' => 'url', 'url' => 'https://example.com/mcp/weather', 'name' => 'weather', 'authorization_token' => 'YOUR_TOKEN'])
        ->and($server->toolset())->toBe(['type' => 'mcp_toolset', 'mcp_server_name' => 'weather'])
        ->and($orders->url)->toBe('https://example.com/mcp/orders/')
        ->and($nested->url)->toBe('https://example.com/app/mcp/weather')
        ->and(Anthropic::mcpServer('https://example-server.modelcontextprotocol.io/sse', name: 'example-mcp')->toArray())
        ->toBe(['type' => 'url', 'url' => 'https://example-server.modelcontextprotocol.io/sse', 'name' => 'example-mcp']);
});

test('a server that is not https, or has no path to name it by, throws with what to do', function (?string $appUrl) {
    config(['app.url' => $appUrl]);

    expect(fn () => Anthropic::mcpServer('/mcp/weather'))
        ->toThrow(InvalidArgumentException::class, "The MCP connector reaches a server only at a public https:// URL, and [/mcp/weather] isn't one: set APP_URL to the app's public https address, or pass the full https URL.")
        ->and(fn () => Anthropic::mcpServer('https://example.com/'))
        ->toThrow(InvalidArgumentException::class, 'The MCP server at [https://example.com/] has no path to name it by: pass its name with name:.');
})->with(['http' => 'http://localhost', 'none' => null]);
