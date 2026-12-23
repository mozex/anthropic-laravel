<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Schema;

use Anthropic\Schema\Schema as ClientSchema;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;

/**
 * Structured output schemas from what a Laravel app already has: a class (as the PHP client takes it), an
 * `Illuminate\JsonSchema` type, a laravel/ai-style array of property types, or a validation-rules array. `format()`
 * gives the `output_config.format` for one, sanitized as the client sanitizes a class's; a schema array of your own goes
 * as it is.
 */
class Schema
{
    /**
     * @param  class-string|array<array-key, mixed>|Type  $schema
     * @return array{type: 'json_schema', schema: array<array-key, mixed>}
     */
    public static function format(string|array|Type $schema): array
    {
        if (is_string($schema) || (is_array($schema) && self::isSchema($schema))) {
            return ClientSchema::format($schema);
        }

        $sent = is_array($schema) && $schema !== [] && self::isRules($schema) ? RulesSchema::of($schema, sent: true) : self::of($schema);

        return ['type' => 'json_schema', 'schema' => ClientSchema::sanitize($sent)];
    }

    /**
     * The schema as written, every constraint in it, as `parse()` checks a reply against it.
     *
     * @param  class-string|array<array-key, mixed>|Type  $schema
     * @return array<array-key, mixed>
     */
    public static function of(string|array|Type $schema): array
    {
        if ($schema === []) {
            throw new InvalidArgumentException('A schema needs at least one property, or one rule.');
        }

        return match (true) {
            is_string($schema) => ClientSchema::of($schema),
            $schema instanceof Type => self::withNulls($schema->toArray()),
            self::isSchema($schema) => $schema,
            self::isProperties($schema) => self::object($schema),
            default => RulesSchema::of($schema),
        };
    }

    /**
     * Whether an array is a validation-rules array, rather than a schema or property types.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function isRules(array $schema): bool
    {
        return ! self::isSchema($schema) && ! self::isProperties($schema);
    }

    /**
     * Whether an array is a JSON schema of your own, told from a rules array by its shape, never by a key alone: a
     * rules array can have a field named `type` or `properties`, and `string`, `integer` and `array` are rules too. It
     * is one when its `type` is or holds `object`, its `properties` map names to schemas, its `anyOf`, `allOf` or
     * `oneOf` lists schemas, or its `$ref` points inside it.
     *
     * @param  array<array-key, mixed>  $schema
     */
    private static function isSchema(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        $properties = $schema['properties'] ?? null;
        $isObject = fn (mixed $value): bool => is_array($value) && $value !== [] && ! array_is_list($value);
        $listsSchemas = fn (mixed $list): bool => is_array($list) && $list !== [] && array_is_list($list) && array_filter($list, fn (mixed $one): bool => ! $isObject($one)) === [];

        return $type === 'object'
            || (is_array($type) && in_array('object', $type, true))
            || (is_array($properties) && $properties !== [] && ! array_is_list($properties) && array_filter($properties, fn (mixed $one): bool => ! is_array($one) || ($one !== [] && array_is_list($one))) === [])
            || $listsSchemas($schema['anyOf'] ?? null)
            || $listsSchemas($schema['allOf'] ?? null)
            || $listsSchemas($schema['oneOf'] ?? null)
            || (is_string($schema['$ref'] ?? null) && str_starts_with($schema['$ref'], '#'));
    }

    /**
     * A laravel/ai-style array of property types, as one object.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        /** @var array<string, Type> $properties */
        return self::withNulls(JsonSchema::object($properties)->toArray());
    }

    /**
     * A builder's schema with null among the values of each nullable enum, which `->nullable()->enum([...])` leaves out: as
     * it's written, no value but the listed ones passes, null neither.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $schema
     * @return array<TKey, mixed>
     */
    private static function withNulls(array $schema): array
    {
        if (is_array($schema['enum'] ?? null) && is_array($schema['type'] ?? null) && array_is_list($schema['type']) && in_array('null', $schema['type'], true) && ! in_array(null, $schema['enum'], true)) {
            $schema['enum'] = [...$schema['enum'], null];
        }

        return array_map(fn (mixed $child): mixed => is_array($child) ? self::withNulls($child) : $child, $schema);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    private static function isProperties(array $schema): bool
    {
        return $schema !== [] && array_filter($schema, fn (mixed $value): bool => ! $value instanceof Type) === [];
    }
}
