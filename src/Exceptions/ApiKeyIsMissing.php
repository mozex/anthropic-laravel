<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Exceptions;

use InvalidArgumentException;

/**
 * @internal
 */
class ApiKeyIsMissing extends InvalidArgumentException
{
    /**
     * Create a new exception instance.
     */
    public static function create(): self
    {
        return new self(
            'The Anthropic API Key is missing. Please publish the [anthropic.php] configuration file and set the [api_key], or the [profile] or [federation] block for OAuth credentials.'
        );
    }

    /**
     * Create the exception for a named connection without a credential.
     */
    public static function forConnection(string $name): self
    {
        return new self("The Anthropic [{$name}] connection has no [api_key], [auth_token], [profile] or [federation]. Set one under [connections.{$name}] in config/anthropic.php.");
    }

    /**
     * Create the exception for a `federation` block that's partly filled.
     *
     * @param  list<string>  $missing
     */
    public static function forFederation(string $name, array $missing): self
    {
        return new self("The Anthropic [{$name}] connection's [federation] block lacks ".implode(', ', $missing).': workload identity federation needs the rule, the organization, the service account and an identity token.');
    }

    /**
     * Create the exception for a blank key handed to `withApiKey()`.
     */
    public static function forTenant(): self
    {
        return new self('The API key passed to Anthropic::withApiKey() is blank.');
    }

    /**
     * Create the exception for a key one of the manager's own clients needs.
     */
    public static function forKey(string $key, string $env): self
    {
        return new self("The Anthropic [{$key}] is missing. Set {$env} in your .env file, and add '{$key}' => env('{$env}') to config/anthropic.php if it lacks the line.");
    }
}
