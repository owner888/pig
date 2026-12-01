<?php

declare(strict_types=1);

namespace Pig\Agent;

use Closure;
use Pig\Ai\AssistantMessage;
use Pig\Ai\AssistantMessageEvent;
use Pig\Ai\ClientAttribution;
use Pig\Ai\ClientIdentity;
use Pig\Ai\Context;
use Pig\Ai\DoneEvent;
use Pig\Ai\ErrorEvent;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StartEvent;
use Pig\Ai\StopReason;
use Pig\Ai\Stream;
use Pig\Ai\SystemMessage;
use Pig\Ai\TextContent;
use Pig\Ai\TextDeltaEvent;
use Pig\Ai\TextEndEvent;
use Pig\Ai\TextStartEvent;
use Pig\Ai\ThinkingDeltaEvent;
use Pig\Ai\ThinkingEndEvent;
use Pig\Ai\ThinkingStartEvent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolCallDeltaEvent;
use Pig\Ai\ToolCallEndEvent;
use Pig\Ai\ToolCallStartEvent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Utils\EventStream;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Throwable;

/**
 * The loop: ask the model, run what it asks for, ask again.
 *
 * Two loops, actually. The inner one keeps going while the model wants tools or the user
 * has steered; the outer one restarts it when a follow-up message arrives after the agent
 * would have stopped. Everything above works in whatever messages the app keeps, and the
 * only place that becomes LLM messages is `streamAssistantResponse()`.
 *
 * Ported from upstream's agent-loop.ts — the file behind the "418 lines" of pi.
 */
final class AgentLoop
{
    /**
     * Upstream's `DEFAULT_AGENT_IDENTITY`: "Request identity of agent loops: pi-ai's defaults with
     * provider attribution to pi" — to pig here. `AgentLoopConfig::$identity` overrides it field by field.
     */
    public static function defaultIdentity(): ClientIdentity
    {
        return new ClientIdentity(attribution: ClientAttribution::pig());
    }

    /**
     * Start a run with new prompts, which are added to the context and announced.
     *
     * Upstream's `runAgentLoop()`: the prompts first go through `declareToolChanges()`, so a tool
     * set that differs from what the transcript declares is announced with them.
     *
     * @param list<mixed>                                     $prompts
     * @param Closure(mixed, \Pig\Ai\TranscriptContext, SimpleStreamOptions): mixed|null $streamFn a
     *        stand-in for the provider — a proxy backend, or a script in a test
     * @param (Closure(AgentEvent): void)|null $emit called with each event, in this loop's fiber,
     *        before the loop goes on — upstream's awaited `emit`. See `emitter()`.
     * @return EventStream<AgentEvent, list<mixed>>
     */
    public static function start(
        array $prompts,
        AgentContext $context,
        AgentLoopConfig $config,
        ?AbortSignal $signal = null,
        ?Closure $streamFn = null,
        ?Closure $emit = null,
    ): EventStream {
        $stream = self::newStream();
        $emit = self::emitter($stream, $emit);
        $initialMessages = self::declareToolChanges($context, $prompts);
        $newMessages = $initialMessages;
        $current = new AgentContext(
            [...$context->messages, ...$initialMessages],
            $context->tools,
        );

        // The try/catch is the whole reason `fail()` exists: this body runs in a fiber of its
        // own, so a throw here — a provider that cannot resolve a hostname, a missing key —
        // does not reach the `foreach` in `Agent`, and the stream would simply never close.
        Async::spawn(static function () use ($initialMessages, $current, &$newMessages, $config, $signal, $stream, $streamFn, $emit): void {
            try {
                $emit(new AgentStartEvent());
                $emit(new TurnStartEvent());

                foreach ($initialMessages as $prompt) {
                    $emit(new MessageStartEvent($prompt));
                    $emit(new MessageEndEvent($prompt));
                }

                self::run($current, $newMessages, $config, $signal, $emit, $streamFn);
                $stream->end($newMessages);
            } catch (Throwable $error) {
                $stream->fail($error);
            }
        });

        return $stream;
    }

