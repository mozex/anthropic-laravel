<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Claude content kept as JSON text in a `longText` column, never a `json` one (whose database can reorder the keys, and
 * a request whose bytes change misses the prompt cache): set as the content, a block list or a string, read back
 * decoded. An empty object reads as `[]`; sending it back through a message thread puts `{}` back where the API needs
 * it.
 *
 * @implements CastsAttributes<mixed, mixed>
 */
class AsClaudeContent implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::encode($value);
    }

    /**
     * The JSON text the column holds, the same for the same content every time.
     */
    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
