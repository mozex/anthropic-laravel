<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Notifications;

use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Support\OrganizationUsage;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * The organization's tokens and cost by model over whole UTC days, from the Admin API's Usage and Cost Analytics API,
 * read when it's built: `UsageDigest::lastDays(7)` in a scheduled task, sent by mail. The days end at least 24 hours
 * back, as late as the data can be, so digests of 7 days sent each week cover every day once. The figures are plain
 * arrays, so a subclass can implement `ShouldQueue`, or add the database channel in `via()`, which stores `toArray()`;
 * `lastDays()` builds the subclass it's called on.
 *
 * @phpstan-consistent-constructor
 */
class UsageDigest extends Notification
{
    use Queueable;

    /**
     * @param  string  $from  the first day, as `2026-09-01`
     * @param  string  $to  the last day, included
     * @param  array<string, array{requests: int, input: int, output: int, cache_read: int, cache_write: int}>  $usage
     * @param  array<string, array{requests: int, micro_cents: int}>  $cost  in millionths of a cent
     */
    public function __construct(
        public readonly int $days,
        public readonly string $from,
        public readonly string $to,
        public readonly array $usage,
        public readonly array $cost,
    ) {}

    /**
     * The digest of the last whole UTC days (1 to 31, the API's span) that ended at least 24 hours ago, read now with
     * the `admin_key`.
     */
    public static function lastDays(int $days = 7): static
    {
        if ($days < 1 || $days > OrganizationUsage::MAX_DAYS) {
            throw new InvalidArgumentException("A usage digest covers 1 to 31 days, not {$days}.");
        }

        $organization = app(AnthropicManager::class)->organization();
        // up to now, the hours whose data is still on its way would be in no digest: the next one starts where this ends
        $end = Date::now()->toImmutable()->utc()->subDay()->startOfDay();

        return new static(
            $days,
            $end->subDays($days)->toDateString(),
            $end->subDay()->toDateString(),
            OrganizationUsage::usage($organization, $days, 'model', $end),
            OrganizationUsage::cost($organization, $days, 'model', $end),
        );
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $line] = $this->from === $this->to
            ? [$this->from, "On {$this->from}"]
            : ["{$this->from} to {$this->to}", "From {$this->from} to {$this->to}"];

        $mail = (new MailMessage)
            ->subject("Claude usage, {$subject}")
            ->line("{$line} (UTC), the organization spent \$".OrganizationUsage::dollars(array_sum(array_column($this->cost, 'micro_cents'))).' on '.number_format(array_sum(array_column($this->usage, 'requests'))).' requests.');

        foreach (array_unique([...array_keys($this->cost), ...array_keys($this->usage)]) as $model) {
            $usage = $this->usage[$model] ?? null;
            $tokens = $usage === null ? 0 : $usage['input'] + $usage['output'] + $usage['cache_read'] + $usage['cache_write'];

            $mail->line("{$model}: ".number_format($tokens).' tokens, $'.OrganizationUsage::dollars($this->cost[$model]['micro_cents'] ?? 0));
        }

        $window = $this->from === $this->to ? 'This is a whole UTC day' : 'These are whole UTC days';

        return $mail->line("{$window} that ended at least 24 hours ago, since the data can be a day late. The figures can still change later.");
    }

    /**
     * @return array{days: int, from: string, to: string, usage: array<string, array{requests: int, input: int, output: int, cache_read: int, cache_write: int}>, cost: array<string, array{requests: int, micro_cents: int}>}
     */
    public function toArray(object $notifiable): array
    {
        return ['days' => $this->days, 'from' => $this->from, 'to' => $this->to, 'usage' => $this->usage, 'cost' => $this->cost];
    }
}