    /**
     * Carry on from the context as it stands, adding nothing. Used to retry.
     *
     * The last message must become a user or toolResult message through `convertToLlm`,
     * or the provider rejects the request. Only the assistant case can be caught here,
     * since convertToLlm runs once per turn and not before this.
     *
     * @param (Closure(AgentEvent): void)|null $emit as for `start()`
     * @return EventStream<AgentEvent, list<mixed>>
     */
    public static function continue(
        AgentContext $context,
        AgentLoopConfig $config,
        ?AbortSignal $signal = null,
        ?Closure $streamFn = null,
        ?Closure $emit = null,
    ): EventStream {
        if ($context->messages === []) {
            throw new AgentError('Cannot continue: no messages in context');
        }

        if ($context->messages[count($context->messages) - 1] instanceof AssistantMessage) {
            throw new AgentError('Cannot continue from an assistant message');
        }

        $stream = self::newStream();
        $emit = self::emitter($stream, $emit);
        $newMessages = [];
        $current = new AgentContext($context->messages, $context->tools);

        Async::spawn(static function () use ($current, &$newMessages, $config, $signal, $stream, $streamFn, $emit): void {
            try {
                $emit(new AgentStartEvent());
                $emit(new TurnStartEvent());

                self::run($current, $newMessages, $config, $signal, $emit, $streamFn);
                $stream->end($newMessages);
            } catch (Throwable $error) {
                $stream->fail($error);
            }
        });

        return $stream;
    }

    /**
     * Carry on a run a stopped process left inside a turn: answer the last assistant message's
     * tool calls that have no result yet, then go on as the turn would have.
     *
     * pig's own, from pi-durable's tool recovery. Tools run one after another and each result is
     * written when it ends, so of the calls without a result only the first can have been running
     * when the process stopped; it is run again if its tool is `ToolReplay::Safe`, and otherwise
     * answered with pi-durable's `Tool <name> was interrupted and may have partially run` as an
     * error, for the model to decide about — after `$soFar`, what it had printed, when the host kept
     * that. The calls after it never started and run as they would have. Their tools are the context's — wrapped by whatever wraps them, hooks included, because
     * what a hook decided the first time was never written down.
     *
     * @param Closure(mixed, \Pig\Ai\TranscriptContext, SimpleStreamOptions): mixed|null $streamFn
     * @param (Closure(AgentEvent): void)|null $emit
     * @return EventStream<AgentEvent, list<mixed>>
     */
    public static function resume(
        AgentContext $context,
        AgentLoopConfig $config,
        ?AbortSignal $signal = null,
        ?Closure $streamFn = null,
        ?Closure $emit = null,
        ?AgentToolResult $soFar = null,
    ): EventStream {
        $unanswered = self::unansweredToolCalls($context->messages);

        if ($unanswered === null) {
            throw new AgentError('Cannot resume: no tool calls are waiting for a result');
        }

        [$message, $toolCalls] = $unanswered;
        $stream = self::newStream();
        $emit = self::emitter($stream, $emit);
        $newMessages = [];
        $current = new AgentContext($context->messages, $context->tools);

        Async::spawn(static function () use ($current, &$newMessages, $config, $signal, $stream, $streamFn, $emit, $message, $toolCalls, $soFar): void {
            try {
                $emit(new AgentStartEvent());
                $emit(new TurnStartEvent());

                if ($config->getTools !== null) {
                    $current->tools = ($config->getTools)();
                }

                [$toolResults, $steering] = self::executeToolCalls(
                    $current,
                    $message,
                    $signal,
                    $emit,
                    $config,
                    $toolCalls,
                    interruptedId: $toolCalls[0]->id,
                    soFar: $soFar,
                );

                foreach ($toolResults as $result) {
                    $current->append($result);
                    $newMessages[] = $result;
                }

                $turn = new PrepareNextTurnContext($message, $toolResults, $current, $newMessages);
                $emit(new TurnEndEvent($message, $toolResults));

                self::run($current, $newMessages, $config, $signal, $emit, $streamFn, $turn, $steering);
                $stream->end($newMessages);
            } catch (Throwable $error) {
                $stream->fail($error);
            }
        });

        return $stream;
    }

    /**
     * The last assistant message and those of its tool calls with no result after it, or null when
     * there are none — when the transcript does not end on that message and its results.
     *
     * @param list<mixed> $messages
     * @return array{0: AssistantMessage, 1: non-empty-list<ToolCall>}|null
     */
    public static function unansweredToolCalls(array $messages): ?array
    {
        $answered = [];

        for ($at = count($messages) - 1; $at >= 0; $at--) {
            $message = $messages[$at];

            if ($message instanceof ToolResultMessage) {
                $answered[$message->toolCallId] = true;

                continue;
            }

            if (!$message instanceof AssistantMessage || $message->stopReason->isFailure()) {
                return null;
            }

            $waiting = array_values(array_filter(
                $message->toolCalls(),
                static fn (ToolCall $call): bool => !isset($answered[$call->id]),
            ));

            return $waiting === [] ? null : [$message, $waiting];
        }

        return null;
    }

