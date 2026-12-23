<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Middleware\Concerns;

use Anthropic\Exceptions\ErrorException;
use Http\Discovery\Psr17Factory;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * What the middleware that record a request share, so no credential leaves them: not in a header, the URL or the body.
 *
 * @internal
 */
trait ReadsMessages
{
    /**
     * The request headers never recorded: the credentials, and any header whose name says it holds one, such as a
     * gateway's `X-Gateway-Key`.
     */
    private const SECRET_HEADER = '/(key|token|secret|auth|cookie|password)/i';

    /**
     * The body fields that hold a credential, wherever they sit: the MCP connector's `mcp_servers[].authorization_token`,
     * a batch's requests included, the `signing_secret` a webhook endpoint is created with, and what a vault keeps.
     */
    private const SECRET_FIELDS = ['authorization_token', 'signing_secret', 'access_token', 'refresh_token', 'client_secret', 'secret_value'];

    /**
     * The field that holds a credential in objects of one `type` only: a user profile's link (anyone holding it can act
     * for the profile), a vault's bearer token, a self-hosted environment's work item.
     */
    private const SECRETS_BY_TYPE = ['user_profile_action_url' => 'url', 'enrollment_url' => 'url', 'static_bearer' => 'token', 'work' => 'secret'];

    /**
     * The request without its credential headers, its URL without user info or a query string, where a gateway key may
     * ride, and a JSON body without its credentials.
     */
    private static function withoutSecrets(RequestInterface $request): RequestInterface
    {
        $request = $request->withUri($request->getUri()->withUserInfo('')->withQuery(''), true);

        foreach (array_keys($request->getHeaders()) as $name) {
            if (preg_match(self::SECRET_HEADER, (string) $name) === 1) {
                $request = $request->withoutHeader((string) $name);
            }
        }

        return self::withoutBodySecrets($request);
    }

    /**
     * The request or the answer with the credentials in its JSON body masked, as a copy when it had one; the message
     * itself otherwise.
     *
     * @template TMessage of MessageInterface
     *
     * @param  TMessage  $message
     * @return TMessage
     */
    private static function withoutBodySecrets(MessageInterface $message): MessageInterface
    {
        $stream = $message->getBody();

        // Only a JSON body is read, so an upload or a stream never is.
        if (! self::isJson($message) || ! $stream->isSeekable()) {
            return $message;
        }

        $raw = (string) $stream;
        $stream->rewind();

        // Decoded only when a credential's mark is there, so a large body isn't decoded twice on every attempt.
        foreach ([...self::SECRET_FIELDS, ...array_keys(self::SECRETS_BY_TYPE)] as $mark) {
            if (! str_contains($raw, '"'.$mark.'"')) {
                continue;
            }

            $body = self::json($message);

            if ($body === null || ($redacted = self::redacted($body)) === $body) {
                return $message;
            }

            $json = (string) json_encode($redacted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            return $message->withBody((new Psr17Factory)->createStream($json));
        }

        return $message;
    }

    /**
     * The body with every credential masked, at any depth. Only text and numbers are: a tool's schema may name a
     * property as one of the fields, and an answer says with a boolean whether a refresh token is there.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<array-key, mixed>
     */
    private static function redacted(array $body): array
    {
        $type = $body['type'] ?? null;
        $typed = is_string($type) ? (self::SECRETS_BY_TYPE[$type] ?? null) : null;

        foreach ($body as $key => $value) {
            if ((is_string($value) || is_int($value) || is_float($value)) && ($key === $typed || in_array($key, self::SECRET_FIELDS, true))) {
                $body[$key] = '********';
            } elseif (is_array($value)) {
                $body[$key] = self::redacted($value);
            }
        }

        return $body;
    }

    /**
     * The message's headers, one line each.
     *
     * @return array<string, string>
     */
    private static function headers(MessageInterface $message): array
    {
        $headers = [];

        foreach ($message->getHeaders() as $name => $values) {
            $headers[(string) $name] = implode(', ', $values);
        }

        return $headers;
    }

    /**
     * The message's body as an array when it's JSON by its media type, its stream rewound for whoever reads it next;
     * null otherwise, so an upload or a download is never read into memory.
     *
     * @return array<array-key, mixed>|null
     */
    private static function json(MessageInterface $message): ?array
    {
        $stream = $message->getBody();

        if (! self::isJson($message) || ! $stream->isSeekable()) {
            return null;
        }

        $stream->rewind();
        $decoded = json_decode($stream->getContents(), true);
        $stream->rewind();

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * What arrived of a body, to its end or to where it was cut off or went silent: Guzzle 8 throws there, and Guzzle 7
     * ends the body.
     */
    private static function received(StreamInterface $body): string
    {
        $received = '';

        try {
            while (! $body->eof() && ($bytes = $body->read(8192)) !== '') {
                $received .= $bytes;
            }
        } catch (RuntimeException) {
        }

        return $received;
    }

    /**
     * The answer's request ID, as the client's exception gives it: the `request_id` an error body carries, else the
     * header's, a cloud platform's own included.
     *
     * @param  array<array-key, mixed>|null  $body
     */
    private static function requestId(ResponseInterface $response, ?array $body): ?string
    {
        $requestId = $body['request_id'] ?? null;

        return is_string($requestId) && $requestId !== '' ? $requestId : ErrorException::requestIdOf($response);
    }

    /**
     * A message without the user info and the query of the URLs in it, where a gateway key may ride: an HTTP client ends
     * its own with the request's.
     */
    private static function withoutUrlSecrets(string $message): string
    {
        // up to what a URL has to encode, so the quote or the bracket around it stays, but for a list's `key[]`
        return (string) preg_replace('~(https?://)(?:[^\s/?#@]*@)?([^\s?#]*)(?:[?#](?:[^\s\[\]`"<>]++|\[[^\s\[\]]*+\]|\[)*+)?~i', '$1$2', $message);
    }

    /**
     * Whether the message is JSON by its media type.
     */
    private static function isJson(MessageInterface $message): bool
    {
        $mediaType = strtolower(trim(explode(';', $message->getHeaderLine('Content-Type'))[0]));

        return $mediaType === 'application/json' || str_ends_with($mediaType, '+json');
    }

    /**
     * Whether the answer is a stream, or any body that can't be read twice, which is left for the caller.
     */
    private static function isStreamed(MessageInterface $message): bool
    {
        return ! $message->getBody()->isSeekable() || str_contains(strtolower($message->getHeaderLine('Content-Type')), 'event-stream');
    }

    private static function since(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
