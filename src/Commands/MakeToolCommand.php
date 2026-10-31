<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Commands;

use Illuminate\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputOption;

/**
 * `php artisan make:anthropic-tool GetWeather`: an invokable tool class in `app/Tools`, which `Anthropic::tool()`
 * resolves from the container and turns into a tool definition.
 */
class MakeToolCommand extends GeneratorCommand
{
    protected $name = 'make:anthropic-tool';

    protected $description = 'Create a tool class Claude can call';

    protected $type = 'Tool';

    protected function getStub(): string
    {
        return __DIR__.'/../../resources/stubs/tool.stub';
    }

    /**
     * @param  string  $rootNamespace
     */
    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Tools';
    }

    /**
     * @return list<array{0: string, 1: string, 2: int, 3: string}>
     */
    protected function getOptions(): array
    {
        return [['force', 'f', InputOption::VALUE_NONE, 'Create the class even if the tool already exists']];
    }
}
