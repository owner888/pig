<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Pig\Ai\Timestamp;
use Pig\Ai\Utils\MessageJson;

/**
 * A line of a session file, in pi's shape.
 *
 * **`SessionCodec` encodes a message; this encodes the line it lives on.** Upstream keeps
 * them apart for a reason that only shows up here: not every line is a message. A
 * compaction, a branch summary, a hook's message and a hook's private note are each a line
 * of their own with its own `type`, and two of them are not part of the conversation at all.
 *
 * ```
 *   {"type":"session","version":3,"id":"…","timestamp":"2026-01-02T21:29:30.123Z","cwd":"…"}
 *   {"type":"message","id":"a1b2c3d4","parentId":null,"timestamp":"…","message":{"role":"user",…}}
 *   {"type":"compaction","id":"…","parentId":"…","timestamp":"…","summary":"…","firstKeptEntryId":"…"}
 * ```
 *
 * pig briefly wrote its own shape under the same `version: 2` — the message flattened onto
 * the line, `entryId` and `parent`, an integer timestamp — which is worse than a different
 * version number, because pi would have agreed about the version and then found no `type` on
 * any line. Nothing ever ran on it, so there is no reader for it: see the decision in
 * docs/dev/design/session.md. **This file speaks pi's format and no other.**
 */
final class SessionEntries
{
    /**
     * One entry as the line it is written on, or null for something with no line.
     *
     * @param string|null $parent the entry this one hangs off
     * @return array<string, mixed>|null
     */
    public static function encode(mixed $item, string $id, ?string $parent, ?string $timestamp = null): ?array
    {
        $base = [
            'id' => $id,
            'parentId' => $parent,
            'timestamp' => $timestamp ?? self::iso(self::timestampOf($item)),
        ];

        if ($item instanceof ModelChangeEntry) {
            return [
                'type' => 'model_change',
                ...$base,
                'provider' => $item->provider,
                'modelId' => $item->modelId,
            ];
        }

        if ($item instanceof UsageEntry) {
            return [
                'type' => 'usage',
                ...$base,
                'kind' => $item->kind,
                'provider' => $item->provider,
                'model' => $item->model,
                'usage' => MessageJson::encodeUsage($item->usage),
            ] + ($item->note !== null && $item->note !== '' ? ['note' => $item->note] : []);
        }

        if ($item instanceof ThinkingLevelChangeEntry) {
            return [
                'type' => 'thinking_level_change',
                ...$base,
                'thinkingLevel' => $item->level,
            ];
        }

        if ($item instanceof LabelEntry) {
            return [
                'type' => 'label',
                ...$base,
                'targetId' => $item->targetId,
                'label' => $item->label,
            ];
        }

        if ($item instanceof SessionInfoEntry) {
            return [
                'type' => 'session_info',
                ...$base,
                'name' => $item->name,
            ];
        }

        if ($item instanceof ContextEdit) {
            return [
                'type' => 'context_edit',
                ...$base,
                'targetId' => $item->targetId,
                // Null is omission and is written as null, not left out: pi reads the key.
                'replacement' => is_array($item->replacement)
                    ? SessionCodec::encodeContent($item->replacement)
                    : $item->replacement,
            ];
        }

        if ($item instanceof CustomEntry) {
            return [
                'type' => 'custom',
                ...$base,
                'customType' => $item->customType,
                'data' => SessionCodec::plain($item->data),
            ];
        }

        if ($item instanceof CustomMessage) {
            return [
                'type' => 'custom_message',
                ...$base,
                'customType' => $item->customType,
                'content' => SessionCodec::encodeContent($item->content),
                'display' => $item->display,
                'details' => SessionCodec::plain($item->details),
            ];
        }

        if ($item instanceof CompactionEntry) {
            return [
                'type' => 'compaction',
                ...$base,
                'summary' => $item->summary,
                'firstKeptEntryId' => $item->firstKeptEntryId,
                'tokensBefore' => $item->tokensBefore,
                'fromHook' => $item->fromHook,
                // pi's `details` is "hook-specific data"; pig puts the file lists there,
                // because they are the part a model needs exactly right and pi has nowhere
                // else for them. A pi that does not know about them carries them along
                // untouched, which is the most a foreign field can ask for.
                'details' => [
                    'readFiles' => $item->readFiles,
                    'modifiedFiles' => $item->modifiedFiles,
                ],
                // pi's `systemMessage`, written only when there is one, as `JSON.stringify` drops
                // an undefined field.
                ...($item->systemMessage === null ? [] : ['systemMessage' => MessageJson::encode($item->systemMessage)]),
                ...($item->usage === null ? [] : ['usage' => MessageJson::encodeUsage($item->usage)]),
            ];
        }

        if ($item instanceof BranchSummaryEntry) {
            return [
                'type' => 'branch_summary',
                ...$base,
                // `root` where pig has no leaf, which is upstream's `branchFromId ?? "root"`: the
                // field is a string in every pi file, and a null here was the one place pig's
                // session file was not pi's.
                'fromId' => $item->fromId ?? 'root',
                'summary' => $item->summary,
                'fromHook' => $item->fromHook,
                'details' => [
                    'readFiles' => $item->readFiles,
                    'modifiedFiles' => $item->modifiedFiles,
                ],
                ...($item->usage === null ? [] : ['usage' => MessageJson::encodeUsage($item->usage)]),
            ];
        }

        $message = SessionCodec::encode($item);

        return $message === null ? null : ['type' => 'message', ...$base, 'message' => $message];
    }

