<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Notifications;

use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Support\OrganizationUsage;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The organization's tokens and cost by model over the last days, from the Admin API's Usage and Cost Analytics API,
 * read when it's built: `UsageDigest::lastDays(7)` in a scheduled task, sent by mail. Its figures are plain arrays, so
 * a subclass can implement `ShouldQueue`, or add the database channel in `via()`, which stores `toArray()`;
 * `lastDays()` builds the subclass it's called on.
 *
 * @phpstan-consistent-constructor
 */
class UsageDigest extends Notification
{
    use Queueable;

    /**
     * @param  array<string, array{requests: int, input: int, output: int, cache_read: int, cache_write: int}>  $usage
     * @param  array<string, array{requests: int, micro_cents: int}>  $cost  in millionths of a cent
     */
    public function __construct(
        public readonly int $days,
        public readonly array $usage,
        public readonly array $cost,
    ) {}

    /**
     * The digest of the last days (1 to 31, the API's span), read now with the `admin_key`.
     */
    public static function lastDays(int $days = 7): static
    {
        if ($days < 1 || $days > OrganizationUsage::MAX_DAYS) {
            throw new InvalidArgumentException("A usage digest covers 1 to 31 days, not {$days}.");
        }

        $organization = app(AnthropicManager::class)->organization();
        // one window for both, should an hour turn between the two requests
        $now = Date::now();

        return new static($days, OrganizationUsage::usage($organization, $days, 'model', $now), OrganizationUsage::cost($organization, $days, 'model', $now));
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
        $lastDays = "the last {$this->days} ".Str::plural('day', $this->days);

        $mail = (new MailMessage)
            ->subject("Claude usage over {$lastDays}")
            ->line("Over {$lastDays}, the organization spent \$".OrganizationUsage::dollars(array_sum(array_column($this->cost, 'micro_cents'))).' on '.number_format(array_sum(array_column($this->usage, 'requests'))).' requests.');

        foreach (array_unique([...array_keys($this->cost), ...array_keys($this->usage)]) as $model) {
            $usage = $this->usage[$model] ?? null;
            $tokens = $usage === null ? 0 : $usage['input'] + $usage['output'] + $usage['cache_read'] + $usage['cache_write'];

            $mail->line("{$model}: ".number_format($tokens).' tokens, $'.OrganizationUsage::dollars($this->cost[$model]['micro_cents'] ?? 0));
        }

        return $mail->line(OrganizationUsage::FRESHNESS);
    }

    /**
     * @return array{days: int, usage: array<string, array{requests: int, input: int, output: int, cache_read: int, cache_write: int}>, cost: array<string, array{requests: int, micro_cents: int}>}
     */
    public function toArray(object $notifiable): array
    {
        return ['days' => $this->days, 'usage' => $this->usage, 'cost' => $this->cost];
    }
}
