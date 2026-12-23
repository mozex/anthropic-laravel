<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Ledger;

use Illuminate\Log\Context\Repository;

/**
 * What a call's usage bills. With `iterations` (compaction, the advisor, a server-side fallback, a fallback spliced into
 * a stream), the counts are summed across them, which the top-level counts leave out.
 *
 * @internal
 */
class Tokens
{
    /**
     * @param  array<array-key, mixed>  $usage
     */
    public static function of(array $usage, string $key): int
    {
        $iterations = array_filter(is_array($usage['iterations'] ?? null) ? $usage['iterations'] : [], is_array(...));

        return array_sum(array_filter(array_column($iterations === [] ? [$usage] : $iterations, $key), is_int(...)));
    }

    /**
     * Adds a call's tokens to Context's counters, for `anthropic.context`.
     *
     * @param  array<array-key, mixed>  $usage
     */
    public static function addTo(Repository $context, array $usage): void
    {
        foreach (['input_tokens' => 'anthropic_input_tokens', 'output_tokens' => 'anthropic_output_tokens'] as $field => $key) {
            $tokens = self::of($usage, $field);

            // a count of 0 is one too, so the key is there after every call
            if ($tokens > 0 || is_int($usage[$field] ?? null)) {
                $context->increment($key, $tokens);
            }
        }
    }
}
