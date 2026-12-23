<?php

declare(strict_types=1);

namespace Anthropic\Laravel;

use Anthropic\Client;
use Anthropic\Contracts\ClientContract;
use Anthropic\Laravel\Commands\BatchesCommand;
use Anthropic\Laravel\Commands\ChatCommand;
use Anthropic\Laravel\Commands\CostCommand;
use Anthropic\Laravel\Commands\CountTokensCommand;
use Anthropic\Laravel\Commands\DoctorCommand;
use Anthropic\Laravel\Commands\FilesPruneCommand;
use Anthropic\Laravel\Commands\InstallCommand;
use Anthropic\Laravel\Commands\MakeToolCommand;
use Anthropic\Laravel\Commands\ModelsCommand;
use Anthropic\Laravel\Commands\PingCommand;
use Anthropic\Laravel\Commands\SkillsPushCommand;
use Anthropic\Laravel\Commands\UsageCommand;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

/**
 * @internal
 */
class ServiceProvider extends BaseServiceProvider implements DeferrableProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ClientContract::class, static function (Container $app): Client {
            $config = config('anthropic', []);
            $config = is_array($config) ? $config : [];
            unset($config['connections']);

            return ClientBuilder::make($app, ClientBuilder::withLaravelAi($config), AnthropicManager::DEFAULT);
        });

        $this->app->singleton(AnthropicManager::class, static function (Container $app): AnthropicManager {
            /** @var Application $app */
            return new AnthropicManager($app);
        });

        $this->app->alias(ClientContract::class, 'anthropic');
        $this->app->alias(ClientContract::class, Client::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/anthropic.php' => config_path('anthropic.php'),
            ], 'anthropic-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'anthropic-migrations');

            $this->publishesMigrations([
                __DIR__.'/../database/conversations' => database_path('migrations'),
            ], 'anthropic-conversation-migrations');

            // its own tag too, for an app that has the conversations' tables: publishing those again would copy them under a new date
            $this->publishesMigrations([
                __DIR__.'/../database/conversation-results' => database_path('migrations'),
            ], ['anthropic-conversation-migrations', 'anthropic-conversation-results-migration']);

            $this->commands([
                InstallCommand::class,
                DoctorCommand::class,
                BatchesCommand::class,
                PingCommand::class,
                CountTokensCommand::class,
                ChatCommand::class,
                ModelsCommand::class,
                UsageCommand::class,
                CostCommand::class,
                MakeToolCommand::class,
                FilesPruneCommand::class,
                SkillsPushCommand::class,
            ]);
        }
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [
            Client::class,
            ClientContract::class,
            'anthropic',
            AnthropicManager::class,
        ];
    }
}