    /**
     * How the loop hands an event on.
     *
     * Without a listener: pushed onto the stream, for whoever iterates it — and the loop does not
     * wait for them, so it can be several events ahead of its reader.
     *
     * With one — `Agent` passes its own — the listener runs here, in the loop's fiber, and the
     * loop goes on only when it has returned. Upstream's `runAgentLoop(..., emit)`, which awaits
     * every listener. It matters in two places: the queues are read *after* the `turn_end`
     * listeners, so a message queued from one is in this run; and a listener that throws stops
     * the loop where it is, where a reader that had fallen behind left the loop running tools
     * for a run that had already ended. Only the run's end goes onto the stream then, for the
     * result.
     *
     * @param EventStream<AgentEvent, list<mixed>> $stream
     * @param (Closure(AgentEvent): void)|null     $listener
     * @return Closure(AgentEvent): void
     */
    private static function emitter(EventStream $stream, ?Closure $listener): Closure
    {
        if ($listener === null) {
            return static function (AgentEvent $event) use ($stream): void {
                $stream->push($event);
            };
        }

        return static function (AgentEvent $event) use ($stream, $listener): void {
            $listener($event);

            if ($event instanceof AgentEndEvent) {
                $stream->push($event);
            }
        };
    }

    /** @return EventStream<AgentEvent, list<mixed>> */
    private static function newStream(): EventStream
    {
        return new EventStream(
            static fn (AgentEvent $event): bool => $event instanceof AgentEndEvent,
            static fn (AgentEvent $event): array => $event instanceof AgentEndEvent ? $event->messages : [],
        );
    }

