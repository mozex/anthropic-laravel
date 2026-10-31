<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Commands;

use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Exceptions\RateLimitException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Laravel\AnthropicManager;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Deletes the workspace's files older than a number of days. A workspace's files are every app's and person's that
 * share its key, the code execution tool's outputs included, so the days are never assumed, `--dry-run` lists what
 * would go, and production asks first.
 */
class FilesPruneCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'anthropic:files:prune
        {--days= : Delete the files created more than this many days ago}
        {--dry-run : List the files that would be deleted, deleting none}
        {--connection= : The Anthropic connection, the default one without it}
        {--force : Delete in production without asking}';

    protected $description = 'Deletes the Files API files older than a number of days.';

    public function handle(AnthropicManager $manager): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($days === false) {
            $this->components->error('--days takes the age, in whole days of at least 1, past which files are deleted.');

            return self::FAILURE;
        }

        $connection = $this->option('connection');
        $files = $manager->connection(is_string($connection) ? $connection : null)->files();
        $cutoff = Date::now()->subDays($days);

        try {
            // every ID first: deleting while paging through opaque cursors could skip files; only the columns the
            // table shows are kept, so a large workspace fits in memory
            $old = [];

            foreach ($files->iterate(['limit' => 1000]) as $file) {
                if (Date::parse($file->createdAt)->lt($cutoff)) {
                    $old[] = [$file->id, $file->filename, $file->createdAt];
                }
            }
        } catch (ErrorException|TransporterException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($old === []) {
            $this->components->info("No file is older than {$days} days.");

            return self::SUCCESS;
        }

        $count = count($old);

        if ($this->option('dry-run')) {
            $this->table(['ID', 'Name', 'Created'], $old);
            $this->components->info("{$count} file(s) older than {$days} days would be deleted.");

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed("This deletes {$count} file(s) from the workspace, for every app that shares its key.")) {
            return self::FAILURE;
        }

        $deleted = 0;

        foreach ($old as [$id]) {
            try {
                // a rate limit waits what the API asks, then tries once more
                retry(
                    2,
                    fn () => $files->delete($id),
                    fn (int $attempt, Throwable $e): int => $e instanceof RateLimitException ? max(1, $e->getRetryAfter() ?? 1) * 1000 : 0,
                    fn (Throwable $e): bool => $e instanceof RateLimitException,
                );
                $deleted++;
            } catch (NotFoundException) {
                // gone since the listing: deleted elsewhere, or past the 30 days an expired file stays listed
                $deleted++;
            } catch (ErrorException|TransporterException $e) {
                $this->components->error("{$id}: {$e->getMessage()}");
            }
        }

        $this->components->info("{$deleted} of {$count} file(s) deleted.");

        return $deleted === $count ? self::SUCCESS : self::FAILURE;
    }
}
