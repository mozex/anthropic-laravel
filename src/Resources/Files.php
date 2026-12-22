<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources;

use Anthropic\Contracts\Resources\FilesContract;
use Anthropic\Responses\Files\DeletedFileResponse;
use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\ValueObjects\Upload;
use Generator;
use GuzzleHttp\Psr7\Utils;
use Http\Discovery\Psr17Factory;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A connection's Files resource that takes Laravel's files: an `UploadedFile` (under the name it was uploaded with) or
 * any `SplFileInfo` as an upload, `uploadFromDisk()` and `downloadToDisk()` streaming to and from a `Storage` disk, never
 * holding a file in memory whole. The PHP client's resource gets every other call, a fake's resource assertions included.
 *
 * @mixin \Anthropic\Resources\Files
 */
class Files implements FilesContract
{
    /**
     * The types that say nothing of a file (S3 stores one for an object put without a type), left to the API to detect.
     */
    private const GENERIC_TYPES = ['application/octet-stream', 'binary/octet-stream'];

    public function __construct(private readonly FilesContract $files) {}

    /**
     * Uploads a file: `file` an `UploadedFile` or another `SplFileInfo` (an `Illuminate\Http\File`), an `Upload`, or a
     * stream. An uploaded file goes under its client's name, made one the API takes, and its type is left to the API to
     * detect, since the one the browser sent is the client's to choose.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function upload(array $parameters): FileResponse
    {
        $file = $parameters['file'] ?? null;

        if ($file instanceof SplFileInfo) {
            $parameters['file'] = self::fromFile($file);
        }

        return $this->files->upload($parameters);
    }

    /**
     * Uploads a file from a `Storage` disk as a stream, under its name and the type the disk knows it by.
     *
     * @param  array<string, mixed>  $parameters  the upload's other fields, such as `expires_in_seconds`
     */
    public function uploadFromDisk(string $disk, string $path, array $parameters = []): FileResponse
    {
        $storage = Storage::disk($disk);
        $stream = $storage->readStream($path);

        if (! is_resource($stream)) {
            throw new InvalidArgumentException("The [{$disk}] disk has no file at [{$path}] to upload.");
        }

        $mimeType = $storage->mimeType($path);
        $contentType = is_string($mimeType) && ! in_array($mimeType, self::GENERIC_TYPES, true) ? $mimeType : null;

        return $this->files->upload([...$parameters, 'file' => Upload::fromStream($stream, self::name(basename($path)) ?? 'file', $contentType)]);
    }

    /**
     * Downloads a file onto a `Storage` disk, through a temporary stream (in memory up to 2 MB, in a temporary file
     * beyond): a disk can need the size or a rewind, as S3's uploader does past 5 MB, which a download's body has
     * neither of, and a download that fails or is cut off halfway leaves nothing on the disk.
     */
    public function downloadToDisk(string $fileId, string $disk, string $path): void
    {
        $storage = Storage::disk($disk);
        $buffer = Utils::tryFopen('php://temp', 'w+b');

        try {
            $body = $this->downloadStream($fileId);
            $size = $body->getSize();
            $copied = 0;

            while (! $body->eof()) {
                $bytes = $body->read(1048576);
                $copied += strlen($bytes);

                if (fwrite($buffer, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException("The file [{$fileId}] couldn't be buffered for the [{$disk}] disk.");
                }
            }

            // a body sent without its length (through a proxy, say) ends the same when it's cut off, so the file's own
            // size tells
            $size ??= $this->retrieveMetadata($fileId)->sizeBytes;

            if ($copied < $size) {
                throw new RuntimeException("The download of [{$fileId}] was cut off: {$copied} of {$size} bytes arrived.");
            }

            rewind($buffer);

            if (! $storage->writeStream($path, $buffer)) {
                throw new RuntimeException("The file [{$fileId}] couldn't be written to [{$path}] on the [{$disk}] disk.");
            }
        } finally {
            // a disk may close the stream it was handed
            if (is_resource($buffer)) {
                fclose($buffer);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): FileListResponse
    {
        return $this->files->list($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FileResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        /** @var Generator<int, FileResponse, mixed, void> */
        return $this->files->iterate($parameters);
    }

    public function retrieveMetadata(string $fileId): FileResponse
    {
        return $this->files->retrieveMetadata($fileId);
    }

    public function download(string $fileId): string
    {
        return $this->files->download($fileId);
    }

    /**
     * The file's contents as a stream; over a resource without one, its downloaded bytes.
     */
    public function downloadStream(string $fileId): StreamInterface
    {
        if (method_exists($this->files, 'downloadStream')) {
            $stream = $this->files->downloadStream($fileId);

            if ($stream instanceof StreamInterface) {
                return $stream;
            }
        }

        return (new Psr17Factory)->createStream($this->files->download($fileId));
    }

    public function delete(string $fileId): DeletedFileResponse
    {
        return $this->files->delete($fileId);
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->files->{$method}(...$parameters);
    }

    private static function fromFile(SplFileInfo $file): Upload
    {
        // PHP refused it (past `upload_max_filesize`, say), leaving no file to read
        if ($file instanceof UploadedFile && $file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException($file->getErrorMessage());
        }

        $name = self::name($file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename()) ?? self::name($file->getFilename()) ?? 'file';
        $path = $file->getRealPath();

        if ($path !== false && is_file($path)) {
            return Upload::fromPath($path, $name);
        }

        // a Livewire upload kept on a cloud disk has no local path, only its disk's stream
        $stream = method_exists($file, 'readStream') ? $file->readStream() : null;

        if (! is_resource($stream)) {
            throw new InvalidArgumentException('The file to upload is gone: ['.$file->getFilename().'] has no path.');
        }

        return Upload::fromStream($stream, $name);
    }

    /**
     * A name the API takes: bytes that aren't UTF-8 and each `< > : " | ? * \ /` and control character made `_`, and at
     * most 255 characters, its extension kept; null when nothing is left.
     */
    private static function name(string $name): ?string
    {
        $name = trim((string) preg_replace('/[<>:"|?*\\\\\/\x00-\x1F]/u', '_', mb_scrub($name, 'UTF-8')));

        if (mb_strlen($name) > 255) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $suffix = $extension !== '' && mb_strlen($extension) <= 16 ? '.'.$extension : '';
            $name = mb_substr($name, 0, 255 - mb_strlen($suffix)).$suffix;
        }

        return $name === '' ? null : $name;
    }
}
