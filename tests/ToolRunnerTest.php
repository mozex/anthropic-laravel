<?php

declare(strict_types=1);

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException as ClientInvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;
use Anthropic\Laravel\Events\ToolCalled;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Testing\Blocks;
use Anthropic\Tools\Toolsets\ComputerToolset;
use Anthropic\Tools\Toolsets\Screenshot;
use Anthropic\Tools\Toolsets\ToolsetCall;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

uses(TestCase::class);

class RunnerWeatherService
{
    public function current(string $location): string
    {
        return (string) json_encode(['temperature' => '20°C', 'condition' => 'Sunny'], JSON_UNESCAPED_UNICODE);
    }
}

#[Description('Get the current weather in a given location.')]
class RunnerWeatherTool
{
    public function __construct(private readonly RunnerWeatherService $weather) {}

    public function __invoke(string $location): string
    {
        return $this->weather->current($location);
    }
}

/**
 * A handler with no name, as a computer toolset's is, built by the container.
 */
class RunnerScreenshotToolset implements ToolContract
{
    public function __construct(private readonly RunnerWeatherService $weather) {}

    public function toArray(): array
    {
        return ['type' => 'computer_toolset_20260801'];
    }

    public function handles(CreateResponseContent|array $toolUse): bool
    {
        $block = $toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse;

        return ($block['toolset_name'] ?? null) === 'computer';
    }

    public function result(CreateResponseContent|array $toolUse): array
    {
        $block = $toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse;

        return ['type' => 'tool_result', 'tool_use_id' => $block['id'] ?? '', 'toolset_name' => 'computer', 'content' => 'A screenshot.'];
    }
}

/**
 * @return array<string, mixed>
 */
function runnerParameters(): array
{
    return ['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => "What's the weather like in Paris? Also, what's 15 + 27?"]]];
}

test('the facade runner resolves tool classes, fires ToolCalled per call, and reports what a tool throws', function () {
    Event::fake([ToolCalled::class]);
    Exceptions::fake();

    // the tool runner page's example, its replies composed in the default fake's envelope
    $fake = Anthropic::fake([
        CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [
            Blocks::toolUse('runner_weather_tool', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
            Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27], 'toolu_01T1x1fJ34qAmk2tNTrN7Up6'),
        ]]),
        CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'content' => [Blocks::text('It is 20°C and sunny in Paris.')]]),
    ]);

    $final = Anthropic::messages()->toolRunner(runnerParameters(), [
        RunnerWeatherTool::class,
        Anthropic::tool(fn (float $a, float $b): string => throw new RuntimeException('the calculator is down'), name: 'calculate_sum'),
    ])->runUntilDone();

    $results = $fake->sent(Messages::class)[1]->args()[0]['messages'][0]['content'];

    expect($final->content[0]->text)->toBe('It is 20°C and sunny in Paris.')
        ->and($results[0]['content'])->toBe('{"temperature":"20°C","condition":"Sunny"}')
        ->and($results[1])->toMatchArray(['content' => 'Error: the calculator is down', 'is_error' => true]);

    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->connection === 'default' && $event->name === 'runner_weather_tool' && $event->input === ['location' => 'Paris'] && ! $event->isError);
    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->name === 'calculate_sum' && $event->isError && $event->toolUseId === 'toolu_01T1x1fJ34qAmk2tNTrN7Up6');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the calculator is down');
    Exceptions::assertReportedCount(1);
});

test('a ToolError answers Claude without being reported, and the event names the connection', function () {
    config(['anthropic.api_key' => 'sk-ant-test', 'anthropic.connections.support' => ['api_key' => 'sk-ant-support']]);
    Event::fake([ToolCalled::class]);
    Exceptions::fake();

    $fake = Anthropic::fake([
        CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27])]]),
        CreateResponse::fake(),
    ]);

    Anthropic::connection('support')->messages()->toolRunner(runnerParameters(), [
        Anthropic::tool(fn (float $a, float $b): string => throw new ToolError('Rate limit exceeded. Retry after 60 seconds.'), name: 'calculate_sum'),
    ])->runUntilDone();

    $fake->assertSentOn('support', Messages::class, 2);
    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->connection === 'support' && $event->isError && $event->result['content'] === 'Rate limit exceeded. Retry after 60 seconds.');
    Exceptions::assertNothingReported();
});

