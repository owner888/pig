<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Closure;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\SystemMessage;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Tools\Paths;
use Throwable;

/**
 * Query-time relevant memory recall, ported from Claude Code's `findRelevantMemories.ts` and
 * `attachments.ts`.
 *
 * Scans topic `.md` frontmatter headers across global and project memory directories, asks a
 * lightweight side query to select up to 5 clearly relevant memories for the user's prompt, reads
 * them with line/byte caps and staleness headers, and returns a hidden `CustomMessage` wrapped in
 * `<system-reminder>` tags.
 *
 * Already-surfaced paths and cumulative bytes are derived from the active transcript so context
 * compaction resets them automatically.
 */
final class MemoryRecall
{
    public const string CUSTOM_TYPE = 'relevant_memories';

    public const int MAX_SELECTED = 5;

    public const int MAX_FILE_LINES = 200;

    public const int MAX_FILE_BYTES = 16_384;

    /** Cumulative recalled memory bytes per active transcript before throttling. */
    public const int MAX_SESSION_BYTES = 64_000;

    /** Match confirmations only, not a word count: Chinese requests need not contain spaces. */
    public static function isAcknowledgement(string $query): bool
    {
        return preg_match('/^(?:好[的呀啊]?|行|嗯+|收到|谢+谢|多谢|ok(?:ay)?|thanks?|thank you)[\s.!。！]*$/iu', trim($query)) === 1;
    }

    /**
     * Collect already-surfaced memory paths (from prior `relevant_memories` messages and direct
     * file reads or writes) and cumulative recalled bytes from the active transcript.
     *
     * @param list<mixed> $messages
     * @return array{paths: array<string, true>, totalBytes: int}
     */
    public static function collectSurfaced(array $messages, string $cwd): array
    {
        $paths = [];
        $totalBytes = 0;

        foreach ($messages as $message) {
            if ($message instanceof CustomMessage && $message->customType === self::CUSTOM_TYPE && is_array($message->details)) {
                $recalled = $message->details['paths'] ?? [];

                if (is_array($recalled)) {
                    foreach ($recalled as $path) {
                        if (is_string($path) && $path !== '') {
                            $paths[$path] = true;
                        }
                    }
                }

                $bytes = $message->details['totalBytes'] ?? 0;

                if (is_int($bytes) && $bytes > 0) {
                    $totalBytes += $bytes;
                }

                continue;
            }

            if ($message instanceof AssistantMessage) {
                foreach ($message->content as $block) {
                    if ($block instanceof ToolCall && in_array($block->name, ['read', 'write', 'edit'], true)) {
                        $raw = $block->arguments['path'] ?? null;

                        if (is_string($raw) && $raw !== '') {
                            $resolved = str_replace('\\', '/', Paths::resolveForRead($raw, $cwd));
                            $paths[$resolved] = true;
                        }
                    }
                }
            }
        }

        return ['paths' => $paths, 'totalBytes' => $totalBytes];
    }

    /**
     * Distinct tool names invoked recently in the conversation, so the selector avoids surfacing
     * reference docs for tools already in active use while keeping warnings/gotchas.
     *
     * @param list<mixed> $messages
     * @return list<string>
     */
    public static function recentTools(array $messages, int $limit = 10): array
    {
        $seen = [];

        for ($i = count($messages) - 1; $i >= 0 && count($seen) < $limit; $i--) {
            $message = $messages[$i];

            if (!$message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->content as $block) {
                if ($block instanceof ToolCall && !isset($seen[$block->name])) {
                    $seen[$block->name] = true;

                    if (count($seen) >= $limit) {
                        break;
                    }
                }
            }
        }

        return array_keys($seen);
    }

