<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources;

use Anthropic\Contracts\Resources\MessagesContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException as ClientInvalidArgumentException;
use Anthropic\Exceptions\StructuredOutputException;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Events\ToolCalled;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Laravel\Schema\Schema;
use Anthropic\Laravel\Threads\MessageThread;
use Anthropic\Responses\Messages\CountTokensResponse;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Resumption\AutoResume;
use Anthropic\Resumption\AutoResumes;
use Anthropic\Threads\MessageThread as ClientMessageThread;
use Anthropic\Tools\StreamingToolRunner;
use Anthropic\Tools\ToolRunner;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

/**
 * A connection's Messages resource whose streams have Laravel's responses (`toEventStream()` and the others): the PHP
 * client's resource gets every call, a fake's resource assertions included.
 *
 * @mixin \Anthropic\Resources\Messages
 */
class Messages implements AutoResumes, MessagesContract
{
    /**
     * @param  string  $connection  the connection's name, for the events this resource dispatches itself
     */
    public function __construct(
        private readonly MessagesContract $messages,
        private readonly string $connection = AnthropicManager::DEFAULT,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): CreateResponse
    {
        return $this->messages->create($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function createStreamed(array $parameters): StreamResponse
    {
        return $this->messages->createStreamed($parameters)->as(StreamResponse::class);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function countTokens(array $parameters): CountTokensResponse
    {
        return $this->messages->countTokens($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function fits(array $parameters, int $limit): bool
    {
        return $this->messages->fits($parameters, $limit);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public function trimToFit(array $parameters, int $limit): array
    {
        return $this->messages->trimToFit($parameters, $limit);
    }

    /**
     * A conversation the API keeps between requests, so each turn sends only its new messages. Its turns go through
     * this resource, so a streamed turn gets Laravel's stream responses and every turn the ledger and budgets.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function thread(array $parameters = [], bool $continueUnthreaded = false): MessageThread
    {
        return new MessageThread($this, $parameters, $continueUnthreaded);
    }

    /**
     * The client's tool runner over this resource: a tool given as a class name or an invokable object goes through
     * `Anthropic::tool()` (its definition from the class; a class name's instance from the container), a
     * `ToolContract` class name (a toolset's handler) is built by the container and used as it is, each call
     * dispatches a `ToolCalled` event, and an exception a tool throws is reported, while Claude still gets it as an
     * `is_error` result. With `stream`, each turn is this resource's stream, read inside the loop (the runner reads the
     * rest once the loop body is done, so a browser response can't wrap a turn).
     *
     * @param  array<string, mixed>  $parameters
     * @param  list<class-string|object|ToolContract|array<array-key, mixed>>  $tools
     * @param  bool  $runToolsEagerly  with `stream`, start each tool call while the reply streams
     * @return ($stream is true ? StreamingToolRunner : ToolRunner)
     */
    public function toolRunner(array $parameters, array $tools = [], ?int $maxIterations = null, ClientMessageThread|bool $thread = true, bool $stream = false, bool $runToolsEagerly = false): ToolRunner|StreamingToolRunner
    {
        if ($runToolsEagerly && ! $stream) {
            throw new ClientInvalidArgumentException('runToolsEagerly needs stream: true, since a reply that isn\'t streamed arrives whole.');
        }

        $container = Container::getInstance();
        $tools = array_map(fn (string|object|array $tool): ToolContract|array => match (true) {
            $tool instanceof ToolContract, is_array($tool) => $tool,
            is_string($tool) && is_subclass_of($tool, ToolContract::class) => self::handler($container, $tool),
            default => $container->make(AnthropicManager::class)->tool($tool),
        }, $tools);

        $runner = $stream
            ? new StreamingToolRunner($this, $parameters, $tools, $maxIterations, $thread, $runToolsEagerly)
            : new ToolRunner($this, $parameters, $tools, $maxIterations, $thread);

        return $runner->onToolCall(function (array $call, array $result, ?Throwable $error) use ($container): void {
            if ($error !== null && $container->bound(ExceptionHandler::class)) {
                $container->make(ExceptionHandler::class)->report($error);
            }

            if ($container->bound(Dispatcher::class)) {
                $container->make(Dispatcher::class)->dispatch(new ToolCalled(
                    $this->connection,
                    is_string($call['name'] ?? null) ? $call['name'] : '',
                    is_string($call['id'] ?? null) ? $call['id'] : '',
                    is_string($call['toolset_name'] ?? null) ? $call['toolset_name'] : null,
                    is_array($call['input'] ?? null) ? $call['input'] : [],
                    $result,
                    ($result['is_error'] ?? false) === true,
                ));
            }
        });
    }

    /**
     * Asks for structured output and returns it: the class built, or the checked value. `$schema` is anything
     * `Schema::format()` takes; with a rules array, the reply is checked against every rule by Laravel's validator.
     * A reply that fails gets `$retries` more tries, with the reply and what's wrong with it sent back (a billed call
     * each), unless it also calls a tool. One that never matched the schema (`schema_enforcement_failed`) gets them too, the
     * same request sent again, as the API's docs say. A paused turn goes on, five times at most, unless the connection
     * resumes turns by itself (`max_resumes`) and stopped there; a refusal, a cut-off reply and one without JSON throw at
     * once.
     *
     * @template T of object
     *
     * @param  array<string, mixed>  $parameters
     * @param  class-string<T>|array<array-key, mixed>|Type  $schema
     * @return ($schema is class-string<T> ? T : mixed)
     *
     * @throws StructuredOutputException
     */
    public function structured(array $parameters, string|array|Type $schema, int $retries = 1): mixed
    {
        $outputConfig = is_array($parameters['output_config'] ?? null) ? $parameters['output_config'] : [];
        $parameters['output_config'] = [...$outputConfig, 'format' => Schema::format($schema)];

        $pauses = 0;
        $paused = null;

        while (true) {
            $response = $this->create($paused === null ? $parameters : MessageThread::goingOn($parameters, $paused));

            try {
                return $this->parsed($response, $schema);
            } catch (StructuredOutputException $e) {
                $messages = [
                    ...(is_array($parameters['messages'] ?? null) ? $parameters['messages'] : []),
                    ['role' => 'assistant', 'content' => $response->toArray()['content']],
                ];

                // one that still holds a token reached the connection's own limit, or a budget's
                if ($e->reason === 'pause_turn' && $pauses++ < 5 && ($response->resumptionToken() === null || $this->autoResume() === null)) {
                    $parameters = MessageThread::withContainerOf([...$parameters, 'messages' => $messages], $response);
                    $paused = $response;

                    continue;
                }

                // the reply alone is discarded, so the request that got it goes again as it was
                if ($e->reason === 'schema_enforcement_failed' && $retries-- > 0) {
                    continue;
                }

                // a reply calling a tool can't be answered with text alone: its tool_use needs a tool_result
                if ($e->reason !== 'invalid' || $response->stop_reason === 'tool_use' || $retries < 1) {
                    throw $e;
                }

                $retries--;
                $messages[] = ['role' => 'user', 'content' => "Your reply doesn't match the schema:\n- ".implode("\n- ", $e->errors)."\nAnswer again, fixing these."];
                $parameters = [...MessageThread::withoutToken($parameters), 'messages' => $messages];
                $paused = null;
            }
        }
    }

    /**
     * What finishes the connection's turns by itself (`max_resumes`), for the threads and tool runners over it.
     *
     * @internal
     */
    public function autoResume(): ?AutoResume
    {
        return $this->messages instanceof AutoResumes ? $this->messages->autoResume() : null;
    }

    /**
     * @param  class-string|array<array-key, mixed>|Type  $schema
     */
    private function parsed(CreateResponse $response, string|array|Type $schema): mixed
    {
        if (is_string($schema)) {
            return $response->parse($schema);
        }

        $value = $response->parse(Schema::of($schema));

        if (! is_array($schema) || ! Schema::isRules($schema) || ! is_array($value)) {
            return $value;
        }

        $validator = Validator::make($value, $schema);

        if ($validator->fails()) {
            $errors = $validator->errors()->toArray();

            throw StructuredOutputException::invalid(array_map(fn (string $field, array $messages): string => "{$field}: ".implode(' ', $messages), array_keys($errors), $errors), self::text($response));
        }

        return $validator->validated();
    }

    /**
     * The reply's last text block, which `parse()` read.
     */
    private static function text(CreateResponse $response): string
    {
        $text = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text' && is_string($block->text)) {
                $text = $block->text;
            }
        }

        return $text;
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

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->messages->{$method}(...$parameters);
    }
}