    /**
     * @param list<mixed>               $newMessages
     * @param Closure(AgentEvent): void $emit
     * @param list<mixed>|null          $resumedSteering what the resumed turn's tools took off the steering queue
     */
    private static function run(
        AgentContext $context,
        array &$newMessages,
        AgentLoopConfig $config,
        ?AbortSignal $signal,
        Closure $emit,
        ?Closure $streamFn,
        ?PrepareNextTurnContext $resumedTurn = null,
        ?array $resumedSteering = null,
    ): void {
        // A resumed run (`resume()`) has finished a turn already, so what follows is a next turn.
        $firstTurn = $resumedTurn === null;
        // Upstream's `lastCompletedTurn`: what `prepareNextTurn` is told before every turn but the first.
        $lastCompletedTurn = $resumedTurn;
        // Checked before the first call too: the user may have typed while waiting.
        $pending = $resumedSteering ?? self::call($config->getSteeringMessages);

        // Outer: restarts when a follow-up arrives after the agent would have stopped.
        while (true) {
            $hasMoreToolCalls = true;
            $steeringAfterTools = null;

            // Inner: tool calls and steering.
            while ($hasMoreToolCalls || $pending !== []) {
                $prepared = [];

                if ($firstTurn) {
                    $firstTurn = false;
                } else {
                    // Upstream's `prepareNextTurn`: a replacement context, model or thinking level for
                    // the rest of the run, and messages to append before the next request.
                    $update = $lastCompletedTurn !== null && $config->prepareNextTurn !== null
                        ? ($config->prepareNextTurn)($lastCompletedTurn)
                        : null;

                    if ($update !== null) {
                        $context = $update->context ?? $context;
                        $prepared = $update->messages ?? [];

                        if ($update->model !== null || $update->thinkingLevel !== null) {
                            $config = $config->withModel(
                                $update->model ?? $config->model,
                                $update->thinkingLevel !== null ? $update->thinkingLevel->toReasoning() : $config->reasoning,
                            );
                        }
                    }

                    $emit(new TurnStartEvent());
                }

                if ($config->getTools !== null) {
                    $context->tools = ($config->getTools)();
                }

                // "Process prepared and queued messages before the next assistant response", with the
                // tool loadout declared first (`declareToolChanges()`).
                foreach (self::declareToolChanges($context, [...$prepared, ...$pending]) as $message) {
                    $emit(new MessageStartEvent($message));
                    $emit(new MessageEndEvent($message));
                    $context->append($message);
                    $newMessages[] = $message;
                }

                $pending = [];

                // Upstream's `prepareRequest`: asked immediately before every request, the first
                // included, once the pending messages are in. What it answers replaces the context,
                // model and thinking level for this request and the rest of the run.
                $update = $config->prepareRequest !== null
                    ? ($config->prepareRequest)(
                        new PrepareRequestContext($context, $config->model, ThinkingLevel::fromReasoning($config->reasoning)),
                        $signal,
                    )
                    : null;

                if ($update !== null) {
                    $context = $update->context ?? $context;

                    if ($update->model !== null || $update->thinkingLevel !== null) {
                        $config = $config->withModel(
                            $update->model ?? $config->model,
                            $update->thinkingLevel !== null ? $update->thinkingLevel->toReasoning() : $config->reasoning,
                        );
                    }
                }

                $message = self::streamAssistantResponse($context, $config, $signal, $emit, $streamFn);
                $newMessages[] = $message;

                // Upstream ends the run here on `error` and `aborted` only. A `deferred` turn goes on
                // like a `stop`: it has no tool calls, so the run ends after its `turn_end`.
                if ($message->stopReason->isFailure()) {
                    $emit(new TurnEndEvent($message, []));
                    $emit(new AgentEndEvent($newMessages));

                    return;
                }

                $toolCalls = $message->toolCalls();
                $hasMoreToolCalls = $toolCalls !== [];
                $toolResults = [];

                if ($hasMoreToolCalls) {
                    // Upstream's: "A "length" stop means the output was cut off by the token limit, so
                    // every tool call in the message may carry truncated arguments. Fail them all
                    // instead of executing potentially borked calls."
                    [$toolResults, $steeringAfterTools, $terminate] = $message->stopReason === StopReason::Length
                        ? [self::failToolCallsFromTruncatedMessage($toolCalls, $emit), null, false]
                        : self::executeToolCalls(
                            $context,
                            $message,
                            $signal,
                            $emit,
                            $config,
                        );

                    foreach ($toolResults as $result) {
                        $context->append($result);
                        $newMessages[] = $result;
                    }

                    $hasMoreToolCalls = !$terminate;
                }

                $lastCompletedTurn = new PrepareNextTurnContext($message, $toolResults, $context, $newMessages);
                $emit(new TurnEndEvent($message, $toolResults));

                if ($steeringAfterTools !== null && $steeringAfterTools !== []) {
                    $pending = $steeringAfterTools;
                    $steeringAfterTools = null;

                    continue;
                }

                $pending = self::call($config->getSteeringMessages);
            }

            $followUp = self::call($config->getFollowUpMessages);

            if ($followUp === []) {
                break;
            }

            $pending = $followUp;
        }

        $emit(new AgentEndEvent($newMessages));
    }

    /**
     * Declare tool loadout changes to the model — upstream's `declareToolChanges()`.
     *
     * "`context.tools` is what the runtime can execute; the transcript's system messages declare
     * what the model may call. Before each request the difference becomes `toolsAdded` and
     * `toolsRemoved` on a system message. When a pending system message exists, its tool fields
     * are treated as intent and replaced with the delta between the committed transcript and
     * the executable set, so replay always yields exactly `context.tools`. Otherwise a new
     * system message is inserted before the first non-system pending message."
     *
     * @param list<mixed> $pendingMessages
     * @return list<mixed>
     */
    private static function declareToolChanges(AgentContext $context, array $pendingMessages): array
    {
        $systemIndex = -1;

        for ($i = count($pendingMessages) - 1; $i >= 0; $i--) {
            if ($pendingMessages[$i] instanceof SystemMessage) {
                $systemIndex = $i;

                break;
            }
        }

        $pending = $systemIndex >= 0 ? $pendingMessages[$systemIndex] : null;
        $baseline = $pendingMessages;

        if ($pending instanceof SystemMessage) {
            $baseline[$systemIndex] = self::withToolChanges($pending, [], []);
        }

        $changes = Transcript::getToolStateChanges(
            Transcript::getCurrentTools([...$context->messages, ...$baseline]),
            array_map(static fn (AgentTool $tool): \Pig\Ai\Tool => Transcript::toToolDeclaration($tool->definition()), $context->tools),
        );
        $unchanged = $changes['toolsAdded'] === [] && $changes['toolsRemoved'] === [];

        if ($pending instanceof SystemMessage) {
            // "Keep the caller's message object when it already declares no tool changes."
            if ($unchanged && ($pending->toolsAdded ?? []) === [] && ($pending->toolsRemoved ?? []) === []) {
                return $pendingMessages;
            }

            $baseline[$systemIndex] = self::withToolChanges($pending, $changes['toolsAdded'], $changes['toolsRemoved']);

            return $baseline;
        }

        if ($unchanged) {
            return $pendingMessages;
        }

        $update = self::withToolChanges(new SystemMessage(''), $changes['toolsAdded'], $changes['toolsRemoved']);
        $index = count($pendingMessages);

        foreach ($pendingMessages as $i => $message) {
            if (!$message instanceof SystemMessage) {
                $index = $i;

                break;
            }
        }

        return [...array_slice($pendingMessages, 0, $index), $update, ...array_slice($pendingMessages, $index)];
    }

