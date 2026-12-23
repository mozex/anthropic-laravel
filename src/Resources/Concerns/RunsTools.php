<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources\Concerns;

use Anthropic\Contracts\ToolContract;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Events\ToolCalled;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;
use Throwable;

/**
 * What a tool runner gets from Laravel: tools the container builds, a `ToolCalled` event per call, and a report of each
 * exception a tool threw, while Claude still gets it as an error.
 */
trait RunsTools
{
    /**
     * A tool given as a class name or an invokable object goes through `Anthropic::tool()`; a `ToolContract` class name is built
     * by the container and used as it is.
     *
     * @param  array<array-key, class-string|object|ToolContract|array<array-key, mixed>>  $tools
     * @return list<ToolContract|array<array-key, mixed>>
     */
    private static function resolvedTools(array $tools): array
    {
        $container = Container::getInstance();

        return array_map(fn (string|object|array $tool): ToolContract|array => match (true) {
            $tool instanceof ToolContract, is_array($tool) => $tool,
            is_string($tool) && is_subclass_of($tool, ToolContract::class) => self::handler($container, $tool),
            default => $container->make(AnthropicManager::class)->tool($tool),
        }, array_values($tools));
    }

    /**
     * What a runner does with each call: `onToolCall()` gets it.
     *
     * @param  string  $connection  the connection's name
     * @param  array<array-key, mixed>  $call
     * @param  array<string, mixed>  $result
     */
    private static function toolCalled(string $connection, array $call, array $result, ?Throwable $error): void
    {
        $container = Container::getInstance();

        if ($error !== null && $container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)->report($error);
        }

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(new ToolCalled(
                $connection,
                is_string($call['name'] ?? null) ? $call['name'] : '',
                is_string($call['id'] ?? null) ? $call['id'] : '',
                is_string($call['toolset_name'] ?? null) ? $call['toolset_name'] : null,
                is_array($call['input'] ?? null) ? $call['input'] : [],
                $result,
                ($result['is_error'] ?? false) === true,
                is_string($call['session_id'] ?? null) ? $call['session_id'] : null,
            ));
        }
    }

    /**
     * A `ToolContract` class (a toolset's handler) the container builds; a binding can resolve its name to anything.
     */
    private static function handler(Container $container, string $class): ToolContract
    {
        $handler = $container->make($class);

        if (! $handler instanceof ToolContract) {
            throw new InvalidArgumentException("The container resolved the tool [{$class}] to ".get_debug_type($handler).', not a ToolContract.');
        }

        return $handler;
    }
}
