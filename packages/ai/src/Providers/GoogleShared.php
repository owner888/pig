<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\AssistantMessage;
use Pig\Ai\ImageContent;
use Pig\Ai\Model;
use Pig\Ai\OpenAiCompat;
use Pig\Ai\ProviderError;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\TextDeltaEvent;
use Pig\Ai\TextEndEvent;
use Pig\Ai\TextStartEvent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\ThinkingDeltaEvent;
use Pig\Ai\ThinkingEndEvent;
use Pig\Ai\ThinkingStartEvent;
use Pig\Ai\Timestamp;
use Pig\Ai\Tool;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolCallDeltaEvent;
use Pig\Ai\ToolCallEndEvent;
use Pig\Ai\ToolCallStartEvent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Ai\Utils\ConstrainedSampling;
use Pig\Ai\Utils\Transcript;
use Pig\Ai\Utils\Utf8;
use stdClass;

/**
 * What a Gemini request and a Gemini chunk look like, for the two providers that send them.
 *
 * Upstream's `providers/google-shared.ts`, and it exists here for the reason it exists there:
 * **two providers speak this shape.** `Google` is the public Generative Language API and
 * `Antigravity` is Google Code Assist, which wraps the same request in a project
 * envelope and returns the same chunk one key deeper. pig had only the first, so all of this sat
 * in `Google` as private methods; the second one arriving is what makes upstream's split the
 * right shape here too.
 *
 * What is **not** here is each provider's own business: where it sends, how it authenticates,
 * how it words a failure, and how it assembles the body around these pieces. Upstream shares
 * less than this — it keeps the chunk walk in each provider — but the chunk is the same shape
 * one key deeper, and two walks over it are two things that can come to disagree about what a
 * Gemini answer is.
 */
final class GoogleShared
{
    /** An id Gemini did not give us has to be invented, and be unique in the message. */
    private static int $invented = 0;

    // ---- the request ---------------------------------------------------------------------

    /**
     * The conversation, as Gemini's `contents` — upstream's `convertMessages()`. "Gemini has no
     * mid-conversation system messages; the leading prompt is sent as systemInstruction": the
     * transcript is collapsed and its leading system message left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function contents(Model $model, TranscriptContext $context): array
    {
        $contents = [];
        $conversation = Transcript::withoutInitialSystemMessage(Transcript::collapseSystemMessages($context)->messages);

        // Upstream's local `normalizeToolCallId`: only a model that is sent ids has them made safe.
        $normalizeToolCallId = static fn (string $id): string => self::requiresToolCallId($model->id)
            ? substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $id), 0, 64)
            : $id;

        foreach (TransformMessages::apply($conversation, $model, $normalizeToolCallId) as $message) {
            if ($message instanceof UserMessage) {
                $parts = self::parts($message->content, $model);

                if ($parts !== []) {
                    $contents[] = ['role' => 'user', 'parts' => $parts];
                }

                continue;
            }

            if ($message instanceof AssistantMessage) {
                $parts = self::assistantParts($message, $model);

                if ($parts !== []) {
                    $contents[] = ['role' => 'model', 'parts' => $parts];
                }

                continue;
            }

            if ($message instanceof ToolResultMessage) {
                self::addResult($contents, $message, $model);
            }
        }

        return $contents;
    }

    // ---- thinking --------------------------------------------------------------------------


    /**
     * Upstream's `usesGoogleThinkingLevel()`: whether this model takes Gemini's named
     * `thinkingLevel` rather than a `thinkingBudget` in tokens.
     *
     * Upstream's comment: which levels it supports comes from the model's `thinkingLevelMap`; this
     * only selects the wire format. Gemini 3 Pro and Flash with or without a minor version
     * (`gemini-3-flash-preview`, `gemini-3.1-pro-preview`, `gemini-3.8-flash`), Gemini 4 and later, the two
     * `-latest` aliases, and Gemma 4 in both of its hosted spellings, `gemma-4-*` and `gemma4-*`.
     */
    public static function usesGoogleThinkingLevel(Model $model): bool
    {
        $id = strtolower($model->id);

        return preg_match('/gemini-3(?:\.\d+)?-(?:pro|flash)/', $id) === 1
            // "Match Gemini 4 and later, such as gemini-4-argon (#10890)."
            || (self::geminiMajorVersion($id) ?? 0) >= 4
            || $id === 'gemini-flash-latest'
            || $id === 'gemini-flash-lite-latest'
            || preg_match('/gemma-?4/', $id) === 1;
    }

