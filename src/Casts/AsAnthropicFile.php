<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Casts;

use Anthropic\Laravel\Files\AnthropicFile;
use Anthropic\Responses\Files\FileResponse;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A column holding a Files API `file_id`, read as an `AnthropicFile` and set from one, a `FileResponse` or the ID. Name a
 * connection for its calls with `AsAnthropicFile::class.':support'`; the default one otherwise. The model's array and
 * JSON hold the ID.
 *
 * @implements CastsAttributes<AnthropicFile|null, AnthropicFile|FileResponse|string|null>
 */
class AsAnthropicFile implements CastsAttributes, SerializesCastableAttributes
{
    /**
     * Eloquent would hand back a `FileResponse` that was set as it was, until the model is read again.
     */
    public bool $withoutObjectCaching = true;

    public function __construct(private readonly ?string $connection = null) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?AnthropicFile
    {
        return is_string($value) && $value !== '' ? new AnthropicFile($value, $this->connection) : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof AnthropicFile || $value instanceof FileResponse ? $value->id : $value;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof AnthropicFile ? $value->id : null;
    }
}
