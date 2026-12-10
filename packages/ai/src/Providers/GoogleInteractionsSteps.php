<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\Model;
use Pig\Ai\ProviderError;
use Pig\Ai\TextDeltaEvent;
use Pig\Ai\TextEndEvent;
use Pig\Ai\TextStartEvent;
use Pig\Ai\ThinkingDeltaEvent;
use Pig\Ai\ThinkingEndEvent;
use Pig\Ai\ThinkingStartEvent;
use Pig\Ai\ToolCallDeltaEvent;
use Pig\Ai\ToolCallEndEvent;
use Pig\Ai\ToolCallStartEvent;
use Pig\Ai\Usage;
use Pig\Ai\Utils\AssistantMessageEventStream;

/**
 * Upstream's `StepConverter` in `google-interactions.ts`: "Builds the assistant message from step
 * events and emits pi stream events."
 */
final class GoogleInteractionsSteps
{
    /** "Final interaction status, set by `interaction.completed`." */
    public ?string $status = null;

    /** @var array<int, int> content index of each open step, keyed by the step index on the wire */
    private array $blocks = [];

    public function __construct(
        private readonly Model $model,
        private readonly AssistantMessageBuilder $builder,
        private readonly AssistantMessageEventStream $stream,
    ) {
    }

    /** @param array<string, mixed> $event */
    public function handle(array $event): void
    {
        $index = is_int($event['index'] ?? null) ? $event['index'] : 0;

        switch ($event['event_type'] ?? null) {
            case 'step.start':
                $this->start($index, is_array($event['step'] ?? null) ? $event['step'] : []);

                break;
            case 'step.delta':
                $this->delta($index, is_array($event['delta'] ?? null) ? $event['delta'] : []);

                break;
            case 'step.stop':
                $this->stop($index);

                break;
            case 'interaction.completed':
                $interaction = is_array($event['interaction'] ?? null) ? $event['interaction'] : [];

                if (($this->builder->responseId() ?? '') === '' && is_string($interaction['id'] ?? null)) {
                    $this->builder->setResponseId($interaction['id']);
                }

                if (is_array($interaction['usage'] ?? null)) {
                    $this->setUsage($interaction['usage']);
                }

                $this->status = is_string($interaction['status'] ?? null) ? $interaction['status'] : '';

                break;
            case 'error':
                throw new ProviderError(is_string($event['error']['message'] ?? null) ? $event['error']['message'] : 'Google stream error');
        }
    }

    /** @param array<string, mixed> $step */
    private function start(int $wire, array $step): void
    {
        $type = $step['type'] ?? null;

        if ($type === 'thought') {
            $index = $this->builder->startThinking($wire);

            if (is_string($step['signature'] ?? null) && $step['signature'] !== '') {
                $this->builder->setSignature($index, $step['signature']);
            }

            $this->blocks[$wire] = $index;
            $this->stream->push(new ThinkingStartEvent($index, $this->builder->snapshot()));
        } elseif ($type === 'model_output') {
            $index = $this->builder->startText($wire);
            $this->blocks[$wire] = $index;
            $this->stream->push(new TextStartEvent($index, $this->builder->snapshot()));
        } elseif ($type === 'function_call') {
            $index = $this->builder->startToolCall($wire, (string) ($step['id'] ?? ''), (string) ($step['name'] ?? ''));
            $this->blocks[$wire] = $index;
            $this->stream->push(new ToolCallStartEvent($index, $this->builder->snapshot()));
        }
        // "Server-side tool steps (code execution, URL context, search) are not sent and not shown yet."
    }

    /** @param array<string, mixed> $delta */
    private function delta(int $wire, array $delta): void
    {
        $index = $this->blocks[$wire] ?? null;

        if ($index === null) {
            return;
        }

        $kind = $this->builder->typeOf($index);
        $type = $delta['type'] ?? null;

        if ($type === 'text' && $kind === 'text') {
            $text = (string) ($delta['text'] ?? '');
            $this->builder->append($index, 'text', $text);
            $this->stream->push(new TextDeltaEvent($index, $text, $this->builder->snapshot()));
        } elseif ($type === 'thought_summary' && $kind === 'thinking') {
            $text = ($delta['content']['type'] ?? null) === 'text' ? (string) ($delta['content']['text'] ?? '') : '';

            if ($text === '') {
                return;
            }

            $this->builder->append($index, 'text', $text);
            $this->stream->push(new ThinkingDeltaEvent($index, $text, $this->builder->snapshot()));
        } elseif ($type === 'thought_signature' && $kind === 'thinking') {
            $this->builder->setSignature($index, $this->builder->signatureOf($index) . (string) ($delta['signature'] ?? ''));
        } elseif ($type === 'arguments_delta' && $kind === 'toolCall') {
            $arguments = (string) ($delta['arguments'] ?? '');

            if ($arguments === '') {
                return;
            }

            $this->builder->append($index, 'json', $arguments);
            $this->stream->push(new ToolCallDeltaEvent($index, $arguments, $this->builder->snapshot()));
        }
    }

    private function stop(int $wire): void
    {
        $index = $this->blocks[$wire] ?? null;

        if ($index === null) {
            return;
        }

        unset($this->blocks[$wire]);

        match ($this->builder->typeOf($index)) {
            'text' => $this->stream->push(new TextEndEvent($index, $this->builder->textOf($index), $this->builder->snapshot())),
            'thinking' => $this->stream->push(new ThinkingEndEvent($index, $this->builder->textOf($index), $this->builder->snapshot())),
            'toolCall' => (function () use ($index): void {
                $this->builder->finishToolCall($index);
                $this->stream->push(new ToolCallEndEvent($index, $this->builder->toolCallOf($index), $this->builder->snapshot()));
            })(),
            default => null,
        };
    }

    /** @param array<string, mixed> $usage */
    private function setUsage(array $usage): void
    {
        $int = static fn (string $key): int => is_int($usage[$key] ?? null) ? $usage[$key] : 0;
        $cached = $int('total_cached_tokens');
        $thought = $int('total_thought_tokens');

        $this->builder->setUsage(new Usage(
            $int('total_input_tokens') - $cached,
            $int('total_output_tokens') + $thought,
            $cached,
            0,
            $int('total_tokens'),
            reasoning: $thought,
        ));
    }
}
