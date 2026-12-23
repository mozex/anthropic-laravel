<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Livewire;

use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Throwable;

/**
 * For a Livewire component: `$this->streamClaude($stream, to: 'answer')` streams the text into the element with
 * `wire:stream="answer"` as it arrives, and returns the final text to save. It calls Livewire's `stream()` with named
 * arguments only, the one form Livewire 3 and 4 share. Livewire's streaming doesn't run under Octane, and it holds a
 * PHP-FPM worker for the whole stream.
 */
trait InteractsWithClaudeStreams
{
    /**
     * The first update replaces what the element showed, so a second answer doesn't land on the first. With `$replace`,
     * every update replaces it with the text so far, rather than adding the delta.
     *
     * @param  StreamResponse<CreateStreamedResponse>  $stream
     */
    protected function streamClaude(StreamResponse $stream, string $to, bool $replace = false): string
    {
        $text = '';

        try {
            foreach ($stream->text() as $delta) {
                $first = $text === '';
                $text .= $delta;

                $this->stream(to: $to, content: $replace ? $text : $delta, replace: $replace || $first);
            }

            $message = $stream->finalMessage();
            $cut = $message->incomplete_content[0] ?? null;

            // with Resumable Messages, a text the reply stopped inside is apart from its content; it was shown, so it's kept
            return $stream->finalText().($cut?->type === 'incomplete_text' ? (string) $cut->text : '');
        } catch (Throwable $e) {
            // a stream that failed ends here, and frees the thread or conversation it's a turn of, which the exception's
            // trace can keep it from
            rescue(fn () => $stream->close());

            throw $e;
        }
    }
}