test('an invokable object runs as it is, a plain definition is only sent, and a ToolContract class comes from the container', function () {
    // composed: a screenshot call to the computer toolset the computer and browser page shows
    $fake = Anthropic::fake([
        CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
            Blocks::toolUse('runner_weather_tool', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
            [...Blocks::toolUse('screenshot'), 'toolset_name' => 'computer'],
        ]]),
        CreateResponse::fake(),
    ]);

    // a service the container wouldn't build, so only the object given can answer with it
    $service = new class extends RunnerWeatherService
    {
        public function current(string $location): string
        {
            return '15 degrees';
        }
    };

    Anthropic::messages()->toolRunner(runnerParameters(), [
        new RunnerWeatherTool($service),
        // the server tools page's web search
        ['type' => 'web_search_20250305', 'name' => 'web_search'],
        RunnerScreenshotToolset::class,
    ])->runUntilDone();

    [$first, $second] = array_map(fn ($request): array => $request->args()[0], $fake->sent(Messages::class));

    expect(array_map(fn (array $tool): string => $tool['type'] ?? $tool['name'], $first['tools']))->toBe(['runner_weather_tool', 'web_search_20250305', 'computer_toolset_20260801'])
        ->and(array_column($second['messages'][0]['content'], 'content'))->toBe(['15 degrees', 'A screenshot.']);
});

test('a ToolContract class the container resolves to something else is refused', function () {
    Anthropic::fake();
    app()->bind(RunnerScreenshotToolset::class, fn (): stdClass => new stdClass);

    expect(fn () => Anthropic::messages()->toolRunner(runnerParameters(), [RunnerScreenshotToolset::class]))
        ->toThrow(InvalidArgumentException::class, 'The container resolved the tool [RunnerScreenshotToolset] to stdClass, not a ToolContract.');
});

test('a streamed run yields the package\'s own streams, threaded or not, and runs a call early only when asked', function (bool $thread, bool $eager) {
    Event::fake([ToolCalled::class]);

    // the tool runner page's example, its replies composed in the default fake's envelope
    $fake = Anthropic::fake([
        CreateStreamedResponse::fake(CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [
            Blocks::toolUse('runner_weather_tool', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
            Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27], 'toolu_01T1x1fJ34qAmk2tNTrN7Up6'),
        ]])),
        CreateStreamedResponse::fake(CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'content' => [Blocks::text('It is 20°C and sunny in Paris.')]])),
    ]);
    $streams = [];
    $calledBeforeTheSecondInput = null;

    $runner = Anthropic::messages()->toolRunner(runnerParameters(), [
        RunnerWeatherTool::class,
        Anthropic::tool(fn (float $a, float $b): string => (string) ($a + $b), name: 'calculate_sum'),
    ], thread: $thread, stream: true, runToolsEagerly: $eager);

    foreach ($runner as $stream) {
        $streams[] = $stream;

        foreach ($stream as $event) {
            if ($event->type === 'content_block_delta' && $event->index === 1) {
                $calledBeforeTheSecondInput = Event::dispatched(ToolCalled::class)->count();
            }
        }
    }

    expect($streams)->toHaveCount(2)
        ->each->toBeInstanceOf(StreamResponse::class)
        ->and($calledBeforeTheSecondInput)->toBe($eager ? 1 : 0)
        ->and($streams[1]->finalText())->toBe('It is 20°C and sunny in Paris.')
        ->and($fake->sent(Messages::class)[1]->args()[0]['messages'])->toContain(['role' => 'user', 'content' => [
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '{"temperature":"20°C","condition":"Sunny"}'],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '42'],
        ]]);

    Event::assertDispatchedTimes(ToolCalled::class, 2);
})->with(['threaded' => true, 'unthreaded' => false])->with(['eager' => true, 'not eager' => false]);

