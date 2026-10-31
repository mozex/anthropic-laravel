<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Files;

use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Resources\Files;
use Anthropic\Responses\Files\DeletedFileResponse;
use Anthropic\Responses\Files\FileResponse;
use JsonSerializable;
use Stringable;

/**
 * A file on the Files API, by its ID, as `AsAnthropicFile` reads a model's column: the content block that references
 * it, and its metadata, contents and deletion through its connection (the default one, unless the cast names another).
 */
class AnthropicFile implements JsonSerializable, Stringable
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $connection = null,
    ) {}

    /**
     * The content block that references the file: a `document` (a PDF or text) or an `image`, or a `container_upload`
     * for the code execution tool.
     *
     * @return array<string, mixed>
     */
    public function block(string $type = 'document'): array
    {
        return $type === 'container_upload'
            ? ['type' => 'container_upload', 'file_id' => $this->id]
            : ['type' => $type, 'source' => ['type' => 'file', 'file_id' => $this->id]];
    }

    public function metadata(): FileResponse
    {
        return $this->files()->retrieveMetadata($this->id);
    }

    public function download(): string
    {
        return $this->files()->download($this->id);
    }

    public function downloadToDisk(string $disk, string $path): void
    {
        $this->files()->downloadToDisk($this->id, $disk, $path);
    }

    public function delete(): DeletedFileResponse
    {
        return $this->files()->delete($this->id);
    }

    public function jsonSerialize(): string
    {
        return $this->id;
    }

    public function __toString(): string
    {
        return $this->id;
    }

    private function files(): Files
    {
        return app(AnthropicManager::class)->connection($this->connection)->files();
    }
}
