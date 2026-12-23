<?php

declare(strict_types=1);

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\PermissionDeniedException;
use Anthropic\Exceptions\UnserializableResponse;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Notifications\UsageDigest;
use Anthropic\Resources\Organization\AnalyticsCost;
use Anthropic\Resources\Organization\AnalyticsUsage;
use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Testing\Enums\OverrideStrategy;
use Anthropic\Testing\Responses\Fixtures\Organization\AnalyticsCostListResponseFixture;
use Anthropic\Testing\Responses\Fixtures\Organization\AnalyticsUsageListResponseFixture;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class);

// The rows are the analytics references' examples (claude-opus-5-5, 1,284,500 input tokens, $412.80) and the guide's
// 215,300 five-minute cache writes; the second model, the null row, the second workspace, the half cents and the hourly
// rows are composed.

/**
 * An analytics usage row: the reference's, for the model, window and figures given.
 *
 * @return array<string, mixed>
 */
function analyticsUsageRow(?string $model = 'claude-opus-5-5', int $input = 1284500, int $output = 891000, ?int $requests = 128, string $start = '2026-09-01T00:00:00Z', int $cacheWrite = 0, int $cacheWrite1h = 0): array
{
    $row = AnalyticsUsageListResponseFixture::ATTRIBUTES['data'][0];
    $row['group']['model'] = $model;
    $row['starting_at'] = $start;
    $row['usage']['uncached_input_tokens'] = $input;
    $row['usage']['output_tokens'] = $output;
    $row['usage']['requests'] = $requests;
    $row['usage']['cache_creation'] = ['ephemeral_1h_input_tokens' => $cacheWrite1h, 'ephemeral_5m_input_tokens' => $cacheWrite];

    return $row;
}

/**
 * An analytics cost row: the reference's, for the model, workspace, window and amount (cents) given.
 *
 * @return array<string, mixed>
 */
