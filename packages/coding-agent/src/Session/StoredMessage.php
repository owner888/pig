<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Closure;
use Pig\Agent\AgentError;
use Pig\Ai\Usage;
use Pig\Ai\Utils\MessageJson;
use WeakReference;

/**
 * A persisted user, assistant or tool result. The tree and billing need only its
 * role and usage. Keep object identity while a consumer holds the decoded message,
 * not a second strong reference to every screenshot visited in a history page.
 * @internal
 */
final class StoredMessage
{
    public const int OUTLINE_CHARS = 180;

    private ?WeakReference $decoded = null;
    private ?Closure $project = null;

    /** @param Closure(int): ?string $read */
    private function __construct(
        public readonly string $role,
        public readonly ?Usage $usage,
        private readonly bool $hasLinksOrImages,
        public readonly string $outline,
        private readonly Closure $read,
        private readonly int $position,
        private readonly string $fingerprint,
    ) {
    }

    /** A missing message timestamp means "now". Decode it once, not anew for every page. */
    public static function canDefer(array $entry): bool
    {
        return ($entry['type'] ?? null) === 'message' && isset($entry['message']['timestamp'])
            && in_array($entry['message']['role'] ?? null, ['user', 'assistant', 'toolResult'], true);
    }

    /** @param Closure(int): ?string $read */
    public static function from(array $message, Closure $read, int $position, string $line): self
    {
        [$role, $usage, $candidate, $outline] = self::describe($message);
        return new self($role, $usage, $candidate, $outline, $read, $position, hash('xxh128', $line));
    }

    /** @return array{string, ?Usage, bool, string} */
    public static function describe(array $message): array
    {
        $role = $message['role'];
        $usage = $role !== 'user' && is_array($message['usage'] ?? null)
            ? MessageJson::decodeUsage($message['usage']) : null;

        // The workspace needs every prompt, but not plain tool output or replies
        // without Markdown link candidates. Inspect decoded text, not JSON escapes.
        $candidate = false;
        $content = $message['content'] ?? [];
        $first = $role === 'user' && is_string($content) ? trim($content) : '';
        if (is_array($content)) {
            foreach ($content as $block) {
                $type = $block['type'] ?? null;
                if ($type === 'image') {
                    $candidate = true;
                } elseif ($type === 'text' && $role !== 'toolResult') {
                    $text = (string) ($block['text'] ?? '');
                    if ($first === '') {
                        $first = trim($text);
                    }
                    // The workspace joins text blocks: "]" and "(" can straddle a boundary.
                    if (str_contains($text, '](') || str_ends_with($text, ']')) {
                        $candidate = true;
                    }
                }
            }
        }

        // The branch picker needs just this prefix, not every archived tool result.
        $outline = mb_substr($first, 0, self::OUTLINE_CHARS, 'UTF-8');
        return [$role, $usage, $candidate, $outline];
    }

    /** @param Closure(int): ?string $read */
    public static function fromOutline(array $row, Closure $read, int $position): self
    {
        [$role, $usage, $candidate, $outline, $fingerprint] = $row;
        return new self($role, $usage === null ? null : MessageJson::decodeUsage($usage),
            $candidate, $outline, $read, $position, $fingerprint);
    }

    /** Keep a context edit lazy, too: replacing text still preserves potentially large diagnostics. */
    public function edited(Closure $project): self
    {
        $copy = clone $this;
        $copy->decoded = null;
        $copy->project = $project;

        return $copy;
    }

    public function isWorkspaceCandidate(): bool
    {
        return $this->role === 'user' || $this->hasLinksOrImages || $this->project !== null;
    }

    public function peek(): ?object
    {
        return $this->decoded?->get();
    }

    public function load(): object
    {
        $message = $this->peek();
        if ($message === null) {
            $line = ($this->read)($this->position);
            if ($line === null || hash('xxh128', $line) !== $this->fingerprint) {
                throw new AgentError('The saved conversation changed. Reopen it before reading its history.');
            }
            $message = SessionEntries::decode(json_decode(trim($line), true, flags: JSON_THROW_ON_ERROR));
            if ($this->project !== null) {
                $message = ($this->project)($message);
            }
            $this->decoded = WeakReference::create($message);
        }

        return $message;
    }

    public static function unwrap(mixed $item): mixed
    {
        return $item instanceof self ? $item->load() : $item;
    }
}
