<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Pig\Ai\Utils\MessageJson;

/**
 * Session entries to JSON and back.
 *
 * The four message types of `Pig\Ai` are `Ai\Utils\MessageJson`'s, and this delegates them: the
 * same shape goes to a session file, to an RPC host and to `Agent\StreamProxy`'s gateway, and
 * `agent-core` cannot reach into this package to get it. What is left here is the app's own roles
 * — a compaction summary, a branch summary, a hook message, a bash execution — plus the `encodeContent()`,
 * `decodeContent()` and `plain()` names that the rest of `coding-agent` already calls.
 *
 * The wire format is upstream's, so a session file from either can be read by the other:
 * `{"role": "user", "content": [{"type": "text", "text": "…"}], "timestamp": …}`.
 */
final class SessionCodec
{
    /**
     * @return array<string, mixed>|null null for a message type that is not persisted
     */
    public static function encode(mixed $message): ?array
    {
        $shared = MessageJson::encode($message);

        if ($shared !== null) {
            return $shared;
        }

        return match (true) {
            $message instanceof CompactionEntry => [
                'role' => 'compactionSummary',
                'summary' => $message->summary,
                'readFiles' => $message->readFiles,
                'modifiedFiles' => $message->modifiedFiles,
                'tokensBefore' => $message->tokensBefore,
                'firstKeptEntryId' => $message->firstKeptEntryId,
                'fromHook' => $message->fromHook,
                ...($message->systemMessage === null ? [] : ['systemMessage' => MessageJson::encode($message->systemMessage)]),
                ...($message->usage === null ? [] : ['usage' => MessageJson::encodeUsage($message->usage)]),
                'timestamp' => $message->timestamp,
            ],
            $message instanceof BranchSummaryEntry => [
                'role' => 'branchSummary',
                'summary' => $message->summary,
                'readFiles' => $message->readFiles,
                'modifiedFiles' => $message->modifiedFiles,
                // Null, not `root`: that word is pi's, in pi's file, and `SessionEntries` is where
                // the translation lives. This is pig's own wire, where "there was no leaf" says so.
                'fromId' => $message->fromId,
                'fromHook' => $message->fromHook,
                ...($message->usage === null ? [] : ['usage' => MessageJson::encodeUsage($message->usage)]),
                'timestamp' => $message->timestamp,
            ],
            $message instanceof CustomMessage => [
                'role' => 'custom',
                'customType' => $message->customType,
                'content' => self::encodeContent($message->content),
                'display' => $message->display,
                'details' => self::plain($message->details),
                'timestamp' => $message->timestamp,
            ],
            $message instanceof BashExecutionMessage => [
                'role' => 'bashExecution',
                'command' => $message->command,
                'output' => $message->output,
                'exitCode' => $message->exitCode,
                'cancelled' => $message->cancelled,
                'truncated' => $message->truncated,
                // Upstream's optional fields, written only when they say something, as
                // `JSON.stringify` drops an undefined one — so a pi file and a pig file of the same
                // command are the same line.
                ...($message->fullOutputPath === null ? [] : ['fullOutputPath' => $message->fullOutputPath]),
                ...($message->fullOutputError === null ? [] : ['fullOutputError' => $message->fullOutputError]),
                'timestamp' => $message->timestamp,
                ...($message->excludeFromContext ? ['excludeFromContext' => true] : []),
            ],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $entry
     * @return mixed|null null for a role written by something newer than this
     */
    public static function decode(array $entry): mixed
    {
        $shared = MessageJson::decode($entry);

        if ($shared !== null) {
            return $shared;
        }

        $timestamp = isset($entry['timestamp']) ? (int) $entry['timestamp'] : null;

        return match ($entry['role'] ?? null) {
            'compactionSummary' => new CompactionEntry(
                (string) ($entry['summary'] ?? ''),
                array_values(array_map(strval(...), (array) ($entry['readFiles'] ?? []))),
                array_values(array_map(strval(...), (array) ($entry['modifiedFiles'] ?? []))),
                (int) ($entry['tokensBefore'] ?? 0),
                isset($entry['firstKeptEntryId']) ? (string) $entry['firstKeptEntryId'] : null,
                (int) ($entry['replaced'] ?? 0),
                $timestamp,
                ($entry['fromHook'] ?? false) === true,
                is_array($entry['systemMessage'] ?? null) && ($entry['systemMessage']['role'] ?? null) === 'system'
                    ? MessageJson::decode($entry['systemMessage'])
                    : null,
                is_array($entry['usage'] ?? null) ? MessageJson::decodeUsage($entry['usage']) : null,
            ),
            'branchSummary' => new BranchSummaryEntry(
                (string) ($entry['summary'] ?? ''),
                array_values(array_map(strval(...), (array) ($entry['readFiles'] ?? []))),
                array_values(array_map(strval(...), (array) ($entry['modifiedFiles'] ?? []))),
                isset($entry['fromId']) ? (string) $entry['fromId'] : null,
                (bool) ($entry['fromHook'] ?? false),
                $timestamp,
                is_array($entry['usage'] ?? null) ? MessageJson::decodeUsage($entry['usage']) : null,
            ),
            'custom' => new CustomMessage(
                (string) ($entry['customType'] ?? ''),
                self::decodeContent((array) ($entry['content'] ?? [])),
                ($entry['display'] ?? true) === true,
                $entry['details'] ?? null,
                $timestamp,
            ),
            'bashExecution' => new BashExecutionMessage(
                (string) ($entry['command'] ?? ''),
                (string) ($entry['output'] ?? ''),
                isset($entry['exitCode']) ? (int) $entry['exitCode'] : null,
                (bool) ($entry['cancelled'] ?? false),
                (bool) ($entry['truncated'] ?? false),
                is_string($entry['fullOutputPath'] ?? null) ? $entry['fullOutputPath'] : null,
                $timestamp,
                ($entry['excludeFromContext'] ?? false) === true,
                is_string($entry['fullOutputError'] ?? null) ? $entry['fullOutputError'] : null,
            ),
            default => null,
        };
    }

    /**
     * Content blocks as JSON.
     *
     * Kept as a name here because `RpcMode` and `SessionEntries` call it: RPC mode hands tool
     * results to a host and has to encode them the same way the session file does.
     *
     * @param list<mixed> $content
     * @return list<array<string, mixed>>
     */
    public static function encodeContent(array $content): array
    {
        return MessageJson::encodeContent($content);
    }

    /**
     * Content blocks back from JSON.
     *
     * @param list<mixed> $blocks
     * @return list<mixed>
     */
    public static function decodeContent(array $blocks): array
    {
        return MessageJson::decodeContent($blocks);
    }

    /**
     * A tool's `details`, flattened to something JSON holds.
     *
     * Public for the same reason as `encodeContent()`: RPC mode needs this shape too.
     */
    public static function plain(mixed $details): mixed
    {
        return MessageJson::plain($details);
    }
}
