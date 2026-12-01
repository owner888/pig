<?php

declare(strict_types=1);

namespace Pig\Ai\Http;

use Pig\Ai\Utils\JsJson;

/**
 * Incremental `text/event-stream` parser, following the WHATWG event stream rules.
 *
 * Fed arbitrary slices of the body and returns the events they completed. Boundaries
 * fall wherever the network put them, so a field name, a value, or the blank line that
 * dispatches an event can all arrive split in half.
 *
 * Every provider's streaming API is this format, so a bug here shows up as tokens
 * going missing rather than as an error.
 *
 * The bytes are read as upstream's readers decode them (`TextDecoder`, which is also the event
 * stream spec's "UTF-8 decode"): one byte-order mark at the very start of the stream is dropped,
 * and malformed UTF-8 in a line becomes U+FFFD. A line ending is ASCII, so a whole line is always
 * whole characters.
 */
final class SseParser
{
    /** Received bytes not yet consumed start at `$offset`; earlier ones are dropped once per feed. */
    private string $buffer = '';

    private int $offset = 0;

    /** Where the search for the next line ending resumes, so no byte is scanned twice. */
    private int $scan = 0;

    /** The last line ended with a CR at the end of the buffer, so a leading LF completes that CRLF. */
    private bool $skipLeadingLf = false;

    /** Whether the stream's first bytes have been looked at for a byte-order mark. */
    private bool $started = false;

    private string $type = '';

    private string $data = '';

    private ?string $id = null;

    private ?int $retry = null;

    /** @var list<string> the lines of the event being built — see `SseEvent::$raw` */
    private array $raw = [];

    /** @return list<SseEvent> */
    public function feed(string $bytes): array
    {
        $this->buffer .= $bytes;

        if (!$this->started) {
            // Too few bytes yet to tell a mark from text.
            if (strlen($this->buffer) < 3 && str_starts_with("\u{FEFF}", $this->buffer)) {
                return [];
            }

            $this->started = true;

            if (str_starts_with($this->buffer, "\u{FEFF}")) {
                $this->buffer = substr($this->buffer, 3);
            }
        }

        $events = [];

        while (($line = $this->takeLine()) !== null) {
            $event = $this->processLine($line);

            if ($event !== null) {
                $events[] = $event;
            }
        }

        // Drop the consumed lines in one copy, keeping only the incomplete last line.
        if ($this->offset > 0) {
            $this->buffer = substr($this->buffer, $this->offset);
            $this->scan -= $this->offset;
            $this->offset = 0;
        }

        return $events;
    }

    /**
     * End the stream: the incomplete last line counts as a line, and an event the stream ended
     * without a blank line is dispatched, as upstream's `SseDecoder.end()` does.
     *
     * @return list<SseEvent>
     */
    public function end(): array
    {
        // A lone partial byte-order mark is malformed text, decoded as such below.
        $this->started = true;
        $rest = substr($this->buffer, $this->offset);
        $this->buffer = '';
        $this->offset = $this->scan = 0;
        $this->skipLeadingLf = false;

        $events = [];

        if ($rest !== '') {
            $event = $this->processLine(JsJson::decodeUtf8($rest));

            if ($event !== null) {
                $events[] = $event;
            }
        }

        $event = $this->dispatch();

        if ($event !== null) {
            $events[] = $event;
        }

        return $events;
    }

    /**
     * Bytes held for the event not yet dispatched: its data so far and the incomplete line. A
     * reader that caps an event's size checks this after each feed.
     */
    public function pendingBytes(): int
    {
        return strlen($this->data) + strlen($this->buffer) - $this->offset;
    }

    private function processLine(string $line): ?SseEvent
    {
        if ($line === '') {
            return $this->dispatch();
        }

        $this->raw[] = $line;

        // A line starting with ':' is a comment. Providers send them as keep-alives.
        if (str_starts_with($line, ':')) {
            return null;
        }

        [$field, $value] = $this->splitField($line);

        match ($field) {
            'event' => $this->type = $value,
            // Each data line contributes value + LF; dispatch drops the last LF.
            'data' => $this->data .= $value . "\n",
            'id' => $this->id = str_contains($value, "\0") ? $this->id : $value,
            'retry' => $this->retry = ctype_digit($value) ? (int) $value : $this->retry,
            default => null,
        };

        return null;
    }

    /** @return array{0: string, 1: string} */
    private function splitField(string $line): array
    {
        $colon = strpos($line, ':');

        if ($colon === false) {
            return [$line, ''];
        }

        $value = substr($line, $colon + 1);

        return [substr($line, 0, $colon), str_starts_with($value, ' ') ? substr($value, 1) : $value];
    }

    private function dispatch(): ?SseEvent
    {
        // An empty data buffer dispatches nothing — it only resets the event type. Its raw lines go
        // with it, as upstream's `SseDecoder` drops them (#12224), so a keep-alive comment is not
        // quoted with the next event.
        if ($this->data === '') {
            $this->type = '';
            $this->raw = [];

            return null;
        }

        $event = new SseEvent(
            $this->type === '' ? 'message' : $this->type,
            substr($this->data, 0, -1),
            $this->id,
            $this->retry,
            $this->raw,
        );

        $this->type = '';
        $this->data = '';
        $this->raw = [];

        return $event;
    }

    /**
     * Take one line, ended by LF, CRLF or a bare CR.
     *
     * Only bytes not searched before are searched, and a line is copied out once, when it ends, so
     * a large line arriving in many chunks costs time linear in its size (upstream #12224). A CR at
     * the very end of the buffer ends its line at once; the LF that may pair with it is dropped
     * when it arrives, so a CRLF split across chunks is still one line ending.
     *
     * @return string|null null when no complete line is buffered yet
     */
    private function takeLine(): ?string
    {
        $length = strlen($this->buffer);

        if ($this->skipLeadingLf && $this->offset < $length) {
            $this->skipLeadingLf = false;

            if ($this->buffer[$this->offset] === "\n") {
                $this->offset = ++$this->scan;
            }
        }

        $at = $this->scan + strcspn($this->buffer, "\r\n", $this->scan);

        if ($at >= $length) {
            $this->scan = $length;

            return null;
        }

        $line = substr($this->buffer, $this->offset, $at - $this->offset);
        $next = $at + 1;

        if ($this->buffer[$at] === "\r") {
            if ($next === $length) {
                $this->skipLeadingLf = true;
            } elseif ($this->buffer[$next] === "\n") {
                $next++;
            }
        }

        $this->offset = $this->scan = $next;

        return JsJson::decodeUtf8($line);
    }
}
