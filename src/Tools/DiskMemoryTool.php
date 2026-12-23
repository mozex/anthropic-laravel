<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Tools;

use Anthropic\Exceptions\ToolError;
use Anthropic\Tools\Memory\StoredMemoryTool;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use InvalidArgumentException;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\FileAttributes;
use RuntimeException;
use Throwable;

/**
 * The memory tool on a `Storage` disk: `/memories` is a directory of the disk (`memories`, or one per user, as
 * `"memories/{$user->id}"`), so the files can live on S3 as well as on the local disk. It answers with the same texts as
 * the client's `FilesystemMemoryTool`. A listing reads each directory once, its entries' kinds and sizes with it, since
 * on S3 every call is a request. A disk has no exclusive create or safe move, so `create` and `rename` check that
 * nothing is there first, which another writer can race, and a local disk writes a file in place. A failure names the
 * path under `/memories`, never the disk's: whatever the disk throws, whose message can hold the path on disk, is wrapped.
 */
class DiskMemoryTool extends StoredMemoryTool
{
    private readonly string $directory;

    /**
     * @param  string  $directory  the disk's directory that is `/memories` (`.` for the whole disk), without `..` or an empty
     *                             part, which an ID that's missing leaves
     * @param  array<string, mixed>  $options  the definition's other keys, as they are
     */
    public function __construct(
        private readonly FilesystemAdapter $disk,
        string $directory = 'memories',
        array $options = [],
    ) {
        parent::__construct($options);

        // normalized once, so a moved file's path is the directory's own
        $parts = explode('/', str_replace('\\', '/', $directory));

        // `memories/{$user?->id}` without an ID would be the directory that holds every user's
        if (array_filter($parts, fn (string $part): bool => trim($part) === '') !== []) {
            throw new InvalidArgumentException("The memory directory [{$directory}] has an empty part: is an ID missing from it? Give `.` for the whole disk.");
        }

        $parts = array_values(array_filter($parts, fn (string $part): bool => $part !== '.'));

        if (in_array('..', $parts, true)) {
            throw new InvalidArgumentException("The memory directory [{$directory}] can't contain `..`.");
        }

        $this->directory = implode('/', $parts);
    }

    protected function confine(string $path, string $memoryPath): void
    {
        // on a local disk, a Windows path with `:` names a file's hidden stream, out of every listing
        if (PHP_OS_FAMILY === 'Windows' && str_contains($path, ':')) {
            throw new ToolError("Error: The path {$memoryPath} can't contain `:` on this system.");
        }
    }

    protected function kind(string $path): ?string
    {
        // there before Claude's first call, as the docs have it, even on a disk with no directories of its own
        if ($path === '') {
            return 'directory';
        }

        $full = $this->full($path);

        try {
            return match (true) {
                $this->disk->fileExists($full) => 'file',
                $this->disk->directoryExists($full) => 'directory',
                default => null,
            };
        } catch (CorruptedPathDetected) {
            // a name Flysystem won't take (a zero-width joiner, a bidirectional mark) holds nothing here
            return null;
        } catch (Throwable $e) {
            throw $this->failed('check', $path, $e);
        }
    }

    protected function read(string $path): string
    {
        return $this->attempt(fn (): ?string => $this->disk->get($this->full($path)), 'read', $path) ?? throw $this->failed('read', $path);
    }

    protected function write(string $path, string $contents): void
    {
        if (! $this->attempt(fn (): bool => $this->disk->put($this->full($path), $contents) !== false, 'write', $path)) {
            throw $this->failed('write', $path);
        }
    }

    protected function createFile(string $path, string $contents): bool
    {
        if ($this->kind($path) !== null) {
            return false;
        }

        $this->write($path, $contents);

        return true;
    }

    protected function remove(string $path): void
    {
        $full = $this->full($path);
        $directory = $this->kind($path) === 'directory';
        $removed = $this->attempt(fn (): bool => $directory ? $this->disk->deleteDirectory($full) : $this->disk->delete($full), 'delete', $path);

        if (! $removed) {
            throw $this->failed('delete', $path);
        }
    }

    protected function move(string $from, string $to): void
    {
        $source = $this->full($from);
        $target = $this->full($to);

        if ($this->kind($from) !== 'directory') {
            if (! $this->attempt(fn (): bool => $this->disk->move($source, $target), 'move', $from)) {
                throw $this->failed('move', $from);
            }

            return;
        }

        $moved = $this->attempt(function () use ($source, $target): bool {
            // directory by directory, so an empty one goes too, then file by file: a disk like S3 can't move a directory
            foreach ([$source, ...$this->disk->allDirectories($source)] as $directory) {
                $copy = $target.substr($directory, strlen($source));

                if (! $this->disk->directoryExists($copy) && ! $this->disk->makeDirectory($copy)) {
                    return false;
                }
            }

            foreach ($this->disk->allFiles($source) as $file) {
                if (! $this->disk->move($file, $target.substr($file, strlen($source)))) {
                    return false;
                }
            }

            // never deleted with a file in it: a case-insensitive disk can read a case variant of the source as the
            // source, and moving into it moves nothing out
            return $this->disk->allFiles($source) === [] && $this->disk->deleteDirectory($source);
        }, 'move', $from);

        if (! $moved) {
            throw $this->failed('move', $from);
        }
    }

    protected function children(string $directory): array
    {
        return $this->attempt(function () use ($directory): array {
            $children = [];

            foreach ($this->disk->getDriver()->listContents($this->full($directory), false) as $item) {
                $name = basename($item->path());

                // an S3 key that is a file and a prefix too reads as the file, as kind() does; a name Flysystem won't
                // take (put there from outside) can't be reached, so it isn't listed
                if (($children[$name]['kind'] ?? null) === 'file' || preg_match('#\p{C}#u', $name) === 1) {
                    continue;
                }

                $children[$name] = $item instanceof FileAttributes
                    ? ['kind' => 'file', 'size' => $item->fileSize() ?? $this->disk->size($item->path()), 'link' => false]
                    : ['kind' => 'directory', 'size' => 0, 'link' => false];
            }

            return $children;
        }, 'list', $directory);
    }

    private function full(string $path): string
    {
        return match (true) {
            $path === '' => $this->directory,
            $this->directory === '' => $path,
            default => "{$this->directory}/{$path}",
        };
    }

    /**
     * Runs a disk call, whatever it throws becoming an exception that names the `/memories` path: Flysystem's hold the
     * path on disk, and so do PHP's own, as a directory iterator's.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function attempt(Closure $call, string $action, string $path): mixed
    {
        try {
            return $call();
        } catch (Throwable $e) {
            throw $this->failed($action, $path, $e);
        }
    }

    private function failed(string $action, string $path, ?Throwable $previous = null): RuntimeException
    {
        return new RuntimeException("The memory tool couldn't {$action} /memories".($path === '' ? '' : "/{$path}").'.', previous: $previous);
    }
}
