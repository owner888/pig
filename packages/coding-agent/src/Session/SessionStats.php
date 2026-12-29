<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Pig\Ai\AssistantMessage;
use Pig\Ai\ToolResultMessage;

/** What a session has cost so far, for the footer and for `/session`. */
final readonly class SessionStats
{
    public function __construct(
        public int $userMessages = 0,
        public int $assistantMessages = 0,
        public int $toolCalls = 0,
        public int $toolResults = 0,
        public int $totalMessages = 0,
        public int $input = 0,
        public int $output = 0,
        public int $cacheRead = 0,
        public int $cacheWrite = 0,
        public float $cost = 0.0,
    ) {
    }

    /**
     * Sum only what the footer and /session display. Combining a full Usage and Cost
     * per message made a private session's stats three times slower.
     *
     * @param list<mixed> $messages
     * @param array{input: int, output: int, cacheRead: int, cacheWrite: int, cost: float}|null $previous
     * @return array{input: int, output: int, cacheRead: int, cacheWrite: int, cost: float}
     * @internal
     */
    public static function bill(array $messages, ?array $previous = null): array
    {
        $input = $output = $cacheRead = $cacheWrite = 0;
        $cost = 0.0;
        if ($previous !== null) {
            ['input' => $input, 'output' => $output, 'cacheRead' => $cacheRead, 'cacheWrite' => $cacheWrite, 'cost' => $cost] = $previous;
        }

        foreach ($messages as $message) {
            // Tools, cache refreshes and summaries can spend tokens without an assistant turn.
            $usage = match (true) {
                $message instanceof AssistantMessage, $message instanceof ToolResultMessage, $message instanceof StoredMessage,
                $message instanceof UsageEntry, $message instanceof CompactionEntry,
                $message instanceof BranchSummaryEntry => $message->usage,
                default => null,
            };

            if ($usage !== null) {
                $input += $usage->input;
                $output += $usage->output;
                $cacheRead += $usage->cacheRead;
                $cacheWrite += $usage->cacheWrite;
                $cost += $usage->cost->total;
            }
        }

        return compact('input', 'output', 'cacheRead', 'cacheWrite', 'cost');
    }

    /**
     * Everything the model was billed for.
     *
     * Not `Usage::$totalTokens`, which is per request and which some providers do not
     * send at all — this is the sum over the whole conversation.
     */
    public function totalTokens(): int
    {
        return $this->input + $this->output + $this->cacheRead + $this->cacheWrite;
    }
}
