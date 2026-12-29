<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Rpc;

use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\ContextEdit;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\StoredMessage;

/**
 * The reader's current branch, not the model's compacted context. Positions are shared by
 * chat pages, the workspace and image references. Never use the file's other branches.
 */
final class ConversationHistory
{
    /** @var list<mixed> */
    public array $messages = [];
    /** @var list<string> A changed prefix invalidates its cursor and cached image URLs. */
    public array $keys = [];
    private ?string $leaf = null;

    public function __construct(private readonly ?SessionManager $store)
    {
    }

    public function sync(AgentSession $session): self
    {
        $store = $session->store();
        if ($this->store !== $store) {
            return (new self($store))->sync($session);
        }
        if ($store === null) {
            // An unsaved conversation has no tree. Its current messages are all that exists.
            $this->messages = $session->messages();
            $this->keys = [];
            foreach ($this->messages as $i => $message) {
                $this->keys[] = "h{$i}-" . spl_object_id($message);
            }
            return $this;
        }

        $leaf = $store->leaf();
        if ($leaf === $this->leaf) {
            return $this;
        }
        // Usually just one new message. A branch switch or context edit changes older
        // positions too: rebuild once, applying the same omissions/replacements as a resume.
        $added = [];
        $id = $leaf;
        while ($id !== $this->leaf) {
            $entry = $id === null ? null : $store->historyEntry($id);
            if ($entry === null || $entry['message'] instanceof ContextEdit) {
                $added = [];
                $edits = [];
                $revisions = [];
                // Rebuild from the leaf, retaining the newest edit per target. Do not
                // materialize the complete branch just to send its most recent page.
                $id = $leaf;
                while ($id !== null && ($item = $store->historyEntry($id)) !== null) {
                    $message = $item['message'];
                    if ($message instanceof ContextEdit) {
                        $edits[$message->targetId] ??= $message;
                        $revisions[$message->targetId] ??= $id;
                    } elseif (SessionManager::isSaid($message)) {
                        $added[] = [$id, $message];
                    }
                    $id = $item['parent'];
                }
                $this->messages = $this->keys = [];
                foreach (SessionManager::edited(array_reverse($added), $edits) as [$key, $message]) {
                    $this->append($revisions[$key] ?? $key, $message);
                }
                $this->leaf = $leaf;
                return $this;
            }
            if (SessionManager::isSaid($entry['message'])) {
                $added[] = [$id, $entry['message']];
            }
            $id = $entry['parent'];
        }
        foreach (array_reverse($added) as [$key, $message]) {
            $this->append($key, $message);
        }
        $this->leaf = $leaf;
        return $this;
    }

    private function append(string $id, mixed $message): void
    {
        $prefix = $this->keys[count($this->keys) - 1] ?? $this->store->id;
        $this->keys[] = 'h' . count($this->keys) . '-' . hash('xxh128', $prefix . ':' . $id);
        $this->messages[] = $message;
    }

    /** @return array<string,mixed> Only prompts, local link candidates and visible image refs. */
    public function index(array $command): array
    {
        $total = count($this->messages);
        $start = $command['from'] ?? 0;
        if (!is_int($start) || $start <= 0 || $start > $total || ($command['cursor'] ?? null) !== $this->keys[$start - 1]) {
            $start = 0;
        }
        $rows = [];
        $size = 0;
        // Bound a response even when the conversation contains many pasted documents.
        for ($i = $start; $i < $total && $size < 256 * 1024; ++$i) {
            $item = $this->messages[$i];
            if ($item instanceof StoredMessage && !$item->isWorkspaceCandidate()) {
                continue;
            }
            $message = SessionCodec::encode(StoredMessage::unwrap($item));
            if ($message === null || ($message['display'] ?? true) === false) {
                continue;
            }
            $role = $message['role'];
            $content = $message['content'] ?? $message['summary'] ?? [];
            $prefix = 'content';
            if ($role === 'custom' && $message['customType'] === 'pig-tool-execution') {
                $prefix = 'details.end.result.content';
                $content = $message['details']['end']['result']['content'] ?? [];
            } elseif ($role === 'custom' && $content === [] && isset($message['details']['displayMessage']['content'])) {
                $prefix = 'details.displayMessage.content';
                $content = $message['details']['displayMessage']['content'];
                $role = $message['details']['displayMessage']['role'];
            }
            if (!in_array($role, ['user', 'assistant', 'custom', 'toolResult', 'compactionSummary', 'branchSummary'], true)) {
                continue;
            }
            $refs = [];
            $text = '';
            foreach (is_string($content) ? [['type' => 'text', 'text' => $content]] : $content as $k => $block) {
                if (($block['type'] ?? null) === 'image' && is_string($block['data'] ?? null)) {
                    $refs[] = "{$this->keys[$i]}.{$prefix}.{$k}";
                } elseif (($block['type'] ?? null) === 'text' && $role !== 'toolResult' && $prefix !== 'details.end.result.content') {
                    $text .= $block['text'];
                }
            }
            // Markdown is interpreted only by the page's own renderer, not a second parser.
            if ($role !== 'user' && !str_contains($text, '](')) {
                $text = '';
            }
            if ($refs === [] && $text === '') {
                continue;
            }
            $rows[] = ['at' => $i, 'role' => $role, 'timestamp' => $message['timestamp'], 'text' => $text, 'refs' => $refs];
            $size += strlen($text) + 80 * (1 + count($refs));
        }

        return ['rows' => $rows, 'start' => $start, 'next' => $i, 'cursor' => $this->keys[$i - 1] ?? null, 'total' => $total];
    }
}
