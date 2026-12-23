<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Schema;

use BackedEnum;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\StringRule;
use InvalidArgumentException;
use ReflectionProperty;
use UnitEnum;

/**
 * A JSON schema from a validation-rules array, for the rules it can say: `required`, `present`, `nullable`, `string`,
 * `integer`, `numeric`, `decimal`, `boolean`, `accepted`, `declined`, `array` (with its keys), `email`, `url`, `uuid`, `ipv4`, `ipv6`,
 * `date_format:Y-m-d`, `in:`, `Rule::in()`, `Rule::enum()`, `min`, `max`, `between`, `size` and `regex`, with
 * `address.city` and `tags.*` nesting. A rule it can't say (`exists`, a custom rule, a regex the API can't compile)
 * stays out of the schema; the reply is still checked against every rule.
 *
 * @internal
 */
class RulesSchema
{
    /**
     * The largest `{n,m}` bound a regex keeps in the schema: the API refuses large ranges.
     */
    private const MAX_QUANTIFIER = 100;

    /**
     * @param  array<array-key, mixed>  $rules
     * @param  bool  $sent  what Claude writes structured output to, which asks for a `nullable` field, null or not: it can
     *                      skip an optional property whose value the input has. The check of a reply, and a tool's input,
     *                      let one be missing, as Laravel does.
     * @return array<string, mixed>
     */
    public static function of(array $rules, bool $sent = false): array
    {
        if ($rules === []) {
            throw new InvalidArgumentException('A rules array needs at least one field to make a schema of.');
        }

        $tree = [];
        $lists = [];

        foreach ($rules as $field => $fieldRules) {
            $lists[(string) $field] = self::rules((string) $field, $fieldRules);
        }

        // a field another's rule looks for, null or not, changes what that rule does once it's there
        $lookedFor = array_merge(...array_map(self::lookedFor(...), array_values($lists)));

        foreach ($lists as $field => $list) {
            // the names on the way to the field, as rules write them: `contact`, then `contact.email`
            $segments = preg_split('/(?<!\\\\)\./', (string) $field) ?: [(string) $field];
            $named = array_map(fn (int $index): bool => in_array(implode('.', array_slice($segments, 0, $index + 1)), $lookedFor, true), array_keys($segments));
            $tree = self::insert($tree, self::path((string) $field), $list, $named);
        }

        return self::object($tree, $sent);
    }

    /**
     * A field's dotted path; a dot escaped with a backslash is part of its key, as Laravel reads it.
     *
     * @return non-empty-list<string>
     */
    private static function path(string $field): array
    {
        $segments = array_map(fn (string $segment): string => str_replace('\.', '.', $segment), preg_split('/(?<!\\\\)\./', $field) ?: [$field]);

        foreach ($segments as $segment) {
            if (ctype_digit($segment)) {
                throw new InvalidArgumentException("[{$field}] names a list item by its index: a schema describes every item, as `.*` does.");
            }
        }

        return $segments;
    }

    /**
     * The tree with a field's rules at its dotted path.
     *
     * @param  array<array-key, mixed>  $tree
     * @param  non-empty-list<string>  $path
     * @param  list<mixed>  $rules
     * @param  list<bool>  $lookedFor  for each part of the path, whether another field's rule looks for the field it names
     * @return array<array-key, mixed>
     */
    private static function insert(array $tree, array $path, array $rules, array $lookedFor): array
    {
        $segment = $path[0];
        $path = array_slice($path, 1);
        $node = is_array($tree[$segment] ?? null) ? $tree[$segment] : [];
        $node['lookedFor'] = $lookedFor[0] ?? false;

        if ($path === []) {
            $node['rules'] = $rules;
        } else {
            $node['children'] = self::insert(is_array($node['children'] ?? null) ? $node['children'] : [], $path, $rules, array_slice($lookedFor, 1));
        }

        $tree[$segment] = $node;

        return $tree;
    }