    /**
     * Copy a system message with its tool fields replaced; empty lists omit the field. Upstream's
     * `withToolChanges()`.
     *
     * @param list<\Pig\Ai\Tool>          $toolsAdded
     * @param list<\Pig\Ai\ToolReference> $toolsRemoved
     */
    private static function withToolChanges(SystemMessage $message, array $toolsAdded, array $toolsRemoved): SystemMessage
    {
        return new SystemMessage(
            $message->content,
            $message->sections,
            $toolsAdded !== [] ? $toolsAdded : null,
            $toolsRemoved !== [] ? $toolsRemoved : null,
            $message->timestamp,
        );
    }

    /**
     * Ask the model, streaming the answer out as it arrives.
     *
     * The one place the app's messages become LLM messages.
     *
     * @param Closure(AgentEvent): void $emit
     */
    private static function streamAssistantResponse(
        AgentContext $context,
        AgentLoopConfig $config,
        ?AbortSignal $signal,
        Closure $emit,
        ?Closure $streamFn,
    ): AssistantMessage {
        $messages = $context->messages;

        if ($config->transformContext !== null) {
            $messages = ($config->transformContext)($messages, $signal);
        }

        // Upstream's `normalizeContext({ messages: llmMessages })`: the transcript's system messages
        // carry the prompt and the tool declarations, so there is nothing beside the messages to fold.
        $llmContext = Transcript::normalizeContext(new Context(array_values(($config->convertToLlm)($messages))));

        // Resolved now rather than at setup: a token can expire during a long tool phase.
        $apiKey = $config->getApiKey !== null
            ? ($config->getApiKey)($config->model->provider) ?? $config->apiKey
            : $config->apiKey;

        // Upstream's `streamFunction(config.model, llmContext, {...config, apiKey, signal})`: the
        // request-level fields of the config travel with every request.
        $options = new SimpleStreamOptions(
            $config->temperature,
            $config->maxTokens,
            $signal,
            $apiKey,
            $config->reasoning,
            sessionId: $config->sessionId,
            maxRetryDelayMs: $config->maxRetryDelayMs,
            onPayload: $config->onPayload,
            onResponse: $config->onResponse,
            onProviderStreamEvent: $config->onProviderStreamEvent,
            identity: ClientIdentity::merge(self::defaultIdentity(), $config->identity),
        );

        $response = $streamFn !== null
            ? $streamFn($config->model, $llmContext, $options)
            : Stream::simple($config->model, $llmContext, $options);

        $added = false;

        foreach ($response as $event) {
            if ($event instanceof StartEvent) {
                $context->append($event->partial);
                $added = true;
                $emit(new MessageStartEvent($event->partial));

                continue;
            }

            if ($event instanceof DoneEvent || $event instanceof ErrorEvent) {
                // Upstream stamps the level the loop asked for on every response it streams, which
                // is how a virtual model's router is told what the previous response was asked with.
                $final = $response->result()->await()->withThinkingLevel(ThinkingLevel::fromReasoning($config->reasoning)->value);

                if ($added) {
                    $context->messages[count($context->messages) - 1] = $final;
                } else {
                    $context->append($final);
                    $emit(new MessageStartEvent($final));
                }

                $emit(new MessageEndEvent($final));

                return $final;
            }

            $partial = self::partialOf($event);

            if ($partial !== null && $added) {
                $context->messages[count($context->messages) - 1] = $partial;
                $emit(new MessageUpdateEvent($partial, $event));
            }
        }

        return $response->result()->await()->withThinkingLevel(ThinkingLevel::fromReasoning($config->reasoning)->value);
    }

