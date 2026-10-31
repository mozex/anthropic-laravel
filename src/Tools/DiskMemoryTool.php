<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Tools;

use Anthropic\Tools\Memory\StoredMemoryTool;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use InvalidArgumentException;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * The memory tool on a `Storage` disk: `/memories` is a directory of the disk (`memories`, or one per user, as
 * `"memories/{$user->id}"`), so the files can live on S3 as well as on the local disk. It answers with the same texts as
 * the client's `FilesystemMemoryTool`. A listing reads each directory once, its entries' kinds and sizes with it, since
 * on S3 every call is a request. A disk has no exclusive create or safe move, so `create` and `rename` check that
 * nothing is there first, which another writer can race, and a local disk writes a file in place. A failure names the
 * path under `/memories`, never the disk's: a Flysystem exception, whose message holds the path on disk, is wrapped.
 */
class DiskMemoryTool extends StoredMemoryTool
{
    private readonly string $directory;

    /**
     * @param  string  $directory  the disk's directory that is `/memories`, without `.` or `..`
     * @param  array<string, mixed>  $options  the definition's other keys, as they are
     */
    public function __construct(
        private readonly FilesystemAdapter $disk,
        string $directory = 'memories',
        array $options = [],
    ) {
        parent::__construct($options);

        // normalized once, so a moved file's path is the directory's own
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $directory)), fn (string $part): bool => $part !== '' && $part !== '.'));

        if (in_array('..', $parts, true)) {
            throw new InvalidArgumentException("The memory directory [{$directory}] can't contain `..`.");
        }

        $this->directory = implode('/', $parts);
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
        } catch (FilesystemException $e) {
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
        $removed = $this->attempt(fn (): bool => $this->kind($path) === 'directory' ? $this->disk->deleteDirectory($full) : $this->disk->delete($full), 'delete', $path);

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

        $this->attempt(function () use ($source, $target, $from): void {
            // directory by directory, so an empty one goes too, then file by file: a disk like S3 can't move a directory
            foreach ([$source, ...$this->disk->allDirectories($source)] as $directory) {
                $moved = $target.substr($directory, strlen($source));

                if (! $this->disk->directoryExists($moved) && ! $this->disk->makeDirectory($moved)) {
                    throw $this->failed('move', $from);
                }
            }

            foreach ($this->disk->allFiles($source) as $file) {
                if (! $this->disk->move($file, $target.substr($file, strlen($source)))) {
                    throw $this->failed('move', $from);
                }
            }

            // never deleted with a file in it: a case-insensitive disk can read a case variant of the source as the
            // source, and moving into it moves nothing out
            if ($this->disk->allFiles($source) !== []) {
                throw $this->failed('move', $from);
            }

            if (! $this->disk->deleteDirectory($source)) {
                throw $this->failed('move', $from);
            }
        }, 'move', $from);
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
     * Runs a disk call, a Flysystem exception becoming one that names the `/memories` path.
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
        } catch (FilesystemException $e) {
            throw $this->failed($action, $path, $e);
        }
    }

    private function failed(string $action, string $path, ?FilesystemException $previous = null): RuntimeException
    {
        return new RuntimeException("The memory tool couldn't {$action} /memories".($path === '' ? '' : "/{$path}").'.', previous: $previous);
    }
}