    /**
     * Select relevant topic memories for `$query`. Returns an empty array when no candidate files
     * exist, the session byte budget is full, the selector picks nothing, or the side query fails.
     *
     * @param list<mixed> $messages
     * @param Closure(Model, TranscriptContext, SimpleStreamOptions): \Pig\Ai\Utils\AssistantMessageEventStream $stream
     * @param Closure(Model, SimpleStreamOptions): SimpleStreamOptions $buildOptions
     * @param Closure(string, string, Usage): void $recordUsage
     * @return array<string, array{mtime: int, content: string}> Bounded contents keyed by absolute path.
     */
    public static function select(
        string $query,
        string $cwd,
        Model $model,
        ?string $apiKey,
        array $messages,
        Closure $stream,
        Closure $buildOptions,
        Closure $recordUsage,
        ?string $home = null,
        ?AbortSignal $signal = null,
        ?MemoryActivity $activity = null,
    ): array {
        if (trim($query) === '') {
            return [];
        }

        $surfaced = self::collectSurfaced($messages, $cwd);

        if ($surfaced['totalBytes'] >= self::MAX_SESSION_BYTES) {
            $activity?->record('Recall', 'Skipped', 'session budget used');

            return [];
        }

        $candidates = self::scanCandidates($cwd, $surfaced['paths'], $home);

        if ($candidates === []) {
            $activity?->record('Recall', 'Skipped', 'no new topics');

            return [];
        }

        $manifest = MemoryStore::formatManifest($candidates);
        $recent = self::recentTools($messages);
        $systemPrompt = MemoryPrompt::buildRecallSystemPrompt()
            . "\n\nRespond with ONLY a valid JSON object matching this exact schema (no prose, no markdown fences):\n"
            . '{"selected_memories": ["filename1", "filename2"]}';
        $userPrompt = MemoryPrompt::buildRecallUserMessage($query, $manifest, $recent);

        try {
            $context = Transcript::normalizeContext(new Context([
                new SystemMessage($systemPrompt),
                new UserMessage($userPrompt),
            ]));
            $options = $buildOptions($model, new SimpleStreamOptions(maxTokens: 256, signal: $signal, apiKey: $apiKey, maxRetries: 0));
            $signal?->throwIfAborted();
            $response = $stream($model, $context, $options);

            foreach ($response as $ignored) {
                // Consume until completion.
            }

            $reply = $response->result()->await();

            if ($signal?->aborted()) {
                return [];
            }
            if (!$reply instanceof AssistantMessage || $reply->stopReason !== StopReason::Stop) {
                $activity?->record('Recall', 'Failed', 'selector request');

                return [];
            }

            if ($reply->usage->totalTokens > 0 || $reply->usage->input > 0 || $reply->usage->output > 0) {
                $recordUsage($reply->provider, $reply->responseModel ?? $reply->model, $reply->usage);
            }

            $text = '';
            foreach ($reply->content as $part) {
                if ($part instanceof TextContent) {
                    $text .= $part->text;
                }
            }

            $selectedFilenames = self::selection($text);
            if ($selectedFilenames === null) {
                $activity?->record('Recall', 'Failed', 'invalid selector response');

                return [];
            }
        } catch (Throwable $error) {
            if (!$signal?->aborted()) {
                $activity?->record('Recall', 'Failed', 'selector request');
            }
            Logger::debug('MemoryRecall side query failed', ['error' => $error->getMessage()]);

            return [];
        }

        $byFilename = array_column($candidates, null, 'filename');
        $selected = [];

        foreach ($selectedFilenames as $filename) {
            if (isset($byFilename[$filename])) {
                $item = $byFilename[$filename];
                $content = self::readBounded($item['path']);

                if ($content !== null) {
                    $selected[$item['path']] = ['mtime' => $item['mtime'], 'content' => $content];
                }
            }
        }

        $activity?->record('Recall', 'Succeeded', count($selected) . ' selected');

        return $selected;
    }

    /**
     * Check the live transcript again: tools may have read or changed files during prefetch.
     *
     * @param array<string, array{mtime: int, content: string}> $selected
     * @param list<mixed> $messages
     */
    public static function forTranscript(array $selected, array $messages, string $cwd, ?int $now = null): ?CustomMessage
    {
        if ($selected === []) {
            return null;
        }

        $surfaced = self::collectSurfaced($messages, $cwd);
        $blocks = [];
        $paths = [];
        $bytes = 0;
        $remainingBudget = self::MAX_SESSION_BYTES - $surfaced['totalBytes'];

        foreach ($selected as $path => $item) {
            // A different session can delete a topic after selection but before the tool boundary.
            clearstatcache(true, $path);
            if (isset($surfaced['paths'][$path]) || !is_file($path) || is_link($path) || filemtime($path) !== $item['mtime']) {
                continue;
            }

            $content = $item['content'];
            $itemBytes = strlen($content);

            if ($bytes + $itemBytes > $remainingBudget) {
                break;
            }

            $header = self::memoryHeader($path, $item['mtime'], $now);
            $blocks[] = "<system-reminder>\n{$header}\n\n{$content}\n</system-reminder>";
            $paths[] = $path;
            $bytes += $itemBytes;
        }

        if ($blocks === []) {
            return null;
        }

        return new CustomMessage(
            self::CUSTOM_TYPE,
            [new TextContent(implode("\n\n", $blocks))],
            display: false,
            details: ['paths' => $paths, 'totalBytes' => $bytes],
        );
    }

