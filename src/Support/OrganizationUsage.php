<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Support;

use Anthropic\Contracts\Resources\OrganizationContract;
use Anthropic\Responses\Organization\AnalyticsGroup;
use Carbon\CarbonInterface;
use ErrorException;
use Generator;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use TypeError;

/**
 * The organization's usage and cost from the Usage and Cost Analytics API, summed by one dimension over the last days,
 * for `anthropic:usage --organization`, `anthropic:cost` and the usage digest. Every `--by` covers the same whole UTC
 * hours, at most 31 days (the API's span); a cost is summed exactly, in millionths of a cent, and rounded once.
 *
 * @internal
 */
class OrganizationUsage
{
    /**
     * The `--by` values, each with the dimension it groups by (`day` sums hourly buckets by their date).
     */
    public const DIMENSIONS = ['model' => 'model', 'workspace' => 'workspace_id', 'api_key' => 'api_key_id', 'product' => 'product', 'day' => null];

    public const LABELS = ['model' => 'Model', 'workspace' => 'Workspace', 'api_key' => 'API key', 'product' => 'Product', 'day' => 'Day (UTC)'];

    public const MAX_DAYS = 31;

    /**
     * The analytics data's lag, which both commands state.
     */
    public const FRESHNESS = 'The figures usually lag the usage by about 4 hours (up to a day), and can change later.';

    /**
     * The tokens of the last days before `$now` (the current hour by default), by the dimension, the most first (by
     * day, in date order).
     *
     * @return array<string, array{requests: int, input: int, output: int, cache_read: int, cache_write: int}>
     */
    public static function usage(OrganizationContract $organization, int $days, string $by, ?CarbonInterface $now = null): array
    {
        $sums = [];

        foreach (self::rows($organization->analytics()->usage()->iterate(self::parameters($days, $by, $now))) as $row) {
            $key = self::key($row->group, $row->startingAt, $by);
            $sums[$key] ??= ['requests' => 0, 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];
            $sums[$key]['requests'] += $row->usage->requests ?? 0;
            $sums[$key]['input'] += $row->usage->uncachedInputTokens;
            $sums[$key]['output'] += $row->usage->outputTokens;
            $sums[$key]['cache_read'] += $row->usage->cacheReadInputTokens;
            $sums[$key]['cache_write'] += $row->usage->cacheCreation->ephemeral1hInputTokens + $row->usage->cacheCreation->ephemeral5mInputTokens;
        }

        return self::sorted($sums, $by, fn (array $row): int => $row['input'] + $row['output']);
    }

    /**
     * The cost of the last days before `$now` in millionths of a US cent (the API's amounts are decimal strings of
     * cents), by the dimension, the most first (by day, in date order). `dollars()` formats one.
     *
     * @return array<string, array{requests: int, micro_cents: int}>
     */
    public static function cost(OrganizationContract $organization, int $days, string $by, ?CarbonInterface $now = null): array
    {
        $sums = [];

        foreach (self::rows($organization->analytics()->cost()->iterate(self::parameters($days, $by, $now))) as $row) {
            $key = self::key($row->group, $row->startingAt, $by);
            $sums[$key] ??= ['requests' => 0, 'micro_cents' => 0];
            $sums[$key]['requests'] += $row->cost->requests ?? 0;
            $sums[$key]['micro_cents'] += self::microCents($row->cost->amount);
        }

        return self::sorted($sums, $by, fn (array $row): int => $row['micro_cents']);
    }

    /**
     * Millionths of a cent as US dollars, rounded to the cent once, half away from zero: `"1,234.56"`.
     */
    public static function dollars(int $microCents): string
    {
        $cents = intdiv(abs($microCents) + 500_000, 1_000_000);

        return ($microCents < 0 && $cents > 0 ? '-' : '').number_format(intdiv($cents, 100)).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * The query for the last days: whole UTC hours, as the API rounds them, grouped by the dimension, or in hourly
     * buckets for `day` (daily buckets would round to midnight, a window the other views don't cover), a page of the
     * most rows the API gives.
     *
     * @return array<string, mixed>
     */
    private static function parameters(int $days, string $by, ?CarbonInterface $now): array
    {
        $now = ($now ?? Date::now())->toImmutable()->utc()->startOfHour();
        $dimension = self::DIMENSIONS[$by] ?? null;

        return [
            'starting_at' => $now->subDays($days)->format('Y-m-d\TH:i:s\Z'),
            'ending_at' => $now->format('Y-m-d\TH:i:s\Z'),
            'limit' => 1000,
            ...($dimension === null ? ['time_bucket_width' => '1h'] : ['group_by' => [$dimension]]),
        ];
    }

    /**
     * The rows as they come, and one exception for an answer that isn't the API's (a gateway's own JSON, say), where PHP
     * would otherwise throw whatever its shape breaks first.
     *
     * @template TRow
     *
     * @param  iterable<TRow>  $rows
     * @return Generator<int, TRow>
     */
    private static function rows(iterable $rows): Generator
    {
        try {
            foreach ($rows as $row) {
                yield $row;
            }
        } catch (ErrorException|TypeError $e) {
            throw new RuntimeException("The answer isn't one of the Usage and Cost Analytics API's: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * What a row is summed under. Usage of no model reads `no-model` in rows from before November 2026, null since.
     */
    private static function key(AnalyticsGroup $group, string $startingAt, string $by): string
    {
        return match ($by) {
            'day' => substr($startingAt, 0, 10),
            'workspace' => $group->workspaceId ?? 'no workspace',
            'api_key' => $group->apiKeyId ?? 'no API key',
            'product' => $group->product ?? 'no product',
            default => $group->model === null || $group->model === 'no-model' ? 'no model' : $group->model,
        };
    }

    /**
     * @template TRow of array<string, int>
     *
     * @param  array<string, TRow>  $sums
     * @param  callable(TRow): int  $size
     * @return array<string, TRow>
     */
    private static function sorted(array $sums, string $by, callable $size): array
    {
        if ($by === 'day') {
            ksort($sums);
        } else {
            uasort($sums, fn (array $a, array $b): int => $size($b) <=> $size($a));
        }

        return $sums;
    }

    /**
     * A decimal string of cents (`"41280.000000"`) as an exact count of millionths of a cent.
     */
    private static function microCents(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '+-'), 2), 2, '');
        $micro = (int) $whole * 1_000_000 + (int) str_pad(substr($fraction, 0, 6), 6, '0');

        return $negative ? -$micro : $micro;
    }
}
