<?php

declare(strict_types=1);

namespace Tests;

use Anthropic\Laravel\AnthropicServiceProvider;
use Anthropic\Laravel\ServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class, AnthropicServiceProvider::class];
    }

    /**
     * No profile or federation variable of the machine running the tests reaches a client: a test that needs OAuth
     * credentials sets them itself.
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('anthropic.profile', null);
        $app['config']->set('anthropic.federation', []);
    }
}