function analyticsCostRow(string $model = 'claude-opus-5-5', string $amount = '41280.000000', int $requests = 128, string $workspace = 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', string $start = '2026-09-01T00:00:00Z'): array
{
    $row = AnalyticsCostListResponseFixture::ATTRIBUTES['data'][0];
    $row['group']['model'] = $model;
    $row['group']['workspace_id'] = $workspace;
    $row['starting_at'] = $start;
    $row['cost']['amount'] = $amount;
    $row['cost']['requests'] = $requests;

    return $row;
}

/**
 * Analytics rows as the fake's answer, replacing the fixture's own.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function analyticsUsage(array $rows): AnalyticsUsageListResponse
{
    return AnalyticsUsageListResponse::fake([...AnalyticsUsageListResponseFixture::ATTRIBUTES, 'data' => $rows], strategy: OverrideStrategy::Replace);
}

/**
 * @param  list<array<string, mixed>>  $rows
 */
function analyticsCost(array $rows): AnalyticsCostListResponse
{
    return AnalyticsCostListResponse::fake([...AnalyticsCostListResponseFixture::ATTRIBUTES, 'data' => $rows], strategy: OverrideStrategy::Replace);
}

beforeEach(function () {
    config(['anthropic.admin_key' => 'sk-ant-admin01-key']);
    $this->travelTo('2026-10-31 12:34:56Z');
});

test('anthropic:usage --organization sums the analytics API by model, the most first, over whole hours, with a total', function () {
    $fake = Anthropic::fake([analyticsUsage([
        analyticsUsageRow('claude-haiku-4-5', 1000, 500, 3),
        // 200 more cache writes than the guide's, kept an hour
        analyticsUsageRow(cacheWrite: 215300, cacheWrite1h: 200),
        analyticsUsageRow('claude-haiku-4-5', 2000, 1500, null, '2026-09-02T00:00:00Z'),
        // code execution, say, which has no model
        analyticsUsageRow(null, 10, 5, 1),
        // the same, as rows from before November 2026 can have it
        analyticsUsageRow('no-model', 20, 10, 900),
    ])]);

    $this->artisan('anthropic:usage', ['--organization' => true, '--days' => 7])
        ->expectsTable(['Model', 'Requests', 'Input', 'Output', 'Cache read', 'Cache write'], [
            ['claude-opus-5-5', '128', '1,284,500', '891,000', '3,200,000', '215,500'],
            ['claude-haiku-4-5', '3', '3,000', '2,000', '6,400,000', '0'],
            // the most tokens first, whatever the requests
            ['no model', '901', '30', '15', '6,400,000', '0'],
            ['Total', '1,032', '1,287,530', '893,015', '16,000,000', '215,500'],
        ])
        ->expectsOutputToContain('The figures usually lag the usage by about 4 hours')
        ->assertSuccessful();

    $fake->assertSentOn('organization', AnalyticsUsage::class, fn (string $method, array $parameters): bool => $method === 'list'
        && $parameters === ['starting_at' => '2026-10-24T12:00:00Z', 'ending_at' => '2026-10-31T12:00:00Z', 'limit' => 1000, 'group_by' => ['model']]);
});

test('anthropic:usage --organization --by=day sums hourly buckets by their date, over the window the other views cover', function () {
    $fake = Anthropic::fake([analyticsUsage([
        analyticsUsageRow(start: '2026-10-30T13:00:00Z'),
        analyticsUsageRow('claude-haiku-4-5', 1000, 500, 3, '2026-10-29T12:00:00Z'),
        analyticsUsageRow('claude-haiku-4-5', 2000, 1500, 4, '2026-10-30T14:00:00Z'),
    ])]);

    $this->artisan('anthropic:usage', ['--organization' => true, '--by' => 'day', '--days' => 2])
        ->expectsTable(['Day (UTC)', 'Requests', 'Input', 'Output', 'Cache read', 'Cache write'], [
            ['2026-10-29', '3', '1,000', '500', '3,200,000', '0'],
            ['2026-10-30', '132', '1,286,500', '892,500', '6,400,000', '0'],
            ['Total', '135', '1,287,500', '893,000', '9,600,000', '0'],
        ])
        ->assertSuccessful();

    $fake->assertSentOn('organization', AnalyticsUsage::class, fn (string $method, array $parameters): bool => $parameters === ['starting_at' => '2026-10-29T12:00:00Z', 'ending_at' => '2026-10-31T12:00:00Z', 'limit' => 1000, 'time_bucket_width' => '1h']);
});

test('both commands group by API key and product, and name what a row has none of', function (string $by, string $dimension, string $label, string $none, string $value) {
    $none1 = analyticsUsageRow(input: 5, output: 1, requests: 1);
    $none1['group'][$dimension] = null;
    $free = analyticsCostRow(amount: '3.000000', requests: 1);
    $free['group'][$dimension] = null;
    $fake = Anthropic::fake([analyticsUsage([analyticsUsageRow(), $none1]), analyticsCost([analyticsCostRow(), $free])]);

    $this->artisan('anthropic:usage', ['--organization' => true, '--by' => $by])
        ->expectsTable([$label, 'Requests', 'Input', 'Output', 'Cache read', 'Cache write'], [
            [$value, '128', '1,284,500', '891,000', '3,200,000', '0'],
            [$none, '1', '5', '1', '3,200,000', '0'],
            ['Total', '129', '1,284,505', '891,001', '6,400,000', '0'],
        ])
        ->assertSuccessful();
    $this->artisan('anthropic:cost', ['--by' => $by])
        ->expectsTable([$label, 'Requests', 'Cost (USD)'], [
            [$value, '128', '412.80'],
            [$none, '1', '0.03'],
            ['Total', '129', '412.83'],
        ])
        ->assertSuccessful();

    $grouped = fn (string $method, array $parameters): bool => $parameters['group_by'] === [$dimension];
    $fake->assertSentOn('organization', AnalyticsUsage::class, $grouped);
    $fake->assertSentOn('organization', AnalyticsCost::class, $grouped);
})->with([
    'API key' => ['api_key', 'api_key_id', 'API key', 'no API key', 'apikey_01Rj2N8SVvo6BePZj99NhmiT'],
    'product' => ['product', 'product', 'Product', 'no product', 'chat'],
    'workspace' => ['workspace', 'workspace_id', 'Workspace', 'no workspace', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'],
]);

test('--organization given through Artisan::call() reads the API for any true value, never the ledger', function (mixed $value, bool $organization) {
    $fake = Anthropic::fake([analyticsUsage([analyticsUsageRow()])]);

    Artisan::call('anthropic:usage', ['--organization' => $value]);

    $organization
        ? $fake->assertSentOn('organization', AnalyticsUsage::class, 1)
        : $fake->assertNotSent(AnalyticsUsage::class);
})->with([
    'true' => [true, true],
    'text' => ['true', true],
    'a one' => ['1', true],
    'a number' => [1, true],
    'false' => [false, false],
    'a zero' => ['0', false],
]);

test('both commands say when there is nothing, and that the figures lag', function () {
    Anthropic::fake([analyticsUsage([]), analyticsCost([]), analyticsCost([analyticsCostRow()])]);

    $this->artisan('anthropic:usage', ['--organization' => true, '--days' => 1])
        ->expectsOutputToContain('No usage in the last 1 day. The figures usually lag the usage by about 4 hours')
        ->assertSuccessful();
    $this->artisan('anthropic:cost', ['--days' => 7])
        ->expectsOutputToContain('No cost in the last 7 days. The figures usually lag the usage by about 4 hours')
        ->assertSuccessful();
    $this->artisan('anthropic:cost')
        ->expectsOutputToContain('The figures usually lag the usage by about 4 hours')
        ->assertSuccessful();
});

test('anthropic:cost refuses what the API can\'t answer and a missing key, each in one line', function () {
    $this->artisan('anthropic:cost', ['--by' => 'feature'])->expectsOutputToContain('--by takes model, workspace, api_key, product or day')->assertFailed();
    $this->artisan('anthropic:cost', ['--days' => 32])->expectsOutputToContain('--days a whole number from 1 to 31')->assertFailed();

    config(['anthropic.admin_key' => null]);

    $this->artisan('anthropic:cost')->expectsOutputToContain('ANTHROPIC_ADMIN_KEY')->assertFailed();
});

test('an answer that isn\'t the API\'s ends both commands and a digest in one error, not PHP\'s own', function (string $body, string $message) {
    config(['anthropic.http.laravel_client' => true]);
    Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);

    $this->artisan('anthropic:usage', ['--organization' => true])->expectsOutputToContain($message)->assertFailed();
    $this->artisan('anthropic:cost')->expectsOutputToContain($message)->assertFailed();

    expect(fn () => UsageDigest::lastDays())->toThrow($message === 'Syntax error' ? UnserializableResponse::class : RuntimeException::class, $message);
})->with([
    // composed: a gateway's own answers, and a list that says there's more without a cursor
    'JSON of another shape' => ['{"status":"ok"}', "The answer isn't one of the Usage and Cost Analytics API's"],
    'a row of another shape' => ['{"data":[{"model":"claude-opus-5-5"}],"data_refreshed_at":null,"has_more":false,"next_page":null}', "The answer isn't one of the Usage and Cost Analytics API's"],
    'JSON that isn\'t an object' => ['"ok"', "The answer isn't one of the Usage and Cost Analytics API's"],
    'no JSON' => ['<html>', 'Syntax error'],
    'more rows and no cursor' => ['{"data":[],"data_refreshed_at":null,"has_more":true,"next_page":null}', 'gives no new cursor'],
]);

test('anthropic:usage --organization refuses what the API can\'t answer, and says why a call failed in one line', function () {
    $this->artisan('anthropic:usage', ['--organization' => true, '--by' => 'feature'])
        ->expectsOutputToContain('With --organization, --by takes model, workspace, api_key, product or day')
        ->assertFailed();

    $this->artisan('anthropic:usage', ['--organization' => true, '--days' => 40])
        ->expectsOutputToContain('--days a whole number from 1 to 31')
        ->assertFailed();

    config(['anthropic.admin_key' => null]);

    $this->artisan('anthropic:usage', ['--organization' => true])
        ->expectsOutputToContain('ANTHROPIC_ADMIN_KEY')
        ->assertFailed();

    // the network gone, or the API refusing: one error line, not a stack trace
    $offline = ConnectionException::fake();
    $refused = PermissionDeniedException::fake();
    Anthropic::fake([$offline, $refused]);

    $this->artisan('anthropic:usage', ['--organization' => true])
        ->expectsOutputToContain($offline->getMessage())
        ->assertFailed();

    $this->artisan('anthropic:cost')
        ->expectsOutputToContain($refused->getMessage())
        ->assertFailed();
});

test('the window is whole UTC hours whatever the app\'s timezone', function () {
    $timezone = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Kolkata']);
    date_default_timezone_set('Asia/Kolkata');

    try {
        $this->travelTo('2026-10-31 18:04:56');
        $fake = Anthropic::fake([analyticsUsage([analyticsUsageRow()])]);

        $this->artisan('anthropic:usage', ['--organization' => true, '--days' => 1])->assertSuccessful();
    } finally {
        date_default_timezone_set($timezone);
    }

    // 18:04 in Kolkata is 12:34 UTC
    $fake->assertSentOn('organization', AnalyticsUsage::class, fn (string $method, array $parameters): bool => $parameters['starting_at'] === '2026-10-30T12:00:00Z'
        && $parameters['ending_at'] === '2026-10-31T12:00:00Z');
});

test('anthropic:cost sums exact cents into dollars, rounded once, by workspace, the most first, with a total', function () {
    $fake = Anthropic::fake([analyticsCost([
        // 8.5 cents in two rows: summed as floats, this printed $0.08
        analyticsCostRow('claude-haiku-4-5', '1.250000', 7, 'wrkspc_staging'),
        analyticsCostRow(),
        analyticsCostRow('claude-haiku-4-5', '7.250000', 5, 'wrkspc_staging'),
        // amounts as the API might shorten them: no padding, no decimals
        analyticsCostRow('claude-haiku-4-5', '123456.5', 1, 'wrkspc_large'),
        analyticsCostRow('claude-haiku-4-5', '12', 1, 'wrkspc_small'),
        // two rows under half a cent each: each prints 0.00, together they're a cent
        analyticsCostRow('claude-haiku-4-5', '0.4', 1, 'wrkspc_tiny_a'),
        analyticsCostRow('claude-haiku-4-5', '0.4', 1, 'wrkspc_tiny_b'),
        // a correction, and one under half a cent
        analyticsCostRow('claude-haiku-4-5', '-250.500000', 0, 'wrkspc_credited'),
        analyticsCostRow('claude-haiku-4-5', '-0.4', 0, 'wrkspc_credited_less'),
    ])]);

    $this->artisan('anthropic:cost', ['--by' => 'workspace'])
        ->expectsTable(['Workspace', 'Requests', 'Cost (USD)'], [
            ['wrkspc_large', '1', '1,234.57'],
            ['wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', '128', '412.80'],
            ['wrkspc_small', '1', '0.12'],
            ['wrkspc_staging', '12', '0.09'],
            ['wrkspc_tiny_a', '1', '0.00'],
            ['wrkspc_tiny_b', '1', '0.00'],
            ['wrkspc_credited_less', '0', '0.00'],
            ['wrkspc_credited', '0', '-2.51'],
            ['Total', '144', '1,645.07'],
        ])
        ->assertSuccessful();

    $fake->assertSentOn('organization', AnalyticsCost::class, fn (string $method, array $parameters): bool => $parameters['group_by'] === ['workspace_id']
        && $parameters['starting_at'] === '2026-10-01T12:00:00Z');
});

test('the usage digest reads the last whole days by model and mails tokens and cost, or gives them as an array', function () {
    $fake = Anthropic::fake([
        analyticsUsage([analyticsUsageRow(), analyticsUsageRow('claude-haiku-4-5', 1000, 500, 3)]),
        analyticsCost([analyticsCostRow(), analyticsCostRow('claude-haiku-4-5', '1520.500000', 12)]),
    ]);
    Notification::fake();

    $digest = UsageDigest::lastDays(7);
    Notification::route('mail', 'ops@example.com')->notify($digest);

    Notification::assertSentOnDemand(UsageDigest::class, function (UsageDigest $notification, array $channels, AnonymousNotifiable $notifiable): bool {
        $mail = $notification->toMail($notifiable);
        $lines = $mail->introLines;

        return $channels === ['mail'] && $notifiable->routes === ['mail' => 'ops@example.com']
            && $mail->subject === 'Claude usage, 2026-10-23 to 2026-10-29'
            && $lines[0] === 'From 2026-10-23 to 2026-10-29 (UTC), the organization spent $428.01 on 131 requests.'
            && $lines[1] === 'claude-opus-5-5: 5,375,500 tokens, $412.80'
            && $lines[2] === 'claude-haiku-4-5: 3,201,500 tokens, $15.21'
            && str_starts_with($lines[3], 'These are whole UTC days that ended at least 24 hours ago');
    });

    // the same window for both, ending at the midnight at least 24 hours back (it's 12:34 on October 31)
    $window = fn (string $method, array $parameters): bool => $parameters === ['starting_at' => '2026-10-23T00:00:00Z', 'ending_at' => '2026-10-30T00:00:00Z', 'limit' => 1000, 'group_by' => ['model']];
    $fake->assertSentOn('organization', AnalyticsUsage::class, $window);
    $fake->assertSentOn('organization', AnalyticsCost::class, $window);

    expect($digest->toArray(new AnonymousNotifiable))->toBe([
        'days' => 7,
        'from' => '2026-10-23',
        'to' => '2026-10-29',
        'usage' => [
            'claude-opus-5-5' => ['requests' => 128, 'input' => 1284500, 'output' => 891000, 'cache_read' => 3200000, 'cache_write' => 0],
            'claude-haiku-4-5' => ['requests' => 3, 'input' => 1000, 'output' => 500, 'cache_read' => 3200000, 'cache_write' => 0],
        ],
        'cost' => [
            'claude-opus-5-5' => ['requests' => 128, 'micro_cents' => 41280000000],
            'claude-haiku-4-5' => ['requests' => 12, 'micro_cents' => 1520500000],
        ],
    ])->and(unserialize(serialize($digest)))->toEqual($digest);
});

test('a digest names a model that has only usage or only a cost, and counts its cache writes', function () {
    Anthropic::fake([
        analyticsUsage([analyticsUsageRow('claude-haiku-4-5', 1000, 500, 3, cacheWrite: 215300, cacheWrite1h: 200)]),
        analyticsCost([analyticsCostRow('no-model', '1251.000000', 2)]),
    ]);

    $lines = UsageDigest::lastDays(1)->toMail(new AnonymousNotifiable)->introLines;

    expect($lines[1])->toBe('no model: 0 tokens, $12.51')
        ->and($lines[2])->toBe('claude-haiku-4-5: 3,417,000 tokens, $0.00')
        ->and($lines[3])->toStartWith('This is a whole UTC day that ended at least 24 hours ago');
});

test('a digest\'s days are UTC ones that ended at least 24 hours ago, whatever the app\'s timezone, and the next digest starts where they end', function (string $now, int $days, string $start, string $end, string $dates) {
    $timezone = date_default_timezone_get();
    date_default_timezone_set('America/New_York');

    try {
        $this->travelTo($now);
        $fake = Anthropic::fake([analyticsUsage([]), analyticsCost([])]);
        $digest = UsageDigest::lastDays($days);
    } finally {
        date_default_timezone_set($timezone);
    }

    $window = fn (string $method, array $parameters): bool => [$parameters['starting_at'], $parameters['ending_at']] === [$start, $end];
    $fake->assertSentOn('organization', AnalyticsUsage::class, $window);
    $fake->assertSentOn('organization', AnalyticsCost::class, $window);

    $mail = $digest->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe("Claude usage, {$dates}")
        ->and($mail->introLines[0])->toBe(($days === 1 ? 'On' : 'From')." {$dates} (UTC), the organization spent $0.00 on 0 requests.");
})->with([
    // Mondays at 8:00 in New York: over the week its clocks go back, then on a worker running late
    'a week' => ['2026-10-26 08:00:01', 7, '2026-10-18T00:00:00Z', '2026-10-25T00:00:00Z', '2026-10-18 to 2026-10-24'],
    'the next week' => ['2026-11-02 08:00:01', 7, '2026-10-25T00:00:00Z', '2026-11-01T00:00:00Z', '2026-10-25 to 2026-10-31'],
    'the week after, late' => ['2026-11-09 08:41:10', 7, '2026-11-01T00:00:00Z', '2026-11-08T00:00:00Z', '2026-11-01 to 2026-11-07'],
    // 19:00 in New York is midnight UTC
    'a day, the minute before midnight UTC' => ['2026-12-10 18:59:59', 1, '2026-12-08T00:00:00Z', '2026-12-09T00:00:00Z', '2026-12-08'],
    'a day, at midnight UTC' => ['2026-12-10 19:00:00', 1, '2026-12-09T00:00:00Z', '2026-12-10T00:00:00Z', '2026-12-09'],
    'the longest' => ['2026-12-10 19:00:00', 31, '2026-11-09T00:00:00Z', '2026-12-10T00:00:00Z', '2026-11-09 to 2026-12-09'],
]);

test('lastDays() builds the subclass it\'s called on, for 1 to 31 days', function () {
    Anthropic::fake([analyticsUsage([analyticsUsageRow()]), analyticsCost([analyticsCostRow()])]);

    $queued = new class(0, '', '', [], []) extends UsageDigest implements ShouldQueue {};

    expect($queued::lastDays(3))->toBeInstanceOf($queued::class)
        ->and(fn () => UsageDigest::lastDays(60))->toThrow(InvalidArgumentException::class, 'A usage digest covers 1 to 31 days, not 60.')
        ->and(fn () => UsageDigest::lastDays(0))->toThrow(InvalidArgumentException::class, 'A usage digest covers 1 to 31 days, not 0.');
});