    /**
     * Upstream's `resolveGoogleThinkingLevel()`: a level, through the model's `thinkingLevelMap`,
     * as one of Google's five — `xhigh` included since Gemini 4 Hydrogen and Neon take `XHIGH`
     * (upstream #12184); it used to be refused before the request. A mapping to anything else is
     * refused by name, as upstream throws.
     */
    public static function resolveGoogleThinkingLevel(Model $model, string $level): string
    {
        $mapped = $model->thinkingLevelMap[$level] ?? null;
        $resolvedLevel = is_string($mapped) ? strtolower($mapped) : $level;

        return match ($resolvedLevel) {
            'minimal', 'low', 'medium', 'high', 'xhigh' => $resolvedLevel,
            default => throw new ProviderError(
                "Unsupported Google thinking level mapping for {$model->provider}/{$model->id}: {$level} -> "
                . (array_key_exists($level, $model->thinkingLevelMap) ? ($mapped ?? 'null') : 'undefined'),
            ),
        };
    }

    /** Upstream's `toGoogleThinkingLevel()`: `minimal` → `MINIMAL`, and so on, `xhigh` → `XHIGH`. */
    public static function toGoogleThinkingLevel(string $level): string
    {
        return strtoupper($level);
    }

    /**
     * Upstream's `getGoogleBudget()`, shared by Gemini and Vertex since upstream #12184 (Vertex's
     * own copy had no Flash-Lite arm): the token budget for a model that takes `thinkingBudget`,
     * from the level the model's map resolved to — the caller's own `thinkingBudgets` first, then
     * the model's published table, else -1 (dynamic: a model with no published ceiling decides,
     * which beats a guess). Budgets stop at `high`, so `xhigh` uses the high budget.
     * https://ai.google.dev/gemini-api/docs/thinking#set-budget
     *
     * @param array<string, int>|null $customBudgets
     */
    public static function getGoogleBudget(Model $model, string $resolvedLevel, ?array $customBudgets = null): int
    {
        $level = $resolvedLevel === 'xhigh' ? 'high' : $resolvedLevel;

        if (isset($customBudgets[$level])) {
            return $customBudgets[$level];
        }

        if (str_contains($model->id, '2.5-pro')) {
            return ['minimal' => 128, 'low' => 2048, 'medium' => 8192, 'high' => 32768][$level];
        }

        // Before `2.5-flash`, which its id also contains: Flash-Lite thinks at least 512.
        if (str_contains($model->id, '2.5-flash-lite')) {
            return ['minimal' => 512, 'low' => 2048, 'medium' => 8192, 'high' => 24576][$level];
        }

        if (str_contains($model->id, '2.5-flash')) {
            return ['minimal' => 128, 'low' => 2048, 'medium' => 8192, 'high' => 24576][$level];
        }

        return -1;
    }

    /**
     * Upstream's `getDisabledGoogleThinkingConfig()`: what "no thinking" is for this model.
     *
     * `thinkingBudget: 0`, unless the model takes a level and has no `off` — Gemini 3.1 Pro answers
     * a zero budget with a 400 ("only works in thinking mode") — in which case it is the level
     * `off` clamps to, upstream's `clampThinkingLevel(model, "off")`: the first level up from `off`
     * that the model has.
     *
     * @return array<string, mixed>
     */
    public static function disabledGoogleThinkingConfig(Model $model): array
    {
        if (!self::usesGoogleThinkingLevel($model)) {
            return ['thinkingBudget' => 0];
        }

        $fallback = self::clampOff($model);

        if ($fallback === 'off') {
            return ['thinkingBudget' => 0];
        }

        return ['thinkingLevel' => self::toGoogleThinkingLevel(self::resolveGoogleThinkingLevel($model, $fallback))];
    }

    /** Upstream's `clampThinkingLevel(model, "off")`, over `getSupportedThinkingLevels()` — `Model`'s. */
    private static function clampOff(Model $model): string
    {
        return $model->clampThinkingLevel('off');
    }

    /**
     * Upstream's `requiresToolCallId()`: the models behind Google's APIs that need a call's `id`
     * on its `functionCall` and `functionResponse` — Claude, gpt-oss, and Gemini 3 and later.
     */
    public static function requiresToolCallId(string $modelId): bool
    {
        $geminiMajorVersion = self::geminiMajorVersion($modelId);

        return str_starts_with($modelId, 'claude-')
            || str_starts_with($modelId, 'gpt-oss-')
            || ($geminiMajorVersion !== null && $geminiMajorVersion >= 3);
    }

