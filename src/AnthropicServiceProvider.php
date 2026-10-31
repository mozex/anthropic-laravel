<?php

declare(strict_types=1);

namespace Anthropic\Laravel;

use Anthropic\Laravel\Events\UsageRecorded;
use Anthropic\Laravel\Http\TokenBudget;
use Anthropic\Laravel\Http\VerifyWebhookSignature;
use Anthropic\Laravel\Http\WebhookController;
use Anthropic\Laravel\Ledger\RecordUsage;
use Anthropic\Laravel\Queue\ThrottleScope;
use Anthropic\Laravel\Support\About;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

/**
 * The eager provider: what must exist before the client is ever resolved, the listeners that forget the manager's
 * connections, the ledger's listener (with `anthropic.ledger.enabled`), the `about` section, `ThrottlesAnthropic`'s
 * scope, the `anthropic.budget` and `anthropic.webhook` route middleware's aliases and the `anthropicWebhooks` route
 * macro. The client, the manager, the config and the commands stay in the deferred `ServiceProvider`.
 *
 * @internal
 */
class AnthropicServiceProvider extends BaseServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ThrottleScope::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $events = $this->app->make(Dispatcher::class);

        // A worker or Octane keeps the manager between jobs and requests: its named connections and its own clients
        // are built again from the config of the next one (the default connection is the container's binding, kept).
        // Only a manager something already resolved, so a loop that never uses the client never builds it.
        $forget = function (): void {
            if ($this->app->resolved(AnthropicManager::class)) {
                $this->app->make(AnthropicManager::class)->forgetConnection();
            }
        };

        $events->listen(Looping::class, $forget);
        $events->listen('Laravel\Octane\Contracts\OperationTerminated', $forget);

        $this->callAfterResolving('router', function (Router $router): void {
            $router->aliasMiddleware('anthropic.budget', TokenBudget::class);
            $router->aliasMiddleware('anthropic.webhook', VerifyWebhookSignature::class);
        });

        // Route::anthropicWebhooks(): a POST route that verifies each delivery and dispatches WebhookReceived. Anthropic
        // sends no CSRF token, so the route goes without the check, under every class a Laravel version gives it (the
        // router leaves out a subclass of an excluded one too, and an app upgraded from Laravel 10 extends
        // VerifyCsrfToken, which is ValidateCsrfToken's parent in 12). The action is an array, so a route group's
        // `namespace` can't be prepended to it.
        Router::macro('anthropicWebhooks', function (string $uri = 'anthropic/webhooks', string $name = 'anthropic.webhooks'): Route {
            /** @var Router $this */
            return $this->post($uri, [WebhookController::class, '__invoke'])
                ->middleware(VerifyWebhookSignature::class)
                ->withoutMiddleware([
                    'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
                    'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
                    'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
                ])
                ->name($name);
        });

        // Only with the ledger on, so an app without it never reaches for the table.
        if (config('anthropic.ledger.enabled') === true) {
            $events->listen(UsageRecorded::class, RecordUsage::class);
        }

        // Read only when `php artisan about` runs.
        if ($this->app->runningInConsole()) {
            AboutCommand::add('Anthropic', fn (): array => About::data($this->app));
        }
    }
}