    /**
     * What a line describes, or null for a line nothing here understands.
     *
     * A type neither tool knows is read as null and carried as a node holding nothing, so
     * the entries hanging off it keep their chain and — because nothing rewrites a session
     * file — it is left exactly where it is.
     *
     * @param array<string, mixed> $line
     */
    public static function decode(array $line): mixed
    {
        $type = $line['type'] ?? null;

        // Fast path for the vast majority of entries: messages do not require timestamp millis or details
        if ($type === 'message') {
            return is_array($line['message'] ?? null) ? SessionCodec::decode($line['message']) : null;
        }

        $at = self::millis($line['timestamp'] ?? null);
        $details = is_array($line['details'] ?? null) ? $line['details'] : [];

        return match ($type) {
            'usage' => new UsageEntry(
                (string) ($line['kind'] ?? ''),
                (string) ($line['provider'] ?? ''),
                (string) ($line['model'] ?? ''),
                MessageJson::decodeUsage(is_array($line['usage'] ?? null) ? $line['usage'] : []),
                is_string($line['note'] ?? null) && $line['note'] !== '' ? $line['note'] : null,
                $at,
            ),

            'model_change' => new ModelChangeEntry(
                (string) ($line['provider'] ?? ''),
                (string) ($line['modelId'] ?? ''),
                $at,
            ),

            'thinking_level_change' => new ThinkingLevelChangeEntry(
                (string) ($line['thinkingLevel'] ?? ''),
                $at,
            ),

            'label' => new LabelEntry(
                (string) ($line['targetId'] ?? ''),
                // An empty label is how one is cleared, so it and a missing one are the
                // same thing: no name on that entry any more.
                ($line['label'] ?? '') === '' ? null : (string) $line['label'],
                $at,
            ),

            'session_info' => new SessionInfoEntry(
                (string) ($line['name'] ?? ''),
                $at,
            ),

            'custom' => new CustomEntry(
                (string) ($line['customType'] ?? ''),
                $line['data'] ?? null,
                $at,
            ),

            'context_edit' => new ContextEdit(
                (string) ($line['targetId'] ?? ''),
                match (true) {
                    is_string($line['replacement'] ?? null) => $line['replacement'],
                    is_array($line['replacement'] ?? null) => SessionCodec::decodeContent(self::contentOf($line['replacement'])),
                    default => null,
                },
                $at,
            ),

            'custom_message' => new CustomMessage(
                (string) ($line['customType'] ?? ''),
                SessionCodec::decodeContent(self::contentOf($line['content'] ?? [])),
                (bool) ($line['display'] ?? true),
                $line['details'] ?? null,
                $at,
            ),

            'compaction' => new CompactionEntry(
                (string) ($line['summary'] ?? ''),
                self::files($details, 'readFiles'),
                self::files($details, 'modifiedFiles'),
                (int) ($line['tokensBefore'] ?? 0),
                isset($line['firstKeptEntryId']) ? (string) $line['firstKeptEntryId'] : null,
                0,
                $at,
                // Absent means pig's own, which is pi's rule for the same field: "undefined/false
                // if pi-generated". A file written before this field existed reads as pig's own,
                // which is what it was.
                ($line['fromHook'] ?? false) === true,
                is_array($line['systemMessage'] ?? null) && ($line['systemMessage']['role'] ?? null) === 'system'
                    ? MessageJson::decode($line['systemMessage'])
                    : null,
                is_array($line['usage'] ?? null) ? MessageJson::decodeUsage($line['usage']) : null,
            ),

            'branch_summary' => new BranchSummaryEntry(
                (string) ($line['summary'] ?? ''),
                self::files($details, 'readFiles'),
                self::files($details, 'modifiedFiles'),
                // And back the same way: `root` is pi's word for "there was no leaf", not an
                // entry id, so it must not come back as one.
                self::branchedFrom($line['fromId'] ?? null),
                (bool) ($line['fromHook'] ?? false),
                $at,
                is_array($line['usage'] ?? null) ? MessageJson::decodeUsage($line['usage']) : null,
            ),

            default => null,
        };
    }

    /** The entry a branch summary is about, or null for pi's `root`. */
    private static function branchedFrom(mixed $fromId): ?string
    {
        return is_string($fromId) && $fromId !== '' && $fromId !== 'root' ? $fromId : null;
    }

    /** `2026-01-02T21:29:30.123Z`, which is what pi writes and what its file names are made of. */
    public static function iso(int $millis): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($millis, 1000)) . sprintf('.%03dZ', $millis % 1000);
    }

    /** Back again. Anything unreadable is now, which is the only answer that is never wrong by years. */
    public static function millis(mixed $timestamp): int
    {
        if (!is_string($timestamp) || $timestamp === '') {
            return Timestamp::nowMs();
        }

        $at = strtotime($timestamp);

        if ($at === false) {
            return Timestamp::nowMs();
        }

        // `strtotime` throws the milliseconds away, so they are read back off the string.
        $fraction = preg_match('/\.(\d{1,3})/', $timestamp, $match) === 1
            ? (int) str_pad($match[1], 3, '0')
            : 0;

        return $at * 1000 + $fraction;
    }

    /**
     * pi's `content` is a string or a list of blocks; pig's decoder wants the list.
     *
     * @return list<mixed>
     */
    private static function contentOf(mixed $content): array
    {
        if (is_string($content)) {
            return [['type' => 'text', 'text' => $content]];
        }

        return is_array($content) ? array_values($content) : [];
    }

    /**
     * @param array<string, mixed> $details
     * @return list<string>
     */
    private static function files(array $details, string $key): array
    {
        return array_values(array_map(strval(...), (array) ($details[$key] ?? [])));
    }

    private static function timestampOf(mixed $item): int
    {
        return is_object($item) && property_exists($item, 'timestamp') && is_int($item->timestamp)
            ? $item->timestamp
            : Timestamp::nowMs();
    }
}