    /**
     * Upstream's `getGeminiMajorVersion()`: `gemini-3.8-flash` is 3, `gemini-live-2.5-…` is 2, `claude-…` is null.
     * Unanchored like `usesGoogleThinkingLevel()`: some hosts prefix the id, e.g. `randomprefix-gemini-4-argon` (#12321).
     */
    private static function geminiMajorVersion(string $modelId): ?int
    {
        return preg_match('/gemini(?:-live)?-(\d+)/', strtolower($modelId), $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Upstream's `supportsMultimodalFunctionResponse()`: Gemini 3 and later take a tool result's
     * images inside the `functionResponse`; older Gemini needs them in a user turn of their own.
     * **A model that is not Gemini at all is true** — upstream's choice, read off its code.
     */
    private static function supportsMultimodalFunctionResponse(string $modelId): bool
    {
        $geminiMajorVersion = self::geminiMajorVersion($modelId);

        return $geminiMajorVersion !== null ? $geminiMajorVersion >= 3 : true;
    }

    /**
     * The tools, in the one-element list Gemini wants them in, for the Code Assist path
     * (`pig-antigravity`): the legacy `parameters` schema, meta-declarations stripped — upstream's
     * `convertTools(tools, true)` minus strict sampling, which upstream's surviving callers only
     * ask for on the direct API. The direct API goes through `convertTools()`.
     *
     * @param list<Tool> $tools
     * @return list<array<string, mixed>>
     */
    public static function tools(array $tools): array
    {
        return [['functionDeclarations' => array_map(self::tool(...), $tools)]];
    }

    /**
     * The Code Assist path's tool choice (`pig-antigravity`): the choice upper-cased into a mode.
     *
     * Not upstream's `resolveGoogleFunctionCallingMode()`, which only the direct API uses
     * (`Google::body()`): upstream no longer has a Code Assist provider to compare against, and the
     * one it had used the legacy `parameters` schema — see `tools()`.
     *
     * @return array<string, mixed>
     */
    public static function toolConfig(string $choice): array
    {
        return ['functionCallingConfig' => ['mode' => strtoupper($choice)]];
    }

    /**
     * Upstream's `convertTools(tools, useParameters = false, supportsStrictMode = true)`, literally.
     *
     * By default the schema goes in `parametersJsonSchema`, which takes full JSON Schema
     * (`anyOf`, `$schema` and the rest) as written — except `const`, which Gemini ignores there, so
     * a string or number `const` goes as a one-value `enum` (`rewriteConstAsEnum()`). `$useParameters` sends the legacy
     * OpenAPI 3.0 `parameters` instead, stripped of JSON Schema's meta-declarations — what a Code
     * Assist endpoint translating to Anthropic's `input_schema` needs. A tool that goes strict
     * (`ConstrainedSampling`) is sent in its strict form either way.
     *
     * @param list<Tool> $tools
     * @return list<array<string, mixed>>|null null for no tools, upstream's `undefined`
     */
    public static function convertTools(array $tools, bool $useParameters = false, bool $supportsStrictMode = true): ?array
    {
        if ($tools === []) {
            return null;
        }

        return [[
            'functionDeclarations' => array_map(static function (Tool $tool) use ($useParameters, $supportsStrictMode): array {
                $strict = ConstrainedSampling::resolveJsonSchemaStrictSampling($tool, $supportsStrictMode);
                $parameters = ConstrainedSampling::getJsonSchemaToolParameters($tool, $strict);

                return [
                    'name' => $tool->name,
                    'description' => $tool->description,
                    ...($useParameters
                        ? ['parameters' => self::sanitizeForOpenApi($parameters)]
                        : ['parametersJsonSchema' => self::rewriteConstAsEnum($parameters)]),
                ];
            }, $tools),
        ]];
    }

    /**
     * Upstream's `supportsGoogleStrictToolSampling()`: Gemini 3+ enforces required function
     * parameters in validated tool-calling modes. `compat.supportsStrictMode` overrides the model id
     * detection, e.g. for Gemini models served under ids without the version. A Google row's compat
     * block decodes to `OpenAiCompat` (`ModelJson::compat()`), whose `strictMode` is that key, as
     * `Mistral` reads it.
     */
    public static function supportsGoogleStrictToolSampling(Model $model): bool
    {
        $majorVersion = self::geminiMajorVersion($model->id);

        return ($model->compat instanceof OpenAiCompat ? $model->compat->strictMode : null)
            ?? ($majorVersion !== null && $majorVersion >= 3);
    }

    /** Upstream's `mapToolChoice()`: a tool choice as Gemini's `FunctionCallingConfigMode`; anything unknown is `AUTO`. */
    public static function mapToolChoice(string $choice): string
    {
        return match ($choice) {
            'none' => 'NONE',
            'any' => 'ANY',
            default => 'AUTO',
        };
    }

    /**
     * Upstream's `resolveGoogleFunctionCallingMode()`, literally.
     *
     * `none` and `any` are said as asked. Otherwise a tool that goes strict makes the mode
     * `VALIDATED` — Gemini then holds the call to the schema, required parameters included — and
     * with none, the choice is mapped when there is one and the mode left unsaid when not.
     *
     * @param list<Tool> $tools
     */
    public static function resolveGoogleFunctionCallingMode(array $tools, ?string $toolChoice, bool $supportsStrictMode): ?string
    {
        $useStrictMode = false;

        foreach ($tools as $tool) {
            if (ConstrainedSampling::resolveJsonSchemaStrictSampling($tool, $supportsStrictMode) === true) {
                $useStrictMode = true;

                break;
            }
        }

        if ($toolChoice === 'none' || $toolChoice === 'any') {
            return self::mapToolChoice($toolChoice);
        }

        if ($useStrictMode) {
            return 'VALIDATED';
        }

        // JS truthiness: an empty string is no choice.
        return $toolChoice !== null && $toolChoice !== '' ? self::mapToolChoice($toolChoice) : null;
    }

    /** @return array<string, mixed> */
    public static function systemInstruction(string $prompt): array
    {
        return ['parts' => [['text' => Utf8::sanitize($prompt)]]];
    }

    // ---- the response --------------------------------------------------------------------

    /**
     * One chunk, as a Gemini candidate — the body of upstream's `for await (const chunk of
     * googleStream)` loop in `google-generative-ai.ts`, in its order: the parts, the finish reason,
     * the usage.
     *
     * **An error finish reason does not end the stream here.** Upstream records it and reads on; its
     * check after the loop is what throws `Provider stopped with: <raw reason>` — so the usage on the
     * rest of the body still counts, and a turn Gemini refused is still billed for its input. Both
     * callers (`Google::run()`, Antigravity's) make that check.
     *
     * Code Assist's chunks arrive under a `response` key; **the caller unwraps**, so that this
     * is handed the same thing from both providers rather than having to know which one it is
     * talking for.
     *
     * @param array<string, mixed> $data
     * @param array{0: int, 1: string}|null $open
     * @return array{0: int, 1: string}|null
     */
    public static function onChunk(
        array $data,
        AssistantMessageBuilder $builder,
        AssistantMessageEventStream $stream,
        ?array $open,
    ): ?array {
        $candidate = $data['candidates'][0] ?? [];

        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (is_array($part)) {
                $open = self::onPart($part, $builder, $stream, $open);
            }
        }

        if (is_string($candidate['finishReason'] ?? null)) {
            $builder->setRawStopReason($candidate['finishReason']);

            // Upstream `google-generative-ai.ts`: the reason is mapped first, and only a STOP
            // with a tool call in it becomes `toolUse` — Gemini says STOP for a turn that called
            // a tool and for one that finished. MAX_TOKENS with a call in it stays `length` (the
            // call was cut off), and a MALFORMED_FUNCTION_CALL that still carried a call part
            // stays an error rather than running what Gemini itself said was malformed.
            $reason = self::stopReason($candidate['finishReason']);
            if ($reason === StopReason::Stop && self::hasToolCall($builder->snapshot())) {
                $reason = StopReason::ToolUse;
            }

            $builder->setStopReason($reason);
        }

        if (is_array($data['usageMetadata'] ?? null)) {
            $builder->setUsage(self::usage($data['usageMetadata']));
        }

        // A blocked prompt is a 200 with nothing in it but the reason: no candidate, so no finish
        // reason, and upstream's Gemini path ends such a turn with "ended without a finish reason" —
        // which the retry policy reads as a cut connection and tries again, and again, with the same
        // prompt. pig's own rule, the developer's call: name the refusal, after the usage on the
        // same chunk, so the input Google billed for is still the turn's.
        $blocked = $data['promptFeedback']['blockReason'] ?? null;

        if (is_string($blocked) && $blocked !== '') {
            throw new ProviderError("Gemini refused the prompt: {$blocked}");
        }

        return $open;
    }

    /** @param array{0: int, 1: string}|null $open */
    public static function close(
        AssistantMessageBuilder $builder,
        AssistantMessageEventStream $stream,
        ?array $open,
    ): void {
        if ($open === null) {
            return;
        }

        [$index, $kind] = $open;
        $snapshot = $builder->snapshot();

        $stream->push($kind === 'thinking'
            ? new ThinkingEndEvent($index, $builder->textOf($index), $snapshot)
            : new TextEndEvent($index, $builder->textOf($index), $snapshot));
    }

    /**
     * Gemini has twenty finish reasons and eighteen of them are "no".
     *
     * Safety blocks, recitation, a malformed call, a language it will not answer in —
     * all of them mean the turn produced nothing usable, which is an error however
     * politely it is phrased.
     */
    public static function stopReason(string $reason): StopReason
    {
        return match ($reason) {
            'STOP' => StopReason::Stop,
            // Upstream #12097: the per-request token limit reached before generation completed;
            // pig, like upstream, does not resume with the continuation token.
            'MAX_TOKENS', 'CONTINUATION' => StopReason::Length,
            default => StopReason::Error,
        };
    }

    /** @param array<string, mixed> $usage */
    public static function usage(array $usage): Usage
    {
        // Upstream's arithmetic, from `google-generative-ai.ts`. `promptTokenCount` includes the
        // cached tokens, so they are taken back out: input is what was paid for at the input
        // rate. Thinking is billed as output and reported separately, so it is added in — and
        // kept as the reasoning split too. The total is Google's own `totalTokenCount`, which
        // already counts the cached tokens once inside the prompt.
        $cached = (int) ($usage['cachedContentTokenCount'] ?? 0);
        $thoughts = (int) ($usage['thoughtsTokenCount'] ?? 0);

        return new Usage(
            (int) ($usage['promptTokenCount'] ?? 0) - $cached,
            (int) ($usage['candidatesTokenCount'] ?? 0) + $thoughts,
            $cached,
            0,
            (int) ($usage['totalTokenCount'] ?? 0),
            reasoning: $thoughts,
        );
    }

    // ---- the parts of a chunk ------------------------------------------------------------

    /**
     * @param array<string, mixed> $part
     * @param array{0: int, 1: string}|null $open
     * @return array{0: int, 1: string}|null
     */
    private static function onPart(
        array $part,
        AssistantMessageBuilder $builder,
        AssistantMessageEventStream $stream,
        ?array $open,
    ): ?array {
        // Both fields of one part, text first, which is upstream's order. A `Part` is a one-of by
        // convention rather than by schema, and this used to check for the call first and return —
        // so text sharing a part with a call was dropped.
        $text = $part['text'] ?? null;

        if (is_string($text) && $text !== '') {
            $open = self::onText($part, $text, $builder, $stream, $open);
        }

        if (is_array($part['functionCall'] ?? null)) {
            // A call arrives whole, so the block opens, fills and closes here.
            self::close($builder, $stream, $open);

            return self::wholeCall($part, $builder, $stream);
        }

        return $open;
    }

    /**
     * @param array<string, mixed> $part
     * @param array{0: int, 1: string}|null $open
     * @return array{0: int, 1: string}
     */
    private static function onText(
        array $part,
        string $text,
        AssistantMessageBuilder $builder,
        AssistantMessageEventStream $stream,
        ?array $open,
    ): array {
        // The one field, told apart by a flag. Thinking and answer look identical
        // otherwise, and a block ends where the flag changes.
        $kind = ($part['thought'] ?? false) === true ? 'thinking' : 'text';

        if ($open === null || $open[1] !== $kind) {
            self::close($builder, $stream, $open);
            $index = $kind === 'thinking' ? $builder->startThinking($builder->nextWire()) : $builder->startText($builder->nextWire());
            $stream->push($kind === 'thinking'
                ? new ThinkingStartEvent($index, $builder->snapshot())
                : new TextStartEvent($index, $builder->snapshot()));
            $open = [$index, $kind];
        }

        $builder->append($open[0], 'text', $text);

        // The signature has to go back with the part it came on — a thought's, and a text part's
        // too: Gemini signs answer text as well, and the text block keeps it as its
        // `textSignature`. Upstream's `retainThoughtSignature()`: a later delta without one does
        // not wipe the one an earlier delta brought.
        $signature = $part['thoughtSignature'] ?? null;

        if (is_string($signature) && $signature !== '') {
            $builder->setSignature($open[0], $signature);
        }

        $stream->push($kind === 'thinking'
            ? new ThinkingDeltaEvent($open[0], $text, $builder->snapshot())
            : new TextDeltaEvent($open[0], $text, $builder->snapshot()));

        return $open;
    }

    /** @param array<string, mixed> $part */
    private static function wholeCall(
        array $part,
        AssistantMessageBuilder $builder,
        AssistantMessageEventStream $stream,
    ): ?array {
        $call = $part['functionCall'];
        $name = (string) ($call['name'] ?? '');
        $index = $builder->startToolCall($builder->nextWire(), self::callId($call, $name, $builder), $name);

        $arguments = (string) json_encode($call['args'] ?? new stdClass());
        $builder->append($index, 'json', $arguments);

        if (is_string($part['thoughtSignature'] ?? null)) {
            $builder->setSignature($index, $part['thoughtSignature']);
        }

        $stream->push(new ToolCallStartEvent($index, $builder->snapshot()));
        $stream->push(new ToolCallDeltaEvent($index, $arguments, $builder->snapshot()));
        $stream->push(new ToolCallEndEvent($index, $builder->toolCallOf($index), $builder->snapshot()));

        return null;
    }

    /**
     * An id for a call, invented when Gemini gives none.
     *
     * It often gives none, and a result has to be addressed to something. Two calls in a
     * message sharing an id is the same problem, so a repeat is replaced too.
     *
     * @param array<string, mixed> $call
     */
    private static function callId(array $call, string $name, AssistantMessageBuilder $builder): string
    {
        $given = $call['id'] ?? null;

        if (is_string($given) && $given !== '' && !self::hasCallId($builder->snapshot(), $given)) {
            return $given;
        }

        return $name . '_' . Timestamp::nowMs() . '_' . ++self::$invented;
    }

    private static function hasCallId(AssistantMessage $message, string $id): bool
    {
        foreach ($message->content as $block) {
            if ($block instanceof ToolCall && $block->id === $id) {
                return true;
            }
        }

        return false;
    }

    private static function hasToolCall(AssistantMessage $message): bool
    {
        foreach ($message->content as $block) {
            if ($block instanceof ToolCall) {
                return true;
            }
        }

        return false;
    }

    // ---- the parts of a request ----------------------------------------------------------

    /**
     * JSON Schema's meta-declarations, which Gemini's `parameters` (an OpenAPI 3.0 schema) refuses
     * with `Unknown name "$schema"`. Upstream's `JSON_SCHEMA_META_DECLARATIONS`.
     */
    private const array SCHEMA_META = ['$schema', '$id', '$anchor', '$dynamicAnchor', '$vocabulary', '$comment', '$defs', 'definitions'];

    /** @return array<string, mixed> */
    private static function tool(Tool $tool): array
    {
        return [
            'name' => $tool->name,
            'description' => $tool->description,
            'parameters' => self::sanitizeForOpenApi($tool->parameters),
        ];
    }

    /** Upstream's `JSON_SCHEMA_NAME_MAPS`: keywords whose values map names to subschemas, so their keys are not keywords. */
    private const array JSON_SCHEMA_NAME_MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas', 'dependencies'];

    /** Upstream's `JSON_SCHEMA_SUBSCHEMAS`: keywords holding a subschema or a list of them, not literal data. */
    private const array JSON_SCHEMA_SUBSCHEMAS = [
        'additionalProperties', 'unevaluatedProperties', 'propertyNames', 'items', 'prefixItems', 'additionalItems',
        'unevaluatedItems', 'contains', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'contentSchema',
    ];

    /**
     * A string or number `const` as a one-value `enum` — upstream's `rewriteConstAsEnum()`:
     * "Gemini ignores `const` in `parametersJsonSchema` but honors `enum`", so a tool pinning an
     * argument to one value had it chosen freely.
     *
     * Only schemas are walked — the subschema keywords and the values of the name maps — so literal
     * data that looks like a schema (a `default`, an `examples` entry, an `enum` value, an `x-` key)
     * goes as written; walking everything rewrote those too (upstream #11308).
     */
    public static function rewriteConstAsEnum(mixed $schema, bool $isNameMap = false): mixed
    {
        if (!is_array($schema) || $schema === []) {
            return $schema;
        }

        if (array_is_list($schema)) {
            return array_map(static fn (mixed $item): mixed => self::rewriteConstAsEnum($item), $schema);
        }

        $result = [];

        foreach ($schema as $key => $value) {
            $result[$key] = match (true) {
                $isNameMap, in_array($key, self::JSON_SCHEMA_SUBSCHEMAS, true) => self::rewriteConstAsEnum($value),
                in_array($key, self::JSON_SCHEMA_NAME_MAPS, true) => self::rewriteConstAsEnum($value, true),
                default => $value,
            };
        }

        if (!$isNameMap && array_key_exists('const', $result) && !isset($result['enum'])
            && (is_string($result['const']) || is_int($result['const']) || is_float($result['const']))) {
            $result['enum'] = [$result['const']];
            unset($result['const']);
        }

        return $result;
    }

    /**
     * Strip the meta-declarations, at every depth — upstream's `sanitizeForOpenApi()`.
     *
     * No built-in tool carries one, which is how this stayed unported: every MCP server's schema
     * does (`"$schema": "http://json-schema.org/draft-07/schema#"` is what the TypeScript SDK
     * emits), and the first one connected made every Gemini request a 400.
     */
    public static function sanitizeForOpenApi(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            return $schema;
        }

        if ($schema !== [] && array_is_list($schema)) {
            return array_map(self::sanitizeForOpenApi(...), $schema);
        }

        $result = [];

        foreach ($schema as $key => $value) {
            if (in_array($key, self::SCHEMA_META, true)) {
                continue;
            }

            // An empty `properties` is a map, and PHP's empty array encodes as a list: Google
            // refuses `[]` where it wants `{}` ("Cannot bind a list to map for field 'properties'").
            $result[$key] = $key === 'properties' && $value === []
                ? new stdClass()
                : self::sanitizeForOpenApi($value);
        }

        return $result;
    }

