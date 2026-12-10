<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\AssistantMessage;
use Pig\Ai\ClientIdentity;
use Pig\Ai\DoneEvent;
use Pig\Ai\ErrorEvent;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\Http\SseParser;
use Pig\Ai\ImageContent;
use Pig\Ai\Model;
use Pig\Ai\ProviderError;
use Pig\Ai\StartEvent;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Ai\Utils\ConstrainedSampling;
use Pig\Ai\Utils\ProviderHeaders;
use Pig\Ai\Utils\ProviderHttpError;
use Pig\Ai\Utils\ProviderRetry;
use Pig\Ai\Utils\Text;
use Pig\Ai\Utils\Transcript;
use Pig\Ai\Utils\Utf8;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Throwable;

/**
 * Google Interactions API on the Google AI Ultra plan — upstream's `api/google-interactions.ts`
 * (1.9.0): `POST <baseUrl>/interactions:createPerUserQuota`, with the plan's OAuth access token as
 * a bearer token.
 *
 * "Stateless use only: every request sends `store: false` and the full conversation as typed steps
 * (`user_input`, `thought`, `function_call`, `function_result`, `model_output`). The response is an
 * SSE stream of step events (`step.start`, `step.delta`, `step.stop`) closed by
 * `interaction.completed`."
 */
final class GoogleInteractions
{
    /** "Signature value Google documents for replaying function calls the model did not sign." */
    public const string SKIP_THOUGHT_SIGNATURE = 'skip_thought_signature_validator';

    public function __construct(private readonly HttpTransport $http = new HttpClient())
    {
    }

    /** Returns at once; the response fills in as it arrives. */
    public function stream(Model $model, TranscriptContext $context, ?GoogleInteractionsOptions $options = null): AssistantMessageEventStream
    {
        $stream = new AssistantMessageEventStream();

        Async::spawn(function () use ($stream, $model, $context, $options): void {
            $this->run($stream, $model, $context, $options);
        });

        return $stream;
    }

    private function run(AssistantMessageEventStream $stream, Model $model, TranscriptContext $context, ?GoogleInteractionsOptions $options): void
    {
        $builder = new AssistantMessageBuilder($model);
        $builder->setStopReason(StopReason::Pending);
        $signal = $options?->signal;

        try {
            $token = $options?->apiKey;

            if ($token === null || $token === '') {
                throw new ProviderError("No credentials for provider: {$model->provider}");
            }

            $url = rtrim($model->baseUrl, '/') . '/interactions:createPerUserQuota';
            $payload = self::buildRequest($model, $context, $options);
            $next = $options?->onPayload !== null ? ($options->onPayload)($payload, $model) : null;

            if ($next !== null) {
                $payload = $next;
            }

            // Upstream's `providerHeadersToRecord(getIdentityHeaders(...), {accept, content-type},
            // options.headers)`; the token is what the provider's auth puts in `options.headers`.
            $headers = [
                ...(ProviderHeaders::providerHeadersToRecord(
                    ClientIdentity::headers($model, $options?->identity),
                    ['accept' => 'text/event-stream', 'content-type' => 'application/json'],
                    $options?->headers,
                ) ?? []),
                'Authorization' => "Bearer {$token}",
            ];
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $response = ProviderRetry::retryProviderRequest(
                fn (): Response => $this->send(new Request('POST', $url, $headers, $body), $model, $options),
                $options?->maxRetries,
                $options?->maxRetryDelayMs,
                $signal,
            );

            $stream->push(new StartEvent($builder->snapshot()));
            $converter = new GoogleInteractionsSteps($model, $builder, $stream);

            foreach (self::events($response->body) as $event) {
                if ($options?->onProviderStreamEvent !== null) {
                    ($options->onProviderStreamEvent)($event, $model);
                }

                $converter->handle($event);

                if ($converter->status !== null) {
                    break;
                }
            }

            if ($signal?->aborted() ?? false) {
                throw new ProviderError('Request was aborted');
            }

            // "A stream that closes before interaction.completed is an interrupted turn, not a short answer."
            if ($converter->status === null) {
                throw new ProviderError('Google stream ended before interaction.completed');
            }

            $builder->setRawStopReason($converter->status);
            $reason = self::mapStatus($converter->status);

            if ($reason === StopReason::Error) {
                throw new ProviderError("Interaction ended with status {$converter->status}");
            }

            $builder->setStopReason($reason);
            $message = $builder->snapshot();
            $stream->push(new DoneEvent($message->stopReason, $message));
            $stream->end();
        } catch (Throwable $error) {
            $builder->fail(SdkRequest::errorMessage($error), $signal?->aborted() ?? false);
            $failed = $builder->snapshot();
            $stream->push(new ErrorEvent($failed->stopReason, $failed));
            $stream->end();
        }
    }

