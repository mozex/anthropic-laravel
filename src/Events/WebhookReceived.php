<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Events;

use Anthropic\Webhooks\WebhookEvent;

/**
 * A verified webhook delivery: `$event->data->type` what happened (`session.status_idled`,
 * `user_profile.enforcement_action_opened`, ...) and `$event->data->id` to what, by ID only, so a listener fetches the
 * resource for its state. A retry sends the same `$event->id`, so a listener that mustn't run twice deduplicates on it.
 */
class WebhookReceived
{
    public function __construct(public readonly WebhookEvent $event) {}
}