    /**
     * @param list<mixed> $content
     * @return list<array<string, mixed>>
     */
    private static function parts(array $content, Model $model): array
    {
        $parts = [];

        foreach ($content as $block) {
            if ($block instanceof TextContent) {
                $parts[] = ['text' => Utf8::sanitize($block->text)];

                continue;
            }

            if ($block instanceof ImageContent && $model->acceptsImages()) {
                $parts[] = ['inlineData' => ['mimeType' => $block->mimeType, 'data' => $block->data]];
            }
        }

        return $parts;
    }

    /**
     * Upstream's assistant arm of `convertMessages()` in `google-shared.ts`, literally.
     *
     * Signatures only go back to the provider **and** model that minted them, and only when they
     * are base64 — Gemini declares the field `TYPE_BYTES`, so anything else is a 400. That is
     * upstream's own `isSameProviderAndModel`, narrower than `TransformMessages`' check (it leaves
     * the API out), and applied here on top of it the way upstream applies both.
     *
     * A thought from this same model goes back as a thought even without a signature, and a
     * thought from any other model as plain text — no `<thinking>` tags, so the model does not
     * learn to mimic them. A call's `id` goes only to a model `requiresToolCallId()` names.
     *
     * @return list<array<string, mixed>>
     */
    private static function assistantParts(AssistantMessage $message, Model $model): array
    {
        $parts = [];
        $sameProviderAndModel = $message->provider === $model->provider && $message->model === $model->id;

        foreach ($message->content as $block) {
            if ($block instanceof TextContent) {
                $signature = self::resolveThoughtSignature($sameProviderAndModel, $block->textSignature);

                // Skip empty text blocks — unless they carry a thought signature. Gemini can attach
                // the signature to a part whose visible text is empty and requires it echoed back;
                // dropping it breaks the reasoning chain (upstream's comment).
                if (trim($block->text) === '' && $signature === null) {
                    continue;
                }

                $part = ['text' => Utf8::sanitize($block->text)];

                if ($signature !== null) {
                    $part['thoughtSignature'] = $signature;
                }

                $parts[] = $part;

                continue;
            }

            if ($block instanceof ThinkingContent) {
                if ($sameProviderAndModel) {
                    $signature = self::resolveThoughtSignature($sameProviderAndModel, $block->thinkingSignature);

                    // Same rule as text: an empty thought is dropped only when it carries no signature.
                    if (trim($block->thinking) === '' && $signature === null) {
                        continue;
                    }

                    $part = ['thought' => true, 'text' => Utf8::sanitize($block->thinking)];

                    if ($signature !== null) {
                        $part['thoughtSignature'] = $signature;
                    }

                    $parts[] = $part;
                } elseif (trim($block->thinking) !== '') {
                    // Another provider's or model's thought: the signature is unusable, empty
                    // blocks stay dropped, and the text goes back untagged.
                    $parts[] = ['text' => Utf8::sanitize($block->thinking)];
                }

                continue;
            }

            if ($block instanceof ToolCall) {
                $part = ['functionCall' => [
                    'name' => $block->name,
                    'args' => $block->arguments === [] ? new stdClass() : $block->arguments,
                ]];

                if (self::requiresToolCallId($model->id)) {
                    $part['functionCall']['id'] = $block->id;
                }

                $signature = self::resolveThoughtSignature($sameProviderAndModel, $block->thoughtSignature);

                if ($signature !== null) {
                    $part['thoughtSignature'] = $signature;
                }

                $parts[] = $part;
            }
        }

        return $parts;
    }