    /**
     * One attempt. A response that is not ok is classified (`GoogleInteractionsErrors`): a final one
     * — the monthly allowance, a model the plan does not include — is thrown so the shared retry
     * rules leave it alone, the rest as a `ProviderHttpError` they may retry.
     */
    private function send(Request $request, Model $model, ?GoogleInteractionsOptions $options): Response
    {
        // "`timeoutMs` covers only the wait for the response headers, as in the other APIs: turns can
        // stream for many minutes, and stalls in the body are left to the HTTP client's idle
        // timeout. The caller's signal stays attached so an abort still stops the stream."
        $signal = $options?->signal;
        $timeoutMs = $options?->timeoutMs;
        $timer = null;
        $listener = null;
        $timedOut = false;

        if ($timeoutMs !== null && $timeoutMs > 0) {
            $combined = new AbortController();
            $timer = Loop::get()->delay($timeoutMs / 1000, static function () use ($combined, &$timedOut, $timeoutMs): void {
                $timedOut = true;
                $combined->abort("Google response headers timed out after {$timeoutMs}ms");
            });
            $listener = $signal?->onAbort(static fn (string $reason) => $combined->abort($reason));
            $signal = $combined->signal;
        }

        try {
            $response = $this->http->send($request, $signal);
        } catch (Throwable $error) {
            if ($timedOut && !($options?->signal?->aborted() ?? false)) {
                throw new ProviderError("Google response headers timed out after {$timeoutMs}ms", previous: $error);
            }

            throw $error;
        } finally {
            if ($timer !== null) {
                Loop::get()->cancel($timer);
            }

            if ($listener !== null) {
                $options?->signal?->removeListener($listener);
            }
        }

        if ($options?->onResponse !== null) {
            ($options->onResponse)(['status' => $response->status, 'headers' => $response->headers], $model);
        }

        if ($response->isSuccessful()) {
            return $response;
        }

        $error = GoogleInteractionsErrors::classify($response->status, $response->headers, $response->body->all(), $model->id);

        throw $error['final']
            ? new ProviderError($error['message'])
            : new ProviderHttpError($error['message'], $response->status, $response->headers);
    }

    /**
     * Upstream's `buildRequest()`.
     *
     * @return array<string, mixed>
     */
    public static function buildRequest(Model $model, TranscriptContext $context, ?GoogleInteractionsOptions $options): array
    {
        $normalized = Transcript::collapseSystemMessages($context);
        $system = Transcript::getInitialSystemMessage($normalized->messages);
        $instruction = $system !== null ? Text::getSystemMessageText($system) : '';
        $tools = Transcript::getCurrentTools($normalized->messages);
        $config = [];

        if ($options?->thinkingLevel !== null) {
            $config['thinking_level'] = $options->thinkingLevel;
            $config['thinking_summaries'] = 'auto';
        }

        if ($options?->maxTokens !== null) {
            $config['max_output_tokens'] = $options->maxTokens;
        }

        if ($tools !== [] && $options?->toolChoice !== null) {
            $config['tool_choice'] = $options->toolChoice;
        }

        return [
            'model' => $model->id,
            'store' => false,
            'stream' => true,
            ...($instruction !== '' ? ['system_instruction' => Utf8::sanitize($instruction)] : []),
            ...($tools !== [] ? ['tools' => array_map(static fn (\Pig\Ai\Tool $tool): array => [
                'type' => 'function',
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => ConstrainedSampling::getJsonSchemaToolParameters($tool, false),
            ], $tools)] : []),
            ...($config !== [] ? ['generation_config' => $config] : []),
            'input' => self::convertMessages($model, $normalized),
        ];
    }

