<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Commands;

use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException as ClientInvalidArgumentException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\ValueObjects\Upload;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Uploads a skill's directory: a new custom skill, or with `--skill` a new version of one. The directory is the app's
 * (a relative path from its base), or a `Storage` disk's with `--disk`.
 */
class SkillsPushCommand extends Command
{
    protected $signature = 'anthropic:skills:push
        {path : The skill\'s directory, with its SKILL.md at the top}
        {--skill= : Push a new version of this skill (its ID) instead of creating one}
        {--display-name= : The new skill\'s label, its SKILL.md name without it}
        {--disk= : Read the directory from this Storage disk}
        {--connection= : The Anthropic connection, the default one without it}';

    protected $description = 'Uploads a skill\'s directory to the Skills API, as a new skill or a new version of one.';

    /**
     * What the options that can't be blank take. An unset variable in a deploy script leaves one blank, or without its
     * value when it isn't quoted, which read as not given would create a new skill on every run, read the app's own
     * directory or push to the default connection.
     */
    private const FILLED = [
        'skill' => 'the ID of the skill to push a new version of',
        'disk' => 'the name of a Storage disk',
        'connection' => 'the name of an Anthropic connection',
    ];

    public function handle(AnthropicManager $manager): int
    {
        foreach (self::FILLED as $option => $takes) {
            if (self::filled($this->option($option)) === null && $this->input->hasParameterOption("--{$option}", true)) {
                $this->components->error("--{$option} takes {$takes}.");

                return self::FAILURE;
            }
        }

        $path = self::filled($this->argument('path'));
        $disk = self::filled($this->option('disk'));
        $skillId = self::filled($this->option('skill'));
        $displayName = self::filled($this->option('display-name'));
        $parameters = $displayName === null ? [] : ['display_name' => $displayName];

        // a blank path is the app's base path, which would go whole, its .env included
        if ($path === null) {
            $this->components->error('The path is the skill\'s directory, with its SKILL.md at the top.');

            return self::FAILURE;
        }

        if ($skillId !== null && $displayName !== null) {
            $this->components->error('--display-name labels a new skill; a version takes its skill\'s label.');

            return self::FAILURE;
        }

        $skills = $manager->connection(self::filled($this->option('connection')))->skills();

        try {
            $pushed = match (true) {
                $skillId !== null && $disk !== null => $skills->createVersionFromDisk($skillId, $disk, $path),
                $skillId !== null => $skills->versions()->create($skillId, ['files' => $this->localFiles($path)]),
                $disk !== null => $skills->createFromDisk($disk, $path, $parameters),
                default => $skills->create([...$parameters, 'files' => $this->localFiles($path)]),
            };
        } catch (ErrorException|TransporterException|ClientInvalidArgumentException|InvalidArgumentException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($pushed instanceof SkillResponse) {
            $this->components->info("Created the skill [{$pushed->displayName}]: {$pushed->id}, version {$pushed->latestVersionId}.");
            $this->components->bulletList(["Push its next version with --skill={$pushed->id}."]);
        } else {
            $this->components->info("Pushed version {$pushed->id} of [{$pushed->name}] ({$pushed->skillId}).");
        }

        return self::SUCCESS;
    }

    /**
     * The files below a local directory: an absolute path (`/srv/skill`, `C:\skill`) as it is, any other from the
     * app's base path. A directory without a `SKILL.md` at its top is another one (`.`, the app itself), so none of its
     * files is opened.
     *
     * @return list<Upload>
     */
    private function localFiles(string $path): array
    {
        $directory = preg_match('#^([A-Za-z]:)?[\\\\/]#', $path) === 1 ? $path : $this->laravel->basePath($path);

        if (is_dir($directory) && ! is_file($directory.DIRECTORY_SEPARATOR.'SKILL.md')) {
            throw new InvalidArgumentException("[{$path}] has no SKILL.md at its top, so it isn't a skill's directory.");
        }

        return Upload::fromDirectory($directory);
    }

    private static function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