test('runToolsEagerly without stream is refused', function () {
    Anthropic::fake();

    expect(fn () => Anthropic::messages()->toolRunner(runnerParameters(), runToolsEagerly: true))
        ->toThrow(ClientInvalidArgumentException::class, 'runToolsEagerly needs stream: true');
});

class RunnerDesktop extends ComputerToolset
{
    public function __construct(private readonly RunnerWeatherService $weather)
    {
        parent::__construct();
    }

    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        return new Screenshot('iVBORw0KGgo=');
    }
}

test('a toolset class comes from the container, and its calls fire ToolCalled with the toolset\'s name', function () {
    Event::fake([ToolCalled::class]);

    // the computer page's screenshot call; the screenshot a PNG's signature
    $fake = Anthropic::fake([
        CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_017nJn3RgSCkTMwuZDb4uUov', 'name' => 'screenshot', 'toolset_name' => 'computer', 'input' => []]]]),
        CreateResponse::fake(),
    ]);

    Anthropic::messages()->toolRunner(runnerParameters(), [RunnerDesktop::class])->runUntilDone();

    [$first, $second] = array_map(fn ($request): array => $request->args()[0], $fake->sent(Messages::class));

    expect($first['tools'][0]['type'])->toBe('computer_toolset_20260801')
        ->and($second['messages'][0]['content'][0])->toMatchArray(['toolset_name' => 'computer', 'content' => [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'iVBORw0KGgo=']]]]);

    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->name === 'screenshot' && $event->toolsetName === 'computer' && ! $event->isError);
});

class RunnerLockedDesktop extends ComputerToolset
{
    public function __construct()
    {
        parent::__construct(confirm: fn (ToolsetCall $call): bool => false);
    }

    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        return new Screenshot('iVBORw0KGgo=');
    }
}

class RunnerBrokenDesktop extends ComputerToolset
{
    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        throw new ToolsetException('the display server is misconfigured');
    }
}

test('a refused toolset call and one skipped after it fire ToolCalled too, and a ToolsetException stops the run unreported', function () {
    Event::fake([ToolCalled::class]);
    Exceptions::fake();

    // the computer page's screenshot call, twice in one turn
    $calls = CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
        ['type' => 'tool_use', 'id' => 'toolu_017nJn3RgSCkTMwuZDb4uUov', 'name' => 'screenshot', 'toolset_name' => 'computer', 'input' => []],
        ['type' => 'tool_use', 'id' => 'toolu_01WkoTUvSHDzTBu2xnGk8Ep8', 'name' => 'screenshot', 'toolset_name' => 'computer', 'input' => []],
    ]]);
    Anthropic::fake([$calls, CreateResponse::fake(), $calls]);

    Anthropic::messages()->toolRunner(runnerParameters(), [RunnerLockedDesktop::class])->runUntilDone();

    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->toolUseId === 'toolu_017nJn3RgSCkTMwuZDb4uUov' && $event->isError && $event->toolsetName === 'computer');
    Event::assertDispatched(ToolCalled::class, fn (ToolCalled $event): bool => $event->toolUseId === 'toolu_01WkoTUvSHDzTBu2xnGk8Ep8' && $event->isError && $event->result['content'] === 'Not executed: an earlier computer action in this turn failed.');

    expect(fn () => Anthropic::messages()->toolRunner(runnerParameters(), [RunnerBrokenDesktop::class])->runUntilDone())
        ->toThrow(ToolsetException::class, 'misconfigured');

    Event::assertDispatchedTimes(ToolCalled::class, 2);
    Exceptions::assertNothingReported();
});