    /**
     * Upstream's `convertMessages()`: the transcript as Interactions steps. "Signed thought steps
     * are kept only for the same model."
     *
     * @return list<array<string, mixed>>
     */
    private static function convertMessages(Model $model, TranscriptContext $context): array
    {
        $messages = TransformMessages::apply(Transcript::withoutInitialSystemMessage($context->messages), $model);
        $steps = [];

        foreach ($messages as $message) {
            if ($message instanceof UserMessage) {
                $content = is_string($message->content)
                    ? [['type' => 'text', 'text' => Utf8::sanitize($message->content)]]
                    : array_map(self::convertContent(...), array_values(array_filter($message->content, static fn (mixed $c): bool => $c instanceof TextContent || $c instanceof ImageContent)));

                if ($content !== []) {
                    $steps[] = ['type' => 'user_input', 'content' => $content];
                }
            } elseif ($message instanceof AssistantMessage) {
                // "transformMessages already dropped thinking and tool-call signatures from other models."
                $signed = false;

                foreach ($message->content as $block) {
                    if ($block instanceof ThinkingContent) {
                        $signed = $signed || ($block->thinkingSignature ?? '') !== '';
                        $steps[] = [
                            'type' => 'thought',
                            ...(($block->thinkingSignature ?? '') !== '' ? ['signature' => $block->thinkingSignature] : []),
                            ...(trim($block->thinking) !== '' ? ['summary' => [['type' => 'text', 'text' => Utf8::sanitize($block->thinking)]]] : []),
                        ];
                    } elseif ($block instanceof TextContent) {
                        if ($block->text === '') {
                            continue;
                        }

                        $text = ['type' => 'text', 'text' => Utf8::sanitize($block->text)];
                        $last = array_key_last($steps);

                        if ($last !== null && $steps[$last]['type'] === 'model_output') {
                            $steps[$last]['content'][] = $text;
                        } else {
                            $steps[] = ['type' => 'model_output', 'content' => [$text]];
                        }
                    } elseif ($block instanceof ToolCall) {
                        // "Gemini rejects function calls of the current turn without a signed thought
                        // step before them, e.g. after switching from another model mid tool loop.
                        // Google's sentinel skips the check."
                        if (!$signed) {
                            $steps[] = ['type' => 'thought', 'signature' => self::SKIP_THOUGHT_SIGNATURE];
                            $signed = true;
                        }

                        $steps[] = ['type' => 'function_call', 'id' => $block->id, 'name' => $block->name, 'arguments' => $block->arguments === [] ? new \stdClass() : $block->arguments];
                    }
                }
            } elseif ($message instanceof ToolResultMessage) {
                $images = array_values(array_filter($message->content, static fn (mixed $c): bool => $c instanceof ImageContent));
                $text = implode("\n", array_map(static fn (TextContent $c): string => $c->text, array_values(array_filter($message->content, static fn (mixed $c): bool => $c instanceof TextContent))));
                $steps[] = [
                    'type' => 'function_result',
                    'call_id' => $message->toolCallId,
                    'name' => $message->toolName,
                    'result' => $images !== []
                        ? [...($text !== '' ? [['type' => 'text', 'text' => Utf8::sanitize($text)]] : []), ...array_map(self::convertContent(...), $images)]
                        : Utf8::sanitize($text),
                    ...($message->isError ? ['is_error' => true] : []),
                ];
            }
        }

        return $steps;
    }

    /** @return array<string, string> */
    private static function convertContent(TextContent|ImageContent $content): array
    {
        return $content instanceof TextContent
            ? ['type' => 'text', 'text' => Utf8::sanitize($content->text)]
            : ['type' => 'image', 'mime_type' => $content->mimeType, 'data' => $content->data];
    }

    private static function mapStatus(string $status): StopReason
    {
        return match ($status) {
            'completed' => StopReason::Stop,
            'requires_action' => StopReason::ToolUse,
            'incomplete' => StopReason::Length,
            default => StopReason::Error,
        };
    }

    /**
     * Upstream's `readSseEvents()`: each event's data decoded. "Google sends `[DONE]` after
     * `interaction.completed`."
     *
     * @param iterable<string> $body
     * @return iterable<array<string, mixed>>
     */
    private static function events(iterable $body): iterable
    {
        $parser = new SseParser();

        foreach ($body as $bytes) {
            foreach ($parser->feed($bytes) as $event) {
                if ($event->data !== '' && $event->data !== '[DONE]') {
                    yield (array) json_decode($event->data, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        }

        foreach ($parser->end() as $event) {
            if ($event->data !== '' && $event->data !== '[DONE]') {
                yield (array) json_decode($event->data, true, 512, JSON_THROW_ON_ERROR);
            }
        }
    }
}
