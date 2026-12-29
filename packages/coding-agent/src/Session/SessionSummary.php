<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

/** One definition of the visible words used by both the file picker and SQLite. */
final class SessionSummary
{
    /** Stop adding whole messages to the fuzzy preview once this many bytes were seen. */
    public const int PREVIEW_BYTES = 65536;

    public function __construct(
        public int $messages = 0,
        public string $opening = '',
        public ?string $name = null,
    ) {
    }

    /** @return array{string, string}|null A visible speaker and text, never a tool or thinking block. */
    public function consume(string $line, bool $needText = true): ?array
    {
        $line = trim($line);
        // The canonical tool envelope can contain megabytes of screenshots.
        if (
            str_ends_with($line, '}}')
            && preg_match('/^\{"type":"message",[^{}]*"message":\{"role":"toolResult",/', substr($line, 0, 256)) === 1
        ) {
            ++$this->messages;
            return null;
        }

        $entry = json_decode($line, true);
        if (($entry['type'] ?? null) === 'session_info' && is_string($entry['name'] ?? null)) {
            $this->name = SessionManager::cleanSessionName($entry['name']) ?? $this->name;
        }
        if (($entry['type'] ?? null) !== 'message' || !is_array($entry['message'] ?? null)) {
            return null;
        }

        ++$this->messages;
        $message = $entry['message'];
        $role = $message['role'] ?? null;
        if ($this->opening === '' && $role === 'user') {
            $this->opening = self::opening($message);
        }
        if (!$needText || ($role !== 'user' && $role !== 'assistant')) {
            return null;
        }
        $text = implode(' ', self::texts($message));

        return $text === '' ? null : [$role, $text];
    }

    /** @param array<string, mixed> $header */
    public function info(string $path, array $header, string $text, int $modified): SessionInfo
    {
        return new SessionInfo(
            $path,
            (string) ($header['id'] ?? ''),
            (string) ($header['cwd'] ?? ''),
            SessionEntries::millis($header['timestamp'] ?? null),
            $this->messages,
            $this->name ?? ($this->opening === '' ? 'a conversation' : $this->opening),
            $text,
            $this->name,
            is_string($header['parentSession'] ?? null) && $header['parentSession'] !== '' ? $header['parentSession'] : null,
            $modified,
        );
    }

    /**
     * The text blocks of one message, in order.
     *
     * Thinking is left out along with everything else that is not a text block: it is the
     * model talking to itself, and a search that hit it would find conversations by something
     * nobody ever read.
     *
     * @param array<string, mixed> $message
     * @return list<string>
     */
    private static function texts(array $message): array
    {
        $content = $message['content'] ?? null;

        // pi writes a list of blocks and accepts a bare string, so both arrive here.
        if (is_string($content)) {
            return [$content];
        }
        if (!is_array($content)) {
            return [];
        }

        $texts = [];

        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }

        return $texts;
    }

    /** @param array<string, mixed> $entry */
    public static function opening(array $entry): string
    {
        if (($entry['role'] ?? null) !== 'user') {
            return '';
        }
        foreach (self::texts($entry) as $text) {
            if (trim($text) !== '') {
                return trim((string) preg_replace('/\s+/u', ' ', $text));
            }
        }

        return '';
    }
}
