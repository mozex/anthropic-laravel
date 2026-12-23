<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Commands;

use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Exceptions\UnserializableResponse;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Exceptions\ApiKeyIsMissing;
use Anthropic\Laravel\Support\OrganizationUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

class CostCommand extends Command
{
    protected $signature = 'anthropic:cost
        {--days=30 : How many days back to sum, at most 31}
        {--by=model : What to group by: model, workspace, api_key, product or day}';

    protected $description = 'Sums the organization\'s cost in US dollars from the Admin API, by model, workspace, API key, product or day.';

    public function handle(AnthropicManager $manager): int
    {
        $by = $this->option('by');
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => OrganizationUsage::MAX_DAYS]]);

        if (! is_string($by) || ! array_key_exists($by, OrganizationUsage::DIMENSIONS) || $days === false) {
            $this->components->error('--by takes model, workspace, api_key, product or day, and --days a whole number from 1 to 31.');

            return self::FAILURE;
        }

        try {
            $rows = OrganizationUsage::cost($manager->organization(), $days, $by);
        } catch (ApiKeyIsMissing|ErrorException|TransporterException|UnserializableResponse|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->components->info("No cost in the last {$days} ".Str::plural('day', $days).'. '.OrganizationUsage::FRESHNESS);

            return self::SUCCESS;
        }

        $this->table(
            [OrganizationUsage::LABELS[$by], 'Requests', 'Cost (USD)'],
            [
                ...array_map(fn (string $key, array $row): array => [$key, number_format($row['requests']), OrganizationUsage::dollars($row['micro_cents'])], array_keys($rows), $rows),
                ['Total', number_format(array_sum(array_column($rows, 'requests'))), OrganizationUsage::dollars(array_sum(array_column($rows, 'micro_cents')))],
            ],
        );

        $this->components->info(OrganizationUsage::FRESHNESS);

        return self::SUCCESS;
    }
}