    /**
     * @param  array<array-key, mixed>  $children
     * @return array<string, mixed>
     */
    private static function object(array $children, bool $sent): array
    {
        $properties = [];
        $required = [];

        foreach ($children as $name => $node) {
            $node = is_array($node) ? $node : [];
            $properties[(string) $name] = self::schema($node, $sent);

            if (self::isRequired($node) || ($sent && self::isAskedFor($node))) {
                $required[] = (string) $name;
            }
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    /**
     * The fields a field's rules look for among the data, where null counts as there.
     *
     * @param  list<mixed>  $rules
     * @return list<string>
     */
    private static function lookedFor(array $rules): array
    {
        $fields = [];

        foreach ($rules as $rule) {
            [$name, $argument] = array_pad(explode(':', is_string($rule) ? $rule : '', 2), 2, '');

            if (in_array($name, ['exclude_with', 'missing_with', 'missing_with_all', 'present_with', 'present_with_all'], true)) {
                array_push($fields, ...array_map(trim(...), explode(',', $argument)));
            }
        }

        return $fields;
    }

    /**
     * Whether a field must be there: a rule Laravel fails when it's missing, on it (`sometimes` passes one that is) or on a
     * field inside it.
     *
     * @param  array<array-key, mixed>  $node
     */
    private static function isRequired(array $node): bool
    {
        $names = self::names($node);

        return ($node['optional'] ?? false) !== true
            && (self::holdsRequired($node) || (! in_array('sometimes', $names, true) && array_intersect(['required', 'accepted', 'declined', 'present'], $names) !== []));
    }

    /**
     * Whether Laravel fails a null, `nullable` or not: a rule of the field's own that does, or a field inside it that must be
     * there (`address.city` is missing when `address` is null).
     *
     * @param  array<array-key, mixed>  $node
     */
    private static function refusesNull(array $node): bool
    {
        return array_intersect(['required', 'accepted', 'declined', 'filled'], self::names($node)) !== [] || self::holdsRequired($node);
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    private static function holdsRequired(array $node): bool
    {
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $name => $child) {
            if ($name !== '*' && is_array($child) && self::isRequired($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a field that can be null is one Claude is asked for: `nullable`, with no rule that passes it only when it's
     * missing, its own or another field's. A field without rules of its own, such as the `contact` of `contact.email`, is
     * asked for with one inside it.
     *
     * @param  array<array-key, mixed>  $node
     */
    private static function isAskedFor(array $node): bool
    {
        if (($node['optional'] ?? false) === true || ($node['lookedFor'] ?? false) === true) {
            return false;
        }

        if (! isset($node['rules'])) {
            return array_filter(is_array($node['children'] ?? null) ? $node['children'] : [], fn (mixed $child): bool => is_array($child) && self::isAskedFor($child)) !== [];
        }

        $names = self::names($node);

        return in_array('nullable', $names, true)
            && array_filter($names, fn (string $name): bool => in_array($name, ['sometimes', 'filled'], true) || str_starts_with($name, 'missing')) === [];
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private static function schema(array $node, bool $sent): array
    {
        $rules = is_array($node['rules'] ?? null) ? array_values($node['rules']) : [];
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $keys = self::keys($rules);

        // `array:color,size` takes those keys alone: an object, each key with the `.*` rules, which Laravel applies to
        // the keys present, so none of them requires a key
        if ($keys !== []) {
            $each = is_array($children['*'] ?? null) ? [...$children['*'], 'optional' => true] : [];
            unset($children['*']);
            $children = array_replace(array_fill_keys($keys, $each), $children);
        }

        $names = self::names($node);
        // `declined` says `false` for a field no other rule types or lists the values of: Laravel takes "no" and "off" too
        $type = self::type($names) ?? (in_array('declined', $names, true) && ! self::listsValues($rules) ? 'boolean' : null);

        $schema = match (true) {
            isset($children['*']) => ['type' => 'array', 'items' => self::schema(is_array($children['*']) ? $children['*'] : [], $sent)],
            $children !== [] => self::object($children, $sent),
            default => ['type' => $type ?? 'string'],
        };

        // a `decimal` field is a string holding a number, and Laravel reads its size rules as the number's bounds
        $sized = $schema['type'] === 'string' && in_array('decimal', $names, true) ? 'number' : $schema['type'];

        foreach ($rules as $rule) {
            $schema = [...$schema, ...self::keywords($rule, $sized)];
        }

        if (is_array($schema['enum'] ?? null)) {
            $schema = self::withEnum($schema, $type === null && $children === []);
        }

        // Laravel's `required` and `filled` fail an empty list
        if ($schema['type'] === 'array' && array_intersect(['required', 'filled'], $names) !== []) {
            $schema['minItems'] = max(1, is_int($schema['minItems'] ?? null) ? $schema['minItems'] : 1);
        }

        // a rule that fails a null, on the field or for one inside it, wins over `nullable`
        if (in_array('nullable', $names, true) && ! self::refusesNull($node) && is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];

            if (is_array($schema['enum'] ?? null)) {
                $schema['enum'][] = null;
            }
        }

        return $schema;
    }

    /**
     * The schema with its `enum`, on each item of an array (Laravel checks `in` on each).
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function withEnum(array $schema, bool $untyped): array
    {
        $values = is_array($schema['enum']) ? array_values($schema['enum']) : [];

        if ($values === []) {
            throw new InvalidArgumentException('An in or enum rule allows no value, so no reply could pass it.');
        }

        if ($schema['type'] !== 'array') {
            return self::enumOf($values, $schema, $untyped);
        }

        unset($schema['enum']);
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : [];

        return [...$schema, 'items' => self::enumOf($values, $items, ! isset($items['type']))];
    }

    /**
     * A schema with an `enum` of these values, each as Laravel's `in` compares it, the `(string)` of the reply's
     * value: a number only when it reads back as written (`1.0` doesn't, so it stays a string), a boolean `true` for
     * `"1"` and `false` for `""`. With no rule typing the field, its values type it.
     *
     * @param  list<mixed>  $values
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function enumOf(array $values, array $schema, bool $untyped): array
    {
        $declared = $schema['type'] ?? 'string';
        $type = match (true) {
            $untyped => self::typeOf($values),
            is_array($declared) => array_values(array_filter($declared, fn (mixed $one): bool => $one !== 'null'))[0] ?? 'string',
            default => $declared,
        };
        $readsBack = array_filter($values, fn (mixed $value): bool => is_string($value) && ! (is_numeric($value) && (string) ($value + 0) === $value)) === [];

        if (in_array($type, ['integer', 'number'], true) && $readsBack) {
            $values = array_map(fn (mixed $value): mixed => is_numeric($value) ? $value + 0 : $value, $values);
        } elseif (in_array($type, ['integer', 'number', 'string'], true)) {
            $type = 'string';
            $values = array_map(fn (mixed $value): mixed => is_int($value) || is_float($value) ? (string) $value : $value, $values);
        } elseif ($type === 'boolean') {
            $values = array_values(array_filter(array_map(fn (mixed $value): mixed => match ($value) {
                true, '1' => true,
                false, '' => false,
                default => null,
            }, $values), is_bool(...)));
        }

        if ($values === []) {
            throw new InvalidArgumentException("An in rule allows no value of its field's type, so no reply could pass it.");
        }

        // a nullable field (an array's nullable items) keeps null beside the values
        $nullable = ! $untyped && is_array($declared) && in_array('null', $declared, true);

        return [...$schema, 'type' => $nullable ? [$type, 'null'] : $type, 'enum' => $nullable ? [...$values, null] : $values];
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function typeOf(array $values): string
    {
        return match (true) {
            array_filter($values, fn (mixed $value): bool => ! is_int($value)) === [] => 'integer',
            array_filter($values, fn (mixed $value): bool => ! is_int($value) && ! is_float($value)) === [] => 'number',
            array_filter($values, fn (mixed $value): bool => ! is_bool($value)) === [] => 'boolean',
            default => 'string',
        };
    }

    /**
     * The JSON type a field's rules give it, if any: `decimal` a string, since its places don't survive a JSON
     * number (`20.00` decodes as `20.0`, which reads back as `20`).
     *
     * @param  list<string>  $names
     */
    private static function type(array $names): ?string
    {
        return match (true) {
            in_array('decimal', $names, true) => 'string',
            in_array('integer', $names, true) || in_array('int', $names, true) => 'integer',
            in_array('numeric', $names, true) => 'number',
            in_array('boolean', $names, true) || in_array('bool', $names, true) || in_array('accepted', $names, true) => 'boolean',
            in_array('array', $names, true) || in_array('list', $names, true) => 'array',
            in_array('string', $names, true) => 'string',
            default => null,
        };
    }

    /**
     * Whether a rule lists the values a field can have.
     *
     * @param  list<mixed>  $rules
     */
    private static function listsValues(array $rules): bool
    {
        return array_filter($rules, fn (mixed $rule): bool => $rule instanceof In || $rule instanceof Enum || (is_string($rule) && str_starts_with($rule, 'in:'))) !== [];
    }

    /**
     * The names of a node's string rules, without their arguments (`max` for `max:255`).
     *
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    private static function names(array $node): array
    {
        $rules = is_array($node['rules'] ?? null) ? $node['rules'] : [];

        return array_values(array_map(fn (string $rule): string => explode(':', $rule, 2)[0], array_filter($rules, is_string(...))));
    }

    /**
     * The keys an `array:street,city` rule allows.
     *
     * @param  list<mixed>  $rules
     * @return list<string>
     */
    private static function keys(array $rules): array
    {
        $keys = [];

        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'array:')) {
                $keys = [...$keys, ...array_map(trim(...), explode(',', substr($rule, 6)))];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * The schema keywords one rule says.
     *
     * @return array<string, mixed>
     */
    private static function keywords(mixed $rule, mixed $type): array
    {
        if ($rule instanceof In) {
            return ['enum' => self::inValues($rule)];
        }

        if ($rule instanceof Enum) {
            return ['enum' => self::enumValues($rule)];
        }

        if (! is_string($rule)) {
            return [];
        }

        [$name, $argument] = array_pad(explode(':', $rule, 2), 2, '');
        $arguments = str_getcsv($argument, ',', '"', '');
        $number = is_numeric($arguments[0] ?? null) ? $arguments[0] + 0 : null;
        $limits = match ($type) {
            'string' => ['minLength', 'maxLength'],
            'array' => ['minItems', 'maxItems'],
            'object' => ['minProperties', 'maxProperties'],
            default => ['minimum', 'maximum'],
        };

        return match ($name) {
            'accepted' => ['enum' => [true]],
            'declined' => $type === 'boolean' ? ['enum' => [false]] : [],
            'email' => ['format' => 'email'],
            'url', 'active_url' => ['format' => 'uri'],
            'uuid' => ['format' => 'uuid'],
            'ipv4' => ['format' => 'ipv4'],
            'ipv6' => ['format' => 'ipv6'],
            'date_format' => $argument === 'Y-m-d' ? ['format' => 'date'] : [],
            'decimal' => self::decimal($arguments),
            'in' => ['enum' => $arguments],
            'min' => $number === null ? [] : [$limits[0] => $number],
            'max' => $number === null ? [] : [$limits[1] => $number],
            'size' => $number === null ? [] : [$limits[0] => $number, $limits[1] => $number],
            'between' => $number === null || ! is_numeric($arguments[1] ?? null) ? [] : [$limits[0] => $number, $limits[1] => $arguments[1] + 0],
            'regex' => self::pattern($argument),
            default => [],
        };
    }

    /**
     * A `decimal:2` or `decimal:1,3` rule's places, as a pattern on the string the field is.
     *
     * @param  list<string|null>  $arguments
     * @return array{pattern?: string}
     */
    private static function decimal(array $arguments): array
    {
        if (! ctype_digit($arguments[0] ?? '') || (isset($arguments[1]) && ! ctype_digit($arguments[1]))) {
            return [];
        }

        $min = (int) $arguments[0];
        $max = isset($arguments[1]) ? (int) $arguments[1] : $min;

        if ($max > self::MAX_QUANTIFIER || $min > $max) {
            return [];
        }

        return ['pattern' => match (true) {
            $max === 0 => '^-?\d+$',
            $min === 0 => "^-?\\d+(\\.\\d{1,{$max}})?$",
            $min === $max => "^-?\\d+\\.\\d{{$min}}$",
            default => "^-?\\d+\\.\\d{{$min},{$max}}$",
        }];
    }

    /**
     * A field's rules in their string or array form, as a list, with the fluent rules Laravel reads as strings
     * (`Rule::array()`, `Rule::numeric()`, `Rule::string()`, `Rule::date()`) taken apart as it takes them.
     *
     * @return list<mixed>
     */
    private static function rules(string $field, mixed $rules): array
    {
        if (is_array($rules) && ! array_is_list($rules)) {
            throw new InvalidArgumentException("[{$field}]'s rules have keys, as a JSON schema's would: a schema of your own needs an object type, properties, anyOf, allOf, oneOf or a \$ref at its root.");
        }

        $rules = match (true) {
            is_string($rules) => explode('|', $rules),
            is_array($rules) => $rules,
            default => [$rules],
        };
        $list = [];

        foreach ($rules as $rule) {
            if ($rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof Numeric || $rule instanceof StringRule) {
                array_push($list, ...explode('|', (string) $rule));
            } else {
                $list[] = $rule;
            }
        }

        return $list;
    }

    /**
     * A `regex:/.../flags` rule's pattern, without its delimiters; none when flags change what it means, or when it
     * uses what the API's patterns don't (lookarounds, backreferences, word boundaries, the escapes, anchors, verbs and
     * classes PCRE has alone, possessive quantifiers, large `{n,m}` ranges), which would be a 400.
     *
     * @return array{pattern?: string}
     */
    private static function pattern(string $regex): array
    {
        if (preg_match('/^(.)(.*)\1([a-zA-Z]*)$/s', $regex, $match) !== 1 || $match[3] !== '') {
            return [];
        }

        if (preg_match('/\(\?|\(\*|\\\\[bBpPAzZGQEgkhRKX1-9]|\\\\x\{|\[\[:|[*+?}]\+/', $match[2]) === 1) {
            return [];
        }

        preg_match_all('/\{(\d+)(?:,(\d*))?\}/', $match[2], $bounds);

        if (array_filter([...$bounds[1], ...$bounds[2]], fn (string $bound): bool => $bound !== '' && (int) $bound > self::MAX_QUANTIFIER) !== []) {
            return [];
        }

        return ['pattern' => $match[2]];
    }

    /**
     * @return list<mixed>
     */
    private static function inValues(In $rule): array
    {
        $values = (new ReflectionProperty($rule, 'values'))->getValue($rule);

        return array_values(array_map(fn (mixed $value): mixed => match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            default => $value,
        }, is_array($values) ? $values : []));
    }

    /**
     * The values of the cases `Rule::enum()` takes, after its `only()` and `except()`.
     *
     * @return list<int|string>
     */
    private static function enumValues(Enum $rule): array
    {
        $read = fn (string $property): mixed => property_exists($rule, $property) ? (new ReflectionProperty($rule, $property))->getValue($rule) : null;
        $type = $read('type');

        if (! is_string($type) || ! is_subclass_of($type, BackedEnum::class)) {
            return [];
        }

        $only = is_array($read('only')) ? $read('only') : [];
        $except = is_array($read('except')) ? $read('except') : [];
        $cases = array_filter($type::cases(), fn (BackedEnum $case): bool => $only !== [] ? in_array($case, $only, true) : ! in_array($case, $except, true));

        return array_values(array_map(fn (BackedEnum $case): int|string => $case->value, $cases));
    }
}
