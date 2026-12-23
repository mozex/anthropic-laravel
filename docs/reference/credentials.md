---
title: Credentials
weight: 8
---

Without `ANTHROPIC_API_KEY` or `ANTHROPIC_AUTH_TOKEN`, the package authenticates with short-lived OAuth tokens: workload identity federation, or a profile the `ant` CLI and the official SDKs share. A key or a token always wins.

## Workload identity federation

Set your federation rule, your organization and the identity token, and the workspace when the rule covers more than one:

```dotenv
ANTHROPIC_FEDERATION_RULE_ID=fdrl_...
ANTHROPIC_ORGANIZATION_ID=00000000-0000-0000-0000-000000000000
ANTHROPIC_IDENTITY_TOKEN_FILE=/var/run/secrets/anthropic.com/token
ANTHROPIC_WORKSPACE_ID=wrkspc_...
```

They fill the `federation` block in `config/anthropic.php`. Your identity provider's token is exchanged for an Anthropic token on the first request, and kept in the app's cache, encrypted, so every request, job and worker sharing the cache store uses it (an app without `APP_KEY` keeps it in the process only). Two minutes before it expires, one worker exchanges again while the others go on with the cached token; if that exchange fails, the cached token keeps working until its last 30 seconds, and the next try comes 10 seconds later. With a store that can lock (Redis, Memcached, the database, DynamoDB, file or array), only one worker exchanges at a time, which matters because an identity token with a `jti` claim is good for one exchange. A worker that has no token yet waits for the one exchanging, up to 25 seconds, and gets its failure if it fails, rather than asking again after it. After a 401 it's exchanged again, and the request sent once more; if that exchange is refused, the cached token stays, you get the API's own error, and no worker tries that again for 10 seconds. Give the file as an absolute path: it's read on every exchange, so a projected token that rotates on disk is always current. With one of the three missing, the package says which. `ANTHROPIC_SERVICE_ACCOUNT_ID` is optional, since the rule names the account.

The token goes to your default cache store. With Laravel's `database` driver, a first exchange inside a transaction that rolls back loses the token, and its identity token is spent by then. Name a store outside your transactions, such as Redis, a file store, or a database store with a connection of its own:

```dotenv
ANTHROPIC_TOKEN_STORE=redis
```

`ANTHROPIC_IDENTITY_TOKEN` takes the token itself, for a platform that injects it as a variable. Its value is fixed when the config is cached or a worker boots, though, so once that token expires every exchange fails until you cache the config again or restart. For anything long-running, use the file.

The minted token is scoped to `workspace_id`, so it isn't sent as a header, and `withOptions(['workspace_id' => ...])` can't switch it. Connections with the same settings share one token through the cache. A connection for another workspace has a token of its own, so it exchanges on its own too: give it an identity token of its own, since one with a `jti` claim is refused the second time (or turn off `check_jti` on the issuer):

```php
'connections' => [
    'staging' => [
        'workspace_id' => env('ANTHROPIC_STAGING_WORKSPACE_ID'),
        'federation' => [
            'rule_id' => env('ANTHROPIC_FEDERATION_RULE_ID'),
            'organization_id' => env('ANTHROPIC_ORGANIZATION_ID'),
            'identity_token_file' => env('ANTHROPIC_STAGING_IDENTITY_TOKEN_FILE'),
        ],
    ],
],
```

The exchange goes through an HTTP client of its own, never Laravel's (with `http.laravel_client` on), so Telescope, Nightwatch and the HTTP client's events never record the identity token or the minted one. `Http::fake()` doesn't stop it either: in your tests, bind a PSR-18 client of your own under `'anthropic.credentials.http_client'`, which the exchanges then go through.

A refused exchange throws `Anthropic\Exceptions\OAuthException`. Every rule mismatch answers the same 401 (`Authentication failed`), so the reason is in the authentication history on the Workload identity page of the Claude Console. An exchange that got no answer throws one with status 0, and isn't retried (it may have spent the identity token); a batch's poll job and `ThrottlesAnthropic` release the job to try later, as they do on a 429 or 5xx from the token endpoint.

## Profiles

```dotenv
ANTHROPIC_PROFILE=production
```

`profile` loads `configs/production.json` from `profile_directory` (`ANTHROPIC_CONFIG_DIR`), else `%APPDATA%\Anthropic` on Windows, else `~/.config/anthropic` of the user PHP runs as. Set `profile_directory` on a server: PHP-FPM often runs without `HOME`. A federation profile runs the exchange above; a login profile uses the token `ant` keeps in `credentials/production.json` and refreshes it when the profile has a `client_id`. A named profile that's missing throws. So does one whose files others on the server could change or read, on Linux and macOS: keep `configs/*.json` closed to writes from others (`chmod go-w`) and `credentials/*.json` at `chmod 600`, both owned by the user PHP runs as, or by root. A login also needs `credentials/` writable, or its token can't be refreshed. On Windows, `ant` runs inside WSL and keeps its login there, so an app served from Windows itself doesn't find it. A login profile's token isn't put in the app's cache, since `ant`'s credentials file is already shared by every process. Unlike the official SDKs, the package never falls back to the active profile on its own: set `profile` to use one.

What a federation profile leaves out (its organization, workspace or identity token) comes from the process environment, as in the SDKs, never from your config, and a cached config doesn't load `.env` into the process. Put those in the profile file. A login profile without a workspace of its own takes `ANTHROPIC_WORKSPACE_ID` from the process environment the same way, else the connection's `workspace_id`.

```php
// a connection of its own
'connections' => [
    'ci' => ['profile' => 'ci'],
],
```

---

For the token exchange, the profile files and the federation rules, see the [Credentials page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/reference/credentials) or Anthropic's [workload identity federation guide](https://platform.claude.com/docs/en/manage-claude/workload-identity-federation).
