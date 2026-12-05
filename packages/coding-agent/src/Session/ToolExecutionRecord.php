<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Pig\Agent\AgentToolResult;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Ai\Utils\MessageJson;
use Pig\CodingAgent\Rpc\RpcEvents;
use Pig\CodingAgent\ToolExecutionRenderer;

/** An external tool's completed display record, never a model tool call or result. */
final class ToolExecutionRecord
{
    public const string TYPE = 'pig-tool-execution';

    public static function message(ToolExecutionStartEvent $start, ToolExecutionEndEvent $end): CustomMessage
    {
        return new CustomMessage(self::TYPE, [], details: ['start' => RpcEvents::encode($start), 'end' => RpcEvents::encode($end)]);
    }

    public static function replay(CustomMessage $message, ToolExecutionRenderer $renderer): bool
    {
        if ($message->customType !== self::TYPE || !is_array($message->details)) {
            return false;
        }
        $start = $message->details['start'] ?? null;
        $end = $message->details['end'] ?? null;
        if (!is_array($start) || !is_array($end)
            || !is_string($start['toolCallId'] ?? null) || !is_string($start['toolName'] ?? null)
            || ($end['toolCallId'] ?? null) !== $start['toolCallId'] || !is_array($end['result']['content'] ?? null)) {
            return false;
        }
        $renderer->start(new ToolExecutionStartEvent($start['toolCallId'], $start['toolName'], (array) ($start['args'] ?? [])));
        $renderer->finish(new ToolExecutionEndEvent(
            $start['toolCallId'], $start['toolName'],
            new AgentToolResult(SessionCodec::decodeContent($end['result']['content']), $end['result']['details'] ?? null, is_array($end['result']['usage'] ?? null) ? MessageJson::decodeUsage($end['result']['usage']) : null, isError: (bool) ($end['isError'] ?? false)),
            (bool) ($end['isError'] ?? false), is_int($end['durationMs'] ?? null) ? $end['durationMs'] : null,
        ));
        return true;
    }
}