    /** Upstream's `resolveThoughtSignature()`: only the same provider and model's, and only base64. */
    private static function resolveThoughtSignature(bool $sameProviderAndModel, ?string $signature): ?string
    {
        return $sameProviderAndModel && self::isValidThoughtSignature($signature) ? $signature : null;
    }

    /** Upstream's `isValidThoughtSignature()`: Google declares the field `TYPE_BYTES`, so base64. */
    private static function isValidThoughtSignature(?string $signature): bool
    {
        if ($signature === null || $signature === '') {
            return false;
        }

        if (strlen($signature) % 4 !== 0) {
            return false;
        }

        // The proto3 JSON mapping accepts both standard and URL-safe base64, and some
        // Gemini-compatible hosts return URL-safe signatures (upstream #12637).
        return preg_match('#^[A-Za-z0-9+/_-]+={0,2}$#D', $signature) === 1;
    }

    /**
     * Add a tool result, merging it into the user turn before it when there is one.
     *
     * Consecutive results belong to one turn here, the way they do for Anthropic — the
     * Cloud Code endpoint requires it, and the public one accepts it either way.
     *
     * @param list<array<string, mixed>> $contents
     */
    private static function addResult(array &$contents, ToolResultMessage $message, Model $model): void
    {
        $text = [];
        $images = [];

        foreach ($message->content as $block) {
            if ($block instanceof TextContent) {
                $text[] = $block->text;
            } elseif ($block instanceof ImageContent && $model->acceptsImages()) {
                $images[] = ['inlineData' => ['mimeType' => $block->mimeType, 'data' => $block->data]];
            }
        }

        // Upstream's `hasText` is `textResult.trim().length > 0` — the joined text, so a lone empty
        // or whitespace-only text block is no text (#8720) — and its fallback for nothing at all is
        // "", not a placeholder.
        $joined = implode("\n", $text);
        $value = trim($joined) !== '' ? Utf8::sanitize($joined) : ($images !== [] ? '(see attached image)' : '');

        // Gemini 3+ takes images inside the response; older Gemini has nowhere to put them and
        // needs a user turn of their own.
        $nested = self::supportsMultimodalFunctionResponse($model->id);

        $response = [
            'name' => $message->toolName,
            'response' => $message->isError ? ['error' => $value] : ['output' => $value],
        ];

        if ($images !== [] && $nested) {
            $response['parts'] = $images;
        }

        if (self::requiresToolCallId($model->id)) {
            $response['id'] = $message->toolCallId;
        }

        $last = $contents[count($contents) - 1] ?? null;

        if ($last !== null && $last['role'] === 'user' && self::holdsResults($last)) {
            $contents[count($contents) - 1]['parts'][] = ['functionResponse' => $response];
        } else {
            $contents[] = ['role' => 'user', 'parts' => [['functionResponse' => $response]]];
        }

        if ($images !== [] && !$nested) {
            $contents[] = ['role' => 'user', 'parts' => [['text' => 'Tool result image:'], ...$images]];
        }
    }

    /** @param array<string, mixed> $content */
    private static function holdsResults(array $content): bool
    {
        foreach ($content['parts'] ?? [] as $part) {
            if (isset($part['functionResponse'])) {
                return true;
            }
        }

        return false;
    }
}
