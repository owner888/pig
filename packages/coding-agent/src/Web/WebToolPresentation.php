<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Pig\CodingAgent\ToolPresentation;
use Pig\CodingAgent\Session\ToolExecutionRecord;

/** Decorate only browser copies of RPC data; session files and child RPC stay unchanged. */
final class WebToolPresentation
{
    public static function call(string $tool, array $args, string $cwd): array
    {
        $parts = ToolPresentation::heading($tool, $args, $cwd);
        $view = ['title' => implode('', array_column($parts, 0))];
        if ($tool === 'edit') {
            $edits = ToolPresentation::edits($args);
            // Do not send the edit texts twice for canonical calls.
            $view['edits'] = $edits !== null && $edits === ($args['edits'] ?? null) ? true : $edits;
        }
        return $view;
    }

    public static function result(string $tool, mixed $details, mixed $content = []): array
    {
        $details = is_array($details) ? $details : [];
        $view = ['warnings' => ToolPresentation::warnings($tool, $details)];
        if (!in_array($tool, ['bash', 'read', 'ls', 'find', 'grep'], true) && is_string($details['notice'] ?? null)) {
            $view['notice'] = $details['notice'];
        }
        if ($tool === 'bash' && is_array($content)) {
            $text = implode('', array_column(array_filter($content, static fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)), 'text'));
            $body = ToolPresentation::bashOutput($text, $details);
            if ($body !== $text) {
                $view['outputSuffix'] = substr($text, strlen($body));
            }
        }
        return $view;
    }

    public static function event(array $event, string $cwd): array
    {
        switch ($event['type'] ?? null) {
            case 'tool_execution_start':
                if (!isset($event['parentToolCallId'])) {
                    $event['presentation'] = self::call($event['toolName'], (array) ($event['args'] ?? []), $cwd);
                }
                break;
            case 'tool_execution_end':
                if (!isset($event['parentToolCallId'])) {
                    $event['presentation'] = self::result($event['toolName'], $event['result']['details'] ?? null, $event['result']['content'] ?? []);
                }
                break;
            case 'message_end':
                if (($event['message']['role'] ?? null) === 'custom') {
                    $event['message'] = self::message($event['message'], $cwd);
                }
                break;
            case 'response':
                if (($event['command'] ?? null) === 'get_messages' && is_array($event['data']['messages'] ?? null)) {
                    $event['data']['messages'] = array_map(static fn (array $message): array => self::message($message, $cwd), $event['data']['messages']);
                } elseif (($event['command'] ?? null) === 'bash' && is_array($event['data'] ?? null)) {
                    $event['data']['presentation'] = self::result('bash', $event['data']);
                }
                break;
        }
        return $event;
    }

    public static function message(array $message, string $cwd): array
    {
        switch ($message['role'] ?? null) {
            case 'assistant':
                foreach ($message['content'] ?? [] as $i => $block) {
                    if (in_array($block['type'] ?? null, ['toolCall', 'tool_call'], true)) {
                        $message['content'][$i]['presentation'] = self::call($block['name'], (array) ($block['arguments'] ?? []), $cwd);
                    }
                }
                break;
            case 'toolResult':
            case 'tool_result':
                $message['presentation'] = self::result($message['toolName'] ?? 'tool', $message['details'] ?? null, $message['content'] ?? []);
                break;
            case 'bashExecution':
                $message['presentation'] = self::result('bash', $message);
                break;
            case 'custom':
                if (($message['customType'] ?? null) === ToolExecutionRecord::TYPE
                    && ($message['details']['start']['type'] ?? null) === 'tool_execution_start'
                    && ($message['details']['end']['type'] ?? null) === 'tool_execution_end') {
                    $message['details']['start'] = self::event($message['details']['start'], $cwd);
                    $message['details']['end'] = self::event($message['details']['end'], $cwd);
                }
                break;
        }
        return $message;
    }
}