    /**
     * The message so far, for the events that carry one.
     *
     * Spelled out rather than inferred: pig/ai has no marker for "streaming event", and a
     * silent null here would drop updates instead of failing.
     */
    private static function partialOf(AssistantMessageEvent $event): ?AssistantMessage
    {
        return match (true) {
            $event instanceof TextStartEvent,
            $event instanceof TextDeltaEvent,
            $event instanceof TextEndEvent,
            $event instanceof ThinkingStartEvent,
            $event instanceof ThinkingDeltaEvent,
            $event instanceof ThinkingEndEvent,
            $event instanceof ToolCallStartEvent,
            $event instanceof ToolCallDeltaEvent,
            $event instanceof ToolCallEndEvent => $event->partial,
            default => null,
        };
    }

    /**
     * Run the tools the assistant asked for, in order.
     *
     * A steering message between tools stops the rest: the remaining calls still get a
     * result, saying they were skipped, because a tool_use with no tool_result is a
     * malformed conversation that the provider will reject on the next turn.
     *
     * @param Closure(AgentEvent): void $emit
     * @param list<ToolCall>|null       $toolCalls     the message's calls when null; `resume()` passes those without a result
     * @param string|null               $interruptedId `resume()`'s call that may have half run, run again only if its tool is `Safe`
     * @param AgentToolResult|null      $soFar         what that call had printed, put ahead of the `interrupted` notice
     * @return array{0: list<ToolResultMessage>, 1: list<mixed>|null, 2: bool}
     */
    private static function executeToolCalls(
        AgentContext $context,
        AssistantMessage $message,
        ?AbortSignal $signal,
        Closure $emit,
        AgentLoopConfig $config,
        ?array $toolCalls = null,
        ?string $interruptedId = null,
        ?AgentToolResult $soFar = null,
    ): array {
        $toolCalls ??= $message->toolCalls();
        $results = [];
        $steering = null;
        $allTerminated = $toolCalls !== [];

        foreach ($toolCalls as $index => $toolCall) {
            $emit(new ToolExecutionStartEvent($toolCall->id, $toolCall->name, $toolCall->arguments));

            $isError = false;
            // Upstream's `executePreparedToolCall()` times `execute()` alone: a call that never ran
            // (not found, invalid arguments, a half-run one not replayed) has no duration.
            $startedAt = null;
            $durationMs = null;
            $tool = $context->toolNamed($toolCall->name);

            try {
                // Upstream #9986: once aborted, the rest of the batch is answered without looking up
                // the tool or running it — and so without the extension guards an extension wraps
                // around `execute()`, which would ask permission for a call that will not run.
                if ($signal?->aborted() === true) {
                    $result = new AgentToolResult([new TextContent('Operation aborted')]);
                    $isError = true;
                // `resume()`'s call that may have been running when the process stopped: not run again
                // unless its tool says so, and answered with what it had printed and that it stopped.
                } elseif ($toolCall->id === $interruptedId && ($tool === null || ToolReplay::of($tool) !== ToolReplay::Safe)) {
                    $result = new AgentToolResult([
                        ...($soFar->content ?? []),
                        new TextContent("Tool {$toolCall->name} was interrupted and may have partially run"),
                    ], $soFar?->details);
                    $isError = true;
                } else {
                    if ($tool === null) {
                        throw new AgentError("Tool {$toolCall->name} not found");
                    }

                    $arguments = ToolArguments::validate($tool->definition(), ToolArguments::prepare($tool, $toolCall));

                    $startedAt = hrtime(true);
                    $result = $tool->execute(
                        $toolCall->id,
                        $arguments,
                        $signal,
                        static function (AgentToolResult $partial) use ($emit, $toolCall): void {
                            $emit(new ToolExecutionUpdateEvent(
                                $toolCall->id,
                                $toolCall->name,
                                $toolCall->arguments,
                                $partial,
                            ));
                        },
                    );
                    $durationMs = self::elapsedMs($startedAt);
                }
            } catch (Throwable $error) {
                $durationMs = $startedAt === null ? null : self::elapsedMs($startedAt);
                // A failing tool is something the model can read and work around, not
                // something that ends the run. An `AgentError` may carry what the UI should
                // still be shown of the failure.
                $result = $error instanceof AgentError
                    ? new AgentToolResult([new TextContent($error->getMessage())], $error->details, $error->usage, $error->structuredContent)
                    : new AgentToolResult([new TextContent($error->getMessage())]);
                $isError = true;
            }

            if ($result->terminate !== true) {
                $allTerminated = false;
            }

            $emit(new ToolExecutionEndEvent($toolCall->id, $toolCall->name, $result, $isError, $durationMs));

            $results[] = self::toolResult($toolCall, $result, $isError, $emit, durationMs: $durationMs, nestedCallsOf: $config->nestedCallsOf);

            if ($config->getSteeringMessages === null) {
                continue;
            }

            $queued = self::call($config->getSteeringMessages);

            if ($queued === []) {
                continue;
            }

            $steering = $queued;

            foreach (array_slice($toolCalls, $index + 1) as $skipped) {
                $allTerminated = false;
                $results[] = self::toolResult(
                    $skipped,
                    new AgentToolResult([new TextContent('Skipped due to queued user message.')]),
                    true,
                    $emit,
                    announce: true,
                );
            }

            break;
        }

        return [$results, $steering, $allTerminated];
    }

