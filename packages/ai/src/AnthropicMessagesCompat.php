<?php

declare(strict_types=1);

namespace Pig\Ai;

/**
 * What an `anthropic-messages` model says about its endpoint — upstream's `AnthropicMessagesCompat`,
 * the keys of it pig reads.
 *
 * Every key is **metadata, not detection**: upstream's runtime reads `model.compat?.x` with its
 * default and never looks at the model id, and its model generator writes the flags onto the
 * built-in models that have them. `Models` does that here, with the id rules below copied from the
 * generator; a `models.json` model says them in its `compat` block under upstream's names. Null
 * means not said, which is the runtime default (written beside each key).
 *
 * @see OpenAiCompat the same idea for `openai-completions`, which also detects
 */
final readonly class AnthropicMessagesCompat
{
    /**
     * Upstream's generator `EAGER_TOOL_INPUT_STREAMING_UNSUPPORTED_ANTHROPIC_MODELS`, keyed
     * `provider:id`: the Copilot Claudes that refuse per-tool `eager_input_streaming`.
     */
    private const array EAGER_TOOL_INPUT_STREAMING_UNSUPPORTED = [
        'github-copilot:claude-haiku-4.5',
        'github-copilot:claude-sonnet-4',
        'github-copilot:claude-sonnet-4.5',
    ];

    /**
     * The providers whose Claude models take per-message effort: upstream's generator
     * `VERIFIED_ANTHROPIC_MID_CONVO_EFFORT_PROVIDERS`, and GitHub Copilot, whose catalogue enables it
     * (#12316: "Copilot forwards per-message `output_config` effort, mid-conversation system messages,
     * and `tool_addition`/`tool_removal` blocks with their betas", checked 2026-11-23).
     */
    private const array MID_CONVO_EFFORT_PROVIDERS = ['anthropic', 'openrouter', 'github-copilot'];

    /**
     * The providers whose Claude models take strict tools and mid-conversation tool changes:
     * Anthropic, and GitHub Copilot — "Its Messages endpoint accepts strict tools on Claude and passes
     * Claude's strict tool limit errors through" (#12332), and the tool changes per #12316.
     */
    private const array STRICT_TOOLS_AND_TOOL_CHANGES_PROVIDERS = ['anthropic', 'github-copilot'];

    /** Upstream's generator `MID_CONVO_EFFORT_UNSUPPORTED_ANTHROPIC_MODELS`, keyed `provider:id`. */
    private const array MID_CONVO_EFFORT_UNSUPPORTED = ['openrouter:anthropic/claude-opus-5'];

    /**
     * @param bool|null $forceAdaptiveThinking `thinking: {type: "adaptive"}` plus `output_config.effort`
     *        instead of a token budget — upstream's `forceAdaptiveThinking` (default false), which its
     *        generator sets from the model id (`isAnthropicAdaptiveThinkingModel()`) on every built-in
     *        model of this API
     * @param bool|null $strictTools a tool asking for strict sampling is sent strict — upstream's
     *        `supportsStrictTools` (default false), which its generator sets on every `anthropic`
     *        and GitHub Copilot Claude model
     * @param bool|null $supportsTemperature the request may carry `temperature` — upstream's
     *        `supportsTemperature` (default true). Claude Opus 4.7+ rejects a non-default one, and
     *        the generator writes false by `isTemperatureUnsupportedModel()`
     * @param bool|null $supportsEagerToolInputStreaming each tool is sent `eager_input_streaming:
     *        true` — upstream's `supportsEagerToolInputStreaming` (default true). False sends the
     *        older `fine-grained-tool-streaming-2025-05-14` beta instead, on a request with tools
     * @param bool|null $supportsMidConvoEffort the managed-effort models — upstream's
     *        `supportsMidConvoEffort` (default false): always adaptive thinking with
     *        `block_binding`, the effort said by effort-only system messages around the turns, and
     *        no `temperature`. See `Anthropic::body()`
     * @param bool|null $supportsLongCacheRetention `cacheRetention: long` sends `cache_control.ttl:
     *        "1h"` — upstream's `supportsLongCacheRetention` (default true)
     * @param bool|null $sendSessionAffinityHeaders the session id goes out as a header, for a
     *        provider that routes the cache by it — upstream's `sendSessionAffinityHeaders` (default:
     *        true for OpenRouter, by provider or URL, false otherwise)
     * @param string|null $sessionAffinityFormat `openrouter` names that header `x-session-id`;
     *        unset it is `x-session-affinity` — upstream's `sessionAffinityFormat` (default
     *        `openrouter` for OpenRouter)
     * @param bool|null $supportsCacheControlOnTools the last tool carries the `cache_control`
     *        breakpoint — upstream's `supportsCacheControlOnTools` (default true)
     * @param bool|null $allowEmptySignature thinking with no signature is replayed as `thinking` with
     *        `signature: ""` rather than turned into text — upstream's `allowEmptySignature`
     *        (default false), for the compatible providers that emit and accept that
     * @param list<array{provider: string, model: string, cost: Pricing}>|null $allowedFallbackModels
     *        upstream's `allowedFallbackModels`: the models Anthropic may answer with instead
     *        (server-side refusal fallback), sent as `fallbacks`, with the price a turn they answered
     *        is billed at. Absent or empty sends no `fallbacks`, which Anthropic requires then
     * @param bool|null $supportsMidConvoSystemMessages the model takes system-role messages inside
     *        the conversation — upstream's `supportsMidConvoSystemMessages` (default false; when
     *        false, later system messages are folded into the top-level system prompt)
     * @param bool|null $supportsMidConvoToolChanges the model takes mid-conversation `tool_addition` and
     *        `tool_removal` blocks with inline tool definitions (`inline-tools-2026-09-15`) —
     *        upstream's `supportsMidConvoToolChanges` (default false; needs
     *        `supportsMidConvoSystemMessages`)
     * @param bool|null $supportsMessageThreads requests of a session continue the server-side
     *        thread of the previous reply and send only the new messages
     *        (`message-threads-2026-08-12`) — upstream's `supportsMessageThreads` (default: true for
     *        a `baseUrl` on `api.anthropic.com`, false otherwise, since a gateway that
     *        drops the `thread` field would silently lose the earlier conversation)
     */
    public function __construct(
        public ?bool $forceAdaptiveThinking = null,
        public ?bool $strictTools = null,
        public ?bool $supportsTemperature = null,
        public ?bool $supportsEagerToolInputStreaming = null,
        public ?bool $supportsMidConvoEffort = null,
        public ?bool $supportsLongCacheRetention = null,
        public ?bool $sendSessionAffinityHeaders = null,
        public ?string $sessionAffinityFormat = null,
        public ?bool $supportsCacheControlOnTools = null,
        public ?bool $allowEmptySignature = null,
        public ?array $allowedFallbackModels = null,
        public ?bool $supportsMidConvoSystemMessages = null,
        public ?bool $supportsMidConvoToolChanges = null,
        public ?bool $supportsMessageThreads = null,
    ) {
    }

    /** The same compat with `allowedFallbackModels` set — upstream's `mergeAnthropicMessagesCompat()` for that key. */
    public function withAllowedFallbackModels(array $allowedFallbackModels): self
    {
        return new self(
            $this->forceAdaptiveThinking,
            $this->strictTools,
            $this->supportsTemperature,
            $this->supportsEagerToolInputStreaming,
            $this->supportsMidConvoEffort,
            $this->supportsLongCacheRetention,
            $this->sendSessionAffinityHeaders,
            $this->sessionAffinityFormat,
            $this->supportsCacheControlOnTools,
            $this->allowEmptySignature,
            $allowedFallbackModels,
            $this->supportsMidConvoSystemMessages,
            $this->supportsMidConvoToolChanges,
            $this->supportsMessageThreads,
        );
    }

    /**
     * Upstream's generator `isAnthropicAdaptiveThinkingModel()`, copied: the ids whose model wants
     * adaptive thinking. Used when a built-in model is made, never at request time.
     */
    public static function isAdaptiveThinkingModel(string $modelId): bool
    {
        // "OpenRouter's `~anthropic/claude-*-latest` aliases follow the newest model of each family,
        // all of which use adaptive thinking."
        if (preg_match('#^~anthropic/claude-[a-z]+-latest$#', $modelId) === 1) {
            return true;
        }

        foreach ([
            'opus-4-6', 'opus-4.6', 'opus-4-7', 'opus-4.7', 'opus-4-8', 'opus-4.8', 'opus-5', 'opus.5',
            'sonnet-4-6', 'sonnet-4.6', 'sonnet-5', 'sonnet.5', 'haiku-5', 'haiku.5', 'fable-5', 'mythos-5',
        ] as $needle) {
            if (str_contains($modelId, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upstream's generator `isAnthropicTemperatureUnsupportedModel()`, copied: lower-cased, then
     * these substrings. Used when a built-in model is made, never at request time.
     */
    public static function isTemperatureUnsupportedModel(string $modelId): bool
    {
        $id = strtolower($modelId);

        foreach ([
            'opus-4-7', 'opus-4.7', 'opus-4-8', 'opus-4.8', 'opus-5', 'opus.5',
            'sonnet-5-5', 'sonnet-5.5', 'haiku-5-5', 'haiku-5.5',
        ] as $needle) {
            if (str_contains($id, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upstream's generator `supportsAnthropicMidConvoEffort()`, copied: the id lower-cased and
     * stripped of an `anthropic/` (or `~anthropic/`) prefix, then three patterns.
     */
    public static function supportsMidConvoEffortModel(string $modelId): bool
    {
        $id = (string) preg_replace('#^~?anthropic/#', '', strtolower($modelId));

        return preg_match('/^claude-opus-(?:5|5[.-]5)(?:-\d{8})?$/', $id) === 1
            || preg_match('/^claude-(?:sonnet|haiku)-5[.-]5(?:-\d{8})?$/', $id) === 1
            || preg_match('/^claude-(?:fable|mythos)-5[.-][12](?:-\d{8})?$/', $id) === 1;
    }

    /**
     * Upstream's generator `supportsAnthropicMidConvoSystemMessages()`, copied: the id as written
     * (no lower-casing, no provider prefix), three patterns.
     */
    public static function supportsMidConvoSystemMessagesModel(string $modelId): bool
    {
        return preg_match('/^claude-opus-(?:4[.-]8|5(?:[.-]5)?)(?:-\d{8})?$/', $modelId) === 1
            || preg_match('/^claude-(?:sonnet|haiku)-5[.-]5(?:-\d{8})?$/', $modelId) === 1
            || preg_match('/^claude-(?:fable|mythos)-5(?:[.-][12])?(?:-\d{8})?$/', $modelId) === 1;
    }

    /**
     * Upstream's generator `getAnthropicMessagesCompat()`, the keys of it pig has, plus the two
     * `applyThinkingLevelMetadata()` writes (`forceAdaptiveThinking`, `supportsTemperature: false`)
     * and `applyStrictToolCompatMetadata()`'s `supportsStrictTools` — everything upstream's generator
     * writes into a built-in `anthropic-messages` model's `compat`. Null when it writes nothing, as
     * upstream leaves `compat` off such a model.
     *
     * `supportsMidConvoSystemMessages` and `supportsMidConvoToolChanges` for the `anthropic` and
     * `github-copilot` models that take them (upstream #12316: Copilot passes the blocks through), and
     * the first alone for `opencode` ("OpenCode Zen forwards mid-conversation system messages but
     * rejects `tool_addition`/`tool_removal` blocks, so tool changes stay top-level");
     * `allowEmptySignature` for Xiaomi's providers and for OpenCode's Qwen 3.8 Flash ("emits and
     * accepts thinking blocks with empty signatures"). `allowedFallbackModels` needs the other rows'
     * prices, so `Models::table()` adds it after every Anthropic row exists.
     *
     * `$own` is what the provider's own processing wrote into the model's `compat` before these
     * passes (Fireworks', Kimi For Coding's, Vercel's — `Models::catalogueCompat()`); the keys above
     * are laid over it, as upstream's `mergeAnthropicMessagesCompat()` spreads them.
     */
    public static function forBuiltIn(string $provider, string $modelId, ?self $own = null): ?self
    {
        $key = "{$provider}:{$modelId}";
        $midConvoEffort = in_array($provider, self::MID_CONVO_EFFORT_PROVIDERS, true)
            && self::supportsMidConvoEffortModel($modelId)
            && !in_array($key, self::MID_CONVO_EFFORT_UNSUPPORTED, true);

        $rules = new self(
            forceAdaptiveThinking: self::isAdaptiveThinkingModel($modelId) ? true : null,
            strictTools: in_array($provider, self::STRICT_TOOLS_AND_TOOL_CHANGES_PROVIDERS, true) ? true : null,
            supportsTemperature: self::isTemperatureUnsupportedModel($modelId) ? false : null,
            supportsEagerToolInputStreaming: in_array($key, self::EAGER_TOOL_INPUT_STREAMING_UNSUPPORTED, true) ? false : null,
            supportsMidConvoEffort: $midConvoEffort ? true : null,
            allowEmptySignature: $provider === 'xiaomi' || str_starts_with($provider, 'xiaomi-token-plan-')
                || (($provider === 'opencode' || $provider === 'opencode-go') && $modelId === 'qwen3.8-flash') ? true : null,
            supportsMidConvoSystemMessages: in_array($provider, ['anthropic', 'opencode', 'github-copilot'], true)
                && self::supportsMidConvoSystemMessagesModel($modelId) ? true : null,
            supportsMidConvoToolChanges: in_array($provider, self::STRICT_TOOLS_AND_TOOL_CHANGES_PROVIDERS, true) && self::supportsMidConvoSystemMessagesModel($modelId) ? true : null,
        );
        $compat = $own === null ? $rules : new self(...[
            ...get_object_vars($own),
            ...array_filter(get_object_vars($rules), static fn (mixed $flag): bool => $flag !== null),
        ]);

        // `!==` per key and not `==` on the objects: loose comparison counts a `false` as equal to
        // the null of "not said", which would drop exactly the flags that switch something off.
        return array_filter(get_object_vars($compat), static fn (mixed $flag): bool => $flag !== null) === [] ? null : $compat;
    }
}
