<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources;

use Anthropic\Contracts\Resources\SkillsContract;
use Anthropic\Contracts\Resources\SkillVersionsContract;
use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\SkillListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\ValueObjects\Upload;
use Generator;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\WhitespacePathNormalizer;
use RuntimeException;

/**
 * A connection's Skills resource that also takes a skill's directory on a `Storage` disk: `createFromDisk()` and
 * `createVersionFromDisk()` send every file below it, each opened only when the request reaches it. The PHP client's
 * resource gets every other call, a fake's resource assertions included.
 *
 * @mixin \Anthropic\Resources\Skills
 */
class Skills implements SkillsContract
{
    public function __construct(private readonly SkillsContract $skills) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): SkillResponse
    {
        return $this->skills->create($parameters);
    }

    /**
     * Creates a skill from the files below a directory on a disk, each named with the directory's last part and its
     * path inside it (`skills/refunds` sends `refunds/SKILL.md`, `refunds/scripts/check.py`). A directory without a
     * `SKILL.md` at its top is refused before any file is read.
     *
     * @param  array<string, mixed>  $parameters  the skill's other fields, such as `display_name`
     */
    public function createFromDisk(string $disk, string $directory, array $parameters = []): SkillResponse
    {
        return $this->skills->create([...$parameters, 'files' => self::filesOnDisk($disk, $directory)]);
    }

    /**
     * Creates a new version of a skill from the files below a directory on a disk, its whole file set.
     */
    public function createVersionFromDisk(string $skillId, string $disk, string $directory): SkillVersionResponse
    {
        return $this->skills->versions()->create($skillId, ['files' => self::filesOnDisk($disk, $directory)]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): SkillListResponse
    {
        return $this->skills->list($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SkillResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        /** @var Generator<int, SkillResponse, mixed, void> */
        return $this->skills->iterate($parameters);
    }

    public function retrieve(string $skillId): SkillResponse
    {
        return $this->skills->retrieve($skillId);
    }

    public function delete(string $skillId): DeletedSkillResponse
    {
        return $this->skills->delete($skillId);
    }

    public function versions(): SkillVersionsContract
    {
        return $this->skills->versions();
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->skills->{$method}(...$parameters);
    }

    /**
     * The files below a directory on a disk as a skill's uploads, in name order. Each is opened when the request
     * reaches it, so a disk such as S3 doesn't hold one connection per file open while the others are copied.
     *
     * @return list<Upload>
     */
    private static function filesOnDisk(string $disk, string $directory): array
    {
        // as the disk lists its paths (`./`, `//` and `\` folded), so each one's part inside the directory cuts cleanly
        $directory = (new WhitespacePathNormalizer)->normalizePath($directory);
        $storage = Storage::disk($disk);
        $files = $directory === '' ? [] : array_filter($storage->allFiles($directory), fn (string $path): bool => str_starts_with($path, $directory.'/'));

        if ($files === []) {
            throw new InvalidArgumentException("The [{$disk}] disk has no file under [{$directory}] to upload as a skill.");
        }

        if (! in_array($directory.'/SKILL.md', $files, true)) {
            throw new InvalidArgumentException("The [{$disk}] disk has no SKILL.md at the top of [{$directory}], so it isn't a skill's directory.");
        }

        sort($files);
        $name = basename($directory);

        return array_map(
            fn (string $path): Upload => Upload::fromStream(self::opened($storage, $disk, $path), $name.'/'.substr($path, strlen($directory) + 1)),
            $files,
        );
    }

    /**
     * A stream that opens the file on its disk at its first read, and closes it at its end.
     */
    private static function opened(Filesystem $storage, string $disk, string $path): PumpStream
    {
        $handle = null;

        return new PumpStream(function (int $length) use ($storage, $disk, $path, &$handle): string|false {
            $handle ??= $storage->readStream($path) ?? throw new RuntimeException("The [{$disk}] disk couldn't open [{$path}] for the skill.");

            if (! is_resource($handle)) {
                return false;
            }

            $chunk = fread($handle, max(1, $length));

            if ($chunk !== false && $chunk !== '') {
                return $chunk;
            }

            // a read that came back empty before the end (a socket timing out) would send half the file
            $cut = ! feof($handle);
            fclose($handle);

            if ($cut) {
                throw new RuntimeException("The [{$disk}] disk stopped sending [{$path}] before its end.");
            }

            return false;
        });
    }
}