    /**
     * Upstream's `failToolCallsFromTruncatedMessage()`: "Streamed tool-call arguments are finalized
     * with a best-effort JSON salvage parser, so a truncated message can yield tool calls whose
     * arguments parse and validate but are silently incomplete. None of them are safe to execute;
     * report each as an error so the model can re-issue them."
     *
     * @param list<ToolCall>            $toolCalls
     * @param Closure(AgentEvent): void $emit
     * @return list<ToolResultMessage>
     */
    private static function failToolCallsFromTruncatedMessage(array $toolCalls, Closure $emit): array
    {
        return array_map(static fn (ToolCall $toolCall): ToolResultMessage => self::toolResult(
            $toolCall,
            new AgentToolResult([new TextContent(
                "Tool call \"{$toolCall->name}\" was not executed: the response hit the output token limit, so its arguments may be truncated. Re-issue the tool call with complete arguments.",
            )]),
            true,
            $emit,
            announce: true,
        ), $toolCalls);
    }

    /**
     * @param Closure(AgentEvent): void $emit
     * @param (Closure(string): ?array{calls: ?\Pig\Ai\NestedToolCalls, usage: ?\Pig\Ai\Usage})|null $nestedCallsOf
     *        `AgentLoopConfig::$nestedCallsOf`; only a call that ran can have made nested calls
     */
    private static function toolResult(
        ToolCall $toolCall,
        AgentToolResult $result,
        bool $isError,
        Closure $emit,
        bool $announce = false,
        ?int $durationMs = null,
        ?Closure $nestedCallsOf = null,
    ): ToolResultMessage {
        if ($announce) {
            // A skipped call never ran, so its start and end are reported here instead.
            $emit(new ToolExecutionStartEvent($toolCall->id, $toolCall->name, $toolCall->arguments));
            $emit(new ToolExecutionEndEvent($toolCall->id, $toolCall->name, $result, true));
        }

        // Upstream's `message_start` handler in the session: the record of the calls the tool made
        // goes on its result as `nestedCalls`, and what those calls spent is added to its `usage` —
        // the nested results themselves are not persisted, so this is where their bill survives.
        $nested = $nestedCallsOf === null ? null : $nestedCallsOf($toolCall->id);
        $usage = $result->usage;
        if ($nested !== null && $nested['usage'] !== null) {
            $usage = $usage === null ? $nested['usage'] : $usage->plus($nested['usage']);
        }

        $message = new ToolResultMessage(
            $toolCall->id,
            $toolCall->name,
            $result->content,
            $isError,
            $result->details,
            usage: $usage,
            durationMs: $durationMs,
            nestedCalls: $nested['calls'] ?? null,
        );

        $emit(new MessageStartEvent($message));
        $emit(new MessageEndEvent($message));

        return $message;
    }

    /** Whole milliseconds since an `hrtime(true)` reading — upstream's `Math.round(performance.now() - startedAt)`. */
    public static function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1e6);
    }

    /** @return list<mixed> */
    private static function call(?Closure $source): array
    {
        if ($source === null) {
            return [];
        }

        $messages = $source();

        return is_array($messages) ? array_values($messages) : [];
    }
}
