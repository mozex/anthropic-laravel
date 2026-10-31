<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources;

use Anthropic\Contracts\Resources\MessagesContract;
use Anthropic\Exceptions\StructuredOutputException;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Laravel\Schema\Schema;
use Anthropic\Laravel\Threads\MessageThread;
use Anthropic\Responses\Messages\CountTokensResponse;
use Anthropic\Responses\Messages\CreateResponse;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;

/**
 * A connection's Messages resource whose streams have Laravel's responses (`toEventStream()` and the others): the PHP
 * client's resource gets every call, a fake's resource assertions included.
 *
 * @mixin \Anthropic\Resources\Messages
 */
class Messages implements MessagesContract
{
    public function __construct(private readonly MessagesContract $messages) {}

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
     * Asks for structured output and returns it: the class built, or the checked value. `$schema` is anything
     * `Schema::format()` takes; with a rules array, the reply is checked against every rule by Laravel's validator.
     * A reply that fails gets `$retries` more tries, with the reply and what's wrong with it sent back (a billed call
     * each), unless it also calls a tool; a refusal, a cut-off reply and one without JSON throw at once.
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

        while (true) {
            $response = $this->create($parameters);

            try {
                return $this->parsed($response, $schema);
            } catch (StructuredOutputException $e) {
                // a reply calling a tool can't be answered with text alone: its tool_use needs a tool_result
                if ($e->reason !== 'invalid' || $response->stop_reason === 'tool_use' || $retries < 1) {
                    throw $e;
                }

                $retries--;
                $messages = is_array($parameters['messages'] ?? null) ? $parameters['messages'] : [];
                $parameters['messages'] = [
                    ...$messages,
                    ['role' => 'assistant', 'content' => $response->toArray()['content']],
                    ['role' => 'user', 'content' => "Your reply doesn't match the schema:\n- ".implode("\n- ", $e->errors)."\nAnswer again, fixing these."],
                ];
            }
        }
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
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->messages->{$method}(...$parameters);
    }
}