    /** Frozen header for a surfaced memory block, matching Claude Code's `memoryHeader()`. */
    public static function memoryHeader(string $path, int $mtime, ?int $now = null): string
    {
        $staleness = MemoryStore::freshnessText($mtime, $now);

        return $staleness !== ''
            ? "{$staleness}\n\nMemory: {$path}:"
            : 'Memory (saved ' . MemoryStore::ageText($mtime, $now) . "): {$path}:";
    }

    /**
     * Parse `{"selected_memories": [...]}` from the model's response, tolerating code fences.
     *
     * @return list<string>
     */
    public static function parseSelectedFilenames(string $raw): array
    {
        // The public parser treats malformed responses as an empty selection.
        return self::selection($raw) ?? [];
    }

    /** @return list<string>|null null distinguishes invalid output from a valid empty selection. */
    private static function selection(string $raw): ?array
    {
        $trimmed = trim($raw);

        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $trimmed, $match) === 1) {
            $trimmed = $match[1];
        } else {
            $start = strpos($trimmed, '{');
            $end = strrpos($trimmed, '}');

            if ($start !== false && $end !== false && $end > $start) {
                $trimmed = substr($trimmed, $start, $end - $start + 1);
            }
        }

        $decoded = json_decode($trimmed, true);

        if (!is_array($decoded) || !isset($decoded['selected_memories']) || !is_array($decoded['selected_memories'])) {
            return null;
        }

        $result = [];

        foreach ($decoded['selected_memories'] as $item) {
            if (is_string($item) && trim($item) !== '') {
                $result[] = trim($item);
            }
        }

        return array_slice(array_values(array_unique($result)), 0, self::MAX_SELECTED);
    }

    /**
     * @param array<string, true> $alreadySurfaced
     * @return list<array{filename: string, path: string, mtime: int, description: ?string, type: ?string}>
     */
    private static function scanCandidates(string $cwd, array $alreadySurfaced, ?string $home): array
    {
        $globalDir = MemoryPaths::globalDir($home);
        $projectDir = MemoryPaths::projectDir($cwd, $home);

        $all = $projectDir !== null
            ? [...MemoryStore::scanFiles($globalDir, 'global'), ...MemoryStore::scanFiles($projectDir, 'project')]
            : MemoryStore::scanFiles($globalDir);

        usort($all, static fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

        $filtered = array_values(array_filter(
            $all,
            static fn (array $file): bool => !isset($alreadySurfaced[$file['path']]),
        ));

        return array_slice($filtered, 0, MemoryStore::MAX_MEMORY_FILES);
    }

    private static function readBounded(string $filePath): ?string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return null;
        }

        $raw = file_get_contents($filePath);

        if ($raw === false) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        $lines = explode("\n", $trimmed);
        $truncatedByLines = count($lines) > self::MAX_FILE_LINES;
        $content = $truncatedByLines ? implode("\n", array_slice($lines, 0, self::MAX_FILE_LINES)) : $trimmed;
        $truncatedByBytes = strlen($content) > self::MAX_FILE_BYTES;

        if ($truncatedByBytes) {
            $slice = substr($content, 0, self::MAX_FILE_BYTES);
            $cutAt = strrpos($slice, "\n");
            $content = $cutAt !== false && $cutAt > 0 ? substr($slice, 0, $cutAt) : $slice;
        }

        if ($truncatedByLines || $truncatedByBytes) {
            $reason = $truncatedByBytes
                ? self::MAX_FILE_BYTES . ' byte limit'
                : 'first ' . self::MAX_FILE_LINES . ' lines';
            $content .= "\n\n> This memory file was truncated ({$reason}). Use the read tool to view the complete file at: {$filePath}";
        }

        return $content;
    }
}
