<?php

declare(strict_types=1);

use Anthropic\Exceptions\ToolError;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Testing\Blocks;
use Anthropic\Tools\Tool;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

class WeatherService
{
    public function current(string $location): string
    {
        throw new ToolError('ConnectionError: the weather service API is not available (HTTP 500)');
    }
}

#[Description('Get the current weather in a given location')]
class ContainerWeatherTool
{
    public function __construct(private readonly WeatherService $weather) {}

    public function __invoke(#[Description('The city and state, e.g. San Francisco, CA')] string $location): string
    {
        return $this->weather->current($location);
    }
}

/**
 * The tool use pages' call to get_weather, from the define tools page.
 *
 * @return array<string, mixed>
 */
function weatherToolUse(): array
{
    return Blocks::toolUse('get_weather', ['location' => 'San Francisco, CA'], 'toolu_01A09q90qw90lq917835lq9');
}

test('a tool class is resolved from the container, its dependencies with it', function () {
    app()->instance(WeatherService::class, new class extends WeatherService
    {
        public function current(string $location): string
        {
            return '15 degrees';
        }
    });

    $tool = Anthropic::tool(ContainerWeatherTool::class, name: 'get_weather');

    expect($tool->toArray())->toBe([
        'name' => 'get_weather',
        'description' => 'Get the current weather in a given location',
        'input_schema' => [
            'type' => 'object',
            'properties' => ['location' => ['type' => 'string', 'description' => 'The city and state, e.g. San Francisco, CA']],
            'required' => ['location'],
            'additionalProperties' => false,
        ],
    ])->and($tool->result(weatherToolUse()))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees']);
});

test('an object and a closure are tools too, a closure with its name', function () {
    $object = Anthropic::tool(new ContainerWeatherTool(new WeatherService), name: 'get_weather');
    $closure = Anthropic::tool(fn (string $location): string => '15 degrees', name: 'get_weather', description: 'Get the current weather in a given location', options: ['strict' => true]);

    expect($object->result(weatherToolUse()))->toBe([
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
        'content' => 'ConnectionError: the weather service API is not available (HTTP 500)',
        'is_error' => true,
    ])->and($closure->toArray()['strict'])->toBeTrue()
        ->and($closure->result(weatherToolUse())['content'])->toBe('15 degrees')
        ->and(fn () => Anthropic::tool(fn (string $location): string => ''))->toThrow(InvalidArgumentException::class, 'needs its name');
});

test('make:anthropic-tool writes a tool class that becomes a tool', function () {
    $path = app_path('Tools/LookUpOrder.php');
    $madeFolder = ! File::isDirectory(dirname($path));

    expect(File::exists($path))->toBeFalse();

    try {
        $this->artisan('make:anthropic-tool', ['name' => 'LookUpOrder'])->assertSuccessful();
        File::append($path, '// edited');
        $this->artisan('make:anthropic-tool', ['name' => 'LookUpOrder'])->expectsOutputToContain('already exists');

        expect(File::get($path))->toEndWith('// edited');

        $this->artisan('make:anthropic-tool', ['name' => 'LookUpOrder', '--force' => true])->assertSuccessful();

        expect(File::get($path))->not->toContain('// edited');

        require $path;

        $tool = Anthropic::tool('App\Tools\LookUpOrder');

        expect(File::get($path))->toContain('namespace App\Tools;')
            ->and($tool->name)->toBe('look_up_order')
            ->and($tool->description)->toBe('What the tool does, when Claude should use it and when not, and what it returns.')
            ->and($tool->toArray()['input_schema']['properties'])->toBe(['query' => ['type' => 'string', 'description' => 'What this input means and how it changes the answer.']])
            ->and($tool->result(Blocks::toolUse('look_up_order', ['query' => 'order 1234'])))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '']);
    } finally {
        File::delete($path);

        if ($madeFolder) {
            File::deleteDirectory(dirname($path));
        }
    }
});

test('a tool class bound to a double keeps its definition, and runs the double', function () {
    app()->bind(ContainerWeatherTool::class, fn () => new class(new WeatherService) extends ContainerWeatherTool
    {
        public function __invoke(string $location): string
        {
            return '15 degrees';
        }
    });

    $tool = Anthropic::tool(ContainerWeatherTool::class);

    expect($tool->name)->toBe('container_weather_tool')
        ->and($tool->description)->toBe('Get the current weather in a given location')
        ->and($tool->toArray()['input_schema']['properties']['location']['description'])->toBe('The city and state, e.g. San Francisco, CA')
        ->and($tool->result(weatherToolUse())['content'])->toBe('15 degrees');
});

test('a tool class mocked in a test answers from the mock', function () {
    $this->mock(ContainerWeatherTool::class, fn ($mock) => $mock->shouldReceive('__invoke')->once()->with('San Francisco, CA')->andReturn('15 degrees'));

    $tool = Anthropic::tool(ContainerWeatherTool::class);

    expect($tool->name)->toBe('container_weather_tool')
        ->and($tool->description)->toBe('Get the current weather in a given location')
        ->and($tool->result(weatherToolUse())['content'])->toBe('15 degrees');
});

test('a binding alias reads the definition from the object it resolves to', function () {
    app()->instance('weather.tool', new ContainerWeatherTool(new WeatherService));

    expect(Anthropic::tool('weather.tool')->name)->toBe('container_weather_tool');
});

test('an input_schema option takes rules or a JsonSchema type, and a binding to no object throws', function () {
    $location = fn (array $input): string => $input['location'];

    $rules = Anthropic::tool($location, name: 'get_weather', options: ['input_schema' => ['location' => 'required|string']]);
    $type = Anthropic::tool($location, name: 'get_weather', options: ['input_schema' => JsonSchema::object(['location' => JsonSchema::string()->required()])]);
    $types = Anthropic::tool($location, name: 'get_weather', options: ['input_schema' => ['location' => JsonSchema::string()->required()]]);
    // composed: the docs' location, at most 20 characters
    $strict = Anthropic::tool($location, name: 'get_weather', options: ['input_schema' => ['location' => 'required|string|max:20'], 'strict' => true]);

    app()->instance('weather-tool', 'get_weather');

    expect($rules->toArray()['input_schema'])->toBe(['type' => 'object', 'properties' => ['location' => ['type' => 'string']], 'required' => ['location'], 'additionalProperties' => false])
        ->and($rules->result(weatherToolUse())['content'])->toBe('San Francisco, CA')
        ->and($type->toArray()['input_schema']['required'])->toBe(['location'])
        ->and($types->toArray()['input_schema']['required'])->toBe(['location'])
        ->and($strict->toArray()['input_schema']['properties']['location'])->toBe(['type' => 'string', 'description' => '{maxLength: 20}'])
        ->and($strict->result(Blocks::toolUse('get_weather', ['location' => 'San Francisco, California, USA']))['is_error'])->toBeTrue()
        ->and(fn () => Anthropic::tool('weather-tool'))->toThrow(InvalidArgumentException::class, 'not an object');
});
